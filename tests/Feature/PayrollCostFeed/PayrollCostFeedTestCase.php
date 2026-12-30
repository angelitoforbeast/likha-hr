<?php

namespace Tests\Feature\PayrollCostFeed;

use App\Models\Department;
use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Shared fixtures for the payroll cost feed: a test-only key and invented people and pay. */
abstract class PayrollCostFeedTestCase extends TestCase
{
    use RefreshDatabase;

    protected const KEY = 'test-only-cost-key-0123456789abcdef';
    protected const RANGE = 'from=2026-12-01&to=2026-12-31';

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.payroll_cost_feed.key' => self::KEY]);
        $this->user = User::factory()->create();
    }

    protected function employee(string $zktecoId, string $fullName, ?string $department): Employee
    {
        return Employee::create([
            'zkteco_id'     => $zktecoId,
            'full_name'     => $fullName,
            'status'        => 'active',
            'department_id' => $department === null ? null : Department::firstOrCreate(['name' => $department])->id,
        ]);
    }

    /** @param array<int, array{0: Employee, 1: string}> $pay each employee with the final pay */
    protected function payrollRun(string $start, string $end, string $status, array $pay = []): PayrollRun
    {
        $run = PayrollRun::create([
            'cutoff_start' => $start, 'cutoff_end' => $end, 'status' => $status, 'created_by' => $this->user->id,
        ]);
        foreach ($pay as [$employee, $amount]) {
            PayrollItem::create(['payroll_run_id' => $run->id, 'employee_id' => $employee->id, 'final_pay' => $amount]);
        }

        return $run;
    }

    protected function feed(string $query = self::RANGE, ?string $key = self::KEY): TestResponse
    {
        return $this->call('GET', '/api/payroll-costs' . ($query === '' ? '' : '?' . $query), [], [], [],
            $key === null ? [] : ['HTTP_X_PAYROLL_COST_KEY' => $key]);
    }

    protected function cutoffs(string $query = self::RANGE): array
    {
        return $this->feed($query)->assertStatus(200)->json('cutoffs');
    }
}
