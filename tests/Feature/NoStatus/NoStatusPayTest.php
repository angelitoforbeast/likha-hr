<?php

namespace Tests\Feature\NoStatus;

use App\Services\ScheduleResolver;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * S-019: a date without a covering employment status row is not holiday-eligible, and the
 * payroll day row of a holiday without one says so.
 */
class NoStatusPayTest extends NoStatusTestCase
{
    #[TestDox('S-019-1 regular holiday not worked, no status rows: no holiday pay, the day is absent and shows the warning')]
    public function test_s_019_1_regular_holiday_not_worked(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $none = $this->noStatus('970', 'Employee N');
        $reg = $this->statusEmployee('971', 'Employee R', 'Regular', true);
        foreach ([$none, $reg] as $employee) {
            $this->worked($employee, '2026-11-18');
            $this->worked($employee, self::SPECIAL);
        }

        $item = $this->item($none);
        $twin = $this->item($reg);

        $row = $this->row($item, self::REGULAR);
        $this->assertSame('absent', $row['type']);
        $this->assertEquals(0, $row['amount']);
        $this->assertSame([self::REGULAR => [self::MISSING_STATUS]], $this->warnings($item));
        $this->assertSame([], $this->earnings($item), 'no holiday pay');

        $this->assertSame('holiday_not_worked', $this->row($twin, self::REGULAR)['type']);
        $this->assertSame([], $this->warnings($twin));
        $this->assertSame(['Holiday Pay (Regular)' => 645.00], $this->earnings($twin));

        $this->assertSame($this->cents($twin->final_pay) - 64500, $this->cents($item->final_pay), 'the holiday pay is all that is missing');
        $this->assertSame($this->cents($twin->absence_deduction) + 64500, $this->cents($item->absence_deduction), 'the day is absent');

        // Shown like the other warnings: on the payslip, and as "Needs check" in the CSV.
        $this->assertStringContainsString(self::MISSING_STATUS, $this->payslip($this->stored($none)));
        $this->assertStringContainsString(self::MISSING_STATUS, $this->payslipRow($this->stored($none), self::REGULAR));
        $this->assertStringNotContainsString(self::MISSING_STATUS, $this->payslip($this->stored($reg)));
        $csv = $this->actingAs($this->c)->get("/payroll/{$this->nov->id}/export-csv")->assertStatus(200)->streamedContent();
        $this->assertSame(1, substr_count($csv, 'Needs check: ' . self::MISSING_STATUS));
    }

    #[TestDox('S-019-2 regular holiday worked, no status rows: paid as an ordinary day, OT at 1.25, the warning shown')]
    public function test_s_019_2_regular_holiday_worked(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $none = $this->noStatus('970', 'Employee N');
        $reg = $this->statusEmployee('971', 'Employee R', 'Regular', true);
        foreach ([$none, $reg] as $employee) {
            $this->worked($employee, self::REGULAR, 60);
        }

        $item = $this->item($none);
        $twin = $this->item($reg);

        $row = $this->row($item, self::REGULAR);
        $this->assertSame('regular', $row['type']);
        $this->assertEquals(645.00, $row['amount']);
        $this->assertEquals(1.25, $row['ot_multiplier']);
        $this->assertEquals(self::OT_ORDINARY, $row['ot_amount']);
        $this->assertEquals(self::OT_ORDINARY, (float) $item->ot_pay);
        $this->assertSame([self::REGULAR => [self::MISSING_STATUS]], $this->warnings($item));
        $this->assertSame([], $this->earnings($item), 'no 2.00 premium');

        $this->assertSame('holiday', $this->row($twin, self::REGULAR)['type']);
        $this->assertEquals(2.6, $this->row($twin, self::REGULAR)['ot_multiplier']);
        $this->assertSame(['Regular Holiday Pay (Double Pay Premium)' => 645.00], $this->earnings($twin));
        $this->assertSame([], $this->warnings($twin));

        // 645.00 premium + (209.63 - 100.78) overtime
        $this->assertSame($this->cents($twin->final_pay) - 75385, $this->cents($item->final_pay));
        $this->assertSame($this->cents($twin->base_pay), $this->cents($item->base_pay));
    }

