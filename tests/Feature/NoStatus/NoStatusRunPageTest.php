<?php

namespace Tests\Feature\NoStatus;

use App\Models\PayrollRun;
use App\Services\PayrollService;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * S-019-7: the payroll run page lists the employees of the run who have no employment
 * status on a holiday of its period. It warns; finalize stays allowed.
 */
class NoStatusRunPageTest extends NoStatusTestCase
{
    private function page(?PayrollRun $run = null): string
    {
        $run ??= $this->nov;

        return $this->actingAs($this->c)->get("/payroll/{$run->id}")->assertStatus(200)->getContent();
    }

    /** The warning block of the page, or null when there is none. */
    private function block(string $html): ?string
    {
        return preg_match('/<div[^>]*id="missingStatusWarning".*?<\/div>\s*<\/div>/s', $html, $m) ? $m[0] : null;
    }

    #[TestDox('S-019-7 the run page counts and lists the employees with a missing status on a holiday, each linked to their status')]
    public function test_s_019_7_lists_the_employees(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $none = $this->noStatus('970', 'Employee Nolan');
        $ended = $this->statusEmployee('971', 'Employee Gemma', 'Training', false, '2026-01-05', '2026-11-17');
        $reg = $this->statusEmployee('972', 'Employee Regina', 'Regular', true);
        $training = $this->statusEmployee('973', 'Employee Tomas', 'Training', false);
        // Starts after the holiday: its Nov 19 is before the start date and not listed.
        $late = $this->hire('974', 'Employee Lateo', '2026-11-20', self::RATE);
        \Illuminate\Support\Facades\DB::table('employee_status_history')->where('employee_id', $late->id)->delete();
        (new PayrollService())->computePayroll($this->nov);

        $block = $this->block($this->page());
        $this->assertNotNull($block, 'no warning on the run page');
        $text = $this->text($block);
        $this->assertStringContainsString(
            '2 employees have no employment status on a holiday in this period. Their holiday is not paid until the status is set.',
            $text
        );
        foreach ([$none, $ended] as $employee) {
            $this->assertStringContainsString($employee->full_name, $text);
            // Both have no status today either: fixed on the Missing Status screen (spec 022).
            $this->assertStringContainsString('href="' . $this->screenOf($employee) . '"', $block);
        }
        foreach ([$reg, $training, $late] as $employee) {
            $this->assertStringNotContainsString($employee->full_name, $text);
        }

        // The finalize confirmation says it too.
        $this->assertStringContainsString(
            '2 employees have no employment status on a holiday in this period. Their holiday is not paid.\n\nAre you sure',
            $this->page()
        );

        // It warns, it does not block: finalize goes through.
        $this->actingAs($this->c)->post("/payroll/{$this->nov->id}/finalize")->assertStatus(302);
        $this->assertSame('final', $this->nov->fresh()->status);
    }

    /** The person's row on the Missing Status screen. */
    private function screenOf(\App\Models\Employee $employee): string
    {
        return route('employees.missing-status') . '#employee-' . $employee->id;
    }

    #[TestDox('S-019-7 the link leads to the Missing Status screen for no status now, to the employee page for a gap in the past, and to a page the user may open')]
    public function test_s_019_7_where_the_link_leads(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $now = $this->noStatus('970', 'Employee Nolan');
        $gap = $this->statusEmployee('971', 'Employee Gemma', 'Training', false, '2026-01-05', '2026-11-17');
        $this->withStatus($gap, 'Regular', true, '2026-11-23');
        $left = $this->noStatus('972', 'Employee Lito');
        (new PayrollService())->computePayroll($this->nov);
        $left->update(['status' => 'inactive']); // left after the compute: the screen lists active people only

        $onEmployeePage = fn (\App\Models\Employee $e) => 'href="' . route('employees.edit', $e) . '#employment-status"';
        $block = (string) $this->block($this->page());
        $this->assertStringContainsString('href="' . $this->screenOf($now) . '"', $block);
        $this->assertStringNotContainsString($onEmployeePage($now), $block);
        foreach ([$gap, $left] as $employee) {
            $this->assertStringContainsString($onEmployeePage($employee), $block);
            $this->assertStringNotContainsString($this->screenOf($employee), $block);
        }

        // The link finds the person's row on the screen.
        $this->actingAs($this->c)->get(route('employees.missing-status'))->assertStatus(200)
            ->assertSee('id="employee-' . $now->id . '"', false)
            ->assertDontSee('id="employee-' . $gap->id . '"', false);

        // Someone who sees payroll but may not open that screen keeps the employee page.
        \Illuminate\Support\Facades\DB::table('feature_permissions')->where('role', 'hr_staff')
            ->whereIn('feature_key', ['employment_status', 'basic_information'])->update(['can_edit' => false]);
        \Illuminate\Support\Facades\DB::table('feature_permissions')->where('role', 'hr_staff')
            ->where('feature_key', 'nav_payroll')->update(['can_view' => true, 'can_edit' => true]);
        $this->actingAs($this->h)->get(route('employees.missing-status'))->assertStatus(403);
        $block = (string) $this->block($this->actingAs($this->h)->get("/payroll/{$this->nov->id}")->assertStatus(200)->getContent());
        $this->assertStringContainsString($onEmployeePage($now), $block);
        $this->assertStringNotContainsString($this->screenOf($now), $block);
    }

    #[TestDox('S-019-7 one employee: "1 employee has ..."')]
    public function test_s_019_7_one_employee(): void
    {
        $this->holiday(self::SPECIAL, 'special');
        $none = $this->noStatus('970', 'Employee Nolan');
        $this->statusEmployee('971', 'Employee Regina', 'Regular', true);
        (new PayrollService())->computePayroll($this->nov);

        $text = $this->text((string) $this->block($this->page()));
        $this->assertStringContainsString(
            '1 employee has no employment status on a holiday in this period. Their holiday is not paid until the status is set.',
            $text
        );
        $this->assertStringContainsString($none->full_name, $text);
    }

    #[TestDox('S-019-7 a run with no such employee shows nothing: every holiday covered, or no holiday in the period')]
    public function test_s_019_7_nothing_to_show(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->statusEmployee('971', 'Employee Regina', 'Regular', true);
        $this->statusEmployee('973', 'Employee Tomas', 'Training', false);
        (new PayrollService())->computePayroll($this->nov);
        $html = $this->page();
        $this->assertNull($this->block($html));
        $this->assertStringNotContainsString('no employment status', $html);

        // No holiday in the period: an employee without a status is not listed.
        $dec = PayrollRun::create(['cutoff_start' => '2026-12-11', 'cutoff_end' => '2026-12-25', 'created_by' => $this->c->id, 'status' => 'draft']);
        $this->noStatus('970', 'Employee Nolan');
        (new PayrollService())->computePayroll($dec);
        $this->assertNull($this->block($this->page($dec)));
    }
}
