<?php

namespace Tests\Feature\Adjustments;

use App\Models\Employee;
use App\Models\PayrollRun;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * S-010.5: the existing single adjustments become one line each, nets stay the same, the
 * migration can run twice, and down() gives back the single values.
 */
class AdjustmentMigrationTest extends AdjustmentsTestCase
{
    private const MIGRATION = 'database/migrations/2026_10_31_000001_itemize_payroll_adjustments.php';

    private Employee $e4;
    private Employee $e5;
    private PayrollRun $finalRun;

    #[TestDox('S-010.5 each non-zero single adjustment becomes one line named from its note; nets before and after are identical; up() twice is a no-op; down() restores the single values')]
    public function test_s_010_5_migration(): void
    {
        $migration = require base_path(self::MIGRATION);

        $longNote = 'Transport allowance for the outside deliveries in Pasig and Taguig, approved';
        $this->e4 = $this->employee('904', 'Employee Four', 'active');
        $this->e5 = $this->employee('905', 'Employee Five', 'active');
        $this->giveTrainingStatus($this->e4, $this->e5);
        $this->finalRun = PayrollRun::create(['cutoff_start' => '2026-09-16', 'cutoff_end' => '2026-09-30', 'created_by' => $this->c->id, 'status' => 'draft']);

        // Items exist for both runs; then the schema goes back to how it is in production today.
        $this->computeRun();
        app(\App\Services\PayrollService::class)->computePayroll($this->finalRun);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('payroll_adjustments', 'name'));
        $this->assertFalse(Schema::hasColumn('payroll_items', 'adjustment_lines'));

        // Production-shaped data: master rows and the item snapshots the old code wrote.
        $legacy = [
            [$this->e1, self::PERIOD_START, self::PERIOD_END, '240.00', 'Transport allowance'],
            [$this->e2, self::PERIOD_START, self::PERIOD_END, '-150.75', null],
            [$this->e4, self::PERIOD_START, self::PERIOD_END, '99.99', $longNote],
            [$this->e5, self::PERIOD_START, self::PERIOD_END, '0.00', 'check the Oct 05 punch'],
            [$this->e1, '2026-09-16', '2026-09-30', '-500.00', "  Cash\nadvance  "],
            [$this->e2, '2026-09-16', '2026-09-30', '125.50', ''],
        ];
        foreach ($legacy as [$employee, $start, $end, $amount, $notes]) {
            DB::table('payroll_adjustments')->insert([
                'employee_id' => $employee->id, 'cutoff_start' => $start, 'cutoff_end' => $end,
                'amount' => $amount, 'notes' => $notes, 'created_at' => '2026-10-01 09:00:00', 'updated_at' => '2026-10-01 09:00:00',
            ]);
            $run = $start === self::PERIOD_START ? $this->run : $this->finalRun;
            $item = DB::table('payroll_items')->where('payroll_run_id', $run->id)->where('employee_id', $employee->id)->first();
            DB::table('payroll_items')->where('id', $item->id)->update([
                'adjustments' => $amount,
                'notes'       => $notes,
                'final_pay'   => max(0, round($item->gross_pay + $item->total_earnings - $item->total_deductions + (float) $amount, 2)),
            ]);
        }
        $this->finalRun->update(['status' => 'final']);
        $masterBefore = $this->rows('payroll_adjustments');
        $itemsBefore = $this->rows('payroll_items');
        $netsBefore = $this->nets();

        $migration->up();