    #[TestDox('S-019-3 special day worked after a Training row ended, nothing after it: no 30% premium, the warning shown; a gap between two rows too')]
    public function test_s_019_3_after_an_ended_row(): void
    {
        $this->holiday('2026-11-13', 'special');
        $this->holiday(self::REGULAR, 'special');
        $this->holiday(self::ORDINARY, 'regular');
        // Training ended Nov 17 with nothing after it (the live case of a special day on Dec 8).
        $ended = $this->statusEmployee('970', 'Employee G', 'Training', false, '2026-01-05', '2026-11-17');
        // Training ended Nov 17 and Regular starts Nov 20: Nov 19 falls in the gap.
        $between = $this->statusEmployee('971', 'Employee B', 'Training', false, '2026-01-05', '2026-11-17');
        $this->withStatus($between, 'Regular', true, '2026-11-20');
        $reg = $this->statusEmployee('972', 'Employee R', 'Regular', true);
        foreach ([$ended, $between, $reg] as $employee) {
            $this->worked($employee, '2026-11-13');
            $this->worked($employee, self::REGULAR);
        }

        $item = $this->item($ended);
        $this->assertSame('regular', $this->row($item, '2026-11-13')['type'], 'Training: not eligible');
        $this->assertSame('regular', $this->row($item, self::REGULAR)['type']);
        $this->assertSame('absent', $this->row($item, self::ORDINARY)['type']);
        $this->assertSame([], $this->earnings($item), 'no 30% premium and no holiday pay');
        $this->assertSame([
            self::REGULAR => [self::MISSING_STATUS],
            self::ORDINARY => [self::MISSING_STATUS],
        ], $this->warnings($item), 'only the holidays without a status, not the Training one');

        $item = $this->item($between);
        $this->assertSame('regular', $this->row($item, self::REGULAR)['type']);
        $this->assertSame('holiday_not_worked', $this->row($item, self::ORDINARY)['type']);
        $this->assertSame(['Holiday Pay (Regular)' => 645.00], $this->earnings($item));
        $this->assertSame([self::REGULAR => [self::MISSING_STATUS]], $this->warnings($item));

        $item = $this->item($reg);
        $this->assertSame(['Holiday Pay (Regular)' => 645.00, 'Special Holiday Premium (30%)' => 387.00], $this->earnings($item));
        $this->assertSame([], $this->warnings($item));
    }

    #[TestDox('S-019-4 holidays covered by a Probationary or Regular row: premiums and spec 018 OT as today, no warning')]
    public function test_s_019_4_eligible_status_unchanged(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->holiday(self::SPECIAL, 'special');
        $this->holiday(self::ORDINARY, 'regular');
        $employees = [
            $this->statusEmployee('970', 'Employee P', 'Probationary', true),
            $this->statusEmployee('971', 'Employee R', 'Regular', true),
        ];
        foreach ($employees as $employee) {
            $this->worked($employee, self::REGULAR, 60);
            $this->worked($employee, self::SPECIAL, 60);
        }

        foreach ($employees as $employee) {
            $item = $this->item($employee);
            $this->assertSame('holiday', $this->row($item, self::REGULAR)['type']);
            $this->assertSame('holiday', $this->row($item, self::SPECIAL)['type']);
            $this->assertSame('holiday_not_worked', $this->row($item, self::ORDINARY)['type']);
            $this->assertEquals(2.6, $this->row($item, self::REGULAR)['ot_multiplier']);
            $this->assertEquals(1.69, $this->row($item, self::SPECIAL)['ot_multiplier']);
            $this->assertEquals(self::OT_REGULAR + self::OT_SPECIAL, (float) $item->ot_pay);
            $this->assertSame([
                'Regular Holiday Pay (Double Pay Premium)' => 645.00,
                'Holiday Pay (Regular)' => 645.00,
                'Special Holiday Premium (30%)' => 193.50,
            ], $this->earnings($item));
            // 2 worked days 1,290.00 + OT 345.89 + premiums 1,483.50
            $this->assertEquals(3119.39, (float) $item->final_pay);
            $this->assertSame([], $this->warnings($item));
            $this->assertStringNotContainsString('No employment status', $this->payslip($item));
        }
    }

