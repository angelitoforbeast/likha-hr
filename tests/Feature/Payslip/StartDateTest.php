<?php

namespace Tests\Feature\Payslip;

use App\Models\Employee;
use App\Models\EmployeeActiveStatus;
use App\Models\PayrollItem;
use App\Models\Shift;
use App\Services\PayrollMinutes;
use App\Services\ScheduleResolver;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * S-017.1: payroll counts from the employee's first active date. A day before it counts
 * only when it has payable minutes, and is then paid exactly as before.
 */
class StartDateTest extends PayslipTestCase
{
    /* ── 1.1 ── */

    #[TestDox('S-017.1.1 the example: 7 required, 7 worked, 0 absent, late 12, UT 64, 3,010.33 as before')]
    public function test_s_017_1_1_example(): void
    {
        $this->exampleDays($this->a);
        [$old, $new] = $this->compare($this->a, 'example');

        $this->assertEquals([14, 8, 6, 492, 64, '3010.33'], [
            $old->required_mandays, $old->days_worked, $old->absent_days, $old->total_late_minutes, $old->total_early_minutes, $old->final_pay,
        ]);
        $this->assertEquals([7, 7, 0], [$new->required_mandays, $new->days_worked, $new->absent_days]);
        $this->assertSame('3010.33', $new->base_pay);
        $this->assertSame('3010.33', $new->final_pay);
        $this->assertSame('0.00', $new->absence_deduction);
        $this->assertSamePay($old, $new);

        $minutes = PayrollMinutes::of($new);
        $this->assertSame([12, 64, 0], [$minutes->late, $minutes->undertime, $minutes->missing]);
        $this->assertSame(['Less: Tardiness (12 min) 11.00', 'Less: Undertime (64 min) 58.67'], $this->lines($new));

        foreach (range(11, 17) as $day) {
            $row = $this->row($new, "2026-11-{$day}");
            $this->assertSame('before_start', $row['type']);
            $this->assertEquals([0, 0, 0, 0, 0], [$row['late'], $row['early'], $row['undertime'], $row['work_mins'], $row['amount']]);
            $this->assertStringContainsString('Before start', $this->payslipRow($new, "2026-11-{$day}"));
            $this->assertSame($day === 16 ? [self::PUNCH_WARNING] : null, $row['warnings'] ?? null);
        }
        $this->assertSame('10:27', $this->row($new, '2026-11-16')['time_in']);
        $row = $this->payslipRow($new, '2026-11-16');
        $this->assertStringContainsString('10:27', $row);
        $this->assertStringContainsString(self::PUNCH_WARNING, $row);
        $this->assertStringNotContainsString('₱', $row, 'a day before the start shows no rate and no amount');

        $row = $this->payslipRow($new, '2026-11-18');
        $this->assertStringContainsString('12m', $row);
        $this->assertStringContainsString('64m', $row);
        $page = $this->payslip($new);
        $this->assertStringContainsString('Required Days 7 Days Worked 7 Absent 0 Late + UT (min) 76', $page);
        $this->assertStringContainsString('Gross Basic (7 days worked) ₱3,080.00', $page);
        $this->assertStringNotContainsString('Absences', $page);
        $this->assertStringNotContainsString('Less: Missing punch', $page);
        $this->assertStringContainsString('12m 64m', $page, 'the totals row');
    }

    #[TestDox('S-017.7.4 the example with +100 and -20 pays 3,090.33')]
    public function test_s_017_7_4_example_with_lines(): void
    {
        $this->exampleDays($this->a);
        $this->adjustment($this->a, 100, 'Bonus');
        $this->adjustment($this->a, -20, 'House rent');
        [$old, $new] = $this->compare($this->a, 'example, +100 and -20');

        $this->assertSame(['3010.33', '80.00', '3090.33'], [$new->base_pay, $new->adjustments, $new->final_pay]);
        $this->assertEquals([['name' => 'Bonus', 'amount' => 100], ['name' => 'House rent', 'amount' => -20]], $new->adjustment_lines);
        $this->assertSamePay($old, $new);
    }

    /* ── 1.2 ── */

    #[TestDox('S-017.1.2 the start on the first day, the last day and before the cutoff')]
    public function test_s_017_1_2_start_around_the_cutoff(): void
    {
        DB::table('employee_rates')->where('employee_id', $this->a->id)->update(['effective_date' => '2026-11-01']);
        $this->shiftFrom($this->a, $this->lateLunch, '2026-11-01');
        $this->punchedDay($this->a, '2026-11-25', self::FULL_DAY);

        foreach (['2026-11-01' => 'before the cutoff', '2026-11-11' => 'on its first day'] as $start => $label) {
            $this->moveStart($this->a, $start);
            [$old, $new] = $this->compare($this->a, "start {$label}");
            $this->assertSame($this->comparableItem($old), $this->comparableItem($new), "a start {$label} changes nothing");
        }

        $this->moveStart($this->a, '2026-11-25');
        [$old, $new] = $this->compare($this->a, 'start on its last day');
        $this->assertEquals([15, 1, 14], [$old->required_mandays, $old->days_worked, $old->absent_days]);
        $this->assertEquals([1, 1, 0], [$new->required_mandays, $new->days_worked, $new->absent_days]);
        $this->assertSamePay($old, $new);
        $this->assertSame(14, collect($this->types($new))->filter(fn ($type) => $type === 'before_start')->count());
    }

