<?php

namespace Tests\Feature\Adjustments;

use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\User;
use App\Services\PayrollService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Approvals\ApprovalsTestCase;

/**
 * Slice 010 runs on the fixtures of slice 002: the CEO, HR and admin users, employees E1 and E2
 * (active, 520.00 a day, E1 punched a full day on Oct 05) and the draft run for Oct 01–15.
 */
abstract class AdjustmentsTestCase extends ApprovalsTestCase
{
    protected function computeRun(): void
    {
        app(PayrollService::class)->computePayroll($this->run);
    }

    protected function item(Employee $employee): PayrollItem
    {
        $item = PayrollItem::where('payroll_run_id', $this->run->id)->where('employee_id', $employee->id)->first();
        $this->assertNotNull($item, 'no payroll item for employee ' . $employee->id);

        return $item;
    }

    /** Posts the whole set of lines for one employee of the run, as the modal does. */
    protected function saveLines(Employee $employee, array $lines, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->c)->postJson("/payroll/{$this->run->id}/adjustment", [
            'payroll_item_id' => $this->item($employee)->id,
            'lines'           => $lines,
        ]);
    }

    /** The master lines of an employee for the run's cutoff, as name => amount in id order. */
    protected function masterLines(Employee $employee): array
    {
        return DB::table('payroll_adjustments')
            ->where('employee_id', $employee->id)
            ->whereDate('cutoff_start', self::PERIOD_START)
            ->whereDate('cutoff_end', self::PERIOD_END)
            ->whereNotNull('name')
            ->orderBy('id')
            ->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'amount' => number_format((float) $r->amount, 2, '.', '')])
            ->all();
    }

    protected function masterIdOf(Employee $employee, string $name): int
    {
        $row = collect($this->masterLines($employee))->firstWhere('name', $name);
        $this->assertNotNull($row, "no line named {$name}");

        return $row['id'];
    }

    /** Everything an adjustment save could touch, to prove a refused save wrote nothing. */
    protected function adjustmentState(): array
    {
        return [
            'master' => DB::table('payroll_adjustments')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'items'  => DB::table('payroll_items')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'audit'  => DB::table('audit_logs')->count(),
        ];
    }

    /** Net pay of an employee with no adjustment at all, computed by the untouched formula. */
    protected function netWithoutAdjustment(PayrollItem $item): float
    {
        return round((float) $item->gross_pay + (float) $item->total_earnings - (float) $item->total_deductions, 2);
    }

    protected function giveBenefit(Employee $employee, string $typeName, float $amount): void
    {
        $typeId = DB::table('benefit_types')->where('name', $typeName)->value('id');
        $this->assertNotNull($typeId, "benefit type {$typeName}");
        DB::table('employee_benefits')->insert([
            'employee_id'     => $employee->id,
            'benefit_type_id' => $typeId,
            'is_eligible'     => true,
            'amount'          => $amount,
            'effective_from'  => '2026-01-01',
            'created_at'      => '2026-01-01 09:00:00',
            'updated_at'      => '2026-01-01 09:00:00',
        ]);
    }

    /** The CSV export as rows of cells. */
    protected function csvRows(): array
    {
        $body = $this->actingAs($this->c)->get("/payroll/{$this->run->id}/export-csv")->assertStatus(200)->streamedContent();
        $rows = [];
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $body);
        rewind($handle);
        while (($row = fgetcsv($handle)) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    /** One CSV row of an employee, keyed by header. */
    protected function csvRowOf(array $rows, Employee $employee): array
    {
        $header = $rows[0];
        foreach (array_slice($rows, 1) as $row) {
            if ($row[0] === $employee->display_name) {
                return array_combine($header, $row);
            }
        }
        $this->fail('no CSV row for ' . $employee->display_name);
    }
}
