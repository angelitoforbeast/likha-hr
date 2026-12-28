<?php

namespace Tests\Feature\ExcelCheck;

use Illuminate\Support\Facades\DB;

/** S-023.2: the answer, the lines behind a difference, and their reasons. */
class AnswerTest extends ExcelCheckTestCase
{
    public function test_s_023_2_1_everything_is_the_same(): void
    {
        $this->worker('Lito Ramos');
        $this->worker('Nena Santos');
        $this->computeRun();
        $html = $this->upload((new PayrollXlsx())->person('Ramos, Lito B.')->person('Santos, Nena Cruz'))->assertStatus(200)->getContent();
        $text = $this->text($html);

        $this->assertStringContainsString('Everything is the same', $text);
        $this->assertStringContainsString('In the Excel ₱11,440.00', $text);
        $this->assertStringContainsString('On the site ₱11,440.00', $text);
        $this->assertStringContainsString('Difference ₱0.00', $text);
        $same = $this->part($html, 'same');
        $this->assertStringContainsString('2 people are the same', $same);
        $this->assertStringContainsString('Lito Ramos', $same);
        $this->assertStringNotContainsString('Needs checking', $text);
        $this->assertStringContainsString('Tabs not read: Payslip', $text);
    }

    public function test_s_023_2_2_one_person_differs(): void
    {
        $this->worker('Lito Ramos');
        $nena = $this->worker('Nena Santos', ['2026-11-13' => null]);
        $this->computeRun();
        $file = (new PayrollXlsx())->person('Ramos, Lito B.')
            ->person('Santos, Nena', ['attendance' => $this->sheetDays(['2026-11-13' => [['8:00', '14:00', '15:00', '17:00'], null]])]);
        $html = $this->upload($file)->assertStatus(200)->getContent();
        $text = $this->text($html);

        $this->assertStringContainsString('1 person is not the same', $text);
        $this->assertStringContainsString('Difference ₱440.00 The Excel is higher', $text);
        $card = $this->card($html, $nena);
        foreach (['Nena Santos', 'Excel ₱5,720.00', 'Site ₱5,280.00', 'Absences', '1 day', 'Nov 13: the Excel has work (8:00 AM to 5:00 PM), the site has no attendance.'] as $expected) {
            $this->assertStringContainsString($expected, $card);
        }
        $this->assertStringNotContainsString('Overtime', $card);
        $this->assertStringContainsString("/attendance-calendar?date_from=2026-11-13&amp;date_to=2026-11-13&amp;filter_type=employee&amp;employee_id={$nena->id}", $html);
        $this->assertStringContainsString('1 person is the same', $this->part($html, 'same'));
    }

    public function test_s_023_2_3_half_days_counted_in_two_ways(): void
    {
        $this->worker('Lito Ramos', ['2026-11-12' => 240, '2026-11-19' => 240]);
        $this->computeRun();

        $this->assertStringContainsString('Everything is the same', $this->answer((new PayrollXlsx())->person('Ramos, Lito', ['absences' => 1])));
    }

    public function test_s_023_2_4_rounding(): void
    {
        $this->worker('Lito Ramos', ['2026-11-12' => 473]);
        $this->computeRun();
        $file = (new PayrollXlsx())->person('Ramos, Lito', ['late' => 7.5]);
        $html = $this->upload($file)->assertStatus(200)->getContent();

        $this->assertStringContainsString('Everything is the same, except rounding', $this->text($html));
        $rounding = $this->part($html, 'rounding');
        $this->assertStringContainsString('less than ₱1.00', $rounding);
        $this->assertStringContainsString('Lito Ramos', $rounding);
        $this->assertStringContainsString('₱0.45', $rounding);
    }

    public function test_s_023_2_4_one_peso_is_a_difference(): void
    {
        $this->worker('Lito Ramos');
        $this->computeRun();
        $this->assertStringContainsString('1 person is not the same', $this->answer((new PayrollXlsx())->person('Ramos, Lito', ['deductions' => ['other' => 1.0]])));
    }

