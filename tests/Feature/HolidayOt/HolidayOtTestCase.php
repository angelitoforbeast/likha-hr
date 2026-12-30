<?php

namespace Tests\Feature\HolidayOt;

use App\Models\Employee;
use App\Models\PayrollItem;
use App\Services\PayrollService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Payslip\PayslipTestCase;

/**
 * Fixtures of spec 018, on top of the ones of spec 017 (run Nov 11–25, 2026, the late-lunch
 * shift): "Employee H", holiday-eligible, at a made-up rate of 645.00 since January and
 * with no start date. Each test adds the holidays it needs.
 *
 * Nov 19 and Nov 20, 2026 are a Thursday and a Friday; Nov 23 is a Monday.
 */
abstract class HolidayOtTestCase extends PayslipTestCase
{
    protected const REGULAR = '2026-11-19';
    protected const SPECIAL = '2026-11-20';
    protected const ORDINARY = '2026-11-23';

    /** 60 approved minutes at 645.00: 645 / 8 = 80.625 an hour. */
    protected const OT_ORDINARY = 100.78; // × 1.25
    protected const OT_REGULAR = 209.63;  // × 2.00 × 1.30 = 2.6
    protected const OT_SPECIAL = 136.26;  // × 1.30 × 1.30 = 1.69

    protected Employee $hw;

    protected function setUp(): void
    {
        parent::setUp();
        // Only the employees of each test are computed.
        DB::table('employees')->whereIn('id', [$this->e1->id, $this->e2->id, $this->a->id])->update(['status' => 'inactive']);

        $this->hw = $this->veteran('960', 'Employee H', 645.00);
        $this->holidayEligible($this->hw, true);
    }

    /** A full day (480 minutes) with approved overtime. */
    protected function workedWithOvertime(Employee $employee, string $date, int $overtime = 60): void
    {
        $this->punchedDay($employee, $date, self::FULL_DAY);
        if ($overtime > 0) {
            $this->approveOvertime($employee, $date, $overtime);
        }
    }

    /** The values the calculation before spec 018 (d5c4d2f) gives the employee. */
    protected function oldValues(Employee $employee): array
    {
        $values = (new PayrollServiceBefore018())->calculateRun($this->nov)[$employee->id] ?? null;
        $this->assertNotNull($values);

        return $values;
    }

    /** The values the present calculation gives the employee, without saving. */
    protected function newValues(Employee $employee): array
    {
        $values = (new PayrollService())->calculateRun($this->nov)[$employee->id] ?? null;
        $this->assertNotNull($values);

        return $values;
    }

    /**
     * Against the calculation before 018: every field is the same, except the overtime of the
     * dates given (date => its new amount). ot_pay, gross and net move by exactly the
     * difference, and a day row with paid overtime only gains its ot_multiplier. $wholeDays are
     * the regular holidays whose holiday pay spec 027 made a whole day (date => that amount).
     *
     * @param array<string, float> $changed
     * @param array<string, float> $wholeDays
     * @return array{0: array, 1: PayrollItem} the old values and the item saved now
     */
    protected function assertOnlyOvertimeMoved(Employee $employee, array $changed = [], array $wholeDays = []): array
    {
        $old = $this->withWholeHolidayPay($this->oldValues($employee), $wholeDays);
        $item = $this->item($employee);
        $new = $this->newValues($employee);
        $cents = fn ($amount) => (int) round((float) $amount * 100);

        foreach (array_keys($old) as $field) {
            if (in_array($field, ['ot_pay', 'gross_pay', 'final_pay', 'daily_breakdown'], true)) {
                continue;
            }
            $this->assertSame(json_encode($old[$field]), json_encode($new[$field]), "{$field} changed");
        }
        $this->assertSame(array_keys($old), array_keys($new), 'the item has other fields');

        $difference = 0;
        $this->assertSame(array_column($old['daily_breakdown'], 'date'), array_column($new['daily_breakdown'], 'date'));
        foreach ($new['daily_breakdown'] as $i => $row) {
            $before = $old['daily_breakdown'][$i];
            $this->assertArrayNotHasKey('ot_multiplier', $before);
            // Only a row with paid overtime gets the key, right after its OT rate.
            $this->assertSame(($row['ot_rate'] ?? null) !== null, array_key_exists('ot_multiplier', $row), "{$row['date']} multiplier");
            if (array_key_exists('ot_multiplier', $row)) {
                $keys = array_keys($row);
                $this->assertSame('ot_rate', $keys[array_search('ot_multiplier', $keys, true) - 1]);
            }
            unset($row['ot_multiplier']);
            if (isset($changed[$row['date']])) {
                $this->assertSame($cents($changed[$row['date']]), $cents($row['ot_amount']), "{$row['date']} ot_amount");
                $difference += $cents($row['ot_amount']) - $cents($before['ot_amount']);
                unset($row['ot_amount'], $before['ot_amount']);
            }
            $this->assertSame($before, $row, "the {$row['date']} row changed");
        }

        $this->assertSame($cents($old['ot_pay']) + $difference, $cents($new['ot_pay']), 'ot_pay');
        $this->assertSame($cents($old['gross_pay']) + $difference, $cents($new['gross_pay']), 'gross_pay');
        $this->assertSame($cents($old['final_pay']) + $difference, $cents($new['final_pay']), 'final_pay');
        $this->assertSame(
            $cents($new['ot_pay']),
            array_sum(array_map(fn ($row) => $cents($row['ot_amount'] ?? 0), $new['daily_breakdown'])),
            'ot_pay is the sum of the day amounts'
        );

        return [$old, $item];
    }

    /**
     * The payslip's overtime lines as text: the summary first, then one per day.
     *
     * @return string[]
     */
    protected function overtimeLines(PayrollItem $item): array
    {
        $text = $this->payslip($item);
        $this->assertSame(1, preg_match('/Overtime Pay \([^)]*\) \+₱[\d,.]+/u', $text, $summary), 'no overtime line');
        preg_match_all('/↪ \w{3} \d{2}: [^+]*\+₱[\d,.]+/u', $text, $days);

        return [$summary[0], ...$days[0]];
    }
}