    #[TestDox('S-017.1.2 a start after the whole cutoff: no pay and no absence, and the payslip and the list say why')]
    public function test_s_017_1_2_start_after_the_cutoff(): void
    {
        DB::table('employee_rates')->where('employee_id', $this->a->id)->update(['effective_date' => '2026-11-01']);
        $this->moveStart($this->a, '2026-11-26');
        [$old, $new] = $this->compare($this->a, 'start after it');

        $this->assertEquals([15, 0, 15], [$old->required_mandays, $old->days_worked, $old->absent_days]);
        $this->assertEquals([0, 0, 0], [$new->required_mandays, $new->days_worked, $new->absent_days]);
        $this->assertSame('0.00', $new->final_pay);
        $this->assertSamePay($old, $new);
        $this->assertSame(['before_start'], array_values(array_unique($this->types($new))));
        $this->assertCount(15, $new->daily_breakdown);

        $text = 'No regular workday is counted before the start date. Fixed benefits, deductions, approved overtime and adjustments may still apply.';
        $this->assertStringContainsString($text, $this->payslip($new));
        $list = $this->text($this->actingAs($this->c)->get("/payroll/{$this->nov->id}")->assertStatus(200)->getContent());
        $this->assertStringContainsString("Employee A {$text}", $list);
    }

    #[TestDox('S-017.1.2 a start after the whole cutoff leaves allowances and deductions per cutoff as they are today')]
    public function test_s_017_1_2_fixed_benefits_are_not_touched(): void
    {
        DB::table('employee_rates')->where('employee_id', $this->a->id)->update(['effective_date' => '2026-11-01']);
        $this->moveStart($this->a, '2026-11-26');
        $this->insert('benefit_types', ['name' => 'Fixed Allowance', 'category' => 'earning', 'unit' => 'fixed']);
        $this->benefit($this->a, 'Fixed Allowance', 500);
        $this->benefit($this->a, 'SSS Premium', 200);

        [$old, $new] = $this->compare($this->a, 'start after it, fixed allowance 500 and SSS 200');
        $this->assertSame('300.00', $new->final_pay);
        $this->assertSamePay($old, $new);

        // The message must not deny the 300.00 it stands beside.
        $text = 'No regular workday is counted before the start date. Fixed benefits, deductions, approved overtime and adjustments may still apply.';
        $list = $this->text($this->actingAs($this->c)->get("/payroll/{$this->nov->id}")->assertStatus(200)->getContent());
        $print = $this->text($this->actingAs($this->c)->get("/payroll/{$this->nov->id}/export-pdf")->assertStatus(200)->getContent());
        $csv = $this->actingAs($this->c)->get("/payroll/{$this->nov->id}/export-csv")->assertStatus(200)->streamedContent();
        foreach (['payslip' => $this->payslip($new), 'list' => $list, 'print view' => $print, 'csv' => $csv] as $place => $page) {
            $this->assertStringContainsString($text, $page, $place);
            $this->assertStringContainsString('300.00', $page, $place);
            $this->assertStringNotContainsString('no day is counted', $page, $place);
        }
    }

    /* ── 1.3 ── */

    #[TestDox('S-017.1.3 the start date of every history: none, inactive first, reactivated, two rows on one date, a row added later')]
    public function test_s_017_1_3_start_date_rule(): void
    {
        $start = fn () => EmployeeActiveStatus::startDateFor($this->a->id);
        $history = function (array $rows) {
            DB::table('employee_active_statuses')->where('employee_id', $this->a->id)->delete();
            foreach ($rows as $row) {
                $this->activeFrom($this->a, ...$row);
            }
        };

        $history([]);
        $this->assertNull($start(), 'no rows');

        $history([['2026-11-18', 'inactive'], ['2026-11-20', 'active']]);
        $this->assertNull($start(), 'the earliest row is inactive');

        $history([['2026-06-01', 'active', '2026-08-31'], ['2026-09-01', 'inactive', '2026-11-17'], ['2026-11-18', 'active']]);
        $this->assertSame('2026-06-01', $start(), 'coming back does not move the start');

        // Two rows on the earliest date: the status the app uses on that date decides.
        foreach ([['inactive', 'active', '2026-11-18'], ['active', 'inactive', null]] as [$first, $second, $expected]) {
            $history([['2026-11-18', $first], ['2026-11-18', $second]]);
            $this->assertSame($expected, $start(), "{$first} then {$second}");
            $this->assertSame($expected !== null, ScheduleResolver::forEmployee($this->a, '2026-11-18')->isActive($this->a, '2026-11-18'));
        }

        $history([['2026-11-18', 'active'], ['2026-11-13', 'active']]);
        $this->assertSame('2026-11-13', $start(), 'a row added later with an earlier date');

        $other = $this->hire('951', 'Employee B', '2026-10-02');
        $this->assertSame('2026-10-02', EmployeeActiveStatus::startDateFor($other->id), "another employee's rows do not count");
    }

    #[TestDox('S-017.1.3 without a start date the payroll is exactly the one of before')]
    public function test_s_017_1_3_no_start_date_changes_nothing(): void
    {
        $this->exampleDays($this->a);

        foreach (['no rows' => [], 'inactive first' => [['2026-11-18', 'inactive', '2026-11-19'], ['2026-11-20', 'active']]] as $label => $rows) {
            DB::table('employee_active_statuses')->where('employee_id', $this->a->id)->delete();
            foreach ($rows as $row) {
                $this->activeFrom($this->a, ...$row);
            }
            [$old, $new] = $this->compare($this->a, $label);
            $this->assertEquals([14, 8, 6], [$new->required_mandays, $new->days_worked, $new->absent_days]);
            $this->assertSame($this->comparableItem($old), $this->comparableItem($new), $label);
            $this->assertSame([], PayrollMinutes::of($new)->warnings);
        }
    }

