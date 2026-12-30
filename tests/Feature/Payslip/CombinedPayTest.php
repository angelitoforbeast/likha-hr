<?php

namespace Tests\Feature\Payslip;

use App\Models\Employee;
use App\Models\EmployeeRate;
use App\Models\PayrollAdjustment;
use App\Models\PayrollItem;
use App\Models\Shift;
use App\Services\PayrollService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Feature\HolidayOt\PayrollServiceBefore018;

/**
 * S-017.8: the pay of 010 and 017 together, for 800 made-up employees (4 seeds of 200) with
 * random start dates, shifts, rates, holidays, rest days, SIL, overtime and unpaid days, and
 * every kind of adjustment.
 *
 * Against 017 alone (c67a13d) every amount is the same when the adjustment total is the same.
 * Against 010 alone (d872bfb) only the changes listed in the result of spec 017 appear: each
 * difference is worked out from those kinds, and what is left is centavos of rounding.
 */
class CombinedPayTest extends PayslipTestCase
{
    private const ADJUSTMENT_KINDS = 8;
    /** The most rounding found against the listed kinds in these 800 employees, in centavos. */
    private const ROUNDING = 3;

    /** @var array<int, array{start: string, shift: Shift}> */
    private array $made = [];

    public static function seeds(): array
    {
        return ['seed 1' => [1], 'seed 2' => [2], 'seed 3' => [3], 'seed 4' => [4]];
    }

