<?php

namespace Tests\Feature\HolidayPay;

use App\Models\Employee;
use App\Models\PayrollItem;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Feature\HolidayOt\HolidayOtTestCase;

/**
 * Spec 027: the holiday pay of a regular holiday is a whole day's rate, however long the work
 * was; only the pay for the work follows the hours. On the fixtures of spec 018: Employee H,
 * holiday-eligible, 645.00. "As before" is checked against the copy of the calculation
 * before 018, which has the old holiday pay.
 */
class HolidayPayTest extends HolidayOtTestCase
{
    private const WORKED = 'Regular Holiday Pay (Double Pay Premium)';
    private const NOT_WORKED = 'Holiday Pay (Regular)';
    private const SPECIAL_PREMIUM = 'Special Holiday Premium (30%)';

    #[TestDox('S-027.1.1 half a day on a regular holiday: 322.50 for the work and 645.00 holiday pay')]
    public function test_s_027_1_1_half_day(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->halfDay($this->hw, self::REGULAR);

        $item = $this->item($this->hw);
        $this->assertEquals(322.50, $this->row($item, self::REGULAR)['amount']);
        $this->assertEquals(322.50, (float) $item->base_pay);
        $this->assertSame([self::WORKED => 645.00], $this->earnings($item));
        $this->assertEquals(967.50, (float) $item->final_pay);
        $this->assertEquals(645.00, $this->oldValues($this->hw)['final_pay'], 'before 027 it paid as much as staying at home');
    }

    #[TestDox('S-027.1.2 36 minutes late on a regular holiday: 596.63 for the work and 645.00 holiday pay')]
    public function test_s_027_1_2_late(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->punchedDay($this->hw, self::REGULAR, ['08:36:00', '14:00:00', '15:00:00', '17:00:00']);

        $item = $this->item($this->hw);
        $this->assertSame([444, 36], [$this->row($item, self::REGULAR)['work_mins'], $this->row($item, self::REGULAR)['late']]);
        $this->assertEquals(596.63, (float) $item->base_pay);
        $this->assertSame([self::WORKED => 645.00], $this->earnings($item));
        $this->assertEquals(1241.63, (float) $item->final_pay);
    }

    #[TestDox('S-027.1.3 a whole day on a regular holiday: 645.00 and 645.00, as before')]
    public function test_s_027_1_3_whole_day(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->punchedDay($this->hw, self::REGULAR, self::FULL_DAY);

        $item = $this->assertAsBefore($this->hw);
        $this->assertEquals(645.00, (float) $item->base_pay);
        $this->assertSame([self::WORKED => 645.00], $this->earnings($item));
        $this->assertEquals(1290.00, (float) $item->final_pay);
    }

    #[TestDox('S-027.1.4 a regular holiday not worked: 645.00, as before')]
    public function test_s_027_1_4_not_worked(): void
    {
        $this->holiday(self::REGULAR, 'regular');

        $item = $this->assertAsBefore($this->hw);
        $this->assertEquals(0, (float) $item->base_pay);
        $this->assertSame([self::NOT_WORKED => 645.00], $this->earnings($item));
        $this->assertEquals(645.00, (float) $item->final_pay);
    }

    #[TestDox('S-027.1.5 a stray punch on a regular holiday: nothing for the work and 645.00 holiday pay, as much as staying at home')]
    public function test_s_027_1_5_no_payable_minutes(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->strayPunch($this->hw, self::REGULAR);

        $item = $this->item($this->hw);
        $this->assertEquals(0, $this->row($item, self::REGULAR)['amount']);
        $this->assertEquals(0, (float) $item->base_pay);
        $this->assertSame([self::WORKED => 645.00], $this->earnings($item));
        $this->assertEquals(645.00, (float) $item->final_pay);
        $this->assertEquals(0, $this->oldValues($this->hw)['final_pay'], 'before 027 it paid nothing');
    }

    #[TestDox('S-027.1.6 not holiday-eligible, half a day on a regular holiday: no holiday line, as before')]
    public function test_s_027_1_6_not_eligible(): void
    {
        $this->holidayEligible($this->hw, false);
        $this->holiday(self::REGULAR, 'regular');
        $this->halfDay($this->hw, self::REGULAR);

        $item = $this->assertAsBefore($this->hw);
        $this->assertSame([], $this->earnings($item));
        $this->assertSame([], $item->holiday_earnings_detail);
        $this->assertEquals(322.50, (float) $item->final_pay);
    }

