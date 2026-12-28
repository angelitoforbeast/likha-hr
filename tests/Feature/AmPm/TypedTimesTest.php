<?php

namespace Tests\Feature\AmPm;

use App\Models\AttendanceOverride;
use App\Models\Employee;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/** S-021.1: a typed 7:00 PM goes through the pages' own save scripts and stores what 19:00 stored. */
class TypedTimesTest extends AmPmTestCase
{
    /** What the boxes, the page and the fetch stand for in every script below. */
    private const PAGE = <<<'JS'
        const posted = [];
        global.fetch = (url, options) => { posted.push([url.replace(/^https?:\/\/[^/]+/, ''), JSON.parse(options.body)]); return new Promise(() => {}); };
        const messages = [];
        let modalHasChanges = false;
        function flashMessage(el, text) { messages.push(text); }
        function requestMessage(text) { messages.push(text); }

        JS;

    public static function fields(): array
    {
        return ['time in' => ['time_in'], 'lunch out' => ['lunch_out'], 'lunch in' => ['lunch_in'], 'time out' => ['time_out']];
    }

    /** Opens the day window with $raw times, types $typed (field => text) and presses Save All. */
    private function saveAllInPage(string $html, Employee $employee, string $date, array $raw, array $typed): array
    {
        return $this->node(self::PAGE . 'const currentTd = new El("td"); const fieldsToClear = new Set();' . "\n"
            . $this->pageFunction($html, 'setTimeInputValue') . $this->pageFunction($html, 'saveAllChanges') . <<<'JS'
            ['dSaveAllMsg', 'dSaveAllBtn', 'dSaveAllReason'].forEach(id => page.add(id));
            page.byId.dSaveAllReason.value = 'Corrected with the logbook';
            Object.assign(currentTd.dataset, { employeeId: input.employee, date: input.date });
            ['time_in', 'lunch_out', 'lunch_in', 'time_out'].forEach(f => { page.box('dInput_' + f); setTimeInputValue('dInput_' + f, input.raw[f] || ''); });
            Object.entries(input.typed).forEach(([f, text]) => page.type(page.byId['dInput_' + f], text));
            saveAllChanges();
            out = { posted, messages };
            JS, ['employee' => $employee->id, 'date' => $date, 'raw' => (object) $raw, 'typed' => (object) $typed]);
    }

    /** The day row and the logged changes of an employee, without ids. */
    private function stored(Employee $employee, string $date): array
    {
        $day = array_diff_key($this->day($employee, $date) ?? [], array_flip(['id', 'employee_id', 'created_at', 'updated_at']));
        $log = AttendanceOverride::where('employee_id', $employee->id)->orderBy('id')->get(['field', 'old_value', 'new_value'])->toArray();

        return [$day, $log];
    }

    #[TestDox('S-021.1.5 day window: 7:00 PM in any of the four boxes stores the day that 19:00 stored')]
    #[DataProvider('fields')]
    public function test_s_021_1_5_day_window(string $field): void
    {
        $this->punchedDay($this->e2, self::DR, ['08:03:00', '12:00:00', '13:00:00', '17:00:00']);
        $raw = ['time_in' => '08:03:00', 'lunch_out' => '12:00:00', 'lunch_in' => '13:00:00', 'time_out' => '17:00:00'];

        $page = $this->saveAllInPage($this->calendar($this->c), $this->e1, self::DR, $raw, [$field => '7:00 PM']);
        $this->assertSame('/attendance-calendar/save-all', $page['posted'][0][0]);
        $this->assertSame([$field => '19:00'] + $raw, array_intersect_key([$field => $page['posted'][0][1][$field]] + $page['posted'][0][1], $raw));

        $this->actingAs($this->c)->postJson($page['posted'][0][0], $page['posted'][0][1])->assertStatus(200);
        $this->saveAll($this->c, $this->e2, self::DR, [$field => '19:00'] + $raw)->assertStatus(200);
        $this->assertSame($this->stored($this->e2, self::DR), $this->stored($this->e1, self::DR));
    }