    #[DataProvider('seeds')]
    #[TestDox('S-017.8.1 the combined pay is that of 017 alone, and differs from 010 alone only by the listed changes')]
    public function test_s_017_8_1_combined_pay(int $seed): void
    {
        $this->makeEmployees($seed, 200);

        // (a) and (b) check the combined calculation as it was before spec 018 (d5c4d2f); (c)
        // checks that 018 changed only the holiday overtime, and 027 only the holiday pay.
        $values = (new PayrollServiceBefore018())->calculateRun($this->nov);
        $combined = $this->models($values);
        $only010 = $this->itemsOf010();
        $this->assertGreaterThan(150, $combined->count());
        $this->assertSame($only010->keys()->sort()->values()->all(), $combined->keys()->sort()->values()->all());

        /* (a) 010 alone */
        $changed = 0;
        $floored = 0;
        $kinds = [];
        foreach ($combined as $id => $new) {
            $old = $only010[$id];
            $name = "seed {$seed}, employee {$id}";
            foreach (['adjustments', 'adjustment_lines', 'notes', 'ot_pay', 'total_deductions', 'daily_rate', 'total_work_minutes'] as $field) {
                $this->assertSame(json_encode($old->{$field}), json_encode($new->{$field}), "{$name}: {$field}");
            }
            // The adjustment reaches the pay exactly once, on both sides.
            foreach ([$old, $new] as $item) {
                $this->assertSame(
                    $this->cents($item->gross_pay) + $this->cents($item->total_earnings) - $this->cents($item->total_deductions) + $this->cents($item->adjustments),
                    $this->cents($item->final_pay),
                    "{$name}: final pay"
                );
            }
            // A basic pay cut off at 0 hides part of the difference.
            if ((float) $old->base_pay <= 0 || (float) $new->base_pay <= 0) {
                $floored++;
                continue;
            }
            $actual = $this->cents($new->final_pay) - $this->cents($old->final_pay);
            $left = $actual - $this->listedChange($id, $old);
            $this->assertLessThanOrEqual(self::ROUNDING, abs(round($left, 1)), "{$name}: " . round($left, 1) . ' centavos are none of the listed changes');
            $changed += $actual !== 0 ? 1 : 0;
            $kinds[$id % self::ADJUSTMENT_KINDS] = true;
        }
        $this->assertGreaterThan(100, $changed, 'the listed changes are exercised');
        $this->assertLessThan(10, $floored);
        $this->assertCount(self::ADJUSTMENT_KINDS, $kinds);

        /* (c) spec 018: only the overtime on a holiday the employee is eligible for, from the start date and not on a rest day */
        $present = $this->models((new PayrollService())->calculateRun($this->nov));
        $this->assertSame($combined->keys()->all(), $present->keys()->all());
        // Spec 027: with the holiday pay of a regular holiday made a whole day, worked out on its own.
        $whole = [];
        foreach ($values as $id => $itemValues) {
            $whole[$id] = $this->withWholeHolidayPay($itemValues, $this->wholeHolidayPay($id, (float) $itemValues['daily_rate']));
        }
        $moved = array_filter($whole, fn ($itemValues, $id) => $this->cents($itemValues['final_pay']) !== $this->cents($values[$id]['final_pay']), ARRAY_FILTER_USE_BOTH);
        $this->assertGreaterThan(20, count($moved), 'the holiday pay of spec 027 is exercised');
        $whole = $this->models($whole);
        $holidayOt = 0;
        $carried = 0;
        foreach ($present as $id => $new) {
            $old = $whole[$id];
            $name = "seed {$seed}, employee {$id}";
            $expected = $this->holidayOtChange($id, (float) $old->daily_rate);
            $holidayOt += $expected ? 1 : 0;
            // To the cent: a line of two holidays is a sum of floats.
            $cents = fn (PayrollItem $item) => array_map(fn ($line) => ['amount' => $this->cents($line['amount'])] + $line, $item->earnings_breakdown);
            $this->assertSame(json_encode($cents($old)), json_encode($cents($new)), "{$name}: earnings_breakdown (027)");
            foreach (array_diff($new->getFillable(), ['ot_pay', 'gross_pay', 'final_pay', 'daily_breakdown', 'earnings_breakdown']) as $field) {
                $this->assertSame(json_encode($old->{$field}), json_encode($new->{$field}), "{$name}: {$field} (018)");
            }
            $difference = array_sum(array_column($expected, 'cents'));
            foreach (['ot_pay', 'gross_pay', 'final_pay'] as $field) {
                $this->assertSame($this->cents($old->{$field}) + $difference, $this->cents($new->{$field}), "{$name}: {$field} (018)");
            }
            $matched = [];
            $rowCents = 0;
            foreach ($new->daily_breakdown as $i => $row) {
                $before = $old->daily_breakdown[$i];
                $multiplier = $row['ot_multiplier'] ?? null;
                $this->assertSame(($row['ot_rate'] ?? null) !== null, $multiplier !== null, "{$name}: {$row['date']} multiplier");
                $rowCents += $this->cents($row['ot_amount'] ?? 0);
                if ($multiplier !== null) {
                    $holiday = $expected[$row['date']] ?? null;
                    $this->assertEquals($holiday['multiplier'] ?? 1.25, $multiplier, "{$name}: {$row['date']} multiplier");
                    $atOldRate = $this->cents(round(($row['ot'] / 60 / 8) * $row['ot_rate'] * 1.25, 2));
                    $this->assertSame($atOldRate + ($holiday['cents'] ?? 0), $this->cents($row['ot_amount']), "{$name}: {$row['date']} ot_amount");
                    if ($holiday) {
                        $matched[] = $row['date'];
                    }
                    if (array_key_exists('ot_amount', $before)) {
                        // The same row: only the amount moves.
                        $this->assertSame($atOldRate, $this->cents($before['ot_amount']), "{$name}: {$row['date']} old ot_amount");
                        unset($row['ot_multiplier'], $row['ot_amount'], $before['ot_amount']);
                    } else {
                        // A SIL row that replaced the day's row now keeps the day's overtime.
                        $this->assertSame(['sil', 0], [$before['type'], $before['ot']], "{$name}: {$row['date']}");
                        unset($row['ot'], $row['ot_rate'], $row['ot_multiplier'], $row['ot_amount'], $before['ot']);
                        $carried++;
                    }
                }
                $this->assertSame($before, $row, "{$name}: {$row['date']} (018)");
            }
            $this->assertSame($this->cents($new->ot_pay), $rowCents, "{$name}: ot_pay is the sum of the day amounts");
            $this->assertSame(array_keys($expected), $matched, "{$name}: each holiday OT day once");
        }
        $this->assertGreaterThan(5, $holidayOt, 'holiday overtime is exercised');
        $this->assertGreaterThan(0, $carried, 'a SIL row over a day with overtime is exercised');

        /* (b) 017 alone: one adjustment per employee, with the same total */
        $lines = DB::table('payroll_adjustments')->count();
        DB::table('payroll_adjustments')->delete();
        foreach ($combined as $id => $new) {
            if ((float) $new->adjustments !== 0.0) {
                $this->adjustment(Employee::find($id), (float) $new->adjustments);
            }
        }
        $this->assertGreaterThan(DB::table('payroll_adjustments')->count(), $lines, 'several lines became one');
        $only017 = $this->models((new PayrollServiceOf017Alone())->calculateRun($this->nov));
        $this->assertSame($only017->keys()->all(), $combined->keys()->all());
        foreach ($combined as $id => $new) {
            foreach (array_diff($new->getFillable(), ['adjustment_lines', 'notes']) as $field) {
                $this->assertSame(json_encode($only017[$id]->{$field}), json_encode($new->{$field}), "seed {$seed}, employee {$id}: {$field}");
            }
        }
    }

