<?php

namespace App\Services;

use App\Models\PayrollItem;

/**
 * The deducted minutes of one stored payroll item under their own names (spec 017), for
 * every place that shows them: the payslip, the run's list, its totals, the print view and
 * the CSV. It reads the stored item only, and changes nothing.
 *
 * Tardiness is the late minutes; Undertime the early minutes and the remaining undertime;
 * Missing punch all the minutes of a day that gives nothing because a needed punch is
 * missing. The item stores late and remaining undertime together, so the daily rows give
 * the split, and only when they add up to the stored minutes. Otherwise (an old item) the
 * stored numbers are shown under the names they had: $split is false.
 *
 * The amounts are split only when the calculation's own rounding gives exactly the stored
 * deductions and the lines then add up to them to the cent. Otherwise one line names every
 * kind, with the whole stored deduction.
 */
final class PayrollMinutes
{
    /** Rows whose minutes are not deducted from basic pay. They show their minutes as they always did. */
    private const NOT_DEDUCTED = ['holiday', 'rest_day', 'rest_day_worked'];

    public bool $split = false;
    public int $late;
    public int $undertime;
    public int $missing = 0;
    public int $missingDays = 0;

    /** @var string[] what HR must check: the start date (spec 017), a holiday without an employment status (spec 019) */
    public array $warnings = [];

    /** The employee starts after the whole cutoff: no day of it counts. */
    public bool $startsAfterCutoff = false;

    /** Everything deducted for minutes, in cents. */
    private int $deducted;

    /** @var array<string, int>|null the cents of each kind, when they can be split exactly */
    private ?array $amounts = null;

    /** The cents of the late minutes alone, when they are known. */
    private ?int $lateAmount = null;

    private function __construct(private PayrollItem $item)
    {
        $stored = $item->daily_breakdown;
        $rows = array_values(array_filter(is_array($stored) ? $stored : [], 'is_array'));
        $this->late = (int) $item->total_late_minutes;
        $this->undertime = (int) $item->total_early_minutes;
        $this->deducted = self::cents($item->late_deduction) + self::cents($item->early_deduction);
        $this->warnings = array_values(array_unique(array_merge([], ...array_map(fn (array $row) => self::rowWarnings($row), $rows))));
        $this->startsAfterCutoff = $rows && array_unique(array_column($rows, 'type')) === ['before_start'];

        $this->splitMinutes($rows);
    }

    public static function of(PayrollItem $item): self
    {
        return new self($item);
    }

    /**
     * The deduction lines for minutes. They add up to the stored deductions.
     *
     * @return array<int, array{label: string, amount: float}>
     */
    public function lines(): array
    {
        if (!$this->split) {
            $lines = [];
            if ($this->late > 0 || self::cents($this->item->late_deduction) !== 0) {
                $lines[] = ['label' => "Less: Tardiness ({$this->late} min)", 'amount' => (float) $this->item->late_deduction];
            }
            if ($this->undertime > 0 || self::cents($this->item->early_deduction) !== 0) {
                $lines[] = ['label' => "Less: Undertime ({$this->undertime} min)", 'amount' => (float) $this->item->early_deduction];
            }

            return $lines;
        }

        $names = array_filter([
            'late'      => $this->late > 0 ? "Tardiness ({$this->late} min)" : null,
            'undertime' => $this->undertime > 0 ? "Undertime ({$this->undertime} min)" : null,
            'missing'   => $this->missing > 0 ? "Missing punch ({$this->missingText()})" : null,
        ]);
        if ($names && $this->amounts === null) {
            $last = array_pop($names);

            return [['label' => 'Less: ' . implode(', ', $names) . " and {$last}", 'amount' => $this->deducted / 100]];
        }

        return array_map(
            fn (string $kind) => ['label' => "Less: {$names[$kind]}", 'amount' => $this->amounts[$kind] / 100],
            array_keys($names)
        );
    }

