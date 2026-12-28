<?php

namespace Tests\Feature\NoStatus;

use App\Models\Employee;
use App\Models\PayrollItem;
use App\Services\PayrollService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Payslip\PayslipTestCase;

/**
 * Fixtures of spec 019, on top of the ones of spec 017 (run Nov 11–25, 2026, the late-lunch
 * shift). Every employee is made up, at a made-up rate of 645.00 since January and with no
 * start date unless the test gives one. noStatus() has no employment status row at all;
 * withStatus() gives one covering row of a named status.
 *
 * Nov 19 and Nov 20, 2026 are a Thursday and a Friday; Nov 23 is a Monday.
 */
abstract class NoStatusTestCase extends PayslipTestCase
{
    protected const MISSING_STATUS = "No employment status on this date, so the holiday is not paid. Set the employee's status.";

    protected const REGULAR = '2026-11-19';
    protected const SPECIAL = '2026-11-20';
    protected const ORDINARY = '2026-11-23';

    protected const RATE = 645.00;
    /** 60 approved minutes at 645.00: 645 / 8 = 80.625 an hour. */
    protected const OT_ORDINARY = 100.78; // × 1.25
    protected const OT_REGULAR = 209.63;  // × 2.6 (spec 018)
    protected const OT_SPECIAL = 136.26;  // × 1.69 (spec 018)

    protected function setUp(): void
    {
        parent::setUp();
        // Only the employees of each test are computed.
        DB::table('employees')->whereIn('id', [$this->e1->id, $this->e2->id, $this->a->id])->update(['status' => 'inactive']);
    }

    /** An employee with no employment status row at all. */
    protected function noStatus(string $zktecoId, string $name): Employee
    {
        $employee = $this->veteran($zktecoId, $name, self::RATE);
        DB::table('employee_status_history')->where('employee_id', $employee->id)->delete();

        return $employee;
    }

    /** An employee whose only employment status row is $status (holiday-eligible or not), from $from. */
    protected function statusEmployee(string $zktecoId, string $name, string $status, bool $eligible, string $from = '2026-01-01', ?string $until = null): Employee
    {
        $employee = $this->noStatus($zktecoId, $name);
        $this->withStatus($employee, $status, $eligible, $from, $until);

        return $employee;
    }

    /** Adds one employment status row of the named status, created with this eligibility when missing. */
    protected function withStatus(Employee $employee, string $status, bool $eligible, string $from, ?string $until = null): int
    {
        $id = DB::table('employment_statuses')->where('name', $status)->value('id');
        if ($id === null) {
            $id = $this->insert('employment_statuses', ['name' => $status, 'holiday_eligible' => $eligible]);
        } else {
            DB::table('employment_statuses')->where('id', $id)->update(['holiday_eligible' => $eligible]);
        }

        return $this->insert('employee_status_history', [
            'employee_id' => $employee->id, 'employment_status_id' => $id, 'effective_from' => $from, 'effective_until' => $until,
        ]);
    }

    /** A full day (480 minutes), with approved overtime when $overtime > 0. */
    protected function worked(Employee $employee, string $date, int $overtime = 0): void
    {
        $this->punchedDay($employee, $date, self::FULL_DAY);
        if ($overtime > 0) {
            $this->approveOvertime($employee, $date, $overtime);
        }
    }

    /** The values the present calculation gives the employee, without saving. */
    protected function values(Employee $employee): array
    {
        $values = (new PayrollService())->calculateRun($this->nov)[$employee->id] ?? null;
        $this->assertNotNull($values);

        return $values;
    }

    /** The employee's item as saved by the last compute of the run (each compute saves new items). */
    protected function stored(Employee $employee): PayrollItem
    {
        $item = PayrollItem::where('payroll_run_id', $this->nov->id)->where('employee_id', $employee->id)->first();
        $this->assertNotNull($item);

        return $item;
    }

    /** @return array<string, string[]> date => warnings, for the rows that have any */
    protected function warnings(PayrollItem $item): array
    {
        return collect($item->daily_breakdown)
            ->filter(fn ($row) => !empty($row['warnings']))
            ->mapWithKeys(fn ($row) => [$row['date'] => $row['warnings']])
            ->all();
    }

    /** @return array<string, float> earning name => amount */
    protected function earnings(PayrollItem $item): array
    {
        return collect($item->earnings_breakdown)->mapWithKeys(fn ($e) => [$e['name'] => (float) $e['amount']])->all();
    }

    protected function cents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