    private function models(array $items): \Illuminate\Support\Collection
    {
        return collect($items)->map(fn (array $values) => new PayrollItem($values));
    }

    private function itemsOf010(): \Illuminate\Support\Collection
    {
        (new PayrollServiceBefore017())->computePayroll($this->nov);
        $items = PayrollItem::where('payroll_run_id', $this->nov->id)->get()->keyBy('employee_id');
        PayrollItem::where('payroll_run_id', $this->nov->id)->delete();

        return $items;
    }

    private function cents(mixed $amount): int
    {
        return PayrollAdjustment::toCents($amount);
    }

    /**
     * Spec 027, worked out on its own: the regular holidays with an attendance row, from the start
     * date, that the employee is eligible for and that have no half-day SIL => that day's rate.
     *
     * @return array<string, float>
     */
    private function wholeHolidayPay(int $id, float $itemRate): array
    {
        $employee = Employee::find($id);
        $halfSil = DB::table('sil_applications')->where('employee_id', $id)->where('days', '<', 1)->pluck('sil_date')
            ->map(fn ($date) => substr($date, 0, 10))->all();
        $pay = [];
        foreach (DB::table('attendance_days')->where('employee_id', $id)->orderBy('work_date')->pluck('work_date') as $date) {
            $date = substr($date, 0, 10);
            if (in_array($date, ['2026-11-12', '2026-11-23'], true) && $date >= $this->made[$id]['start']
                && $employee->isHolidayEligibleForDate($date) && !in_array($date, $halfSil, true)) {
                $pay[$date] = EmployeeRate::getActiveRate($id, $date) ?? $itemRate;
            }
        }

        return $pay;
    }

    /**
     * Spec 018, worked out on its own: date => its multiplier and how much its overtime
     * changes, in centavos. A regular holiday 2.6 and a special day 1.69 instead of 1.25, when
     * the employee is eligible on it, it is not a rest day, and it is not before the start date.
     *
     * @return array<string, array{multiplier: float, cents: int}>
     */
    private function holidayOtChange(int $id, float $itemRate): array
    {
        $employee = Employee::find($id);
        $multipliers = ['2026-11-12' => 2.6, '2026-11-13' => 1.69, '2026-11-23' => 2.6];
        $changes = [];
        foreach (DB::table('attendance_days')->where('employee_id', $id)->where('approved_overtime_minutes', '>', 0)->get() as $day) {
            $date = substr($day->work_date, 0, 10);
            if (!isset($multipliers[$date]) || $date < $this->made[$id]['start'] || $employee->isDayOff($date) || !$employee->isHolidayEligibleForDate($date)) {
                continue;
            }
            $rate = EmployeeRate::getActiveRate($id, $date) ?? $itemRate;
            $hours = $day->approved_overtime_minutes / 60 / 8;
            $changes[$date] = [
                'multiplier' => $multipliers[$date],
                'cents'      => $this->cents(round($hours * $rate * $multipliers[$date], 2)) - $this->cents(round($hours * $rate * 1.25, 2)),
            ];
        }

        return $changes;
    }

