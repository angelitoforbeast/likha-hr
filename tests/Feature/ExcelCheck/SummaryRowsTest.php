<?php

namespace Tests\Feature\ExcelCheck;

/** S-026: the SUMMARY rows of one person are added together, then compared once with the payslip tabs. */
class SummaryRowsTest extends ExcelCheckTestCase
{
    private const TABS = 'Lito Ramos has 2 payslip tabs ("Ramos" and "Ramos (2)"), added together here.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->worker('Lito Ramos');
        $this->computeRun();
    }

    /** Lito's tabs: 6 days at 440.00 (2,640.00) and, unless it says otherwise, 7 days (3,080.00). */
    private function twoTabs(array $first = [], array $second = []): PayrollXlsx
    {
        return (new PayrollXlsx())->person('Ramos, Lito', $first + ['days' => 6])->person('Ramos, Lito', $second + ['days' => 7, 'tab' => 'Ramos (2)']);
    }

    private function needs(PayrollXlsx $file): string
    {
        return $this->part($this->upload($file)->assertStatus(200)->getContent(), 'needs-checking');
    }

    public function test_s_026_1_the_rows_add_up_to_the_tabs(): void
    {
        $needs = $this->needs($this->twoTabs());
        $this->assertSame(1, substr_count($needs, self::TABS));
        $this->assertStringNotContainsString('SUMMARY', $needs);
    }

    public function test_s_026_2_only_one_of_the_tabs(): void
    {
        foreach ([$this->twoTabs([], ['in_summary' => false]), $this->twoTabs([], ['summary' => 0.0])] as $file) {
            $needs = $this->needs($file);
            $this->assertSame(1, substr_count($needs, self::TABS . ' The SUMMARY tab has only one of them.'));
            $this->assertSame(1, substr_count($needs, 'payslip tabs'));
        }
    }

    public function test_s_026_3_the_rows_add_up_to_something_else(): void
    {
        $needs = $this->needs($this->twoTabs([], ['summary' => 3000.0]));
        $this->assertSame(1, substr_count($needs, self::TABS . ' SUMMARY says ₱5,640.00 (2 rows), the tabs together say ₱5,720.00.'));
        $this->assertSame(1, substr_count($needs, 'payslip tabs'));

        // One tab's row twice, and the other one's not at all: also when the sum is by chance the other tab.
        $needs = $this->needs($this->twoTabs(['days' => 4], ['days' => 8, 'summary' => 1760.0]));
        $this->assertStringContainsString('SUMMARY says ₱3,520.00 (2 rows), the tabs together say ₱5,280.00.', $needs);
        $this->assertStringNotContainsString('only one of them', $needs);
    }

    public function test_s_026_4_a_zero_or_empty_row_counts_as_nothing(): void
    {
        $this->worker('Nena Santos');
        $this->computeRun();
        // With a third person Lito's two rows are in one group, rows 2 and 3, as HR has them.
        $zero = $this->twoTabs(['days' => 13], ['days' => 0])->person('Santos, Nena');
        $empty = $this->twoTabs(['days' => 13], ['days' => 0])->person('Santos, Nena')->replace('SUMMARY', 'D3', null);
        foreach ([$zero, $empty] as $file) {
            $needs = $this->needs($file);
            $this->assertSame(1, substr_count($needs, self::TABS));
            $this->assertStringNotContainsString('SUMMARY', $needs);
        }
    }

    public function test_s_026_5_one_tab_listed_twice(): void
    {
        $this->worker('Nena Santos');
        $this->computeRun();
        // Below its totals, SUMMARY has Lito with the full amount again.
        $file = (new PayrollXlsx())->person('Ramos, Lito')->person('Santos, Nena')
            ->replace('SUMMARY', 'A20', 'Ramos')->replace('SUMMARY', 'B20', 'Lito')->replace('SUMMARY', 'D20', 5720.0);
        $needs = $this->needs($file);
        $this->assertSame(1, substr_count($needs, 'SUMMARY says ₱11,440.00 (2 rows) for Lito Ramos, but the payslip tab says ₱5,720.00.'));
    }
}
