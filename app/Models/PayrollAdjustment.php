<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * One named, signed adjustment line of an employee for a cutoff (e.g. "House rent" -1000.00,
 * "Bonus" +500.00). An employee can have several lines per cutoff; their sum is the adjustment.
 *
 * Keyed by (employee_id, cutoff_start, cutoff_end), not by run, so the lines survive deleting
 * and recreating a run for the same cutoff and every Recompute.
 *
 * The lines are copied as a snapshot into payroll_items.adjustment_lines (and their sum into
 * payroll_items.adjustments) at compute / recompute / save time, so a finalized run never
 * changes silently when the lines are edited later.
 *
 * Every row with an amount is a line and is paid, also one without a name (the code before
 * lines existed wrote such rows): it is named from its note. A zero row only carries a note.
 * `notes` is the note of an adjustment entered before lines existed; new lines have none.
 */
class PayrollAdjustment extends Model
{
    use Auditable;

    public const MAX_NAME = 60;
    public const MAX_AMOUNT_CENTS = 100000000; // ₱1,000,000.00 per line
    public const MAX_LINES = 50;
    public const NOT_READY = 'Payroll is being updated. Adjustments cannot be saved and payroll cannot be computed until the update is finished. Nothing was changed. Please try again later.';

    protected $fillable = [
        'employee_id',
        'cutoff_start',
        'cutoff_end',
        'name',
        'amount',
        'notes',
    ];

    protected $casts = [
        'cutoff_start' => 'date',
        'cutoff_end'   => 'date',
        'amount'       => 'decimal:2',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Whether the database can hold lines. The migration adds payroll_items.adjustment_lines
     * only after everything else the lines need, and its down() drops it first, so this one
     * column says it all. Until then the payroll pages only show data.
     */
    public static function ready(): bool
    {
        return Schema::hasColumn('payroll_items', 'adjustment_lines');
    }

    public function isLine(): bool
    {
        return self::toCents($this->amount) !== 0;
    }

    public function lineName(): string
    {
        return $this->name ?? self::nameFromNote($this->notes);
    }

    /** Every row of an (employee, cutoff) pair, lines and old note-only rows, in entry order. */
    public static function rowsFor(int $employeeId, string $cutoffStart, string $cutoffEnd): Collection
    {
        return static::where('employee_id', $employeeId)
            ->whereDate('cutoff_start', $cutoffStart)
            ->whereDate('cutoff_end', $cutoffEnd)
            ->orderBy('id')
            ->get();
    }

    /** The lines of every employee for a cutoff, grouped by employee id, for the run page. */
    public static function linesForCutoff(string $cutoffStart, string $cutoffEnd): Collection
    {
        return static::where('amount', '!=', 0)
            ->whereDate('cutoff_start', $cutoffStart)
            ->whereDate('cutoff_end', $cutoffEnd)
            ->orderBy('id')
            ->get()
            ->groupBy('employee_id');
    }

    /** Names used before anywhere in the company, most used first, offered while typing. */
    public static function nameSuggestions(int $limit = 200): Collection
    {
        return static::whereNotNull('name')
            ->select('name')
            ->groupBy('name')
            ->orderByRaw('COUNT(*) DESC')
            ->orderBy('name')
            ->limit($limit)
            ->pluck('name');
    }

    /**
     * The per-run snapshot of a set of rows: [{name, amount, note?}] in entry order, or null when
     * there is no line. The old note is kept only where the name does not already say all of it.
     */
    public static function snapshot(Collection $rows): ?array
    {
        $lines = $rows->filter->isLine()
            ->map(function ($row) {
                $line = ['name' => $row->lineName(), 'amount' => self::centsToFloat(self::toCents($row->amount))];
                if (self::noteDiffers($row->notes, $line['name'])) {
                    $line['note'] = $row->notes;
                }

                return $line;
            })
            ->values()
            ->all();

        return $lines === [] ? null : $lines;
    }

    /** Sum of snapshot lines, added in centavos so no float error reaches net pay. */
    public static function sumOf(?array $lines): float
    {
        $cents = 0;
        foreach ($lines ?? [] as $line) {
            $cents += self::toCents($line['amount']);
        }

        return self::centsToFloat($cents);
    }

    /** The item note, as before lines existed: the old notes of the rows, or null. */
    public static function notesFor(Collection $rows): ?string
    {
        $notes = $rows->pluck('notes')->filter(fn ($n) => trim((string) $n) !== '')->values();

        return $notes->isEmpty() ? null : mb_substr($notes->implode('; '), 0, 1000);
    }

    /** The lines as the edit modal needs them: id, name and the amount with two decimals. */
    public static function forModal(Collection $rows): array
    {
        return $rows->filter->isLine()
            ->map(fn ($row) => [
                'id'     => $row->id,
                'name'   => $row->lineName(),
                'amount' => number_format(self::toCents($row->amount) / 100, 2, '.', ''),
            ])
            ->values()
            ->all();
    }

    /**
     * A line name from an old note, or "Adjustment": no invisible characters, whitespace
     * collapsed, first 60 characters. It always passes the checks of a typed name.
     */
    public static function nameFromNote(?string $note): string
    {
        $name = preg_replace(['/\p{Cf}+/u', '/[\p{Cc}\p{Z}\s]+/u'], ['', ' '], (string) $note) ?? '';
        $name = rtrim(mb_substr(trim($name), 0, self::MAX_NAME));

        return $name === '' ? 'Adjustment' : $name;
    }

    public static function noteDiffers(?string $note, string $name): bool
    {
        return trim((string) $note) !== '' && $note !== $name;
    }

    public static function toCents($amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function centsToFloat(int $cents): float
    {
        return round($cents / 100, 2);
    }
}
