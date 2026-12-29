<?php

namespace Tests\Feature\HrAdjustments;

use App\Models\PayrollRun;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/** S-025.1: HR adds, changes and removes lines, and they reach the draft as a save by the CEO does. */
class HrAddsLinesTest extends HrAdjustmentsTestCase
{
    public function test_s_025_1_1_two_lines_reach_the_draft(): void
    {
        $list = $this->actingAs($this->h)->get('/payroll')->assertStatus(200)->getContent();
        $this->assertStringContainsString("/payroll/{$this->nov->id}/additions\"", $list);
        $this->assertStringContainsString('Additions and deductions', $this->text($list));
        $page = $this->text($this->page()->assertStatus(200)->getContent());
        $this->assertStringContainsString('Lito Ramos', $page);
        $this->assertStringContainsString('Nena Santos', $page);

        // What the same save by the CEO gives.
        $this->saveCeo($this->lito, [['name' => 'Double pay', 'amount' => '718.00'], ['name' => 'House rent', 'amount' => '-1000.00']])->assertStatus(200);
        $values = fn () => collect($this->itemOf($this->lito)->getAttributes())->except(['updated_at'])->all();
        $byCeo = $values();
        $this->saveCeo($this->lito, [])->assertStatus(200);
        $this->assertNotEquals($byCeo, $values());

        $response = $this->saveHr($this->lito, [self::add('Double pay', '718.00'), self::deduct('House rent', '1000.00')])->assertStatus(200);
        $this->assertSame([['Double pay', '718.00', $this->h->id], ['House rent', '-1000.00', $this->h->id]], $this->stored($this->lito));
        $this->assertSame($byCeo, $values());
        $this->assertSame([['Double pay', 'add', '718.00'], ['House rent', 'deduct', '1000.00']], array_map(fn ($line) => [$line['name'], $line['kind'], $line['amount']], $response->json('lines')));
        $this->assertEqualsCanonicalizing(['success', 'lines', 'others', 'held', 'version'], array_keys($response->json()));
        $this->assertSame([], $this->stored($this->nena));

        $log = DB::table('audit_logs')->where('auditable_type', \App\Models\PayrollAdjustment::class)->where('action', 'created')->orderByDesc('id')->first();
        $this->assertSame([$this->h->id, 'House rent'], [(int) $log->user_id, json_decode($log->new_values, true)['name']]);
        $this->assertStringContainsString('Double pay', $this->text($this->page()->getContent()));
    }

    public function test_s_025_1_1_check_with_excel_is_offered(): void
    {
        $this->assertStringNotContainsString('/check-excel', $this->page()->getContent());
        $this->saveHr($this->lito, [self::add('Bonus', '5')])->assertStatus(200);
        $html = $this->page()->getContent();
        $this->assertStringContainsString('Saved for Lito Ramos.', $this->text($html));
        $this->assertStringContainsString("/payroll/{$this->nov->id}/check-excel\"", $html);

        $this->permission('hr_staff', 'payroll_excel_check', false);
        $this->saveHr($this->lito, [])->assertStatus(200);
        $html = $this->page()->getContent();
        $this->assertStringContainsString('Saved for Lito Ramos.', $this->text($html));
        $this->assertStringNotContainsString('/check-excel', $html);
    }

    public function test_s_025_1_2_change_and_remove(): void
    {
        $this->saveHr($this->lito, [self::add('Double pay', '718.00'), self::deduct('House rent', '1000.00')])->assertStatus(200);
        [$pay, $rent] = [$this->idOf($this->lito, 'Double pay'), $this->idOf($this->lito, 'House rent')];

        $this->saveHr($this->lito, [self::deduct('Rent', '900.50', $rent), self::add('Double pay', '718.00', $pay)])->assertStatus(200);
        $this->assertSame([['Double pay', '718.00', $this->h->id], ['Rent', '-900.50', $this->h->id]], $this->stored($this->lito));
        $this->assertSame([$pay, $rent], [$this->idOf($this->lito, 'Double pay'), $this->idOf($this->lito, 'Rent')]);

        $this->saveHr($this->lito, [self::deduct('Rent', '900.50', $rent)])->assertStatus(200);
        $this->assertSame([['Rent', '-900.50', $this->h->id]], $this->stored($this->lito));
        $this->assertSame('-900.50', $this->itemOf($this->lito)->adjustments);

        $this->saveHr($this->lito, [])->assertStatus(200)->assertJson(['lines' => []]);
        $this->assertSame([], $this->stored($this->lito));
        $this->assertSame('0.00', $this->itemOf($this->lito)->adjustments);
    }

