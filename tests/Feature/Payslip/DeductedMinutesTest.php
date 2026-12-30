<?php

namespace Tests\Feature\Payslip;

use App\Models\PayrollItem;
use App\Services\PayrollMinutes;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * S-017.2: every minute the pay deducts is on the payslip under its own name, and the lines
 * add up to exactly the stored deductions. No pay changes.
 */
class DeductedMinutesTest extends PayslipTestCase
{
    /* ── 2.1 ── */

    #[TestDox('S-017.2.1 early lunch, late return, late arrival, leaving early and all four: every deducted minute is shown')]
    public function test_s_017_2_1_late_and_undertime(): void
    {
        $days = [
            // date => [punches, late, undertime]
            '2026-11-18' => [['08:00:00', '13:10:00', '15:00:00', '17:00:00'], 0, 50],
            '2026-11-19' => [['08:00:00', '14:00:00', '15:12:00', '17:00:00'], 12, 0],
            '2026-11-20' => [['08:25:00', '14:00:00', '15:00:00', '17:00:00'], 25, 0],
            '2026-11-21' => [['08:00:00', '14:00:00', '15:00:00', '16:15:00'], 0, 45],
            '2026-11-22' => [['08:25:00', '12:56:00', '15:12:00', '16:15:00'], 37, 109],
        ];
        foreach ($days as $date => [$punches]) {
            $this->punchedDay($this->a, $date, $punches);
        }
        [$old, $new] = $this->compare($this->a, 'four kinds and all four');
        $this->assertSamePay($old, $new);

        $minutes = PayrollMinutes::of($new);
        foreach ($days as $date => [, $late, $undertime]) {
            $this->assertSame(['late' => $late, 'undertime' => $undertime, 'missing' => 0], $minutes->row($this->row($new, $date)), $date);
        }
        $this->assertSame([74, 204, 0], [$minutes->late, $minutes->undertime, $minutes->missing]);
        $this->assertSame(['Less: Tardiness (74 min) 67.83', 'Less: Undertime (204 min) 187.00'], $this->lines($new));
        $page = $this->payslip($new);
        $this->assertStringContainsString('Less: Tardiness (74 min) (₱67.83) Less: Undertime (204 min) (₱187.00) BASIC PAY', $page);
        $this->assertStringContainsString('74m 204m', $page, 'the totals row');
        $this->assertStringContainsString('Late + UT (min) 278', $page);
    }

    #[TestDox('S-017.2.1 undertime that is neither late nor early (a missing lunch punch) is Undertime, not Tardiness')]
    public function test_s_017_2_1_remaining_undertime(): void
    {
        $this->punchedDay($this->a, '2026-11-18', ['08:10:00', '14:00:00']);
        [$old, $new] = $this->compare($this->a, 'a morning only');
        $this->assertSamePay($old, $new);

        $this->assertEquals(130, $old->total_late_minutes, 'late 10 and undertime 120, all shown as Tardiness before');
        $this->assertSame(['Less: Tardiness (10 min) 9.17', 'Less: Undertime (120 min) 110.00'], $this->lines($new));
        $row = $this->row($new, '2026-11-18');
        $this->assertSame('regular', $row['type']);
        $this->assertArrayNotHasKey('missing_punch', $row, 'a partly paid day is not a missing-punch day');
        $this->assertStringNotContainsString('Missing punch', $this->payslip($new));
    }

    /* ── 2.2 ── */