    #[TestDox('S-019-5 holidays covered by a Training, Hybrid or Independent Contract row: not eligible as today, no missing-status warning')]
    public function test_s_019_5_not_eligible_status_no_warning(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->holiday(self::SPECIAL, 'special');
        $employees = [
            $this->statusEmployee('970', 'Employee T', 'Training', false),
            $this->statusEmployee('971', 'Employee Y', 'Hybrid', false),
            $this->statusEmployee('972', 'Employee I', 'Independent Contract', false),
        ];
        foreach ($employees as $employee) {
            $this->worked($employee, self::SPECIAL);
        }

        foreach ($employees as $employee) {
            $item = $this->item($employee);
            $this->assertSame('absent', $this->row($item, self::REGULAR)['type']);
            $this->assertSame('regular', $this->row($item, self::SPECIAL)['type']);
            $this->assertSame([], $this->earnings($item));
            $this->assertSame([], $this->warnings($item));
            $this->assertStringNotContainsString('No employment status', $this->payslip($item));
        }
    }

    #[TestDox('S-019-6 holiday before the start date: the before-start rows and warnings as before, no missing-status warning on top')]
    public function test_s_019_6_holiday_before_start(): void
    {
        $this->holiday('2026-11-12', 'special');
        $this->holiday('2026-11-13', 'regular');
        $this->holiday(self::REGULAR, 'regular');
        // Both start Nov 18. One has a Regular row from that date, the other no row at all.
        $withRow = $this->hire('970', 'Employee S', self::START, self::RATE);
        DB::table('employee_status_history')->where('employee_id', $withRow->id)->delete();
        $this->withStatus($withRow, 'Regular', true, self::START);
        $noRow = $this->hire('971', 'Employee T', self::START, self::RATE);
        DB::table('employee_status_history')->where('employee_id', $noRow->id)->delete();

        $item = $this->item($withRow);
        $this->assertSame('before_start', $this->row($item, '2026-11-12')['type']);
        $this->assertSame('before_start', $this->row($item, '2026-11-13')['type']);
        $this->assertSame('holiday_not_worked', $this->row($item, self::REGULAR)['type']);
        $this->assertSame(['2026-11-13' => [self::HOLIDAY_WARNING]], $this->warnings($item));
        $this->assertSame(['Holiday Pay (Regular)' => 645.00], $this->earnings($item));

        $item = $this->item($noRow);
        $this->assertSame('before_start', $this->row($item, '2026-11-12')['type']);
        $this->assertSame('before_start', $this->row($item, '2026-11-13')['type']);
        $this->assertSame('absent', $this->row($item, self::REGULAR)['type']);
        $this->assertSame([
            '2026-11-13' => [self::HOLIDAY_WARNING],
            self::REGULAR => [self::MISSING_STATUS],
        ], $this->warnings($item), 'from the start date on, the missing status is warned');
        $this->assertSame([], $this->earnings($item));
    }

    #[TestDox('S-019-6 a holiday worked before the start date keeps only its "Worked before start date" warning')]
    public function test_s_019_6_holiday_worked_before_start(): void
    {
        $this->holiday('2026-11-16', 'regular');
        $withRow = $this->hire('970', 'Employee S', self::START, self::RATE);
        DB::table('employee_status_history')->where('employee_id', $withRow->id)->delete();
        $this->withStatus($withRow, 'Regular', true, self::START);
        $noRow = $this->hire('971', 'Employee T', self::START, self::RATE);
        DB::table('employee_status_history')->where('employee_id', $noRow->id)->delete();
        foreach ([$withRow, $noRow] as $employee) {
            // A shift on the date, so the day has payable minutes (worked, not only punched).
            $this->shiftFrom($employee, $this->lateLunch, '2026-01-05');
            $this->worked($employee, '2026-11-16');
        }

        foreach ([$withRow, $noRow] as $employee) {
            $item = $this->item($employee);
            $this->assertSame(['2026-11-16' => [self::WORKED_WARNING]], $this->warnings($item));
            // No status row covers Nov 16 for either: the date is not holiday-eligible.
            $this->assertSame('regular', $this->row($item, '2026-11-16')['type']);
            $this->assertSame([], $this->earnings($item));
        }
    }

