<?php

namespace Tests\Feature\HolidayOt;

use App\Models\Shift;
use App\Services\AttendanceComputeService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * S-018.1: approved overtime on a holiday is paid at the holiday OT rate (2.6 on a regular
 * holiday, 1.69 on a special day) for an employee who is holiday-eligible on that date;
 * everything else is paid as before 018.
 */
class HolidayOtPayTest extends HolidayOtTestCase
{
    #[TestDox('S-018.1.1 regular holiday: 60 approved minutes at 645.00 pay 209.63 at 2.6, and the payslip says 2.6')]
    public function test_s_018_1_1_regular_holiday(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->workedWithOvertime($this->hw, self::REGULAR);

        [$old, $item] = $this->assertOnlyOvertimeMoved($this->hw, [self::REGULAR => self::OT_REGULAR]);
        $this->assertEquals(self::OT_ORDINARY, $old['ot_pay'], 'before 018 it was paid at 1.25');

        $row = $this->row($item, self::REGULAR);
        $this->assertSame('holiday', $row['type']);
        $this->assertEquals(645.00, $row['ot_rate']);
        $this->assertEquals(2.6, $row['ot_multiplier']);
        $this->assertEquals(self::OT_REGULAR, $row['ot_amount']);
        $this->assertEquals(self::OT_REGULAR, (float) $item->ot_pay);
        $this->assertSame(60, (int) $item->total_overtime_minutes);

        $this->assertSame([
            'Overtime Pay (1.00h approved × 2.6) +₱209.63',
            '↪ Nov 19: 1.00h × ₱645.00 × 2.6 +₱209.63',
        ], $this->overtimeLines($item));
    }

    #[TestDox('S-018.1.2 special day: 60 approved minutes at 645.00 pay 136.26 at 1.69')]
    public function test_s_018_1_2_special_day(): void
    {
        $this->holiday(self::SPECIAL, 'special');
        $this->workedWithOvertime($this->hw, self::SPECIAL);

        [, $item] = $this->assertOnlyOvertimeMoved($this->hw, [self::SPECIAL => self::OT_SPECIAL]);

        $row = $this->row($item, self::SPECIAL);
        $this->assertSame('holiday', $row['type']);
        $this->assertEquals(1.69, $row['ot_multiplier']);
        $this->assertEquals(self::OT_SPECIAL, (float) $item->ot_pay);
        $this->assertSame([
            'Overtime Pay (1.00h approved × 1.69) +₱136.26',
            '↪ Nov 20: 1.00h × ₱645.00 × 1.69 +₱136.26',
        ], $this->overtimeLines($item));
    }

    #[TestDox('S-018.1.3 ordinary day: 100.78 at 1.25, and every other field and day is the same to the cent')]
    public function test_s_018_1_3_ordinary_day(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        foreach (['2026-11-18', self::REGULAR, self::ORDINARY] as $date) {
            $this->workedWithOvertime($this->hw, $date, $date === self::ORDINARY ? 60 : 0);
        }

        [$old, $item] = $this->assertOnlyOvertimeMoved($this->hw);
        $this->assertEquals(self::OT_ORDINARY, (float) $item->ot_pay);
        $this->assertSame($old['final_pay'], $this->newValues($this->hw)['final_pay']);
        $this->assertEquals(1.25, $this->row($item, self::ORDINARY)['ot_multiplier']);
        $this->assertArrayNotHasKey('ot_multiplier', $this->row($item, self::REGULAR), 'no overtime, no multiplier');
        $this->assertSame([
            'Overtime Pay (1.00h approved × 1.25) +₱100.78',
            '↪ Nov 23: 1.00h × ₱645.00 × 1.25 +₱100.78',
        ], $this->overtimeLines($item));
    }

    #[TestDox('S-018.1.4 not holiday-eligible: 1.25 on a regular and on a special holiday')]
    public function test_s_018_1_4_not_eligible(): void
    {
        $this->holidayEligible($this->hw, false);
        $this->holiday(self::REGULAR, 'regular');
        $this->holiday(self::SPECIAL, 'special');
        $this->workedWithOvertime($this->hw, self::REGULAR);
        $this->workedWithOvertime($this->hw, self::SPECIAL);

        [, $item] = $this->assertOnlyOvertimeMoved($this->hw);
        foreach ([self::REGULAR, self::SPECIAL] as $date) {
            $row = $this->row($item, $date);
            $this->assertSame('regular', $row['type'], 'a working day for this employee');
            $this->assertEquals(1.25, $row['ot_multiplier']);
            $this->assertEquals(self::OT_ORDINARY, $row['ot_amount']);
        }
        $this->assertEquals(2 * self::OT_ORDINARY, (float) $item->ot_pay);
    }

