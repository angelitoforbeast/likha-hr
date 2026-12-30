<?php

namespace Tests\Feature\HolidayPay;

use App\Services\PayrollExcel\SitePayslip;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Feature\ExcelCheck\ExcelCheckTestCase;
use Tests\Feature\ExcelCheck\PayrollXlsx;

/** S-027.2.3: the Excel check (spec 023) with half a day worked on a regular holiday. */
class HolidayPayExcelTest extends ExcelCheckTestCase
{
    #[TestDox('S-027.2.3 half a day on a regular holiday is 1 day of regular holiday on the site and agrees with an Excel that has 1')]
    public function test_s_027_2_3_excel_check(): void
    {
        $this->holiday('2026-11-19', 'regular');
        $lito = $this->worker('Lito Ramos', ['2026-11-19' => 240]);
        $this->holidayEligible($lito, true);
        $this->computeRun();

        $site = new SitePayslip($this->itemOf($lito));
        $this->assertEquals([12.5, 5500.00], [$site->quantity('days'), $site->amount('days')]);
        $this->assertEquals([1.0, 440.00], [$site->quantity('regular'), $site->amount('regular')]);
        $this->assertStringContainsString('Everything is the same', $this->answer((new PayrollXlsx())->person('Ramos, Lito', ['days' => 12.5, 'regular' => 1])));
    }
}
