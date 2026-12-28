<?php

namespace App\Services\PayrollExcel;

use App\Models\PayrollItem;

/**
 * One stored payroll item in the kinds of line of the Excel (spec 023). It only reads the
 * item. Adjustments typed by hand are added to the line their name speaks of.
 */
final class SitePayslip
{
    /** Paid minutes up to here are half a day, for the words of a day only. */
    private const HALF_DAY = 300;

    /** @var array<string, array{quantity: ?float, amount: float}> */
    public array $lines = [];

    /** @var array<string, array<int, array{name: string, amount: float}>> kind => the adjustments in it */
    public array $adjustments = [];

    /** @var float[] the daily rates used in the cutoff */
    public array $rates;

    public function __construct(public PayrollItem $item)
    {
        $rows = $this->rows();
        $this->rates = array_values(array_unique(array_map(
            fn ($rate) => round((float) $rate, 2),
            array_filter(array_column($rows, 'rate')) ?: [$item->daily_rate]
        ), SORT_NUMERIC));

        $absence = (float) $item->absence_deduction;
        $late = (float) $item->late_deduction + (float) $item->early_deduction;
        $basic = (float) $item->base_pay + $absence + $late;
        $sil = array_sum(array_map(fn ($row) => ($row['type'] ?? '') === 'sil' ? (float) ($row['sil_days'] ?? 1) : 0, $rows));
        $this->add('days', $basic, count($this->rates) === 1 ? round($basic / $this->rates[0], 2) : $item->days_worked + $item->absent_days + $sil);
        $this->add('absences', $absence, (float) $item->absent_days);
        $this->add('late', $late, (float) $item->total_late_minutes + (float) $item->total_early_minutes);
        $this->addOvertime();

        foreach ($item->earnings_breakdown ?? [] as $earning) {
            $isHoliday = str_starts_with((string) ($earning['type'] ?? ''), 'holiday');
            $kind = $isHoliday
                ? (str_contains($earning['name'], 'Special') ? 'special' : 'regular')
                : PayrollLines::ofAllowance($earning['name']);
            $this->add($kind, (float) $earning['amount'], isset($earning['days']) ? (float) $earning['days'] : null);
        }
        foreach ($item->deductions_breakdown ?? [] as $deduction) {
            $this->add(PayrollLines::ofDeduction($deduction['name']), (float) $deduction['amount']);
        }
        foreach ($item->adjustmentLines() as $line) {
            $kind = PayrollLines::ofAdjustment((string) $line['name'], (float) $line['amount']);
            $this->add($kind, PayrollLines::sign($kind) * (float) $line['amount']);
            $this->adjustments[$kind][] = ['name' => (string) $line['name'], 'amount' => (float) $line['amount']];
        }
    }

    public function amount(string $kind): float
    {
        return $this->lines[$kind]['amount'] ?? 0.0;
    }

    public function quantity(string $kind): ?float
    {
        return isset($this->lines[$kind]) ? $this->lines[$kind]['quantity'] : 0.0;
    }

    /** @return array<string, array<string, mixed>> date => the stored row of the day */
    public function days(): array
    {
        return array_column($this->rows(), null, 'date');
    }

    /** @return string[] the dates not paid because no employment status covers them (spec 024) */
    public function datesWithoutStatus(): array
    {
        return self::withoutStatus($this->item->daily_breakdown);
    }

    /** @return string[] the same, of the day rows of any calculation */
    public static function withoutStatus(mixed $rows): array
    {
        return array_column(array_filter(PayrollItem::dayRows($rows), fn ($row) => ($row['type'] ?? '') === 'no_status'), 'date');
    }

    /** No day of the cutoff has an employment status: nothing is paid and nothing is deducted. */
    public function isNotPaid(): bool
    {
        return PayrollItem::notPaidWithoutStatus($this->item->daily_breakdown);
    }

    /**
     * What a day is on the site, in the words of the Excel's own remarks; null for a holiday
     * not worked, which the holiday lines speak of.
     *
     * @return array{0: string, 1: string}|null kind and words
     */
    public static function dayKind(array $row): ?array
    {
        $minutes = (int) ($row['work_mins'] ?? 0);
        $hasPunch = array_filter(array_intersect_key($row, array_flip(['time_in', 'lunch_out', 'lunch_in', 'time_out'])));

        return match ($row['type'] ?? '') {
            'regular', 'holiday' => $minutes > self::HALF_DAY ? ['worked', 'a day of work'] : ['half', 'half a day of work'],
            'absent' => ($row['missing_punch'] ?? $hasPunch !== []) ? ['punch', 'a missing punch'] : ['absent', 'no attendance'],
            'rest_day' => ['off', 'a rest day'],
            'rest_day_worked' => ['off', 'work on a rest day, which is not paid'],
            'sil' => ['sil', 'SIL'],
            'before_start' => ['before', 'a day before the start date'],
            default => null,
        };
    }

    /** The minutes deducted on a day that was worked; null for any other day. */
    public static function lateOf(array $row): ?float
    {
        return ($row['type'] ?? '') === 'regular' ? (float) (($row['late'] ?? 0) + ($row['early'] ?? 0) + ($row['undertime'] ?? 0)) : null;
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(): array
    {
        return PayrollItem::dayRows($this->item->daily_breakdown);
    }

    /** Overtime by the multiplier it was paid at: 1.25, a special (1.69) or a regular holiday (2.6). */
    private function addOvertime(): void
    {
        $days = $this->item->overtimeDays();
        if (abs(array_sum(array_column($days, 'ot_amount')) - (float) $this->item->ot_pay) > 0.01) {
            $this->add('ot', (float) $this->item->ot_pay, $this->item->total_overtime_minutes / 60);

            return;
        }
        foreach ($days as $day) {
            $kind = $day['ot_multiplier'] <= PayrollItem::OLD_OT_MULTIPLIER ? 'ot' : ($day['ot_multiplier'] < 2 ? 'special_ot' : 'regular_ot');
            $this->add($kind, (float) $day['ot_amount'], $day['ot'] / 60);
        }
    }

    private function add(string $kind, float $amount, ?float $quantity = null): void
    {
        $line = $this->lines[$kind] ?? ['quantity' => null, 'amount' => 0.0];
        $this->lines[$kind] = [
            'quantity' => $quantity === null ? $line['quantity'] : ($line['quantity'] ?? 0) + $quantity,
            'amount'   => $line['amount'] + $amount,
        ];
    }
}
