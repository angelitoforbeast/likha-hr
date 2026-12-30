<?php

namespace Tests\Feature\PayrollCostFeed;

use App\Models\Department;
use App\Models\Employee;
use App\Models\PayrollItem;

/** Which run counts for a cutoff, and what the answer holds. */
class CostAnswerTest extends PayrollCostFeedTestCase
{
    public function test_the_whole_answer_sums_final_pay_per_department(): void
    {
        $a = $this->employee('9001', 'Invented Person A', 'Warehouse');
        $b = $this->employee('9002', 'Invented Person B', 'Warehouse');
        $c = $this->employee('9003', 'Invented Person C', 'Encoding');
        $d = $this->employee('9004', 'Invented Person D', null);
        $run = $this->payrollRun('2026-11-26', '2026-12-10', 'final', [[$a, '0.10'], [$b, '0.20'], [$c, '7500.55'], [$d, '1000.00']]);

        // Exactly this and nothing else; the one-person department is only a department total.
        $this->assertSame(json_encode(['cutoffs' => [[
            'cutoff_start' => '2026-11-26',
            'cutoff_end'   => '2026-12-10',
            'status'       => 'final',
            'run_id'       => $run->id,
            'departments'  => [
                ['name' => 'Encoding', 'amount' => '7500.55'],
                ['name' => 'Warehouse', 'amount' => '0.30'],
                ['name' => null, 'amount' => '1000.00'],
            ],
            'total' => '8500.85',
        ]]]), $this->feed()->assertStatus(200)->getContent());
    }

    public function test_the_cost_is_final_pay_and_not_another_amount_of_the_item(): void
    {
        $a = $this->employee('9001', 'Invented Person A', 'Warehouse');
        $run = $this->payrollRun('2026-11-26', '2026-12-10', 'final');
        PayrollItem::create(['payroll_run_id' => $run->id, 'employee_id' => $a->id, 'base_pay' => '5000.00',
            'gross_pay' => '5000.00', 'adjustments' => '-250.50', 'final_pay' => '4749.50']);

        $this->assertSame('4749.50', $this->cutoffs()[0]['total']);
    }

    public function test_the_answer_holds_no_name_id_of_an_employee_or_item(): void
    {
        // Ids far from any other number in the answer, so that finding one would mean a leak.
        $people = [];
        foreach (['Invented Person Alpha' => 770001, 'Invented Person Beta' => 770002] as $name => $id) {
            $employee = $this->employee('88' . $id, $name, 'Warehouse');
            Employee::whereKey($employee->id)->update(['id' => $id]);
            $people[] = Employee::findOrFail($id);
        }
        $run = $this->payrollRun('2026-11-26', '2026-12-10', 'final', [[$people[0], '4321.11'], [$people[1], '5432.22']]);
        foreach ($run->items()->orderBy('id')->get() as $i => $item) {
            PayrollItem::whereKey($item->id)->update(['id' => 660001 + $i, 'notes' => 'Invented note']);
        }

        $body = $this->feed('from=2026-12-01&to=2026-12-31&employee_id=770001&department_id=1&include=items')->assertStatus(200)->getContent();

        $this->assertStringContainsString('"9753.33"', $body);
        foreach (['Invented', 'Alpha', 'Beta', '77000', '66000', '4321.11', '5432.22', 'note', 'employee', 'item', 'count'] as $leak) {
            $this->assertStringNotContainsStringIgnoringCase($leak, $body);
        }
        $cutoff = json_decode($body, true)['cutoffs'][0];
        $this->assertSame(['cutoff_start', 'cutoff_end', 'status', 'run_id', 'departments', 'total'], array_keys($cutoff));
        $this->assertSame(['name', 'amount'], array_keys($cutoff['departments'][0]));
    }

    public function test_seven_drafts_of_one_cutoff_count_once_as_the_newest(): void
    {
        $a = $this->employee('9001', 'Invented Person A', 'Warehouse');
        for ($i = 1; $i <= 7; $i++) {
            $last = $this->payrollRun('2026-11-26', '2026-12-10', 'draft', [[$a, "{$i}00.00"]]);
        }

        $cutoffs = $this->cutoffs();
        $this->assertCount(1, $cutoffs);
        $this->assertSame([$last->id, 'draft', '700.00'], [$cutoffs[0]['run_id'], $cutoffs[0]['status'], $cutoffs[0]['total']]);
        $this->assertArrayNotHasKey('duplicates', $cutoffs[0]);
        $this->assertArrayNotHasKey('overlaps', $cutoffs[0]);
    }

