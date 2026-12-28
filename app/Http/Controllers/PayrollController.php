<?php

namespace App\Http\Controllers;

use App\Models\CutoffRule;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FeaturePermission;
use App\Models\PayrollAdjustment;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Services\MissingStatusService;
use App\Services\PayrollMinutes;
use App\Services\PayrollRunRefused;
use App\Services\PayrollService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PayrollController extends Controller
{
    /**
     * List all payroll runs.
     */
    public function index()
    {
        $runs = PayrollRun::with('creator')
            ->withCount('items')
            ->orderByDesc('created_at')
            ->paginate(15);

        return view('payroll.index', compact('runs'));
    }

    /**
     * Show create payroll run form.
     */
    public function create()
    {
        $cutoffRules = CutoffRule::all();
        $draft = session('existing_draft') ? PayrollRun::withCount('items')->find(session('existing_draft')) : null;
        return view('payroll.create', compact('cutoffRules', 'draft'));
    }

    /**
     * Store and compute a new payroll run.
     */
    public function store(Request $request)
    {
        $request->validate([
            'cutoff_start' => 'required|date',
            'cutoff_end'   => 'required|date|after_or_equal:cutoff_start',
        ]);

        if (!PayrollAdjustment::ready()) {
            return back()->withInput()->with('error', PayrollAdjustment::NOT_READY);
        }

        // Spec 023: a second draft of a cutoff is asked first, so copies do not pile up.
        if (!$request->boolean('another')) {
            $draft = PayrollRun::where('status', 'draft')->whereDate('cutoff_start', Carbon::parse($request->cutoff_start)->format('Y-m-d'))
                ->whereDate('cutoff_end', Carbon::parse($request->cutoff_end)->format('Y-m-d'))->orderByDesc('id')->first();
            if ($draft) {
                return redirect()->route('payroll.create')->withInput($request->only('cutoff_start', 'cutoff_end'))->with('existing_draft', $draft->id);
            }
        }

        $run = PayrollRun::create([
            'cutoff_start' => $request->cutoff_start,
            'cutoff_end'   => $request->cutoff_end,
            'created_by'   => Auth::id(),
            'status'       => 'draft',
        ]);

        $service = new PayrollService();
        try {
            $service->computePayroll($run);
        } catch (PayrollRunRefused $e) {
            return $this->refused($run, $e);
        }

        $role = Auth::user()->role;
        if (FeaturePermission::canAccessNav($role, 'nav_payroll')) {
            return redirect()->route('payroll.show', $run)
                ->with('success', 'Payroll run created and computed successfully.');
        }

        // Without the payroll itself, the next step is the check, never the pay.
        return FeaturePermission::canCheckPayrollExcel($role)
            ? redirect()->route('payroll.check-excel', $run)->with('success', 'Payroll run created. Upload the payroll Excel to check it.')
            : redirect()->route('payroll.index')->with('success', 'Payroll run created.');
    }

    /**
     * Show payroll run details with optional department filter.
     */
    public function show(Request $request, PayrollRun $run)
    {
        $departments = Department::orderBy('name')->get();

        $query = PayrollItem::with(['employee', 'employee.department'])
            ->where('payroll_run_id', $run->id);

        // Department filter
        if ($request->filled('department_id')) {
            $query->whereHas('employee', function ($q) use ($request) {
                $q->where('department_id', $request->department_id);
            });
        }

        // Search by employee name
        if ($request->filled('search_name')) {
            $search = $request->search_name;
            $query->whereHas('employee', function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%");
            });
        }

        // Sort by department name (A-Z), then employee display name (A-Z within department).
        // Employees without a department fall to the end under "(No department)".
        $items = $query->get()->sortBy(function ($item) {
            $dept = $item->employee?->department?->name ?: 'zzz_no_department';
            $name = $item->employee?->actual_name ?: $item->employee?->full_name ?: '';
            return mb_strtolower($dept) . '|' . mb_strtolower($name);
        })->values();
        $minutes = $this->minutesOf($items);

        $totals = [
            'required_mandays'       => $items->sum('required_mandays'),
            'days_worked'            => $items->sum('days_worked'),
            'absent_days'            => $items->sum('absent_days'),
            'total_work_minutes'     => $items->sum('total_work_minutes'),
            'total_days_decimal'     => $items->sum('total_days_decimal'),
            'total_late_minutes'     => $minutes->sum('late'),
            'total_early_minutes'    => $minutes->sum('undertime'),
            'missing_punch_minutes'  => $minutes->sum('missing'),
            'total_overtime_minutes' => $items->sum('total_overtime_minutes'),
            'base_pay'               => $items->sum('base_pay'),
            'late_deduction'         => $items->sum('late_deduction'),
            'early_deduction'        => $items->sum('early_deduction'),
            'absence_deduction'      => $items->sum('absence_deduction'),
            'total_earnings'         => $items->sum('total_earnings'),
            'total_deductions'       => $items->sum('total_deductions'),
            'gross_pay'              => $items->sum('gross_pay'),
            'adjustments'            => $items->sum('adjustments'),
            'final_pay'              => $items->sum('final_pay'),
        ];

        // Attendance requests still waiting for the CEO inside this run's period. Finalizing
        // locks these dates, after which they can no longer be approved: say so, do not block.
        $pendingRequests = $run->isFinal() ? 0 : \App\Models\AttendanceChangeRequest::pendingEntryCount(
            $run->cutoff_start->format('Y-m-d'),
            $run->cutoff_end->format('Y-m-d')
        );

        // Spec 024: who is not paid because no employment status covers the days. It warns;
        // finalize stays allowed.
        $withoutStatus = $run->isFinal() ? null : $this->withoutStatusOf($run);

        // The edit modal works on the master lines (not the snapshot), so it always shows what
        // a save will change; names used before are offered while typing.
        $adjustmentsReady = PayrollAdjustment::ready();
        $canEdit = $adjustmentsReady && !$run->isFinal();
        $adjustmentLines = !$canEdit ? collect() : PayrollAdjustment::linesForCutoff(
            $run->cutoff_start->format('Y-m-d'),
            $run->cutoff_end->format('Y-m-d')
        )->map(fn ($rows) => PayrollAdjustment::forModal($rows));
        $adjustmentNames = $canEdit ? PayrollAdjustment::nameSuggestions() : collect();

        return view('payroll.show', compact('run', 'items', 'minutes', 'totals', 'departments', 'pendingRequests', 'withoutStatus', 'adjustmentsReady', 'canEdit', 'adjustmentLines', 'adjustmentNames'));
    }

    /**
     * Finalize a payroll run.
     */
    public function finalize(PayrollRun $run)
    {
        if ($run->isFinal()) {
            return back()->with('error', 'This payroll run is already finalized.');
        }

        try {
            // Tried again when the database gives up on it (a deadlock on the date locks).
            $lockedCount = \DB::transaction(fn () => $this->finalizeLocked((new PayrollService())->lockDraft($run)), 3);
        } catch (PayrollRunRefused $e) {
            return $this->refused($run, $e);
        }

        return back()->with('success', "Payroll run finalized. Attendance for {$lockedCount} date(s) auto-locked.");
    }

    /** Make a locked draft final and lock its dates, all or nothing. Returns how many dates. */
    private function finalizeLocked(PayrollRun $run): int
    {
        $run->update(['status' => 'final']);

        // Auto-lock every date in the payroll cutoff so attendance edits are frozen.
        // Anyone opening those dates in the attendance calendar will see them as locked.
        $period = \Carbon\CarbonPeriod::create($run->cutoff_start, $run->cutoff_end);
        $lockedCount = 0;
        foreach ($period as $day) {
            \App\Models\AttendanceDateLock::updateOrCreate(
                ['lock_date' => $day->format('Y-m-d')],
                [
                    'locked_by' => Auth::id(),
                    'reason'    => 'Auto-locked when Payroll Run #' . $run->id . ' was finalized.',
                    'source'    => 'payroll_final',
                    'locked_at' => now(),
                ]
            );
            $lockedCount++;
        }

        return $lockedCount;
    }

    /** Say why nothing was changed; a deleted run has no page to go back to. */
    private function refused(PayrollRun $run, PayrollRunRefused $e)
    {
        $to = PayrollRun::whereKey($run->id)->exists() ? back() : redirect()->route('payroll.index');

        return $to->with('error', $e->getMessage());
    }

    /**
     * Save the adjustment lines of one payroll item: the request carries the whole set of
     * lines for that employee and cutoff ({id?, name, amount}); lines left out are removed.
     *
     * Dual-write:
     *   1. Master payroll_adjustments (source of truth, one row per line, keyed by
     *      employee + cutoff — survives run deletion and recompute). Each create, update
     *      and delete goes through the model so the audit log records who, when, old → new.
     *   2. payroll_items snapshot for THIS run (immediate feedback)
     * Other runs' snapshots are left alone; a Recompute is needed for
     * them to pick up the new master lines.
     */
    public function saveAdjustment(Request $request, PayrollRun $run)
    {
        if ($run->isFinal()) {
            return response()->json(['success' => false, 'message' => 'Payroll run is finalized. Cannot edit.'], 403);
        }
        if (!PayrollAdjustment::ready()) {
            return response()->json(['success' => false, 'message' => PayrollAdjustment::NOT_READY], 503);
        }

        $request->validate([
            'payroll_item_id' => 'required|integer',
            'lines'           => 'present|array|max:' . PayrollAdjustment::MAX_LINES,
            'lines.*'         => 'array',
            'lines.*.id'      => 'nullable|integer|distinct',
            // A name is one line of visible text on a payslip and in a CSV header: no control or
            // invisible formatting characters (bidi overrides, zero-width, line separators) and at
            // least one character that is not a space.
            'lines.*.name'    => ['bail', 'required', 'string', 'max:' . PayrollAdjustment::MAX_NAME, 'not_regex:/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', 'regex:/[^\p{Z}\s]/u'],
            // At most 7 whole digits: longer numbers would overflow when turned into centavos.
            'lines.*.amount'  => ['bail', 'required', 'numeric', 'regex:/^[+-]?\d{1,7}(\.\d{1,2})?$/', function ($attribute, $value, $fail) {
                $cents = PayrollAdjustment::toCents($value);
                if ($cents === 0) {
                    $fail('An adjustment line cannot be zero.');
                } elseif (abs($cents) > PayrollAdjustment::MAX_AMOUNT_CENTS) {
                    $fail('An adjustment line cannot be more than ₱1,000,000.00 either way.');
                }
            }],
        ], [
            'lines.*.name.required' => 'Every line needs a name.',
            'lines.*.name.max'      => 'A line name can be at most ' . PayrollAdjustment::MAX_NAME . ' characters.',
            'lines.*.name.regex'    => 'A line name must be a single line of text.',
            'lines.*.name.not_regex' => 'A line name must be a single line of text, without invisible characters.',
            'lines.*.amount.regex'  => 'An amount can have at most 2 decimals.',
        ]);

        $item = PayrollItem::where('id', $request->payroll_item_id)
            ->where('payroll_run_id', $run->id)
            ->firstOrFail();

        $cutoffStart = $run->cutoff_start->format('Y-m-d');
        $cutoffEnd   = $run->cutoff_end->format('Y-m-d');
        $wanted = collect($request->input('lines'))->map(fn ($line) => [
            'id'     => isset($line['id']) ? (int) $line['id'] : null,
            'name'   => trim((string) $line['name']),
            'amount' => number_format(PayrollAdjustment::toCents($line['amount']) / 100, 2, '.', ''),
        ]);

        $result = \DB::transaction(function () use ($run, $item, $cutoffStart, $cutoffEnd, $wanted) {
            // Read again under a lock: the run may have been finalized, or recomputed, meanwhile.
            abort_if(PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail()->isFinal(), 403, 'Payroll run is finalized. Cannot edit.');
            $item = PayrollItem::whereKey($item->id)->lockForUpdate()->firstOrFail();

            $existing = PayrollAdjustment::where('employee_id', $item->employee_id)
                ->whereDate('cutoff_start', $cutoffStart)
                ->whereDate('cutoff_end', $cutoffEnd)
                ->where('amount', '!=', 0)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // A line id must be one of this employee's lines in this cutoff, never another's.
            $foreign = $wanted->pluck('id')->filter()->reject(fn ($id) => $existing->has($id));
            if ($foreign->isNotEmpty()) {
                return null;
            }

            $keptIds = $wanted->pluck('id')->filter()->all();
            foreach ($existing as $id => $row) {
                if (!in_array($id, $keptIds, true)) {
                    $row->delete();
                }
            }
            foreach ($wanted as $line) {
                if ($line['id'] !== null) {
                    $row = $existing[$line['id']];
                    // The old note named the line before it was itemized; once renamed it no longer applies.
                    if ($line['name'] !== $row->lineName()) {
                        $row->notes = null;
                    }
                    $row->fill(['name' => $line['name'], 'amount' => $line['amount']])->save();
                } else {
                    PayrollAdjustment::create([
                        'employee_id'  => $item->employee_id,
                        'cutoff_start' => $cutoffStart,
                        'cutoff_end'   => $cutoffEnd,
                        'name'         => $line['name'],
                        'amount'       => $line['amount'],
                    ]);
                }
            }

            $rows = PayrollAdjustment::rowsFor($item->employee_id, $cutoffStart, $cutoffEnd);
            // Spec 024: held while no employment status covers the cutoff; a recompute after the
            // status is set adds them.
            $held = PayrollItem::notPaidWithoutStatus($item->daily_breakdown);
            $lines = $held ? null : PayrollAdjustment::snapshot($rows);
            $adjustments = PayrollAdjustment::sumOf($lines);

            // Final Pay = Gross Pay + Earnings - Deductions + Adjustments
            $finalPay = round(
                (float) $item->gross_pay
                + (float) $item->total_earnings
                - (float) $item->total_deductions
                + $adjustments,
                2
            );

            // Snapshot this run's payroll_item (other runs untouched)
            $item->update([
                'adjustments'      => $adjustments,
                'adjustment_lines' => $lines,
                'final_pay'        => max(0, $finalPay),
                'notes'            => PayrollAdjustment::notesFor($rows),
            ]);

            return ['rows' => $rows, 'adjustments' => $adjustments, 'final_pay' => max(0, $finalPay), 'held' => $held && PayrollAdjustment::snapshot($rows) !== null];
        });

        if ($result === null) {
            return response()->json([
                'success' => false,
                'message' => 'A line does not belong to this employee and cutoff. Reload the page and try again.',
            ], 422);
        }

        return response()->json([
            'success'     => true,
            'adjustments' => number_format($result['adjustments'], 2, '.', ''),
            'final_pay'   => number_format($result['final_pay'], 2),
            'lines'       => PayrollAdjustment::forModal($result['rows']),
            'held'        => $result['held'] ? PayrollService::ADJUSTMENTS_HELD : null,
        ]);
    }

    /**
     * Recompute every payroll item in a draft run.
     *
     * CEO-only. Finalized runs are refused so historical snapshots stay
     * immutable. The master payroll_adjustments table is queried inside
     * PayrollService::computeForEmployee — so this refresh picks up the
     * current master values without the CEO having to click each item.
     *
     * An old draft (spec 024) that would lose pay for days without an employment status is
     * not touched at first: the page shows who, and the recompute runs when exactly that list
     * comes back confirmed.
     */
    public function recompute(Request $request, PayrollRun $run)
    {
        $user = Auth::user();
        if (!$user || $user->role !== 'ceo') {
            abort(403, 'Only the CEO can recompute a payroll run.');
        }
        if ($run->isFinal()) {
            return back()->with('error', 'Finalized payroll runs cannot be recomputed.');
        }
        if (!PayrollAdjustment::ready()) {
            return back()->with('error', PayrollAdjustment::NOT_READY);
        }

        $service = new PayrollService();
        $losses = $run->isOldDraft() ? $service->lossesWithoutStatus($run) : [];
        $key = sha1((string) json_encode($losses));
        if ($losses && $request->input('confirmed') !== $key) {
            return redirect()->route('payroll.show', $run)->with('recomputeQuestion', [
                'key'    => $key,
                'people' => array_map(fn ($loss) => ['dates' => self::dateRanges($loss['dates'])] + $loss, $losses),
            ]);
        }

        try {
            $service->computePayroll($run);
        } catch (PayrollRunRefused $e) {
            return $this->refused($run, $e);
        }

        return back()->with('success', 'Payroll run recomputed. Master adjustments were re-applied to each item snapshot.');
    }

    /**
     * Show individual payslip for an employee in a payroll run.
     */
    public function payslip(PayrollRun $run, PayrollItem $item)
    {
        if ($item->payroll_run_id !== $run->id) {
            abort(404);
        }

        $item->load(['employee', 'employee.department']);

        return view('payroll.payslip', compact('run', 'item'));
    }

    /**
     * Export payroll run as CSV.
     */
    public function exportCsv(PayrollRun $run): StreamedResponse
    {
        $items = PayrollItem::with(['employee', 'employee.department'])
            ->where('payroll_run_id', $run->id)
            ->get()
            ->sortBy(function ($item) {
                $dept = $item->employee?->department?->name ?: 'zzz_no_department';
                $name = $item->employee?->actual_name ?: $item->employee?->full_name ?: '';
                return mb_strtolower($dept) . '|' . mb_strtolower($name);
            })
            ->values();

        $filename = "payroll_run_{$run->id}_{$run->cutoff_start->format('Ymd')}_{$run->cutoff_end->format('Ymd')}.csv";

        // One column per distinct adjustment line name in the run, between Gross Pay and the
        // Adjustments total; an employee's lines of the same name are added together.
        // Names are compared strictly: "1" and "1.0" are two different lines.
        $lineNames = $items->flatMap(fn ($item) => array_column($item->adjustmentLines(), 'name'))
            ->map(fn ($name) => (string) $name)
            ->unique(null, true)
            ->sort(fn ($a, $b) => strcasecmp($a, $b) ?: strcmp($a, $b))
            ->values()
            ->all();
        $leading = [
            'Employee', 'Department', 'Daily Rate',
            'Req. Mandays', 'Days Worked', 'Absent Days',
            'Late Min', 'Early Min',
            'Basic Pay', 'Late Ded.', 'Early Ded.', 'Absence Ded.',
            'Earnings', 'Deductions',
            'Gross Pay',
        ];
        $trailing = ['Adjustments', 'Final Pay', 'Notes'];
        // A line named like a fixed column gets a suffix, so no header appears twice.
        $fixed = array_map('mb_strtolower', array_merge($leading, $trailing));
        $lineHeaders = array_map(
            fn ($name) => in_array(mb_strtolower($name), $fixed, true) ? $name . ' (adjustment)' : $name,
            $lineNames
        );

        return response()->streamDownload(function () use ($items, $lineNames, $leading, $lineHeaders, $trailing) {
            $handle = fopen('php://output', 'w');
            // No escape character: PHP's default backslash would let a name like x\" end its cell.
            fputcsv($handle, array_map([self::class, 'csvText'], array_merge($leading, $lineHeaders, $trailing)), ',', '"', '');

            foreach ($items as $item) {
                $minutes = PayrollMinutes::of($item);
                [$lateMinutes, $earlyMinutes, $lateDeduction, $earlyDeduction] = $minutes->csvColumns();
                $byName = [];
                foreach ($item->adjustmentLines() as $line) {
                    $byName[$line['name']] = ($byName[$line['name']] ?? 0) + PayrollAdjustment::toCents($line['amount']);
                }
                $lineCells = array_map(
                    fn ($name) => isset($byName[$name]) ? number_format($byName[$name] / 100, 2) : '',
                    $lineNames
                );

                fputcsv($handle, array_merge([
                    self::csvText($item->employee->display_name ?? ''),
                    self::csvText($item->employee->department->name ?? '—'),
                    number_format($item->daily_rate, 2),
                    $item->required_mandays,
                    $item->days_worked,
                    $item->absent_days,
                    $lateMinutes,
                    $earlyMinutes,
                    number_format($item->base_pay, 2),
                    number_format($lateDeduction, 2),
                    number_format($earlyDeduction, 2),
                    number_format($item->absence_deduction ?? 0, 2),
                    number_format($item->total_earnings ?? 0, 2),
                    number_format($item->total_deductions ?? 0, 2),
                    number_format($item->gross_pay ?? 0, 2),
                ], $lineCells, [
                    number_format($item->adjustments, 2),
                    number_format($item->final_pay, 2),
                    self::csvText($minutes->csvNotes()),
                ]), ',', '"', '');
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
        ]);
    }

    /**
     * Text typed by staff (names, notes) goes into the CSV as text, never as a formula: a cell
     * starting with =, +, -, @, tab or carriage return would be run by a spreadsheet when opened.
     */
    private static function csvText(?string $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    /**
     * Delete a payroll run and all its items. CEO only.
     */
    public function destroy(PayrollRun $run)
    {
        $user = Auth::user();
        if (!$user || $user->role !== 'ceo') {
            abort(403, 'Only CEO can delete payroll runs.');
        }

        $runId = $run->id;
        $run->items()->delete();
        $run->delete();

        return redirect()->route('payroll.index')
            ->with('success', "Payroll Run #{$runId} has been deleted.");
    }

    /**
     * Export payroll run as a basic PDF (print-friendly HTML).
     */
    public function exportPdf(PayrollRun $run)
    {
        $items = PayrollItem::with(['employee', 'employee.department'])
            ->where('payroll_run_id', $run->id)
            ->get()
            ->sortBy(function ($item) {
                $dept = $item->employee?->department?->name ?: 'zzz_no_department';
                $name = $item->employee?->actual_name ?: $item->employee?->full_name ?: '';
                return mb_strtolower($dept) . '|' . mb_strtolower($name);
            })
            ->values();

        $totals = [
            'base_pay'           => $items->sum('base_pay'),
            'absence_deduction'  => $items->sum('absence_deduction'),
            'late_deduction'     => $items->sum('late_deduction'),
            'early_deduction'    => $items->sum('early_deduction'),
            'total_earnings'     => $items->sum('total_earnings'),
            'total_deductions'   => $items->sum('total_deductions'),
            'gross_pay'          => $items->sum('gross_pay'),
            'adjustments'        => $items->sum('adjustments'),
            'final_pay'          => $items->sum('final_pay'),
        ];

        $minutes = $this->minutesOf($items);

        return view('payroll.pdf', compact('run', 'items', 'minutes', 'totals'));
    }

    /**
     * The employees of the run (whatever the list's filters) who are not paid for days that no
     * employment status covers (spec 024), by name. "missing" goes by the statuses of this
     * moment, each with the page where it is fixed: the Missing Status screen for someone
     * without a status today, when this user may open it (spec 022), else the employee page.
     * "changed" are the ones whose stored days say something else: a status changed after the
     * compute, or the draft is from before spec 024. Only a recompute makes the two agree.
     *
     * @return array{missing: \Illuminate\Support\Collection, changed: \Illuminate\Support\Collection, notice: string, changedNotice: string}
     */
    private function withoutStatusOf(PayrollRun $run): array
    {
        [$from, $to] = [$run->cutoff_start->format('Y-m-d'), $run->cutoff_end->format('Y-m-d')];
        $items = PayrollItem::with('employee')->where('payroll_run_id', $run->id)->get(['id', 'employee_id', 'daily_breakdown'])
            ->filter(fn (PayrollItem $item) => $item->employee !== null)
            ->sortBy(fn (PayrollItem $item) => mb_strtolower($item->employee->display_name));
        $found = (new PayrollService())->daysWithoutStatus($items->pluck('employee'), $from, $to);

        $user = Auth::user();
        $onScreen = MissingStatusService::maySetStatus($user) || MissingStatusService::maySetInactive($user)
            ? Employee::missingStatus()->whereIn('id', array_keys($found))->pluck('id')->all()
            : [];

        $missing = $items->filter(fn (PayrollItem $item) => isset($found[$item->employee_id]))->map(function (PayrollItem $item) use ($found, $onScreen, $from, $to) {
            $dates = $found[$item->employee_id];
            $first = max($from, \App\Models\EmployeeActiveStatus::startDateFor($item->employee_id) ?? $from);
            $whole = count(array_filter($dates, fn ($date) => $date >= $first)) === max(0, (int) Carbon::parse($first)->diffInDays(Carbon::parse($to), false) + 1);

            return [
                'name'  => $item->employee->display_name,
                'whole' => $whole,
                'dates' => $whole ? 'whole cutoff' : self::dateRanges($dates),
                'fix'   => in_array($item->employee_id, $onScreen, true)
                    ? route('employees.missing-status') . '#employee-' . $item->employee_id
                    : route('employees.edit', $item->employee_id) . '#employment-status',
            ];
        })->values();

        $changed = $items->filter(function (PayrollItem $item) use ($found) {
            $rows = array_filter(PayrollItem::dayRows($item->daily_breakdown), fn ($row) => ($row['type'] ?? null) === 'no_status');

            return array_values(array_column($rows, 'date')) !== ($found[$item->employee_id] ?? []);
        })->map(fn (PayrollItem $item) => $item->employee->display_name)->values();

        $count = $missing->count();
        $whole = $missing->where('whole', true)->count();
        $who = $count . ($count === 1 ? ' employee has' : ' employees have') . ' no employment status';

        return [
            'missing' => $missing,
            'changed' => $changed,
            'notice'  => match (true) {
                $count === 0      => '',
                $whole === $count => "{$who}, so they are not paid in this payroll.",
                default           => "{$who} on some " . ($whole > 0 ? 'or all ' : '') . 'days of this payroll, so those days are not paid.',
            },
            'changedNotice' => $changed->isEmpty() ? '' : 'The pay of ' . $changed->count() . ($changed->count() === 1 ? ' employee does' : ' employees do')
                . ' not match their employment status yet. When the status is right, recompute this payroll.',
        ];
    }

    /** Dates in order as "Nov 11, Nov 13 to Nov 15". */
    private static function dateRanges(array $dates): string
    {
        $ranges = [];
        foreach ($dates as $date) {
            $last = array_key_last($ranges);
            if ($last !== null && Carbon::parse($ranges[$last][1])->addDay()->format('Y-m-d') === $date) {
                $ranges[$last][1] = $date;
            } else {
                $ranges[] = [$date, $date];
            }
        }
        $shown = fn (string $date) => Carbon::parse($date)->format('M j');

        return implode(', ', array_map(fn ($r) => $r[0] === $r[1] ? $shown($r[0]) : $shown($r[0]) . ' to ' . $shown($r[1]), $ranges));
    }

    /** @return \Illuminate\Support\Collection<int, PayrollMinutes> the minutes of each item, by its id */
    private function minutesOf(\Illuminate\Support\Collection $items): \Illuminate\Support\Collection
    {
        return $items->mapWithKeys(fn (PayrollItem $item) => [$item->id => PayrollMinutes::of($item)]);
    }
}