    #[TestDox('S-017.2.2 every combination of punches: Missing punch only when nothing is paid and a needed punch is missing')]
    public function test_s_017_2_2_every_combination(): void
    {
        $noLunch = $this->shiftWithoutLunch();
        $times = ['08:00', '14:00', '15:00', '17:00'];
        $metrics = new \ReflectionMethod(\App\Services\AttendanceComputeService::class, 'computeMetrics');

        foreach (['with lunch' => $this->lateLunch, 'without lunch' => $noLunch, 'no shift' => null] as $label => $shift) {
            $employee = $this->veteran('97' . strlen($label), 'Employee ' . $label);
            $this->shiftFrom($employee, $shift);
            $expected = [];
            for ($set = 0; $set < 15; $set++) {
                // $set holds which of the four punches are missing; 0 is none.
                $punches = array_map(fn ($i) => $set & (1 << $i) ? null : $times[$i], range(0, 3));
                $date = '2026-11-' . (11 + $set);
                $at = array_map(fn ($time) => $time ? \Carbon\Carbon::parse("{$date} {$time}") : null, $punches);
                $result = $metrics->invoke(app(\App\Services\AttendanceComputeService::class), $at[0], $at[3], $at[1], $at[2], $shift, $date);
                $this->storedDay($employee, $date, $punches, $result['work_minutes'], $result['late_minutes'], $result['early_minutes'], $shift);

                $lacksNeeded = $punches[0] === null || $punches[3] === null
                    || ($shift === $this->lateLunch && ($punches[1] === null || $punches[2] === null));
                $expected[$date] = $result['work_minutes'] > 0 ? 'paid' : ($lacksNeeded ? 'missing' : 'present label');
            }
            $counts = array_count_values($expected);
            $this->assertEquals(match ($label) {
                'with lunch'    => ['paid' => 7, 'missing' => 8],
                'without lunch' => ['paid' => 4, 'missing' => 11],
                'no shift'      => ['missing' => 11, 'present label' => 4],
            }, $counts, $label);

            [$old, $new] = $this->compare($employee, "15 combinations, {$label}");
            $this->assertSamePay($old, $new, $label);
            $this->assertEquals(
                [$old->required_mandays, $old->days_worked, $old->absent_days, $old->total_late_minutes, $old->total_early_minutes],
                [$new->required_mandays, $new->days_worked, $new->absent_days, $new->total_late_minutes, $new->total_early_minutes],
                $label
            );

            $minutes = PayrollMinutes::of($new);
            foreach ($expected as $date => $kind) {
                $row = $this->row($new, $date);
                $shown = $minutes->row($row);
                $this->assertSame($kind === 'missing', $shown['missing'] > 0, "{$label} {$date}");
                $text = $this->payslipRow($new, $date);
                if ($kind === 'missing') {
                    $this->assertSame([0, 0], [$shown['late'], $shown['undertime']]);
                    $this->assertStringContainsString("Missing punch {$shown['missing']}m", $text, "{$label} {$date}");
                    $this->assertStringNotContainsString('Absent', $text);
                } else {
                    $this->assertStringNotContainsString('Missing punch', $text, "{$label} {$date}");
                    $this->assertStringContainsString($kind === 'paid' ? 'Regular' : 'Absent', $text, "{$label} {$date}");
                }
            }
            $this->assertSame($counts['missing'], $minutes->missingDays);
        }
    }

    #[TestDox('S-017.2.2 one punch after the start: its own line and label, the same pay, days worked and allowance')]
    public function test_s_017_2_2_one_punch(): void
    {
        $this->exampleDays($this->a);
        \DB::table('attendance_days')->where('employee_id', $this->a->id)->whereDate('work_date', '2026-11-20')->delete();
        \DB::table('attendance_logs')->where('employee_id', $this->a->id)->whereBetween('punched_at', ['2026-11-20 00:00:00', '2026-11-20 23:59:59'])->delete();
        $this->punchedDay($this->a, '2026-11-20', ['08:05:00']);
        $this->benefit($this->a, 'Rice Allowance', 20);

        [$old, $new] = $this->compare($this->a, 'one punch on Nov 20');
        $this->assertSamePay($old, $new);
        $this->assertSame('2570.33', $new->base_pay);
        $this->assertEquals([7, 7, 0], [$new->required_mandays, $new->days_worked, $new->absent_days]);
        $this->assertSame([
            'Less: Tardiness (12 min) 11.00',
            'Less: Undertime (64 min) 58.67',
            'Less: Missing punch (1 day, 480 min) 440.00',
        ], $this->lines($new));

        $page = $this->payslip($new);
        $this->assertStringContainsString('Less: Missing punch (1 day, 480 min) (₱440.00)', $page);
        $this->assertStringContainsString('Late + UT (min) 76 Missing punch (min) 480', $page);
        $this->assertStringContainsString('MISSING PUNCH (1 day) 480m', $page, 'the totals');
        $this->assertStringContainsString('Nov 20 Missing punch 8:05 AM', $this->payslipRow($new, '2026-11-20'));
    }

