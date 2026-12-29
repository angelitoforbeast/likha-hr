<?php

namespace Tests\Feature\ExcelCheck;

use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** S-023.5: HR creates a run and checks its Excel, and never gets an amount of the site. */
class HrAccessTest extends ExcelCheckTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // As on the live site: only the CEO opens the payroll itself.
        $this->permission('admin', 'nav_payroll', false);
        $this->permission('hr_staff', 'nav_payroll', false);
    }

    public function test_s_023_5_1_menu_list_and_create(): void
    {
        $this->worker('Lito Ramos');
        foreach ([$this->h, $this->m] as $user) {
            PayrollRun::where('cutoff_start', 'like', '2026-11%')->delete();
            $html = $this->actingAs($user)->get('/dashboard')->assertStatus(200)->getContent();
            $this->assertStringContainsString('href="' . url('/payroll') . '"', $html);

            $this->get('/payroll/create')->assertStatus(200);
            $response = $this->post('/payroll', ['cutoff_start' => '2026-11-11', 'cutoff_end' => '2026-11-25']);
            $run = PayrollRun::latest('id')->first();
            $response->assertRedirect("/payroll/{$run->id}/check-excel");
            $this->assertSame(['draft', $user->id], [$run->status, (int) $run->created_by]);

            $list = $this->get('/payroll')->assertStatus(200)->getContent();
            $this->assertStringContainsString('Check with Excel', $list);
            $this->assertStringContainsString('DRAFT', $list);
            $this->assertStringNotContainsString("/payroll/{$run->id}\"", $list);
            $this->assertNoSiteAmount($list);
        }

        // The same items as a run the CEO creates.
        $this->actingAs($this->c)->post('/payroll', ['cutoff_start' => '2026-11-11', 'cutoff_end' => '2026-11-25', 'another' => '1']);
        $values = fn (int $id) => PayrollItem::where('payroll_run_id', $id)->get()->map(fn ($item) => collect($item->getAttributes())->except(['id', 'payroll_run_id', 'created_at', 'updated_at'])->all())->all();
        $this->assertNotEmpty($values($run->id));
        $this->assertSame($values($run->id), $values(PayrollRun::latest('id')->value('id')));
    }

    public function test_s_023_5_2_every_other_address_is_refused(): void
    {
        $lito = $this->worker('Lito Ramos');
        $this->computeRun();
        $item = $this->itemOf($lito);
        $before = $this->wholeDatabase();
        $run = "/payroll/{$this->nov->id}";

        foreach ([$this->h, $this->m] as $user) {
            foreach ([
                ['GET', $run], ['GET', "{$run}/payslip/{$item->id}"], ['GET', "{$run}/export-csv"], ['GET', "{$run}/export-pdf"],
                ['POST', "{$run}/adjustment", ['payroll_item_id' => $item->id, 'lines' => [['name' => 'Bonus', 'amount' => '1']]]],
                ['POST', "{$run}/recompute"], ['POST', "{$run}/finalize"], ['DELETE', $run],
            ] as $request) {
                [$method, $address, $data] = $request + [2 => []];
                foreach ([[], ['Accept' => 'application/json']] as $headers) {
                    $response = $this->actingAs($user)->withHeaders($headers)->call($method, $address, $data, [], [], $this->transformHeadersToServerVars($headers));
                    $response->assertStatus(403);
                    $this->assertNoSiteAmount($response->getContent());
                }
            }
        }
        $this->assertEquals($before, $this->wholeDatabase());
    }

    public function test_s_023_5_3_no_amount_of_the_site_in_the_check(): void
    {
        // Every kind of difference at once, each with an amount that is nowhere in the Excel.
        $lito = $this->worker('Lito Ramos', ['2026-11-12' => 443, '2026-11-13' => null], 437.0);
        $this->worker('Omar Dizon', [], 451.0);
        $nena = $this->worker('Nena Santos', [], 440.0);
        $this->holiday('2026-11-20', 'special');
        $this->holidayEligible($lito, true);
        $this->approveOvertime($lito, '2026-11-19', 90);
        $this->benefit($lito, 'SSS Premium', 317);
        $this->benefit($lito, 'Rice Allowance', 23);
        $this->adjustment($lito, 731, 'Transpo Allowance (+731) secret-line');
        $this->adjustment($lito, -219, 'House Rent');
        $this->computeRun();
        DB::table('attendance_days')->where('employee_id', $nena->id)->whereDate('work_date', '2026-11-12')->update(['payable_work_minutes' => 100]);
        $file = (new PayrollXlsx())->person('Ramos, Lito', ['rate' => 460.0, 'days' => 12, 'late' => 5, 'ot' => 3, 'allowance' => ['Transpo. Allowance', 3, 50], 'deductions' => ['philhealth' => 111.0]])
            ->person('Santos, Nena')->person('Velasco, Pia');

        foreach ([$this->h, $this->m] as $user) {
            $response = $this->upload($file, $user)->assertStatus(200);
            $this->assertNoSiteAmount($response->getContent());
            $again = $this->again($this->readBack($response), [], $user)->assertStatus(200);
            $this->assertNoSiteAmount($again->getContent());
            $text = $this->text($again->getContent());
            $this->assertStringNotContainsString('secret-line', $text);
            $this->assertStringNotContainsString('higher', $text);
            $this->assertStringNotContainsString('pays more', $text);
            $this->assertStringNotContainsString('Difference ₱', $text);
            $this->assertStringNotContainsString("/payroll/{$this->nov->id}\"", $again->getContent());
            $this->assertStringNotContainsString("/payroll/{$this->nov->id}#", $again->getContent());
        }
    }

    public function test_s_023_5_4_what_hr_sees(): void
    {
        $lito = $this->worker('Lito Ramos', ['2026-11-13' => null]);
        $this->worker('Nena Santos');
        $this->computeRun();
        $file = (new PayrollXlsx())->person('Ramos, Lito', ['attendance' => $this->sheetDays()])->person('Santos, Nena');
        $html = $this->upload($file, $this->h)->assertStatus(200)->getContent();
        $text = $this->text($html);

        $this->assertStringContainsString('1 person is not the same', $text);
        $this->assertStringContainsString('In the Excel ₱11,440.00', $text);
        $card = $this->card($html, $lito);
        foreach (['Lito Ramos', 'Excel ₱5,720.00', 'Absences', '1 day', 'Nov 13: the Excel has work (8:00 AM to 5:00 PM), the site has no attendance.'] as $expected) {
            $this->assertStringContainsString($expected, $card);
        }
        $this->assertStringContainsString('/attendance-calendar?date_from=2026-11-13', $html);
        $this->assertStringContainsString('1 person is the same', $this->part($html, 'same'));
        $this->assertStringNotContainsString('/approvals', $html);
    }

    public function test_s_023_5_5_each_permission_alone(): void
    {
        $this->permission('hr_staff', 'payroll_adjustments', false); // spec 025, opens the list too
        $this->permission('hr_staff', 'payroll_excel_check', false);
        $list = $this->actingAs($this->h)->get('/payroll')->assertStatus(200)->getContent();
        $this->assertStringNotContainsString('Check with Excel', $list);
        $this->assertStringContainsString('/payroll/create', $list);
        $this->get("/payroll/{$this->nov->id}/check-excel")->assertStatus(403);
        $this->post("/payroll/{$this->nov->id}/check-excel")->assertStatus(403);
        // Without the check, the created run leads to the list.
        $this->post('/payroll', ['cutoff_start' => '2026-08-11', 'cutoff_end' => '2026-08-25'])->assertRedirect('/payroll');

        $this->permission('hr_staff', 'payroll_excel_check', true);
        $this->permission('hr_staff', 'payroll_create', false);
        $list = $this->get('/payroll')->assertStatus(200)->getContent();
        $this->assertStringContainsString('Check with Excel', $list);
        $this->assertStringNotContainsString('/payroll/create', $list);
        $this->get('/payroll/create')->assertStatus(403);
        $this->post('/payroll', ['cutoff_start' => '2026-07-11', 'cutoff_end' => '2026-07-25'])->assertStatus(403);

        $this->permission('hr_staff', 'payroll_excel_check', false);
        $this->get('/payroll')->assertStatus(403);
        $this->assertStringNotContainsString('href="' . url('/payroll') . '"', $this->get('/employees')->getContent());

        // The CEO is never locked out, and a guest gets the login page.
        $this->permission('ceo', 'payroll_excel_check', false);
        $this->actingAs($this->c)->get("/payroll/{$this->nov->id}/check-excel")->assertStatus(200);
        auth()->logout();
        $this->get("/payroll/{$this->nov->id}/check-excel")->assertRedirect('/login');
    }

    public function test_s_023_5_6_a_draft_for_the_cutoff_exists(): void
    {
        foreach ([$this->h, $this->c] as $user) {
            $count = PayrollRun::count();
            $dates = ['cutoff_start' => '2026-11-11', 'cutoff_end' => '2026-11-25'];
            $this->actingAs($user)->from('/payroll/create')->post('/payroll', $dates)->assertRedirect('/payroll/create');
            $this->assertSame($count, PayrollRun::count());
            $html = $this->get('/payroll/create')->getContent();
            $this->assertStringContainsString('There is already a draft for Nov 11, 2026 to Nov 25, 2026', $this->text($html));
            $this->assertStringContainsString("/payroll/{$this->nov->id}/check-excel\"", $html);
            $this->assertStringContainsString('Create another one anyway', $html);

            $this->post('/payroll', $dates + ['another' => '1'])->assertRedirect();
            $this->assertSame($count + 1, PayrollRun::count());
            PayrollRun::latest('id')->first()->delete();
        }

        // A final run of the cutoff does not ask, as today.
        $this->nov->update(['status' => 'final']);
        $count = PayrollRun::count();
        $this->post('/payroll', ['cutoff_start' => '2026-11-11', 'cutoff_end' => '2026-11-25']);
        $this->assertSame($count + 1, PayrollRun::count());
    }

    public function test_s_023_5_7_the_six_rows(): void
    {
        $rows = fn () => DB::table('feature_permissions')->whereIn('feature_key', ['payroll_create', 'payroll_excel_check'])->orderBy('id')->get();
        $this->assertCount(6, $rows());
        $this->assertSame(['navigation'], $rows()->pluck('category')->unique()->all());
        $this->assertSame([1], $rows()->pluck('can_view')->map(fn ($v) => (int) $v)->unique()->all());

        $migration = require database_path('migrations/2026_12_29_000001_add_payroll_create_and_check_permissions.php');
        $this->permission('hr_staff', 'payroll_create', false);
        $migration->up();
        $this->assertCount(6, $rows());
        $this->assertSame(0, (int) $rows()->where('role', 'hr_staff')->where('feature_key', 'payroll_create')->first()->can_view);
        $others = DB::table('feature_permissions')->count() - 6;
        $migration->down();
        $this->assertCount(0, $rows());
        $this->assertSame($others, DB::table('feature_permissions')->count());
    }

    /**
     * No stored amount of any item, line, rate, benefit or adjustment is in the answer, in any
     * way it could be written, unless it is an amount the Excel itself has.
     */
    private function assertNoSiteAmount(string $answer, array $inTheExcel = ['440.00', '5720.00']): void
    {
        $amounts = [];
        $add = function ($value) use (&$amounts) {
            if (is_numeric($value) && abs((float) $value) >= 20) {
                $amounts[] = abs((float) $value);
            }
        };
        foreach (PayrollItem::all() as $item) {
            foreach (['daily_rate', 'base_pay', 'late_deduction', 'early_deduction', 'absence_deduction', 'ot_pay', 'total_earnings', 'total_deductions', 'gross_pay', 'adjustments', 'final_pay'] as $field) {
                $add($item->{$field});
            }
            foreach (['earnings_breakdown', 'deductions_breakdown', 'adjustment_lines', 'daily_breakdown'] as $list) {
                foreach ($item->{$list} ?? [] as $row) {
                    array_map($add, array_intersect_key($row, array_flip(['amount', 'rate', 'ot_amount', 'ot_rate'])));
                }
            }
        }
        $add(PayrollItem::sum('final_pay'));
        // The page's own numbers (sizes, addresses) are not amounts; what a browser shows and carries is.
        $shown = $this->text(preg_replace('/name="read" value="[^"]+"/', '', $answer)) . ' ' . $this->attributesOf($answer);
        foreach (array_unique($amounts, SORT_NUMERIC) as $amount) {
            if (in_array(number_format($amount, 2, '.', ''), $inTheExcel, true)) {
                continue;
            }
            foreach ([number_format($amount, 2), number_format($amount, 2, '.', '')] as $written) {
                $this->assertStringNotContainsString($written, $shown);
            }
            if (floor($amount) === $amount && $amount >= 200) {
                $this->assertDoesNotMatchRegularExpression('/(?<![\d.,])' . (int) $amount . '(?![\d.,])/', $shown);
            }
        }
    }

    private function attributesOf(string $html): string
    {
        preg_match_all('/\b(?:title|value|data-[\w-]+|aria-label|content)="([^"]*)"/', preg_replace('/name="(read|_token)" value="[^"]+"|<meta[^>]*>/', '', $html), $m);

        return html_entity_decode(implode(' ', $m[1]), ENT_QUOTES);
    }
}
