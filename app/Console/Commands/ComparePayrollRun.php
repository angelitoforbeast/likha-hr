<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Services\PayrollService;
use Illuminate\Console\Command;

/**
 * What a recompute of a payroll run would change, without changing it (spec 017). The
 * values come from PayrollService::calculateRun(), the same ones a recompute saves. It
 * only reads, for a draft or a final run.
 *
 * Payroll is private: it prints ids, dates, minutes, amounts and the codes of the daily
 * rows. Any other text (names, notes, reasons, punch times) is only said to have changed.
 */
class ComparePayrollRun extends Command
{
    protected $signature = 'payroll:compare {run : The id of the payroll run}';

    protected $description = 'Show what a recompute would change in a payroll run, draft or final (writes nothing)';

    private const LIMIT = "On a run computed with 017, this compares the same rule with itself and can't show what 017 changed. "
        . 'It can only show that on a draft computed before 017.';

    protected $help = self::LIMIT;

    /** The codes of the daily rows: the only words of a row that are printed. */
    private const ROW_TYPES = [
        'regular', 'absent', 'holiday', 'holiday_not_worked', 'rest_day', 'rest_day_worked', 'sil', 'before_start',
    ];

    private const LISTS = ['earnings_breakdown', 'deductions_breakdown', 'daily_breakdown', 'holiday_earnings_detail'];

    public function handle(PayrollService $payroll): int
    {
        $id = (string) $this->argument('run');
        $run = ctype_digit($id) ? PayrollRun::find((int) $id) : null;
        if (!$run) {
            $this->error("Payroll run {$id} does not exist.");

            return self::FAILURE;
        }

        // A model that is never saved gives the calculated values the form the stored ones have.
        $calculated = collect($payroll->calculateRun($run))->map(fn (array $values) => new PayrollItem($values));
        $stored = PayrollItem::where('payroll_run_id', $run->id)->orderBy('id')->get()->groupBy('employee_id');
        $employeeIds = $stored->keys()->merge($calculated->keys())->unique()->sort()->values();
        $statuses = Employee::whereIn('id', $employeeIds)->pluck('status', 'id');

        $this->line("Payroll run {$run->id} ({$run->status}), {$run->cutoff_start->format('Y-m-d')} to {$run->cutoff_end->format('Y-m-d')}: stored -> calculated. Nothing is written.");
        $this->line(self::LIMIT);

        $payChanges = 0;
        $totalCents = 0;
        $labelOnly = 0;
        foreach ($employeeIds as $employeeId) {
            $items = $stored->get($employeeId, collect());
            $old = $items->first();
            $new = $calculated->get($employeeId);

            if ($old && $new) {
                [$changes, $labels] = $this->changes($old, $new);
                if ($changes) {
                    $this->line("Employee {$employeeId}");
                    foreach ([...$changes, ...$labels] as $change) {
                        $this->line("  {$change}");
                    }
                } elseif ($labels) {
                    $labelOnly++;
                }
            } else {
                $side = $old ? 'only in the stored run' : 'only in the calculation';
                $status = $statuses->has($employeeId) ? ($statuses[$employeeId] === 'active' ? 'active' : 'inactive') : 'no longer in the employee list';
                $this->line("Employee {$employeeId}: {$side} ({$status}). final_pay: " . ($old->final_pay ?? '(none)') . ' -> ' . ($new->final_pay ?? '(none)'));
            }
            foreach ($items->slice(1) as $extra) {
                $this->line("Employee {$employeeId}: stored more than once (item {$extra->id}). final_pay: {$extra->final_pay} -> (none)");
            }

            $difference = $this->cents($new?->final_pay) - $items->sum(fn ($item) => $this->cents($item->final_pay));
            $payChanges += $difference !== 0 ? 1 : 0;
            $totalCents += $difference;
        }

        $this->line('Employees on one side only are counted, with 0.00 on the other side.');
        $this->line(sprintf(
            'Compared: %d. Different final pay: %d. Total pay difference (calculated - stored): %s. Label changes only: %d',
            $employeeIds->count(),
            $payChanges,
            number_format($totalCents / 100, 2, '.', ''),
            $labelOnly
        ));

        return self::SUCCESS;
    }

    /**
     * "field: old -> new" for each value that differs, and apart from them the missing_punch
     * marks the old row does not have: they name a day and change no number.
     *
     * @return array{0: string[], 1: string[]}
     */
    private function changes(PayrollItem $old, PayrollItem $new): array
    {
        $changes = [];
        $labels = [];
        foreach (array_diff($new->getFillable(), ['payroll_run_id', 'employee_id'], self::LISTS) as $field) {
            if ($old->{$field} !== $new->{$field}) {
                $changes[] = "{$field}: " . ($field === 'notes'
                    ? '(changed, not shown)'
                    : ($old->{$field} ?? '(none)') . ' -> ' . ($new->{$field} ?? '(none)'));
            }
        }

        foreach (self::LISTS as $field) {
            $before = $this->values($old->{$field});
            $after = $this->values($new->{$field});
            foreach (array_keys($before + $after) as $key) {
                $from = $before[$key] ?? null;
                $to = $after[$key] ?? null;
                // A key one side does not have says nothing when the other side's value is empty.
                $sameAsNone = (!array_key_exists($key, $before) && !$to) || (!array_key_exists($key, $after) && !$from);
                if ($sameAsNone || $this->same($from, $to)) {
                    continue;
                }
                [$shownFrom, $shownTo] = [$this->shown($key, $from), $this->shown($key, $to)];
                $change = "{$field} {$key}: " . ($shownFrom === null || $shownTo === null ? '(changed, not shown)' : "{$shownFrom} -> {$shownTo}");
                if (str_ends_with($key, ' missing_punch') && !array_key_exists($key, $before)) {
                    $labels[] = $change;
                } else {
                    $changes[] = $change;
                }
            }
        }

        return [$changes, $labels];
    }

    /** The values of a stored list as "date key" (or "number key") => value, in any order of keys. */
    private function values(?array $list): array
    {
        $values = [];
        foreach (array_values($list ?? []) as $i => $entry) {
            $date = is_array($entry) ? ($entry['date'] ?? null) : null;
            $name = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) ? $date : (string) ($i + 1);
            foreach ((array) $entry as $key => $value) {
                $values["{$name} {$key}"] = $value;
            }
        }

        return $values;
    }

    /** Numbers are compared as numbers: MySQL may give back 440.0 for the 440 it was given. */
    private function same(mixed $a, mixed $b): bool
    {
        $isNumber = fn ($value) => is_int($value) || is_float($value);

        return $isNumber($a) && $isNumber($b) ? abs($a - $b) < 0.000001 : $a === $b;
    }

    /** A value as it may be printed, or null when it is text that may not. */
    private function shown(string $key, mixed $value): ?string
    {
        return match (true) {
            $value === null => '(none)',
            is_bool($value) => $value ? 'yes' : 'no',
            is_int($value), is_float($value) => (string) $value,
            str_ends_with($key, ' type') && in_array($value, self::ROW_TYPES, true) => $value,
            default => null,
        };
    }

    private function cents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