    #[TestDox('S-017.2.2 a day whose punches are all there but gives no payable minutes keeps its present label')]
    public function test_s_017_2_2_no_payable_minutes_for_another_reason(): void
    {
        // All four punches, but the day was computed while the employee had no shift.
        $this->storedDay($this->a, '2026-11-18', ['08:00', '14:00', '15:00', '17:00'], 0);
        // In and out on a shift without lunch, both before it starts.
        $noLunch = $this->shiftWithoutLunch('13:00:00', '21:00:00');
        $this->storedDay($this->a, '2026-11-19', ['08:00', null, null, '12:00'], 0, 0, 480, $noLunch);
        // The same two punches when the day's shift has a lunch: the lunch punches are missing,
        // whatever shift the employee has now.
        $this->storedDay($this->a, '2026-11-20', ['08:00', null, null, '17:00'], 0, 0, 0, $this->lateLunch);
        // A day HR opened without any time: no punch at all.
        $this->storedDay($this->a, '2026-11-21', [null, null, null, null], 0, 0, 0, $this->lateLunch);

        [$old, $new] = $this->compare($this->a, 'four days without payable minutes');
        $this->assertSamePay($old, $new);
        $flags = array_map(fn ($day) => $this->row($new, "2026-11-{$day}")['missing_punch'], [18, 19, 20, 21]);
        $this->assertSame([false, false, true, true], $flags);
        $this->assertStringContainsString('Absent', $this->payslipRow($new, '2026-11-18'));
        $this->assertSame(['Less: Undertime (960 min) 880.00', 'Less: Missing punch (2 days, 960 min) 880.00'], $this->lines($new));
    }

    /* ── 2.3 ── */

    #[TestDox('S-017.2.3 holiday, rest day, SIL and overtime days show and pay as before, and none adds minutes the pay does not deduct')]
    public function test_s_017_2_3_other_days(): void
    {
        $employee = $this->veteran('980', 'Employee C');
        $this->holiday('2026-11-12', 'regular');
        $this->holiday('2026-11-13', 'special');
        $this->punchedDay($employee, '2026-11-12', ['08:30:00', '13:30:00', '15:00:00', '17:00:00']);
        $this->punchedDay($employee, '2026-11-13', ['08:30:00']);
        $this->restDay($employee, '2026-11-14');
        $this->punchedDay($employee, '2026-11-14', ['08:30:00', '13:30:00', '15:00:00', '17:00:00']);
        $this->restDay($employee, '2026-11-15');
        $this->sil($employee, '2026-11-16');
        $this->sil($employee, '2026-11-17', 0.5);
        $this->sil($employee, '2026-11-18', 0.5);
        $this->punchedDay($employee, '2026-11-18', ['08:30:00', '11:30:00']);
        $this->sil($employee, '2026-11-19', 0.5);
        $this->punchedDay($employee, '2026-11-19', ['08:30:00']);
        $this->punchedDay($employee, '2026-11-20', self::FULL_DAY);
        $this->approveOvertime($employee, '2026-11-20', 90);

        [$old, $new] = $this->compare($employee, 'holidays, rest days, SIL and overtime');
        // Spec 027: the holiday pay of Nov 12 is a whole day, 440.00 instead of 385.00 (420 of 480 minutes).
        $this->assertSame(['385.00', '440.00'], [$old->total_earnings, $new->total_earnings]);
        $this->assertSame(['2578.13', '2633.13'], [$old->final_pay, $new->final_pay]);
        foreach (['base_pay', 'ot_pay', 'total_deductions', 'gross_pay', 'adjustments'] as $field) {
            $this->assertSame($old->{$field}, $new->{$field}, $field);
        }
        // Spec 018 adds only the multiplier of the overtime day.
        $withoutMultiplier = array_map(fn ($row) => array_diff_key($row, ['ot_multiplier' => true]), $new->daily_breakdown);
        $this->assertSame($old->daily_breakdown, $withoutMultiplier, 'every row is stored as before');
        $this->assertEquals(1.25, $this->row($new, '2026-11-20')['ot_multiplier']);
        $detail = $old->holiday_earnings_detail;
        $this->assertEquals(['2026-11-12', 385.00], [$detail[0]['date'], $detail[0]['guaranteed']]);
        $detail[0]['guaranteed'] = 440;
        $this->assertSame($detail, $new->holiday_earnings_detail);

        // Only the two worked SIL halves are deducted: 30 late and 30 short, and 240 short.
        $minutes = PayrollMinutes::of($new);
        $this->assertTrue($minutes->split);
        $this->assertSame([30, 270, 0], [$minutes->late, $minutes->undertime, $minutes->missing]);
        $holiday = $this->payslipRow($new, '2026-11-12');
        $this->assertStringContainsString('30m — —', $holiday, 'a holiday row: late, and UT without the early minutes, as before');
        $this->assertStringContainsString('30m — —', $this->payslipRow($new, '2026-11-14'), 'a rest-day row, as before');
        foreach (['2026-11-13', '2026-11-19'] as $date) {
            $this->assertStringNotContainsString('Missing punch', $this->payslipRow($new, $date), $date);
        }
        $this->assertStringContainsString('TOTALS 18h 30m 270m 90m', $this->payslip($new));
    }

