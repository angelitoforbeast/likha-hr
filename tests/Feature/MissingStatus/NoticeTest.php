<?php

namespace Tests\Feature\MissingStatus;

use App\Models\EmployeeActiveStatus;
use Illuminate\Support\Facades\DB;

/** S-022.1: HR is told how many active employees have no employment status today. */
class NoticeTest extends MissingStatusTestCase
{
    public function test_s_022_1_1_count_and_notice(): void
    {
        $this->person('Ana Sample');
        $this->person('Ben Sample');

        foreach ([$this->c, $this->h] as $user) {
            foreach (['/dashboard', '/employees'] as $address) {
                $html = $this->actingAs($user)->get($address)->assertStatus(200)->getContent();
                $this->assertStringContainsString('id="navMissingStatusCount">2<', $html);
                $this->assertStringContainsString('2 active employees have no employment status.', $this->text($html));
                $this->assertMatchesRegularExpression('/<a [^>]*href="[^"]*\/employees\/missing-status"[^>]*>\s*Fix now/', $html);
            }
            // On the other pages the count only.
            $html = $this->actingAs($user)->get('/attendance-calendar')->assertStatus(200)->getContent();
            $this->assertStringContainsString('id="navMissingStatusCount">2<', $html);
            $this->assertStringNotContainsString('Fix now', $html);
        }
    }

    public function test_s_022_1_1_one_employee(): void
    {
        $this->person('Ana Sample');

        $this->actingAs($this->c)->get('/dashboard')->assertSee('1 active employee has no employment status.');
    }

    public function test_s_022_1_2_only_for_who_can_fix_it(): void
    {
        $this->person('Ana Sample');

        $this->allow($this->h, []);
        $this->assertNull($this->menuCount($this->h));
        $this->actingAs($this->h)->get('/dashboard')->assertStatus(200)->assertDontSee('no employment status')->assertDontSee('Missing Status');

        foreach ([['employment_status'], ['basic_information']] as $one) {
            $this->allow($this->h, $one);
            $this->assertSame(1, $this->menuCount($this->h), $one[0]);
        }

        // May edit, but may not open Employees: the button would lead nowhere.
        DB::table('feature_permissions')->where('role', 'hr_staff')->where('feature_key', 'nav_employees')->update(['can_view' => false]);
        $this->actingAs($this->h)->get('/dashboard')->assertStatus(200)->assertDontSee('no employment status')->assertDontSee('Missing Status');
    }

    public function test_s_022_1_3_who_counts(): void
    {
        $this->person('No rows');
        $this->statusRow($this->person('Ended yesterday'), '2026-09-01', '2026-12-28');
        $this->statusRow($this->person('Starts tomorrow'), '2026-12-30');
        $gap = $this->person('In a gap');
        $this->statusRow($gap, '2026-01-01', '2026-06-30');
        $this->statusRow($gap, '2027-01-01');

        $this->statusRow($this->person('Covered'), '2026-01-01', '2027-01-31');
        $this->statusRow($this->person('Ends today'), '2026-01-01', '2026-12-29');
        $this->statusRow($this->person('Starts today'), '2026-12-29');
        $this->person('Inactive', 'inactive');

        $this->assertSame(4, $this->menuCount($this->c));
        $text = $this->text($this->page($this->c));
        foreach (['No rows', 'Ended yesterday', 'Starts tomorrow', 'In a gap'] as $name) {
            $this->assertStringContainsString($name, $text);
        }
        foreach (['Covered', 'Ends today', 'Starts today', 'Inactive'] as $name) {
            $this->assertStringNotContainsString($name, $text);
        }
        $this->assertStringContainsString('Regular ended Dec 28, 2026', $text);
        $this->assertStringContainsString('Regular starts Dec 30, 2026', $text);
    }

    public function test_s_022_1_6_the_deactivate_button_of_the_list(): void
    {
        $ana = $this->person('Ana Sample');
        $this->activeRow($ana, '2026-01-05');
        $press = fn (string $action) => $this->actingAs($this->c)->post('/employees/bulk-action', ['employee_ids' => [$ana->id], 'action' => $action]);

        // The button changes the status column only; the count goes by the same column.
        $press('deactivate');
        $this->assertCount(1, $this->rowsOf('employee_active_statuses', $ana));
        $this->assertNull($this->menuCount($this->c));
        $this->assertNull($this->rowOf($this->page($this->c), $ana));

        // As it is today: the next change of the rows makes the person active again, and counted.
        EmployeeActiveStatus::syncEmployeeStatus($ana->id);
        $this->assertSame('active', $this->statusOf($ana));
        $this->assertSame(1, $this->menuCount($this->c));

        // Saved on this screen, the person stays inactive.
        $this->left($this->c, [$ana->id => '']);
        EmployeeActiveStatus::syncEmployeeStatus($ana->id);
        $this->assertSame('inactive', $this->statusOf($ana));
    }

    public function test_s_022_1_4_nobody_missing(): void
    {
        $this->assertNull($this->menuCount($this->c));
        $this->actingAs($this->c)->get('/dashboard')->assertDontSee('no employment status')->assertDontSee('Missing Status');
        $this->assertStringContainsString('Every active employee has an employment status.', $this->text($this->page($this->c)));
    }

    public function test_s_022_1_5_one_query_whatever_the_number(): void
    {
        $queries = function (string $address): array {
            $this->actingAs($this->c)->get($address); // whatever is made on a first visit
            DB::enableQueryLog();
            $this->actingAs($this->c)->get($address)->assertStatus(200);
            $log = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
            DB::flushQueryLog();

            return $log;
        };

        $this->person('Ana Sample');
        $dashboard = $queries('/dashboard');
        $screen = count($queries(self::PAGE));
        $this->assertCount(1, array_filter($dashboard, fn ($q) => str_contains($q, 'employee_status_history')));

        foreach (range(1, 30) as $i) {
            $this->statusRow($this->person("Person {$i}"), '2026-01-01', '2026-06-30');
        }
        $this->assertSame(31, $this->menuCount($this->c));
        $this->assertCount(count($dashboard), $queries('/dashboard'));
        // One more: the names of the ended statuses, loaded for all rows at once.
        $this->assertLessThanOrEqual($screen + 1, count($queries(self::PAGE)));
    }
}