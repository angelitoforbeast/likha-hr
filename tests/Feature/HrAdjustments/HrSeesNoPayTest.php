<?php

namespace Tests\Feature\HrAdjustments;

use Illuminate\Support\Facades\DB;

/**
 * S-025.2: only how many lines the CEO added is said, and ids of other lines are refused.
 * That no answer holds pay (S-025.2.1), and that every other payroll address stays closed
 * (S-025.2.2), is in ExcelCheck\NoPayAnywhereTest.
 */
class HrSeesNoPayTest extends HrAdjustmentsTestCase
{
    public function test_s_025_2_3_only_how_many_lines_the_ceo_added(): void
    {
        $this->saveCeo($this->lito, [['name' => 'Secret 731 bonus', 'amount' => '731'], ['name' => 'Second', 'amount' => '-219']])->assertStatus(200);
        $this->adjustment($this->nena, 645, 'Old line');
        $this->saveHr($this->lito, [self::add('Double pay', '718.00')])->assertStatus(200)->assertJson(['others' => 2]);

        $html = $this->page()->assertStatus(200)->getContent();
        $text = $this->text($html);
        $this->assertStringContainsString('The CEO added 2 lines', $text);
        $this->assertStringContainsString('The CEO added 1 line.', $text);
        foreach (['Secret', '731', 'Second', '219', 'Old line', '645'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html);
        }
        $this->assertSame([1, []], [$this->person($this->nena)['others'], $this->person($this->nena)['lines']]);
    }

    public function test_s_025_2_3_names_offered_are_only_those_of_hr(): void
    {
        $this->saveCeo($this->nena, [['name' => 'Secret 731 bonus', 'amount' => '731']])->assertStatus(200);
        $this->adjustment($this->nena, 5, 'Old line');
        $this->saveHr($this->lito, [self::add('Double pay', '718.00')])->assertStatus(200);
        preg_match('/<datalist.*?<\/datalist>/s', $this->page()->getContent(), $m);
        $this->assertStringContainsString('value="Double pay"', $m[0]);
        $this->assertSame(1, substr_count($m[0], '<option'));
    }

    public function test_s_025_2_4_lines_and_people_that_are_not_for_hr(): void
    {
        $this->saveCeo($this->lito, [['name' => 'Secret', 'amount' => '731']])->assertStatus(200);
        $ceo = $this->idOf($this->lito, 'Secret');
        $old = $this->adjustment($this->lito, 9, 'Old line');
        $this->saveHr($this->lito, [self::add('Mine', '1')])->assertStatus(200);
        $this->saveHr($this->nena, [self::add('Hers', '2')])->assertStatus(200);
        $hers = $this->idOf($this->nena, 'Hers');
        $otherCutoff = $this->insert('payroll_adjustments', ['employee_id' => $this->lito->id, 'cutoff_start' => '2026-10-26', 'cutoff_end' => '2026-11-10', 'name' => 'October', 'amount' => 3, 'created_by' => $this->h->id]);
        $before = $this->wholeDatabase();

        $answers = [];
        foreach ([$ceo, $old, $hers, $otherCutoff, 999999] as $id) {
            $answers[] = $this->saveHr($this->lito, [self::add('Taken', '1', $id)])->assertStatus(422)->getContent();
            $this->assertSame($before, $this->wholeDatabase());
        }
        $this->assertCount(1, array_unique($answers), 'the answer must not say whose line it is');

        // Leaving them out of the request does not remove them.
        $this->saveHr($this->lito, [])->assertStatus(200);
        $this->assertSame([['Secret', '731.00', $this->c->id], ['Old line', '9.00', null]], $this->stored($this->lito));
        $this->assertSame('740.00', $this->itemOf($this->lito)->adjustments);
        $this->assertSame([['Hers', '2.00', $this->h->id]], $this->stored($this->nena));

        // Someone who is not in the run, and nobody.
        $before = $this->wholeDatabase();
        foreach ([$this->a->id, 999999] as $id) {
            $this->actingAs($this->h)->postJson("/payroll/{$this->nov->id}/additions", ['employee_id' => $id, 'version' => 'x', 'lines' => [self::add('Bonus', '1')]])
                ->assertStatus(422)->assertJson(['message' => 'This person is not in this payroll. Reload the page.']);
        }
        $this->assertSame($before, $this->wholeDatabase());
    }

    public function test_s_025_2_4_who_added_a_line_cannot_be_sent(): void
    {
        $this->saveHr($this->lito, [self::add('Mine', '1') + ['created_by' => $this->c->id]])->assertStatus(200);
        $this->assertSame([['Mine', '1.00', $this->h->id]], $this->stored($this->lito));
    }

    public function test_a_line_name_with_html_is_text(): void
    {
        $this->saveHr($this->lito, [self::add('<img src=x onerror=alert(1)>', '1')])->assertStatus(200);
        $this->assertStringNotContainsString('<img src=x', $this->page()->getContent());
        $this->assertStringNotContainsString('<img src=x', $this->actingAs($this->c)->get("/payroll/{$this->nov->id}")->getContent());
    }

    public function test_the_page_is_not_kept_by_the_browser(): void
    {
        $this->assertStringContainsString('no-store', $this->page()->headers->get('Cache-Control'));
    }

    /** An account that is gone could have been anyone's, so its lines are not shown to HR. */
    public function test_lines_of_a_deleted_account_are_not_shown(): void
    {
        $this->saveHr($this->lito, [self::add('Mine', '1')], $this->h2)->assertStatus(200);
        DB::table('users')->where('id', $this->h2->id)->delete();
        $this->assertSame([[], 1], [$this->person($this->lito)['lines'], $this->person($this->lito)['others']]);
    }
}
