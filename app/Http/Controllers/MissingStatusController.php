<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmploymentStatus;
use App\Services\MissingStatusRefused;
use App\Services\MissingStatusService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The Missing Status screen (spec 022): active employees without an employment status today. */
class MissingStatusController extends Controller
{
    public function __construct(protected MissingStatusService $missing)
    {
    }

    public function index(Request $request)
    {
        $maySetStatus = MissingStatusService::maySetStatus($request->user());
        $maySetInactive = MissingStatusService::maySetInactive($request->user());
        abort_unless($maySetStatus || $maySetInactive, 403, 'You do not have permission to edit this section.');

        // Kept for one more request, so that an Undo can show the rest of the list again.
        $request->session()->keep('missing_status_saved');

        [$longAway, $recent] = $this->missing->employees()->partition('long_away');

        return view('employees.missing-status', [
            'recent'         => $recent,
            'longAway'       => $longAway,
            'statuses'       => EmploymentStatus::orderBy('sort_order')->get(),
            'maySetStatus'   => $maySetStatus,
            'maySetInactive' => $maySetInactive,
            'yesterday'      => now()->subDay()->toDateString(),
        ]);
    }

    /** One employee: a status and its first day. */
    public function giveStatus(Request $request, Employee $employee): RedirectResponse
    {
        abort_unless(MissingStatusService::maySetStatus($request->user()), 403, 'You do not have permission to edit this section.');

        $saved = $errors = $settled = [];
        try {
            $row = $this->missing->giveStatus($employee->id, $request->input("status.{$employee->id}"), $request->input("since.{$employee->id}"));
            $saved[$employee->id] = [
                'name' => $employee->display_name,
                'text' => "{$employee->display_name} is {$row->employmentStatus->name} since " . MissingStatusService::shown($row->effective_from) . '.'
                    . rtrim(' ' . $this->missing->lostBefore($employee, $row->effective_from->format('Y-m-d'))),
                'undo' => route('employees.delete-status', [$employee, $row]),
            ];
        } catch (MissingStatusRefused $e) {
            $e->settled ? $settled[] = $e->getMessage() : $errors[$employee->id] = "{$employee->display_name}: {$e->getMessage()}";
        }

        return $this->back($request, $saved, $errors, $settled);
    }

    /** One or several employees who do not work here, each with an own last day. */
    public function setInactive(Request $request): RedirectResponse
    {
        abort_unless(MissingStatusService::maySetInactive($request->user()), 403, 'You do not have permission to edit this section.');

        $ids = array_unique(array_map('intval', array_filter((array) $request->input('employees'), 'is_scalar')));
        if (!$ids) {
            return redirect()->route('employees.missing-status')->withInput()->with('error', 'Tick at least one employee first.');
        }

        $saved = $errors = $settled = [];
        // One at a time: a day that is refused does not hold up the others.
        foreach (Employee::whereIn('id', $ids)->orderBy('full_name')->get() as $employee) {
            try {
                $row = $this->missing->setInactive($employee->id, $request->input("last_day.{$employee->id}"));
                $lastDay = $request->input("last_day.{$employee->id}");
                $saved[$employee->id] = [
                    'name' => $employee->display_name,
                    'text' => "{$employee->display_name} is now inactive." . ($lastDay ? ' Last day: ' . MissingStatusService::shown($lastDay) . '.' : ''),
                    'undo' => route('employees.delete-active-status', [$employee, $row]),
                ];
            } catch (MissingStatusRefused $e) {
                $e->settled ? $settled[] = $e->getMessage() : $errors[$employee->id] = "{$employee->display_name}: {$e->getMessage()}";
            }
        }

        return $this->back($request, $saved, $errors, $settled);
    }

    /** Back to the screen with what was saved and what was not. What was typed in the other rows stays. */
    protected function back(Request $request, array $saved, array $errors, array $settled): RedirectResponse
    {
        $address = route('employees.missing-status');
        if (count($errors) === 1 && !$saved) {
            $address .= '#employee-' . array_key_first($errors);
        }

        $response = redirect()->to($address)
            ->withInput($request->only(['status', 'since', 'last_day', 'ticked']))
            ->with($settled ? ['warning' => implode(' ', $settled)] : [])
            ->with($saved ? ['missing_status_saved' => $saved] : []);

        // The rows are named row.<employee id>: the page shows each message in its row.
        return $errors
            ? $response->withErrors(collect($errors)->mapWithKeys(fn ($message, $id) => ["row.{$id}" => $message])->all())
            : $response;
    }
}