    #[TestDox('S-021.1.6 day window: saving the time out keeps the seconds of the other punches and logs only the time out')]
    public function test_s_021_1_6_untouched_seconds(): void
    {
        $this->punchedDay($this->e2, self::DX, ['07:58:12', '12:01:44', '12:59:07', '17:03:31']);
        $html = $this->calendar($this->c);
        $raw = ['time_in' => '07:58:12', 'lunch_out' => '12:01:44', 'lunch_in' => '12:59:07', 'time_out' => '17:03:31'];

        $page = $this->saveAllInPage($html, $this->e2, self::DX, $raw, ['time_out' => '7:00 PM']);
        $this->actingAs($this->c)->postJson($page['posted'][0][0], $page['posted'][0][1])->assertStatus(200);
        [$day, $log] = $this->stored($this->e2, self::DX);
        $this->assertSame(
            [self::DX . ' 07:58:12', self::DX . ' 12:01:44', self::DX . ' 12:59:07', self::DX . ' 19:00:00'],
            [$day['time_in'], $day['lunch_out'], $day['lunch_in'], $day['time_out']]
        );
        $this->assertSame([['field' => 'time_out', 'old_value' => '17:03:31', 'new_value' => '19:00:00']], $log);

        // Nothing typed, or typed as it is shown: nothing to save.
        $raw['time_out'] = '19:00:00';
        $page = $this->saveAllInPage($html, $this->e2, self::DX, $raw, ['time_in' => '7:58 am']);
        $this->assertSame($raw, array_intersect_key($page['posted'][0][1], $raw));
        $this->postJson($page['posted'][0][0], $page['posted'][0][1])->assertStatus(200);
        $this->assertSame([$day, $log], $this->stored($this->e2, self::DX));
    }

    #[TestDox('S-021.1.3 day window: nothing is sent while a time is unclear')]
    public function test_s_021_1_3_day_window_waits(): void
    {
        $page = $this->saveAllInPage($this->calendar($this->c), $this->e1, self::DR, [], ['time_out' => '7:00']);
        $this->assertSame([], $page['posted']);
        $this->assertCount(1, $page['messages']);
        $this->assertStringContainsString('AM or PM', $page['messages'][0]);
    }

    #[TestDox('S-021.1.7 day window: a time out typed as 1:11 AM is stored on the next date, noon and midnight as they are')]
    public function test_s_021_1_7_overnight_time_out(): void
    {
        $this->punches($this->w, array_map(fn ($t) => self::D . ' ' . $t, self::LIVE_DAY));
        $this->recompute(self::D, self::D);
        $raw = ['time_in' => '11:12:00', 'lunch_out' => '16:00:00', 'lunch_in' => '16:59:00'];

        foreach (['1:11 AM' => '01:11:00', '12:00 AM' => '00:00:00', '12:30am' => '00:30:00'] as $typed => $time) {
            $page = $this->saveAllInPage($this->calendar($this->c), $this->w, self::D, $raw, ['time_out' => $typed]);
            $this->actingAs($this->c)->postJson($page['posted'][0][0], $page['posted'][0][1])->assertStatus(200);
            $this->assertSame(self::D1 . ' ' . $time, $this->day($this->w, self::D)['time_out'], $typed);
        }

        $page = $this->saveAllInPage($this->calendar($this->c), $this->e1, self::DR, [], ['lunch_out' => '12:00 PM']);
        $this->actingAs($this->c)->postJson($page['posted'][0][0], $page['posted'][0][1])->assertStatus(200);
        $this->assertSame(self::DR . ' 12:00:00', $this->day($this->e1, self::DR)['lunch_out']);
    }

