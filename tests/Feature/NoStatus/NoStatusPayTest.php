<?php

namespace Tests\Feature\NoStatus;

use App\Services\ScheduleResolver;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * S-019: a date without a covering employment status row is not holiday-eligible. What such a
 * date pays since spec 024 is in NoPayTest.
 */
class NoStatusPayTest extends NoStatusTestCase
{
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
        $this->assertSame('no_status', $this->row($item, self::REGULAR)['type']);
        $this->assertSame([
            '2026-11-13' => [self::HOLIDAY_WARNING],
        ] + array_fill_keys(array_map(fn ($day) => "2026-11-{$day}", range(18, 25)), [self::NO_STATUS]), $this->warnings($item),
            'from the start date on, the missing status is warned');
        $this->assertSame([], $this->earnings($item));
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