    /**
     * The minutes of one daily row, as its Late, UT and Missing punch.
     *
     * @return array{late: int, undertime: int, missing: int}
     */
    public function row(array $row): array
    {
        $late = (int) ($row['late'] ?? 0);
        $early = (int) ($row['early'] ?? 0);
        $undertime = (int) ($row['undertime'] ?? 0);

        if (!$this->split || !self::isDeducted($row)) {
            return ['late' => $late, 'undertime' => $undertime, 'missing' => 0];
        }
        if (self::isMissingPunch($row)) {
            return ['late' => 0, 'undertime' => 0, 'missing' => $late + $early + $undertime];
        }

        return ['late' => $late, 'undertime' => $early + $undertime, 'missing' => 0];
    }

    /** @return string[] what HR must check about the date of one daily row */
    public static function rowWarnings(array $row): array
    {
        return is_array($row['warnings'] ?? null) ? array_values(array_filter($row['warnings'], 'is_string')) : [];
    }

    /** "1 day, 480 min" */
    public function missingText(): string
    {
        return $this->missingDays . ($this->missingDays === 1 ? ' day, ' : ' days, ') . $this->missing . ' min';
    }

    /**
     * The four values of the CSV's Late Min, Early Min, Late Ded. and Early Ded. columns. It
     * has no missing-punch column: Early is everything that is not late, so the two
     * amounts still add up to the whole deduction. The notes of the line say when that
     * includes a missing punch. Without a known late amount, they are the stored values.
     *
     * @return array{0: int, 1: int, 2: float, 3: float}
     */
    public function csvColumns(): array
    {
        if ($this->lateAmount === null) {
            return [
                (int) $this->item->total_late_minutes, (int) $this->item->total_early_minutes,
                (float) $this->item->late_deduction, (float) $this->item->early_deduction,
            ];
        }

        return [
            $this->late, $this->undertime + $this->missing,
            $this->lateAmount / 100, ($this->deducted - $this->lateAmount) / 100,
        ];
    }

    /** The CSV's Notes: the note of HR, then what the columns cannot say. */
    public function csvNotes(): string
    {
        return implode(' | ', array_filter([
            (string) $this->item->notes,
            $this->split && $this->lateAmount === null ? $this->csvNotSplit() : '',
            $this->missing > 0 && $this->lateAmount !== null ? "Early Min and Early Ded. include missing punch: {$this->missingText()}." : '',
            ...array_map(fn (string $warning) => "Needs check: {$warning}", $this->warnings),
            $this->startsAfterCutoff ? self::STARTS_AFTER_CUTOFF : '',
        ], fn (string $text) => $text !== ''));
    }

    public const STARTS_AFTER_CUTOFF = 'No regular workday is counted before the start date. '
        . 'Fixed benefits, deductions, approved overtime and adjustments may still apply.';

    /** Said in the CSV's Notes when the list splits the minutes and the CSV's columns cannot. */
    private function csvNotSplit(): string
    {
        $missing = $this->missing > 0 ? ", Missing punch {$this->missingText()}" : '';

        return 'Late and Early columns keep the stored values and are not split as on the payroll list '
            . "(Late {$this->late} min, UT {$this->undertime} min{$missing}).";
    }

    private function splitMinutes(array $rows): void
    {
        $days = array_values(array_filter($rows, fn ($row) => self::isDeducted($row)));
        foreach ($days as $row) {
            if (!isset($row['type'], $row['late'], $row['early'], $row['undertime']) || self::isMissingPunch($row) === null) {
                return;
            }
        }
        // A number kept in JSON may come back as 12.0.
        $minutes = (int) (array_sum(array_column($days, 'late')) + array_sum(array_column($days, 'undertime')));
        $early = (int) array_sum(array_column($days, 'early'));
        if (!$rows || $minutes !== $this->late || $early !== $this->undertime || ($minutes + $early === 0 && $this->deducted !== 0)) {
            return;
        }

        $this->split = true;
        $this->late = 0;
        $this->undertime = 0;
        foreach ($days as $row) {
            $shown = $this->row($row);
            $this->late += $shown['late'];
            $this->undertime += $shown['undertime'];
            $this->missing += $shown['missing'];
            $this->missingDays += $shown['missing'] > 0 ? 1 : 0;
        }
        $this->splitAmounts($days);
    }

