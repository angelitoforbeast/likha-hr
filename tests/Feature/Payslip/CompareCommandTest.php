<?php

namespace Tests\Feature\Payslip;

use App\Models\PayrollItem;
use App\Services\PayrollService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * S-017.4: payroll:compare shows what a recompute would change and writes nothing. That its
 * values are the saved ones is also checked for every case, in PayslipTestCase::item().
 */
class CompareCommandTest extends PayslipTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->exampleDays($this->a);
        (new PayrollService())->computePayroll($this->nov);
    }

    /** @return array{0: int, 1: string} exit code and output */
    private function command($run = null): array
    {
        return $this->compareCommand($run ?? $this->nov->id);
    }

    private function lastLine(string $output): string
    {
        return trim(substr($output, (int) strrpos($output, "\n")));
    }

    private function stored(): PayrollItem
    {
        return PayrollItem::where('payroll_run_id', $this->nov->id)->where('employee_id', $this->a->id)->firstOrFail();
    }

    #[TestDox('S-017.4.1 an unchanged run, draft or final, has no differences')]
    public function test_s_017_4_1_unchanged_run(): void
    {
        foreach (['draft', 'final'] as $status) {
            DB::table('payroll_runs')->where('id', $this->nov->id)->update(['status' => $status]);
            [$code, $output] = $this->command();
            $this->assertSame(0, $code);
            $this->assertStringNotContainsString('Employee ', $output);
            $this->assertSame('Compared: 3. Different final pay: 0. Total pay difference (calculated - stored): 0.00. Label changes only: 0', $this->lastLine($output));
        }
    }

    #[TestDox('S-017.4.1 one changed day shows only that employee, each changed field, and the right totals')]
    public function test_s_017_4_1_one_change(): void
    {
        // Nov 24: 30 minutes late, 27.50 of 440.00
        DB::table('attendance_days')->where('employee_id', $this->a->id)->whereDate('work_date', '2026-11-24')
            ->update(['time_in' => '2026-11-24 08:30:00', 'payable_work_minutes' => 450, 'computed_late_minutes' => 30]);

        [$code, $output] = $this->command();
        $this->assertSame(0, $code);
        $this->assertSame(1, substr_count($output, 'Employee '));
        $this->assertStringContainsString("Employee {$this->a->id}\n", $output);
        foreach ([
            'total_work_minutes: 3284 -> 3254',
            'total_late_minutes: 12 -> 42',
            'late_deduction: 11.00 -> 38.50',
            'base_pay: 3010.33 -> 2982.83',
            'gross_pay: 3010.33 -> 2982.83',
            'final_pay: 3010.33 -> 2982.83',
            'daily_breakdown 2026-11-24 late: 0 -> 30',
            'daily_breakdown 2026-11-24 work_mins: 480 -> 450',
            'daily_breakdown 2026-11-24 amount: 440 -> 412.5',
            'daily_breakdown 2026-11-24 time_in: (changed, not shown)',
        ] as $line) {
            $this->assertStringContainsString("  {$line}\n", $output);
        }
        $this->assertStringNotContainsString('required_mandays', $output);
        $this->assertStringNotContainsString('2026-11-23', $output);
        $this->assertSame('Compared: 3. Different final pay: 1. Total pay difference (calculated - stored): -27.50. Label changes only: 0', $this->lastLine($output));
    }

    #[TestDox('S-017.4.1 a run computed by the old calculation shows the new start date, with no pay change in the example')]
    public function test_s_017_4_1_old_run(): void
    {
        (new PayrollServiceBefore017())->computePayroll($this->nov);

        [, $output] = $this->command();
        $this->assertSame(1, substr_count($output, 'Employee '), 'employees whose numbers do not change are not listed');
        foreach ([
            'required_mandays: 14 -> 7', 'days_worked: 8 -> 7', 'absent_days: 6 -> 0', 'absence_deduction: 2640.00 -> 0.00',
            'total_late_minutes: 492 -> 12', 'late_deduction: 451.00 -> 11.00',
            'daily_breakdown 2026-11-16 type: absent -> before_start', 'daily_breakdown 2026-11-16 undertime: 480 -> 0',
        ] as $line) {
            $this->assertStringContainsString("  {$line}\n", $output);
        }
        $this->assertStringNotContainsString('final_pay', $output);
        $this->assertSame('Compared: 3. Different final pay: 0. Total pay difference (calculated - stored): 0.00. Label changes only: 0', $this->lastLine($output));
    }

    #[TestDox('S-017.4.4 an employee whose only change is the missing_punch mark is counted as a label change and not listed')]
    public function test_s_017_4_4_label_changes_only(): void
    {
        $label = $this->veteran('996', 'Employee Label');
        $this->storedDay($label, '2026-11-20', ['08:00', null, null, null], 0, 0, 0, $this->lateLunch);
        // The same day, but every punch is there: the mark says no and the label stays.
        $same = $this->veteran('997', 'Employee Same');
        $this->storedDay($same, '2026-11-20', ['08:00', '14:00', '15:00', '17:00'], 0, 0, 0, $this->lateLunch);
        // The mark and a real change: the row of a whole SIL now shows the minutes it deducts.
        $real = $this->veteran('998', 'Employee Real');
        $this->storedDay($real, '2026-11-20', ['08:00', null, null, null], 0, 0, 0, $this->lateLunch);
        $this->sil($real, '2026-11-20');
        // A warning and nothing else is a real change.
        $warned = $this->veteran('999', 'Employee Warned');
        $this->activeFrom($warned, '2026-11-12');
        $this->punchedDay($warned, '2026-11-11', self::FULL_DAY);
        (new PayrollServiceBefore017())->computePayroll($this->nov);

        [, $output] = $this->command();
        $this->assertStringNotContainsString("Employee {$label->id}\n", $output);
        $this->assertStringNotContainsString("Employee {$same->id}\n", $output);
        $this->assertStringContainsString("Employee {$real->id}\n  daily_breakdown 2026-11-20", $output);
        $this->assertStringContainsString('daily_breakdown 2026-11-20 undertime: 0 -> 480', $output);
        $this->assertStringContainsString("Employee {$warned->id}\n  daily_breakdown 2026-11-11 warnings: (changed, not shown)", $output);
        $this->assertStringEndsWith('Total pay difference (calculated - stored): 0.00. Label changes only: 1', $output);

        // Once the mark is stored, a change of it is a real one.
        (new PayrollService())->computePayroll($this->nov);
        DB::table('attendance_days')->where('employee_id', $label->id)->update(['lunch_out' => '2026-11-20 14:00:00', 'lunch_in' => '2026-11-20 15:00:00', 'time_out' => '2026-11-20 17:00:00']);
        [, $output] = $this->command();
        $this->assertStringContainsString('daily_breakdown 2026-11-20 missing_punch: yes -> no', $output);
        $this->assertStringEndsWith('Label changes only: 0', $output);
    }

    #[TestDox('S-017.4.5 its output and help say it cannot show what 017 changed on a run computed with 017')]
    public function test_s_017_4_5_says_what_it_cannot_show(): void
    {
        $limit = "On a run computed with 017, this compares the same rule with itself and can't show what 017 changed. It can only show that on a draft computed before 017.";
        $this->assertStringContainsString($limit, $this->command()[1]);
        $this->assertStringContainsString($limit, \Illuminate\Support\Facades\Artisan::all()['payroll:compare']->getHelp());
    }

    #[TestDox('S-017.4.1 employees on one side only are listed, with whether they are active, and count in the totals')]
    public function test_s_017_4_1_one_side_only(): void
    {
        $new = $this->hire('995', 'Employee New');
        $this->punchedDay($new, '2026-11-19', self::FULL_DAY);
        DB::table('employees')->where('id', $this->a->id)->update(['status' => 'inactive']);

        [, $output] = $this->command();
        $this->assertStringContainsString("Employee {$this->a->id}: only in the stored run (inactive). final_pay: 3010.33 -> (none)", $output);
        $this->assertStringContainsString("Employee {$new->id}: only in the calculation (active). final_pay: (none) -> 440.00", $output);
        $this->assertSame('Compared: 4. Different final pay: 2. Total pay difference (calculated - stored): -2570.33. Label changes only: 0', $this->lastLine($output));
    }

    #[TestDox('S-017.4.1 a second stored item of one employee is reported and counted, not hidden')]
    public function test_s_017_4_1_stored_twice(): void
    {
        $copy = $this->stored()->replicate();
        $copy->save();

        [, $output] = $this->command();
        $this->assertStringContainsString("Employee {$this->a->id}: stored more than once (item {$copy->id}). final_pay: 3010.33 -> (none)", $output);
        $this->assertSame('Compared: 3. Different final pay: 1. Total pay difference (calculated - stored): -3010.33. Label changes only: 0', $this->lastLine($output));
    }

    #[TestDox('S-017.4.1 the order of keys and the form of numbers in the stored JSON are not differences')]
    public function test_s_017_4_1_json_form(): void
    {
        // As MySQL keeps JSON: the keys in its own order, and numbers without a fixed form.
        $rows = array_map(function ($row) {
            krsort($row);
            $row['rate'] = $row['rate'] === null ? null : (float) $row['rate'];

            return $row;
        }, $this->stored()->daily_breakdown);
        DB::table('payroll_items')->where('id', $this->stored()->id)->update([
            'daily_breakdown' => json_encode($rows, JSON_PRESERVE_ZERO_FRACTION), 'holiday_earnings_detail' => null,
        ]);

        [, $output] = $this->command();
        $this->assertStringNotContainsString('Employee ', $output);
    }

    #[TestDox('S-017.4.2 it writes nothing anywhere, makes no outside call, and prints no name, note, reason or punch time')]
    public function test_s_017_4_2_writes_nothing(): void
    {
        $this->sil($this->a, '2026-11-25');
        $this->benefit($this->a, 'Rice Allowance', 20);
        DB::table('payroll_items')->where('id', $this->stored()->id)->update(['notes' => 'Private note', 'final_pay' => 1]);
        DB::table('attendance_days')->where('employee_id', $this->a->id)->whereDate('work_date', '2026-11-24')
            ->update(['time_in' => '2026-11-24 08:31:00', 'payable_work_minutes' => 449, 'computed_late_minutes' => 31]);
        $this->actingAs($this->c); // the audit log only records with someone signed in
        Http::preventStrayRequests();
        Event::fake(['eloquent.*']);
        $files = fn () => collect(\Illuminate\Support\Facades\File::allFiles(storage_path()))
            ->mapWithKeys(fn ($file) => [$file->getPathname() => $file->getMTime() . ':' . $file->getSize()])->all();

        $database = $this->wholeDatabase();
        $storage = $files();
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (!preg_match('/^\s*select\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        [$code, $output] = $this->command();

        $this->assertSame(0, $code);
        $this->assertSame([], $writes, 'only SELECT queries');
        $this->assertSame($database, $this->wholeDatabase());
        $this->assertSame($storage, $files());
        foreach (['creating', 'created', 'saving', 'saved', 'updating', 'deleting'] as $event) {
            Event::assertNotDispatched("eloquent.{$event}: " . PayrollItem::class);
        }
        Http::assertNothingSent();

        $this->assertStringContainsString('notes: (changed, not shown)', $output);
        $this->assertStringContainsString('earnings_breakdown', $output);
        foreach (['Employee A', 'Private', 'Rice', 'Before start', '08:31', '08:00', 'SIL'] as $private) {
            $this->assertStringNotContainsString($private, $output);
        }
    }

    #[TestDox('S-017.4.2 a run that does not exist stops with a clear message and a failure code')]
    public function test_s_017_4_2_missing_run(): void
    {
        foreach (['999999', 'abc', $this->nov->id . 'abc', '0'] as $run) {
            $this->assertSame([1, "Payroll run {$run} does not exist."], $this->command($run), $run);
        }
    }

    #[TestDox('S-017.4.3 the values it compares are exactly the ones a recompute saves')]
    public function test_s_017_4_3_same_values_as_a_recompute(): void
    {
        $this->benefit($this->a, 'Rice Allowance', 20);
        $this->insert('payroll_adjustments', [
            'employee_id' => $this->a->id, 'cutoff_start' => '2026-11-11', 'cutoff_end' => '2026-11-25', 'amount' => 75.5, 'notes' => 'Bonus',
        ]);
        [, $output] = $this->command();
        $this->assertStringContainsString('adjustments: 0.00 -> 75.50', $output);
        $this->assertStringContainsString('final_pay: 3010.33 -> 3225.83', $output);
        $this->assertStringContainsString('Total pay difference (calculated - stored): 215.50', $output);

        $this->actingAs($this->c)->post("/payroll/{$this->nov->id}/recompute")->assertStatus(302);
        $this->assertSame('3225.83', $this->stored()->final_pay);
        [, $output] = $this->command();
        $this->assertStringNotContainsString('Employee ', $output);
        $this->item($this->a);
    }
}