    #[TestDox('S-018.1.5 a rate change mid-cutoff: the holiday OT uses that day\'s rate')]
    public function test_s_018_1_5_rate_change(): void
    {
        DB::table('employee_rates')->where('employee_id', $this->hw->id)->update(['effective_until' => '2026-11-18']);
        $this->rate($this->hw, 700.00, '2026-11-19');
        $this->holiday(self::REGULAR, 'regular');
        $this->workedWithOvertime($this->hw, '2026-11-18');
        $this->workedWithOvertime($this->hw, self::REGULAR);

        // 60 / 60 / 8 × 700 × 2.6 = 227.50; Nov 18 stays 100.78 at 645 × 1.25.
        [, $item] = $this->assertOnlyOvertimeMoved($this->hw, [self::REGULAR => 227.50]);
        $this->assertEquals(700.00, $this->row($item, self::REGULAR)['ot_rate']);
        $this->assertEquals(2.6, $this->row($item, self::REGULAR)['ot_multiplier']);
        $this->assertEquals(self::OT_ORDINARY, $this->row($item, '2026-11-18')['ot_amount']);
        $this->assertEquals(1.25, $this->row($item, '2026-11-18')['ot_multiplier']);
        $this->assertEquals(328.28, (float) $item->ot_pay);
    }

    #[TestDox('S-018.1.5 half a day worked on a holiday, with OT: the OT is paid at the holiday rate')]
    public function test_s_018_1_5_half_day(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->holiday(self::SPECIAL, 'special');
        $this->storedDay($this->hw, self::REGULAR, ['08:00', null, null, '12:00'], 240, 0, 240, $this->lateLunch);
        $this->approveOvertime($this->hw, self::REGULAR, 60);
        $this->storedDay($this->hw, self::SPECIAL, ['08:00', null, null, '12:00'], 240, 0, 240, $this->lateLunch);
        $this->approveOvertime($this->hw, self::SPECIAL, 60);

        // Spec 027: the holiday pay of the regular holiday is 645.00, no longer 322.50.
        [, $item] = $this->assertOnlyOvertimeMoved($this->hw, [self::REGULAR => self::OT_REGULAR, self::SPECIAL => self::OT_SPECIAL], [self::REGULAR => 645.00]);
        $this->assertSame(240, $this->row($item, self::REGULAR)['work_mins']);
        $this->assertEquals(322.50, $this->row($item, self::REGULAR)['amount'], 'the worked half is paid as before');
    }

    #[TestDox('S-018.1.5 a SIL row that replaces a day with OT keeps that OT, so the rows add up to ot_pay')]
    public function test_s_018_1_5_sil_row_keeps_the_overtime(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        // Half a day worked on the holiday with half a day of SIL, and a whole SIL over a day without payable minutes.
        $this->sil($this->hw, self::REGULAR, 0.5);
        $this->storedDay($this->hw, self::REGULAR, ['08:00', null, null, '12:00'], 240, 0, 240, $this->lateLunch);
        $this->approveOvertime($this->hw, self::REGULAR, 60);
        $this->sil($this->hw, self::ORDINARY);
        $this->storedDay($this->hw, self::ORDINARY, ['08:00', null, null, null], 0, 0, 0, $this->lateLunch);
        $this->approveOvertime($this->hw, self::ORDINARY, 60);

        $old = $this->oldValues($this->hw);
        $item = $this->item($this->hw);
        $new = $this->newValues($this->hw);
        foreach (array_keys($old) as $field) {
            if (!in_array($field, ['ot_pay', 'gross_pay', 'final_pay', 'daily_breakdown'], true)) {
                $this->assertSame(json_encode($old[$field]), json_encode($new[$field]), "{$field} changed");
            }
        }
        // Before 018 both were paid at 1.25, and neither row showed it.
        $this->assertEquals(2 * self::OT_ORDINARY, $old['ot_pay']);
        foreach ([self::REGULAR, self::ORDINARY] as $date) {
            $before = collect($old['daily_breakdown'])->firstWhere('date', $date);
            $this->assertSame(['sil', 0], [$before['type'], $before['ot']]);
            $this->assertArrayNotHasKey('ot_amount', $before);
        }

        $this->assertEquals(310.41, (float) $item->ot_pay);
        $this->assertEquals(round($old['final_pay'] + self::OT_REGULAR - self::OT_ORDINARY, 2), (float) $item->final_pay);
        foreach ([self::REGULAR => [2.6, self::OT_REGULAR], self::ORDINARY => [1.25, self::OT_ORDINARY]] as $date => [$multiplier, $amount]) {
            $row = collect($new['daily_breakdown'])->firstWhere('date', $date); // as calculated, like the old values
            $before = collect($old['daily_breakdown'])->firstWhere('date', $date);
            $this->assertSame('sil', $row['type']);
            $this->assertEquals([60, 645.00, $multiplier, $amount], [$row['ot'], $row['ot_rate'], $row['ot_multiplier'], $row['ot_amount']]);
            $withoutOvertime = array_diff_key($row, ['ot_rate' => 1, 'ot_multiplier' => 1, 'ot_amount' => 1]);
            $withoutOvertime['ot'] = 0;
            ksort($withoutOvertime);
            ksort($before);
            $this->assertSame($before, $withoutOvertime, "{$date}: only the overtime is added");
        }
        $this->assertSame([
            'Overtime Pay (2.00h approved, × 1.25 and 2.6 by day) +₱310.41',
            '↪ Nov 19: 1.00h × ₱645.00 × 2.6 +₱209.63',
            '↪ Nov 23: 1.00h × ₱645.00 × 1.25 +₱100.78',
        ], $this->overtimeLines($item));
    }

