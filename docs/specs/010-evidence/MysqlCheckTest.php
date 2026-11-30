<?php

namespace Tests\Feature\Adjustments;

use App\Models\Employee;
use App\Models\PayrollAdjustment;
use App\Models\PayrollRun;
use App\Services\PayrollService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The migration of spec 010 on a throwaway MySQL server, with invented data. Started only by
 * mysql-check.sh, which makes the server and deletes it. It is not part of the test suite.
 */
class MysqlCheckTest extends AdjustmentsTestCase
{
    private const MIGRATION = 'database/migrations/2026_10_31_000001_itemize_payroll_adjustments.php';

    protected $connectionsToTransact = [];

    /** @var string|null the statement after which the migration is stopped */
    private ?string $stopAfter = null;
    private bool $timing = false;

    /** Before anything is created or dropped: the server must be the throwaway one. */
    protected function beforeRefreshingDatabase()
    {
        $server = DB::selectOne('SELECT @@port AS port, @@datadir AS datadir, @@bind_address AS bind, VERSION() AS version');
        $folder = str_replace('\\', '/', $server->datadir);
        if ((string) $server->port !== getenv('THROWAWAY_PORT') || $server->bind !== '127.0.0.1'
            || !str_contains($folder, 'likha-hr-wt010/storage/framework/testing/mysql010')) {
            throw new \RuntimeException('Not the throwaway server.');
        }
        $this->say("MySQL {$server->version}, port {$server->port}");
    }

    /** The live schema: every migration except the one being checked. */
    protected function migrateFreshUsing()
    {
        $files = array_filter(glob(base_path('database/migrations/*.php')), fn ($f) => basename($f) !== basename(self::MIGRATION));

        return ['--path' => array_values($files), '--realpath' => true];
    }

