<?php

namespace Tests\Feature\AmPm;

use App\Models\AuditLog;
use App\Models\ManusEditLog;
use App\Models\PayrollItem;
use App\Support\ClockTime;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestDox;

/** S-021.2 and S-021.3: what a person sees is AM/PM, what programs read stays 24-hour. */
class ShownTimesTest extends AmPmTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-14 19:05:09', 'Asia/Manila'));
        // Only MySQL has FIELD(), which the users page sorts with.
        DB::connection()->getPdo()->sqliteCreateFunction('FIELD', fn (...$v) => (int) array_search($v[0], array_slice($v, 1), true) + 1);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function page(string $url): string
    {
        return $this->actingAs($this->c)->get($url)->assertStatus(200)->getContent();
    }

    #[TestDox('S-021.2.1 no page shows a 24-hour time')]
    public function test_s_021_2_1_pages(): void
    {
        $this->saveAll($this->c, $this->e1, self::DR, ['time_out' => '19:30:12'])->assertStatus(200);
        $this->askFourTimes()->assertStatus(200);
        $this->liveDayPunches($this->w);
        $this->recompute(self::D, self::D);
        ManusEditLog::create(['datetime' => '2026-10-14 19:05:00', 'action' => 'EDIT', 'file' => 'a.php', 'what_changed' => 'text', 'purpose' => 'text']);
        $log = AuditLog::create([
            'user_id' => $this->c->id, 'action' => 'updated', 'auditable_type' => 'App\\Models\\Department', 'auditable_id' => 1,
            'old_values' => ['start_time' => '08:00:00', 'at' => '2026-10-14 08:00:00'], 'new_values' => ['start_time' => '19:00', 'at' => '2026-10-14T11:00:00.000000Z'],
        ]);
        (new \App\Services\PayrollService())->computePayroll($this->run);
        $item = PayrollItem::where('payroll_run_id', $this->run->id)->where('employee_id', $this->e1->id)->firstOrFail();

        $range = 'start_date=' . self::DR . '&end_date=' . self::D;
        $urls = [
            '/attendance-calendar?date_from=' . self::PERIOD_START . '&date_to=' . self::PERIOD_END . '&show_shift=1',
            "/attendance?{$range}", "/attendance/print?{$range}", '/approvals', '/employees', "/employees/{$this->e1->id}/edit",
            '/shifts', '/shifts/create', '/departments', '/import', '/audit-logs', "/audit-logs/{$log->id}", '/manus-edit-logs',
            '/payroll', "/payroll/{$this->run->id}", "/payroll/{$this->run->id}/payslip/{$item->id}", '/users', "/users/{$this->h->id}/edit", '/dashboard',
        ];
        foreach ($urls as $url) {
            $this->assertNoTwentyFourHourTimes($this->page($url), $url);
        }

        $seen = $this->seenText($this->page("/audit-logs/{$log->id}"));
        foreach (['8:00 AM', '7:00 PM', '2026-10-14 8:00 AM', '7:05:09 PM'] as $text) {
            $this->assertStringContainsString($text, $seen);
        }
        $payslip = $this->seenText($this->page("/payroll/{$this->run->id}/payslip/{$item->id}"));
        $this->assertStringContainsString('8:03 AM 12:00 PM 1:00 PM 7:30 PM', $payslip);
        $old = $this->seenText($this->page("/attendance?{$range}"));
        $this->assertStringContainsString('5:00 PM → 7:30:12 PM', $old, 'the hover text of an edited time');
    }

    #[TestDox('S-021.2.1 the payroll PDF says when it was made in AM/PM')]
    public function test_s_021_2_1_pdf_view(): void
    {
        $source = file_get_contents(resource_path('views/payroll/pdf.blade.php'));
        $this->assertDoesNotMatchRegularExpression('/[^gh]H:i/', $source);
        $this->assertStringContainsString('g:i A', $source);
    }

    #[TestDox('S-021.2.2 the print and the older page say "1:11 AM (next day)"')]
    public function test_s_021_2_2_next_day(): void
    {
        $this->liveDayPunches($this->w);
        $this->recompute(self::D, self::D);
        foreach (['/attendance', '/attendance/print'] as $page) {
            $seen = $this->seenText($this->page($page . '?start_date=' . self::D . '&end_date=' . self::D));
            $this->assertStringContainsString('11:12 AM', $seen, $page);
            $this->assertStringContainsString('1:11 AM (next day)', $seen, $page);
        }
    }

    #[TestDox('S-021.2.1 the edit history of the day window shows 5:00 PM, not 17:00:00')]
    public function test_s_021_2_1_edit_history(): void
    {
        $html = $this->calendar($this->c);
        $this->assertSame(1, preg_match('/const oldVal = (escHtml\(.*?\));\s*const newVal = (escHtml\(.*?\));/s', $html, $m));
        $this->assertSame(['5:00 PM', '7:30:12 PM', '(empty)', '120', 'Late shift'], $this->node(<<<JS
            const escHtml = t => String(t);
            const show = ov => {$m[1]};
            out = input.map(v => show({ old_value: v }));
            JS, ['17:00:00', '19:30:12', null, '120', 'Late shift']));
    }

    #[TestDox('S-021.2.3 the older page sorts a time column by the clock')]
    public function test_s_021_2_3_sorting(): void
    {
        $html = $this->page('/attendance?start_date=' . self::DR . '&end_date=' . self::DR);
        $this->assertStringContainsString('data-value="08:03:00"', $html, 'the cell keeps the 24-hour value, seconds included');
        $this->assertSame(1, preg_match('#/\* sort-value \*/(.*?)/\* /sort-value \*/#s', $html, $m));
        $this->assertSame(['', '08:03:00', '13:00:00', '17:00:00'], $this->node($m[1] . <<<'JS'
            const cell = time => ({ innerText: 'as shown', querySelector: s => s.includes('.time-cell') ? { dataset: { value: time } } : null });
            out = ['13:00:00', '', '08:03:00', '17:00:00'].map(cell).sort((a, b) => compareCells(a, b)).map(sortValue);
            const text = t => ({ innerText: t, querySelector: () => null });
            if (compareCells(text('9'), text('10')) >= 0 || compareCells(text('Ana'), text('Ben')) >= 0) throw new Error('the other columns sort as before');
            JS));
    }

    #[TestDox('S-021.2 the label turns stored times into AM/PM and leaves other text alone')]
    public function test_clock_time_label(): void
    {
        $cases = [
            '19:00' => '7:00 PM', '19:00:00' => '7:00 PM', '19:00:12' => '7:00:12 PM', '00:00' => '12:00 AM', '12:00' => '12:00 PM', '00:30' => '12:30 AM',
            '2026-10-05 19:00:00' => '2026-10-05 7:00 PM', '2026-10-05T11:00:00.000000Z' => '2026-10-05 7:00 PM',
            '120' => '120', 'Late shift' => 'Late shift', '25:00' => '25:00', '2026-10-05' => '2026-10-05', '' => '',
        ];
        foreach ($cases as $stored => $shown) {
            $this->assertSame($shown, ClockTime::label((string) $stored), "'{$stored}'");
        }
        $this->assertNull(ClockTime::label(null));
    }

    #[TestDox('S-021.3.1 the CSV, the punches address and the stored payroll breakdown keep 24-hour times')]
    public function test_s_021_3_1_programs(): void
    {
        $this->liveDayPunches($this->w);
        $this->recompute(self::D, self::D);
        $csv = $this->actingAs($this->c)->get('/attendance/export-csv?start_date=' . self::D . '&end_date=' . self::D)->assertStatus(200)->streamedContent();
        $this->assertStringContainsString('11:12,16:00,16:59,01:11', $csv);

        $punch = $this->getJson('/attendance/punches?employee_id=' . $this->e1->id . '&date=' . self::DR)->json('punches.3');
        $this->assertSame(['time' => '17:00:00', 'time_display' => '5:00:00 PM'], $punch);

        (new \App\Services\PayrollService())->computePayroll($this->run);
        $item = PayrollItem::where('payroll_run_id', $this->run->id)->where('employee_id', $this->e1->id)->firstOrFail();
        $row = collect($item->daily_breakdown)->firstWhere('date', self::DR);
        $this->assertSame(['08:03', '17:00'], [$row['time_in'], $row['time_out']]);
    }
}