    #[TestDox('S-018.1.5 OT on a holiday before the start date keeps 1.25, worked or not')]
    public function test_s_018_1_5_before_start(): void
    {
        DB::table('employees')->where('id', $this->a->id)->update(['status' => 'active']);
        $this->holidayEligible($this->a, true);
        $this->holiday('2026-11-12', 'regular');
        $this->holiday('2026-11-13', 'special');
        // Not worked (no payable minutes) with approved OT: the before_start row.
        $this->storedDay($this->a, '2026-11-12', ['08:00', null, null, null], 0);
        $this->approveOvertime($this->a, '2026-11-12', 60);
        // Worked before the start: the old code runs, with a warning.
        $this->storedDay($this->a, '2026-11-13', ['08:00', '14:00', '15:00', '17:00'], 480, 0, 0, $this->lateLunch);
        $this->approveOvertime($this->a, '2026-11-13', 60);

        [, $item] = $this->assertOnlyOvertimeMoved($this->a);
        $this->assertSame('before_start', $this->row($item, '2026-11-12')['type']);
        foreach (['2026-11-12', '2026-11-13'] as $date) {
            // 60 / 60 / 8 × 440 × 1.25
            $this->assertEquals(68.75, $this->row($item, $date)['ot_amount'], $date);
            $this->assertEquals(1.25, $this->row($item, $date)['ot_multiplier'], $date);
        }
    }

    #[TestDox('S-018.1.5 a rest day that is also a holiday is unchanged: no OT is paid')]
    public function test_s_018_1_5_rest_day_holiday(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->holiday(self::SPECIAL, 'special');
        $this->restDay($this->hw, self::REGULAR);
        $this->restDay($this->hw, self::SPECIAL);
        $this->workedWithOvertime($this->hw, self::REGULAR);
        $this->workedWithOvertime($this->hw, self::SPECIAL);
        $this->workedWithOvertime($this->hw, self::ORDINARY);

        // Spec 027: the holiday pay of the regular holiday is 645.00, no longer 0.
        [, $item] = $this->assertOnlyOvertimeMoved($this->hw, [], [self::REGULAR => 645.00]);
        foreach ([self::REGULAR, self::SPECIAL] as $date) {
            $row = $this->row($item, $date);
            $this->assertSame('rest_day_worked', $row['type']);
            $this->assertSame(60, $row['ot'], 'the approved minutes are shown');
            $this->assertArrayNotHasKey('ot_amount', $row);
            $this->assertArrayNotHasKey('ot_multiplier', $row);
        }
        $this->assertEquals(self::OT_ORDINARY, (float) $item->ot_pay, 'only the ordinary day is paid');
        $this->assertSame(60, (int) $item->total_overtime_minutes);
    }