    public function test_migration(): void
    {
        DB::listen(function ($query) {
            if ($this->timing && str_starts_with($query->sql, "alter table")) {
                $this->say(sprintf("  %d ms: %s", $query->time, $query->sql));
            }
            if ($this->stopAfter !== null && str_contains(strtolower($query->sql), $this->stopAfter)) {
                $this->stopAfter = null;
                throw new \RuntimeException('stopped');
            }
        });

        // The row locks of each data step, from its start to its commit.
        $began = 0.0;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$began) {
            $began = microtime(true);
        });
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionCommitted::class, function () use (&$began) {
            if ($this->timing) {
                $this->say(sprintf("  %d ms: one data step (row locks)", (microtime(true) - $began) * 1000));
            }
        });

        $this->assertFalse(Schema::hasColumn('payroll_adjustments', 'name'));
        $this->seedOldData();
        $this->oldCompute();
        $before = $this->pay();
        $check = $this->releaseCheck();
        $rows = DB::table('payroll_adjustments')->orderBy('id')->get()->toArray();
        $items = DB::table('payroll_items')->orderBy('id')->get()->toArray();
        $this->say('seeded: ' . count($rows) . ' adjustment rows, ' . count($items) . ' items, ' . PayrollRun::count() . ' runs ('
            . PayrollRun::where('status', 'final')->count() . ' final)');
        $same = function (string $step) use ($before, $check) {
            $this->assertSame($before, $this->pay(), $step);
            $this->assertSame($check, $this->releaseCheck(), $step);
            $this->say("same pay: {$step}");
        };

        // New code on the old schema.
        $this->assertPagesOpen();
        $this->assertWritesRefused();
        $same('new code before the migration, pages opened and every write refused');

        // Up, up again, down.
        $this->say('up took ' . $this->timed(fn () => $this->up()) . ' ms');
        $same('up');
        $this->assertMigrated($rows);
        $state = [DB::table('payroll_adjustments')->orderBy('id')->get()->toArray(), DB::table('payroll_items')->orderBy('id')->get()->toArray()];
        $this->migration()->up();
        $this->assertEquals($state, [DB::table('payroll_adjustments')->orderBy('id')->get()->toArray(), DB::table('payroll_items')->orderBy('id')->get()->toArray()]);
        $same('up again: no row changed');
        $this->say('down took ' . $this->timed(fn () => $this->down()) . ' ms');
        $same('down');
        $this->assertEquals($rows, DB::table('payroll_adjustments')->orderBy('id')->get()->toArray());
        $this->assertEquals($items, DB::table('payroll_items')->orderBy('id')->get()->toArray());
        $this->say('down gave back every adjustment row and item exactly');

        // Stopped after each statement that cannot be rolled back, and inside each data step.
        foreach ([
            'add `name`', 'idx_emp_cutoff_adj_lines`(', 'update `payroll_adjustments`', 'drop index `unique_emp_cutoff_adj`',
            'add `adjustment_lines`', 'update `payroll_items`',
        ] as $statement) {
            $this->stopped($statement, fn () => $this->migration()->up());
            $same("up stopped after \"{$statement}\"");
            $this->assertPagesOpen();
            if (!PayrollAdjustment::ready()) {
                $this->assertWritesRefused();
            }
            $this->say('  writes ' . (PayrollAdjustment::ready() ? 'open' : 'refused'));
            $this->up();
            $same('then up again');
            $this->assertMigrated($rows);
            $this->down();
            $this->assertEquals($rows, DB::table('payroll_adjustments')->orderBy('id')->get()->toArray());
        }

        // The app on the migrated tables: recompute, the example, delete and recreate, the final lock.
        $this->up();
        $perEmployee = fn () => DB::table('payroll_items')->where('payroll_run_id', $this->run->id)->orderBy('employee_id')
            ->get(['employee_id', 'adjustments', 'gross_pay', 'final_pay'])->toArray();
        $old = $perEmployee();
        $this->assertGreaterThan(40, count($old));
        $this->actingAs($this->c)->post("/payroll/{$this->run->id}/recompute")->assertSessionHas('success');
        $this->assertEquals($old, $perEmployee());
        $this->say('recompute with the new code = compute with the code of 66a7bd1, for ' . count($old) . ' employees');

        $base = $this->netWithoutAdjustment($this->item($this->e1));
        $this->saveLines($this->e1, [['name' => 'Bonus', 'amount' => '+100'], ['name' => 'House rent', 'amount' => '-20']])
            ->assertStatus(200)->assertJson(['adjustments' => '80.00']);
        $this->assertSame([['Bonus', '100.00'], ['House rent', '-20.00']], array_map(fn ($l) => [$l['name'], $l['amount']], $this->masterLines($this->e1)));
        $expected = [['80.00', number_format($base + 80, 2, '.', '')], [['name' => 'Bonus', 'amount' => 100], ['name' => 'House rent', 'amount' => -20]]];
        $now = fn () => [[$this->item($this->e1)->adjustments, $this->item($this->e1)->final_pay], $this->item($this->e1)->adjustment_lines];
        $this->assertEquals($expected, $now());
        $this->actingAs($this->c)->post("/payroll/{$this->run->id}/recompute")->assertSessionHas('success');
        $this->assertEquals($expected, $now());
        $all = $perEmployee();
        $this->assertPagesOpen();
        $this->actingAs($this->c)->delete("/payroll/{$this->run->id}")->assertRedirect();
        $this->actingAs($this->c)->post('/payroll', ['cutoff_start' => self::PERIOD_START, 'cutoff_end' => self::PERIOD_END])->assertSessionHas('success');
        $this->run = PayrollRun::latest('id')->first();
        $this->assertEquals($expected, $now());
        $this->assertEquals($all, $perEmployee());
        $this->say('+100 and -20 = +80 after the save, the recompute, and delete and recreate; all ' . count($all) . ' employees the same');
        $this->actingAs($this->c)->post("/payroll/{$this->run->id}/finalize")->assertRedirect();
        $this->saveLines($this->e1, [['name' => 'Bonus', 'amount' => 1]])->assertStatus(403);

        // Down with several lines, stopped after each statement, then down again, then up.
        foreach ([
            'update `payroll_items`', 'drop `adjustment_lines`', 'delete from `payroll_adjustments`',
            'add unique `unique_emp_cutoff_adj`', 'drop index `idx_emp_cutoff_adj_lines`', 'drop `name`',
        ] as $i => $statement) {
            if ($i > 0) {
                // Two lines again, and a fresh snapshot of them, as the app would have saved.
                $this->twoLinesAgain();
            }
            $pay = $this->pay();
            $this->stopped($statement, fn () => $this->migration()->down());
            $this->assertSame($pay, $this->pay(), $statement);
            $this->assertPagesOpen();
            if (!PayrollAdjustment::ready()) {
                $this->assertWritesRefused();
            }
            $this->say("same pay: down stopped after \"{$statement}\", writes " . (PayrollAdjustment::ready() ? 'open' : 'refused'));
            $this->down();
            $this->assertSame($pay, $this->pay(), "{$statement}, down again");
            $row = DB::table('payroll_adjustments')->where('employee_id', $this->e1->id)->where('cutoff_start', self::PERIOD_START)->get();
            $this->assertSame([1, '80.00', 'Bonus: 100.00; House rent: -20.00'], [$row->count(), $row[0]->amount, $row[0]->notes]);
            $this->up();
            $this->assertSame($pay, $this->pay(), "{$statement}, up");
            $this->say('  then down again and up: same pay, one row of 80.00 with both names in its note');
        }
        $this->assertSame(1, $this->recorded());
    }

    /* ── Helpers ── */

    private function say(string $text): void
    {
        fwrite(STDOUT, $text . PHP_EOL);
    }

    private function migration(): object
    {
        return require base_path(self::MIGRATION);
    }

    private function recorded(): int
    {
        return DB::table('migrations')->where('migration', basename(self::MIGRATION, '.php'))->count();
    }

    /** The release commands. */
    private function up(): void
    {
        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::MIGRATION, '--force' => true]));
        $this->assertSame(1, $this->recorded());
        $this->assertTrue(PayrollAdjustment::ready());
    }

    private function down(): void
    {
        // A down() started by hand leaves the record, as a real stop does.
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::MIGRATION, '--force' => true]));
        $this->assertSame(0, $this->recorded());
        $this->assertFalse(Schema::hasColumn('payroll_adjustments', 'name') || PayrollAdjustment::ready());
    }

    private function stopped(string $statement, callable $run): void
    {
        $this->stopAfter = $statement;
        try {
            $run();
            $this->fail("not stopped at {$statement}");
        } catch (\RuntimeException $e) {
            $this->assertSame('stopped', $e->getMessage());
        }
    }

    private function timed(callable $run): int
    {
        $start = microtime(true);
        $this->timing = true;
        $run();
        $this->timing = false;

        return (int) round((microtime(true) - $start) * 1000);
    }

    /** Stored decimals as text: every item, and the sum of each employee and cutoff. */
    private function pay(): array
    {
        return [
            array_map(fn ($r) => implode('|', (array) $r), DB::select('SELECT id, payroll_run_id, employee_id, adjustments, gross_pay, final_pay FROM payroll_items ORDER BY id')),
            array_map(fn ($r) => implode('|', (array) $r), DB::select('SELECT employee_id, cutoff_start, cutoff_end, SUM(amount) AS total FROM payroll_adjustments GROUP BY employee_id, cutoff_start, cutoff_end ORDER BY 1, 2, 3')),
        ];
    }

    /** The release check, as it will be run on the server. */
    private function releaseCheck(): array
    {
        $sql = preg_replace('/^--.*$/m', '', file_get_contents(__DIR__ . '/release-check.sql'));
        $results = [];
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            if (str_starts_with($statement, 'SELECT')) {
                $results[] = DB::select($statement);
            }
        }
        $this->assertCount(4, $results);

        return json_decode(json_encode($results), true);
    }

    private function assertMigrated(array $rows): void
    {
        $this->assertSame(0, DB::table('payroll_adjustments')->whereNull('name')->where('amount', '!=', 0)->count());
        $this->assertSame(0, DB::table('payroll_items')->whereNull('adjustment_lines')->where('adjustments', '!=', 0)->count());
        // Only the name is new on an adjustment row.
        $now = DB::table('payroll_adjustments')->orderBy('id')->get()->map(function ($row) {
            unset($row->name);

            return $row;
        })->toArray();
        $this->assertEquals($rows, $now);
        // Each snapshot adds up to the stored adjustment, compared as decimals by the database.
        $this->assertSame(0, DB::table('payroll_items')->whereNotNull('adjustment_lines')
            ->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(adjustment_lines, '$[0].amount')) AS DECIMAL(12,2)) <> adjustments")->count());
        $this->assertSame(0, DB::table('payroll_items')->whereRaw('JSON_LENGTH(adjustment_lines) > 1')->count());
    }

    private function assertPagesOpen(): void
    {
        $item = DB::table('payroll_items')->where('payroll_run_id', $this->run->id)->where('employee_id', $this->e1->id)->value('id');
        $this->actingAs($this->c);
        foreach (['', '/create', "/{$this->run->id}", "/{$this->run->id}/payslip/{$item}", "/{$this->run->id}/export-pdf"] as $page) {
            $this->get('/payroll' . $page)->assertStatus(200);
        }
        $this->assertNotEmpty($this->get("/payroll/{$this->run->id}/export-csv")->assertStatus(200)->streamedContent());
    }

    private function assertWritesRefused(): void
    {
        $before = $this->pay();
        $runs = PayrollRun::count();
        $draft = PayrollRun::where('status', 'draft')->first();
        $item = DB::table('payroll_items')->where('payroll_run_id', $draft->id)->value('id');
        $this->actingAs($this->c)->postJson("/payroll/{$draft->id}/adjustment", ['payroll_item_id' => $item, 'lines' => []])
            ->assertStatus(503)->assertJson(['message' => PayrollAdjustment::NOT_READY]);
        $this->post("/payroll/{$draft->id}/recompute")->assertSessionHas('error', PayrollAdjustment::NOT_READY);
        $this->post('/payroll', ['cutoff_start' => '2026-11-01', 'cutoff_end' => '2026-11-15'])->assertSessionHas('error', PayrollAdjustment::NOT_READY);
        $this->assertSame($runs, PayrollRun::count());
        $this->assertSame($before, $this->pay());
    }

    private function twoLinesAgain(): void
    {
        $where = ['employee_id' => $this->e1->id, 'cutoff_start' => self::PERIOD_START, 'cutoff_end' => self::PERIOD_END];
        DB::table('payroll_adjustments')->where($where)->delete();
        DB::table('payroll_adjustments')->insert([
            $where + ['name' => 'Bonus', 'amount' => '100.00'],
            $where + ['name' => 'House rent', 'amount' => '-20.00'],
        ]);
        DB::table('payroll_items')->where('payroll_run_id', $this->run->id)->where('employee_id', $this->e1->id)->update([
            'notes' => null,
            'adjustment_lines' => json_encode([['name' => 'Bonus', 'amount' => 100.0], ['name' => 'House rent', 'amount' => -20.0]]),
        ]);
    }

    /** The compute of 66a7bd1 for the fixture run, with its own lookup of the single adjustment. */
    private function oldCompute(): void
    {
        require_once getenv('OLD_SERVICE');
        (new \App\Services\PayrollServiceAt66a7bd1())->computePayroll($this->run);
    }

    private function seedOldData(): void
    {
        $notes = [
            'Transport allowance', null, '', "  Cash\nadvance  ", 'Bonus 🎉', str_repeat('🎉', 1000), str_repeat('long note ', 99),
            "Family 👨\u{200D}👩\u{200D}👧", "\u{200B}", '=SUM(A1)', '<b>Meal</b>', str_repeat('a', 59) . ' cut at a space',
        ];
        $amounts = ['240.00', '-150.75', '0.00', '0.01', '-0.01', '99999999.99', '-99999999.99', '1234567.89', '0.10', '0.20', '-1000.00', '33.33'];

        $employees = [$this->e1, $this->e2];
        for ($i = 0; $i < 40; $i++) {
            $employees[] = $this->employee((string) (2000 + $i), "Made Up {$i}", 'active');
        }
        $daily = json_encode(array_fill(0, 15, ['date' => '2026-10-01', 'type' => 'regular', 'amount' => 520.0, 'note' => str_repeat('x', 200)]));
        $start = \Carbon\Carbon::parse('2020-01-01');
        $n = 0;
        for ($c = 0; $c < 80; $c++) {
            $from = $start->copy()->addDays($c * 15)->format('Y-m-d');
            $to = $start->copy()->addDays($c * 15 + 14)->format('Y-m-d');
            $runs = [];
            // Every fifth cutoff has two runs.
            for ($r = 0; $r < ($c % 5 === 0 ? 2 : 1); $r++) {
                $runs[] = PayrollRun::create(['cutoff_start' => $from, 'cutoff_end' => $to, 'created_by' => $this->c->id, 'status' => $c % 3 === 0 ? 'draft' : 'final'])->id;
            }
            $master = $items = [];
            foreach ($employees as $employee) {
                $amount = $amounts[$n % count($amounts)];
                $note = $notes[intdiv($n, count($amounts)) % count($notes)];
                $n++;
                $master[] = ['employee_id' => $employee->id, 'cutoff_start' => $from, 'cutoff_end' => $to, 'amount' => $amount, 'notes' => $note,
                    'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00'];
                foreach ($runs as $k => $run) {
                    // The second run's items differ from the adjustment row, as an old run's can.
                    $adj = $k === 0 ? $amount : '12.34';
                    $row = ['payroll_run_id' => $run, 'employee_id' => $employee->id, 'gross_pay' => '7800.00', 'adjustments' => $adj,
                        'final_pay' => $this->finalPay($adj), 'notes' => $note, 'daily_breakdown' => $daily,
                        'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00'];
                    $items[] = $row;
                    if ($n % 100 === 0) {
                        $items[] = $row; // the same employee twice in one run: the table allows it
                    }
                }
            }
            DB::table('payroll_adjustments')->insert($master);
            DB::table('payroll_items')->insert($items);
        }

        // The fixture run, computed by the old code from these rows.
        foreach ($employees as $i => $employee) {
            if ($i % 4 !== 3) {
                DB::table('payroll_adjustments')->insert(['employee_id' => $employee->id, 'cutoff_start' => self::PERIOD_START, 'cutoff_end' => self::PERIOD_END,
                    'amount' => ['240.00', '-150.75', '99.99', '0.00'][$i % 4], 'notes' => $notes[$i % count($notes)]]);
            }
        }
        $this->assertGreaterThan(3000, DB::table('payroll_adjustments')->count());

        // The unique key allows no duplicate adjustment row, so there are none on live.
        try {
            DB::table('payroll_adjustments')->insert(['employee_id' => $this->e1->id, 'cutoff_start' => self::PERIOD_START, 'cutoff_end' => self::PERIOD_END, 'amount' => 1]);
            $this->fail('a duplicate was accepted');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('1062', $e->getMessage());
        }

        // Rows of an employee that no longer exists, possible only with the key checks off.
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        DB::table('payroll_adjustments')->insert(['employee_id' => 999999, 'cutoff_start' => '2026-09-16', 'cutoff_end' => '2026-09-30', 'amount' => '55.55', 'notes' => 'Orphan']);
        DB::table('payroll_items')->insert(['payroll_run_id' => $this->run->id + 100000, 'employee_id' => 999999, 'adjustments' => '55.55', 'gross_pay' => '1.00', 'final_pay' => '56.55', 'notes' => 'Orphan']);
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    /** 7800.00 plus an adjustment, never below zero, added in centavos. */
    private function finalPay(string $adjustment): string
    {
        $cents = max(0, 780000 + (int) round((float) $adjustment * 100));

        return intdiv($cents, 100) . "." . str_pad((string) ($cents % 100), 2, "0", STR_PAD_LEFT);
    }

    /** The MySQL date columns drop the time by themselves. */
    protected function datesAsInProduction(): void
    {
    }
}