    /* ── 1.4 ── */

    #[TestDox('S-017.1.4 work before the start is paid and counted to the cent as before, and warns on its row, the top and the list')]
    public function test_s_017_1_4_work_before_the_start(): void
    {
        $this->shiftFrom($this->a, $this->lateLunch, '2026-11-01');
        $this->exampleDays($this->a);
        $this->punchedDay($this->a, '2026-11-12', ['08:20:00', '14:00:00', '15:00:00', '16:30:00']);
        $this->punchedDay($this->a, '2026-11-13', ['08:00:00', '14:00:00']);
        $this->benefit($this->a, 'Rice Allowance', 20);

        [$old, $new] = $this->compare($this->a, 'two worked days before the start');
        $this->assertEquals([14, 10, 4], [$old->required_mandays, $old->days_worked, $old->absent_days]);
        $this->assertEquals([9, 9, 0], [$new->required_mandays, $new->days_worked, $new->absent_days]);
        $this->assertSamePay($old, $new);
        // 3,010.33 and 440 less 50 min, and 440 less 120 min; rice for 8.5 days
        $this->assertEquals(3010.33 + 394.17 + 330.00, (float) $new->base_pay);
        $this->assertSame($old->earnings_breakdown, $new->earnings_breakdown);

        foreach (['2026-11-12', '2026-11-13'] as $date) {
            $row = $this->row($new, $date);
            $this->assertSame([self::WORKED_WARNING], $row['warnings']);
            unset($row['warnings']);
            $this->assertEquals($this->row($old, $date), $row, 'only the warning is added to the row');
            $this->assertStringContainsString(self::WORKED_WARNING, $this->payslipRow($new, $date));
        }
        $this->assertArrayNotHasKey('warnings', $this->row($new, '2026-11-18'));

        $page = $this->payslip($new);
        $this->assertLessThan(strpos($page, 'Daily Breakdown'), strpos($page, self::WORKED_WARNING), 'the warning is at the top too');
        $list = $this->text($this->actingAs($this->c)->get("/payroll/{$this->nov->id}")->assertStatus(200)->getContent());
        $this->assertStringContainsString('Needs check: ' . self::WORKED_WARNING, $list);
    }

    /* ── 1.5 ── */

    #[TestDox('S-017.1.5 a regular holiday before the start: worked is paid as before, not worked is not paid to an eligible employee')]
    public function test_s_017_1_5_regular_holiday(): void
    {
        $this->shiftFrom($this->a, $this->lateLunch, '2026-11-01');
        $this->exampleDays($this->a);
        $this->holiday('2026-11-12', 'regular');
        $this->holiday('2026-11-13', 'regular');
        $this->punchedDay($this->a, '2026-11-13', self::FULL_DAY);

        $this->holidayEligible($this->a, true);
        [$old, $new] = $this->compare($this->a, 'regular holidays, one worked, eligible');
        // Nov 13 worked: 440 + 440 premium, as before. Nov 12 not worked: its 440 is not paid.
        $this->assertSame(['4330.33', '3890.33'], [$old->final_pay, $new->final_pay]);
        $this->assertSame($old->base_pay, $new->base_pay);
        $this->assertEquals($this->earning($old, 'Regular Holiday Pay (Double Pay Premium)'), $this->earning($new, 'Regular Holiday Pay (Double Pay Premium)'));
        $this->assertNull($this->earning($new, 'Holiday Pay (Regular)'));
        $this->assertSame($old->holiday_earnings_detail, $new->holiday_earnings_detail);
        $this->assertSame(['before_start', 'holiday'], [$this->types($new)['2026-11-12'], $this->types($new)['2026-11-13']]);

        $this->holidayEligible($this->a, false);
        [$old, $new] = $this->compare($this->a, 'regular holidays, one worked, not eligible');
        $this->assertSamePay($old, $new);
        $this->assertSame(['before_start', 'regular'], [$this->types($new)['2026-11-12'], $this->types($new)['2026-11-13']]);
    }

    #[TestDox('S-017.1.5 a special holiday before the start pays as before, worked or not, eligible or not')]
    public function test_s_017_1_5_special_holiday(): void
    {
        $this->shiftFrom($this->a, $this->lateLunch, '2026-11-01');
        $this->exampleDays($this->a);
        $this->holiday('2026-11-12', 'special');
        $this->holiday('2026-11-13', 'special');
        $this->punchedDay($this->a, '2026-11-13', self::FULL_DAY);

        foreach ([true, false] as $eligible) {
            $this->holidayEligible($this->a, $eligible);
            [$old, $new] = $this->compare($this->a, 'special holidays, one worked, ' . ($eligible ? 'eligible' : 'not eligible'));
            $this->assertSamePay($old, $new);
            $this->assertSame($eligible ? '3582.33' : '3450.33', $new->final_pay);
            $this->assertSame('before_start', $this->types($new)['2026-11-12']);
            $this->assertSame([self::WORKED_WARNING], $this->row($new, '2026-11-13')['warnings']);
        }
    }

    #[TestDox('S-017.1.5 a holiday before the start with punches and no payable minutes was unpaid and stays unpaid')]
    public function test_s_017_1_5_holiday_with_one_punch(): void
    {
        $this->shiftFrom($this->a, $this->lateLunch, '2026-11-01');
        $this->exampleDays($this->a);
        $this->holidayEligible($this->a, true);
        $this->holiday('2026-11-12', 'regular');
        $this->punchedDay($this->a, '2026-11-12', ['08:00:00']);

        [$old, $new] = $this->compare($this->a, 'regular holiday with one punch');
        $this->assertSamePay($old, $new);
        $this->assertSame([self::PUNCH_WARNING], $this->row($new, '2026-11-12')['warnings'], 'it paid nothing before, so no holiday pay was left out');
        $this->assertSame([], $new->holiday_earnings_detail);
    }

