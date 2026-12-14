<?php

namespace Tests\Feature\HolidayOt;

use App\Models\PayrollItem;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * S-018.2: the payslip and its print, the run list and its totals, the print view (PDF) and
 * the CSV agree on the new overtime; an item stored before 018 still opens and shows 1.25;
 * payroll:compare shows the new overtime of a draft computed before 018 and writes nothing.
 */
class HolidayOtScreensTest extends HolidayOtTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->holiday(self::REGULAR, 'regular');
        $this->holiday(self::SPECIAL, 'special');
        foreach (['2026-11-18', self::REGULAR, self::ORDINARY] as $date) {
            $this->workedWithOvertime($this->hw, $date);
        }
    }

    private function list(): string
    {
        return $this->text($this->actingAs($this->c)->get("/payroll/{$this->nov->id}")->assertStatus(200)->getContent());
    }

    private function printView(): string
    {
        return $this->text($this->actingAs($this->c)->get("/payroll/{$this->nov->id}/export-pdf")->assertStatus(200)->getContent());
    }

    /** @return array<int, array<int, string>> the lines of the CSV */
    private function csv(): array
    {
        $content = $this->actingAs($this->c)->get("/payroll/{$this->nov->id}/export-csv")->assertStatus(200)->streamedContent();

        return array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim($content)));
    }

    private function money(mixed $amount): string
    {
        return number_format((float) $amount, 2);
    }

    #[TestDox('S-018.2.1 the payslip, its print, the list, its totals, the print view and the CSV agree')]
    public function test_s_018_2_1_every_place_agrees(): void
    {
        $item = $this->item($this->hw);
        // 100.78 + 209.63 + 100.78
        $this->assertEquals(411.19, (float) $item->ot_pay);

        $payslip = $this->payslip($item);
        $this->assertSame([
            'Overtime Pay (3.00h approved, × 1.25 and 2.6 by day) +₱411.19',
            '↪ Nov 18: 1.00h × ₱645.00 × 1.25 +₱100.78',
            '↪ Nov 19: 1.00h × ₱645.00 × 2.6 +₱209.63',
            '↪ Nov 23: 1.00h × ₱645.00 × 1.25 +₱100.78',
        ], $this->overtimeLines($item));
        $this->assertStringContainsString('NET PAY ₱' . $this->money($item->final_pay), $payslip);
        $this->assertStringContainsString('Total Additions +₱' . $this->money((float) $item->ot_pay + (float) $item->total_earnings), $payslip);
        // The payslip's print button prints this same page.
        $this->assertStringContainsString('window.print()', $this->payslipHtml($item));

        $net = $this->money($item->final_pay);
        foreach (['list' => $this->list(), 'print view' => $this->printView()] as $place => $text) {
            $this->assertStringContainsString("{$net} ", $text, $place);
            $this->assertMatchesRegularExpression('/TOTALS \(1 employees\).* ' . preg_quote($net, '/') . '/', $text, "{$place} totals");
            $this->assertStringNotContainsString('1.25', $text, $place);
        }

        $lines = $this->csv();
        $this->assertSame([
            'Employee', 'Department', 'Daily Rate', 'Req. Mandays', 'Days Worked', 'Absent Days', 'Late Min', 'Early Min',
            'Basic Pay', 'Late Ded.', 'Early Ded.', 'Absence Ded.', 'Earnings', 'Deductions', 'Gross Pay', 'Adjustments', 'Final Pay', 'Notes',
        ], $lines[0], 'the CSV keeps its columns and their order');
        $row = collect($lines)->firstWhere(0, 'Employee H');
        $this->assertSame([$this->money($item->gross_pay), $this->money($item->final_pay)], [$row[14], $row[16]]);
        $this->assertSame($this->money((float) $item->base_pay + (float) $item->ot_pay), $row[14], 'gross = basic + OT');
    }

    #[TestDox('S-018.2.1 an item stored before 018, without ot_multiplier, still opens and shows 1.25')]
    public function test_s_018_2_1_old_item(): void
    {
        (new PayrollServiceBefore018())->computePayroll($this->nov);
        $item = PayrollItem::where('payroll_run_id', $this->nov->id)->where('employee_id', $this->hw->id)->firstOrFail();
        $this->assertArrayNotHasKey('ot_multiplier', $this->row($item, self::REGULAR));
        $this->assertEquals(302.34, (float) $item->ot_pay, 'paid at 1.25 then');

        $this->assertSame([
            'Overtime Pay (3.00h approved × 1.25) +₱302.34',
            '↪ Nov 18: 1.00h × ₱645.00 × 1.25 +₱100.78',
            '↪ Nov 19: 1.00h × ₱645.00 × 1.25 +₱100.78',
            '↪ Nov 23: 1.00h × ₱645.00 × 1.25 +₱100.78',
        ], $this->overtimeLines($item));
        $this->assertStringContainsString($this->money($item->final_pay), $this->list());
        $this->assertStringContainsString($this->money($item->final_pay), $this->printView());
    }

    #[TestDox('S-018.2.2 payroll:compare on a draft computed before 018 lists only the employee with holiday OT, with ot_pay, gross, net and the day, and writes nothing')]
    public function test_s_018_2_2_compare(): void
    {
        // Ordinary OT only: unchanged.
        $ordinary = $this->veteran('961', 'Employee J', 645.00);
        $this->workedWithOvertime($ordinary, self::ORDINARY);
        // Holiday OT, but not holiday-eligible: unchanged.
        $notEligible = $this->veteran('962', 'Employee K', 645.00);
        $this->holidayEligible($notEligible, false);
        $this->workedWithOvertime($notEligible, self::REGULAR);
        $this->workedWithOvertime($notEligible, self::SPECIAL);
        // A special day too, for the employee with holiday OT.
        $this->workedWithOvertime($this->hw, self::SPECIAL);

        (new PayrollServiceBefore018())->computePayroll($this->nov);
        $stored = PayrollItem::where('payroll_run_id', $this->nov->id)->where('employee_id', $this->hw->id)->firstOrFail();
        $before = $this->wholeDatabase();

        [$code, $output] = $this->compareCommand($this->nov->id);
        $this->assertSame(0, $code);
        $this->assertSame($before, $this->wholeDatabase(), 'compare writes nothing');

        // 100.78 × 4 → 100.78 + 209.63 + 136.26 + 100.78: +144.33
        $gross = (float) $stored->gross_pay;
        $final = (float) $stored->final_pay;
        $block = [
            "Employee {$this->hw->id}",
            '  ot_pay: 403.12 -> 547.45',
            '  gross_pay: ' . number_format($gross, 2, '.', '') . ' -> ' . number_format($gross + 144.33, 2, '.', ''),
            '  final_pay: ' . number_format($final, 2, '.', '') . ' -> ' . number_format($final + 144.33, 2, '.', ''),
            '  daily_breakdown 2026-11-19 ot_amount: 100.78 -> 209.63',
            '  daily_breakdown 2026-11-20 ot_amount: 100.78 -> 136.26',
            '  daily_breakdown 2026-11-19 ot_multiplier: 1.25 -> 2.6',
            '  daily_breakdown 2026-11-20 ot_multiplier: 1.25 -> 1.69',
        ];
        $this->assertStringContainsString(implode("\n", $block) . "\n", $output);
        $this->assertSame(1, substr_count($output, 'Employee '), 'only the employee whose overtime changes is listed');
        $this->assertSame(
            'Compared: 3. Different final pay: 1. Total pay difference (calculated - stored): 144.33. Label changes only: 0',
            last(explode("\n", $output))
        );
        $this->assertSame(1, DB::table('payroll_runs')->where('id', $this->nov->id)->where('status', 'draft')->count());
    }
}