    #[TestDox('S-027.1.7 half a day on a special holiday: the premium stays 30% of the half, as before')]
    public function test_s_027_1_7_special_holiday(): void
    {
        $this->holiday(self::SPECIAL, 'special');
        $this->halfDay($this->hw, self::SPECIAL);

        $item = $this->assertAsBefore($this->hw);
        $this->assertSame([self::SPECIAL_PREMIUM => 96.75], $this->earnings($item));
        $this->assertEquals(419.25, (float) $item->final_pay);
    }

    #[TestDox('S-027.1.8 two regular holidays, one half and one whole, with a rate change between them: each at the rate of its own date')]
    public function test_s_027_1_8_two_holidays_two_rates(): void
    {
        DB::table('employee_rates')->where('employee_id', $this->hw->id)->update(['effective_until' => '2026-11-20']);
        $this->rate($this->hw, 700.00, '2026-11-21');
        $this->holiday(self::REGULAR, 'regular');
        $this->holiday(self::ORDINARY, 'regular');
        $this->halfDay($this->hw, self::REGULAR);
        $this->punchedDay($this->hw, self::ORDINARY, self::FULL_DAY);

        $item = $this->item($this->hw);
        $this->assertEquals(322.50 + 700.00, (float) $item->base_pay);
        $this->assertSame([self::WORKED => 645.00 + 700.00], $this->earnings($item));
        $this->assertSame([self::REGULAR => 645.00, self::ORDINARY => 700.00], $this->detail($item));
        $this->assertEquals(2367.50, (float) $item->final_pay);
    }

    #[TestDox('S-027.1.9 half a day on a regular holiday before the start date: pro-rated, as before')]
    public function test_s_027_1_9_before_start(): void
    {
        DB::table('employees')->where('id', $this->a->id)->update(['status' => 'active']);
        $this->holidayEligible($this->a, true);
        $this->holiday('2026-11-12', 'regular');
        $this->holiday('2026-11-13', 'regular');
        $this->halfDay($this->a, '2026-11-12');
        // Work on a rest day is not paid, and before the start date the holiday on it is not either.
        $this->restDay($this->a, '2026-11-13');
        $this->halfDay($this->a, '2026-11-13');

        $item = $this->assertAsBefore($this->a);
        $this->assertSame([self::WORKED => 220.00], $this->earnings($item));
        $this->assertSame(['2026-11-12' => 220.00], $this->detail($item));
        $this->assertEquals(440.00, (float) $item->final_pay);
    }

    /** @return array<string, array{0: ?int}> the payable minutes, null without an attendance row */
    public static function onARestDay(): array
    {
        return ['at home' => [null], 'a stray punch' => [0], 'half a day' => [240], 'a whole day' => [480]];
    }

    #[DataProvider('onARestDay')]
    #[TestDox('S-027.1.10 a regular holiday on a rest day pays 645.00 with or without attendance; the work on a rest day stays unpaid')]
    public function test_s_027_1_10_rest_day(?int $payable): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->restDay($this->hw, self::REGULAR);
        if ($payable !== null) {
            $this->storedDay($this->hw, self::REGULAR, ['08:00', null, null, '12:00'], $payable, 0, 0, $this->lateLunch);
        }