    #[TestDox('S-017.1.5 a rest day before the start: worked or not it pays 0 as before; only an unworked regular holiday on it is lost')]
    public function test_s_017_1_5_rest_day(): void
    {
        $this->shiftFrom($this->a, $this->lateLunch, '2026-11-01');
        $this->exampleDays($this->a);
        $this->restDay($this->a, '2026-11-12');
        $this->restDay($this->a, '2026-11-13');
        $this->punchedDay($this->a, '2026-11-13', self::FULL_DAY);
        $this->approveOvertime($this->a, '2026-11-13', 60);

        [$old, $new] = $this->compare($this->a, 'rest days, one worked');
        $this->assertSamePay($old, $new);
        $this->assertEquals([7, 7, 0], [$new->required_mandays, $new->days_worked, $new->absent_days]);
        $this->assertSame(['before_start', 'rest_day_worked'], [$this->types($new)['2026-11-12'], $this->types($new)['2026-11-13']]);
        $this->assertSame([self::WORKED_WARNING], $this->row($new, '2026-11-13')['warnings']);

        $this->holidayEligible($this->a, true);
        $this->holiday('2026-11-12', 'regular');
        [$old, $new] = $this->compare($this->a, 'a regular holiday on the unworked rest day');
        $this->assertSame(['3450.33', '3010.33'], [$old->final_pay, $new->final_pay]);
    }

    #[TestDox('S-017.1.5 SIL before the start: none is paid on a day without work; on a worked day it pays as before')]
    public function test_s_017_1_5_sil(): void
    {
        $this->shiftFrom($this->a, $this->lateLunch, '2026-11-01');
        $this->exampleDays($this->a);
        $before = fn (string $label) => $this->compare($this->a, $label);

        $this->sil($this->a, '2026-11-12');
        [$old, $new] = $before('whole SIL without work');
        $this->assertSame(['3450.33', '3010.33'], [$old->final_pay, $new->final_pay]);
        $this->assertSame('before_start', $this->types($new)['2026-11-12']);

        $this->silDays('2026-11-12', 0.5);
        [$old, $new] = $before('half SIL without work');
        $this->assertSame(['3230.33', '3010.33'], [$old->final_pay, $new->final_pay]);
        $this->assertEquals([7, 0], [$new->required_mandays, $new->absent_days]);

        $this->punchedDay($this->a, '2026-11-12', ['08:00:00']);
        [$old, $new] = $before('half SIL with one punch');
        $this->assertSame(['3230.33', '3010.33'], [$old->final_pay, $new->final_pay]);
        $this->assertSame([self::PUNCH_WARNING, self::SIL_WARNING], $this->row($new, '2026-11-12')['warnings']);

        $this->silDays('2026-11-12', 1.0);
        [$old, $new] = $before('whole SIL with one punch');
        $this->assertSame(['3450.33', '3010.33'], [$old->final_pay, $new->final_pay]);

        $this->sil($this->a, '2026-11-13', 0.5);
        $this->punchedDay($this->a, '2026-11-13', ['08:00:00', '11:00:00']);
        $this->silDays('2026-11-12', 1.0, remove: true);
        [$old, $new] = $before('half SIL with 3 hours of work');
        $this->assertSamePay($old, $new);
        // 3,010.33 and 440 less the hour short of 4
        $this->assertSame('3395.33', $new->final_pay);
        $this->assertSame(['sil', [self::WORKED_WARNING]], [$this->types($new)['2026-11-13'], $this->row($new, '2026-11-13')['warnings']]);

        $this->silDays('2026-11-13', 1.0);
        [$old, $new] = $before('whole SIL with 3 hours of work');
        $this->assertSamePay($old, $new);
        $this->assertSame('regular', $this->types($new)['2026-11-13'], 'the work wins (spec 016)');
    }

    #[TestDox('S-017.1.5 approved overtime before the start is paid as before, with or without payable minutes')]
    public function test_s_017_1_5_approved_overtime(): void
    {
        $this->shiftFrom($this->a, $this->lateLunch, '2026-11-01');
        $this->exampleDays($this->a);
        $this->punchedDay($this->a, '2026-11-13', self::FULL_DAY);
        $this->approveOvertime($this->a, '2026-11-13', 120);
        [$old, $new] = $this->compare($this->a, 'overtime 120 min on a worked day');
        $this->assertSamePay($old, $new);
        $this->assertSame('137.50', $new->ot_pay);

        $this->approveOvertime($this->a, '2026-11-16', 60);
        [$old, $new] = $this->compare($this->a, 'and 60 min on the day of one punch');
        $this->assertSamePay($old, $new);
        $this->assertSame('206.25', $new->ot_pay);
        $row = $this->row($new, '2026-11-16');
        $this->assertEquals(['before_start', 60, 68.75, [self::OVERTIME_WARNING]], [$row['type'], $row['ot'], $row['ot_amount'], $row['warnings']]);
        $this->assertStringContainsString('Nov 16: 1.00h × ₱440.00 × 1.25 +₱68.75', $this->payslip($new), 'the overtime list still adds up');

        // Overtime on a rest day is not paid, before the start either.
        $this->restDay($this->a, '2026-11-16');
        [$old, $new] = $this->compare($this->a, 'the same day as a rest day');
        $this->assertSamePay($old, $new);
        $this->assertSame('137.50', $new->ot_pay);
    }