    public function test_s_023_2_5_overtime_waiting_for_approval(): void
    {
        $lito = $this->worker('Lito Ramos');
        $this->computeRun();
        $this->ask($lito, '2026-11-12', 'approved_overtime_minutes', '60');
        $html = $this->upload((new PayrollXlsx())->person('Ramos, Lito', ['ot' => 1]))->getContent();
        $card = $this->card($html, $lito);

        $this->assertStringContainsString('Overtime', $card);
        $this->assertStringContainsString('1 hour', $card);
        $this->assertStringContainsString('Overtime on Nov 12 (60 min) is waiting for approval.', $card);
        $this->assertStringContainsString("/approvals?employee_id={$lito->id}&amp;date_from=2026-11-12&amp;date_to=2026-11-12", $html);
    }

    public function test_s_023_2_5_allowance_and_adjustments(): void
    {
        $lito = $this->worker('Lito Ramos');
        $nena = $this->worker('Nena Santos');
        $omar = $this->worker('Omar Dizon');
        $this->adjustment($nena, 650, 'Transpo Allowance');
        $this->adjustment($omar, -1000, 'House Rent');
        $this->computeRun();
        $transpo = ['allowance' => ['Transpo. Allowance', 13, 50]];
        $html = $this->upload((new PayrollXlsx())->person('Ramos, Lito', $transpo)->person('Santos, Nena', $transpo)
            ->person('Dizon, Omar', ['deductions' => ['other' => 1000.0]]))->getContent();

        $this->assertStringContainsString('1 person is not the same', $this->text($html));
        $card = $this->card($html, $lito);
        $this->assertStringContainsString('Transportation allowance', $card);
        $this->assertStringContainsString('The Excel has it, the site has none. On the site it is added by hand as an adjustment.', $card);
        $this->assertStringContainsString("/payroll/{$this->nov->id}#item-row-{$this->itemOf($lito)->id}", $html);
        $this->assertStringContainsString('2 people are the same', $this->part($html, 'same'));
    }

    public function test_s_023_2_5_a_request_waits_on_the_day(): void
    {
        $lito = $this->worker('Lito Ramos', ['2026-11-13' => 0]);
        $this->computeRun();
        $this->ask($lito, '2026-11-13', 'time_out', '17:00:00');
        $card = $this->card($this->upload((new PayrollXlsx())->person('Ramos, Lito', ['attendance' => $this->sheetDays()]))->getContent(), $lito);

        $this->assertStringContainsString('Nov 13: the Excel has work (8:00 AM to 5:00 PM), the site has a missing punch. A change for this day is waiting for approval.', $card);
    }

    public function test_s_023_2_5_late_minutes_of_a_day(): void
    {
        $lito = $this->worker('Lito Ramos', ['2026-11-12' => 420]);
        $this->computeRun();
        $file = (new PayrollXlsx())->person('Ramos, Lito', ['late' => 13, 'attendance' => $this->sheetDays(['2026-11-12' => [['8:13', '14:00', '15:00', '17:00'], '13 mins late']])]);
        $card = $this->card($this->upload($file)->getContent(), $lito);

        $this->assertStringContainsString('Late or undertime', $card);
        $this->assertStringContainsString('Nov 12: 13 min in the Excel, 60 min on the site.', $card);
    }

    public function test_s_023_2_5_holiday_without_employment_status(): void
    {
        $lito = $this->worker('Lito Ramos');
        $this->holiday('2026-11-20', 'special');
        $this->holidayEligible($lito, false);
        $this->computeRun();
        DB::table('employee_status_history')->where('employee_id', $lito->id)->delete();
        $html = $this->upload((new PayrollXlsx())->person('Ramos, Lito', ['special' => 1]))->getContent();
        $card = $this->card($html, $lito);

        $this->assertStringContainsString('Special holiday', $card);
        $this->assertStringContainsString('Nov 20 is a holiday, but the employee has no employment status on that day.', $card);
        $this->assertStringContainsString("/employees/{$lito->id}/edit#employment-status", $html);
    }