        $item = $this->item($this->hw);
        $this->assertEquals(0, (float) $item->base_pay);
        $this->assertSame([$payable === null ? self::NOT_WORKED : self::WORKED => 645.00], $this->earnings($item));
        $this->assertSame($payable === null ? [] : [self::REGULAR => 645.00], $this->detail($item));
        $this->assertEquals(645.00, (float) $item->final_pay);
    }

    #[TestDox('S-027.1.11 a whole SIL and a stray punch on a regular holiday pay as much as the SIL without the punch')]
    public function test_s_027_1_11_whole_sil(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->sil($this->hw, self::REGULAR);
        $atHome = (float) $this->item($this->hw)->final_pay;
        $this->strayPunch($this->hw, self::REGULAR);

        $item = $this->item($this->hw);
        $this->assertSame([self::WORKED => 645.00], $this->earnings($item));
        $this->assertEquals([1290.00, 1290.00], [$atHome, (float) $item->final_pay]);
    }

    #[TestDox('S-027.1.12 a half-day SIL on a regular holiday with half a day of work is out of scope: as before')]
    public function test_s_027_1_12_half_sil(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->sil($this->hw, self::REGULAR, 0.5);
        $this->halfDay($this->hw, self::REGULAR);

        $item = $this->assertAsBefore($this->hw);
        $this->assertSame([self::WORKED => 0.0], $this->earnings($item));
        $this->assertEquals(645.00, (float) $item->final_pay);
    }

    #[TestDox('S-027.2.1 the payslip detail holds the whole day for a regular holiday and adds up to its line; a special holiday keeps its detail')]
    public function test_s_027_2_1_detail(): void
    {
        $this->holiday('2026-11-18', 'regular');
        $this->holiday(self::REGULAR, 'regular');
        $this->holiday(self::SPECIAL, 'special');
        $this->holiday(self::ORDINARY, 'regular');
        $this->strayPunch($this->hw, '2026-11-18');
        $this->halfDay($this->hw, self::REGULAR);
        $this->halfDay($this->hw, self::SPECIAL);
        $this->punchedDay($this->hw, self::ORDINARY, self::FULL_DAY);

        $item = $this->item($this->hw);
        $detail = $this->detail($item);
        $this->assertSame([
            '2026-11-18' => 645.00, self::REGULAR => 645.00, self::SPECIAL => 322.50, self::ORDINARY => 645.00,
        ], $detail);
        $this->assertSame([self::WORKED => 1935.00, self::SPECIAL_PREMIUM => 96.75], $this->earnings($item));
        unset($detail[self::SPECIAL]);
        $this->assertSame($this->earnings($item)[self::WORKED], array_sum($detail));
        $hours = array_column($item->holiday_earnings_detail, 'hours_worked', 'date');
        $this->assertEquals(['2026-11-18' => 0, self::REGULAR => 4, self::SPECIAL => 4, self::ORDINARY => 8], $hours, 'the hours are still shown');
    }

    #[TestDox('S-027.2.2 the payslip says that regular holiday pay is a whole day and that the special premium follows the hours')]
    public function test_s_027_2_2_payslip_text(): void
    {
        $this->holiday(self::REGULAR, 'regular');
        $this->halfDay($this->hw, self::REGULAR);

        $page = $this->payslip($this->item($this->hw));
        $this->assertStringContainsString('Hours Worked Holiday Pay Nov 19 Made-up Holiday Regular 4h / 8h +₱645.00 Total Holiday Pay +₱645.00', $page);
        $this->assertStringContainsString('Regular holiday pay is a whole day\'s rate, however long the work was.', $page);
        $this->assertStringContainsString('The special holiday premium follows the hours worked.', $page);
        $this->assertDoesNotMatchRegularExpression('/pro-?rated/i', $page);
        $this->assertStringContainsString(self::WORKED . ' (1 day × ₱645.00) +₱645.00', $page);
        $this->assertStringContainsString('NET PAY ₱967.50', $page);
    }

    private function halfDay(Employee $employee, string $date): void
    {
        $this->storedDay($employee, $date, ['08:00', null, null, '12:00'], 240, 0, 240, $this->lateLunch);
    }

    private function strayPunch(Employee $employee, string $date): void
    {
        $this->storedDay($employee, $date, ['08:00', null, null, null], 0, 0, 0, $this->lateLunch);
    }

    /** Every value is the one of the calculation before 018 (there is no overtime in these cases). */
    private function assertAsBefore(Employee $employee): PayrollItem
    {
        $this->assertSame(json_encode($this->oldValues($employee)), json_encode($this->newValues($employee)));

        return $this->item($employee);
    }

    /** @return array<string, float> name => amount */
    private function earnings(PayrollItem $item): array
    {
        return array_map('floatval', array_column($item->earnings_breakdown, 'amount', 'name'));
    }

    /** @return array<string, float> date => amount in the payslip's holiday table */
    private function detail(PayrollItem $item): array
    {
        return array_map('floatval', array_column($item->holiday_earnings_detail, 'guaranteed', 'date'));
    }
}
