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
     * Each payroll_adjustments row with an amount is one line. The existing single value is
     * named from its note. No amount, note, gross or final pay is changed, on any row.
     *
     * The app saves and computes only when payroll_items.adjustment_lines exists
     * (PayrollAdjustment::ready()). So up() adds it after everything else the lines need, and
     * down() drops it before it changes any adjustment row.
     *
     * MySQL cannot roll back DDL, so each step checks what is already there: running up() or
     * down() again after a stop at any point finishes the job. The rows are changed in
     * transactions, under locks, so a stop there leaves them all as they were.
     */
    public function up(): void
    {
        $this->limitLockWait();

        // 1. The name. Nothing uses it yet.
        if (!Schema::hasColumn('payroll_adjustments', 'name')) {
            Schema::table('payroll_adjustments', function (Blueprint $table) {
                $table->string('name', 60)->nullable()->after('cutoff_end');
            });
        }

        // 2. The plain index, before the unique one goes: on MySQL the employee foreign key
        // needs an index that starts with employee_id at every moment.
        if (!$this->hasIndex('payroll_adjustments', 'idx_emp_cutoff_adj_lines')) {
            Schema::table('payroll_adjustments', function (Blueprint $table) {
                $table->index(['employee_id', 'cutoff_start', 'cutoff_end'], 'idx_emp_cutoff_adj_lines');
            });
        }

        // 3. The names. Paged by id, not by offset: each update takes the row out of the
        // filter, so offset pages would skip rows once more than one page qualifies.
        DB::transaction(function () {
            DB::table('payroll_adjustments')->whereNull('name')->where('amount', '!=', 0)->lockForUpdate()
                ->eachById(function ($row) {
                    DB::table('payroll_adjustments')->where('id', $row->id)
                        ->update(['name' => $this->nameFromNote($row->notes)]);
                }, 500);
        });

        // 4. From here an employee can have several rows for a cutoff.
        if ($this->hasIndex('payroll_adjustments', 'unique_emp_cutoff_adj')) {
            Schema::table('payroll_adjustments', function (Blueprint $table) {
                $table->dropUnique('unique_emp_cutoff_adj');
            });
        }

        // 5. From here the app saves and computes lines.
        if (!Schema::hasColumn('payroll_items', 'adjustment_lines')) {
            Schema::table('payroll_items', function (Blueprint $table) {
                $table->json('adjustment_lines')->nullable()->after('adjustments');
            });
        }

        // 6. The line of each stored item. Until then the item shows the same line, made from
        // its adjustment and note. An item the app saved since step 5 is left as it is.
        DB::transaction(function () {
            DB::table('payroll_items')->select('id', 'adjustments', 'notes')
                ->whereNull('adjustment_lines')->where('adjustments', '!=', 0)->lockForUpdate()
                ->eachById(function ($item) {
                    $line = [
                        'name'   => $this->nameFromNote($item->notes),
                        'amount' => $this->centsToFloat($this->toCents($item->adjustments)),
                    ];
                    if ($this->noteDiffers($item->notes, $line['name'])) {
                        $line['note'] = $item->notes;
                    }
                    DB::table('payroll_items')->where('id', $item->id)
                        ->update(['adjustment_lines' => json_encode([$line], JSON_THROW_ON_ERROR)]);
                }, 500);
        });
    }

    /**
     * Back to one row per (employee, cutoff), with the same total. A group that is still the
     * single migrated line is left exactly as it was. A group with several lines, or a line
     * renamed since, becomes one row holding the sum, with the names and amounts written into
     * the note; the payroll items get the same note. No item amount is changed.
     *
     * Run it while this version of the code is still on the server: the code from before
     * lines existed pays only one row per employee and cutoff.
     */
    public function down(): void
    {
        $this->limitLockWait();

        if (Schema::hasColumn('payroll_items', 'adjustment_lines')) {
            // 1. The notes of the items, from their lines.
            DB::transaction(function () {
                DB::table('payroll_items')->select('id', 'notes', 'adjustment_lines')
                    ->whereNotNull('adjustment_lines')->lockForUpdate()
                    ->eachById(function ($item) {
                        $lines = json_decode($item->adjustment_lines, true) ?: [];
                        // A single line that its note already names, or that still carries its old note.
                        if ($lines === [] || (count($lines) === 1
                            && ($lines[0]['name'] === $this->nameFromNote($item->notes) || isset($lines[0]['note'])))) {
                            return;
                        }
                        $text = collect($lines)->map(fn ($l) => $l['name'] . ': ' . number_format((float) $l['amount'], 2, '.', ''))->implode('; ');
                        DB::table('payroll_items')->where('id', $item->id)->update([
                            'notes' => mb_substr(count($lines) === 1 ? $lines[0]['name'] : $text, 0, 1000),
                        ]);
                    }, 500);
            });

            // 2. From here the app refuses to save and compute, so no row changes under step 3.
            $this->dropColumn('payroll_items', 'adjustment_lines');
        }

        // 3. One row per employee and cutoff. It loses its name, so a second run leaves it alone.
        if (Schema::hasColumn('payroll_adjustments', 'name')) {
            DB::transaction(function () {
                $groups = DB::table('payroll_adjustments')->orderBy('id')->lockForUpdate()->get()
                    ->groupBy(fn ($r) => $r->employee_id . '|' . substr((string) $r->cutoff_start, 0, 10) . '|' . substr((string) $r->cutoff_end, 0, 10));

                foreach ($groups as $rows) {
                    $keep = $rows->first();
                    if ($rows->count() === 1 && ($keep->name === null || $this->toCents($keep->amount) === 0
                        || $keep->name === $this->nameFromNote($keep->notes))) {
                        continue;
                    }

                    DB::table('payroll_adjustments')->where('id', $keep->id)->update([
                        'name'   => null,
                        'amount' => number_format($rows->sum(fn ($r) => $this->toCents($r->amount)) / 100, 2, '.', ''),
                        'notes'  => $this->foldedNote($rows),
                    ]);
                    DB::table('payroll_adjustments')->whereIn('id', $rows->pluck('id')->slice(1)->all())->delete();
                }
            });
        }

        // 4 to 6. The unique key before the plain index goes (the foreign key again), then the name.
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
        if (Schema::hasColumn('payroll_adjustments', 'name')) {
            $this->dropColumn('payroll_adjustments', 'name');
        }
    }

    /**
     * A change of a table waits for every open transaction on it, and all later queries wait
     * behind it. After 10 seconds this stops instead of holding up the payroll pages: run the
     * migration again.
     */
    private function limitLockWait(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 10');
        }
    }

    /** SQLite (the test database) needs its native drop switched on; the switch is global. */
    private function dropColumn(string $table, string $column): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        if ($sqlite) {
            Schema::useNativeSchemaOperationsIfPossible();
        }
        try {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($column));
        } finally {
            if ($sqlite) {
                Schema::useNativeSchemaOperationsIfPossible(false);
            }
        }
    }
    /** The note of a folded group: one line keeps its name; several are listed with amounts. */
    private function foldedNote($rows): ?string
    {
        [$lines, $zero] = $rows->partition(fn ($r) => $this->toCents($r->amount) !== 0);
        $legacy = $zero->pluck('notes')->filter(fn ($note) => trim((string) $note) !== '');
        $named = $lines->map(fn ($l) => (object) ['name' => $l->name ?? $this->nameFromNote($l->notes), 'amount' => $l->amount])->values();
        if ($named->count() === 1 && $legacy->isEmpty()) {
            return $named[0]->name;
        }
        $parts = $legacy->merge($named->map(fn ($l) => $l->name . ': ' . number_format((float) $l->amount, 2, '.', '')));

        return $parts->isEmpty() ? null : mb_substr($parts->implode('; '), 0, 1000);
    }

    /*
     * The naming and money rules are copied here on purpose, not called from the model, so this
     * migration gives the same result later even if the application code changes.
     */

    /** A line name from an old note, or "Adjustment": no invisible characters, whitespace collapsed, first 60 characters. */
    private function nameFromNote(?string $note): string
    {
        $name = preg_replace(['/\p{Cf}+/u', '/[\p{Cc}\p{Z}\s]+/u'], ['', ' '], (string) $note) ?? '';
        $name = rtrim(mb_substr(trim($name), 0, 60));

        return $name === '' ? 'Adjustment' : $name;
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
