<?php

namespace Tests\Feature\ExcelCheck;

use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** S-023.3 and S-023.4: what must be checked by a person, and that nothing is changed. */
class NeedsCheckingTest extends ExcelCheckTestCase
{
    public function test_s_023_3_1_only_on_one_side(): void
    {
        $this->worker('Lito Ramos');
        $this->worker('Omar Dizon');
        $this->computeRun();
        $html = $this->upload((new PayrollXlsx())->person('Ramos, Lito')->person('Velasco, Pia'))->getContent();

        $this->assertStringContainsString('2 people are not the same 1 only in the Excel or only on the site, 1 name to pick.', $this->text($html));
        $needs = $this->part($html, 'needs-checking');
        $this->assertStringContainsString('Omar Dizon is on the site but not in the Excel. Site ₱5,720.00.', $needs);
        $this->assertStringContainsString('Velasco, Pia', $this->part($html, 'who-is-this'));
    }

    public function test_s_023_3_1_why_someone_is_not_in_the_run(): void
    {
        $this->worker('Lito Ramos');
        $this->computeRun();
        $this->worker('Pia Velasco');
        $needs = $this->part($this->upload((new PayrollXlsx())->person('Ramos, Lito')->person('Velasco, Pia'))->getContent(), 'needs-checking');

        $this->assertStringContainsString('Pia Velasco is in the Excel but not in this payroll run. Excel ₱5,720.00. The site has pay for this employee after a recompute.', $needs);
    }

    public function test_s_023_3_2_hr_picks_who_it_is(): void
    {
        $maria = $this->worker('Maria Cruz');
        $this->worker('Marites Cruz');
        $this->computeRun();
        $response = $this->upload((new PayrollXlsx())->person('Cruz, Ma. Teresa')->person('Cruz, Marites', ['tab' => 'Cruz M']));
        $who = $this->part($response->getContent(), 'who-is-this');
        $this->assertStringContainsString('Cruz, Ma. Teresa', $who);
        $this->assertStringContainsString('Maria Cruz', $who);
        $this->assertStringNotContainsString('Marites Cruz', $who);
        $this->assertSame(1, preg_match('/name="who\[(\w+)\]"/', $response->getContent(), $m));

        $before = $this->wholeDatabase();
        $again = $this->again($this->readBack($response), ['who' => [$m[1] => $maria->id]])->assertStatus(200);
        $this->assertStringContainsString('Everything is the same', $this->text($again->getContent()));
        $this->assertEquals($before, $this->wholeDatabase());

        // The pick stays for "Check again", and "not on the site" is an answer too.
        $third = $this->again($this->readBack($again), ['who' => [$m[1] => $maria->id]]);
        $this->assertStringContainsString('Everything is the same', $this->text($third->getContent()));
        $none = $this->again($this->readBack($again), ['who' => [$m[1] => '0']])->getContent();
        $this->assertStringContainsString('Cruz, Ma. Teresa is in the Excel but not on the site. Excel ₱5,720.00.', $this->part($none, 'needs-checking'));
        // An employee that does not exist, or is taken, is asked again.
        $this->assertStringContainsString('who-is-this', $this->again($this->readBack($again), ['who' => [$m[1] => '999999']])->getContent());
    }

    public function test_s_023_3_2_one_name_that_fits_two_people(): void
    {
        $this->worker('Maria Cruz');
        $this->worker('Maria Cruz');
        $this->computeRun();
        $who = $this->part($this->upload((new PayrollXlsx())->person('Cruz, Maria L.'))->getContent(), 'who-is-this');
        $this->assertStringContainsString('fits more than one person', $who);
    }

    public function test_s_023_3_3_paid_while_inactive(): void
    {
        $lito = $this->worker('Lito Ramos');
        $this->computeRun();
        DB::table('employees')->where('id', $lito->id)->update(['status' => 'inactive']);
        $needs = $this->part($this->upload((new PayrollXlsx())->person('Ramos, Lito'))->getContent(), 'needs-checking');

        $this->assertStringContainsString('Lito Ramos is inactive on the site but is paid in this payroll.', $needs);
    }

    public function test_s_023_3_4_sums_in_the_excel(): void
    {
        foreach (['Lito Ramos', 'Nena Santos', 'Omar Dizon', 'Pia Velasco'] as $name) {
            $this->worker($name);
        }
        $this->computeRun();
        $file = (new PayrollXlsx())->person('Ramos, Lito', ['deductions' => ['other' => 100.0], 'summary' => 5720.0])->person('Santos, Nena')
            ->person('Dizon, Omar', ['special_ot' => 2])->person('Velasco, Pia', ['left_out' => true])
            ->replace('Santos', 'E26', ['f' => 'SUM(F17:F22)', 'v' => 5000.0]);
        $needs = $this->part($this->upload($file)->getContent(), 'needs-checking');

        $this->assertStringContainsString('SUMMARY says ₱5,720.00 for Lito Ramos, but the payslip tab says ₱5,620.00.', $needs);
        $this->assertStringContainsString('In the tab "Santos", Gross Income is ₱5,000.00 but its lines add up to ₱5,720.00.', $needs);
        $this->assertStringContainsString('In the tab "Dizon", Special Holiday O.T. has 2 hours but pays ₱0.00.', $needs);
        // Two people of the group have that amount, so the page names both, not one of them.
        $this->assertStringContainsString('A TOTAL in SUMMARY leaves out one person paid ₱5,720.00: Omar Dizon or Pia Velasco.', $needs);
    }