    public function test_s_023_2_5_holiday_not_for_this_status_or_not_on_the_site(): void
    {
        $lito = $this->worker('Lito Ramos');
        $this->computeRun();
        $file = (new PayrollXlsx())->person('Ramos, Lito', ['special' => 1]);
        $this->assertStringContainsString('The Holiday Calendar has no special holiday in this cutoff.', $this->card($this->upload($file)->getContent(), $lito));

        $this->holiday('2026-11-20', 'special');
        $this->holidayEligible($lito, false);
        $this->computeRun();
        $this->assertStringContainsString('has no holiday pay', $this->card($this->upload($file)->getContent(), $lito));
    }

    /** Spec 024 writes "no_status" rows; they are put in by hand here, so 023 does not need it. */
    public function test_s_023_2_5_days_without_an_employment_status(): void
    {
        $lito = $this->worker('Lito Ramos');
        $this->computeRun();
        $item = $this->itemOf($lito);
        $rows = $item->daily_breakdown;
        foreach ($rows as $i => $row) {
            if (in_array($row['date'], ['2026-11-12', '2026-11-13'], true)) {
                $rows[$i] = ['type' => 'no_status', 'amount' => 0, 'work_mins' => 0, 'warnings' => ['Days without an employment status are not paid. Set the status.']] + $row;
            }
        }
        $item->update(['daily_breakdown' => $rows, 'base_pay' => 4840, 'gross_pay' => 4840, 'final_pay' => 4840]);
        $file = (new PayrollXlsx())->person('Ramos, Lito', ['attendance' => $this->sheetDays()]);
        $html = $this->upload($file)->getContent();
        $card = $this->card($html, $lito);
        $this->assertSame(1, substr_count($card, 'no employment status on Nov 12, Nov 13, so the site does not pay those days. Set the status, then recompute the run.'));
        $this->assertStringNotContainsString('Days without an employment status', $card);
        $this->assertStringContainsString("/employees/{$lito->id}/edit#employment-status", $html);

        $rows = array_map(fn ($row) => ['type' => 'no_status', 'amount' => 0, 'work_mins' => 0] + $row, $rows);
        $item->update(['daily_breakdown' => $rows, 'base_pay' => 0, 'gross_pay' => 0, 'final_pay' => 0]);
        $file = (new PayrollXlsx())->person('Ramos, Lito', ['deductions' => ['other' => 100.0]]);
        $card = $this->card($this->upload($file)->getContent(), $lito);
        $this->assertStringContainsString('no employment status in this cutoff, so the site pays nothing.', $card);
        $this->assertStringContainsString('Nothing is paid or deducted on the site until the employment status is set.', $card);
        $this->assertStringNotContainsString('added by hand', $card);
    }

    public function test_s_023_2_5_deduction_on_one_side(): void
    {
        $lito = $this->worker('Lito Ramos');
        $nena = $this->worker('Nena Santos');
        $this->benefit($nena, 'PhilHealth Premium', 250);
        $this->computeRun();
        $html = $this->upload((new PayrollXlsx())->person('Ramos, Lito', ['deductions' => ['sss' => 500.0]])->person('Santos, Nena'))->getContent();

        $card = $this->card($html, $lito);
        $this->assertStringContainsString('SSS Premium', $card);
        $this->assertStringContainsString('The Excel deducts it, the site does not. Check Benefits & Deductions on the employee page.', $card);
        $card = $this->card($html, $nena);
        $this->assertStringContainsString('PhilHealth Premium', $card);
        $this->assertStringContainsString('The site deducts it, the Excel does not.', $card);
        $this->assertStringContainsString("/employees/{$lito->id}/edit#benefits", $html);
    }

