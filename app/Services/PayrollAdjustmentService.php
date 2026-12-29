<?php

namespace App\Services;

use App\Models\PayrollAdjustment;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Saves the adjustment lines of one person in a draft run. The run page of the CEO and the page
 * where HR adds lines without seeing the pay (spec 025) both save here, by the same rules.
 */
class PayrollAdjustmentService
{
    public const TOO_MANY = 'One person can have at most ' . PayrollAdjustment::MAX_LINES . ' lines, together with the lines of the CEO.';

    /** The checks of the lines in a request: lines.*.{id?, name, amount}. */
    public static function rules(): array
    {
        return [
            'lines'           => 'present|array|max:' . PayrollAdjustment::MAX_LINES,
            'lines.*'         => 'array',
            'lines.*.id'      => 'nullable|integer|distinct',
            // A name is one line of visible text on a payslip and in a CSV header: no control or
            // invisible formatting characters (bidi overrides, zero-width, line separators) and at
            // least one character that is not a space.
            'lines.*.name'    => ['bail', 'required', 'string', 'max:' . PayrollAdjustment::MAX_NAME, 'not_regex:/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', 'regex:/[^\p{Z}\s]/u'],
            // At most 7 whole digits: longer numbers would overflow when turned into centavos.
            'lines.*.amount'  => ['bail', 'required', 'numeric', 'regex:/^[+-]?\d{1,7}(\.\d{1,2})?$/', function ($attribute, $value, $fail) {
                $cents = PayrollAdjustment::toCents($value);
                if ($cents === 0) {
                    $fail('An adjustment line cannot be zero.');
                } elseif (abs($cents) > PayrollAdjustment::MAX_AMOUNT_CENTS) {
                    $fail('An adjustment line cannot be more than ₱1,000,000.00 either way.');
                }
            }],
        ];
    }

    public static function messages(): array
    {
        return [
            'lines.*.name.required' => 'Every line needs a name.',
            'lines.*.name.max'      => 'A line name can be at most ' . PayrollAdjustment::MAX_NAME . ' characters.',
            'lines.*.name.regex'    => 'A line name must be a single line of text.',
            'lines.*.name.not_regex' => 'A line name must be a single line of text, without invisible characters.',
            'lines.*.amount.regex'  => 'An amount can have at most 2 decimals.',
        ];
    }

    /** One checked line of a request as save() takes it. @return array{id: ?int, name: string, amount: string} */
    public static function line(array $line, mixed $signedAmount): array
    {
        return [
            'id'     => isset($line['id']) ? (int) $line['id'] : null,
            'name'   => trim((string) $line['name']),
            'amount' => number_format(PayrollAdjustment::toCents($signedAmount) / 100, 2, '.', ''),
        ];
    }