    /** What the listed changes come to for an employee, in centavos before rounding. */
    private function listedChange(int $id, PayrollItem $old): float
    {
        $employee = Employee::find($id);
        $required = $this->made[$id]['shift']->required_work_minutes;
        $days = DB::table('attendance_days')->where('employee_id', $id)->get()->keyBy(fn ($row) => substr($row->work_date, 0, 10));
        $sils = DB::table('sil_applications')->where('employee_id', $id)->get()->keyBy(fn ($row) => substr($row->sil_date, 0, 10));
        $several = EmployeeRate::where('employee_id', $id)->where('effective_date', '<=', '2026-11-25')
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>=', '2026-11-11'))->count() > 1;
        $cost = fn (int $minutes, float $rate) => $minutes > 0 ? round(($minutes / 60 / 8) * $rate, 2) : 0.0;

        $change = 0.0;
        for ($date = '2026-11-11'; $date < $this->made[$id]['start']; $date = date('Y-m-d', strtotime("{$date} +1 day"))) {
            $day = $days[$date] ?? null;
            if ($day && $day->payable_work_minutes > 0) {
                continue; // worked: as before
            }
            $rate = EmployeeRate::getActiveRate($id, $date) ?? (float) $old->daily_rate;
            $eligible = $employee->isHolidayEligibleForDate($date);
            $sil = $sils[$date] ?? null;
            if ($sil) {
                $change -= $rate * $sil->days;
            }
            if (!$day && $eligible && in_array($date, ['2026-11-12', '2026-11-23'], true)) {
                $change -= $rate;
            }
            $paidAsHoliday = $eligible && in_array($date, ['2026-11-12', '2026-11-13', '2026-11-23'], true);
            if ($day && !$paidAsHoliday && !$employee->isDayOff($date)) {
                // The unpaid day: its rate less its minutes, which need not be the same amount.
                [$paid, $late, $early] = [$rate, $day->computed_late_minutes, $day->computed_early_minutes];
                $undertime = max(0, $required - $late - $early);
                if ($sil && $sil->days < 1) {
                    $short = (int) round($required / 2);
                    [$paid, $late, $early, $undertime] = [$rate / 2, min($late, $short), 0, $short - min($late, $short)];
                }
                $deducted = $several ? $rate : (float) $old->daily_rate;
                $change -= $paid - $cost($late, $deducted) - $cost($early, $deducted) - $cost($undertime, $deducted);
            }
        }

        return $change * 100;
    }