    #[TestDox('S-017.1.5 night work: the date it started on decides, whichever side of the start it ends')]
    public function test_s_017_1_5_night_work(): void
    {
        $evening = Shift::create([
            'name' => 'Evening', 'start_time' => '12:00:00', 'end_time' => '21:00:00',
            'lunch_start' => '16:00:00', 'lunch_end' => '17:00:00', 'required_work_minutes' => 480,
        ]);
        $this->shiftFrom($this->a, $evening, '2026-11-01');
        $this->punch($this->a, ['2026-11-17 12:00:00', '2026-11-17 16:00:00', '2026-11-17 17:00:00', '2026-11-18 01:11:00']);
        $this->punch($this->a, ['2026-11-18 12:00:00', '2026-11-18 16:00:00', '2026-11-18 17:00:00', '2026-11-19 00:40:00']);
        $this->computeDays($this->a, '2026-11-17', '2026-11-19');

        [$old, $new] = $this->compare($this->a, 'a night before and a night after the start');
        $this->assertSamePay($old, $new);
        $this->assertSame('880.00', $new->base_pay);
        $this->assertSame([self::WORKED_WARNING], $this->row($new, '2026-11-17')['warnings']);
        $this->assertSame('01:11', $this->row($new, '2026-11-17')['time_out']);
        $this->assertArrayNotHasKey('warnings', $this->row($new, '2026-11-18'));

        // A shift that ends after midnight gives no payable minutes (a limit of the attendance
        // compute, which also never finds its lunch punches): before the start, a day to check.
        $night = Shift::create([
            'name' => 'Night', 'start_time' => '22:00:00', 'end_time' => '06:00:00',
            'lunch_start' => '02:00:00', 'lunch_end' => '03:00:00', 'required_work_minutes' => 480,
        ]);
        $b = $this->hire('952', 'Employee B');
        $this->shiftFrom($b, $night, '2026-11-01');
        $this->punch($b, ['2026-11-17 22:00:00', '2026-11-18 05:30:00', '2026-11-18 22:00:00', '2026-11-19 05:30:00']);
        $this->computeDays($b, '2026-11-17', '2026-11-19');
        $this->assertEquals(0, DB::table('attendance_days')->where('employee_id', $b->id)->sum('payable_work_minutes'));

        [$old, $new] = $this->compare($b, '22:00–06:00 shift, no payable minutes, both sides');
        $this->assertSame('before_start', $this->types($new)['2026-11-17']);
        $this->assertSame([self::PUNCH_WARNING], $this->row($new, '2026-11-17')['warnings']);
        $this->assertTrue($this->row($new, '2026-11-18')['missing_punch'], 'its lunch punches are missing');
        $this->assertSame($old->final_pay, $new->final_pay);
    }

    /* ── 1.6 ── */

    #[TestDox('S-017.1.6 several rates and rates that start before, on or after the start pay as before')]
    public function test_s_017_1_6_rates(): void
    {
        $this->shiftFrom($this->a, $this->lateLunch, '2026-11-01');
        $this->exampleDays($this->a);
        $this->punchedDay($this->a, '2026-11-13', ['08:07:00', '14:00:00', '15:00:00', '17:00:00']);

        $cases = [
            'a rate from the start' => [[440.00, '2026-11-18']],
            'a rate from before the start' => [[440.00, '2026-11-12']],
            'a rate from after the start' => [[440.00, '2026-11-20']],
            'two rates, the second after the start' => [[440.00, '2026-11-18', '2026-11-20'], [455.50, '2026-11-21']],
            'two rates, the second on the start' => [[400.00, '2026-11-01', '2026-11-17'], [455.50, '2026-11-18']],
            'two rates, the second before the start' => [[400.00, '2026-11-01', '2026-11-12'], [455.50, '2026-11-13']],
            'one rate after the midpoint (spec 014)' => [[440.00, '2026-11-22']],
        ];
        foreach ($cases as $label => $rates) {
            DB::table('employee_rates')->where('employee_id', $this->a->id)->delete();
            foreach ($rates as $rate) {
                $this->rate($this->a, ...$rate);
            }
            [$old, $new] = $this->compare($this->a, $label);
            $this->assertSamePay($old, $new, $label);
            $this->assertSame($old->daily_rate, $new->daily_rate, $label);
            $this->assertEquals([8, 8, 0], [$new->required_mandays, $new->days_worked, $new->absent_days], $label);
        }

        DB::table('employee_rates')->where('employee_id', $this->a->id)->delete();
        $this->assertNull($this->oldItem($this->a));
        $this->assertNull($this->item($this->a), 'a start date without a rate stays out of the payroll, as before');
    }

    /* ── 1.7 ── */

    #[TestDox('S-017.1.7 allowances by day worked: a day without pay before the start gave none and gives none')]
    public function test_s_017_1_7_allowances(): void
    {
        $this->shiftFrom($this->a, $this->lateLunch, '2026-11-01');
        $this->exampleDays($this->a);
        $this->punchedDay($this->a, '2026-11-13', ['08:00:00', '10:30:00']);
        $this->benefit($this->a, 'Rice Allowance', 20);
        $this->benefit($this->a, 'SSS Premium', 250);

        [$old, $new] = $this->compare($this->a, 'rice 20 a day and SSS 250');
        $this->assertSamePay($old, $new);
        $this->assertSame($old->earnings_breakdown, $new->earnings_breakdown);
        $this->assertEquals(7.5, $this->earning($new, 'Rice Allowance')['days']);
    }