    public function test_s_023_2_5_another_rate(): void
    {
        $lito = $this->worker('Lito Ramos');
        $this->computeRun();
        $this->insert('employee_rates', ['employee_id' => $lito->id, 'daily_rate' => 460, 'effective_date' => '2026-11-11', 'status' => 'pending']);
        $card = $this->card($this->upload((new PayrollXlsx())->person('Ramos, Lito', ['rate' => 460.0]))->getContent(), $lito);

        $this->assertStringContainsString('Daily rate', $card);
        $this->assertStringContainsString('₱460.00', $card);
        $this->assertStringContainsString('A new rate from Nov 11, 2026 is waiting for approval.', $card);
        $this->assertStringContainsString('The days are the same. Only the daily rate makes it different.', $card);
    }

    public function test_s_023_2_5_only_the_rate_with_half_days_counted_in_two_ways(): void
    {
        $lito = $this->worker('Lito Ramos', ['2026-11-12' => 240, '2026-11-19' => 240]);
        $this->computeRun();
        $card = $this->card($this->upload((new PayrollXlsx())->person('Ramos, Lito', ['rate' => 460.0, 'absences' => 1, 'ot' => 0]))->getContent(), $lito);

        // 12 paid days on both sides at another rate: one line, not three.
        $this->assertStringContainsString('Difference ₱240.00', $card);
        $this->assertStringContainsString('The days are the same. Only the daily rate makes it different.', $card);
        foreach (['Absences', 'Late or undertime', 'Compare the days'] as $noise) {
            $this->assertStringNotContainsString($noise, $card);
        }
    }

    /** An amount typed without its hours is not explained by the rate. */
    public function test_s_023_2_5_overtime_typed_without_hours(): void
    {
        $lito = $this->worker('Lito Ramos');
        $this->computeRun();
        $file = (new PayrollXlsx())->person('Ramos, Lito')->replace('Ramos', 'F18', 100.0)->replace('Ramos', 'E26', 5820.0)->replace('Ramos', 'E27', 5820.0);
        $card = $this->card($this->upload($file)->getContent(), $lito);

        $this->assertStringContainsString('Overtime', $card);
        $this->assertStringNotContainsString('daily rate', $card);
    }

    public function test_s_023_2_6_two_tabs_of_one_person(): void
    {
        $lito = $this->worker('Lito Ramos');
        DB::table('employee_rates')->where('employee_id', $lito->id)->update(['effective_until' => '2026-11-17']);
        $this->rate($lito, 460, '2026-11-18');
        $this->computeRun();
        // Nov 11-17 is 6 days at 440, Nov 18-25 is 7 days at 460.
        $file = (new PayrollXlsx())->person('Ramos, Lito B.', ['days' => 6])
            ->person('Ramos, Lito B.', ['days' => 7, 'rate' => 460.0, 'tab' => 'Ramos (2)', 'in_summary' => false]);
        $html = $this->upload($file)->getContent();
        $text = $this->text($html);

        $this->assertStringContainsString('Everyone has the same net pay', $text);
        $this->assertStringContainsString('In the Excel ₱5,860.00', $text);
        $this->assertStringContainsString('Lito Ramos has 2 payslip tabs ("Ramos" and "Ramos (2)"), added together here. The SUMMARY tab has only one of them.', $this->part($html, 'needs-checking'));
    }

    public function test_s_023_2_7_the_site_has_newer_data(): void
    {
        $lito = $this->worker('Lito Ramos', ['2026-11-13' => 0]);
        $this->computeRun();
        DB::table('attendance_days')->where('employee_id', $lito->id)->whereDate('work_date', '2026-11-13')->update(['payable_work_minutes' => 480, 'time_out' => '2026-11-13 17:00:00']);
        $file = (new PayrollXlsx())->person('Ramos, Lito');
        $html = $this->upload($file)->getContent();

        $this->assertStringContainsString('The site changed after this run was computed', $this->text($html));
        $this->assertStringContainsString('After a recompute the net pay is ₱5,720.00, the same as the Excel.', $this->card($html, $lito));

        $this->nov->update(['status' => 'final']);
        $this->assertStringNotContainsString('recompute', $this->card($this->upload($file)->getContent(), $lito));
    }
}