    #[TestDox('S-017.2.3 a whole SIL over a day without payable minutes pays as before, and its row carries the minutes the pay deducts')]
    public function test_s_017_2_3_whole_sil_over_one_punch(): void
    {
        $employee = $this->veteran('981', 'Employee D');
        $this->punchedDay($employee, '2026-11-18', ['08:30:00']);
        $this->sil($employee, '2026-11-18');

        [$old, $new] = $this->compare($employee, 'whole SIL and one punch');
        $this->assertSamePay($old, $new);
        $this->assertEquals([480, 0], [$old->total_late_minutes, $this->row($old, '2026-11-18')['undertime']], 'deducted before, but on no row');

        $row = $this->row($new, '2026-11-18');
        $this->assertEquals(['sil', 'SIL', 480, 440, true], [$row['type'], $row['status'], $row['undertime'], $row['amount'], $row['missing_punch']]);
        $this->assertSame(['Less: Missing punch (1 day, 480 min) 440.00'], $this->lines($new));
        $this->assertStringContainsString('SIL', $this->payslipRow($new, '2026-11-18'));
    }

    /* ── 2.4 ── */

    #[TestDox('S-017.2.4 old items: the payslip opens, its lines add up, and only complete rows are split')]
    public function test_s_017_2_4_old_items(): void
    {
        $row = fn (array $values = []) => $values + [
            'date' => '2026-11-18', 'type' => 'regular', 'status' => 'Present',
            'time_in' => '08:12', 'lunch_out' => '12:56', 'lunch_in' => '15:00', 'time_out' => '17:00',
            'work_mins' => 404, 'hours' => 6.73, 'rate' => 440, 'late' => 12, 'early' => 64, 'undertime' => 0, 'ot' => 0, 'amount' => 370.33,
        ];
        $oneDay = ['total_late_minutes' => 12, 'total_early_minutes' => 64, 'late_deduction' => 11.00, 'early_deduction' => 58.67, 'base_pay' => 370.33];
        $present = ['Less: Tardiness (12 min) 11.00', 'Less: Undertime (64 min) 58.67'];
        $without = fn (array $row, string ...$keys) => array_diff_key($row, array_flip($keys));

        // [item, daily rows, split?, lines]
        $cases = [
            'no daily rows' => [$oneDay, null, false, $present],
            'empty daily rows' => [$oneDay, [], false, $present],
            'a row without early minutes' => [$oneDay, [$without($row(), 'early')], false, $present],
            'a row without any minutes' => [$oneDay, [$without($row(), 'late', 'early', 'undertime', 'type', 'rate')], false, $present],
            'rows that do not add up (holiday minutes were deducted once)' => [$oneDay, [$row(['type' => 'holiday'])], false, $present],
            'complete rows' => [$oneDay, [$row()], true, $present],
            'remaining undertime was called Tardiness' => [
                ['total_late_minutes' => 130, 'total_early_minutes' => 0, 'late_deduction' => 119.17, 'early_deduction' => 0],
                [$row(['late' => 10, 'early' => 0, 'undertime' => 120])], true, ['Less: Tardiness (10 min) 9.17', 'Less: Undertime (120 min) 110.00'],
            ],
            'one punch is a missing punch with any shift' => [
                ['total_late_minutes' => 480, 'total_early_minutes' => 0, 'late_deduction' => 440.00, 'early_deduction' => 0],
                [$row(['type' => 'absent', 'lunch_out' => null, 'lunch_in' => null, 'time_out' => null, 'work_mins' => 0, 'late' => 0, 'early' => 0, 'undertime' => 480])],
                true, ['Less: Missing punch (1 day, 480 min) 440.00'],
            ],
            'four punches are not a missing punch' => [
                ['total_late_minutes' => 480, 'total_early_minutes' => 0, 'late_deduction' => 440.00, 'early_deduction' => 0],
                [$row(['type' => 'absent', 'work_mins' => 0, 'late' => 0, 'early' => 0, 'undertime' => 480])],
                true, ['Less: Undertime (480 min) 440.00'],
            ],
            'in and out without lunch punches depends on a shift the row does not keep' => [
                ['total_late_minutes' => 480, 'total_early_minutes' => 0, 'late_deduction' => 440.00, 'early_deduction' => 0],
                [$row(['type' => 'absent', 'lunch_out' => null, 'lunch_in' => null, 'work_mins' => 0, 'late' => 0, 'early' => 0, 'undertime' => 480])],
                false, ['Less: Tardiness (480 min) 440.00'],
            ],
            'a whole SIL row that hid its deducted minutes' => [
                ['total_late_minutes' => 480, 'total_early_minutes' => 0, 'late_deduction' => 440.00, 'early_deduction' => 0],
                [$row(['type' => 'sil', 'work_mins' => 0, 'late' => 0, 'early' => 0, 'undertime' => 0])], false, ['Less: Tardiness (480 min) 440.00'],
            ],
            'amounts no known rounding gives' => [
                ['late_deduction' => 12.34] + $oneDay, [$row()], true, ['Less: Tardiness (12 min) and Undertime (64 min) 71.01'],
            ],
            'several rates' => [
                ['total_late_minutes' => 24, 'total_early_minutes' => 64, 'late_deduction' => 22.39, 'early_deduction' => 58.67],
                [$row(), $row(['date' => '2026-11-19', 'rate' => 455.5, 'early' => 0])],
                true, ['Less: Tardiness (24 min) 22.39', 'Less: Undertime (64 min) 58.67'],
            ],
            'a deduction without minutes' => [
                ['total_late_minutes' => 0, 'total_early_minutes' => 0, 'late_deduction' => 5.00, 'early_deduction' => 0],
                [], false, ['Less: Tardiness (0 min) 5.00'],
            ],
            'daily rows that are not a list' => [$oneDay, 'damaged', false, $present],
            'minutes kept as 12.0' => [$oneDay, [$row(['late' => 12.0, 'early' => 64.0, 'undertime' => 0.0])], true, $present],
            'nothing deducted' => [
                ['total_late_minutes' => 0, 'total_early_minutes' => 0, 'late_deduction' => 0, 'early_deduction' => 0],
                [$row(['late' => 0, 'early' => 0])], true, [],
            ],
        ];

        foreach ($cases as $label => [$values, $rows, $split, $lines]) {
            PayrollItem::where('payroll_run_id', $this->nov->id)->delete();
            $item = PayrollItem::create($values + [
                'payroll_run_id' => $this->nov->id, 'employee_id' => $this->a->id, 'daily_rate' => 440, 'days_worked' => 1,
                'required_mandays' => 1, 'base_pay' => 100, 'final_pay' => 100, 'daily_breakdown' => $rows,
            ])->fresh();
            if ($label === 'minutes kept as 12.0') {
                \DB::table('payroll_items')->where('id', $item->id)->update(['daily_breakdown' => json_encode($rows, JSON_PRESERVE_ZERO_FRACTION)]);
                $item = $item->fresh();
                $this->assertIsFloat($item->daily_breakdown[0]['late']);
            }
            $before = $item->getAttributes();

            $this->assertSame($split, PayrollMinutes::of($item)->split, $label);
            $this->assertSame($lines, $this->lines($item), $label);
            if ($label !== 'minutes kept as 12.0') {
                $this->assertLinesAddUp($item, $label);
            }
            $page = $this->payslip($item);
            foreach ($lines as $line) {
                $this->assertStringContainsString(substr($line, 0, strrpos($line, ' ')), $page, $label);
            }
            $this->actingAs($this->c)->get("/payroll/{$this->nov->id}")->assertStatus(200);
            $this->actingAs($this->c)->get("/payroll/{$this->nov->id}/export-pdf")->assertStatus(200);
            $this->assertSame($before, $item->fresh()->getAttributes(), "{$label}: the stored item is not changed");
        }
    }

