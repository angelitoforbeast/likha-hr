<?php

namespace App\Services\PayrollExcel;

use App\Models\Employee;
use App\Models\FeaturePermission;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\User;

/**
 * The pages where a difference is fixed (spec 023), each only for a person who may open it.
 * A link is [address, label], or null.
 */
final class FixLinks
{
    /** @var array<string, bool> */
    private array $may = [];

    public function __construct(private User $user, private PayrollRun $run)
    {
    }

    /** Whether the user may open the payroll itself, and so see the pay the site computed. */
    public function seesPay(): bool
    {
        return $this->may('nav_payroll');
    }

    public function calendar(Employee $employee, string $from, string $to): ?array
    {
        return $this->may('nav_attendance_calendar')
            ? [route('attendance-calendar.index', ['date_from' => $from, 'date_to' => $to, 'filter_type' => 'employee', 'employee_id' => $employee->id]), 'Open the calendar']
            : null;
    }

    /** The CEO decides on Approvals; the others see what waits on the calendar. */
    public function approval(Employee $employee, string $from, string $to): ?array
    {
        return $this->user->role === 'ceo'
            ? [route('approvals.index', ['employee_id' => $employee->id, 'date_from' => $from, 'date_to' => $to]), 'Open Approvals']
            : $this->calendar($employee, $from, $to);
    }

    public function rateApproval(Employee $employee): ?array
    {
        return $this->user->role === 'ceo' ? [route('approvals.rates'), 'Open Rate Approvals'] : $this->employee($employee, 'daily-rates', 'Open Daily Rates');
    }

    public function employee(Employee $employee, string $section, string $label): ?array
    {
        return $this->may('nav_employees') ? [route('employees.edit', $employee) . ($section === '' ? '' : "#{$section}"), $label] : null;
    }

    public function holidays(): ?array
    {
        return $this->may('nav_settings_holidays') ? [route('holidays.index'), 'Open the Holiday Calendar'] : null;
    }

    /** The person's row on the run page, with its Edit Adjustments button. */
    public function adjustment(PayrollItem $item): ?array
    {
        return $this->seesPay() ? [route('payroll.show', $this->run) . "#item-row-{$item->id}", 'Open the payroll run'] : null;
    }

    public function run(): ?array
    {
        return $this->seesPay() ? [route('payroll.show', $this->run), 'Open the payroll run'] : null;
    }

    private function may(string $feature): bool
    {
        return $this->may[$feature] ??= FeaturePermission::canAccessNav($this->user->role, $feature);
    }
}