        $this->assertSame([
            [$this->e1->id, '2026-09-16', '-500.00', 'Cash advance'],
            [$this->e1->id, self::PERIOD_START, '240.00', 'Transport allowance'],
            [$this->e2->id, '2026-09-16', '125.50', 'Adjustment'],
            [$this->e2->id, self::PERIOD_START, '-150.75', 'Adjustment'],
            [$this->e4->id, self::PERIOD_START, '99.99', rtrim(mb_substr($longNote, 0, 60))],
            [$this->e5->id, self::PERIOD_START, '0.00', null],
        ], DB::table('payroll_adjustments')->orderBy('employee_id')->orderBy('cutoff_start')->get()
            ->map(fn ($r) => [(int) $r->employee_id, substr($r->cutoff_start, 0, 10), number_format((float) $r->amount, 2, '.', ''), $r->name])->all());
        // Amounts and notes are untouched; nets are untouched.
        $this->assertSame(array_map(fn ($r) => [$r['amount'], $r['notes']], $masterBefore), array_map(fn ($r) => [$r['amount'], $r['notes']], $this->rows('payroll_adjustments')));
        $this->assertSame($netsBefore, $this->nets());
        // Every item with an adjustment, the final run's included, has its one-line snapshot.
        $this->assertEquals([['name' => 'Transport allowance', 'amount' => 240.0]], $this->lines($this->run, $this->e1));
        $this->assertEquals([['name' => 'Cash advance', 'amount' => -500.0, 'note' => "  Cash\nadvance  "]], $this->lines($this->finalRun, $this->e1));
        $this->assertEquals([['name' => rtrim(mb_substr($longNote, 0, 60)), 'amount' => 99.99, 'note' => $longNote]], $this->lines($this->run, $this->e4));
        $this->assertNull($this->lines($this->run, $this->e5));

        // Twice is the same as once.
        $afterOnce = [$this->rows('payroll_adjustments'), $this->rows('payroll_items')];
        $migration->up();
        $this->assertSame($afterOnce, [$this->rows('payroll_adjustments'), $this->rows('payroll_items')]);

        // The final run's payslip shows its line from the snapshot.
        $slip = $this->actingAs($this->c)->get("/payroll/{$this->finalRun->id}/payslip/" . $this->itemId($this->finalRun, $this->e1))->assertStatus(200)->getContent();
        $this->assertStringContainsString('<span>Cash advance</span>', $slip);
        $this->assertStringNotContainsString('Manual Adjustment', $slip);

        // down() gives back the single values exactly.
        $migration->down();
        $this->assertSame($masterBefore, $this->rows('payroll_adjustments'));
        $this->assertSame($itemsBefore, $this->rows('payroll_items'));
        $this->assertFalse(Schema::hasColumn('payroll_adjustments', 'name'));
        $this->assertFalse(Schema::hasColumn('payroll_items', 'adjustment_lines'));
        $this->assertUniqueKeyIsBack();