    /** The made-up employees. The order of the random calls is fixed: a seed always gives the same ones. */
    private function makeEmployees(int $seed, int $count): void
    {
        mt_srand($seed);
        DB::table('employees')->update(['status' => 'inactive']);
        $this->holiday('2026-11-12', 'regular');
        $this->holiday('2026-11-13', 'special');
        $this->holiday('2026-11-23', 'regular');
        $shifts = [$this->lateLunch];
        foreach ([420, 540] as $required) {
            $shifts[$required] = Shift::create([
                'name' => "{$required} minutes", 'start_time' => '08:00:00', 'end_time' => '18:00:00',
                'lunch_start' => '12:00:00', 'lunch_end' => '13:00:00', 'required_work_minutes' => $required,
            ]);
        }
        // Enough on top that no final pay is cut off at 0.
        $this->insert('benefit_types', ['name' => 'Fixed Allowance', 'category' => 'earning', 'unit' => 'fixed']);
        $pick = fn (array $list) => $list[array_rand($list)];
        $rates = [440.00, 455.50, 400.00, 455.55, 717.35];

        for ($i = 0; $i < $count; $i++) {
            $start = '2026-11-' . mt_rand(12, 25);
            $employee = Employee::create(['zkteco_id' => "p{$i}", 'full_name' => "Made up {$i}", 'status' => 'active']);
            $this->activeFrom($employee, $start);
            $shift = $shifts[array_rand($shifts)];
            $this->insert('employee_shift_assignments', ['employee_id' => $employee->id, 'shift_id' => $shift->id, 'effective_date' => '2026-01-01']);
            $this->insert('employee_status_history', [
                'employee_id' => $employee->id, 'employment_status_id' => DB::table('employment_statuses')->value('id'), 'effective_from' => '2026-01-01',
            ]);
            if (mt_rand(0, 2) === 0) {
                $this->holidayEligible($employee, false);
            }
            switch (mt_rand(0, 5)) {
                case 2: // a second rate inside the cutoff
                    $first = $pick($rates);
                    $until = mt_rand(12, 20);
                    $this->rate($employee, $first, '2026-01-01', "2026-11-{$until}");
                    $this->rate($employee, $pick($rates), '2026-11-' . ($until + 1));
                    break;
                case 3: // a gap between two rates
                    $this->rate($employee, $pick($rates), '2026-01-01', '2026-11-10');
                    $this->rate($employee, $pick($rates), '2026-11-' . mt_rand(12, 20));
                    break;
                case 4:
                    $this->rate($employee, $pick($rates), '2026-11-' . mt_rand(12, 24));
                    break;
                case 5: // the old pay_rates table
                    $this->insert('pay_rates', [
                        'employee_id' => $employee->id, 'rate_type' => 'daily', 'amount' => $pick($rates), 'effective_from' => '2026-01-01',
                    ]);
                    $this->rate($employee, $pick($rates), '2026-11-19');
                    break;
                default:
                    $this->rate($employee, $pick($rates), '2026-01-01');
            }
            for ($number = 11; $number <= 25; $number++) {
                $date = "2026-11-{$number}";
                if (mt_rand(0, 9) === 0) {
                    $this->restDay($employee, $date);
                }
                if (mt_rand(0, 9) === 0) {
                    $this->sil($employee, $date, mt_rand(0, 1) ? 1.0 : 0.5);
                }
                $kind = $date >= $start ? mt_rand(0, 5) : mt_rand(2, 9);
                if ($kind <= 2) {
                    $late = $pick([0, 0, 7, 12, 33]);
                    $early = $pick([0, 0, 5, 64]);
                    $payable = max(1, $shift->required_work_minutes - $late - $early - $pick([0, 0, 3, 72]));
                    $this->storedDay($employee, $date, ['08:00', '12:00', '13:00', '17:00'], $payable, $late, $early, $shift);
                } elseif ($kind <= 5) {
                    $this->storedDay($employee, $date, ['08:00', null, null, null], 0, $pick([0, 0, 60, 72, 300]), $pick([0, 0, 64, 121, 300]), $shift);
                }
                if ($kind <= 5 && mt_rand(0, 5) === 0) {
                    $this->approveOvertime($employee, $date, $pick([30, 60, 95]));
                }
            }
            $this->benefit($employee, 'Fixed Allowance', 100000);
            $this->giveAdjustments($employee);
            $this->made[$employee->id] = ['start' => $start, 'shift' => $shift];
        }
    }

    /** By employee id and not at random, so it changes nothing else about the employee. */
    private function giveAdjustments(Employee $employee): void
    {
        $rows = match ($employee->id % self::ADJUSTMENT_KINDS) {
            0 => [],
            1 => [[150.25, 'Bonus', null]],
            2 => [[100, 'Bonus', null], [-20, 'House rent', null]],
            3 => [[0.1, 'A', null], [0.2, 'B', null], [-1000.55, 'House rent', 'An old note'], [33.35, 'A', null]],
            4 => [[75.5, null, 'Transport']],
            5 => [[0, null, 'Only a note']],
            6 => [[-60.05, null, null], [0, null, 'Only a note'], [12.34, 'Meal', null]],
            7 => [[50, 'In', null], [-50, 'Out', null]],
        };
        foreach ($rows as [$amount, $name, $notes]) {
            $this->adjustment($employee, $amount, $name, $notes);
        }
    }
}
