<?php

namespace Tests\Feature\MissingStatus;

use App\Models\Employee;
use App\Models\EmployeeActiveStatus;
use App\Models\EmployeeStatusHistory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Approvals\ApprovalsTestCase;

/**
 * Fixtures of spec 022, on top of the Approvals ones. Today is Tue Dec 29, 2026. Employee
 * One and Two have a Regular status since January, Three is inactive: nobody is missing
 * a status until a test adds someone. HR staff (H) may edit both sections of the employee
 * page that the screen needs, as the CEO may.
 */
abstract class MissingStatusTestCase extends ApprovalsTestCase
{
    protected const TODAY = '2026-12-29';
    protected const PAGE = '/employees/missing-status';

    protected int $regular;
    protected int $training;
    private int $nextId = 700;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 10:00:00');

        // Like the other date columns of the test database: only the date is kept, as in MySQL.
        foreach (['employee_status_history', 'employee_active_statuses'] as $table) {
            foreach (['INSERT', 'UPDATE'] as $event) {
                DB::statement(
                    "CREATE TRIGGER IF NOT EXISTS date_only_{$table}_" . strtolower($event)
                    . " AFTER {$event} ON {$table} WHEN length(NEW.effective_from) > 10 OR length(NEW.effective_until) > 10"
                    . " BEGIN UPDATE {$table} SET effective_from = substr(effective_from, 1, 10), effective_until = substr(effective_until, 1, 10) WHERE id = NEW.id; END"
                );
            }
        }

        $this->regular = (int) DB::table('employment_statuses')->where('name', 'Regular')->value('id');
        $this->training = (int) DB::table('employment_statuses')->where('name', 'Training')->value('id');
        $this->statusRow($this->e1, '2026-01-01');
        $this->statusRow($this->e2, '2026-01-01');
        $this->allow($this->h, ['employment_status', 'basic_information']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /* ── Records ── */

    /** An active employee without an employment status, added in January unless given. */
    protected function person(string $name, string $status = 'active', string $added = '2026-01-05'): Employee
    {
        $employee = $this->employee((string) $this->nextId++, $name, $status);
        DB::table('employees')->where('id', $employee->id)->update(['created_at' => $added . ' 09:00:00']);

        return $employee->fresh();
    }

    protected function statusRow(Employee $employee, string $from, ?string $until = null, ?int $status = null): int
    {
        return (int) DB::table('employee_status_history')->insertGetId([
            'employee_id' => $employee->id, 'employment_status_id' => $status ?? $this->regular,
            'effective_from' => $from, 'effective_until' => $until, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function activeRow(Employee $employee, string $from, ?string $until = null, string $status = 'active'): int
    {
        return (int) DB::table('employee_active_statuses')->insertGetId([
            'employee_id' => $employee->id, 'status' => $status,
            'effective_from' => $from, 'effective_until' => $until, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A day on which the employee came in. */
    protected function cameIn(Employee $employee, string ...$dates): void
    {
        foreach ($dates as $date) {
            $this->punchedDay($employee, $date, ['08:00:00', '12:00:00', '13:00:00', '17:00:00']);
        }
    }

    /** Sets the role of $user to edit exactly $sections of the employee page. */
    protected function allow(User $user, array $sections): void
    {
        foreach (['employment_status', 'basic_information'] as $key) {
            DB::table('feature_permissions')->where('role', $user->role)->where('feature_key', $key)
                ->update(['can_edit' => in_array($key, $sections, true), 'can_view' => true]);
        }
    }

    /* ── Actions ── */

    protected function give(User $user, Employee $employee, mixed $status, mixed $since): TestResponse
    {
        return $this->actingAs($user)->from(self::PAGE)->post("/employees/{$employee->id}/missing-status", [
            'status' => [$employee->id => $status], 'since' => [$employee->id => $since],
        ]);
    }

    /** @param array<int, ?string> $lastDays employee id => last day */
    protected function left(User $user, array $lastDays): TestResponse
    {
        return $this->actingAs($user)->from(self::PAGE)->post(self::PAGE . '/left', [
            'employees' => array_keys($lastDays), 'last_day' => $lastDays,
        ]);
    }

    /* ── Reads ── */

    protected function page(User $user): string
    {
        return $this->actingAs($user)->get(self::PAGE)->assertStatus(200)->getContent();
    }

    /** The number beside the menu entry, or null when there is no entry. */
    protected function menuCount(User $user, string $address = '/employees'): ?int
    {
        $html = $this->actingAs($user)->get($address)->assertStatus(200)->getContent();

        return preg_match('/id="navMissingStatusCount">(\d+)</', $html, $m) ? (int) $m[1] : null;
    }

    /** The row of an employee on the screen, or null. */
    protected function rowOf(string $html, Employee $employee): ?string
    {
        return preg_match('/<li class="ms-row[^"]*" id="employee-' . $employee->id . '".*?<\/li>/s', $html, $m) ? $m[0] : null;
    }

    protected function text(?string $html): string
    {
        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $html), ENT_QUOTES)));
    }

    protected function statusOf(Employee $employee): string
    {
        return (string) DB::table('employees')->where('id', $employee->id)->value('status');
    }

    /** Rows of a table for an employee, without what differs between two saves. */
    protected function rowsOf(string $table, Employee $employee): array
    {
        return $this->comparable($table, $employee, 'effective_from');
    }

    /** Audit entries of the rows of an employee: action and values, without ids. */
    protected function audit(string $model, Employee $employee): array
    {
        return DB::table('audit_logs')->where('auditable_type', $model)->orderBy('id')->get()
            ->map(fn ($r) => [$r->action, $r->user_id, json_decode($r->new_values ?? $r->old_values, true)])
            ->filter(fn ($r) => (int) ($r[2]['employee_id'] ?? 0) === $employee->id)
            ->map(function ($r) {
                unset($r[2]['id'], $r[2]['employee_id']);
                ksort($r[2]);

                return $r;
            })->values()->all();
    }

    protected function statusAudit(Employee $employee): array
    {
        return $this->audit(EmployeeStatusHistory::class, $employee);
    }

    protected function activeAudit(Employee $employee): array
    {
        return $this->audit(EmployeeActiveStatus::class, $employee);
    }
}