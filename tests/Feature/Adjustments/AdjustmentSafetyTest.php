<?php

namespace Tests\Feature\Adjustments;

use App\Models\PayrollAdjustment;
use App\Models\PayrollRun;
use App\Services\PayrollService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * S-010.10 to S-010.16: no adjustment is left out of the pay while the code and the database
 * are at different versions, or after the old code wrote to the new columns.
 */
class AdjustmentSafetyTest extends AdjustmentsTestCase
{
    private const MIGRATION = 'database/migrations/2026_10_31_000001_itemize_payroll_adjustments.php';

    #[TestDox('S-010.10 +100 Bonus and -20 House rent are two lines with their own names, and the total is +80, after the save and after a Recompute')]
    public function test_s_010_10_example(): void
    {
        $this->computeRun();
        $base = $this->netWithoutAdjustment($this->item($this->e1));
        $this->saveLines($this->e1, [['name' => 'Bonus', 'amount' => '+100'], ['name' => 'House rent', 'amount' => '-20']])
            ->assertStatus(200)->assertJson(['adjustments' => '80.00', 'final_pay' => number_format($base + 80, 2)]);

        foreach (['saved', 'recomputed'] as $step) {
            $item = $this->item($this->e1);
            $this->assertSame(['80.00', number_format($base + 80, 2, '.', '')], [$item->adjustments, $item->final_pay], $step);
            $this->assertEquals([['name' => 'Bonus', 'amount' => 100], ['name' => 'House rent', 'amount' => -20]], $item->adjustment_lines, $step);
            $slip = $this->actingAs($this->c)->get("/payroll/{$this->run->id}/payslip/{$item->id}")->assertStatus(200)->getContent();
            $this->assertStringContainsString('<span>Bonus</span>', $slip);
            $this->assertStringContainsString('<span>House rent</span>', $slip);
            $this->actingAs($this->c)->post("/payroll/{$this->run->id}/recompute")->assertSessionHas('success');
        }
    }

    #[TestDox('S-010.11 before the migration has run, the payroll pages open, and saving, computing and recomputing are refused with nothing changed')]
    public function test_s_010_11_before_the_migration(): void
    {
        $migration = require base_path(self::MIGRATION);
        $this->computeRun();
        $this->saveLines($this->e1, [['name' => 'Bonus', 'amount' => 240]])->assertStatus(200);
        $migration->down();
        $state = $this->adjustmentState();
        $runs = PayrollRun::count();
        $item = DB::table('payroll_items')->where('payroll_run_id', $this->run->id)->where('employee_id', $this->e1->id)->value('id');

        $this->actingAs($this->c);
        foreach (['', '/create', "/{$this->run->id}", "/{$this->run->id}/payslip/{$item}", "/{$this->run->id}/export-pdf"] as $page) {
            $this->get('/payroll' . $page)->assertStatus(200);
        }
        $this->assertStringContainsString('240.00', $this->get("/payroll/{$this->run->id}/export-csv")->assertStatus(200)->streamedContent());
        $show = $this->get("/payroll/{$this->run->id}")->getContent();
        $this->assertStringContainsString(PayrollAdjustment::NOT_READY, $show);
        $this->assertStringNotContainsString('id="adjModal"', $show);
        $this->assertStringNotContainsString('data-item-id=', $show);

        $this->postJson("/payroll/{$this->run->id}/adjustment", ['payroll_item_id' => $item, 'lines' => [['name' => 'Bonus', 'amount' => 10]]])
            ->assertStatus(503)->assertJson(['success' => false, 'message' => PayrollAdjustment::NOT_READY]);
        $this->post("/payroll/{$this->run->id}/recompute")->assertRedirect()->assertSessionHas('error', PayrollAdjustment::NOT_READY);
        $this->post('/payroll', ['cutoff_start' => self::PERIOD_START, 'cutoff_end' => self::PERIOD_END])
            ->assertRedirect()->assertSessionHas('error', PayrollAdjustment::NOT_READY);
        try {
            app(PayrollService::class)->computePayroll($this->run);
            $this->fail('a compute ran before the migration');
        } catch (\RuntimeException $e) {
            $this->assertSame(PayrollAdjustment::NOT_READY, $e->getMessage());
        }
        $this->assertSame($runs, PayrollRun::count());
        $this->assertSame($state, $this->adjustmentState());

        $migration->up();
        $this->saveLines($this->e1, [['name' => 'Bonus', 'amount' => 10]])->assertStatus(200)->assertJson(['adjustments' => '10.00']);
    }

