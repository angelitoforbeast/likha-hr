<?php

namespace Tests\Feature\NoStatus;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Services\PayrollService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Spec 024 (first S-019-7): the payroll run page names on top who is not paid because no
 * employment status covers the days, and leads to the place where it is fixed.
 */
class NoStatusRunPageTest extends NoStatusTestCase
{
    private function page(?PayrollRun $run = null): string
    {
        $run ??= $this->nov;

        return $this->actingAs($this->c)->get("/payroll/{$run->id}")->assertStatus(200)->getContent();
    }

    /** A block of the page by its id, or null when it is not there. */
    private function block(string $html, string $id = 'missingStatusWarning'): ?string
    {
        return preg_match('/<div[^>]*id="' . $id . '".*?<\/div>\s*<\/div>/s', $html, $m) ? $m[0] : null;
    }

    /** The question of the Finalize button. */
    private function question(string $html): string
    {
        $this->assertSame(1, preg_match('/finalize"\s+onsubmit="return confirm\(\'(.*?)\'\)"/s', $html, $m));

        return html_entity_decode($m[1], ENT_QUOTES);
    }

    /** The person's row on the Missing Status screen. */
    private function screenOf(Employee $employee): string
    {
        return 'href="' . route('employees.missing-status') . '#employee-' . $employee->id . '"';
    }

    private function employeePageOf(Employee $employee): string
    {
        return 'href="' . route('employees.edit', $employee) . '#employment-status"';
    }

    private function compute(): void
    {
        (new PayrollService())->computePayroll($this->nov);
    }

    #[TestDox('S-024.3.1 nobody has a status in the whole cutoff: the count, each name and Fix now, on top of the page')]
    public function test_s_024_3_1_whole_cutoff(): void
    {
        $ana = $this->noStatus('970', 'Employee Nolan');
        $ben = $this->statusEmployee('971', 'Employee Gemma', 'Training', false, '2026-01-05', '2026-11-10');
        $regular = $this->statusEmployee('972', 'Employee Regina', 'Regular', true);
        $this->compute();

        $html = $this->page();
        $text = $this->text($this->block($html));
        $this->assertStringStartsWith('2 employees have no employment status, so they are not paid in this payroll.', $text);
        $this->assertStringContainsString('Employee Gemma (whole cutoff) Fix now', $text);
        $this->assertStringContainsString('Employee Nolan (whole cutoff) Fix now', $text);
        $this->assertStringNotContainsString($regular->full_name, $text);
        $this->assertStringContainsString($this->screenOf($ana), $this->block($html));
        $this->assertStringContainsString($this->screenOf($ben), $this->block($html));
        $this->assertLessThan(strpos($html, 'action="' . route('payroll.finalize', $this->nov)), strpos($html, 'id="missingStatusWarning"'));

        DB::table('employees')->where('id', $ben->id)->update(['status' => 'inactive']);
        DB::table('payroll_items')->where('employee_id', $ben->id)->delete();
        $this->assertStringStartsWith('1 employee has no employment status, so they are not paid in this payroll.', $this->text($this->block($this->page())));
    }

    #[TestDox('S-024.3.1 some days only: the sentence says so, with the dates')]
    public function test_s_024_3_1_some_days(): void
    {
        $gap = $this->statusEmployee('970', 'Employee Gemma', 'Regular', true, '2026-01-05', '2026-11-12');
        $this->withStatus($gap, 'Regular', true, '2026-11-16');
        $this->withStatus($gap, 'Regular', true, '2026-11-16');
        $late = $this->statusEmployee('971', 'Employee Lito', 'Regular', true, '2026-11-12');
        $this->compute();

        $text = $this->text($this->block($this->page()));
        $this->assertStringStartsWith('2 employees have no employment status on some days of this payroll, so those days are not paid.', $text);
        $this->assertStringContainsString('Employee Gemma (Nov 13 to Nov 15) Fix now', $text);
        $this->assertStringContainsString('Employee Lito (Nov 11) Fix now', $text);
        $this->assertStringContainsString($this->employeePageOf($gap), $this->block($this->page()), 'a gap in the past');

        // One of them without any day: they are not all "some days".
        $this->noStatus('972', 'Employee Nolan');
        $this->compute();
        $text = $this->text($this->block($this->page()));
        $this->assertStringStartsWith('3 employees have no employment status on some or all days of this payroll, so those days are not paid.', $text);
        $this->assertStringContainsString('Employee Nolan (whole cutoff)', $text);
    }

    #[TestDox('S-024.3.1 every day covered: nothing is shown')]
    public function test_s_024_3_1_nothing_to_show(): void
    {
        $this->statusEmployee('971', 'Employee Regina', 'Regular', true);
        $this->statusEmployee('973', 'Employee Tomas', 'Training', false);
        $this->compute();
        $html = $this->page();
        $this->assertNull($this->block($html));
        $this->assertNull($this->block($html, 'statusChangedWarning'));
        $this->assertStringNotContainsString('employment status', $this->question($html));
    }

