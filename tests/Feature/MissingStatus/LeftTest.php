<?php

namespace Tests\Feature\MissingStatus;

use App\Models\EmployeeActiveStatus;
use App\Services\ScheduleResolver;
use Illuminate\Support\Facades\DB;

/** S-022.3: "Does not work here" makes an employee inactive the way the employee page does. */
class LeftTest extends MissingStatusTestCase
{
    public function test_s_022_3_1_same_way_as_the_employee_page(): void
    {
        $ana = $this->person('Ana Sample');
        $twin = $this->person('Twin Sample');
        foreach ([$ana, $twin] as $employee) {
            $this->activeRow($employee, '2026-01-05');
            $this->cameIn($employee, '2026-10-05', '2026-11-20');
        }
        $this->assertStringContainsString('value="2026-11-20"', $this->rowOf($this->page($this->h), $ana), 'filled in with the last attendance');

        $this->left($this->h, [$ana->id => '2026-11-20'])->assertRedirect(self::PAGE)->assertSessionHasNoErrors();
        $html = $this->page($this->h);
        $this->assertStringContainsString('Saved. Ana Sample is now inactive. Last day: Nov 20, 2026.', $this->text($html));
        $this->assertNull($this->rowOf($html, $ana));
        $this->actingAs($this->h)->post("/employees/{$twin->id}/add-active-status", [
            'status' => 'inactive', 'effective_from' => '2026-11-21', 'effective_until' => '', 'remarks' => 'Does not work here. Last day: Nov 20, 2026.',
        ]);

        $this->assertSame('inactive', $this->statusOf($ana));
        $rows = $this->rowsOf('employee_active_statuses', $ana);
        $this->assertCount(2, $rows);
        $this->assertSame([
            'status' => 'inactive', 'effective_from' => '2026-11-21', 'effective_until' => null, 'remarks' => 'Does not work here. Last day: Nov 20, 2026.',
        ], $rows[1]);
        $this->assertSame($this->rowsOf('employee_active_statuses', $twin), $rows);
        $this->assertNotEmpty($this->activeAudit($ana));
        $this->assertSame($this->activeAudit($twin), $this->activeAudit($ana));

        $this->assertTrue(ScheduleResolver::forEmployee($ana, '2026-11-20')->isActive($ana, '2026-11-20'));
        $this->assertFalse(ScheduleResolver::forEmployee($ana, '2026-11-21')->isActive($ana, '2026-11-21'));
        $this->assertNull($this->menuCount($this->h));
    }

    public function test_s_022_3_2_the_record_starts_after_the_last_day(): void
    {
        $ana = $this->person('Ana Sample');
        $this->activeRow($ana, '2026-02-27');
        $this->cameIn($ana, '2025-06-10');
        $before = DB::table('employee_active_statuses')->where('employee_id', $ana->id)->get()->all();

        $this->left($this->h, [$ana->id => '2025-06-10'])->assertSessionHasNoErrors();

        $this->assertSame('inactive', $this->statusOf($ana));
        $rows = $this->rowsOf('employee_active_statuses', $ana);
        $this->assertSame(['2026-02-27', '2026-02-28'], array_column($rows, 'effective_from'));
        $this->assertSame('Does not work here. Last day: Jun 10, 2025.', $rows[1]['remarks']);
        $this->assertEquals($before, DB::table('employee_active_statuses')->where('employee_id', $ana->id)->where('status', 'active')->get()->all());
        $this->assertSame('2026-02-27', EmployeeActiveStatus::startDateFor($ana->id), 'the start date payroll uses stays');
        // It stays inactive when anything on the employee page syncs the status again.
        EmployeeActiveStatus::syncEmployeeStatus($ana->id);
        $this->assertSame('inactive', $this->statusOf($ana));
    }

