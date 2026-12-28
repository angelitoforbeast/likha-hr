<?php

namespace Tests\Feature\NoStatus;

use App\Models\Employee;
use App\Models\PayrollItem;
use App\Services\PayrollService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestDox;

/** Spec 024: a day that no employment status covers is not paid; a cutoff without any status pays nothing. */
class NoPayTest extends NoStatusTestCase
{
    private const HELD = 'The adjustments are kept. They are added when the status is set and this payroll is recomputed.';

    /** Work, overtime, a late day, a regular holiday, SIL, a rest day, benefits and deductions. */
    private function fullCutoff(Employee $employee): void
    {
        $this->worked($employee, '2026-11-12', 60);
        $this->punchedDay($employee, '2026-11-13', ['08:30:00', '14:00:00', '15:00:00', '17:00:00']);
        $this->worked($employee, self::SPECIAL);
        $this->sil($employee, '2026-11-16');
        $this->restDay($employee, '2026-11-15');
        $this->benefit($employee, 'Rice Allowance', 50.00);
        $this->benefit($employee, 'SSS Premium', 300.00);
    }

    /** The saved values without what names the employee or the item. */
    private function pay(PayrollItem $item): array
    {
        return collect($item->getAttributes())->except(['id', 'employee_id', 'created_at', 'updated_at'])->all();
    }

    #[TestDox('S-024.1.1 no status on any day: nothing is paid or deducted, and every day says why, with its punches')]
    public function test_s_024_1_1_no_status_no_pay(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $none = $this->noStatus('970', 'Employee N');
        $this->fullCutoff($none);

        $item = $this->item($none);
        foreach (['base_pay', 'ot_pay', 'total_earnings', 'total_deductions', 'gross_pay', 'adjustments', 'final_pay',
                  'absence_deduction', 'late_deduction', 'early_deduction'] as $field) {
            $this->assertEquals(0, (float) $item->{$field}, $field);
        }
        foreach (['required_mandays', 'days_worked', 'absent_days', 'total_work_minutes', 'total_late_minutes', 'total_overtime_minutes'] as $field) {
            $this->assertEquals(0, $item->{$field}, $field);
        }
        $this->assertSame([], $item->earnings_breakdown);
        $this->assertSame([], $item->deductions_breakdown);

        $this->assertSame(['no_status'], array_values(array_unique($this->types($item))), 'not a silent absence');
        $this->assertCount(15, $item->daily_breakdown);
        $this->assertSame([[self::NO_STATUS]], array_values(array_unique($this->warnings($item), SORT_REGULAR)));
        $this->assertCount(15, $this->warnings($item));
        $this->assertSame('08:30', $this->row($item, '2026-11-13')['time_in']);

        $payslip = $this->payslip($item);
        $this->assertStringContainsString(self::NO_STATUS, $payslip);
        $this->assertStringContainsString('No status', $this->payslipRow($item, '2026-11-13'));
        $csv = $this->actingAs($this->c)->get("/payroll/{$this->nov->id}/export-csv")->assertStatus(200)->streamedContent();
        $this->assertSame(1, substr_count($csv, 'Needs check: ' . self::NO_STATUS));
    }

    #[TestDox('S-024.1.2 after the status is set, a recompute pays what a twin who always had it gets, adjustments included')]
    public function test_s_024_1_2_recompute_pays_everything(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $none = $this->noStatus('970', 'Employee N');
        $twin = $this->statusEmployee('971', 'Employee R', 'Regular', true);
        foreach ([$none, $twin] as $employee) {
            $this->fullCutoff($employee);
            $this->adjustment($employee, 250.00, 'Bonus');
        }
        $this->assertEquals(0, (float) $this->item($none)->final_pay);

        $this->withStatus($none, 'Regular', true, '2026-01-01');
        $item = $this->item($none);
        $this->assertGreaterThan(0, (float) $item->final_pay);
        $this->assertSame($this->pay($this->stored($twin)), $this->pay($item));
        $this->assertEquals(250.00, (float) $item->adjustments);
    }