    public function test_s_023_3_4_a_total_that_leaves_one_person_out(): void
    {
        $this->worker('Lito Ramos');
        $this->worker('Pia Velasco', [], 460.0);
        $this->computeRun();
        $file = (new PayrollXlsx())->person('Ramos, Lito')->person('Velasco, Pia', ['rate' => 460.0, 'left_out' => true]);

        $this->assertStringContainsString('A TOTAL in SUMMARY leaves out Pia Velasco.', $this->part($this->upload($file)->getContent(), 'needs-checking'));
    }

    /** One person's first name is spelled in another way in SUMMARY and ATTENDANCE than on the payslip tab. */
    public function test_s_023_3_4_another_spelling_inside_the_excel(): void
    {
        $jon = $this->worker('Jon Ramos', ['2026-11-13' => null]);
        $this->computeRun();
        $file = (new PayrollXlsx())->person('Ramos, Jon Marco', ['attendance' => $this->sheetDays()])->replace('SUMMARY', 'B2', 'Jon Marko');
        foreach (range(2, 16) as $row) {
            $file->replace('ATTENDANCE', "B{$row}", 'Jon Marko');
        }
        $html = $this->upload($file)->getContent();

        $this->assertStringNotContainsString('SUMMARY', $this->text($html));
        $this->assertStringContainsString('Nov 13: the Excel has work', $this->card($html, $jon));
    }

    public function test_s_023_3_4_a_number_that_is_not_saved_or_an_error(): void
    {
        $this->worker('Lito Ramos');
        $this->worker('Nena Santos');
        $this->computeRun();
        $file = (new PayrollXlsx())->person('Ramos, Lito')->person('Santos, Nena')->replace('Santos', 'E27', ['f' => 'E26-I26', 'v' => null]);
        $html = $this->upload($file)->getContent();

        $this->assertStringContainsString('The cell E27 in the tab "Santos" (Net Pay) has no saved number. Open the Excel, press Save, and upload it again.', $this->part($html, 'needs-checking'));
        $this->assertStringNotContainsString('Everything is the same', $this->text($html));
    }

    public function test_s_023_3_5_waiting_for_approval(): void
    {
        $lito = $this->worker('Lito Ramos');
        $this->computeRun();
        $this->ask($lito, '2026-11-13', 'time_out', '17:00:00');
        $this->ask($lito, '2026-11-13', 'lunch_in', '15:00:00');
        $this->ask($lito, '2026-11-30', 'time_out', '17:00:00');
        $html = $this->upload((new PayrollXlsx())->person('Ramos, Lito'))->getContent();

        $this->assertStringContainsString('Everyone has the same net pay', $this->text($html));
        $needs = $this->part($html, 'needs-checking');
        $this->assertStringContainsString('Lito Ramos: 1 day is waiting for approval: Nov 13 (Time Out, Lunch In).', $needs);
        $this->assertStringNotContainsString('Nov 30', $needs);
    }

    public function test_s_023_3_6_same_net_pay_with_other_lines(): void
    {
        $lito = $this->worker('Lito Ramos');
        $this->benefit($lito, 'SSS Premium', 500);
        $this->computeRun();
        $needs = $this->part($this->upload((new PayrollXlsx())->person('Ramos, Lito', ['deductions' => ['philhealth' => 500.0]]))->getContent(), 'needs-checking');

        $this->assertStringContainsString('Lito Ramos has the same net pay, but these lines are not the same: SSS Premium, PhilHealth Premium.', $needs);
    }

    public function test_s_023_4_1_nothing_is_changed_or_kept(): void
    {
        $this->worker('Lito Ramos', ['2026-11-13' => null]);
        $this->computeRun();
        $before = $this->wholeDatabase();
        $files = fn () => [glob(storage_path('app/*')), glob(storage_path('framework/cache/*')), glob(sys_get_temp_dir() . '/php*')];
        $filesBefore = $files();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $response = $this->upload((new PayrollXlsx())->person('Ramos, Lito')->person('Velasco, Pia'));
        $this->again($this->readBack($response))->assertStatus(200);
        $this->assertNotEmpty($queries);
        $this->assertSame([], $this->writes($queries));
        $this->assertEquals($before, $this->wholeDatabase());
        $this->assertSame($filesBefore, $files());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_s_023_4_2_what_was_read_cannot_be_changed_or_borrowed(): void
    {
        $this->worker('Lito Ramos');
        $this->computeRun();
        $read = $this->readBack($this->upload((new PayrollXlsx())->person('Ramos, Lito')));

        foreach ([substr($read, 0, -6) . 'AAAAA=', 'nonsense', Crypt::encryptString('{"people":[]}'), Crypt::encryptString('x')] as $bad) {
            $this->assertSame('Please upload the Excel again.', $this->refusal($this->again($bad)));
        }
        $this->permission('hr_staff', 'payroll_excel_check', true);
        $this->assertSame('Please upload the Excel again.', $this->refusal($this->again($read, [], $this->h)));

        Carbon::setTestNow('2026-11-27 22:30:00');
        $this->assertSame('Please upload the Excel again.', $this->refusal($this->again($read)));
    }
}
