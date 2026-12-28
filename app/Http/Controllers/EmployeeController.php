<?php

namespace App\Http\Controllers;

use App\Models\BenefitType;
use App\Models\CashAdvance;
use App\Models\DayOff;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeBenefit;
use App\Models\EmployeeRate;
use Carbon\Carbon;
use App\Models\EmployeeShiftAssignment;
use App\Models\EmployeeStatusHistory;
use App\Models\EmploymentStatus;
use App\Models\RestDayPattern;
use App\Models\Shift;
use App\Models\FeaturePermission;
use Illuminate\Http\Request;
use App\Models\EmployeeActiveStatus;
use Illuminate\Support\Facades\Auth;
use App\Models\AttendanceChangeRequest;
use App\Services\AttendanceChangeRefused;
use App\Services\AttendanceChangeRequestService;
use App\Services\AttendanceChangeService;
use App\Services\RateChangeRefused;
use App\Services\RateChangeService;

class EmployeeController extends Controller
{
    public function index(Request $request)
    {
        $query = Employee::with(['defaultShift', 'department']);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'like', '%' . $search . '%')
                  ->orWhere('actual_name', 'like', '%' . $search . '%');
            });
        }

        // Default filter: active + with department (when no filters explicitly set)
        $hasAnyFilter = $request->filled('search') || $request->has('status') || $request->filled('department_id') || $request->has('has_department');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        } elseif (!$hasAnyFilter) {
            // Default: show active only
            $query->where('status', 'active');
        }

        if ($request->filled('department_id')) {
            $query->where('department_id', $request->department_id);
        }

        // "Has Department" filter
        if ($request->has('has_department') && $request->has_department == '1') {
            $query->whereNotNull('department_id');
        } elseif ($request->has('has_department') && $request->has_department == '0') {
            $query->whereNull('department_id');
        } elseif (!$hasAnyFilter) {
            // Default: with department only
            $query->whereNotNull('department_id');
        }

        $employees = $query->orderBy('full_name')->paginate(25);
        $shifts = Shift::all();
        $departments = Department::orderBy('name')->get();

        $employees->getCollection()->transform(function ($emp) {
            $emp->current_shift = $emp->getCurrentShift();
            $emp->current_rate = $emp->getCurrentRate();
            $emp->current_status = $emp->getCurrentStatus();
            return $emp;
        });

        return view('employees.index', compact('employees', 'shifts', 'departments'));
    }

    public function edit(Employee $employee)
    {
        $shifts = Shift::orderBy('name')->get();
        $departments = Department::orderBy('name')->get();
        $employmentStatuses = EmploymentStatus::orderBy('sort_order')->get();
        $benefitTypes = BenefitType::active()->orderBy('sort_order')->get();

        $employee->load([
            'shiftAssignments.shift',
            'employeeRates',
            'department',
            'statusHistory.employmentStatus',
            'benefits.benefitType',
            'restDayPatterns',
            'dayOffs',
            'cashAdvances',
            'activeStatuses',
        ]);

        $userRole = Auth::user()->role;
        $permissions = FeaturePermission::getForRole($userRole);

        // SIL data for this employee — balance for current year (auto-created with 0) and
        // this-year applications for the manage-SIL section on the edit page.
        $currentYear = (int) now()->year;
        $silBalance = $employee->getSilBalance($currentYear);
        $silApplications = \App\Models\SilApplication::with('applier')
            ->where('employee_id', $employee->id)
            ->whereYear('sil_date', $currentYear)
            ->orderByDesc('sil_date')
            ->get();
        // Spec 015: used days are the sum of each application's days (a half day is 0.5).
        // Spec 016: a whole day on a date worked is not used, so read it the balance's way.
        $silUsed = $employee->getSilUsedDays($currentYear);
        $silRemaining = (float) $silBalance->total_days - $silUsed;

        // Shift assignments asked for and waiting for the CEO: shown as pending, never as in effect.
        $pendingAssignments = AttendanceChangeRequest::with('requester')
            ->where('employee_id', $employee->id)
            ->where('field', AttendanceChangeRequest::FIELD_ASSIGNMENT)
            ->where('status', AttendanceChangeRequest::STATUS_PENDING)
            ->orderBy('id')
            ->get();
        $pendingByAssignment = $pendingAssignments->filter(fn ($r) => !empty($r->details['assignment_id']))
            ->keyBy(fn ($r) => (int) $r->details['assignment_id']);
        $mustRequest = AttendanceChangeRequestService::mustRequest(Auth::user());

        // Rates asked for and not approved (spec 013): listed with their status, never as in effect.
        $rateRequests = EmployeeRate::anyStatus()->with(['requester', 'decider'])
            ->where('employee_id', $employee->id)
            ->where('status', '!=', EmployeeRate::STATUS_APPROVED)
            ->orderByDesc('id')
            ->get();
        $rateById = $employee->employeeRates->keyBy('id');
        $pendingRateEdits = $rateRequests->filter(fn ($r) => $r->isPending() && $r->replaces_rate_id)->keyBy('replaces_rate_id');

        return view('employees.edit', compact(
            'employee', 'shifts', 'departments',
            'employmentStatuses', 'benefitTypes', 'permissions',
            'silBalance', 'silApplications', 'silUsed', 'silRemaining', 'currentYear',
            'pendingAssignments', 'pendingByAssignment', 'mustRequest',
            'rateRequests', 'rateById', 'pendingRateEdits'
        ));
    }

    public function update(Request $request, Employee $employee)
    {
        $validated = $request->validate([
            'actual_name'                  => 'nullable|string|max:255',
            'default_shift_id'             => 'nullable|exists:shifts,id',
            'department_id'                => 'nullable|exists:departments,id',
            'schedule_mode'                => 'required|in:department,manual',
            'night_differential_eligible'  => 'sometimes|boolean',
        ]);

        // If employee has no department, force manual mode
        if (empty($validated['department_id'])) {
            $validated['schedule_mode'] = Employee::MODE_MANUAL;
        }

        $validated['night_differential_eligible'] = $request->has('night_differential_eligible');

        $employee->update($validated);

        return redirect()->route('employees.edit', $employee)
            ->with('success', "Employee {$employee->display_name} updated successfully.");
    }

    /* ── Shift Assignments ── */

    public function assignShift(Request $request, Employee $employee)
    {
        $this->guardFeature('shift_assignments');
        $validated = $request->validate([
            'shift_id'        => 'required|exists:shifts,id',
            'effective_date'  => 'required|date',
            'effective_until' => 'nullable|date|after_or_equal:effective_date',
            'remarks'         => 'nullable|string|max:500',
        ]);

        // Anyone but the CEO asks: the assignment waits on Approvals, nothing is in effect yet.
        if (AttendanceChangeRequestService::mustRequest(Auth::user())) {
            return $this->askForAssignment($employee, AttendanceChangeRequest::ASSIGNMENT_ADD, null, $validated, $validated['remarks'] ?? null);
        }

        try {
            $done = app(AttendanceChangeService::class)->addShiftAssignment($employee, $validated);
        } catch (AttendanceChangeRefused $e) {
            return redirect()->route('employees.edit', $employee)->with('error', $e->getMessage());
        }
        $message = "Shift assignment added effective {$validated['effective_date']}." . ($done['closed'] ? ' Previous open shift auto-closed.' : '');
        if ($done['mode_changed']) {
            $message .= ' Schedule mode set to Manual.';
        }

        return redirect()->route('employees.edit', $employee)
            ->with('success', $message);
    }

    public function deleteShiftAssignment(Request $request, Employee $employee, EmployeeShiftAssignment $assignment)
    {
        $this->guardFeature('shift_assignments');
        if ($assignment->employee_id !== $employee->id) abort(403);

        if (AttendanceChangeRequestService::mustRequest(Auth::user())) {
            $reason = $request->validate(['reason' => 'nullable|string|max:500'])['reason'] ?? null;

            return $this->askForAssignment($employee, AttendanceChangeRequest::ASSIGNMENT_DELETE, $assignment, null, $reason);
        }

        app(AttendanceChangeService::class)->deleteShiftAssignment($assignment);
        return redirect()->route('employees.edit', $employee)->with('success', 'Shift assignment removed.');
    }

    /**
     * Store a profile shift assignment as one request for its whole range. The reason is
     * required, as for every request: the CEO reads it before approving.
     */
    protected function askForAssignment(Employee $employee, string $action, ?EmployeeShiftAssignment $assignment, ?array $fields, ?string $reason)
    {
        if (strlen(trim((string) $reason)) < 3) {
            return redirect()->route('employees.edit', $employee)->with('error',
                'A reason is required for the CEO to approve this. Type it in '
                . ($action === AttendanceChangeRequest::ASSIGNMENT_DELETE ? 'the Reason box' : 'Remarks') . ' and save again.');
        }

        try {
            app(AttendanceChangeRequestService::class)->submitAssignment($employee, $action, $assignment, $fields, trim($reason), Auth::user());
        } catch (AttendanceChangeRefused $e) {
            return redirect()->route('employees.edit', $employee)->with('error', $e->getMessage());
        }

        return redirect()->route('employees.edit', $employee)
            ->with('success', 'Sent for approval. Nothing changes until the CEO approves it.');
    }

    /* ── Rates ── */

    public function addRate(Request $request, Employee $employee)
    {
        $this->guardFeature('daily_rates');
        $validated = $request->validate([
            'daily_rate'      => 'required|numeric|min:0|max:999999.99',
            'effective_date'  => 'required|date',
            'effective_until' => 'nullable|date|after_or_equal:effective_date',
            'remarks'         => 'nullable|string|max:500',
        ]);

        $rates = app(RateChangeService::class);
        try {
            // Anyone but the CEO asks: the rate waits on Rate Approvals and counts nowhere yet.
            if (RateChangeService::mustRequest(Auth::user())) {
                $rates->submit($employee, $validated, Auth::user());

                return redirect()->route('employees.edit', $employee)
                    ->with('success', 'Rate sent for approval. It does not count until the CEO approves it.');
            }
            $done = $rates->saveDirect($employee, $validated, Auth::user());
        } catch (RateChangeRefused $e) {
            return redirect()->route('employees.edit', $employee)->with('error', $e->getMessage());
        }

        return redirect()->route('employees.edit', $employee)
            ->with('success', trim("Rate added effective {$done['rate']->effective_date->format('M d, Y')}. " . $rates->shortenedText($done['shortened'])));
    }

    public function deleteRate(Employee $employee, EmployeeRate $rate)
    {
        $this->guardFeature('daily_rates');
        if ($rate->employee_id !== $employee->id) abort(403);

        // A rate that counts is removed by the CEO only. A request (pending or rejected) may be
        // removed by anyone who edits rates: removing it changes no pay.
        if ($rate->isApproved() && RateChangeService::mustRequest(Auth::user())) {
            return redirect()->route('employees.edit', $employee)->with('error',
                'Only the CEO can remove a rate that counts. To change it, edit it or add the new rate: the change waits for the CEO.');
        }
        $rate->delete();

        return redirect()->route('employees.edit', $employee)
            ->with('success', $rate->isApproved() ? 'Rate entry removed.' : 'Rate request withdrawn.');
    }

    /* ── Employment Status ── */

    public function addStatus(Request $request, Employee $employee)
    {
        $this->guardFeature('employment_status');
        $validated = $request->validate([
            'employment_status_id' => 'required|exists:employment_statuses,id',
            'effective_from'       => 'required|date',
            'effective_until'      => 'nullable|date|after_or_equal:effective_from',
            'remarks'              => 'nullable|string|max:500',
        ]);

        $employee->addEmploymentStatus($validated);

        return redirect()->route('employees.edit', $employee)
            ->with('success', 'Employment status added.');
    }

    public function deleteStatus(Employee $employee, EmployeeStatusHistory $status)
    {
        $this->guardFeature('employment_status');
        if ($status->employee_id !== $employee->id) abort(403);
        $status->delete();
        if (request('back_to') === 'missing-status') {
            return $this->undone($employee, "Undone. {$employee->display_name} has no employment status again.");
        }
        return redirect()->route('employees.edit', $employee)->with('success', 'Employment status removed.');
    }

    /* ── Benefits ── */

    public function addBenefit(Request $request, Employee $employee)
    {
        $this->guardFeature('benefits_deductions');
        $validated = $request->validate([
            'benefit_type_id' => 'required|exists:benefit_types,id',
            'is_eligible'     => 'sometimes|boolean',
            'amount'          => 'required|numeric|min:0|max:999999.99',
            'effective_from'  => 'required|date',
            'effective_until' => 'nullable|date|after_or_equal:effective_from',
            'remarks'         => 'nullable|string|max:500',
        ]);

        $validated['is_eligible'] = $request->has('is_eligible') ? true : true; // default eligible when adding

        $employee->benefits()->create($validated);

        return redirect()->route('employees.edit', $employee)
            ->with('success', 'Benefit/deduction added.');
    }

    public function deleteBenefit(Employee $employee, EmployeeBenefit $benefit)
    {
        $this->guardFeature('benefits_deductions');
        if ($benefit->employee_id !== $employee->id) abort(403);
        $benefit->delete();
        return redirect()->route('employees.edit', $employee)->with('success', 'Benefit/deduction removed.');
    }

    /* ── Rest Day Patterns ── */

    public function addRestDay(Request $request, Employee $employee)
    {
        $this->guardFeature('rest_day_pattern');
        $validated = $request->validate([
            'day_of_week'     => 'required|integer|between:0,6',
            'effective_from'  => 'required|date',
            'effective_until' => 'nullable|date|after_or_equal:effective_from',
            'remarks'         => 'nullable|string|max:500',
        ]);

        $employee->restDayPatterns()->create($validated);

        return redirect()->route('employees.edit', $employee)
            ->with('success', 'Rest day pattern added.');
    }

    public function deleteRestDay(Employee $employee, RestDayPattern $restday)
    {
        $this->guardFeature('rest_day_pattern');
        if ($restday->employee_id !== $employee->id) abort(403);
        $restday->delete();
        return redirect()->route('employees.edit', $employee)->with('success', 'Rest day pattern removed.');
    }

    /* ── Day Off Overrides ── */

    public function addDayOff(Request $request, Employee $employee)
    {
        $this->guardFeature('day_off_overrides');
        $validated = $request->validate([
            'off_date' => 'required|date',
            'type'     => 'required|in:day_off,cancel_day_off',
            'remarks'  => 'nullable|string|max:500',
        ]);

        if ($refusal = $this->dayOffRefusal($employee, $validated['off_date'])) {
            return redirect()->route('employees.edit', $employee)->with('error', $refusal);
        }

        // Check for existing override on same date
        $existing = DayOff::where('employee_id', $employee->id)
            ->where('off_date', $validated['off_date'])
            ->first();

        if ($existing) {
            $existing->update($validated);
            $message = 'Day off override updated.';
        } else {
            $employee->dayOffs()->create($validated);
            $message = 'Day off override added.';
        }

        return redirect()->route('employees.edit', $employee)->with('success', $message);
    }

    /**
     * Why a day-off override of this date may not be changed here by the signed-in user,
     * or null. A locked date aborts with 423. A day with attendance is changed on the
     * Attendance Calendar, where the change waits for the CEO.
     */
    protected function dayOffRefusal(Employee $employee, string $date): ?string
    {
        return app(\App\Services\AttendanceChangeService::class)
            ->restDayGuard(Auth::user(), $employee->id, Carbon::parse($date)->toDateString());
    }

    public function deleteDayOff(Employee $employee, DayOff $dayoff)
    {
        $this->guardFeature('day_off_overrides');
        if ($dayoff->employee_id !== $employee->id) abort(403);
        if ($refusal = $this->dayOffRefusal($employee, $dayoff->off_date->format('Y-m-d'))) {
            return redirect()->route('employees.edit', $employee)->with('error', $refusal);
        }
        $dayoff->delete();
        return redirect()->route('employees.edit', $employee)->with('success', 'Day off override removed.');
    }

    /* ── Cash Advances ── */

    public function addCashAdvance(Request $request, Employee $employee)
    {
        $this->guardFeature('cash_advance');
        $validated = $request->validate([
            'amount'               => 'required|numeric|min:1|max:999999.99',
            'deduction_per_cutoff' => 'required|numeric|min:0|max:999999.99',
            'date_granted'         => 'required|date',
            'effective_from'       => 'required|date',
            'effective_until'      => 'nullable|date|after_or_equal:effective_from',
            'remarks'              => 'nullable|string|max:500',
        ]);

        $validated['remaining_balance'] = $validated['amount'];
        $validated['status'] = 'active';

        $employee->cashAdvances()->create($validated);

        return redirect()->route('employees.edit', $employee)
            ->with('success', 'Cash advance added.');
    }

    public function deleteCashAdvance(Employee $employee, CashAdvance $cashadvance)
    {
        $this->guardFeature('cash_advance');
        if ($cashadvance->employee_id !== $employee->id) abort(403);
        $cashadvance->delete();
        return redirect()->route('employees.edit', $employee)->with('success', 'Cash advance removed.');
    }

    /* ── Inline Update (AJAX) ── */

    public function inlineUpdate(Request $request, Employee $employee)
    {
        $validated = $request->validate([
            'field' => 'required|in:actual_name',
            'value' => 'nullable|string|max:255',
        ]);

        $employee->update([$validated['field'] => $validated['value'] ?: null]);

        return response()->json([
            'success' => true,
            'display_name' => $employee->display_name,
        ]);
    }

    /* ── Bulk Operations ── */

    public function bulkAction(Request $request)
    {
        $validated = $request->validate([
            'employee_ids'   => 'required|array|min:1',
            'employee_ids.*' => 'exists:employees,id',
            'action'         => 'required|string',
        ]);

        $employeeIds = $validated['employee_ids'];
        $action = $validated['action'];
        $count = count($employeeIds);

        switch ($action) {
            case 'assign_shift':
                $request->validate([
                    'shift_id'        => 'required|exists:shifts,id',
                    'effective_date'  => 'required|date',
                    'effective_until' => 'nullable|date|after_or_equal:effective_date',
                ]);
                foreach ($employeeIds as $id) {
                    EmployeeShiftAssignment::create([
                        'employee_id'    => $id,
                        'shift_id'       => $request->shift_id,
                        'effective_date'  => $request->effective_date,
                        'effective_until' => $request->effective_until,
                    ]);
                }
                $msg = "Shift assigned to {$count} employees.";
                break;

            case 'change_department':
                $request->validate(['department_id' => 'required|exists:departments,id']);
                Employee::whereIn('id', $employeeIds)->update(['department_id' => $request->department_id]);
                $msg = "{$count} employees moved to new department.";
                break;

            case 'change_status':
                $request->validate([
                    'employment_status_id' => 'required|exists:employment_statuses,id',
                    'effective_from'       => 'required|date',
                    'effective_until'      => 'nullable|date|after_or_equal:effective_from',
                ]);
                foreach ($employeeIds as $id) {
                    EmployeeStatusHistory::create([
                        'employee_id'          => $id,
                        'employment_status_id' => $request->employment_status_id,
                        'effective_from'       => $request->effective_from,
                        'effective_until'      => $request->effective_until,
                    ]);
                }
                $msg = "Employment status set for {$count} employees.";
                break;

            case 'set_rest_day':
                $request->validate([
                    'day_of_week'     => 'required|integer|between:0,6',
                    'effective_from'  => 'required|date',
                    'effective_until' => 'nullable|date|after_or_equal:effective_from',
                ]);
                foreach ($employeeIds as $id) {
                    RestDayPattern::create([
                        'employee_id'    => $id,
                        'day_of_week'    => $request->day_of_week,
                        'effective_from'  => $request->effective_from,
                        'effective_until' => $request->effective_until,
                    ]);
                }
                $msg = "Rest day pattern set for {$count} employees.";
                break;

            case 'add_benefit':
                $request->validate([
                    'benefit_type_id' => 'required|exists:benefit_types,id',
                    'amount'          => 'required|numeric|min:0',
                    'effective_from'  => 'required|date',
                    'effective_until' => 'nullable|date|after_or_equal:effective_from',
                ]);
                foreach ($employeeIds as $id) {
                    EmployeeBenefit::create([
                        'employee_id'    => $id,
                        'benefit_type_id' => $request->benefit_type_id,
                        'is_eligible'    => true,
                        'amount'         => $request->amount,
                        'effective_from'  => $request->effective_from,
                        'effective_until' => $request->effective_until,
                    ]);
                }
                $msg = "Benefit added to {$count} employees.";
                break;

            case 'set_daily_rate':
                $this->guardFeature('daily_rates');
                $fields = $request->validate([
                    'daily_rate'      => 'required|numeric|min:0|max:999999.99',
                    'effective_date'  => 'required|date',
                    'effective_until' => 'nullable|date|after_or_equal:effective_date',
                ]);
                // The same rules as one rate on the profile: the CEO saves with the shortening,
                // anyone else asks for each employee. An employee whose rate cannot be saved is
                // skipped, with the reason.
                $rates = app(RateChangeService::class);
                $asks = RateChangeService::mustRequest(Auth::user());
                $done = 0;
                $skipped = [];
                foreach (Employee::whereIn('id', $employeeIds)->orderBy('full_name')->get() as $emp) {
                    try {
                        $asks ? $rates->submit($emp, $fields, Auth::user()) : $rates->saveDirect($emp, $fields, Auth::user());
                        $done++;
                    } catch (RateChangeRefused $e) {
                        $skipped[] = $emp->display_name . ': ' . $e->getMessage();
                    }
                }
                $msg = $asks
                    ? "Daily rate sent for approval for {$done} employees. It does not count until the CEO approves it."
                    : "Daily rate set for {$done} employees.";
                if ($skipped) {
                    $msg .= ' Skipped ' . count($skipped) . ': ' . implode(' | ', $skipped);
                    if ($done === 0) {
                        return redirect()->route('employees.index')->with('error', $msg);
                    }
                }
                break;

            case 'set_schedule_mode':
                $request->validate(['schedule_mode' => 'required|in:department,manual']);
                Employee::whereIn('id', $employeeIds)->update(['schedule_mode' => $request->schedule_mode]);
                $msg = "{$count} employees set to {$request->schedule_mode} mode.";
                break;

            case 'set_night_diff':
                $request->validate(['night_differential_eligible' => 'required|boolean']);
                Employee::whereIn('id', $employeeIds)->update(['night_differential_eligible' => $request->night_differential_eligible]);
                $status = $request->night_differential_eligible ? 'eligible' : 'not eligible';
                $msg = "{$count} employees set to {$status} for night differential.";
                break;

            case 'activate':
                Employee::whereIn('id', $employeeIds)->update(['status' => 'active']);
                $msg = "{$count} employees activated.";
                break;

            case 'deactivate':
                Employee::whereIn('id', $employeeIds)->update(['status' => 'inactive']);
                $msg = "{$count} employees deactivated.";
                break;

            default:
                return redirect()->route('employees.index')->with('error', 'Unknown bulk action.');
        }

        return redirect()->route('employees.index')->with('success', $msg);
    }

    /* ── Update Methods (Edit existing records) ── */

    public function updateStatus(Request $request, Employee $employee, EmployeeStatusHistory $status)
    {
        $this->guardFeature('employment_status');
        if ($status->employee_id !== $employee->id) abort(403);

        $validated = $request->validate([
            'employment_status_id' => 'required|exists:employment_statuses,id',
            'effective_from'       => 'required|date',
            'effective_until'      => 'nullable|date|after_or_equal:effective_from',
            'remarks'              => 'nullable|string|max:500',
        ]);

        $status->update($validated);

        return redirect()->route('employees.edit', $employee)
            ->with('success', 'Employment status updated.');
    }

    public function updateShift(Request $request, Employee $employee, EmployeeShiftAssignment $assignment)
    {
        $this->guardFeature('shift_assignments');
        if ($assignment->employee_id !== $employee->id) abort(403);

        $validated = $request->validate([
            'shift_id'        => 'required|exists:shifts,id',
            'effective_date'  => 'required|date',
            'effective_until' => 'nullable|date|after_or_equal:effective_date',
            'remarks'         => 'nullable|string|max:500',
        ]);

        if (AttendanceChangeRequestService::mustRequest(Auth::user())) {
            return $this->askForAssignment($employee, AttendanceChangeRequest::ASSIGNMENT_UPDATE, $assignment, $validated, $validated['remarks'] ?? null);
        }

        try {
            app(AttendanceChangeService::class)->updateShiftAssignment($assignment, $validated);
        } catch (AttendanceChangeRefused $e) {
            return redirect()->route('employees.edit', $employee)->with('error', $e->getMessage());
        }

        return redirect()->route('employees.edit', $employee)
            ->with('success', 'Shift assignment updated.');
    }

    public function updateRate(Request $request, Employee $employee, EmployeeRate $rate)
    {
        $this->guardFeature('daily_rates');
        if ($rate->employee_id !== $employee->id) abort(403);

        $validated = $request->validate([
            'daily_rate'      => 'required|numeric|min:0|max:999999.99',
            'effective_date'  => 'required|date',
            'effective_until' => 'nullable|date|after_or_equal:effective_date',
            'remarks'         => 'nullable|string|max:500',
        ]);

        $rates = app(RateChangeService::class);
        try {
            if (RateChangeService::mustRequest(Auth::user())) {
                $rates->submit($employee, $validated, Auth::user(), $rate);

                return redirect()->route('employees.edit', $employee)
                    ->with('success', 'Rate change sent for approval. The rate stays as it is until the CEO approves it.');
            }
            $done = $rates->saveDirect($employee, $validated, Auth::user(), $rate);
        } catch (RateChangeRefused $e) {
            return redirect()->route('employees.edit', $employee)->with('error', $e->getMessage());
        }

        return redirect()->route('employees.edit', $employee)
            ->with('success', trim('Daily rate updated. ' . $rates->shortenedText($done['shortened'])));
    }

    public function updateBenefit(Request $request, Employee $employee, EmployeeBenefit $benefit)
    {
        $this->guardFeature('benefits_deductions');
        if ($benefit->employee_id !== $employee->id) abort(403);

        $validated = $request->validate([
            'benefit_type_id' => 'required|exists:benefit_types,id',
            'amount'          => 'required|numeric|min:0|max:999999.99',
            'effective_from'  => 'required|date',
            'effective_until' => 'nullable|date|after_or_equal:effective_from',
            'remarks'         => 'nullable|string|max:500',
        ]);

        $benefit->update($validated);

        return redirect()->route('employees.edit', $employee)
            ->with('success', 'Benefit/deduction updated.');
    }

    public function updateRestDay(Request $request, Employee $employee, RestDayPattern $restday)
    {
        $this->guardFeature('rest_day_pattern');
        if ($restday->employee_id !== $employee->id) abort(403);

        $validated = $request->validate([
            'day_of_week'     => 'required|integer|between:0,6',
            'effective_from'  => 'required|date',
            'effective_until' => 'nullable|date|after_or_equal:effective_from',
            'remarks'         => 'nullable|string|max:500',
        ]);

        $restday->update($validated);

        return redirect()->route('employees.edit', $employee)
            ->with('success', 'Rest day pattern updated.');
    }

    public function updateDayOff(Request $request, Employee $employee, DayOff $dayoff)
    {
        $this->guardFeature('day_off_overrides');
        if ($dayoff->employee_id !== $employee->id) abort(403);

        $validated = $request->validate([
            'off_date' => 'required|date',
            'type'     => 'required|in:day_off,cancel_day_off',
            'remarks'  => 'nullable|string|max:500',
        ]);

        // Both the date the override would move to and the date it is on.
        $refusal = $this->dayOffRefusal($employee, $validated['off_date'])
            ?? $this->dayOffRefusal($employee, $dayoff->off_date->format('Y-m-d'));
        if ($refusal) {
            return redirect()->route('employees.edit', $employee)->with('error', $refusal);
        }

        $dayoff->update($validated);

        return redirect()->route('employees.edit', $employee)
            ->with('success', 'Day off override updated.');
    }

    public function updateCashAdvance(Request $request, Employee $employee, CashAdvance $cashadvance)
    {
        $this->guardFeature('cash_advance');
        if ($cashadvance->employee_id !== $employee->id) abort(403);

        $validated = $request->validate([
            'amount'               => 'required|numeric|min:1|max:999999.99',
            'deduction_per_cutoff' => 'required|numeric|min:0|max:999999.99',
            'date_granted'         => 'required|date',
            'effective_from'       => 'required|date',
            'effective_until'      => 'nullable|date|after_or_equal:effective_from',
            'remarks'              => 'nullable|string|max:500',
            'status'               => 'required|in:active,paid,cancelled',
        ]);

        $cashadvance->update($validated);

        return redirect()->route('employees.edit', $employee)
            ->with('success', 'Cash advance updated.');
    }

    /* ── Active/Inactive Status ── */

    public function addActiveStatus(Request $request, Employee $employee)
    {
        $validated = $request->validate([
            'status'          => 'required|in:active,inactive',
            'effective_from'  => 'required|date',
            'effective_until' => 'nullable|date|after_or_equal:effective_from',
            'remarks'         => 'nullable|string|max:500',
        ]);

        $employee->addActiveStatus($validated);

        return redirect()->route('employees.edit', $employee)
            ->with('success', 'Active/Inactive status added.');
    }

    public function updateActiveStatus(Request $request, Employee $employee, EmployeeActiveStatus $activestatus)
    {
        if ($activestatus->employee_id !== $employee->id) abort(403);

        $validated = $request->validate([
            'status'          => 'required|in:active,inactive',
            'effective_from'  => 'required|date',
            'effective_until' => 'nullable|date|after_or_equal:effective_from',
            'remarks'         => 'nullable|string|max:500',
        ]);

        $activestatus->update($validated);
        EmployeeActiveStatus::syncEmployeeStatus($employee->id);

        return redirect()->route('employees.edit', $employee)
            ->with('success', 'Active/Inactive status updated.');
    }

    public function deleteActiveStatus(Employee $employee, EmployeeActiveStatus $activestatus)
    {
        if ($activestatus->employee_id !== $employee->id) abort(403);
        $activestatus->delete();
        EmployeeActiveStatus::syncEmployeeStatus($employee->id);

        if (request('back_to') === 'missing-status') {
            return $this->undone($employee, "Undone. {$employee->display_name} is active again.");
        }

        return redirect()->route('employees.edit', $employee)
            ->with('success', 'Active/Inactive status removed.');
    }

    /** Back to the Missing Status screen after an Undo there; what else was saved with it stays listed. */
    protected function undone(Employee $employee, string $message)
    {
        $saved = collect(session('missing_status_saved'))->forget($employee->id)->all();

        return redirect()->route('employees.missing-status')->with('success', $message)
            ->with($saved ? ['missing_status_saved' => $saved] : []);
    }

    /* ── Permission Guard ── */

    protected function guardFeature(string $featureKey): void
    {
        $role = Auth::user()->role;
        if (!FeaturePermission::canEdit($role, $featureKey)) {
            abort(403, 'You do not have permission to edit this section.');
        }
    }

    /* ── SIL (Service Incentive Leave) Management ── */

    /**
     * Toggle SIL eligibility for the employee (CEO only).
     */
    public function toggleSilEligibility(Request $request, Employee $employee)
    {
        if (Auth::user()->role !== 'ceo') {
            return back()->with('error', 'Only CEO can toggle SIL eligibility.');
        }
        $employee->update(['sil_eligible' => (bool) $request->boolean('sil_eligible')]);
        return back()->with('success', $employee->sil_eligible ? 'SIL eligibility enabled.' : 'SIL eligibility disabled.');
    }

    /**
     * Set the total SIL balance for a given year (CEO only).
     */
    public function setSilBalance(Request $request, Employee $employee)
    {
        if (Auth::user()->role !== 'ceo') {
            return back()->with('error', 'Only CEO can set SIL balance.');
        }
        $validated = $request->validate([
            'year'       => 'required|integer|min:2000|max:2100',
            'total_days' => 'required|numeric|min:0|max:365',
            'notes'      => 'nullable|string|max:500',
        ]);
        $balance = $employee->getSilBalance($validated['year']);
        $balance->update([
            'total_days' => $validated['total_days'],
            'notes'      => $validated['notes'] ?? $balance->notes,
        ]);
        return back()->with('success', 'SIL balance updated for ' . $validated['year'] . '.');
    }

    /**
     * Manually add a SIL application for a date (CEO only).
     */
    public function addSilApplication(Request $request, Employee $employee)
    {
        if (Auth::user()->role !== 'ceo') {
            return back()->with('error', 'Only CEO can add SIL applications.');
        }
        if (!$employee->sil_eligible) {
            return back()->with('error', 'Enable SIL eligibility first.');
        }
        $validated = $request->validate([
            'sil_date' => 'required|date',
            'reason'   => 'required|string|min:3|max:500',
            // Spec 015: a whole day (1, the default) or a half day (0.5).
            'days'     => 'nullable|numeric|in:1,0.5',
        ]);
        $days = \App\Models\SilApplication::parseDays($validated['days'] ?? null) ?? \App\Models\SilApplication::WHOLE_DAY;
        $year = Carbon::parse($validated['sil_date'])->year;
        if (round($employee->getSilRemainingDays($year), 2) < $days) {
            return back()->with('error', 'No remaining SIL days for ' . $year . '.');
        }
        $exists = \App\Models\SilApplication::where('employee_id', $employee->id)
            ->whereDate('sil_date', $validated['sil_date'])
            ->exists();
        if ($exists) {
            return back()->with('error', 'SIL already applied for that date.');
        }
        \App\Models\SilApplication::create([
            'employee_id' => $employee->id,
            'sil_date'    => $validated['sil_date'],
            'days'        => $days,
            'reason'      => $validated['reason'],
            'applied_by'  => Auth::id(),
        ]);
        return back()->with('success', $days < \App\Models\SilApplication::WHOLE_DAY ? 'Half-day SIL application added.' : 'SIL application added.');
    }

    /**
     * Delete a SIL application (CEO only).
     */
    public function deleteSilApplication(Employee $employee, \App\Models\SilApplication $sil)
    {
        if (Auth::user()->role !== 'ceo') {
            return back()->with('error', 'Only CEO can delete SIL applications.');
        }
        if ($sil->employee_id !== $employee->id) abort(403);
        $sil->delete();
        return back()->with('success', 'SIL application removed.');
    }
}