    #[TestDox('S-017.1.7 pay changes of leaving out an unpaid day: a shift that is not 480 minutes, over-deducted minutes and one centavo of rounding')]
    public function test_s_017_1_7_listed_pay_changes(): void
    {
        // Today a day with no payable minutes pays its rate less its required minutes out of
        // 480, so a 7-hour shift still pays 60 minutes of it.
        $short = Shift::create(['name' => 'Seven hours', 'start_time' => '08:00:00', 'end_time' => '16:00:00', 'lunch_start' => '12:00:00', 'lunch_end' => '13:00:00', 'required_work_minutes' => 420]);
        $a = $this->changeOf('a 7-hour shift, one punch', 440.00, $short, ['08:00', null, null, null], 0, 0);
        $this->assertSame(['3135.00', '3080.00'], $a);

        // A 9-hour shift takes 60 minutes more than the day's rate.
        $long = Shift::create(['name' => 'Nine hours', 'start_time' => '08:00:00', 'end_time' => '18:00:00', 'lunch_start' => '12:00:00', 'lunch_end' => '13:00:00', 'required_work_minutes' => 540]);
        $this->assertSame(['3025.00', '3080.00'], $this->changeOf('a 9-hour shift, one punch', 440.00, $long, ['08:00', null, null, null], 0, 0));

        // Late and early above the required minutes are taken in full.
        $this->assertSame(['2970.00', '3080.00'], $this->changeOf('late 300 and early 300', 440.00, $this->lateLunch, ['13:00', null, null, '12:00'], 300, 300));

        // Each total is rounded once, so one minute total more or less can move a centavo.
        $this->assertSame(['3188.49', '3188.50'], $this->changeOf('late 72 and undertime 408 at 455.50', 455.50, $this->lateLunch, ['09:12', null, null, '17:00'], 72, 0));
        $this->assertSame(['3188.50', '3188.50'], $this->changeOf('undertime 480 at 455.50', 455.50, $this->lateLunch, ['08:00', null, null, null], 0, 0));
        [$old, $new] = $this->changeOf('the same, with 72 undertime after the start', 455.50, $this->lateLunch, ['08:00', null, null, null], 0, 0, 72);
        $this->assertSame(1, abs((int) round(((float) $new - (float) $old) * 100)), 'one centavo, from half-centavo totals');
    }

    #[TestDox('S-017.1.8 SIL and holiday pay left out by a late start date warn on the row, the payslip, the list, the print view and the CSV')]
    public function test_s_017_1_8_left_out_pay_warns(): void
    {
        // Employee A starts on Nov 18 too, and the same holidays would warn there as well.
        DB::table('employees')->where('id', $this->a->id)->update(['status' => 'inactive']);
        // Here for years, but the first active row was only entered for Nov 18. No punches before it.
        $employee = $this->veteran('940', 'Employee L');
        $this->holidayEligible($employee, true);
        $this->activeFrom($employee, self::START);
        $this->sil($employee, '2026-11-11');
        $this->sil($employee, '2026-11-12', 0.5);
        $this->holiday('2026-11-13', 'regular');
        $this->restDay($employee, '2026-11-14');
        $this->holiday('2026-11-14', 'regular');
        $this->holiday('2026-11-15', 'regular');
        $this->sil($employee, '2026-11-15', 0.5);
        foreach (range(18, 24) as $day) {
            $this->punchedDay($employee, "2026-11-{$day}", self::FULL_DAY);
        }

        [$old, $new] = $this->compare($employee, 'a late start date: SIL 1, ½, ½ and 3 regular holidays');
        // 440 + 220 + 440 + 440 + (440 + 220)
        $this->assertSame(['5280.00', '3080.00'], [$old->final_pay, $new->final_pay]);
        $this->assertSame([
            '2026-11-11' => [self::SIL_WARNING],
            '2026-11-12' => [self::SIL_WARNING],
            '2026-11-13' => [self::HOLIDAY_WARNING],
            '2026-11-14' => [self::HOLIDAY_WARNING],
            '2026-11-15' => [self::SIL_WARNING, self::HOLIDAY_WARNING],
        ], collect($new->daily_breakdown)->filter(fn ($row) => isset($row['warnings']))->pluck('warnings', 'date')->all());

        $both = $this->payslipRow($new, '2026-11-15');
        $this->assertStringContainsString(self::SIL_WARNING, $both);
        $this->assertStringContainsString(self::HOLIDAY_WARNING, $both);
        $page = $this->payslip($new);
        $top = substr($page, 0, strpos($page, 'Daily Breakdown'));
        $list = $this->text($this->actingAs($this->c)->get("/payroll/{$this->nov->id}")->assertStatus(200)->getContent());
        $print = $this->text($this->actingAs($this->c)->get("/payroll/{$this->nov->id}/export-pdf")->assertStatus(200)->getContent());
        $csv = $this->actingAs($this->c)->get("/payroll/{$this->nov->id}/export-csv")->assertStatus(200)->streamedContent();
        foreach ([self::SIL_WARNING, self::HOLIDAY_WARNING] as $warning) {
            $this->assertSame(1, substr_count($top, $warning), 'once at the top');
            foreach (['list' => $list, 'print view' => $print, 'csv' => $csv] as $place => $text) {
                $this->assertSame(1, substr_count($text, "Needs check: {$warning}"), $place);
            }
        }

        // SIL with an unpaid punch, whole and half: both checks.
        foreach (['2026-11-11', '2026-11-12'] as $date) {
            $this->punchedDay($employee, $date, ['08:00:00']);
        }
        $new = $this->item($employee);
        foreach (['2026-11-11', '2026-11-12'] as $date) {
            $this->assertSame([self::PUNCH_WARNING, self::SIL_WARNING], $this->row($new, $date)['warnings']);
        }
    }

