<?php

namespace Tests\Feature\HrAdjustments;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** S-025.4: the permission, the migration, the code before it, and a final run. */
class PermissionAndReleaseTest extends HrAdjustmentsTestCase
{
    public function test_s_025_4_1_the_permission_alone_and_off(): void
    {
        $address = "/payroll/{$this->nov->id}/additions";
        $this->permission('hr_staff', 'payroll_create', false);
        $this->permission('hr_staff', 'payroll_excel_check', false);
        $this->assertStringContainsString('href="' . url('/payroll') . '"', $this->actingAs($this->h)->get('/dashboard')->getContent());
        $list = $this->get('/payroll')->assertStatus(200)->getContent();
        $this->assertStringContainsString("{$address}\"", $list);
        $this->assertStringNotContainsString('/payroll/create', $list);
        $this->assertStringNotContainsString('Check with Excel', $list);
        $this->page()->assertStatus(200);
        $this->get('/payroll/create')->assertStatus(403);
        $this->get("/payroll/{$this->nov->id}/check-excel")->assertStatus(403);

        $this->permission('hr_staff', 'payroll_create', true);
        $this->permission('hr_staff', 'payroll_adjustments', false);
        $this->assertStringNotContainsString('/additions', $this->get('/payroll')->assertStatus(200)->getContent());
        $this->page()->assertStatus(403);
        $before = $this->wholeDatabase();
        $this->postJson($address, ['employee_id' => $this->lito->id, 'version' => 'x', 'lines' => [self::add('Bonus', '1')]])->assertStatus(403);
        $this->assertSame($before, $this->wholeDatabase());

        // The CEO is never locked out, and a guest gets the login page.
        $this->permission('ceo', 'payroll_adjustments', false);
        $this->page($this->c)->assertStatus(200);
        auth()->logout();
        $this->get($address)->assertRedirect('/login');
    }

    public function test_s_025_4_2_the_migration(): void
    {
        $rows = fn () => DB::table('feature_permissions')->where('feature_key', 'payroll_adjustments')->orderBy('id')->get();
        $this->assertSame(['ceo', 'admin', 'hr_staff'], $rows()->pluck('role')->all());
        $this->assertSame(['Payroll: add additions and deductions (does not show pay)'], $rows()->pluck('feature_label')->unique()->all());
        $this->assertSame([[1], ['navigation']], [$rows()->pluck('can_view')->map(fn ($v) => (int) $v)->unique()->all(), $rows()->pluck('category')->unique()->all()]);
        $this->assertTrue(Schema::hasColumn('payroll_adjustments', 'created_by'));

        $migration = require database_path(self::MIGRATION);
        $this->permission('hr_staff', 'payroll_adjustments', false);
        $this->saveCeo($this->lito, [['name' => 'Bonus', 'amount' => '5']])->assertStatus(200);
        $migration->up();
        $this->assertCount(3, $rows());
        $this->assertSame(0, (int) $rows()->firstWhere('role', 'hr_staff')->can_view);
        $this->assertSame([['Bonus', '5.00', $this->c->id]], $this->stored($this->lito));

        $others = DB::table('feature_permissions')->count() - 3;
        $migration->down();
        $migration->down();
        $this->assertCount(0, $rows());
        $this->assertSame($others, DB::table('feature_permissions')->count());
        $this->assertFalse(Schema::hasColumn('payroll_adjustments', 'created_by'));
        $this->assertSame(['Bonus'], DB::table('payroll_adjustments')->pluck('name')->all());
    }

    public function test_s_025_4_3_the_code_before_the_migration(): void
    {
        $this->adjustment($this->lito, 9, 'Old line');
        $rows = DB::table('feature_permissions')->where('feature_key', 'payroll_adjustments')->get()->map(fn ($row) => (array) $row)->all();
        (require database_path(self::MIGRATION))->down();

        // Before the migration HR has no permission yet: nothing new is offered or opens.
        $this->assertStringNotContainsString('/additions', $this->actingAs($this->h)->get('/payroll')->assertStatus(200)->getContent());
        $this->page()->assertStatus(403);

        // Whoever may open the page is told; nothing can be saved.
        DB::table('feature_permissions')->insert($rows);
        foreach ([$this->h, $this->c] as $user) {
            $html = $this->page($user)->assertStatus(200)->getContent();
            $this->assertStringContainsString('Payroll is being updated.', $this->text($html));
            $this->assertStringNotContainsString('data-person', $html);
            $before = $this->wholeDatabase();
            $this->postJson("/payroll/{$this->nov->id}/additions", ['employee_id' => $this->lito->id, 'version' => 'x', 'lines' => [self::add('Bonus', '1')]])
                ->assertStatus(503)->assertJson(['success' => false]);
            $this->assertSame($before, $this->wholeDatabase());
        }

        // The page of the CEO works as before.
        $html = $this->actingAs($this->c)->get("/payroll/{$this->nov->id}")->assertStatus(200)->getContent();
        $this->assertStringContainsString('id="adjModal"', $html);
        $this->assertStringNotContainsString('being updated', $html);
        $this->saveCeo($this->lito, [['id' => $this->idOf($this->lito, 'Old line'), 'name' => 'Old line', 'amount' => '10'], ['name' => 'Bonus', 'amount' => '5']])
            ->assertStatus(200)->assertJson(['adjustments' => '15.00']);
        $this->assertStringNotContainsString('added by', $this->text($this->get("/payroll/{$this->nov->id}")->assertStatus(200)->getContent()));
        $this->post("/payroll/{$this->nov->id}/recompute")->assertSessionHas('success');
        $this->assertSame('15.00', $this->itemOf($this->lito)->adjustments);
    }

    public function test_s_025_4_4_a_final_run(): void
    {
        $this->saveHr($this->lito, [self::add('Double pay', '718')])->assertStatus(200);
        $version = $this->person($this->lito)['version'];
        $this->nov->update(['status' => 'final']);
        $before = $this->wholeDatabase();
        $this->assertStringNotContainsString("/payroll/{$this->nov->id}/additions", $this->actingAs($this->h)->get('/payroll')->assertStatus(200)->getContent());
        $this->page()->assertRedirect('/payroll')->assertSessionHas('error');
        $this->saveHr($this->lito, [], null, $version)->assertStatus(403)->assertJson(['success' => false]);
        $this->assertSame($before, $this->wholeDatabase());
    }
}
