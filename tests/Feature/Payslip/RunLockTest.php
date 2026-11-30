<?php

namespace Tests\Feature\Payslip;

use App\Models\AttendanceDateLock;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Services\PayrollRunRefused;
use App\Services\PayrollService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * S-017.6 (amendment 017-1): recompute and finalize lock the run's row before anything
 * else in their transaction, and decide and calculate from what they read after that.
 *
 * SQLite has no row locks and Laravel leaves FOR UPDATE out for it. Here its grammar writes
 * the lock as a comment, so the tests can see which query asks for it and in which order.
 * What another session does is played by a listener. That one session really waits for the
 * other, and what MySQL's snapshot holds, cannot be shown on SQLite.
 */
class RunLockTest extends PayslipTestCase
{
    private const LOCK = '/* for update */';
    private const FINAL_MESSAGE = 'This payroll run is already final. Nothing was changed.';

    /** @var string[] "begin" and each query, in order, since record() */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();
        $connection->setQueryGrammar($connection->withTablePrefix(new class extends SQLiteGrammar {
            protected function compileLock(Builder $query, $value)
            {
                return $value === true ? '/* for update */' : '';
            }
        }));

        $this->exampleDays($this->a);
        (new PayrollService())->computePayroll($this->nov);
    }

    private function record(): void
    {
        Event::listen(TransactionBeginning::class, function () {
            $this->log[] = 'begin';
        });
        DB::listen(function (QueryExecuted $query) {
            $this->log[] = $query->sql;
        });
    }

    /** Runs $change once, right after the first query whose SQL contains all of $parts. */
    private function after(array $parts, callable $change): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use ($parts, $change, &$done) {
            foreach ($parts as $part) {
                if (!str_contains($query->sql, $part)) {
                    return;
                }
            }
            if (!$done) {
                $done = true;
                $change();
            }
        });
    }

    private function items(): array
    {
        return DB::table('payroll_items')->where('payroll_run_id', $this->nov->id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    /** The queries from the last transaction's start, without the savepoint SQLite's nested test transaction uses. */
    private function transaction(): array
    {
        $begin = array_search('begin', $this->log, true);
        $this->assertNotFalse($begin, 'no transaction was started');

        return array_values(array_filter(array_slice($this->log, $begin + 1), fn ($sql) => !str_starts_with(strtoupper($sql), 'SAVEPOINT')));
    }

    private function assertLocksFirst(): void
    {
        $queries = $this->transaction();
        $this->assertStringContainsString('from "payroll_runs"', $queries[0]);
        $this->assertStringContainsString(self::LOCK, $queries[0], 'the first query of the transaction locks the run');
        $this->assertCount(1, array_filter($this->log, fn ($sql) => str_contains($sql, self::LOCK)), 'nothing else is locked');
    }

    #[TestDox('S-017.6.1 a recompute locks the run first, then reads everything, then deletes and saves')]
    public function test_s_017_6_1_order_of_a_recompute(): void
    {
        $this->record();
        (new PayrollService())->computePayroll($this->nov);

        $this->assertLocksFirst();
        $queries = $this->transaction();
        $first = function (string $start) use ($queries) {
            foreach ($queries as $i => $sql) {
                if (str_starts_with($sql, $start)) {
                    return $i;
                }
            }
            $this->fail("no query starts with: {$start}");
        };
        $this->assertGreaterThan(0, $first('select * from "employees"'));
        $this->assertGreaterThan($first('select * from "employees"'), $first('delete from "payroll_items"'));
        $this->assertGreaterThan($first('delete from "payroll_items"'), $first('insert into "payroll_items"'));
        $this->assertCount(0, array_filter(
            array_slice($queries, $first('delete from "payroll_items"')),
            fn ($sql) => str_starts_with($sql, 'select')
        ), 'nothing is read after the old items are deleted');
    }

    #[TestDox('S-017.6.2 a recompute uses the run and the attendance as they are after it has the lock')]
    public function test_s_017_6_2_reads_after_the_lock(): void
    {
        $stale = PayrollRun::find($this->nov->id);
        DB::table('payroll_runs')->where('id', $this->nov->id)->update(['cutoff_end' => '2026-11-24']);
        // What another recompute or HR had saved by the time the lock was free.
        $this->after(['from "payroll_runs"', self::LOCK], function () {
            DB::table('attendance_days')->where('employee_id', $this->a->id)->whereDate('work_date', '2026-11-24')
                ->update(['payable_work_minutes' => 450, 'computed_late_minutes' => 30]);
        });

        (new PayrollService())->computePayroll($stale);
        $item = PayrollItem::where('payroll_run_id', $this->nov->id)->where('employee_id', $this->a->id)->firstOrFail();
        $this->assertSame('2982.83', $item->final_pay);
        $this->assertCount(14, $item->daily_breakdown, 'the cutoff of the locked row, not of the older copy');
    }

    #[TestDox('S-017.6.3 a run that became final or was deleted while a recompute waited is not recomputed')]
    public function test_s_017_6_3_final_or_deleted_while_waiting(): void
    {
        $stale = PayrollRun::find($this->nov->id);
        DB::table('payroll_runs')->where('id', $this->nov->id)->update(['status' => 'final']);
        $before = $this->wholeDatabase();
        $this->assertFalse($stale->isFinal(), 'the copy read before still says draft');
        try {
            (new PayrollService())->computePayroll($stale);
            $this->fail('a final run was recomputed');
        } catch (PayrollRunRefused $e) {
            $this->assertSame(self::FINAL_MESSAGE, $e->getMessage());
        }
        $this->assertSame($before, $this->wholeDatabase());

        DB::table('payroll_items')->where('payroll_run_id', $this->nov->id)->delete();
        DB::table('payroll_runs')->where('id', $this->nov->id)->delete();
        $this->expectException(PayrollRunRefused::class);
        $this->expectExceptionMessage('This payroll run no longer exists. Nothing was changed.');
        (new PayrollService())->computePayroll($stale);
    }

    #[TestDox('S-017.6.3 the Recompute button says so when the run became final, or was deleted, after the page read it')]
    public function test_s_017_6_3_recompute_button(): void
    {
        $this->after(['from "payroll_runs"'], fn () => DB::table('payroll_runs')->where('id', $this->nov->id)->update(['status' => 'final']));
        $items = $this->items();
        $this->actingAs($this->c)->from("/payroll/{$this->nov->id}")->post("/payroll/{$this->nov->id}/recompute")
            ->assertRedirect("/payroll/{$this->nov->id}")->assertSessionHas('error', self::FINAL_MESSAGE)->assertSessionMissing('success');
        $this->assertSame($items, $this->items());

        DB::table('payroll_runs')->where('id', $this->nov->id)->update(['status' => 'draft']);
        $this->after(['from "payroll_runs"'], fn () => DB::table('payroll_runs')->where('id', $this->nov->id)->delete());
        $this->actingAs($this->c)->from("/payroll/{$this->nov->id}")->post("/payroll/{$this->nov->id}/recompute")
            ->assertRedirect('/payroll')->assertSessionHas('error', 'This payroll run no longer exists. Nothing was changed.');
    }

    #[TestDox('S-017.6.4 an error in the middle of a recompute keeps every old item')]
    public function test_s_017_6_4_error_rolls_everything_back(): void
    {
        $before = $this->wholeDatabase();
        $saved = 0;
        PayrollItem::creating(function () use (&$saved) {
            if (++$saved === 2) {
                throw new \RuntimeException('stopped in the middle');
            }
        });
        try {
            (new PayrollService())->computePayroll($this->nov);
            $this->fail('the error was swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('stopped in the middle', $e->getMessage());
        }
        $this->assertSame(2, $saved);
        $this->assertSame($before, $this->wholeDatabase());
    }

    #[TestDox('S-017.6.5 finalizing locks the run first; a second click changes nothing, not even who locked the dates')]
    public function test_s_017_6_5_finalize(): void
    {
        $this->record();
        $this->actingAs($this->c)->post("/payroll/{$this->nov->id}/finalize")
            ->assertSessionHas('success', 'Payroll run finalized. Attendance for 15 date(s) auto-locked.');
        $this->assertLocksFirst();
        $this->assertSame('final', $this->nov->fresh()->status);
        $this->assertSame(15, AttendanceDateLock::where('source', 'payroll_final')->count());

        // The second click read the run before the first one finished.
        $other = \App\Models\User::factory()->create(['role' => 'ceo']);
        $this->travel(5)->minutes();
        $before = $this->wholeDatabase();
        DB::table('payroll_runs')->where('id', $this->nov->id)->update(['status' => 'draft']);
        $this->after(['from "payroll_runs"'], fn () => DB::table('payroll_runs')->where('id', $this->nov->id)->update(['status' => 'final']));
        $this->actingAs($other)->post("/payroll/{$this->nov->id}/finalize")->assertStatus(302)
            ->assertSessionHas('error', self::FINAL_MESSAGE)->assertSessionMissing('success');
        $this->assertSame($before, $this->wholeDatabase());
    }

    #[TestDox('S-017.6.5 an error while the dates are locked leaves the run a draft with no date locked')]
    public function test_s_017_6_5_finalize_error_rolls_back(): void
    {
        $before = $this->wholeDatabase();
        $locked = 0;
        AttendanceDateLock::creating(function () use (&$locked) {
            if (++$locked === 3) {
                throw new \RuntimeException('stopped in the middle');
            }
        });
        $this->actingAs($this->c)->post("/payroll/{$this->nov->id}/finalize")->assertStatus(500);

        $this->assertSame(3, $locked);
        $this->assertSame($before, $this->wholeDatabase());
    }

    private function save(int $itemId, array $lines = [['name' => 'Bonus', 'amount' => '10']])
    {
        return $this->actingAs($this->c)->postJson("/payroll/{$this->nov->id}/adjustment", ['payroll_item_id' => $itemId, 'lines' => $lines]);
    }

    private function itemId(): int
    {
        return (int) DB::table('payroll_items')->where('payroll_run_id', $this->nov->id)->where('employee_id', $this->a->id)->value('id');
    }

    #[TestDox('S-017.7.5 saving adjustments locks the run, then the item, then its lines, before it reads or writes anything else')]
    public function test_s_017_7_5_order_of_a_save(): void
    {
        $this->adjustment($this->a, 5, 'Meal');
        $itemId = $this->itemId();
        $this->record();
        $this->save($itemId)->assertStatus(200)->assertJson(['success' => true, 'adjustments' => '10.00']);

        $queries = $this->transaction();
        foreach (['payroll_runs', 'payroll_items', 'payroll_adjustments'] as $i => $table) {
            $this->assertStringContainsString("from \"{$table}\"", $queries[$i]);
            $this->assertStringContainsString(self::LOCK, $queries[$i], $table);
        }
        $this->assertCount(3, array_filter($this->log, fn ($sql) => str_contains($sql, self::LOCK)));
        $this->assertNotEmpty($this->writes(array_slice($queries, 3)), 'the writes come after the three locks');
    }

    #[TestDox('S-017.7.5 a save that waited while a recompute replaced the items writes nothing')]
    public function test_s_017_7_5_save_after_a_recompute(): void
    {
        $this->adjustment($this->a, 5, 'Meal');
        $oldId = $this->itemId();
        // The save has found its item, and waits for the recompute that replaces it.
        $after = null;
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, &$after) {
            if (!$done && str_contains($query->sql, 'from "payroll_items" where "id" = ?')) {
                $done = true;
                (new PayrollService())->computePayroll($this->nov);
                $after = $this->wholeDatabase();
            }
        });

        $this->save($oldId)->assertStatus(404);
        $this->assertTrue($done);
        $this->assertNotSame($oldId, $this->itemId(), 'the recompute made a new item');
        $this->assertSame($after, $this->wholeDatabase(), 'no item, line or audit row changed after the recompute');

        // The next save, on the new item, works and keeps the line it was given.
        $this->save($this->itemId())->assertStatus(200)->assertJson(['adjustments' => '10.00']);
    }

    #[TestDox('S-017.7.5 a save after finalizing gets the 403 answer and changes nothing, also when it started before')]
    public function test_s_017_7_5_save_after_finalize(): void
    {
        $this->adjustment($this->a, 5, 'Meal');
        $itemId = $this->itemId();
        $done = false;
        $after = null;
        DB::listen(function (QueryExecuted $query) use (&$done, &$after) {
            if (!$done && str_contains($query->sql, 'from "payroll_items" where "id" = ?')) {
                $done = true;
                DB::table('payroll_runs')->where('id', $this->nov->id)->update(['status' => 'final']);
                $after = $this->wholeDatabase();
            }
        });
        $this->save($itemId)->assertStatus(403)->assertJson(['message' => 'Payroll run is finalized. Cannot edit.']);
        $this->assertTrue($done);
        $this->assertSame($after, $this->wholeDatabase());

        $this->save($itemId)->assertStatus(403)->assertExactJson(['success' => false, 'message' => 'Payroll run is finalized. Cannot edit.']);
        $this->assertSame($after, $this->wholeDatabase());
    }

    #[TestDox('S-017.7.6 before the 010 migration: create and recompute are refused before any lock; nothing is deleted')]
    public function test_s_017_7_6_not_ready(): void
    {
        (require base_path('database/migrations/2026_10_31_000001_itemize_payroll_adjustments.php'))->down();
        $before = $this->wholeDatabase();
        $this->record();
        $this->actingAs($this->c)->post("/payroll/{$this->nov->id}/recompute")->assertSessionHas('error', \App\Models\PayrollAdjustment::NOT_READY);
        $this->post('/payroll', ['cutoff_start' => '2026-11-11', 'cutoff_end' => '2026-11-25'])->assertSessionHas('error', \App\Models\PayrollAdjustment::NOT_READY);
        try {
            (new PayrollService())->computePayroll($this->nov);
            $this->fail('computed before the migration');
        } catch (\RuntimeException $e) {
            $this->assertSame(\App\Models\PayrollAdjustment::NOT_READY, $e->getMessage());
        }
        $this->assertNotContains('begin', $this->log);
        $this->assertSame($before, $this->wholeDatabase());
    }

    #[TestDox('S-017.6.6 payroll:compare uses the same calculation without a lock or a transaction')]
    public function test_s_017_6_6_compare_takes_no_lock(): void
    {
        $this->record();
        $this->assertSame(0, $this->compareCommand($this->nov->id)[0]);

        $this->assertNotEmpty($this->log);
        $this->assertNotContains('begin', $this->log);
        $this->assertSame([], array_filter($this->log, fn ($sql) => str_contains($sql, self::LOCK)));
        $this->assertSame([], $this->writes($this->log));
    }
}