    #[TestDox('S-019-8 days that are not holidays, without a status: no warning, pay the same as with an eligible status')]
    public function test_s_019_8_no_holiday_no_warning(): void
    {
        $none = $this->noStatus('970', 'Employee N');
        $reg = $this->statusEmployee('971', 'Employee R', 'Regular', true);
        foreach ([$none, $reg] as $employee) {
            $this->worked($employee, '2026-11-18');
            $this->punchedDay($employee, self::REGULAR, ['08:30:00', '14:00:00', '15:00:00', '17:00:00']);
            $this->worked($employee, self::SPECIAL, 60);
            $this->punchedDay($employee, self::ORDINARY, ['08:00:00']);
        }

        $item = $this->values($none);
        $twin = $this->values($reg);
        unset($item['employee_id'], $twin['employee_id']);
        $this->assertSame(json_encode($twin), json_encode($item), 'the same pay, field by field and day by day');
        $this->assertSame([], $this->warnings($this->item($none)));
        $this->assertEquals(self::OT_ORDINARY, (float) $this->item($none)->ot_pay);
    }

    #[TestDox('S-019 payroll:compare on a draft computed while the holiday was paid lists the change and writes nothing')]
    public function test_s_019_compare(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $none = $this->statusEmployee('970', 'Employee N', 'Regular', true);
        $reg = $this->statusEmployee('971', 'Employee R', 'Regular', true);
        foreach ([$none, $reg] as $employee) {
            $this->worked($employee, '2026-11-18');
        }
        $stored = $this->item($none);
        $this->assertSame('holiday_not_worked', $this->row($stored, self::REGULAR)['type']);
        // As a draft computed while no status meant eligible: the row is then removed.
        DB::table('employee_status_history')->where('employee_id', $none->id)->delete();

        $before = $this->wholeDatabase();
        [$code, $output] = $this->compareCommand($this->nov->id);
        $this->assertSame(0, $code);
        $this->assertSame($before, $this->wholeDatabase(), 'compare writes nothing');

        $this->assertStringContainsString("Employee {$none->id}\n", $output);
        $this->assertStringNotContainsString("Employee {$reg->id}\n", $output);
        foreach ([
            'total_earnings: 645.00 -> 0.00',
            'daily_breakdown 2026-11-19 type: holiday_not_worked -> absent',
            'daily_breakdown 2026-11-19 warnings: (changed, not shown)',
            'Different final pay: 1. Total pay difference (calculated - stored): -645.00.',
        ] as $line) {
            $this->assertStringContainsString($line, $output);
        }
    }

    #[TestDox('S-019 one rule: ScheduleResolver, Employee, the required mandays and the schedule all say not eligible without a covering row')]
    public function test_s_019_one_rule_for_every_caller(): void
    {
        $this->holiday('2026-11-13', 'regular');
        $this->holiday(self::REGULAR, 'regular');
        $none = $this->noStatus('970', 'Employee N');
        $ended = $this->statusEmployee('971', 'Employee G', 'Regular', true, '2026-01-05', '2026-11-17');
        $reg = $this->statusEmployee('972', 'Employee R', 'Regular', true);

        $schedule = new ScheduleResolver([$none, $ended, $reg], '2026-11-11', '2026-11-25');
        foreach ([[$none, '2026-11-13', false], [$none, self::REGULAR, false], [$ended, '2026-11-13', true],
                  [$ended, self::REGULAR, false], [$reg, self::REGULAR, true]] as [$employee, $date, $eligible]) {
            $this->assertSame($eligible, $schedule->isHolidayEligible($employee, $date), "{$employee->full_name} {$date}");
            $this->assertSame($eligible, $employee->isHolidayEligibleForDate($date), "{$employee->full_name} {$date}");
            // Not eligible: the holiday is a working day, as for any not-eligible status.
            $this->assertSame(!$eligible, $schedule->resolve($employee, $date)['scheduled'], "{$employee->full_name} {$date}");
        }

        $mandays = $none->computeRequiredMandays('2026-11-11', '2026-11-25');
        $this->assertSame(0, $mandays['holidays']);
        $this->assertSame(15, $mandays['required_mandays']);
        $this->assertContains(self::REGULAR, $mandays['required_dates']);

        $mandays = $ended->computeRequiredMandays('2026-11-11', '2026-11-25');
        $this->assertSame(['2026-11-13'], $mandays['regular_holiday_dates']);
        $this->assertContains(self::REGULAR, $mandays['required_dates']);
    }
}