    #[TestDox('S-024.1.3 adjustments of an unpaid person are held and stay saved, also one saved meanwhile')]
    public function test_s_024_1_3_adjustments_are_held(): void
    {
        $none = $this->noStatus('970', 'Employee N');
        $this->worked($none, '2026-11-12');
        $id = $this->adjustment($none, 250.00, 'Bonus');

        $item = $this->item($none);
        $this->assertEquals(0, (float) $item->adjustments);
        $this->assertEquals(0, (float) $item->final_pay);
        $this->assertSame([], $item->adjustmentLines());
        $this->assertStringContainsString(self::HELD, $this->payslip($item));

        $this->actingAs($this->c)->postJson("/payroll/{$this->nov->id}/adjustment", [
            'payroll_item_id' => $item->id,
            'lines' => [['id' => $id, 'name' => 'Bonus', 'amount' => '250.00'], ['name' => 'Load', 'amount' => '100.00']],
        ])->assertStatus(200)->assertJson(['success' => true, 'adjustments' => '0.00', 'final_pay' => '0.00', 'held' => self::HELD]);
        $item = $this->stored($none);
        $this->assertEquals(0, (float) $item->final_pay);
        $this->assertEquals(350.00, (float) DB::table('payroll_adjustments')->where('employee_id', $none->id)->sum('amount'));

        $this->withStatus($none, 'Regular', true, '2026-01-01');
        $item = $this->item($none);
        $this->assertEquals(350.00, (float) $item->adjustments);
        $this->assertEquals(995.00, (float) $item->final_pay);
        $this->assertStringNotContainsString(self::HELD, $this->payslip($item));
    }

    #[TestDox('S-024.2.1 a gap, a late start and an ended status: only the covered days are paid, the others warn')]
    public function test_s_024_2_1_only_covered_days(): void
    {
        $gap = $this->statusEmployee('970', 'Employee G', 'Regular', true, '2026-01-05', '2026-11-12');
        $this->withStatus($gap, 'Regular', true, '2026-11-18');
        $late = $this->statusEmployee('971', 'Employee L', 'Regular', true, '2026-11-18');
        $ended = $this->statusEmployee('972', 'Employee E', 'Regular', true, '2026-01-05', '2026-11-12');
        $days = ['2026-11-12', '2026-11-16', '2026-11-17', '2026-11-18'];
        foreach ([$gap, $late, $ended] as $employee) {
            foreach ($days as $day) {
                $this->worked($employee, $day);
            }
        }

        foreach ([[$gap, 2, 10], [$late, 1, 8], [$ended, 1, 2]] as [$employee, $paid, $required]) {
            $item = $this->item($employee);
            $this->assertEquals($paid * 645.00, (float) $item->base_pay, $employee->full_name);
            $this->assertEquals($paid * 645.00, (float) $item->final_pay, $employee->full_name);
            $this->assertEquals($paid, $item->days_worked);
            $this->assertSame($required, $item->required_mandays, 'a day without a status is not required');
            $this->assertEquals($required - $paid, $item->absent_days, 'and not absent');
            $row = $this->row($item, '2026-11-16');
            $this->assertSame(['no_status', 'No status', 0], [$row['type'], $row['status'], $row['amount']]);
            $this->assertSame([self::NO_STATUS], $row['warnings']);
            $this->assertSame('08:00', $row['time_in']);
        }
        $this->assertCount(5, $this->warnings($this->stored($gap)));
        $this->assertSame('regular', $this->row($this->stored($gap), '2026-11-18')['type']);
    }

    #[TestDox('S-024.2.2 some paid days: a fixed deduction and a fixed benefit in full, rice only for the paid days')]
    public function test_s_024_2_2_fixed_items(): void
    {
        $employee = $this->statusEmployee('970', 'Employee L', 'Regular', true, '2026-11-18');
        $twin = $this->statusEmployee('971', 'Employee R', 'Regular', true);
        DB::table('benefit_types')->insert(['name' => 'Fixed (test)', 'category' => 'earning', 'unit' => 'per_cutoff', 'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00']);
        foreach ([$employee, $twin] as $e) {
            foreach (['2026-11-17', '2026-11-18', '2026-11-23'] as $day) {
                $this->worked($e, $day);
            }
            $this->benefit($e, 'Rice Allowance', 50.00);
            $this->benefit($e, 'Fixed (test)', 500.00);
            $this->benefit($e, 'SSS Premium', 300.00);
        }

        $item = $this->item($employee);
        $this->assertSame(['Rice Allowance' => 100.00, 'Fixed (test)' => 500.00], $this->earnings($item));
        $this->assertEquals(300.00, (float) $item->total_deductions);
        $this->assertEquals(2 * 645.00 + 600.00 - 300.00, (float) $item->final_pay);
        $this->assertSame($this->cents($item->final_pay) + 69500, $this->cents($this->stored($twin)->final_pay), 'one day and its rice');
    }

