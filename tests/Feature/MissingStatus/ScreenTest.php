<?php

namespace Tests\Feature\MissingStatus;

use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Services\PayrollService;
use Illuminate\Support\Facades\DB;

/** S-022.4 and S-022.5: what the screen shows, who may use it, and what it does to pay. */
class ScreenTest extends MissingStatusTestCase
{
    public function test_s_022_4_1_two_groups(): void
    {
        $department = DB::table('departments')->insertGetId(['name' => 'Packing', 'created_at' => now(), 'updated_at' => now()]);
        $here = $this->person('Still Here');
        DB::table('employees')->where('id', $here->id)->update(['department_id' => $department]);
        $this->cameIn($here, '2026-11-30');
        $gone = $this->person('Long Gone');
        $this->cameIn($gone, '2026-11-29');
        $never = $this->person('Never Came');
        $new = $this->person('New Hire', 'active', '2026-12-20');

        $html = $this->page($this->h);
        $this->assertSame(4, preg_match_all('/<li class="ms-row/', $html));
        $split = strpos($html, 'id="long-away"');
        $this->assertNotFalse($split);
        foreach ([[$here, true], [$new, true], [$gone, false], [$never, false]] as [$employee, $recent]) {
            $this->assertSame($recent, strpos($html, 'id="employee-' . $employee->id . '"') < $split, $employee->full_name);
        }
        $this->assertStringContainsString('Did not come in for 30 days or more (2)', $this->text($html));
        $this->assertStringContainsString('Packing', $this->text($this->rowOf($html, $here)));
        $this->assertStringContainsString('Last attendance: Nov 30, 2026', $this->text($this->rowOf($html, $here)));
        $this->assertStringContainsString('No department', $this->text($this->rowOf($html, $gone)));
        $this->assertStringContainsString('Last attendance: Never', $this->text($this->rowOf($html, $never)));
        $this->assertStringNotContainsString('520', $this->text($html), 'no pay');
        foreach (DB::table('employment_statuses')->pluck('name') as $name) {
            $this->assertStringContainsString(">{$name}</option>", $this->rowOf($html, $here));
        }
    }

    public function test_s_022_4_1_who_it_is(): void
    {
        $paid = $this->person('ana');
        $paid->update(['actual_name' => 'Ana Sample']);
        app(PayrollService::class)->computePayroll($this->run);
        $second = $this->person('ana');

        $html = $this->page($this->h);
        $row = $this->text($this->rowOf($html, $paid));
        $this->assertStringContainsString('Ana Sample', $row);
        $this->assertStringContainsString("ID {$paid->zkteco_id} · Biometric name: ana", $row);
        $this->assertStringContainsString('Has been in payroll', $row);
        $row = $this->text($this->rowOf($html, $second));
        $this->assertStringContainsString('No actual name', $row);
        $this->assertStringContainsString("ID {$second->zkteco_id} · No actual name", $row);
        $this->assertStringContainsString('Never in payroll', $row);
    }

    public function test_s_022_4_1_the_name_is_shown_as_text(): void
    {
        $ana = $this->person('<b>Ana</b>');
        $this->assertStringNotContainsString('<b>Ana</b>', $this->page($this->h));
        $this->give($this->h, $ana, $this->regular, '2026-03-02');
        $this->assertStringNotContainsString('<b>Ana</b>', $this->page($this->h));
    }

    public function test_s_022_4_2_permissions(): void
    {
        $ana = $this->person('Ana Sample');
        $this->allow($this->h, []);
        $this->actingAs($this->h)->get(self::PAGE)->assertStatus(403);
        $this->give($this->h, $ana, $this->regular, '2026-03-02')->assertStatus(403);
        $this->left($this->h, [$ana->id => '2026-12-01'])->assertStatus(403);

        $this->allow($this->h, ['employment_status']);
        $html = $this->page($this->h);
        $this->assertStringContainsString("/employees/{$ana->id}/missing-status", $html);
        $this->assertStringNotContainsString('Does not work here', $this->text($html));
        $this->left($this->h, [$ana->id => '2026-12-01'])->assertStatus(403);

        $this->allow($this->h, ['basic_information']);
        $html = $this->page($this->h);
        $this->assertStringNotContainsString("/employees/{$ana->id}/missing-status", $html);
        $this->assertStringContainsString('Does not work here', $this->text($html));
        $this->give($this->h, $ana, $this->regular, '2026-03-02')->assertStatus(403);

        DB::table('feature_permissions')->where('role', 'hr_staff')->where('feature_key', 'nav_employees')->update(['can_view' => false]);
        $this->actingAs($this->h)->get(self::PAGE)->assertStatus(403);
        $this->left($this->h, [$ana->id => '2026-12-01'])->assertStatus(403);
        auth()->logout();
        $this->get(self::PAGE)->assertRedirect('/login');

        $this->assertSame('active', $this->statusOf($ana));
        $this->assertSame([], $this->rowsOf('employee_status_history', $ana));
    }