        // Up again, then a Recompute of the draft run gives the same nets from the lines.
        $migration->up();
        $this->computeRun();
        $this->assertSame($netsBefore, $this->nets());
        $this->assertEquals([['name' => 'Transport allowance', 'amount' => 240.0]], $this->lines($this->run, $this->e1));
        $this->assertSame('Transport allowance', DB::table('payroll_items')->where('id', $this->itemId($this->run, $this->e1))->value('notes'));
    }

    #[TestDox('S-010.5b down() after itemizing folds the lines of each employee and cutoff into one row with their sum, so the old code pays the same')]
    public function test_s_010_5b_down_after_itemizing(): void
    {
        $migration = require base_path(self::MIGRATION);
        $this->computeRun();
        $this->saveLines($this->e1, [['name' => 'House rent', 'amount' => -100], ['name' => 'Bonus', 'amount' => 50.5]])->assertStatus(200);
        $this->saveLines($this->e2, [['name' => 'Transport allowance', 'amount' => 240]])->assertStatus(200);
        $nets = $this->nets();

        $migration->down();

        $rows = DB::table('payroll_adjustments')->orderBy('employee_id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['-49.50', 'House rent: -100.00; Bonus: 50.50'], [number_format((float) $rows[0]->amount, 2, '.', ''), $rows[0]->notes]);
        $this->assertSame(['240.00', 'Transport allowance'], [number_format((float) $rows[1]->amount, 2, '.', ''), $rows[1]->notes]);
        $this->assertSame($nets, $this->nets());
        $this->assertEquals('-49.50', DB::table('payroll_items')->where('id', $this->item($this->e1)->id)->value('adjustments'));
        $this->assertSame('House rent: -100.00; Bonus: 50.50', DB::table('payroll_items')->where('id', $this->item($this->e1)->id)->value('notes'));
        $this->assertUniqueKeyIsBack();

        $migration->up();
    }

    #[TestDox('S-010.5c up() names every row and snapshots every item when far more than one page (1,000) qualifies')]
    public function test_s_010_5c_migration_pages_through_all_rows(): void
    {
        $migration = require base_path(self::MIGRATION);
        $this->computeRun();
        $migration->down();

        $template = (array) DB::table('payroll_items')->where('employee_id', $this->e1->id)->first();
        unset($template['id']);
        $start = \Carbon\Carbon::parse('2000-01-01');
        $master = [];
        $items = [];
        for ($i = 0; $i < 2500; $i++) {
            $day = $start->copy()->addDays($i)->format('Y-m-d');
            $master[] = ['employee_id' => $this->e1->id, 'cutoff_start' => $day, 'cutoff_end' => $day, 'amount' => '10.00', 'notes' => "Line {$i}"];
            $items[] = array_merge($template, ['adjustments' => '10.00', 'notes' => "Line {$i}"]);
        }
        foreach (array_chunk($master, 200) as $chunk) {
            DB::table('payroll_adjustments')->insert($chunk);
        }
        foreach (array_chunk($items, 50) as $chunk) {
            DB::table('payroll_items')->insert($chunk);
        }

        $migration->up();

        $this->assertSame(0, DB::table('payroll_adjustments')->whereNull('name')->where('amount', '!=', 0)->count());
        $this->assertSame(2500, DB::table('payroll_adjustments')->where('name', 'like', 'Line %')->count());
        $this->assertSame(0, DB::table('payroll_items')->whereNull('adjustment_lines')->where('adjustments', '!=', 0)->count());
        $this->assertSame('Line 2499', DB::table('payroll_adjustments')->orderByDesc('id')->value('name'));
    }

    /* ── Helpers ── */

    private function rows(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function without(array $rows, array $columns): array
    {
        return array_map(fn ($r) => array_diff_key($r, array_flip($columns)), $rows);
    }

    /** Net pay and adjustment of every item, by run and employee. */
    private function nets(): array
    {
        return DB::table('payroll_items')->orderBy('payroll_run_id')->orderBy('employee_id')->get()
            ->mapWithKeys(fn ($r) => [$r->payroll_run_id . '/' . $r->employee_id => [number_format((float) $r->adjustments, 2, '.', ''), number_format((float) $r->final_pay, 2, '.', '')]])
            ->all();
    }

    private function itemId(PayrollRun $run, Employee $employee): int
    {
        return (int) DB::table('payroll_items')->where('payroll_run_id', $run->id)->where('employee_id', $employee->id)->value('id');
    }

    private function lines(PayrollRun $run, Employee $employee): ?array
    {
        $json = DB::table('payroll_items')->where('id', $this->itemId($run, $employee))->value('adjustment_lines');

        return $json === null ? null : json_decode($json, true);
    }

    private function assertUniqueKeyIsBack(): void
    {
        $row = DB::table('payroll_adjustments')->first();
        try {
            DB::table('payroll_adjustments')->insert([
                'employee_id' => $row->employee_id, 'cutoff_start' => $row->cutoff_start, 'cutoff_end' => $row->cutoff_end, 'amount' => 1,
            ]);
            $this->fail('a second row for the same employee and cutoff was accepted after down()');
        } catch (QueryException $e) {
            $this->assertStringContainsString('UNIQUE', strtoupper($e->getMessage()));
        }
    }
}