    #[TestDox('S-018.1.5 a shift crossing midnight: the OT belongs to the date the shift starts on')]
    public function test_s_018_1_5_overnight(): void
    {
        $evening = Shift::create([
            'name' => 'Evening', 'start_time' => '12:00:00', 'end_time' => '21:00:00',
            'lunch_start' => '16:00:00', 'lunch_end' => '17:00:00', 'required_work_minutes' => 480,
        ]);
        $this->shiftFrom($this->hw, $evening);
        $this->holiday(self::REGULAR, 'regular');
        // Ordinary Nov 18 into the holiday, and the holiday into ordinary Nov 20: out at 01:00.
        foreach (['2026-11-18' => self::REGULAR, self::REGULAR => self::SPECIAL] as $date => $next) {
            foreach (["{$date} 12:00:00", "{$date} 16:00:00", "{$date} 17:00:00", "{$next} 01:00:00"] as $stamp) {
                DB::table('attendance_logs')->insert([
                    'employee_id' => $this->hw->id, 'punched_at' => $stamp, 'source_run_id' => $this->importRunId(),
                    'created_at' => '2026-10-01 09:00:00', 'updated_at' => '2026-10-01 09:00:00',
                ]);
            }
        }
        app(AttendanceComputeService::class)->computeForDateRange('2026-11-18', self::SPECIAL, null, false);
        $days = DB::table('attendance_days')->where('employee_id', $this->hw->id)->orderBy('work_date')->get();
        $this->assertSame(['2026-11-18', self::REGULAR], $days->map(fn ($d) => substr($d->work_date, 0, 10))->all());
        $this->assertSame([480, 480], $days->map(fn ($d) => (int) $d->payable_work_minutes)->all());
        $this->assertSame([240, 240], $days->map(fn ($d) => (int) $d->computed_overtime_minutes)->all());
        $this->approveOvertime($this->hw, '2026-11-18', 60);
        $this->approveOvertime($this->hw, self::REGULAR, 60);

        // Nov 18 into the holiday stays ordinary; the holiday into Nov 20 is holiday OT.
        [, $item] = $this->assertOnlyOvertimeMoved($this->hw, [self::REGULAR => self::OT_REGULAR]);
        $this->assertEquals(1.25, $this->row($item, '2026-11-18')['ot_multiplier']);
        $this->assertEquals(self::OT_ORDINARY, $this->row($item, '2026-11-18')['ot_amount']);
        $this->assertEquals(2.6, $this->row($item, self::REGULAR)['ot_multiplier']);
    }

    #[TestDox('S-018.1.6 holiday and ordinary OT in one cutoff: ot_pay is the sum of the days; minutes the same; gross and net move by the OT difference')]
    public function test_s_018_1_6_mixed_cutoff(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->holiday(self::SPECIAL, 'special');
        $this->benefit($this->hw, 'Rice Allowance', 20.00);
        foreach (['2026-11-18', self::REGULAR, self::SPECIAL, self::ORDINARY, '2026-11-24'] as $date) {
            $this->workedWithOvertime($this->hw, $date, $date === '2026-11-24' ? 0 : 60);
        }

        [$old, $item] = $this->assertOnlyOvertimeMoved($this->hw, [self::REGULAR => self::OT_REGULAR, self::SPECIAL => self::OT_SPECIAL]);
        // 100.78 + 209.63 + 136.26 + 100.78
        $this->assertEquals(547.45, (float) $item->ot_pay);
        $this->assertEquals(403.12, $old['ot_pay']);
        $this->assertSame(240, (int) $item->total_overtime_minutes);
        $this->assertSame($old['total_overtime_minutes'], (int) $item->total_overtime_minutes);
        $this->assertEquals(144.33, round((float) $item->gross_pay - $old['gross_pay'], 2));
        $this->assertEquals(144.33, round((float) $item->final_pay - $old['final_pay'], 2));

        $lines = $this->overtimeLines($item);
        $this->assertSame('Overtime Pay (4.00h approved, × 1.25, 1.69 and 2.6 by day) +₱547.45', $lines[0]);
        $this->assertSame([
            '↪ Nov 18: 1.00h × ₱645.00 × 1.25 +₱100.78',
            '↪ Nov 19: 1.00h × ₱645.00 × 2.6 +₱209.63',
            '↪ Nov 20: 1.00h × ₱645.00 × 1.69 +₱136.26',
            '↪ Nov 23: 1.00h × ₱645.00 × 1.25 +₱100.78',
        ], array_slice($lines, 1));
    }
}