    public function test_a_final_run_wins_over_a_newer_draft(): void
    {
        $a = $this->employee('9001', 'Invented Person A', 'Warehouse');
        $this->payrollRun('2026-11-26', '2026-12-10', 'draft', [[$a, '100.00']]);
        $final = $this->payrollRun('2026-11-26', '2026-12-10', 'final', [[$a, '200.00']]);
        $this->payrollRun('2026-11-26', '2026-12-10', 'draft', [[$a, '300.00']]);

        $cutoffs = $this->cutoffs();
        $this->assertCount(1, $cutoffs);
        $this->assertSame([$final->id, 'final', '200.00'], [$cutoffs[0]['run_id'], $cutoffs[0]['status'], $cutoffs[0]['total']]);
        $this->assertArrayNotHasKey('duplicates', $cutoffs[0]);
    }

    public function test_several_final_runs_count_once_as_the_newest_and_are_marked(): void
    {
        $a = $this->employee('9001', 'Invented Person A', 'Warehouse');
        $this->payrollRun('2026-11-26', '2026-12-10', 'final', [[$a, '100.00']]);
        $newest = $this->payrollRun('2026-11-26', '2026-12-10', 'final', [[$a, '200.00']]);

        $cutoffs = $this->cutoffs();
        $this->assertCount(1, $cutoffs);
        $this->assertSame([$newest->id, '200.00', true], [$cutoffs[0]['run_id'], $cutoffs[0]['total'], $cutoffs[0]['duplicates']]);
    }

    public function test_cutoffs_that_partly_overlap_are_all_returned_and_marked(): void
    {
        $a = $this->employee('9001', 'Invented Person A', 'Warehouse');
        $this->payrollRun('2026-11-26', '2026-12-10', 'final', [[$a, '100.00']]);
        $this->payrollRun('2026-12-10', '2026-12-20', 'draft', [[$a, '200.00']]); // shares one day
        $this->payrollRun('2026-12-21', '2026-12-25', 'draft', [[$a, '300.00']]); // shares none

        $cutoffs = $this->cutoffs();
        $this->assertSame(['100.00', '200.00', '300.00'], array_column($cutoffs, 'total'));
        $this->assertSame([true, true, null], array_map(fn ($c) => $c['overlaps'] ?? null, $cutoffs));
    }

    public function test_an_overlap_with_a_cutoff_outside_the_range_is_marked_too(): void
    {
        $this->payrollRun('2026-12-11', '2026-12-25', 'final');
        $this->payrollRun('2026-12-20', '2027-01-05', 'draft');

        $cutoffs = $this->cutoffs();
        $this->assertCount(1, $cutoffs);
        $this->assertTrue($cutoffs[0]['overlaps']);
    }

    public function test_a_cutoff_belongs_to_the_day_it_ends_both_ends_of_the_range_included(): void
    {
        $this->payrollRun('2026-11-11', '2026-11-25', 'final');
        $this->payrollRun('2026-11-26', '2026-12-10', 'final');
        $this->payrollRun('2026-12-11', '2026-12-25', 'draft');
        $this->payrollRun('2026-12-26', '2027-01-10', 'draft');

        $this->assertSame(['2026-12-10', '2026-12-25'], array_column($this->cutoffs('from=2026-12-10&to=2026-12-25'), 'cutoff_end'));
        $this->assertSame([], $this->cutoffs('from=2026-12-11&to=2026-12-24'));
    }

    public function test_the_present_department_of_the_employee_is_used(): void
    {
        $a = $this->employee('9001', 'Invented Person A', 'Warehouse');
        $this->payrollRun('2026-11-26', '2026-12-10', 'final', [[$a, '100.00']]);
        $a->update(['department_id' => Department::create(['name' => 'Encoding'])->id]);

        $this->assertSame([['name' => 'Encoding', 'amount' => '100.00']], $this->cutoffs()[0]['departments']);
    }

    public function test_a_run_without_items_and_a_negative_sum(): void
    {
        $a = $this->employee('9001', 'Invented Person A', 'Warehouse');
        $this->payrollRun('2026-11-26', '2026-12-10', 'draft');
        $this->payrollRun('2026-12-11', '2026-12-25', 'draft', [[$a, '-50.25']]);

        $cutoffs = $this->cutoffs();
        $this->assertSame([[], '0.00'], [$cutoffs[0]['departments'], $cutoffs[0]['total']]);
        $this->assertSame('-50.25', $cutoffs[1]['total']);
    }
}