    #[TestDox('S-017.1.8 no such warning when nothing was left out: special holidays, not eligible, worked, after the start, no start date')]
    public function test_s_017_1_8_no_false_warning(): void
    {
        $this->holiday('2026-11-12', 'special');
        $this->holiday('2026-11-13', 'regular');
        $this->holiday('2026-11-14', 'regular');
        $this->holiday('2026-11-19', 'regular');

        // Eligible: only the unworked regular holiday (Nov 14) was left out.
        $eligible = $this->veteran('941', 'Employee M');
        $this->holidayEligible($eligible, true);
        $this->activeFrom($eligible, self::START);
        $this->punchedDay($eligible, '2026-11-13', self::FULL_DAY);
        $this->sil($eligible, '2026-11-16');
        $this->punchedDay($eligible, '2026-11-16', self::FULL_DAY);
        $this->sil($eligible, '2026-11-17', 0.5);
        $this->punchedDay($eligible, '2026-11-17', ['08:00:00', '12:30:00']);
        $this->sil($eligible, '2026-11-18');
        $new = $this->item($eligible);
        $this->assertSame([
            '2026-11-13' => [self::WORKED_WARNING],
            '2026-11-14' => [self::HOLIDAY_WARNING],
            '2026-11-16' => [self::WORKED_WARNING],
            '2026-11-17' => [self::WORKED_WARNING],
        ], collect($new->daily_breakdown)->filter(fn ($row) => isset($row['warnings']))->pluck('warnings', 'date')->all());

        $notEligible = $this->veteran('942', 'Employee N');
        $this->holidayEligible($notEligible, false);
        $this->activeFrom($notEligible, self::START);
        [$old, $new] = $this->compare($notEligible, 'not eligible, unworked holidays');
        $this->assertSamePay($old, $new);
        $this->assertSame([], PayrollMinutes::of($new)->warnings);

        $noStart = $this->veteran('943', 'Employee O');
        $this->holidayEligible($noStart, true);
        $this->sil($noStart, '2026-11-11');
        [$old, $new] = $this->compare($noStart, 'no start date, SIL and unworked holidays');
        $this->assertSamePay($old, $new);
        $this->assertSame([], PayrollMinutes::of($new)->warnings);
    }

    #[TestDox('S-017.1.9 a gap between rates, or the old pay_rates table: the unpaid day was paid at one rate and deducted at another')]
    public function test_s_017_1_9_two_rates_on_one_unpaid_day(): void
    {
        $gap = function (float $first, float $second, string $label) {
            $employee = $this->unpaidDayEmployee(self::START);
            $this->rate($employee, $first, '2026-01-01', '2026-11-10');
            $this->rate($employee, $second, '2026-11-14');

            return $this->changeWith($employee, '2026-11-16', [[0, 0]], $label);
        };
        $this->assertSame('-40.00', $gap(400, 440, '400 to Nov 10, 440 from Nov 14, one punch'));
        $this->assertSame('40.00', $gap(440, 400, '440 to Nov 10, 400 from Nov 14, one punch'));

        // No rate on the first day or the midpoint: the old table's rate is the item's rate.
        $legacy = function (float $old, float $new, string $label) {
            $employee = $this->unpaidDayEmployee('2026-11-22');
            $this->insert('pay_rates', ['employee_id' => $employee->id, 'rate_type' => 'daily', 'amount' => $old, 'effective_from' => '2026-01-01']);
            $this->rate($employee, $new, '2026-11-19');

            return $this->changeWith($employee, '2026-11-20', [[0, 0]], $label, 22);
        };
        $this->assertSame('-40.00', $legacy(400, 440, 'pay_rates 400, rate 440 from Nov 19, one punch'));
        $this->assertSame('40.00', $legacy(440, 400, 'pay_rates 440, rate 400 from Nov 19, one punch'));
    }

    #[TestDox('S-017.1.9 rounding: 0.02 either way, 0.03 over three unpaid days, and 0.01 for each unpaid day with several rates')]
    public function test_s_017_1_9_rounding(): void
    {
        $change = function (float $rate, array $unpaid, array $after, string $label) {
            $employee = $this->unpaidDayEmployee(self::START);
            $this->rate($employee, $rate, '2026-01-01');

            return $this->changeWith($employee, '2026-11-12', $unpaid, $label, 18, $after);
        };
        $this->assertSame('-0.02', $change(455.50, [[3, 1]], [2, 24, 43], 'rounding, -0.02'));
        $this->assertSame(['3123.03', '3123.01'], $this->lastPay);
        $this->assertSame('0.02', $change(455.50, [[95, 64]], [5, 5, 0], 'rounding, +0.02'));
        $this->assertSame('0.03', $change(818.40, [[100, 68], [100, 68], [56, 68]], [117, 195, 71], 'rounding, three unpaid days'));
        $this->assertSame(['5075.77', '5075.80'], $this->lastPay);

        $employee = $this->unpaidDayEmployee(self::START);
        $this->rate($employee, 455.50, '2026-01-01', '2026-11-20');
        $this->rate($employee, 440.00, '2026-11-21');
        $this->assertSame('0.06', $this->changeWith($employee, '2026-11-12', array_fill(0, 6, [72, 0]), 'rounding, several rates and six unpaid days'));
    }