    public function test_s_025_1_3_recompute_and_a_new_run(): void
    {
        $this->saveHr($this->lito, [self::add('Double pay', '718.00')])->assertStatus(200);
        $this->actingAs($this->c)->post("/payroll/{$this->nov->id}/recompute")->assertSessionHas('success');
        $this->assertSame('718.00', $this->itemOf($this->lito)->adjustments);

        $this->actingAs($this->h)->post('/payroll', ['cutoff_start' => '2026-11-11', 'cutoff_end' => '2026-11-25', 'another' => '1'])->assertRedirect();
        $new = PayrollRun::latest('id')->first();
        $this->assertNotSame($this->nov->id, $new->id);
        $this->assertEquals(718, DB::table('payroll_items')->where('payroll_run_id', $new->id)->where('employee_id', $this->lito->id)->value('adjustments'));
        $this->assertSame(['Double pay'], array_column($this->person($this->lito, null, $new)['lines'], 'name'));

        // A page opened before the recompute, which made new items, still saves.
        $before = $this->person($this->nena)['version'];
        $this->computeRun();
        $this->saveHr($this->nena, [self::add('Bonus', '10')], null, $before)->assertStatus(200);
        $this->assertSame('10.00', $this->itemOf($this->nena)->adjustments);
    }

    public function test_s_025_1_4_refused_with_a_plain_message(): void
    {
        $this->saveHr($this->lito, [self::add('Keep', '5')])->assertStatus(200);
        $before = $this->wholeDatabase();
        foreach ([
            [[self::add('', '10')], 'lines.0.name', 'Every line needs a name.'],
            [[self::add("Bonus\u{202E}", '10')], 'lines.0.name', 'without invisible characters'],
            [[self::add('Bonus', '')], 'lines.0.amount', 'Every line needs an amount.'],
            [[self::add('Bonus', '0')], 'lines.0.amount', 'cannot be zero'],
            [[self::add('Bonus', '-10')], 'lines.0.amount', 'without a plus or minus sign'],
            [[self::add('Bonus', '1.005')], 'lines.0.amount', 'at most 2 decimals'],
            [[self::add('Bonus', 'abc')], 'lines.0.amount', 'Type the amount as a number'],
            [[self::add('Bonus', '1000000.01')], 'lines.0.amount', '1,000,000.00'],
            [[['name' => 'Bonus', 'amount' => '10']], 'lines.0.kind', 'Pick Add or Deduct.'],
            [[['name' => 'Bonus', 'amount' => '10', 'kind' => 'x']], 'lines.0.kind', 'Pick Add or Deduct.'],
            [array_fill(0, 51, self::add('x', '1')), 'lines', 'at most 50 lines'],
            [[self::add('Good', '1'), self::add('', '1')], 'lines.1.name', 'Every line needs a name.'],
        ] as [$lines, $field, $message]) {
            $response = $this->saveHr($this->lito, $lines)->assertStatus(422);
            $this->assertStringContainsString($message, implode(' ', $response->json('errors')[$field] ?? []), $field);
            $this->assertSame($before, $this->wholeDatabase(), $message);
        }
    }

    public function test_s_025_1_4_the_lines_of_the_ceo_count_too(): void
    {
        $this->saveCeo($this->lito, array_fill(0, 48, ['name' => 'secret', 'amount' => '1']))->assertStatus(200);
        $before = $this->wholeDatabase();
        $response = $this->saveHr($this->lito, array_fill(0, 3, self::add('x', '1')))->assertStatus(422);
        $this->assertStringContainsString('at most 50 lines', $response->json('message'));
        $this->assertSame($before, $this->wholeDatabase());
        $this->saveHr($this->lito, array_fill(0, 2, self::add('x', '1')))->assertStatus(200);
    }

    public function test_s_025_1_5_held_without_an_employment_status(): void
    {
        DB::table('employee_status_history')->where('employee_id', $this->lito->id)->delete();
        $this->computeRun();
        $this->assertNull($this->person($this->lito)['held']);

        $response = $this->saveHr($this->lito, [self::add('Double pay', '718.00')])->assertStatus(200);
        $this->assertStringContainsString('employment status', $response->json('held'));
        $this->assertSame([['Double pay', '718.00', $this->h->id]], $this->stored($this->lito));
        $this->assertSame(['0.00', '0.00'], [$this->itemOf($this->lito)->adjustments, $this->itemOf($this->lito)->final_pay]);
        $this->assertSame($response->json('held'), $this->person($this->lito)['held']);
        $this->assertStringContainsString($response->json('held'), $this->text($this->page()->getContent()));
    }