    #[TestDox('S-021.1.5 bulk: 7:00 PM in any of the four boxes is sent as 19:00 and stores the same')]
    #[DataProvider('fields')]
    public function test_s_021_1_5_bulk(string $field): void
    {
        $sent = $this->node(self::PAGE . $this->pageFunction($this->calendar($this->c), 'doBulkSetTimes') . <<<'JS'
            const ids = { time_in: 'bulkTimeIn', lunch_out: 'bulkLunchOut', lunch_in: 'bulkLunchIn', time_out: 'bulkTimeOut' };
            Object.values(ids).forEach(id => page.box(id));
            page.add('bulkResult');
            let sent = [];
            function sendBulkAction(action, label, extras) { sent.push([action, extras]); }
            page.type(page.byId[ids[input]], '7');
            doBulkSetTimes();
            const early = sent.length;
            page.type(page.byId[ids[input]], '7:00 PM');
            doBulkSetTimes();
            out = [early, sent];
            JS, $field);
        $this->assertSame(0, $sent[0], 'nothing is sent while the time is unclear');
        $expected = array_merge(array_fill_keys(['time_in', 'lunch_out', 'lunch_in', 'time_out'], null), [$field => '19:00']);
        $this->assertSame([['set_times', $expected]], $sent[1]);

        $post = fn (Employee $e, array $times) => $this->actingAs($this->c)->postJson('/attendance-calendar/bulk-action', [
            'date' => self::DN, 'employee_ids' => [$e->id], 'action' => 'set_times', 'reason' => self::REASON,
        ] + $times)->assertStatus(200);
        $post($this->e1, $sent[1][0][1]);
        $post($this->e2, [$field => '19:00']);
        $this->assertSame($this->stored($this->e2, self::DN), $this->stored($this->e1, self::DN));
        $this->assertSame(self::DN . ' 19:00:00', $this->day($this->e1, self::DN)[$field]);
    }

    #[TestDox('S-021.1.5 the older Attendance page: 7:00 PM in any field is sent as 19:00; an unclear time is not sent')]
    #[DataProvider('fields')]
    public function test_s_021_1_5_older_page(string $field): void
    {
        $html = $this->actingAs($this->c)->get('/attendance?start_date=' . self::DR . '&end_date=' . self::DR)->assertStatus(200)->getContent();
        $from = strpos($html, '// ========== SAVE OVERRIDE');
        $to = strpos($html, '// A change stored as a request (or nothing to change)');
        $this->assertTrue($from !== false && $to !== false);
        $dayId = $this->day($this->e1, self::DR)['id'];

        $sent = $this->node(self::PAGE . <<<'JS'
            const csrfToken = 'token';
            const sent = [];
            function saveOverride(dayId, field, newValue, reason) { sent.push({ attendance_day_id: dayId, field, new_value: newValue || null, reason }); }
            ['override-day-id', 'override-field', 'override-clear', 'override-reason', 'override-error', 'override-save'].forEach(id => page.add(id));
            page.box('override-new-value');

            JS . substr($html, $from, $to - $from) . <<<'JS'

            page.byId['override-day-id'].value = input.day;
            page.byId['override-field'].value = input.field;
            page.byId['override-reason'].value = 'Corrected with the logbook';
            const box = page.byId['override-new-value'];
            TimeBox.set(box, '08:03:27');
            page.byId['override-save'].click();
            page.type(box, '7:00');
            page.byId['override-save'].click();
            const waited = sent.length === 1;
            page.type(box, '7:00 PM');
            page.byId['override-save'].click();
            page.type(box, '7');
            page.byId['override-clear'].checked = true;
            page.byId['override-save'].click();
            out = [waited, sent];
            JS, ['day' => $dayId, 'field' => $field]);

        $this->assertTrue($sent[0], 'nothing is sent while the time is unclear');
        $this->assertSame(['08:03:27', '19:00', null], array_column($sent[1], 'new_value'));

        $this->punchedDay($this->e2, self::DR, ['08:03:00', '12:00:00', '13:00:00', '17:00:00']);
        $this->postJson('/attendance/override', $sent[1][1])->assertStatus(200);
        $this->postJson('/attendance/override', ['attendance_day_id' => $this->day($this->e2, self::DR)['id'], 'new_value' => '19:00'] + $sent[1][1])->assertStatus(200);
        $this->assertSame($this->stored($this->e2, self::DR), $this->stored($this->e1, self::DR));
    }