    /* ── 2.5 ── */

    #[TestDox('S-017.2.5 the lines add up to the stored deductions and basic pay for 1 to 480 minutes, at each rate and at two rates')]
    public function test_s_017_2_5_rounding(): void
    {
        $combined = 0;
        foreach ([[440.00, 440.00], [455.50, 455.50], [440.00, 455.50]] as [$first, $second]) {
            for ($m = 1; $m <= 480; $m++) {
                $rest = 480 - $m;
                $mixes = [
                    'late only'              => [[$first, $m, 0, 0, false]],
                    'early only'             => [[$first, 0, $m, 0, false]],
                    'undertime only'         => [[$first, 0, 0, $m, false]],
                    'late, early, undertime' => [[$first, $m, intdiv($rest, 2), $rest - intdiv($rest, 2), false]],
                    'two days'               => [[$first, $m, 7, 0, false], [$second, 12, 64, $rest, false]],
                    'one missing punch'      => [[$first, $m, 64, 0, false], [$second, 0, 0, 480, true]],
                    'a late missing punch'   => [[$first, 12, 64, 5, false], [$second, $m, 0, $rest, true]],
                ];
                foreach ($mixes as $label => $days) {
                    $item = $this->itemOf($days, $first !== $second);
                    $name = "{$first}/{$second} {$m} {$label}";
                    $this->assertLinesAddUp($item, $name);

                    $shown = PayrollMinutes::of($item)->lines();
                    $total = array_sum(array_column($shown, 'amount'));
                    $gross = (float) $item->base_pay + (float) $item->late_deduction + (float) $item->early_deduction;
                    $this->assertSame($item->base_pay, number_format($gross - $total, 2, '.', ''), $name);
                    $isCombined = count($shown) === 1 && str_contains($shown[0]['label'], ' and ');
                    $combined += $isCombined ? 1 : 0;
                    $this->assertFalse($isCombined && $label !== 'a late missing punch', "{$name}: only a late missing punch at one rate may not split to the cent");
                    $this->assertFalse($isCombined && $first !== $second, "{$name}: days at their own rates always split");
                }
            }
        }
        $this->assertGreaterThan(0, $combined, 'the combined line is exercised');
    }