    public function test_s_025_1_6_hr_users_share_their_lines(): void
    {
        $this->saveHr($this->lito, [self::add('Double pay', '718.00')])->assertStatus(200);
        foreach ([$this->h2, $this->m] as $user) {
            $person = $this->person($this->lito, $user);
            $this->assertSame([['Double pay'], 0], [array_column($person['lines'], 'name'), $person['others']]);
        }
        $this->saveHr($this->lito, [self::add('Double pay', '700', $this->idOf($this->lito, 'Double pay')), self::add('Bonus', '5')], $this->m)->assertStatus(200);
        $this->assertSame([['Double pay', '700.00', $this->h->id], ['Bonus', '5.00', $this->m->id]], $this->stored($this->lito));
    }

    public function test_s_025_1_7_changed_while_the_page_was_open(): void
    {
        $open = $this->person($this->lito)['version'];
        $this->saveHr($this->lito, [self::add('Bonus', '5')], $this->h2)->assertStatus(200);
        $before = $this->wholeDatabase();

        $response = $this->saveHr($this->lito, [self::add('Double pay', '718.00')], null, $open)->assertStatus(409);
        $this->assertStringContainsString('Nothing was saved', $response->json('message'));
        $this->assertSame(['Bonus'], array_column($response->json('person.lines'), 'name'));
        $this->assertSame($before, $this->wholeDatabase());

        // With what was saved meanwhile on the page, it goes through and nothing is lost.
        $this->saveHr($this->lito, [self::add('Bonus', '5', $this->idOf($this->lito, 'Bonus')), self::add('Double pay', '718.00')], null, $response->json('person.version'))->assertStatus(200);
        $this->assertSame(['Bonus', 'Double pay'], array_column($this->stored($this->lito), 0));

        // A line of the CEO that came meanwhile is told before the same one is added twice.
        $open = $this->person($this->nena)['version'];
        $this->saveCeo($this->nena, [['name' => 'secret', 'amount' => '91']])->assertStatus(200);
        $response = $this->saveHr($this->nena, [self::add('Bonus', '91')], null, $open)->assertStatus(409);
        $this->assertSame(1, $response->json('person.others'));
        $this->assertStringNotContainsString('secret', $response->getContent());

        // No version at all is refused too.
        $this->actingAs($this->h)->postJson("/payroll/{$this->nov->id}/additions", ['employee_id' => $this->nena->id, 'lines' => []])->assertStatus(422);
    }

    public function test_s_025_1_7_the_ceo_does_not_lose_a_line_of_hr(): void
    {
        $html = $this->actingAs($this->c)->get("/payroll/{$this->nov->id}")->assertStatus(200)->getContent();
        $this->assertSame(1, preg_match('/data-item-id="' . $this->itemOf($this->lito)->id . '"[^>]*data-version="(\w+)"/s', $html, $m));
        $this->saveHr($this->lito, [self::add('Double pay', '718.00')])->assertStatus(200);
        $before = $this->wholeDatabase();

        $response = $this->saveCeo($this->lito, [['name' => 'Bonus', 'amount' => '5']], ['version' => $m[1]])->assertStatus(409);
        $this->assertStringContainsString('Nothing was saved', $response->json('message'));
        $this->assertSame($before, $this->wholeDatabase());

        // The page as it is now, and the answer of a save, both carry the version to go on with.
        $html = $this->get("/payroll/{$this->nov->id}")->getContent();
        preg_match('/data-item-id="' . $this->itemOf($this->lito)->id . '"[^>]*data-version="(\w+)"/s', $html, $m);
        $line = ['id' => $this->idOf($this->lito, 'Double pay'), 'name' => 'Double pay', 'amount' => '718'];
        $response = $this->saveCeo($this->lito, [$line, ['name' => 'Bonus', 'amount' => '5']], ['version' => $m[1]])->assertStatus(200);
        $this->saveCeo($this->lito, [$line], ['version' => $response->json('version')])->assertStatus(200);
        $this->assertSame([['Double pay', '718.00', $this->h->id]], $this->stored($this->lito));
    }

    public function test_s_025_1_7_finalized_or_deleted_while_saving(): void
    {
        $version = $this->person($this->lito)['version'];
        $done = false;
        // The save has passed its first look at the run, and waits for the finalize.
        DB::listen(function (QueryExecuted $query) use (&$done) {
            if (!$done && str_contains($query->sql, 'from "payroll_runs" where')) {
                $done = true;
                DB::table('payroll_runs')->where('id', $this->nov->id)->update(['status' => 'final']);
            }
        });
        $this->saveHr($this->lito, [self::add('Double pay', '718.00')], null, $version)->assertStatus(403);
        $this->assertTrue($done);
        $this->assertSame([], $this->stored($this->lito));

        $this->nov->delete();
        $this->saveHr($this->lito, [], null, $version)->assertStatus(404);
    }
}
