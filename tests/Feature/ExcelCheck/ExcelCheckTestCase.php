<?php

namespace Tests\Feature\ExcelCheck;

use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\User;
use App\Services\PayrollService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Payslip\PayslipTestCase;

/**
 * Fixtures of spec 023, on top of the payslip ones: the draft run for Nov 11-25, 2026, and
 * invented people who worked every day but the Sundays Nov 15 and 22: 13 days, 5,720.00 at
 * 440.00. The people of the older fixtures are inactive, so a run has only the ones a test adds.
 */
abstract class ExcelCheckTestCase extends PayslipTestCase
{
    protected const SUNDAYS = ['2026-11-15', '2026-11-22'];

    private int $nextId = 800;
    /** @var string[] */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-27 10:00:00');
        DB::table('employees')->update(['status' => 'inactive']);
    }

    protected function tearDown(): void
    {
        array_map(fn ($file) => @unlink($file), $this->files);
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * An employee who worked every day of the cutoff but the Sundays.
     *
     * @param array<string, int|null> $payable date => payable minutes instead of 480; null: no attendance
     */
    protected function worker(string $name, array $payable = [], float $rate = 440.0): Employee
    {
        $employee = $this->veteran((string) $this->nextId++, $name, $rate);
        DB::table('employees')->where('id', $employee->id)->update(['actual_name' => $name, 'full_name' => strtok($name, ' ')]);
        foreach (self::SUNDAYS as $sunday) {
            $this->restDay($employee, $sunday);
        }
        foreach (range(11, 25) as $day) {
            $date = "2026-11-{$day}";
            $minutes = array_key_exists($date, $payable) ? $payable[$date] : 480;
            if (!in_array($date, self::SUNDAYS, true) && $minutes !== null) {
                $this->storedDay($employee, $date, $minutes === 0 ? ['08:00', null, null, null] : ['08:00', '14:00', '15:00', '17:00'], $minutes, 0, 0, $this->lateLunch);
            }
        }

        return $employee->fresh();
    }

    protected function computeRun(?PayrollRun $run = null): void
    {
        (new PayrollService())->computePayroll($run ?? $this->nov);
    }

    protected function itemOf(Employee $employee): PayrollItem
    {
        return PayrollItem::where('payroll_run_id', $this->nov->id)->where('employee_id', $employee->id)->firstOrFail();
    }

    protected function ask(Employee $employee, string $date, string $field, string $value): void
    {
        $this->insert('attendance_change_requests', [
            'employee_id' => $employee->id, 'work_date' => $date, 'field' => $field, 'new_value' => $value, 'reason' => 'Example',
            'origin' => 'calendar', 'requested_by' => $this->h->id, 'status' => 'pending', 'pending_marker' => 1, 'version' => 1,
        ]);
    }

    /** Every date of the cutoff with full times, for the ATTENDANCE tab; $other replaces some. */
    protected function sheetDays(array $other = []): array
    {
        $days = [];
        foreach (range(11, 25) as $day) {
            $date = "2026-11-{$day}";
            $days[$date] = $other[$date] ?? (in_array($date, self::SUNDAYS, true) ? [[], 'Day off'] : [['8:00', '14:00', '15:00', '17:00'], null]);
        }

        return $days;
    }

    /* The upload */

    protected function path(PayrollXlsx|string $file): string
    {
        $path = tempnam(sys_get_temp_dir(), 'exc');
        $this->files[] = $path;
        if ($file instanceof PayrollXlsx) {
            return $file->save($path);
        }
        file_put_contents($path, $file);

        return $path;
    }

    protected function upload(PayrollXlsx|string $file, ?User $user = null, array $more = [], string $name = 'payroll.xlsx', ?PayrollRun $run = null): TestResponse
    {
        $run ??= $this->nov;

        return $this->actingAs($user ?? $this->c)->from("/payroll/{$run->id}/check-excel")
            ->post("/payroll/{$run->id}/check-excel", $more + ['excel' => new UploadedFile($this->path($file), $name, null, null, true)]);
    }

    /** The answer page as text. */
    protected function answer(PayrollXlsx $file, ?User $user = null, array $more = []): string
    {
        $response = $this->upload($file, $user, $more);
        $response->assertStatus(200);

        return $this->text($response->getContent());
    }

    /** What was read from the Excel, as the page gives it back encrypted. */
    protected function readBack(TestResponse $response): string
    {
        $this->assertSame(1, preg_match('/name="read" value="([^"]+)"/', $response->getContent(), $m), 'the page does not carry what was read');

        return $m[1];
    }

    protected function again(string $read, array $more = [], ?User $user = null, ?PayrollRun $run = null): TestResponse
    {
        $run ??= $this->nov;

        return $this->actingAs($user ?? $this->c)->from("/payroll/{$run->id}/check-excel")
            ->post("/payroll/{$run->id}/check-excel", $more + ['read' => $read]);
    }

    protected function refusal(TestResponse $response): string
    {
        $response->assertRedirect("/payroll/{$this->nov->id}/check-excel");

        return implode(' ', session('errors')?->all() ?? []);
    }

    /** The text of one person's card. */
    protected function card(string $html, Employee $employee): string
    {
        $found = preg_match('/<section[^>]*id="person-' . $employee->id . '".*?<\/section>/s', $html, $m);
        $this->assertSame(1, $found, 'no card for ' . $employee->display_name);

        return $this->text($m[0]);
    }

    protected function part(string $html, string $id): string
    {
        $found = preg_match('/<(section|details)[^>]*id="' . $id . '".*?<\/\1>/s', $html, $m);
        $this->assertSame(1, $found, "no part {$id}");

        return $this->text($m[0]);
    }

    protected function permission(string $role, string $key, bool $on): void
    {
        DB::table('feature_permissions')->where('role', $role)->where('feature_key', $key)->update(['can_view' => $on]);
    }
}