    #[TestDox('S-017.2.5 when one centavo of rounding allows no exact split, one combined line names every kind')]
    public function test_s_017_2_5_combined_line(): void
    {
        $employee = $this->veteran('982', 'Employee E', 455.50);
        // Late 12, then a day without lunch punches and 147 minutes late: 12 + 147 late and 333 undertime are
        // deducted as 150.88 + 316.00, but 12 late and 480 missing on their own would be 11.39 + 455.50.
        $this->storedDay($employee, '2026-11-18', ['08:12', '14:00', '15:00', '17:00'], 468, 12, 0, $this->lateLunch);
        $this->storedDay($employee, '2026-11-19', ['10:27', null, null, '17:00'], 0, 147, 0, $this->lateLunch);

        [$old, $new] = $this->compare($employee, 'no exact split');
        $this->assertSamePay($old, $new);
        $this->assertSame(['Less: Tardiness (12 min) and Missing punch (1 day, 480 min) 466.88'], $this->lines($new));
        $this->assertStringContainsString('Less: Tardiness (12 min) and Missing punch (1 day, 480 min) (₱466.88)', $this->payslip($new));
    }

    #[TestDox('S-017.2.5 two rates through the calculation: each line is the sum of its days at their own rates')]
    public function test_s_017_2_5_two_rates(): void
    {
        \DB::table('employee_rates')->where('employee_id', $this->a->id)->delete();
        $this->rate($this->a, 440.00, '2026-11-18', '2026-11-19');
        $this->rate($this->a, 455.50, '2026-11-20');
        $this->punchedDay($this->a, '2026-11-18', ['08:07:00', '13:57:00', '15:00:00', '17:00:00']);
        $this->punchedDay($this->a, '2026-11-20', ['08:07:00', '13:57:00', '15:00:00', '17:00:00']);
        $this->storedDay($this->a, '2026-11-21', ['09:00', null, null, '17:00'], 0, 60, 0, $this->lateLunch);

        [$old, $new] = $this->compare($this->a, 'two rates and a missing punch');
        $this->assertSamePay($old, $new);
        $minutes = PayrollMinutes::of($new);
        $this->assertSame([14, 6], [$minutes->late, $minutes->undertime]);
        // Late 6.42 + 6.64, early 2.75 + 2.85, the missing-punch day at 455.50
        $this->assertSame([
            'Less: Tardiness (14 min) 13.06', 'Less: Undertime (6 min) 5.60', 'Less: Missing punch (1 day, 480 min) 455.50',
        ], $this->lines($new));
    }