    public function test_s_022_3_2_active_only_since_today(): void
    {
        $ana = $this->person('Ana Sample');
        $this->activeRow($ana, self::TODAY);
        $this->cameIn($ana, '2026-11-20');

        $this->left($this->h, [$ana->id => '2026-11-20'])->assertSessionHasErrors("row.{$ana->id}");
        $this->assertStringContainsString("The employee's page says active from Dec 29, 2026.", $this->text($this->rowOf($this->page($this->h), $ana)));
        $this->assertSame('active', $this->statusOf($ana));
        $this->assertCount(1, $this->rowsOf('employee_active_statuses', $ana));
    }

    public function test_s_022_3_3_refused(): void
    {
        $ana = $this->person('Ana Sample');
        $this->cameIn($ana, '2026-10-05', '2026-11-20');

        foreach ([
            'Enter the last day.'                                               => null,
            'This is not a date.'                                               => '2026-13-01',
            'The last day cannot be before the first attendance (Oct 5, 2026).' => '2026-10-04',
            'The last day must be yesterday or earlier.'                        => self::TODAY,
            "The last day must be yesterday or earlier. "                       => '2027-01-15',
        ] as $message => $day) {
            $this->left($this->h, [$ana->id => $day])
                ->assertRedirect(self::PAGE . '#employee-' . $ana->id)
                ->assertSessionHasErrors("row.{$ana->id}");
            $this->assertStringContainsString(trim($message), $this->text($this->rowOf($this->page($this->h), $ana)));
        }
        $this->assertSame('active', $this->statusOf($ana));
        $this->assertSame([], $this->rowsOf('employee_active_statuses', $ana));

        // The first day itself is fine.
        $this->left($this->h, [$ana->id => '2026-10-05'])->assertSessionHasNoErrors();
        $this->assertSame('inactive', $this->statusOf($ana));
    }

    public function test_s_022_3_4_never_came_in(): void
    {
        $ana = $this->person('Ana Sample');
        $this->activeRow($ana, '2026-01-05');
        $this->assertStringContainsString('Never', $this->text($this->rowOf($this->page($this->h), $ana)));

        $this->left($this->h, [$ana->id => ''])->assertSessionHasNoErrors();

        $this->assertSame('inactive', $this->statusOf($ana));
        $row = $this->rowsOf('employee_active_statuses', $ana)[1];
        $this->assertSame([self::TODAY, 'Does not work here. Never came in.'], [$row['effective_from'], $row['remarks']]);
        $this->assertStringContainsString('Saved. Ana Sample is now inactive.', $this->text($this->page($this->h)));

        $ben = $this->person('Ben Sample');
        $this->left($this->h, [$ben->id => '2026-05-15'])->assertSessionHasNoErrors();
        $this->assertSame('2026-05-16', $this->rowsOf('employee_active_statuses', $ben)[0]['effective_from']);
        $this->assertSame('inactive', $this->statusOf($ben), 'without any row before');
    }

    public function test_s_022_3_5_two_people(): void
    {
        $ana = $this->person('Ana Sample');
        $this->cameIn($ana, '2026-11-20');
        $this->left($this->h, [$ana->id => '2026-11-20']);
        $this->left($this->c, [$ana->id => '2026-11-25'])
            ->assertRedirect(self::PAGE)
            ->assertSessionHas('warning', 'Ana Sample is already inactive. Nothing was changed.');
        $this->assertCount(1, $this->rowsOf('employee_active_statuses', $ana));

        $ben = $this->person('Ben Sample');
        $this->cameIn($ben, '2026-11-20');
        $this->give($this->h, $ben, $this->regular, '2026-03-02');
        $this->left($this->c, [$ben->id => '2026-11-20'])
            ->assertSessionHas('warning', 'Ben Sample already has an employment status. Nothing was changed.');
        $this->assertSame('active', $this->statusOf($ben));
    }