    #[TestDox('S-010.12 a non-zero row without a name is still paid and shown; a snapshot that no longer adds up to the adjustment is not shown')]
    public function test_s_010_12_rows_the_old_code_wrote(): void
    {
        DB::table('payroll_adjustments')->insert([
            'employee_id' => $this->e1->id, 'cutoff_start' => self::PERIOD_START, 'cutoff_end' => self::PERIOD_END, 'amount' => '75.50', 'notes' => 'Transport',
        ]);
        $this->computeRun();
        $item = $this->item($this->e1);
        $this->assertSame('75.50', $item->adjustments);
        $this->assertEquals([['name' => 'Transport', 'amount' => 75.5]], $item->adjustment_lines);

        // The window lists it, so a save that adds a line keeps it, with its note.
        $id = (int) DB::table('payroll_adjustments')->value('id');
        $lines = PayrollAdjustment::linesForCutoff(self::PERIOD_START, self::PERIOD_END)[$this->e1->id];
        $this->assertSame([['id' => $id, 'name' => 'Transport', 'amount' => '75.50']], PayrollAdjustment::forModal($lines));
        $this->saveLines($this->e1, [['id' => $id, 'name' => 'Transport', 'amount' => '75.50'], ['name' => 'Bonus', 'amount' => 1]])
            ->assertStatus(200)->assertJson(['adjustments' => '76.50']);
        $this->assertSame('Transport', DB::table('payroll_adjustments')->where('id', $id)->value('notes'));

        // The old code saves one number and leaves the lines as they were.
        DB::table('payroll_items')->where('id', $item->id)->update(['adjustments' => '-30.00', 'notes' => 'Cash advance']);
        $this->assertEquals([['name' => 'Cash advance', 'amount' => -30]], $item->refresh()->adjustmentLines());
    }

    #[TestDox('S-010.13 the name made from a note can be saved again as it is: no invisible characters, no space at the cut, and the note stays')]
    public function test_s_010_13_name_made_from_a_note(): void
    {
        $migration = require base_path(self::MIGRATION);
        $this->computeRun();
        $migration->down();
        foreach ([[$this->e1, str_repeat('a', 59) . ' and more'], [$this->e2, "\u{200B}Meal \u{1F468}\u{200D}\u{1F469}"]] as [$employee, $note]) {
            DB::table('payroll_adjustments')->insert([
                'employee_id' => $employee->id, 'cutoff_start' => self::PERIOD_START, 'cutoff_end' => self::PERIOD_END, 'amount' => '10.00', 'notes' => $note,
            ]);
        }
        $migration->up();
        $this->computeRun();

        foreach ([[$this->e1, str_repeat('a', 59)], [$this->e2, "Meal \u{1F468}\u{1F469}"]] as [$employee, $name]) {
            $line = $this->masterLines($employee)[0];
            $this->assertSame($name, $line['name']);
            $before = DB::table('payroll_adjustments')->where('id', $line['id'])->first();
            $this->saveLines($employee, [$line])->assertStatus(200);
            $this->assertEquals($before, DB::table('payroll_adjustments')->where('id', $line['id'])->first());
        }
    }

    #[TestDox('S-010.14 down() stopped after the lines were added together gives the same row when run again, and up() from there pays the same')]
    public function test_s_010_14_down_twice(): void
    {
        $migration = require base_path(self::MIGRATION);
        $this->computeRun();
        $this->saveLines($this->e1, [['name' => 'Bonus', 'amount' => 100], ['name' => 'House rent', 'amount' => -20]])->assertStatus(200);

        // Stopped right after the unique key is back: the rows are folded, the name column is still there.
        $stopped = false;
        DB::listen(function ($query) use (&$stopped) {
            if (!$stopped && str_contains($query->sql, 'create unique index')) {
                $stopped = true;
                throw new \RuntimeException('stopped here');
            }
        });
        try {
            $migration->down();
        } catch (\RuntimeException $e) {
            $this->assertSame('stopped here', $e->getMessage());
        }
        $this->assertTrue($stopped && Schema::hasColumn('payroll_adjustments', 'name'));

        $migration->down();
        $rows = DB::table('payroll_adjustments')->get();
        $this->assertCount(1, $rows);
        $this->assertEquals(80, (float) $rows[0]->amount);
        $this->assertSame('Bonus: 100.00; House rent: -20.00', $rows[0]->notes);

        $migration->up();
        $this->computeRun();
        $this->assertSame('80.00', $this->item($this->e1)->adjustments);
    }

    #[TestDox('S-010.15 a backslash and a quote in a name cannot end a CSV cell early')]
    public function test_s_010_15_csv_backslash(): void
    {
        $this->computeRun();
        $name = 'x\\",=1+1,"';
        $this->saveLines($this->e1, [['name' => $name, 'amount' => 5]])->assertStatus(200);
        $csv = $this->actingAs($this->c)->get("/payroll/{$this->run->id}/export-csv")->streamedContent();
        $this->assertStringContainsString('"' . str_replace('"', '""', $name) . '"', $csv);
    }

    #[TestDox('S-010.16 a run finalized after its page was opened refuses the save')]
    public function test_s_010_16_finalized_meanwhile(): void
    {
        $this->computeRun();
        $itemId = $this->item($this->e1)->id;
        $state = $this->adjustmentState();
        // The route's copy of the run says draft; the stored run is final right after it is read.
        $done = false;
        PayrollRun::retrieved(function ($run) use (&$done) {
            if (!$done) {
                $done = true;
                DB::table('payroll_runs')->where('id', $run->id)->update(['status' => 'final']);
            }
        });
        $this->actingAs($this->c)->postJson("/payroll/{$this->run->id}/adjustment", [
            'payroll_item_id' => $itemId, 'lines' => [['name' => 'Bonus', 'amount' => 10]],
        ])->assertStatus(403);
        $this->assertSame($state, $this->adjustmentState());
    }
}
