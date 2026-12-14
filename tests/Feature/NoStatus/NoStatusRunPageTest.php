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
            $this->assertStringContainsString('href="' . route('employees.edit', $employee) . '#employment-status"', $block);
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