    #[TestDox('S-021.1.5 changing a waiting request: 7:00 PM in any field is asked as 19:00')]
    #[DataProvider('fields')]
    public function test_s_021_1_5_change_request(string $field): void
    {
        $this->askFourTimes()->assertStatus(200);
        $row = collect($this->pending($this->e1, self::DN))->firstWhere('field', $field);
        $id = is_array($row) ? $row['id'] : $row->id;

        $sent = $this->node(<<<'JS'
            const messages = [], posted = [];
            const currentTd = new El('td');
            function requestMessage(text) { messages.push(text); }
            function requestPost(url, body) { posted.push([url.replace(/^https?:\/\/[^/]+/, ''), body]); return new Promise(() => {}); }

            JS . $this->pageFunction($this->calendar($this->h), 'changeRequest') . <<<'JS'
            page.box('dInput_' + input.field);
            page.add('dSaveAllReason').value = 'Itinama ang oras';
            page.type(page.byId['dInput_' + input.field], '7');
            changeRequest(input.id, input.field);
            const waited = posted.length === 0 && messages.length === 1;
            page.type(page.byId['dInput_' + input.field], '7:00 PM');
            changeRequest(input.id, input.field);
            out = [waited, posted];
            JS, ['id' => $id, 'field' => $field]);
        $this->assertTrue($sent[0], 'nothing is sent while the time is unclear');
        $this->assertSame([["/attendance-requests/{$id}/change", ['new_value' => '19:00', 'reason' => 'Itinama ang oras']]], $sent[1]);

        $this->actingAs($this->h)->postJson($sent[1][0][0], $sent[1][0][1])->assertStatus(200);
        $this->assertDatabaseHas('attendance_change_requests', ['id' => $id, 'new_value' => '19:00:00', 'status' => 'pending']);
    }

    #[TestDox('S-021.1.8 the server takes 24-hour times only, as before')]
    public function test_s_021_1_8_server_rules(): void
    {
        $this->actingAs($this->c);
        $dayId = $this->day($this->e1, self::DR)['id'];
        foreach (['7:00 PM', '7pm', '7', '24:00'] as $text) {
            $this->saveAll($this->c, $this->e1, self::DR, ['time_out' => $text])->assertStatus(422);
            $this->postJson('/attendance/override', ['attendance_day_id' => $dayId, 'field' => 'time_out', 'new_value' => $text, 'reason' => self::REASON])->assertStatus(422);
            $this->postJson('/attendance-calendar/override-time', ['attendance_day_id' => $dayId, 'employee_id' => $this->e1->id, 'date' => self::DR, 'field' => 'time_out', 'new_value' => $text, 'reason' => self::REASON])->assertStatus(422);
            $this->postJson('/attendance-calendar/bulk-action', ['date' => self::DR, 'employee_ids' => [$this->e1->id], 'action' => 'set_times', 'time_out' => $text, 'reason' => self::REASON])->assertStatus(422);
            $this->postJson('/shifts', ['name' => 'X', 'start_time' => $text])->assertStatus(422)->assertJsonPath('errors.start_time.0', 'Type a time like 7:00 PM.');
        }
        $this->assertSame(self::DR . ' 17:00:00', $this->day($this->e1, self::DR)['time_out']);
    }

    #[TestDox('S-021.1 no page has a time box that follows the browser language, and every page with a time box loads it')]
    public function test_no_browser_time_inputs(): void
    {
        $with = [];
        foreach (\Illuminate\Support\Facades\File::allFiles(resource_path('views')) as $file) {
            $source = $file->getContents();
            $this->assertDoesNotMatchRegularExpression('/type="(time|datetime-local)"/', $source, $file->getRelativePathname());
            if (preg_match('/<input[^>]*\sdata-time-box\b/s', $source)) {
                $this->assertStringContainsString("@include('partials.time-box')", $source, $file->getRelativePathname());
                $with[] = str_replace('\\', '/', $file->getRelativePathname());
            }
        }
        sort($with);
        $this->assertSame(['attendance-calendar/index.blade.php', 'attendance/index.blade.php', 'shifts/form.blade.php'], $with);
    }
}
