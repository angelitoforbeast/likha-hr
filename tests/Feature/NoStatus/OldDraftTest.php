<?php

namespace Tests\Feature\NoStatus;

use App\Models\Employee;
use App\Services\PayrollService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Spec 024: a recompute of an old draft (Nov 11-25, asked from Dec 11 on) that would lower a
 * pay for days without a status shows who, and changes nothing until it is confirmed.
 */
class OldDraftTest extends NoStatusTestCase
{
    /** Someone paid 645.00 for each of Nov 18 and Nov 23, with a status since January. */
    private function paidThenLate(string $id = '970', string $name = 'Employee Lito'): Employee
    {
        $employee = $this->statusEmployee($id, $name, 'Regular', true);
        $this->worked($employee, '2026-11-18');
        $this->worked($employee, '2026-11-23');

        return $employee;
    }

    private function statusStarts(Employee $employee, string $from): void
    {
        DB::table('employee_status_history')->where('employee_id', $employee->id)->update(['effective_from' => $from]);
    }

    private function compute(): void
    {
        (new PayrollService())->computePayroll($this->nov);
    }

    private function recompute(array $data = []): TestResponse
    {
        return $this->actingAs($this->c)->from("/payroll/{$this->nov->id}")->post("/payroll/{$this->nov->id}/recompute", $data)
            ->assertRedirect("/payroll/{$this->nov->id}");
    }

    private function items(): array
    {
        return DB::table('payroll_items')->orderBy('id')->get()->all();
    }

    private function page(): string
    {
        return $this->actingAs($this->c)->get("/payroll/{$this->nov->id}")->assertStatus(200)->getContent();
    }

    /** The question with its form, or null. */
    private function question(string $html): ?string
    {
        return preg_match('/<div[^>]*id="recomputeQuestion".*?<\/form>/s', $html, $m) ? $m[0] : null;
    }

    private function key(string $question): string
    {
        $this->assertSame(1, preg_match('/name="confirmed" value="([^"]+)"/', $question, $m));

        return $m[1];
    }

    #[TestDox('S-024.5.1 an old draft: the recompute changes nothing and shows who would lose pay, with the days and both amounts')]
    public function test_s_024_5_1_asks_first(): void
    {
        $this->travelTo('2026-12-29 10:00:00');
        $lito = $this->paidThenLate('970', 'Lito <b>Late</b>');
        $regular = $this->paidThenLate('971', 'Employee Regina');
        $this->compute();
        $before = $this->items();
        $paid = number_format((float) $this->stored($lito)->final_pay, 2);
        $this->statusStarts($lito, '2026-11-19');

        $this->recompute()->assertSessionMissing('success');
        $this->assertEquals($before, $this->items());

        $html = $this->page();
        $question = (string) $this->question($html);
        $text = $this->text($question);
        $this->assertStringContainsString('This payroll ended on Nov 25, 2026. A recompute lowers the pay of 1 employee, because some days have no employment status. Nothing is changed yet.', $text);
        $this->assertSame('1,290.00', $paid);
        $this->assertStringContainsString('(Nov 11 to Nov 18): 1,290.00 to 645.00', $text);
        $this->assertStringContainsString('Recompute anyway', $text);
        $this->assertStringContainsString('Lito &lt;b&gt;Late&lt;/b&gt;', $question);
        $this->assertStringNotContainsString($regular->full_name, $text);
        // It is asked once: opening the page again shows no question.
        $this->assertNull($this->question($this->page()));
    }

    #[TestDox('S-024.5.2 confirmed: recomputed. A wrong confirmation, or one for another list, asks again')]
    public function test_s_024_5_2_confirmed(): void
    {
        $this->travelTo('2026-12-29 10:00:00');
        $lito = $this->paidThenLate();
        $mara = $this->paidThenLate('971', 'Employee Mara');
        $this->compute();
        $before = $this->items();
        $this->statusStarts($lito, '2026-11-19');
        $this->recompute();
        $key = $this->key((string) $this->question($this->page()));

        foreach (['1', '', ['x'], str_repeat('0', 40)] as $wrong) {
            $this->recompute(['confirmed' => $wrong]);
            $this->assertEquals($before, $this->items());
        }
        // One more person would lose pay now: the earlier yes does not count for them.
        $this->statusStarts($mara, '2026-11-19');
        $this->recompute(['confirmed' => $key]);
        $this->assertEquals($before, $this->items());

        $question = (string) $this->question($this->page());
        $this->assertStringContainsString('the pay of 2 employees', $this->text($question));
        $this->recompute(['confirmed' => $this->key($question)])->assertSessionHas('success');
        $this->assertEquals(645.00, (float) $this->stored($lito)->final_pay);
        $this->assertEquals(645.00, (float) $this->stored($mara)->final_pay);
        // Nothing more to lose: the next one does not ask.
        $this->recompute()->assertSessionHas('success');
    }

    #[TestDox('S-024.5.3 no question for a draft that ended one cutoff ago or less, when nobody loses pay, or when the days were not paid before')]
    public function test_s_024_5_3_not_asked(): void
    {
        $lito = $this->paidThenLate();
        $this->compute();

        $this->travelTo('2026-12-29 10:00:00');
        $this->recompute()->assertSessionHas('success');
        $this->statusStarts($lito, '2026-11-14'); // the days before were not worked and not paid
        $this->recompute()->assertSessionHas('success');

        $this->statusStarts($lito, '2026-11-19');
        $this->travelTo('2026-12-10 23:59:00');
        $this->recompute()->assertSessionHas('success');
        $this->assertEquals(645.00, (float) $this->stored($lito)->final_pay);
    }

    #[TestDox('S-024.5.3 the first day it is asked is one whole cutoff after the end')]
    public function test_s_024_5_3_first_day(): void
    {
        $lito = $this->paidThenLate();
        $this->compute();
        $this->statusStarts($lito, '2026-11-19');
        $this->travelTo('2026-12-11 00:01:00');
        $this->recompute()->assertSessionMissing('success');
        $this->assertNotNull($this->question($this->page()));
    }

    #[TestDox('S-024.5.4 a loss is shown also when other changes raise the net pay, and for an item without day rows')]
    public function test_s_024_5_4_hidden_losses(): void
    {
        $this->travelTo('2026-12-29 10:00:00');
        $lito = $this->paidThenLate();
        $old = $this->paidThenLate('971', 'Employee Olda');
        $this->compute();
        DB::table('payroll_items')->where('employee_id', $old->id)->update(['daily_breakdown' => null]);
        $this->statusStarts($lito, '2026-11-19');
        $this->statusStarts($old, '2026-11-19');
        foreach (['2026-11-24', '2026-11-25'] as $date) {
            $this->worked($lito, $date); // entered later: the net pay rises although Nov 18 is lost
        }

        $this->recompute()->assertSessionMissing('success');
        $text = $this->text((string) $this->question($this->page()));
        $this->assertStringContainsString('the pay of 2 employees', $text);
        $this->assertStringContainsString('Employee Lito', $text);
        $this->assertStringContainsString('Employee Olda', $text);
    }
}