    private function splitAmounts(array $days): void
    {
        $minutes = ['late' => $this->late, 'undertime' => $this->undertime, 'missing' => $this->missing];
        $kinds = array_keys(array_filter($minutes));
        if (count($kinds) <= 1) {
            $this->amounts = array_merge(['late' => 0, 'undertime' => 0, 'missing' => 0], $kinds ? [$kinds[0] => $this->deducted] : []);
            $this->lateAmount = $this->amounts['late'];

            return;
        }

        // The calculation deducts each total once at the employee's rate or, when the cutoff
        // has several rates, each day at its own. The stored amounts tell which it was.
        $rates = array_column($days, 'rate');
        $rates[] = $this->item->daily_rate;
        $severalRates = count(array_unique(array_map(fn ($rate) => self::cents($rate), $rates))) > 1;
        foreach ($severalRates ? [true, false] : [false, true] as $perDay) {
            $paid = array_filter($days, fn ($row) => !self::isMissingPunch($row));
            $missing = array_filter($days, fn ($row) => self::isMissingPunch($row));
            $cost = fn (array $rows, string ...$columns) => $this->cost($rows, $perDay, $columns);

            if ($cost($days, 'late') + $cost($days, 'undertime') !== self::cents($this->item->late_deduction)
                || $cost($days, 'early') !== self::cents($this->item->early_deduction)) {
                continue;
            }

            $amounts = [
                'late'      => $cost($paid, 'late'),
                'undertime' => $cost($paid, 'early') + $cost($paid, 'undertime'),
                // Per day, the calculation rounds each kind of a day on its own.
                'missing'   => $perDay
                    ? $cost($missing, 'late') + $cost($missing, 'early') + $cost($missing, 'undertime')
                    : $cost($missing, 'late', 'early', 'undertime'),
            ];
            $this->lateAmount = $amounts['late'];
            if (array_sum($amounts) === $this->deducted) {
                $this->amounts = $amounts;
            }

            return;
        }
    }

    /** What the calculation deducts for these columns of these rows, in cents. */
    private function cost(array $rows, bool $perDay, array $columns): int
    {
        $payroll = new PayrollService();
        $minutes = fn (array $row) => array_sum(array_map(fn ($column) => (int) $row[$column], $columns));

        return $perDay
            ? array_sum(array_map(fn ($row) => self::cents($payroll->computeMinuteBasedAmount($minutes($row), (float) ($row['rate'] ?? 0))), $rows))
            : self::cents($payroll->computeMinuteBasedAmount(array_sum(array_map($minutes, $rows)), (float) $this->item->daily_rate));
    }

    private static function isDeducted(array $row): bool
    {
        return !in_array($row['type'] ?? null, self::NOT_DEDUCTED, true) && !($row['not_counted'] ?? false);
    }

    /**
     * Whether the row gives nothing because a needed punch is missing; null when the row
     * cannot tell. Rows saved since spec 017 say it. An older one without payable minutes
     * shows it when the time in or out is missing (needed with any shift) and denies it
     * when all four are there; between the two, it depends on the shift, which it does not keep.
     */
    private static function isMissingPunch(array $row): ?bool
    {
        if (array_key_exists('missing_punch', $row)) {
            return (bool) $row['missing_punch'];
        }
        $minutes = (int) ($row['late'] ?? 0) + (int) ($row['early'] ?? 0) + (int) ($row['undertime'] ?? 0);
        if (($row['type'] ?? null) !== 'absent' || $minutes === 0) {
            return false;
        }
        foreach (['time_in', 'lunch_out', 'lunch_in', 'time_out'] as $punch) {
            if (!array_key_exists($punch, $row)) {
                return null;
            }
        }
        if ($row['time_in'] === null || $row['time_out'] === null) {
            return true;
        }

        return $row['lunch_out'] !== null && $row['lunch_in'] !== null ? false : null;
    }

    private static function cents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