    #[TestDox('S-024.2.3 a regular holiday, SIL, a rest day and overtime inside a gap: not paid and not counted')]
    public function test_s_024_2_3_everything_in_a_gap(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $employee = $this->statusEmployee('970', 'Employee G', 'Regular', true, '2026-01-05', '2026-11-15');
        $this->withStatus($employee, 'Regular', true, '2026-11-21');
        $this->sil($employee, '2026-11-16');
        $this->sil($employee, '2026-11-17', 0.5);
        $this->restDay($employee, '2026-11-18');
        $this->worked($employee, self::SPECIAL, 60);
        $this->worked($employee, self::ORDINARY);

        $item = $this->item($employee);
        foreach (['2026-11-16', '2026-11-17', '2026-11-18', self::REGULAR, self::SPECIAL] as $day) {
            $this->assertSame('no_status', $this->row($item, $day)['type'], $day);
        }
        $this->assertSame(10, $item->required_mandays);
        $this->assertSame([], $this->earnings($item));
        $this->assertEquals(0, (float) $item->ot_pay);
        $this->assertEquals(0, $item->total_overtime_minutes);
        $this->assertEquals(645.00, (float) $item->final_pay);
    }

    #[TestDox('S-024.2.4 two rates in the cutoff: the paid days at their own rates')]
    public function test_s_024_2_4_two_rates(): void
    {
        $employee = $this->statusEmployee('970', 'Employee L', 'Regular', true, '2026-11-17');
        DB::table('employee_rates')->where('employee_id', $employee->id)->update(['effective_until' => '2026-11-17']);
        $this->rate($employee, 700.00, '2026-11-18');
        foreach (['2026-11-16', '2026-11-17', '2026-11-18'] as $day) {
            $this->worked($employee, $day);
        }

        $item = $this->item($employee);
        $this->assertEquals(1345.00, (float) $item->final_pay);
        $this->assertSame('no_status', $this->row($item, '2026-11-16')['type']);
    }

    #[TestDox('S-024.2.5 before the start date: not worked is as before without a new warning; worked without a status is not paid')]
    public function test_s_024_2_5_before_the_start_date(): void
    {
        $new = $this->hire('970', 'Employee S', self::START, self::RATE);
        $early = $this->hire('971', 'Employee T', self::START, self::RATE);
        foreach ([$new, $early] as $employee) {
            DB::table('employee_status_history')->where('employee_id', $employee->id)->update(['effective_from' => self::START]);
            $this->shiftFrom($employee, $this->lateLunch, '2026-01-05');
            $this->worked($employee, self::ORDINARY);
        }
        $this->worked($early, '2026-11-16');

        $item = $this->item($new);
        $this->assertSame([], $this->warnings($item));
        $this->assertSame('before_start', $this->row($item, '2026-11-16')['type']);

        $item = $this->item($early);
        $this->assertSame('no_status', $this->row($item, '2026-11-16')['type']);
        $this->assertSame('before_start', $this->row($item, '2026-11-17')['type']);
        $this->assertSame(['2026-11-16' => [self::WORKED_WARNING, self::NO_STATUS]], $this->warnings($item));
        $this->assertEquals(645.00, (float) $item->final_pay);
        $this->assertSame([$early->id => ['2026-11-16']], (new PayrollService())->daysWithoutStatus([$new, $early], '2026-11-11', '2026-11-25'));
    }

    #[TestDox('S-024.3.4 payroll:compare shows the new day type and writes nothing')]
    public function test_s_024_3_4_compare(): void
    {
        $employee = $this->statusEmployee('970', 'Employee N', 'Regular', true);
        $this->worked($employee, '2026-11-18');
        $this->item($employee);
        DB::table('employee_status_history')->where('employee_id', $employee->id)->delete();

        $before = $this->wholeDatabase();
        [$code, $output] = $this->compareCommand($this->nov->id);
        $this->assertSame(0, $code);
        $this->assertSame($before, $this->wholeDatabase());
        $this->assertStringContainsString('final_pay: 645.00 -> 0.00', $output);
        $this->assertStringContainsString('daily_breakdown 2026-11-18 type: regular -> no_status', $output);
    }
}
