<?php

namespace Tests\Feature\Adjustments;

use App\Models\PayrollAdjustment;
use App\Models\PayrollRun;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * S-010.1 to S-010.8: an employee's adjustment in a payroll run is a set of named, signed lines.
 */
class ItemizedAdjustmentsTest extends AdjustmentsTestCase
{
    #[TestDox('S-010.1 lines are added, edited and removed per employee; the run page modal shows them, their sum and name suggestions')]
    public function test_s_010_1_add_edit_remove_lines(): void
    {
        $this->computeRun();
        // A name used before in another cutoff is offered as a suggestion.
        DB::table('payroll_adjustments')->insert([
            'employee_id' => $this->e2->id, 'cutoff_start' => '2026-09-16', 'cutoff_end' => '2026-09-30',
            'name' => 'Uniform', 'amount' => -350, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->saveLines($this->e1, [
            ['name' => 'House rent', 'amount' => -100],
            ['name' => 'Bonus', 'amount' => '50.50'],
        ])->assertStatus(200)->assertJson(['success' => true, 'adjustments' => '-49.50']);
        $this->assertSame([['House rent', '-100.00'], ['Bonus', '50.50']], $this->namesAndAmounts($this->e1));
        $this->assertEquals([['name' => 'House rent', 'amount' => -100.0], ['name' => 'Bonus', 'amount' => 50.5]], $this->item($this->e1)->adjustment_lines);
        $this->assertEquals(-49.50, (float) $this->item($this->e1)->adjustments);

        // Edit: rename one line and change the other's amount; the rows keep their ids.
        $rentId = $this->masterIdOf($this->e1, 'House rent');
        $bonusId = $this->masterIdOf($this->e1, 'Bonus');
        $this->saveLines($this->e1, [
            ['id' => $rentId, 'name' => 'House rent (Oct)', 'amount' => -100],
            ['id' => $bonusId, 'name' => 'Bonus', 'amount' => 75.25],
        ])->assertStatus(200)->assertJson(['adjustments' => '-24.75']);
        $this->assertSame([$rentId, $bonusId], array_column($this->masterLines($this->e1), 'id'));
        $this->assertSame([['House rent (Oct)', '-100.00'], ['Bonus', '75.25']], $this->namesAndAmounts($this->e1));

        // Remove: a line left out of the set is deleted; E2 is untouched throughout.
        $this->saveLines($this->e1, [['id' => $bonusId, 'name' => 'Bonus', 'amount' => 75.25]])->assertStatus(200);
        $this->assertSame([['Bonus', '75.25']], $this->namesAndAmounts($this->e1));
        $this->assertEquals(75.25, (float) $this->item($this->e1)->adjustments);
        $this->assertSame([], $this->masterLines($this->e2));

        // Removing every line leaves no adjustment.
        $this->saveLines($this->e1, [])->assertStatus(200)->assertJson(['adjustments' => '0.00']);
        $this->assertSame([], $this->masterLines($this->e1));
        $this->assertEquals(0.0, (float) $this->item($this->e1)->adjustments);

        $this->saveLines($this->e1, [['name' => 'House rent', 'amount' => -100], ['name' => 'Bonus', 'amount' => 50.5]]);
        $html = $this->actingAs($this->c)->get("/payroll/{$this->run->id}")->assertStatus(200)->getContent();
        $this->assertStringContainsString('id="adjModal"', $html);
        $this->assertStringContainsString('id="adj-lines"', $html);
        $this->assertStringContainsString('id="adj-sum"', $html);
        $this->assertStringContainsString('id="adj-add-line"', $html);
        $this->assertMatchesRegularExpression('/<datalist id="adj-name-suggestions">.*<option value="Bonus">.*<option value="House rent">.*<option value="Uniform">.*<\/datalist>/s', $html);
        $button = $this->editButtonOf($html, $this->item($this->e1)->id);
        $lines = json_decode(html_entity_decode($this->attr($button, 'data-lines')), true);
        $this->assertSame(['House rent', 'Bonus'], array_column($lines, 'name'));
        $this->assertSame(['-100.00', '50.50'], array_column($lines, 'amount'));
        $this->assertSame(array_column($this->masterLines($this->e1), 'id'), array_column($lines, 'id'));
    }

    #[TestDox('S-010.2 net pay is the untouched computation plus the sum of the lines; run page, payslip, print and CSV agree to the centavo')]
    public function test_s_010_2_net_and_totals(): void
    {
        $this->giveBenefit($this->e1, 'SSS Premium', 300);
        $this->computeRun();
        $base1 = $this->netWithoutAdjustment($this->item($this->e1));
        $base2 = $this->netWithoutAdjustment($this->item($this->e2));
        $this->assertGreaterThan(200, $base1);

        $this->saveLines($this->e1, [['name' => 'House rent', 'amount' => -100], ['name' => 'Bonus', 'amount' => 50.51]])->assertStatus(200)
            ->assertJson(['final_pay' => number_format($base1 - 49.49, 2)]);
        $this->saveLines($this->e2, [['name' => 'Transport allowance', 'amount' => 240]])->assertStatus(200);

        $net1 = round($base1 - 49.49, 2);
        $net2 = round($base2 + 240, 2);
        $this->assertEquals($net1, (float) $this->item($this->e1)->final_pay);
        $this->assertEquals($net2, (float) $this->item($this->e2)->final_pay);

        // The compute service gives the same numbers from the master lines.
        $this->computeRun();
        $this->assertEquals($net1, (float) $this->item($this->e1)->final_pay);
        $this->assertEquals($net2, (float) $this->item($this->e2)->final_pay);
        $this->assertEquals(-49.49, (float) $this->item($this->e1)->adjustments);

        $totalAdj = number_format(-49.49 + 240, 2);
        $totalNet = number_format($net1 + $net2, 2);

        $show = $this->actingAs($this->c)->get("/payroll/{$this->run->id}")->assertStatus(200)->getContent();
        preg_match('/<tfoot.*<\/tfoot>/s', $show, $foot);
        $this->assertStringContainsString(">{$totalAdj}<", preg_replace('/\s+/', '', $foot[0]));
        $this->assertStringContainsString(">{$totalNet}<", preg_replace('/\s+/', '', $foot[0]));
        $this->assertStringContainsString(number_format($net1, 2), $this->cellOf($show, 'final-' . $this->item($this->e1)->id));
        $this->assertStringContainsString('-49.49', $this->cellOf($show, 'adj-' . $this->item($this->e1)->id));

        $slip = $this->payslip($this->e1);
        $this->assertMatchesRegularExpression('/NET PAY<\/span>\s*<span>&#8369;' . preg_quote(number_format($net1, 2)) . '</', $slip);

        $pdf = $this->actingAs($this->c)->get("/payroll/{$this->run->id}/export-pdf")->assertStatus(200)->getContent();
        preg_match('/<tfoot.*<\/tfoot>/s', $pdf, $pdfFoot);
        $this->assertStringContainsString(">{$totalAdj}<", preg_replace('/\s+/', '', $pdfFoot[0]));
        $this->assertStringContainsString(">{$totalNet}<", preg_replace('/\s+/', '', $pdfFoot[0]));

        $rows = $this->csvRows();
        $this->assertSame(number_format($net1, 2), $this->csvRowOf($rows, $this->e1)['Final Pay']);
        $this->assertSame('-49.49', $this->csvRowOf($rows, $this->e1)['Adjustments']);
        $this->assertSame('240.00', $this->csvRowOf($rows, $this->e2)['Adjustments']);
    }

    #[TestDox('S-010.3 payslip lists positive lines under Additions and negative ones under Deductions; CSV has a column per line name; names are escaped and formula-guarded')]
    public function test_s_010_3_payslip_and_csv_layout(): void
    {
        $this->giveBenefit($this->e1, 'SSS Premium', 300);
        $this->computeRun();
        $this->saveLines($this->e1, [
            ['name' => 'House rent', 'amount' => -100],
            ['name' => 'Bonus', 'amount' => 50.5],
            ['name' => '<b>Meal</b>', 'amount' => 20],
        ])->assertStatus(200);
        $this->saveLines($this->e2, [['name' => '=HYPERLINK("http://x")', 'amount' => 10], ['name' => '@SUM(A1)', 'amount' => -5], ['name' => '+1', 'amount' => 1], ['name' => '-2', 'amount' => 2]])->assertStatus(200);
        $item = $this->item($this->e1);

        $slip = $this->payslip($this->e1);
        $this->assertStringNotContainsString('Manual Adjustment', $slip);
        $additions = $this->between($slip, '</i> Additions</div>', '</i> Deductions</div>');
        $deductions = $this->between($slip, '</i> Deductions</div>', 'NET PAY');
        $this->assertMatchesRegularExpression('/<span>Bonus<\/span>\s*<span class="text-success">\+&#8369;50\.50<\/span>/', $additions);
        $this->assertStringContainsString('&lt;b&gt;Meal&lt;/b&gt;', $additions);
        $this->assertStringNotContainsString('<b>Meal</b>', $slip);
        $this->assertStringNotContainsString('House rent', $additions);
        $this->assertMatchesRegularExpression('/<span>House rent<\/span>\s*<span class="text-danger">\(&#8369;100\.00\)<\/span>/', $deductions);
        $this->assertStringContainsString('SSS Premium', $deductions);
        $this->assertStringNotContainsString('Bonus', $deductions);
        // The section totals include the lines, so Basic + Additions - Deductions is the net shown.
        $addTotal = (float) $item->ot_pay + (float) $item->total_earnings + 70.5;
        $dedTotal = (float) $item->total_deductions + 100;
        $this->assertMatchesRegularExpression('/Total Additions<\/span>\s*<span class="text-success">\+&#8369;' . preg_quote(number_format($addTotal, 2)) . '</', $additions);
        $this->assertMatchesRegularExpression('/Total Deductions<\/span>\s*<span class="text-danger">\(&#8369;' . preg_quote(number_format($dedTotal, 2)) . '\)</', $deductions);
        $this->assertEquals(round((float) $item->base_pay + $addTotal - $dedTotal, 2), (float) $item->final_pay);

        $show = $this->actingAs($this->c)->get("/payroll/{$this->run->id}")->assertStatus(200)->getContent();
        $this->assertStringNotContainsString('<b>Meal</b>', $show);

        $rows = $this->csvRows();
        $header = $rows[0];
        $total = array_search('Adjustments', $header, true);
        $named = array_slice($header, array_search('Gross Pay', $header, true) + 1, $total - array_search('Gross Pay', $header, true) - 1);
        $this->assertSame(["'+1", "'-2", '<b>Meal</b>', "'=HYPERLINK(\"http://x\")", "'@SUM(A1)", 'Bonus', 'House rent'], $named);
        $this->assertSame(['Adjustments', 'Final Pay', 'Notes'], array_slice($header, $total));
        $r1 = $this->csvRowOf($rows, $this->e1);
        $this->assertSame(['50.50', '-100.00', '20.00', '', '-29.50'], [$r1['Bonus'], $r1['House rent'], $r1['<b>Meal</b>'], $r1["'@SUM(A1)"], $r1['Adjustments']]);
        $r2 = $this->csvRowOf($rows, $this->e2);
        $this->assertSame(['10.00', '-5.00', '1.00', '2.00', '', '8.00'], [$r2["'=HYPERLINK(\"http://x\")"], $r2["'@SUM(A1)"], $r2["'+1"], $r2["'-2"], $r2['Bonus'], $r2['Adjustments']]);
        foreach (array_slice($rows, 1) as $row) {
            foreach ($row as $cell) {
                $this->assertDoesNotMatchRegularExpression('/^[=+@\t\r]/', $cell, 'a CSV cell starts like a formula');
            }
        }
    }

    #[TestDox('S-010.3b CSV: numeric-looking names stay separate columns and a name like a fixed column gets a suffix, so the line columns add up to the total')]
    public function test_s_010_3b_csv_column_names(): void
    {
        $this->computeRun();
        $this->saveLines($this->e1, [['name' => '1', 'amount' => 1], ['name' => '1.0', 'amount' => 2], ['name' => 'Final Pay', 'amount' => 3]])->assertStatus(200);

        $rows = $this->csvRows();
        $header = $rows[0];
        $this->assertSame(1, count(array_keys($header, 'Final Pay', true)));
        $this->assertSame(count($header), count(array_unique($header)));
        $gross = array_search('Gross Pay', $header, true);
        $this->assertSame(['1', '1.0', 'Final Pay (adjustment)', 'Adjustments'], array_slice($header, $gross + 1, 4));
        $r1 = $this->csvRowOf($rows, $this->e1);
        $this->assertSame(['1.00', '2.00', '3.00', '6.00'], [$r1['1'], $r1['1.0'], $r1['Final Pay (adjustment)'], $r1['Adjustments']]);
    }

    #[TestDox('S-010.4 lines survive Recompute and delete-and-recreate; a FINAL run refuses changes and keeps them')]
    public function test_s_010_4_recompute_and_final_lock(): void
    {
        $this->computeRun();
        $this->saveLines($this->e1, [['name' => 'House rent', 'amount' => -100], ['name' => 'Bonus', 'amount' => 50.5]])->assertStatus(200);
        $before = $this->item($this->e1)->only(['adjustments', 'final_pay', 'adjustment_lines']);

        $this->actingAs($this->c)->post("/payroll/{$this->run->id}/recompute")->assertRedirect();
        $this->assertSame($before, $this->item($this->e1)->only(['adjustments', 'final_pay', 'adjustment_lines']));

        // Delete the run and create it again for the same cutoff: the lines come back.
        $this->actingAs($this->c)->delete("/payroll/{$this->run->id}")->assertRedirect();
        $this->actingAs($this->c)->post('/payroll', ['cutoff_start' => self::PERIOD_START, 'cutoff_end' => self::PERIOD_END])->assertRedirect();
        $this->run = PayrollRun::latest('id')->first();
        $this->assertSame($before, $this->item($this->e1)->only(['adjustments', 'final_pay', 'adjustment_lines']));

        $this->actingAs($this->c)->post("/payroll/{$this->run->id}/finalize")->assertRedirect();
        $state = $this->adjustmentState();
        $this->saveLines($this->e1, [['name' => 'Bonus', 'amount' => 999]])->assertStatus(403);
        $this->saveLines($this->e1, [])->assertStatus(403);
        $this->assertSame($state, $this->adjustmentState());
        $html = $this->actingAs($this->c)->get("/payroll/{$this->run->id}")->assertStatus(200)->getContent();
        $this->assertStringNotContainsString('edit-adj-btn', $html);
        $this->assertStringNotContainsString('id="adjModal"', $html);
    }

    #[TestDox('S-010.6 every add, edit and remove is in the audit log with who, when, old and new')]
    public function test_s_010_6_audit(): void
    {
        $this->computeRun();
        $this->freezeTime();
        $this->saveLines($this->e1, [['name' => 'House rent', 'amount' => -100]])->assertStatus(200);
        $id = $this->masterIdOf($this->e1, 'House rent');
        $this->saveLines($this->e1, [['id' => $id, 'name' => 'House rent', 'amount' => -100]])->assertStatus(200); // no change, no entry
        $this->saveLines($this->e1, [['id' => $id, 'name' => 'Rent', 'amount' => -150.25]])->assertStatus(200);
        $this->saveLines($this->e1, [])->assertStatus(200);

        $logs = DB::table('audit_logs')->where('auditable_type', PayrollAdjustment::class)->where('auditable_id', $id)->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'deleted'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($this->c->id, (int) $log->user_id);
            $this->assertSame(now()->format('Y-m-d H:i:s'), $log->created_at);
        }
        $created = json_decode($logs[0]->new_values, true);
        $this->assertSame(['House rent', $this->e1->id], [$created['name'], (int) $created['employee_id']]);
        $this->assertEquals(-100, (float) $created['amount']);
        $old = json_decode($logs[1]->old_values, true);
        $new = json_decode($logs[1]->new_values, true);
        $this->assertSame(['House rent', 'Rent'], [$old['name'], $new['name']]);
        $this->assertEquals([-100, -150.25], [(float) $old['amount'], (float) $new['amount']]);
        $deleted = json_decode($logs[2]->old_values, true);
        $this->assertSame('Rent', $deleted['name']);
        $this->assertEquals(-150.25, (float) $deleted['amount']);
        $this->assertNull($logs[2]->new_values);
    }

    #[TestDox('S-010.7 a line without a name, with a zero, oversized or over-precise amount, or of another employee is refused server-side and nothing changes')]
    public function test_s_010_7_validation(): void
    {
        $this->computeRun();
        $this->saveLines($this->e2, [['name' => 'Bonus', 'amount' => 10]])->assertStatus(200);
        $otherEmployeeLine = $this->masterIdOf($this->e2, 'Bonus');
        DB::table('payroll_adjustments')->insert([
            'employee_id' => $this->e1->id, 'cutoff_start' => '2026-09-16', 'cutoff_end' => '2026-09-30',
            'name' => 'Old', 'amount' => 5, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $otherCutoffLine = (int) DB::getPdo()->lastInsertId();
        $this->saveLines($this->e1, [['name' => 'Keep', 'amount' => 1]])->assertStatus(200);
        $keep = $this->masterIdOf($this->e1, 'Keep');

        $bad = [
            'empty name'             => [['name' => '', 'amount' => 10]],
            'blank name'             => [['name' => '   ', 'amount' => 10]],
            'missing name'           => [['amount' => 10]],
            '61 characters'          => [['name' => str_repeat('a', 61), 'amount' => 10]],
            'control character'      => [['name' => "Bonus\nline", 'amount' => 10]],
            'zero'                   => [['name' => 'Bonus', 'amount' => 0]],
            'zero as text'           => [['name' => 'Bonus', 'amount' => '0.00']],
            'rounds to zero'         => [['name' => 'Bonus', 'amount' => '0.001']],
            'three decimals'         => [['name' => 'Bonus', 'amount' => '1.005']],
            'over a million'         => [['name' => 'Bonus', 'amount' => '1000000.01']],
            'under minus a million'  => [['name' => 'Bonus', 'amount' => -1000000.01]],
            'not a number'           => [['name' => 'Bonus', 'amount' => 'abc']],
            'missing amount'         => [['name' => 'Bonus']],
            'another employee line'  => [['id' => $otherEmployeeLine, 'name' => 'Bonus', 'amount' => 99]],
            'another cutoff line'    => [['id' => $otherCutoffLine, 'name' => 'Old', 'amount' => 99]],
            'same id twice'          => [['id' => $keep, 'name' => 'A', 'amount' => 1], ['id' => $keep, 'name' => 'B', 'amount' => 2]],
            'a good line with a bad' => [['id' => $keep, 'name' => 'Keep', 'amount' => 2], ['name' => '', 'amount' => 3]],
            'fifty-one lines'        => array_fill(0, 51, ['name' => 'x', 'amount' => 1]),
            'eight whole digits'     => [['name' => 'Bonus', 'amount' => '10000000']],
            'overflowing digits'     => [['name' => 'Bonus', 'amount' => '184467440737095557']],
            'bidi override'          => [['name' => "Bonus\u{202E}", 'amount' => 10]],
            'zero-width space'       => [['name' => "Bo\u{200B}nus", 'amount' => 10]],
            'only no-break spaces'   => [['name' => "\u{00A0}\u{00A0}", 'amount' => 10]],
            'line separator'         => [['name' => "Bonus\u{2028}x", 'amount' => 10]],
        ];
        $state = $this->adjustmentState();
        foreach ($bad as $case => $lines) {
            $this->saveLines($this->e1, $lines)->assertStatus(422);
            $this->assertSame($state, $this->adjustmentState(), $case);
        }
        $this->actingAs($this->c)->postJson("/payroll/{$this->run->id}/adjustment", ['payroll_item_id' => $this->item($this->e1)->id])->assertStatus(422);
        $this->actingAs($this->c)->postJson("/payroll/{$this->run->id}/adjustment", ['payroll_item_id' => $this->item($this->e1)->id, 'lines' => 'x'])->assertStatus(422);
        $this->assertSame($state, $this->adjustmentState());

        // A user without payroll access is turned away by the page permission.
        $this->saveLines($this->e1, [['name' => 'Bonus', 'amount' => 10]], $this->h)->assertStatus(403);
        $this->assertSame($state, $this->adjustmentState());

        // The bounds themselves are allowed.
        $this->saveLines($this->e1, [
            ['name' => str_repeat('a', 60), 'amount' => 1000000],
            ['name' => 'Min', 'amount' => '-1000000.00'],
            ['name' => 'Cent', 'amount' => '0.01'],
            ['name' => 'Pamasahe – Niño (Oct)', 'amount' => '0.01'],
        ])->assertStatus(200)->assertJson(['adjustments' => '0.02']);
    }

    #[TestDox('S-010.8 the modal is usable at phone width: full screen below 576 px, line rows wrap, no fixed widths')]
    public function test_s_010_8_phone_width(): void
    {
        $this->computeRun();
        $html = $this->actingAs($this->c)->get("/payroll/{$this->run->id}")->assertStatus(200)->getContent();
        $modal = $this->between($html, '<div class="modal fade" id="adjModal"', '@@END@@');
        $this->assertStringContainsString('modal-fullscreen-sm-down', $modal);
        $this->assertStringContainsString('adj-line d-flex flex-wrap', $modal);
        $this->assertStringNotContainsString('width:', $this->between($html, '<div class="modal fade" id="adjModal"', '</script>'));
        $this->assertStringContainsString('inputmode="decimal"', $modal);
    }

    /* ── Helpers ── */

    private function namesAndAmounts($employee): array
    {
        return array_map(fn ($l) => [$l['name'], $l['amount']], $this->masterLines($employee));
    }

    private function payslip($employee): string
    {
        $item = $this->item($employee);

        return $this->actingAs($this->c)->get("/payroll/{$this->run->id}/payslip/{$item->id}")->assertStatus(200)->getContent();
    }

    private function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        $this->assertNotFalse($start, "missing {$from}");
        $end = strpos($html, $to, $start + strlen($from));

        return $end === false ? substr($html, $start) : substr($html, $start, $end - $start);
    }

    private function editButtonOf(string $html, int $itemId): string
    {
        $this->assertMatchesRegularExpression('/<button[^>]*class="[^"]*edit-adj-btn[^"]*"[^>]*data-item-id="' . $itemId . '"[^>]*>/s', $html);
        preg_match('/<button[^>]*class="[^"]*edit-adj-btn[^"]*"[^>]*data-item-id="' . $itemId . '"[^>]*>/s', $html, $m);

        return $m[0];
    }

    private function attr(string $tag, string $name): string
    {
        $this->assertMatchesRegularExpression('/' . $name . '="([^"]*)"/', $tag);
        preg_match('/' . $name . '="([^"]*)"/', $tag, $m);

        return $m[1];
    }

    private function cellOf(string $html, string $id): string
    {
        preg_match('/id="' . preg_quote($id) . '"[^>]*>(.*?)<\/td>/s', $html, $m);
        $this->assertNotEmpty($m, "no cell {$id}");

        return $m[1];
    }
}
