<?php

namespace Tests\Feature\HrAdjustments;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\ExcelCheck\ExcelCheckTestCase;

/**
 * Fixtures of spec 025: the computed draft for Nov 11-25, 2026 with Lito Ramos and Nena Santos,
 * and, as on the live site, only the CEO opens the payroll itself.
 */
abstract class HrAdjustmentsTestCase extends ExcelCheckTestCase
{
    protected const MIGRATION = 'migrations/2026_12_29_000002_add_author_to_payroll_adjustments.php';

    protected Employee $lito;
    protected Employee $nena;

    protected function setUp(): void
    {
        parent::setUp();
        $this->permission('admin', 'nav_payroll', false);
        $this->permission('hr_staff', 'nav_payroll', false);
        $this->lito = $this->worker('Lito Ramos', ['2026-11-12' => 443], 437.0);
        $this->nena = $this->worker('Nena Santos', [], 453.0);
        $this->computeRun();
    }

    protected function page(?User $user = null, ?PayrollRun $run = null): TestResponse
    {
        return $this->actingAs($user ?? $this->h)->get('/payroll/' . ($run ?? $this->nov)->id . '/additions');
    }

    /** What the page knows of one person: lines, others, held, version. */
    protected function person(Employee $employee, ?User $user = null, ?PayrollRun $run = null): array
    {
        $html = $this->page($user, $run)->assertStatus(200)->getContent();
        $this->assertSame(1, preg_match('/<section[^>]*id="person-' . $employee->id . '"[^>]*data-person="([^"]*)"/s', $html, $m), "{$employee->display_name} is not on the page");

        return json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
    }

    /** Saves the lines of a person as the page does; without a version, with the one it shows now. */
    protected function saveHr(Employee $employee, array $lines, ?User $user = null, ?string $version = null, ?PayrollRun $run = null): TestResponse
    {
        $version ??= $this->person($employee, $user, $run)['version'];

        return $this->actingAs($user ?? $this->h)->postJson('/payroll/' . ($run ?? $this->nov)->id . '/additions', [
            'employee_id' => $employee->id, 'version' => $version, 'lines' => $lines,
        ]);
    }

    protected function saveCeo(Employee $employee, array $lines, array $more = []): TestResponse
    {
        return $this->actingAs($this->c)->postJson("/payroll/{$this->nov->id}/adjustment", $more + ['payroll_item_id' => $this->itemOf($employee)->id, 'lines' => $lines]);
    }

    protected static function add(string $name, mixed $amount, ?int $id = null): array
    {
        return ['id' => $id, 'name' => $name, 'kind' => 'add', 'amount' => $amount];
    }

    protected static function deduct(string $name, mixed $amount, ?int $id = null): array
    {
        return ['id' => $id, 'name' => $name, 'kind' => 'deduct', 'amount' => $amount];
    }

    /** The stored lines of a person for the cutoff: [name, amount, author]. */
    protected function stored(Employee $employee): array
    {
        return DB::table('payroll_adjustments')->where('employee_id', $employee->id)->whereDate('cutoff_start', '2026-11-11')->orderBy('id')->get()
            ->map(fn ($row) => [$row->name, number_format((float) $row->amount, 2, '.', ''), $row->created_by === null ? null : (int) $row->created_by])->all();
    }

    protected function idOf(Employee $employee, string $name): int
    {
        return (int) DB::table('payroll_adjustments')->where('employee_id', $employee->id)->where('name', $name)->value('id');
    }
}
