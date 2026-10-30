<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One payroll adjustment per (employee, cutoff) becomes a set of named lines.
     *
     * Each payroll_adjustments row is one line once it has a name, so the existing audit trail
     * and the carry-over across recomputes keep working without a new table. The existing
     * single value becomes one line named from its note; amounts and notes are not changed,
     * which keeps every run's net identical and lets down() give back the exact old rows.
     * A zero-amount row that only carried a note keeps a null name: it is not a line.
     *
     * Every step checks what is already there, so running up() twice changes nothing.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('payroll_adjustments', 'name')) {
            Schema::table('payroll_adjustments', function (Blueprint $table) {
                $table->string('name', 60)->nullable()->after('cutoff_end');
            });
        }

        // The plain index goes in before the unique one comes out: on MySQL the employee
        // foreign key needs an index that starts with employee_id at every moment.
        if (!$this->hasIndex('payroll_adjustments', 'idx_emp_cutoff_adj_lines')) {
            Schema::table('payroll_adjustments', function (Blueprint $table) {
                $table->index(['employee_id', 'cutoff_start', 'cutoff_end'], 'idx_emp_cutoff_adj_lines');
            });
        }
        if ($this->hasIndex('payroll_adjustments', 'unique_emp_cutoff_adj')) {
            Schema::table('payroll_adjustments', function (Blueprint $table) {
                $table->dropUnique('unique_emp_cutoff_adj');
            });
        }

        if (!Schema::hasColumn('payroll_items', 'adjustment_lines')) {
            Schema::table('payroll_items', function (Blueprint $table) {
                $table->json('adjustment_lines')->nullable()->after('adjustments');
            });
        }

        // Paged by id, not by offset: each update takes the row out of the filter, so offset
        // pages would skip rows once more than one page qualifies.
        DB::transaction(function () {
            DB::table('payroll_adjustments')->whereNull('name')->where('amount', '!=', 0)
                ->eachById(function ($row) {
                    DB::table('payroll_adjustments')->where('id', $row->id)
                        ->update(['name' => $this->nameFromNote($row->notes)]);
                }, 500);

            DB::table('payroll_items')->whereNull('adjustment_lines')->where('adjustments', '!=', 0)
                ->eachById(function ($item) {
                    $line = [
                        'name'   => $this->nameFromNote($item->notes),
                        'amount' => $this->centsToFloat($this->toCents($item->adjustments)),
                    ];
                    if ($this->noteDiffers($item->notes, $line['name'])) {
                        $line['note'] = $item->notes;
                    }
                    DB::table('payroll_items')->where('id', $item->id)->update(['adjustment_lines' => json_encode([$line])]);
                }, 500);
        });
    }

    /**
     * Back to one row per (employee, cutoff). A group that is still the single migrated line is
     * left exactly as it was. A group with several lines, or a line renamed since, becomes one
     * row holding the sum, with the names and amounts written into the note so nothing is lost;
     * the payroll item snapshots get the same note. Then the unique key returns.
     */
    public function down(): void
    {
        if (Schema::hasColumn('payroll_adjustments', 'name')) {
            DB::transaction(function () {
                $groups = DB::table('payroll_adjustments')->orderBy('id')->get()
                    ->groupBy(fn ($r) => $r->employee_id . '|' . substr((string) $r->cutoff_start, 0, 10) . '|' . substr((string) $r->cutoff_end, 0, 10));

                foreach ($groups as $rows) {
                    $lines = $rows->filter(fn ($r) => $r->name !== null)->values();
                    if ($rows->count() === 1 && ($lines->isEmpty() || $lines[0]->name === $this->nameFromNote($lines[0]->notes))) {
                        continue;
                    }

                    $notes = $this->foldedNote($rows, $lines);
                    $cents = $rows->sum(fn ($r) => $this->toCents($r->amount));
                    $keep = $rows->first();
                    DB::table('payroll_adjustments')->where('id', $keep->id)->update([
                        'amount' => number_format($cents / 100, 2, '.', ''),
                        'notes'  => $notes,
                    ]);
                    DB::table('payroll_adjustments')->whereIn('id', $rows->pluck('id')->slice(1)->all())->delete();
                }
            });
        }

        if (Schema::hasColumn('payroll_items', 'adjustment_lines')) {
            DB::transaction(function () {
                DB::table('payroll_items')->whereNotNull('adjustment_lines')->eachById(function ($item) {
                    $lines = json_decode($item->adjustment_lines, true) ?: [];
                    if (count($lines) === 1 && $lines[0]['name'] === $this->nameFromNote($item->notes)) {
                        return;
                    }
                    // A single line that still carries its old note: the item's note already says it.
                    if (count($lines) === 1 && isset($lines[0]['note'])) {
                        return;
                    }
                    if (count($lines) === 0) {
                        return;
                    }
                    $text = collect($lines)->map(fn ($l) => $l['name'] . ': ' . number_format((float) $l['amount'], 2, '.', ''))->implode('; ');
                    DB::table('payroll_items')->where('id', $item->id)->update([
                        'notes' => mb_substr(count($lines) === 1 ? $lines[0]['name'] : $text, 0, 1000),
                    ]);
                }, 500);
            });
        }

        if (!$this->hasIndex('payroll_adjustments', 'unique_emp_cutoff_adj')) {
            Schema::table('payroll_adjustments', function (Blueprint $table) {
                $table->unique(['employee_id', 'cutoff_start', 'cutoff_end'], 'unique_emp_cutoff_adj');
            });
        }
        if ($this->hasIndex('payroll_adjustments', 'idx_emp_cutoff_adj_lines')) {
            Schema::table('payroll_adjustments', function (Blueprint $table) {
                $table->dropIndex('idx_emp_cutoff_adj_lines');
            });
        }

        // SQLite (the test database) can only drop a column natively; MySQL always can. The
        // switch is global, so it is turned off again for whatever runs after this migration.
        $sqlite = DB::getDriverName() === 'sqlite';
        if ($sqlite) {
            Schema::useNativeSchemaOperationsIfPossible();
        }
        if (Schema::hasColumn('payroll_adjustments', 'name')) {
            Schema::table('payroll_adjustments', fn (Blueprint $table) => $table->dropColumn('name'));
        }
        if (Schema::hasColumn('payroll_items', 'adjustment_lines')) {
            Schema::table('payroll_items', fn (Blueprint $table) => $table->dropColumn('adjustment_lines'));
        }
        if ($sqlite) {
            Schema::useNativeSchemaOperationsIfPossible(false);
        }
    }

    /** The note of a folded group: one line keeps its name; several are listed with amounts. */
    private function foldedNote($rows, $lines): ?string
    {
        $legacy = $rows->filter(fn ($r) => $r->name === null && trim((string) $r->notes) !== '')->pluck('notes');
        if ($lines->count() === 1 && $legacy->isEmpty()) {
            return $lines[0]->name;
        }
        $parts = $legacy->merge($lines->map(fn ($l) => $l->name . ': ' . number_format((float) $l->amount, 2, '.', '')));

        return $parts->isEmpty() ? null : mb_substr($parts->implode('; '), 0, 1000);
    }

    /*
     * The naming and money rules are copied here on purpose, not called from the model, so this
     * migration gives the same result later even if the application code changes.
     */

    /** A line name from an old note: whitespace collapsed, first 60 characters, or "Adjustment". */
    private function nameFromNote(?string $note): string
    {
        $name = trim(preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', (string) $note) ?? '');

        return $name === '' ? 'Adjustment' : mb_substr($name, 0, 60);
    }

    /** The note is kept beside the line only when the name does not already say all of it. */
    private function noteDiffers(?string $note, string $name): bool
    {
        return trim((string) $note) !== '' && $note !== $name;
    }

    private function toCents($amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private function centsToFloat(int $cents): float
    {
        return round($cents / 100, 2);
    }

    private function hasIndex(string $table, string $name): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return DB::table('sqlite_master')->where('type', 'index')->where('tbl_name', $table)->where('name', $name)->exists();
        }

        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', $table)
            ->where('index_name', $name)
            ->exists();
    }
};