    /**
     * Save the whole set of lines of one item; lines left out are removed.
     *
     * Dual-write:
     *   1. Master payroll_adjustments (source of truth, one row per line, keyed by
     *      employee + cutoff — survives run deletion and recompute). Each create, update
     *      and delete goes through the model so the audit log records who, when, old → new.
     *   2. payroll_items snapshot for THIS run (immediate feedback)
     * Other runs' snapshots are left alone; a Recompute is needed for
     * them to pick up the new master lines.
     *
     * With $onlyHr the set is only the lines HR entered: the others are never changed or removed.
     * $version is what the page was opened with (PayrollAdjustment::version): when the lines are
     * not those any more, nothing is saved, so a line entered meanwhile is not lost.
     *
     * @param array{id: int}|array{employee_id: int} $which the item of the run
     * @param Collection<int, array{id: ?int, name: string, amount: string}> $wanted signed amounts
     * @return array{rows: Collection, adjustments: float, final_pay: float, held: bool} rows: all lines of the person
     * @throws PayrollAdjustmentRefused
     */
    public function save(PayrollRun $run, array $which, Collection $wanted, ?string $version, bool $onlyHr): array
    {
        $cutoffStart = $run->cutoff_start->format('Y-m-d');
        $cutoffEnd   = $run->cutoff_end->format('Y-m-d');

        return DB::transaction(function () use ($run, $which, $wanted, $version, $onlyHr, $cutoffStart, $cutoffEnd) {
            // Read again under a lock: the run may have been finalized, or recomputed, meanwhile.
            abort_if(PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail()->isFinal(), 403, 'Payroll run is finalized. Cannot edit.');
            $item = PayrollItem::where($which)->where('payroll_run_id', $run->id)->lockForUpdate()->first();
            if (!$item) {
                throw new PayrollAdjustmentRefused('This person is not in this payroll. Reload the page.', $onlyHr ? 422 : 404);
            }

            $all = PayrollAdjustment::where('employee_id', $item->employee_id)
                ->whereDate('cutoff_start', $cutoffStart)
                ->whereDate('cutoff_end', $cutoffEnd)
                ->where('amount', '!=', 0)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $existing = $onlyHr ? PayrollAdjustment::ofHr($all, PayrollAdjustment::hrAuthors()) : $all;
            $others = $all->count() - $existing->count();
            if ($version !== null && $version !== PayrollAdjustment::version($existing, $others)) {
                throw new PayrollAdjustmentRefused('Someone changed the lines of this person after you opened this page. Nothing was saved.', 409);
            }

            // A line id must be one of this employee's lines in this cutoff, never another's.
            $foreign = $wanted->pluck('id')->filter()->reject(fn ($id) => $existing->has($id));
            if ($foreign->isNotEmpty()) {
                throw new PayrollAdjustmentRefused('A line does not belong to this employee and cutoff. Reload the page and try again.');
            }
            if ($wanted->count() + $others > PayrollAdjustment::MAX_LINES) {
                throw new PayrollAdjustmentRefused(self::TOO_MANY);
            }

            $keptIds = $wanted->pluck('id')->filter()->all();
            foreach ($existing as $id => $row) {
                if (!in_array($id, $keptIds, true)) {
                    $row->delete();
                }
            }
            $author = PayrollAdjustment::hasAuthors() ? ['created_by' => Auth::id()] : [];
            foreach ($wanted as $line) {
                if ($line['id'] !== null) {
                    $row = $existing[$line['id']];
                    // The old note named the line before it was itemized; once renamed it no longer applies.
                    if ($line['name'] !== $row->lineName()) {
                        $row->notes = null;
                    }
                    $row->fill(['name' => $line['name'], 'amount' => $line['amount']])->save();
                } else {
                    PayrollAdjustment::create([
                        'employee_id'  => $item->employee_id,
                        'cutoff_start' => $cutoffStart,
                        'cutoff_end'   => $cutoffEnd,
                        'name'         => $line['name'],
                        'amount'       => $line['amount'],
                    ] + $author);
                }
            }

            $rows = PayrollAdjustment::rowsFor($item->employee_id, $cutoffStart, $cutoffEnd);
            // Spec 024: held while no employment status covers the cutoff; a recompute after the
            // status is set adds them.
            $held = PayrollItem::notPaidWithoutStatus($item->daily_breakdown);
            $lines = $held ? null : PayrollAdjustment::snapshot($rows);
            $adjustments = PayrollAdjustment::sumOf($lines);

            // Final Pay = Gross Pay + Earnings - Deductions + Adjustments
            $finalPay = round(
                (float) $item->gross_pay
                + (float) $item->total_earnings
                - (float) $item->total_deductions
                + $adjustments,
                2
            );

            // Snapshot this run's payroll_item (other runs untouched)
            $item->update([
                'adjustments'      => $adjustments,
                'adjustment_lines' => $lines,
                'final_pay'        => max(0, $finalPay),
                'notes'            => PayrollAdjustment::notesFor($rows),
            ]);

            return ['rows' => $rows, 'adjustments' => $adjustments, 'final_pay' => max(0, $finalPay), 'held' => $held && PayrollAdjustment::snapshot($rows) !== null];
        });
    }
}