    public function test_s_022_3_6_several(): void
    {
        [$ana, $ben, $cid, $dan] = array_map(fn ($n) => $this->person($n), ['Ana Sample', 'Ben Sample', 'Cid Sample', 'Dan Sample']);
        $this->cameIn($ana, '2026-06-01');
        $this->cameIn($ben, '2026-07-01');
        $this->cameIn($cid, '2026-08-03');

        $this->actingAs($this->h)->from(self::PAGE)->post(self::PAGE . '/left', [
            'employees' => [$ana->id, $ben->id, $cid->id, 99999],
            'ticked'    => [$ana->id, $ben->id, $cid->id],
            // Dan's day is typed but Dan is not ticked.
            'last_day'  => [$ana->id => '2026-06-01', $ben->id => '2026-07-15', $cid->id => '2026-08-01', $dan->id => '2026-02-02'],
        ])->assertSessionHasErrors("row.{$cid->id}");

        $this->assertSame(['inactive', 'inactive', 'active', 'active'], array_map(fn ($e) => $this->statusOf($e), [$ana, $ben, $cid, $dan]));
        $this->assertSame('2026-06-02', $this->rowsOf('employee_active_statuses', $ana)[0]['effective_from']);
        $this->assertSame('2026-07-16', $this->rowsOf('employee_active_statuses', $ben)[0]['effective_from']);
        $this->assertSame([], $this->rowsOf('employee_active_statuses', $cid));

        $html = $this->page($this->h);
        $this->assertStringContainsString('Saved. 2 employees are now inactive.', $this->text($html));
        $this->assertStringContainsString('The last day cannot be before the first attendance', $this->text($this->rowOf($html, $cid)));
        $this->assertStringContainsString('value="2026-08-01"', $this->rowOf($html, $cid), 'the typed day stays');
        $this->assertStringContainsString('checked', $this->rowOf($html, $cid), 'and the tick');
        $this->assertStringContainsString('value="2026-02-02"', $this->rowOf($html, $dan));
        $this->assertStringNotContainsString('checked', $this->rowOf($html, $dan));
        $this->assertSame(2, $this->menuCount($this->h));
    }

    public function test_s_022_3_6_nobody_ticked(): void
    {
        $this->person('Ana Sample');
        $this->left($this->h, [])->assertRedirect(self::PAGE)->assertSessionHas('error', 'Tick at least one employee first.');
        $this->assertSame(1, $this->menuCount($this->h));
    }

    public function test_s_022_3_7_undo(): void
    {
        $ana = $this->person('Ana Sample');
        $this->activeRow($ana, '2026-02-27');
        $this->cameIn($ana, '2025-06-10');
        $this->left($this->h, [$ana->id => '2025-06-10']);

        $this->assertSame(1, preg_match('/<form[^>]*action="([^"]+\/employees\/\d+\/active-status\/\d+)"[^>]*>(.*?)<\/form>/s', $this->page($this->h), $m));
        $this->assertStringContainsString('Undo', $m[2]);
        $this->actingAs($this->h)->delete($m[1], ['back_to' => 'missing-status'])
            ->assertRedirect(self::PAGE)->assertSessionHas('success', 'Undone. Ana Sample is active again.');
        $this->assertSame('active', $this->statusOf($ana));
        $this->assertCount(1, $this->rowsOf('employee_active_statuses', $ana));
        $this->assertSame(1, $this->menuCount($this->h));
    }

    public function test_s_022_3_7_undo_one_of_several(): void
    {
        [$ana, $ben, $cid] = array_map(fn ($n) => $this->person($n), ['Ana Sample', 'Ben Sample', 'Cid Sample']);
        $this->left($this->h, [$ana->id => '2026-05-01', $ben->id => '2026-05-02', $cid->id => '2026-05-03']);
        $links = function (): array {
            preg_match_all('/<form[^>]*action="([^"]+\/active-status\/\d+)"/', $this->page($this->h), $m);

            return $m[1];
        };
        $this->assertCount(3, $links());

        foreach ([$ana, $ben] as $i => $employee) {
            $this->actingAs($this->h)->delete($links()[0], ['back_to' => 'missing-status'])->assertRedirect(self::PAGE);
            $this->assertSame('active', $this->statusOf($employee));
            $this->assertCount(2 - $i, $links(), 'the others can still be undone');
        }
        $this->assertSame('inactive', $this->statusOf($cid));
        $this->actingAs($this->h)->get('/employees');
        $this->assertSame([], $links(), 'gone after another page');
    }
}