    public function test_s_022_4_3_last_attendance(): void
    {
        $night = $this->person('Night Shift');
        $this->cameIn($night, '2026-11-10');
        DB::table('attendance_logs')->insert(['employee_id' => $night->id, 'punched_at' => '2026-11-11 01:11:00', 'source_run_id' => $this->importRunId()]);
        DB::table('attendance_days')->where('employee_id', $night->id)->update(['time_out' => '2026-11-11 01:11:00']);

        $empty = $this->person('Empty Day');
        $this->cameIn($empty, '2026-11-10');
        DB::table('attendance_days')->insert(['employee_id' => $empty->id, 'work_date' => '2026-11-12', 'created_at' => now(), 'updated_at' => now()]);

        $punches = $this->person('Only Punches');
        DB::table('attendance_logs')->insert(['employee_id' => $punches->id, 'punched_at' => '2025-06-10 08:00:00', 'source_run_id' => $this->importRunId()]);

        $today = $this->person('Here Today');
        $this->cameIn($today, self::TODAY);

        $html = $this->page($this->h);
        $this->assertStringContainsString('Last attendance: Nov 10, 2026', $this->text($this->rowOf($html, $night)));
        $this->assertStringContainsString('Last attendance: Nov 10, 2026', $this->text($this->rowOf($html, $empty)));
        $this->assertStringContainsString('Last attendance: Jun 10, 2025', $this->text($this->rowOf($html, $punches)));
        $this->assertStringContainsString('Last attendance: Dec 29, 2026', $this->text($this->rowOf($html, $today)));
        $this->assertStringNotContainsString('value="2026-12-29"', $this->rowOf($html, $today), 'today cannot be a last day yet');
        $this->left($this->h, [$punches->id => '2025-06-09'])->assertSessionHasErrors("row.{$punches->id}");
    }

    public function test_s_022_5_1_pay_as_after_the_employee_page(): void
    {
        $people = [];
        foreach (['Ana', 'Ana Twin', 'Ben', 'Ben Twin'] as $name) {
            $people[] = $employee = $this->person($name);
            $this->cameIn($employee, '2026-10-05');
        }
        [$ana, $anaTwin, $ben, $benTwin] = $people;
        app(PayrollService::class)->computePayroll($this->run);
        $stored = fn () => PayrollItem::where('payroll_run_id', $this->run->id)->orderBy('id')->get()->toArray();
        $before = $stored();
        $days = $this->official();

        $this->give($this->h, $ana, $this->training, '2026-01-05');
        $this->left($this->h, [$ben->id => '2026-10-05']);
        $this->assertSame($before, $stored(), 'the draft stays as it was computed');
        $this->assertEquals($days, $this->official(), 'attendance too');

        $this->actingAs($this->h)->post("/employees/{$anaTwin->id}/add-status", ['employment_status_id' => $this->training, 'effective_from' => '2026-01-05']);
        $this->actingAs($this->h)->post("/employees/{$benTwin->id}/add-active-status", ['status' => 'inactive', 'effective_from' => '2026-10-06']);
        $this->assertSame($this->payrollOf($anaTwin), $this->payrollOf($ana));
        $this->assertNull($this->payroll($ben));
        $this->assertNull($this->payroll($benTwin));
    }

    public function test_s_022_5_2_warns_when_the_last_pay_may_be_open(): void
    {
        $warning = 'The last days may not be paid yet.';
        $draft = $this->person('In A Draft');
        $this->cameIn($draft, '2026-10-05');
        $old = $this->person('Long Paid');
        $this->cameIn($old, '2026-09-10');
        $html = $this->page($this->h);
        $this->assertStringContainsString($warning, $this->text($this->rowOf($html, $draft)));
        $this->assertStringNotContainsString($warning, $this->text($this->rowOf($html, $old)));

        // Final up to Oct 15: what came after it is not in any payroll yet.
        PayrollRun::whereKey($this->run->id)->update(['status' => 'final']);
        $after = $this->person('After The Final');
        $this->cameIn($after, '2026-10-20');
        $html = $this->page($this->h);
        $this->assertStringNotContainsString($warning, $this->text($this->rowOf($html, $draft)));
        $this->assertStringContainsString($warning, $this->text($this->rowOf($html, $after)));
        $this->assertStringNotContainsString($warning, $this->text($this->rowOf($html, $old)));
    }
}