    #[TestDox('S-017.1.9 SIL with an unpaid punch loses the SIL pay and what the punch paid or cost on that shift')]
    public function test_s_017_1_9_sil_with_an_unpaid_punch(): void
    {
        $cases = [
            // [required minutes, SIL days, change]
            [420, 0.5, '-247.50'], [480, 0.5, '-220.00'], [540, 0.5, '-192.50'],
            [420, 1.0, '-495.00'], [480, 1.0, '-440.00'], [540, 1.0, '-385.00'],
        ];
        foreach ($cases as [$required, $days, $expected]) {
            $employee = $this->unpaidDayEmployee(self::START, $required);
            $this->rate($employee, 440.00, '2026-01-01');
            $this->sil($employee, '2026-11-16', $days);
            $label = ($days < 1 ? 'half' : 'whole') . ' SIL, one punch, ' . ($required / 60) . '-hour shift';
            $this->assertSame($expected, $this->changeWith($employee, '2026-11-16', [[0, 0]], $label), $label);
        }
    }

    /** Old and new final pay of the last changeWith(). */
    private array $lastPay = [];

    /** An employee without a rate, on an 8-hour shift or one of $required minutes until the start. */
    private function unpaidDayEmployee(string $start, int $required = 480): Employee
    {
        static $n = 1000;
        $employee = $this->hire((string) $n++, 'Employee ' . $n, $start);
        DB::table('employee_rates')->where('employee_id', $employee->id)->delete();
        $shift = Shift::create([
            'name' => "{$required} minutes", 'start_time' => '08:00:00', 'end_time' => '18:00:00',
            'lunch_start' => '12:00:00', 'lunch_end' => '13:00:00', 'required_work_minutes' => $required,
        ]);
        $this->insert('employee_shift_assignments', ['employee_id' => $employee->id, 'shift_id' => $shift->id, 'effective_date' => '2026-01-01']);

        return $employee;
    }

    /**
     * New less old final pay, with unpaid days of [late, early] minutes from $from on, full days
     * from $firstDay to Nov 24, and [late, early, undertime] minutes taken on the last of them.
     */
    private function changeWith(Employee $employee, string $from, array $unpaid, string $label, int $firstDay = 18, array $after = [0, 0, 0]): string
    {
        foreach ($unpaid as $i => [$late, $early]) {
            $this->storedDay($employee, date('Y-m-d', strtotime("{$from} +{$i} days")), ['08:00', null, null, null], 0, $late, $early, $this->lateLunch);
        }
        foreach (range($firstDay, 24) as $day) {
            [$late, $early, $undertime] = $day === 24 ? $after : [0, 0, 0];
            $this->storedDay($employee, "2026-11-{$day}", ['08:00', '14:00', '15:00', '17:00'], 480 - $late - $early - $undertime, $late, $early, $this->lateLunch);
        }
        $this->restDay($employee, '2026-11-25');
        [$old, $new] = $this->compare($employee, $label);
        $this->lastPay = [$old->final_pay, $new->final_pay];

        return number_format((float) $new->final_pay - (float) $old->final_pay, 2, '.', '');
    }

    /** @return array{0: string, 1: string} old and new final pay of 7 full days and one unpaid day before the start */
    private function changeOf(string $label, float $rate, Shift $shift, array $times, int $late, int $early, int $shortAfter = 0): array
    {
        static $n = 960;
        $employee = $this->hire((string) $n++, 'Employee ' . $n, self::START, $rate);
        $this->insert('employee_shift_assignments', ['employee_id' => $employee->id, 'shift_id' => $shift->id, 'effective_date' => '2026-11-01']);
        $this->storedDay($employee, '2026-11-16', $times, 0, $late, $early, $shift);
        foreach (range(18, 24) as $day) {
            $this->storedDay($employee, "2026-11-{$day}", ['08:00', '14:00', '15:00', '17:00'], 480 - ($day === 24 ? $shortAfter : 0), 0, 0, $this->lateLunch);
        }
        $this->restDay($employee, '2026-11-25');
        [$old, $new] = $this->compare($employee, $label);
        $this->assertEquals([7, 7, 0], [$new->required_mandays, $new->days_worked, $new->absent_days], $label);

        return [$old->final_pay, $new->final_pay];
    }

    /* ── Helpers ── */

    /** Everything an item stores that the calculation decides, for an exact comparison. */
    private function comparableItem(PayrollItem $item): array
    {
        $values = collect($item->toArray())->except(['id', 'payroll_run_id', 'created_at', 'updated_at'])->all();
        // The one key spec 017 adds to a row without payable minutes; it changes no number.
        $values['daily_breakdown'] = array_map(fn ($row) => array_diff_key($row, ['missing_punch' => true]), $values['daily_breakdown']);

        return $values;
    }

    private function earning(PayrollItem $item, string $name): ?array
    {
        return collect($item->earnings_breakdown)->firstWhere('name', $name);
    }

    private function silDays(string $date, float $days, bool $remove = false): void
    {
        $rows = DB::table('sil_applications')->where('employee_id', $this->a->id)->whereDate('sil_date', $date);
        $this->assertSame(1, $remove ? $rows->delete() : $rows->update(['days' => $days, 'updated_at' => now()]));
    }

    private function punch(Employee $employee, array $stamps): void
    {
        foreach ($stamps as $stamp) {
            $this->insert('attendance_logs', ['employee_id' => $employee->id, 'punched_at' => $stamp, 'source_run_id' => $this->importRunId()]);
        }
    }

    private function computeDays(Employee $employee, string $from, string $to): void
    {
        $stats = ['processed' => 0, 'skipped' => 0, 'errors' => 0];
        app(\App\Services\AttendanceComputeService::class)->computeForEmployee(
            $employee->fresh(), \Carbon\Carbon::parse($from)->startOfDay(), \Carbon\Carbon::parse($to)->endOfDay(), null, $stats, false
        );
        $this->assertSame(0, $stats['errors']);
    }
}
