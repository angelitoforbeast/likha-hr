<?php

namespace Tests\Feature\HrAdjustments;

use Illuminate\Support\Facades\DB;

/** S-025.3: the run page says who added each line; the files say nothing new. */
class CeoSeesAuthorsTest extends HrAdjustmentsTestCase
{
    private function runPage(): string
    {
        return $this->actingAs($this->c)->get("/payroll/{$this->nov->id}")->assertStatus(200)->getContent();
    }

    /** The lines under the name on the run page. */
    private function shownFor(\App\Models\Employee $employee): string
    {
        $id = $this->itemOf($employee)->id;
        $this->assertSame(1, preg_match('/<div id="adj-lines-' . $id . '".*?<\/div>\s*<\/td>/s', $this->runPage(), $m), 'no lines under the name');

        return $this->text($m[0]);
    }

    public function test_s_025_3_1_the_author_of_each_line(): void
    {
        $this->adjustment($this->lito, 9, 'Old line');
        $old = $this->idOf($this->lito, 'Old line');
        $this->saveCeo($this->lito, [['id' => $old, 'name' => 'Old line', 'amount' => '9'], ['name' => 'Bonus', 'amount' => '5']])->assertStatus(200);
        $this->saveHr($this->lito, [self::deduct('House rent', '1000')])->assertStatus(200);

        $this->assertSame('Old line 9.00 Bonus 5.00, added by Ceo Tester House rent -1,000.00, added by Hr One', $this->shownFor($this->lito));
        $this->assertSame('', $this->shownFor($this->nena));

        // The same in the window, also right after a save.
        preg_match('/data-item-id="' . $this->itemOf($this->lito)->id . '"[^>]*data-lines="([^"]*)"/s', $this->runPage(), $m);
        $authors = [null, 'Ceo Tester', 'Hr One'];
        $lines = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $this->assertSame($authors, array_map(fn ($line) => $line['by'] ?? null, $lines));
        $response = $this->saveCeo($this->lito, array_map(fn ($line) => array_diff_key($line, ['by' => 1]), $lines))->assertStatus(200);
        $this->assertSame($authors, array_map(fn ($line) => $line['by'] ?? null, $response->json('lines')));

        // A final run still says it, and so does a line of an account that is gone.
        DB::table('users')->where('id', $this->h->id)->delete();
        $this->nov->update(['status' => 'final']);
        $this->assertSame('Old line 9.00 Bonus 5.00, added by Ceo Tester House rent -1,000.00, added by a deleted account', $this->shownFor($this->lito));
    }

    public function test_s_025_3_1_two_lines_that_look_the_same(): void
    {
        $this->saveCeo($this->lito, [['name' => 'Bonus', 'amount' => '5']])->assertStatus(200);
        $this->saveHr($this->lito, [self::add('Bonus', '5')])->assertStatus(200);
        $this->assertSame('Bonus 5.00, added by Ceo Tester Bonus 5.00, added by Hr One', $this->shownFor($this->lito));
    }

    public function test_s_025_3_1_a_held_line(): void
    {
        DB::table('employee_status_history')->where('employee_id', $this->lito->id)->delete();
        $this->computeRun();
        $this->saveHr($this->lito, [self::add('Double pay', '718')])->assertStatus(200);
        $this->assertSame('Double pay 718.00, added by Hr One (held, not in the pay)', $this->shownFor($this->lito));
    }

    public function test_s_025_3_2_the_ceo_changes_and_removes_a_line_of_hr(): void
    {
        $this->saveHr($this->lito, [self::add('Double pay', '718'), self::deduct('House rent', '1000')])->assertStatus(200);
        $this->saveCeo($this->lito, [['id' => $this->idOf($this->lito, 'Double pay'), 'name' => 'Double pay (Nov 12)', 'amount' => '700']])->assertStatus(200);
        $this->assertSame([['Double pay (Nov 12)', '700.00', $this->h->id]], $this->stored($this->lito));
        $this->assertSame('700.00', $this->itemOf($this->lito)->adjustments);
        // It is still a line of HR, as it is now.
        $this->assertSame([['Double pay (Nov 12)'], ['700.00'], 0], [array_column($this->person($this->lito)['lines'], 'name'), array_column($this->person($this->lito)['lines'], 'amount'), $this->person($this->lito)['others']]);
    }

    public function test_s_025_3_3_no_author_on_the_files(): void
    {
        $this->saveHr($this->lito, [self::add('Double pay', '718')])->assertStatus(200);
        $item = $this->itemOf($this->lito);
        $this->assertEquals([['name' => 'Double pay', 'amount' => 718]], $item->adjustment_lines);
        $run = $this->actingAs($this->c);
        $files = [
            $run->get("/payroll/{$this->nov->id}/payslip/{$item->id}")->assertStatus(200)->getContent(),
            $run->get("/payroll/{$this->nov->id}/export-pdf")->assertStatus(200)->getContent(),
            $run->get("/payroll/{$this->nov->id}/export-csv")->assertStatus(200)->streamedContent(),
        ];
        foreach ($files as $file) {
            $this->assertStringContainsString('718.00', $file);
            $this->assertStringNotContainsString('Hr One', $file);
            $this->assertStringNotContainsString('added by', $file);
        }
    }
}