    /**
     * An item with days of [rate, late, early, undertime, missing punch?], deducted the way
     * the calculation does: each total once, or each day at its own rate.
     */
    private function itemOf(array $days, bool $perDay): PayrollItem
    {
        $cost = fn (int $minutes, float $rate) => $minutes > 0 ? round(($minutes / 60 / 8) * $rate, 2) : 0;
        $rows = [];
        $gross = 0;
        foreach ($days as $i => [$rate, $late, $early, $undertime, $missing]) {
            $gross += $rate;
            $rows[] = [
                'date' => '2026-11-' . (18 + $i), 'type' => $missing ? 'absent' : 'regular', 'rate' => $rate, 'work_mins' => $missing ? 0 : 1,
                'late' => $late, 'early' => $early, 'undertime' => $undertime,
            ] + ($missing ? ['missing_punch' => true] : []);
        }
        $deduct = fn (string $kind) => $perDay
            ? round(array_sum(array_map(fn ($row) => $cost($row[$kind], $row['rate']), $rows)), 2)
            : $cost(array_sum(array_column($rows, $kind)), $days[0][0]);
        $late = round($deduct('late') + $deduct('undertime'), 2);

        return new PayrollItem([
            'daily_rate' => $days[0][0], 'daily_breakdown' => $rows,
            'total_late_minutes' => array_sum(array_column($rows, 'late')) + array_sum(array_column($rows, 'undertime')),
            'total_early_minutes' => array_sum(array_column($rows, 'early')),
            'late_deduction' => $late, 'early_deduction' => $deduct('early'),
            'base_pay' => round($gross - $late - $deduct('early'), 2),
        ]);
    }
}