    #[TestDox('S-024.3.1 Fix now leads to the Missing Status screen for no status now, to the employee page for a gap in the past or an inactive person, and to a page the user may open')]
    public function test_s_024_3_1_where_the_link_leads(): void
    {
        $now = $this->noStatus('970', 'Employee Nolan');
        $gap = $this->statusEmployee('971', 'Employee Gemma', 'Training', false, '2026-01-05', '2026-11-17');
        $this->withStatus($gap, 'Regular', true, '2026-11-23');
        $left = $this->noStatus('972', 'Employee Lito');
        $this->compute();
        $left->update(['status' => 'inactive']); // left after the compute: the screen lists active people only

        $block = (string) $this->block($this->page());
        $this->assertStringContainsString($this->screenOf($now), $block);
        $this->assertStringNotContainsString($this->employeePageOf($now), $block);
        foreach ([$gap, $left] as $employee) {
            $this->assertStringContainsString($this->employeePageOf($employee), $block);
            $this->assertStringNotContainsString($this->screenOf($employee), $block);
        }

        // The link finds the person's row on the screen.
        $this->actingAs($this->c)->get(route('employees.missing-status'))->assertStatus(200)
            ->assertSee('id="employee-' . $now->id . '"', false)
            ->assertDontSee('id="employee-' . $gap->id . '"', false);

        // Someone who sees payroll but may not open that screen keeps the employee page.
        DB::table('feature_permissions')->where('role', 'hr_staff')
            ->whereIn('feature_key', ['employment_status', 'basic_information'])->update(['can_edit' => false]);
        DB::table('feature_permissions')->where('role', 'hr_staff')
            ->where('feature_key', 'nav_payroll')->update(['can_view' => true, 'can_edit' => true]);
        $this->actingAs($this->h)->get(route('employees.missing-status'))->assertStatus(403);
        $block = (string) $this->block($this->actingAs($this->h)->get("/payroll/{$this->nov->id}")->assertStatus(200)->getContent());
        $this->assertStringContainsString($this->employeePageOf($now), $block);
        $this->assertStringNotContainsString($this->screenOf($now), $block);
    }

    #[TestDox('S-024.3.2 a status set after the compute: the page asks for a recompute, and after it shows nothing')]
    public function test_s_024_3_2_recompute_after_the_fix(): void
    {
        $employee = $this->noStatus('970', 'Employee Nolan');
        $this->worked($employee, '2026-11-18');
        $this->compute();
        $this->assertNull($this->block($this->page(), 'statusChangedWarning'));

        $this->withStatus($employee, 'Regular', true, '2026-01-01');
        $html = $this->page();
        $this->assertNull($this->block($html));
        $text = $this->text($this->block($html, 'statusChangedWarning'));
        $this->assertStringStartsWith('The employment status of 1 employee changed after this payroll was computed. Recompute it, or their pay stays as it is.', $text);
        $this->assertStringContainsString('Employee Nolan', $text);
        $this->assertStringContainsString('The employment status of 1 employee changed after this payroll was computed.', $this->question($html));

        $this->actingAs($this->c)->post("/payroll/{$this->nov->id}/recompute")->assertStatus(302);
        $this->assertNull($this->block($this->page(), 'statusChangedWarning'));
        $this->assertEquals(645.00, (float) $this->stored($employee)->final_pay);

        // The other way round: the status is removed after the compute.
        DB::table('employee_status_history')->where('employee_id', $employee->id)->delete();
        $html = $this->page();
        $this->assertNotNull($this->block($html));
        $this->assertStringContainsString('Employee Nolan', $this->text($this->block($html, 'statusChangedWarning')));
    }

    #[TestDox('S-024.3.3 finalize repeats the count and goes through; a final run shows nothing and never changes')]
    public function test_s_024_3_3_finalize(): void
    {
        $employee = $this->noStatus('970', 'Employee Nolan');
        $this->worked($employee, '2026-11-18');
        $this->compute();
        $this->assertStringContainsString(
            '1 employee has no employment status, so they are not paid in this payroll.\n\nAre you sure',
            $this->question($this->page())
        );

        $this->actingAs($this->c)->post("/payroll/{$this->nov->id}/finalize")->assertStatus(302);
        $this->assertSame('final', $this->nov->fresh()->status);
        $this->withStatus($employee, 'Regular', true, '2026-01-01');
        $before = DB::table('payroll_items')->get()->all();
        $html = $this->page();
        $this->assertNull($this->block($html));
        $this->assertNull($this->block($html, 'statusChangedWarning'));
        $this->actingAs($this->c)->post("/payroll/{$this->nov->id}/recompute")->assertStatus(302);
        $this->assertEquals($before, DB::table('payroll_items')->get()->all());
    }
}
