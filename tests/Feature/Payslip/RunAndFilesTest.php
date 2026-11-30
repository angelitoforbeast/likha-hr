<?php

namespace Tests\Feature\Payslip;

use App\Models\PayrollItem;
use App\Services\PayrollMinutes;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * S-017.3: the run's list, its totals, the print view, the CSV and the payslip give the
 * same numbers, and none of them changes anything.
 */
class RunAndFilesTest extends PayslipTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The example, with one punch on Nov 20, and 10 late and 120 undertime on Nov 21.
        $this->punchedDay($this->a, '2026-11-16', ['10:27:00']);
        $this->punchedDay($this->a, '2026-11-18', ['08:00:00', '12:56:00', '15:12:00', '17:00:00']);
        $this->punchedDay($this->a, '2026-11-19', self::FULL_DAY);
        $this->punchedDay($this->a, '2026-11-20', ['08:05:00']);
        $this->punchedDay($this->a, '2026-11-21', ['08:10:00', '14:00:00']);
        DB::table('employees')->whereIn('id', [$this->e1->id, $this->e2->id])->update(['status' => 'inactive']);
    }

    private function list(): string
    {
        return $this->actingAs($this->c)->get("/payroll/{$this->nov->id}")->assertStatus(200)->getContent();
    }

    private function printView(): string
    {
        return $this->actingAs($this->c)->get("/payroll/{$this->nov->id}/export-pdf")->assertStatus(200)->getContent();
    }

    /** @return array<int, array<int, string>> the lines of the CSV */
    private function csv(): array
    {
        $content = $this->actingAs($this->c)->get("/payroll/{$this->nov->id}/export-csv")->assertStatus(200)->streamedContent();

        return array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim($content)));
    }

    #[TestDox('S-017.3.1 the list, its totals, the print view, the CSV and the payslip agree')]
    public function test_s_017_3_1_every_place_agrees(): void
    {
        $second = $this->veteran('990', 'Employee B');
        $this->punchedDay($second, '2026-11-18', ['08:30:00', '13:00:00', '15:00:00', '17:00:00']);
        $this->compare($second, 'a second employee');
        [$old, $item] = $this->compare($this->a, 'every place');
        $this->assertSamePay($old, $item);

        $minutes = PayrollMinutes::of($item);
        $this->assertSame([22, 184, 480, 1], [$minutes->late, $minutes->undertime, $minutes->missing, $minutes->missingDays]);
        $this->assertSame([
            'Less: Tardiness (22 min) 20.17', 'Less: Undertime (184 min) 168.67', 'Less: Missing punch (1 day, 480 min) 440.00',
        ], $this->lines($item));

        $page = $this->payslip($item);
        $this->assertStringContainsString('Late + UT (min) 206 Missing punch (min) 480', $page);

        // Required, worked, absent, late, UT, missing punch, basic pay; then the totals with B's 30 and 60.
        $numbers = "{$item->required_mandays} {$item->days_worked} {$item->absent_days} 22 184 480 " . number_format((float) $item->base_pay, 2);
        foreach (['list' => $this->text($this->list()), 'print view' => $this->text($this->printView())] as $place => $text) {
            $this->assertStringContainsString("440.00 {$numbers}", $text, $place);
        }
        $this->assertMatchesRegularExpression('/TOTALS \(2 employees\) 23 5 \d+ 52 244 480 /', $this->text($this->list()));

        $lines = $this->csv();
        $this->assertSame([
            'Employee', 'Department', 'Daily Rate', 'Req. Mandays', 'Days Worked', 'Absent Days', 'Late Min', 'Early Min',
            'Basic Pay', 'Late Ded.', 'Early Ded.', 'Absence Ded.', 'Earnings', 'Deductions', 'Gross Pay', 'Adjustments', 'Final Pay', 'Notes',
        ], $lines[0]);
        $row = collect($lines)->firstWhere(0, 'Employee A');
        // The CSV has no missing-punch column: its minutes and amount are with Early, and the note says so.
        $this->assertSame(['22', '664'], [$row[6], $row[7]]);
        $this->assertSame(['20.17', '608.67'], [$row[9], $row[10]]);
        $this->assertSame(
            (int) round(((float) $item->late_deduction + (float) $item->early_deduction) * 100),
            (int) round(((float) $row[9] + (float) $row[10]) * 100)
        );
        $this->assertStringContainsString('Early Min and Early Ded. include missing punch: 1 day, 480 min.', $row[17]);
        $this->assertStringContainsString('Needs check: ' . self::PUNCH_WARNING, $row[17]);
    }

    #[TestDox('S-017.3.1 a check is written out with an icon on the list, on paper and in the CSV, not only coloured')]
    public function test_s_017_3_1_warning_is_text(): void
    {
        $item = $this->item($this->a);
        DB::table('payroll_items')->where('id', $item->id)->update(['notes' => 'A note of HR']);

        $warning = 'Needs check: ' . self::PUNCH_WARNING;
        $this->assertMatchesRegularExpression('/<i class="bi bi-exclamation-triangle-fill"[^>]*><\/i>\s*' . preg_quote($warning, '/') . '/', $this->list());
        $this->assertStringContainsString($warning, $this->text($this->printView()));
        $this->assertStringContainsString(self::PUNCH_WARNING, $this->payslip($item));
        $row = collect($this->csv())->firstWhere(0, 'Employee A');
        $this->assertStringStartsWith('A note of HR | ', $row[17]);

        // Nobody to check: no warning, and the CSV's note is only HR's.
        DB::table('employee_active_statuses')->where('employee_id', $this->a->id)->delete();
        DB::table('attendance_days')->where('employee_id', $this->a->id)->where('payable_work_minutes', 0)->delete();
        $this->item($this->a);
        $this->assertStringNotContainsString('Needs check', $this->list() . $this->printView());
        $this->assertSame('', collect($this->csv())->firstWhere(0, 'Employee A')[17]);
    }

    #[TestDox('S-017.3.1 the CSV of an item that cannot be split keeps its stored values; a combined line still gives the late amount')]
    public function test_s_017_3_1_csv_of_items_without_an_exact_split(): void
    {
        $item = $this->item($this->a);
        $values = function (array $changes) use ($item) {
            DB::table('payroll_items')->where('id', $item->id)->update($changes);
            $row = collect($this->csv())->firstWhere(0, 'Employee A');

            return [$row[6], $row[7], $row[9], $row[10]];
        };
        $stored = [(string) $item->total_late_minutes, (string) $item->total_early_minutes, $item->late_deduction, $item->early_deduction];

        $this->assertSame($stored, $values(['daily_breakdown' => null]));

        $b = $this->veteran('991', 'Employee B', 455.50);
        $this->storedDay($b, '2026-11-18', ['08:12', '14:00', '15:00', '17:00'], 468, 12, 0, $this->lateLunch);
        $this->storedDay($b, '2026-11-19', ['10:27', null, null, '17:00'], 0, 147, 0, $this->lateLunch);
        $this->assertCount(1, $this->lines($this->item($b)));
        $row = collect($this->csv())->firstWhere(0, 'Employee B');
        $this->assertSame(['12', '480', '11.39', '455.49'], [$row[6], $row[7], $row[9], $row[10]], 'the two amounts still add up to 466.88');
    }

    #[TestDox('S-017.3.3 when the list splits the minutes and the CSV keeps the stored ones, its Notes say so after the note of HR')]
    public function test_s_017_3_3_csv_says_it_is_not_split(): void
    {
        $item = $this->item($this->a);
        $note = 'Late and Early columns keep the stored values and are not split as on the payroll list (Late 22 min, UT 184 min, Missing punch 1 day, 480 min).';
        $row = fn () => collect($this->csv())->firstWhere(0, 'Employee A');
        $this->assertStringNotContainsString('not split', $row()[17]);

        // Deductions that no known rounding gives: the minutes can be split, the amounts cannot.
        DB::table('payroll_items')->where('id', $item->id)->update([
            'late_deduction' => (float) $item->late_deduction + 1.34, 'notes' => 'A note of HR',
        ]);
        $this->assertStringContainsString(' 22 184 480 ', $this->text($this->list()));
        $line = $row();
        $this->assertCount(18, $line);
        $this->assertSame([(string) $item->total_late_minutes, (string) $item->total_early_minutes], [$line[6], $line[7]]);
        $this->assertStringStartsWith("A note of HR | {$note}", $line[17]);
        $this->assertStringNotContainsString('include missing punch', $line[17], 'Early does not hold it here');

        // An item the list does not split either has nothing to explain.
        DB::table('payroll_items')->where('id', $item->id)->update(['daily_breakdown' => null]);
        $this->assertSame('A note of HR', $row()[17]);
    }

    #[TestDox('S-017.7.1 the payslip adds up line by line to its net pay with late, undertime, missing punch, overtime, allowance, SSS, +100 and -20')]
    public function test_s_017_7_1_payslip_adds_up(): void
    {
        $this->benefit($this->a, 'Rice Allowance', 20);
        $this->benefit($this->a, 'SSS Premium', 250);
        $this->approveOvertime($this->a, '2026-11-19', 60);
        $this->adjustment($this->a, 100, 'Bonus');
        $this->adjustment($this->a, -20, 'House rent');
        [$old, $item] = $this->compare($this->a, 'late, UT, missing punch, +100 and -20');
        $this->assertSamePay($old, $item);
        $this->assertSame('80.00', $item->adjustments);

        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $this->payslipHtml($item));
        $rows = (new \DOMXPath($dom))->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' payslip-row ')]");
        $cents = [];
        foreach ($rows as $row) {
            [$label, $amount] = [...array_values(array_filter(iterator_to_array($row->childNodes), fn ($node) => $node->nodeName === 'span'))];
            $label = trim(preg_replace('/\s+/u', ' ', $label->textContent));
            $text = trim($amount->textContent);
            $value = (int) round((float) preg_replace('/[^\d.]/', '', $text) * 100);
            $cents[$label] = str_starts_with($text, '(') ? -$value : $value;
        }
        $find = function (string $start) use ($cents) {
            $found = array_filter($cents, fn ($label) => str_starts_with($label, $start), ARRAY_FILTER_USE_KEY);
            $this->assertCount(1, $found, $start);

            return reset($found);
        };
        $basic = $find('Gross Basic') + $find('Less: Absences') + $find('Less: Tardiness (22 min)')
            + $find('Less: Undertime (184 min)') + $find('Less: Missing punch (1 day, 480 min)');
        $additions = $find('Overtime Pay') + $find('Rice Allowance') + $find('Bonus');
        $deductions = $find('SSS Premium') + $find('House rent');
        $this->assertSame([10000, -2000], [$find('Bonus'), $find('House rent')]);
        $this->assertSame($find('BASIC PAY'), $basic);
        $this->assertSame($find('Total Additions'), $additions);
        $this->assertSame($find('Total Deductions'), $deductions);
        $this->assertSame($find('NET PAY'), $basic + $additions + $deductions);
        $this->assertSame((int) round((float) $item->final_pay * 100), $find('NET PAY'));
        $this->assertStringContainsString(self::PUNCH_WARNING, $this->payslip($item));
    }

    #[TestDox('S-017.7.2 the CSV has a column per line name, 017 fills Late and Early, and the whole note cannot start a formula')]
    public function test_s_017_7_2_csv_of_both(): void
    {
        $this->adjustment($this->a, 100, 'Bonus');
        $this->adjustment($this->a, -20, 'x\\" trick');
        $this->adjustment($this->a, 0, null, '=SUM(A1)');
        $this->item($this->a);
        $lines = $this->csv();
        $this->assertSame(['Gross Pay', 'Bonus', 'x\\" trick', 'Adjustments', 'Final Pay', 'Notes'], array_slice($lines[0], 14));

        $row = array_combine($lines[0], collect($lines)->firstWhere(0, 'Employee A'));
        $this->assertSame(['22', '664', '20.17', '608.67'], [$row['Late Min'], $row['Early Min'], $row['Late Ded.'], $row['Early Ded.']]);
        $this->assertSame(['100.00', '-20.00', '80.00'], [$row['Bonus'], $row['x\\" trick'], $row['Adjustments']]);
        $this->assertStringStartsWith("'=SUM(A1) | Early Min and Early Ded. include missing punch", $row['Notes']);
        $this->assertStringContainsString('Needs check: ' . self::PUNCH_WARNING, $row['Notes']);
    }

    #[TestDox('S-017.7.3 the run page shows 017 warnings and minutes beside the lines; before the 010 migration it says so and offers no edit')]
    public function test_s_017_7_3_run_page_of_both(): void
    {
        $this->adjustment($this->a, 100, 'Bonus');
        $this->item($this->a);
        $html = $this->list();
        $this->assertStringContainsString('Needs check: ' . self::PUNCH_WARNING, $html);
        $this->assertStringContainsString('title="Bonus: 100.00"', $html);
        $this->assertStringContainsString('id="adjModal"', $html);
        $this->assertStringContainsString(' 22 184 480 ', $this->text($html));

        (require base_path('database/migrations/2026_10_31_000001_itemize_payroll_adjustments.php'))->down();
        $html = $this->list();
        $this->assertStringContainsString(\App\Models\PayrollAdjustment::NOT_READY, $html);
        $this->assertStringContainsString('Needs check: ' . self::PUNCH_WARNING, $html);
        $this->assertStringNotContainsString('id="adjModal"', $html);
        $this->assertStringContainsString('Less: Missing punch (1 day, 480 min)', $this->payslip(PayrollItem::where('payroll_run_id', $this->nov->id)->firstOrFail()));
    }

    #[TestDox('S-017.3.1 text from a stored item is escaped on every screen')]
    public function test_s_017_3_1_text_is_escaped(): void
    {
        $item = $this->item($this->a);
        $rows = $item->daily_breakdown;
        foreach ($rows as &$row) {
            if (isset($row['warnings'])) {
                $row['warnings'] = ['<b>bold</b>'];
            }
        }
        DB::table('payroll_items')->where('id', $item->id)->update(['daily_breakdown' => json_encode($rows)]);

        foreach ([$this->payslipHtml($item), $this->list(), $this->printView()] as $html) {
            $this->assertStringNotContainsString('<b>bold</b>', $html);
            $this->assertStringContainsString('&lt;b&gt;bold&lt;/b&gt;', $html);
        }
    }

    #[TestDox('S-017.3.2 a recompute of a draft keeps its manual adjustment and note')]
    public function test_s_017_3_2_recompute_keeps_adjustments(): void
    {
        $item = $this->item($this->a);
        $this->actingAs($this->c)->postJson("/payroll/{$this->nov->id}/adjustment", [
            'payroll_item_id' => $item->id,
            'lines' => [['name' => 'Transport', 'amount' => '200.50'], ['name' => 'House rent', 'amount' => '-50.25']],
        ])->assertStatus(200)->assertJson(['success' => true, 'adjustments' => '150.25']);

        $this->actingAs($this->c)->post("/payroll/{$this->nov->id}/recompute")->assertStatus(302);
        $after = PayrollItem::where('payroll_run_id', $this->nov->id)->where('employee_id', $this->a->id)->firstOrFail();
        $this->assertSame(['150.25', null], [$after->adjustments, $after->notes]);
        $this->assertEquals([['name' => 'Transport', 'amount' => 200.5], ['name' => 'House rent', 'amount' => -50.25]], $after->adjustment_lines);
        $this->assertEquals(round((float) $item->final_pay + 150.25, 2), (float) $after->final_pay);
        $this->assertSame($this->oldItem($this->a)->final_pay, $after->final_pay);
    }

    #[TestDox('S-017.3.2 viewing, exporting, printing and comparing change nothing, in a draft or a final run')]
    public function test_s_017_3_2_reading_changes_nothing(): void
    {
        $item = $this->item($this->a);
        foreach (['draft', 'final'] as $status) {
            DB::table('payroll_runs')->where('id', $this->nov->id)->update(['status' => $status]);
            // An old item: what is stored is not what would be computed now.
            DB::table('payroll_items')->where('id', $item->id)->update(['required_mandays' => 14, 'final_pay' => 1]);
            $before = $this->wholeDatabase();

            $this->list();
            $this->printView();
            $this->csv();
            $this->payslip($item);
            $this->actingAs($this->c)->get('/payroll')->assertStatus(200);
            $this->assertSame(0, $this->compareCommand($this->nov->id)[0]);

            $this->assertSame($before, $this->wholeDatabase(), $status);
        }

        $this->actingAs($this->c)->post("/payroll/{$this->nov->id}/recompute")->assertSessionHas('error');
        $this->assertSame($before, $this->wholeDatabase(), 'a final run is not recomputed');
    }
}
