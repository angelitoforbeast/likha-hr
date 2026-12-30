<?php

namespace Tests\Feature\Payslip;

use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Shift;
use App\Services\PayrollMinutes;
use App\Services\PayrollService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Approvals\ApprovalsTestCase;

/**
 * Fixtures of spec 017, on top of the Approvals ones: a draft run for Nov 11–25, 2026, a
 * shift with lunch from 14:00 to 15:00, and "Employee A" whose shift, 440.00 rate,
 * and active status all start on Nov 18.
 *
 * compare() computes an employee with the calculation of 66a7bd1 and with the present one,
 * and checks on every call that the values calculated are the values saved, and that the
 * payslip's lines add up to what was deducted. With SPEC017_TABLE=<file> in the
 * environment, it also writes the before-and-after table of the result there.
 */
abstract class PayslipTestCase extends ApprovalsTestCase
{
    protected const START = '2026-11-18';
    protected const FULL_DAY = ['08:00:00', '14:00:00', '15:00:00', '17:00:00'];
    protected const WORKED_WARNING = 'Worked before start date (Nov 18). Check the start date.';
    protected const PUNCH_WARNING = 'Punches before start date (Nov 18). Check the start date or the missing punches.';
    protected const OVERTIME_WARNING = 'Approved overtime before start date (Nov 18). Check the start date.';

    protected const SIL_WARNING = 'SIL before start date (Nov 18) is not paid. Check the start date.';
    protected const HOLIDAY_WARNING = 'Holiday before start date (Nov 18) is not paid. Check the start date.';

    protected PayrollRun $nov;
    protected Shift $lateLunch;
    protected Employee $a;

    protected function setUp(): void
    {
        parent::setUp();
        // The output of payroll:compare is read back with Artisan::output().
        $this->withoutMockingConsoleOutput();

        $this->nov = PayrollRun::create([
            'cutoff_start' => '2026-11-11', 'cutoff_end' => '2026-11-25', 'created_by' => $this->c->id, 'status' => 'draft',
        ]);
        $this->lateLunch = Shift::create([
            'name' => 'Late lunch', 'start_time' => '08:00:00', 'end_time' => '17:00:00',
            'lunch_start' => '14:00:00', 'lunch_end' => '15:00:00', 'required_work_minutes' => 480,
        ]);
        $this->a = $this->hire('950', 'Employee A');
    }

    /* ── Records ── */

    /**
     * An employee whose active status, rate and shift start on $start. The employment status covers
     * the whole year, so the cases of spec 017 before the start date stay paid (spec 024).
     */
    protected function hire(string $zktecoId, string $name, string $start = self::START, float $rate = 440.00): Employee
    {
        $employee = Employee::create(['zkteco_id' => $zktecoId, 'full_name' => $name, 'status' => 'active']);
        $this->rate($employee, $rate, $start);
        $this->insert('employee_shift_assignments', ['employee_id' => $employee->id, 'shift_id' => $this->lateLunch->id, 'effective_date' => $start]);
        $this->insert('employee_status_history', [
            'employee_id' => $employee->id, 'employment_status_id' => DB::table('employment_statuses')->value('id'), 'effective_from' => '2026-01-01',
        ]);
        $this->activeFrom($employee, $start);

        return $employee->fresh();
    }

    /** An employee with a shift and a rate since January and no start date: payroll as before spec 017. */
    protected function veteran(string $zktecoId, string $name, float $rate = 440.00): Employee
    {
        $employee = $this->hire($zktecoId, $name, '2026-01-05', $rate);
        DB::table('employee_active_statuses')->where('employee_id', $employee->id)->delete();

        return $employee;
    }

    protected function activeFrom(Employee $employee, string $from, string $status = 'active', ?string $until = null): int
    {
        return $this->insert('employee_active_statuses', [
            'employee_id' => $employee->id, 'status' => $status, 'effective_from' => $from, 'effective_until' => $until,
        ]);
    }

    protected function moveStart(Employee $employee, string $from): void
    {
        DB::table('employee_active_statuses')->where('employee_id', $employee->id)->update(['effective_from' => $from]);
    }

    protected function rate(Employee $employee, float $rate, string $from, ?string $until = null): int
    {
        return $this->insert('employee_rates', [
            'employee_id' => $employee->id, 'daily_rate' => $rate, 'effective_date' => $from, 'effective_until' => $until,
            'status' => 'approved', 'approved_marker' => 1,
        ]);
    }

    /** Makes the employee's only shift start on $from (no shift at all with null). */
    protected function shiftFrom(Employee $employee, ?Shift $shift, string $from = '2026-01-05'): void
    {
        DB::table('employee_shift_assignments')->where('employee_id', $employee->id)->delete();
        if ($shift) {
            $this->insert('employee_shift_assignments', ['employee_id' => $employee->id, 'shift_id' => $shift->id, 'effective_date' => $from]);
        }
    }

    /**
     * A shift without a lunch. The shifts table and its form always ask for one, but the
     * attendance compute has a rule for a shift without it, so the two columns are made
     * nullable here (in the test's own transaction only).
     */
    protected function shiftWithoutLunch(string $start = '08:00:00', string $end = '16:00:00'): Shift
    {
        $lunches = DB::table('shifts')->get(['id', 'lunch_start', 'lunch_end']);
        foreach (['lunch_start', 'lunch_end'] as $column) {
            Schema::dropColumns('shifts', $column);
            Schema::table('shifts', fn ($table) => $table->time($column)->nullable());
        }
        foreach ($lunches as $lunch) {
            DB::table('shifts')->where('id', $lunch->id)->update(['lunch_start' => $lunch->lunch_start, 'lunch_end' => $lunch->lunch_end]);
        }

        return Shift::create(['name' => 'No lunch', 'start_time' => $start, 'end_time' => $end, 'required_work_minutes' => 480]);
    }

    protected function restDay(Employee $employee, string $date): void
    {
        $this->insert('day_offs', ['employee_id' => $employee->id, 'off_date' => $date, 'type' => 'day_off']);
    }

    protected function holiday(string $date, string $type): void
    {
        $this->insert('holidays', ['date' => $date, 'name' => 'Made-up Holiday', 'type' => $type, 'recurring' => false]);
    }

    protected function holidayEligible(Employee $employee, bool $eligible): void
    {
        $status = $this->insert('employment_statuses', ['name' => 'Status ' . uniqid(), 'holiday_eligible' => $eligible]);
        DB::table('employee_status_history')->where('employee_id', $employee->id)
            ->update(['employment_status_id' => $status, 'effective_from' => '2026-01-01']);
    }

    protected function sil(Employee $employee, string $date, float $days = 1.0): void
    {
        $this->insert('sil_applications', ['employee_id' => $employee->id, 'sil_date' => $date, 'days' => $days, 'reason' => 'Private reason']);
    }

    protected function benefit(Employee $employee, string $type, float $amount): void
    {
        $this->insert('employee_benefits', [
            'employee_id' => $employee->id, 'benefit_type_id' => DB::table('benefit_types')->where('name', $type)->value('id'),
            'is_eligible' => true, 'amount' => $amount, 'effective_from' => '2026-01-01',
        ]);
    }

    /** One row of the employee's adjustments for the November cutoff (spec 010). */
    protected function adjustment(Employee $employee, float $amount, ?string $name = null, ?string $notes = null): int
    {
        return $this->insert('payroll_adjustments', [
            'employee_id' => $employee->id, 'cutoff_start' => '2026-11-11', 'cutoff_end' => '2026-11-25',
            'name' => $name, 'amount' => $amount, 'notes' => $notes,
        ]);
    }

    protected function approveOvertime(Employee $employee, string $date, int $minutes): void
    {
        $changed = DB::table('attendance_days')->where('employee_id', $employee->id)->whereDate('work_date', $date)
            ->update(['approved_overtime_minutes' => $minutes]);
        $this->assertSame(1, $changed, "no attendance day on {$date}");
    }

    /** A stored attendance day with exactly these values ('H:i' or null: in, lunch out, lunch in, out). */
    protected function storedDay(Employee $employee, string $date, array $times, int $payable, int $late = 0, int $early = 0, ?Shift $shift = null): void
    {
        $at = fn (?string $time) => $time ? "{$date} {$time}:00" : null;
        $this->insert('attendance_days', [
            'employee_id' => $employee->id, 'work_date' => $date, 'shift_id' => $shift?->id,
            'time_in' => $at($times[0]), 'lunch_out' => $at($times[1]), 'lunch_in' => $at($times[2]), 'time_out' => $at($times[3]),
            'computed_work_minutes' => $payable, 'payable_work_minutes' => $payable,
            'computed_late_minutes' => $late, 'computed_early_minutes' => $early,
        ]);
    }

    protected function insert(string $table, array $row): int
    {
        return (int) DB::table($table)->insertGetId($row + ['created_at' => '2026-11-01 09:00:00', 'updated_at' => '2026-11-01 09:00:00']);
    }

    /** The days of example 1.1: one punch on Nov 16, the Nov 18 times, full days Nov 19–24, Nov 25 off. */
    protected function exampleDays(Employee $employee): void
    {
        $this->punchedDay($employee, '2026-11-16', ['10:27:00']);
        $this->punchedDay($employee, '2026-11-18', ['08:00:00', '12:56:00', '15:12:00', '17:00:00']);
        foreach (range(19, 24) as $day) {
            $this->punchedDay($employee, "2026-11-{$day}", self::FULL_DAY);
        }
        $this->restDay($employee, '2026-11-25');
    }

    /* ── Computing ── */

    /** The item the present calculation saves for an employee, checked against what it calculates. */
    protected function item(Employee $employee, ?PayrollRun $run = null): ?PayrollItem
    {
        $run ??= $this->nov;
        $calculated = (new PayrollService())->calculateRun($run)[$employee->id] ?? null;
        (new PayrollService())->computePayroll($run);
        $saved = PayrollItem::where('payroll_run_id', $run->id)->where('employee_id', $employee->id)->first();

        $this->assertSame($calculated === null, $saved === null);
        if ($saved) {
            $unsaved = new PayrollItem($calculated);
            foreach (array_keys($calculated) as $field) {
                $this->assertSame(json_encode($unsaved->{$field}), json_encode($saved->{$field}), "the {$field} saved is not the one calculated");
            }
            $this->assertLinesAddUp($saved);
            [$code, $output] = $this->compareCommand($run->id);
            $this->assertSame(0, $code);
            $this->assertStringNotContainsString('Employee ', $output, 'what is saved must have no difference from what is calculated');
        }

        return $saved;
    }

    /** @return array{0: int, 1: string} the exit code and the output of payroll:compare */
    protected function compareCommand(int|string $run): array
    {
        $code = Artisan::call('payroll:compare', ['run' => $run]);

        return [$code, trim(str_replace("\r\n", "\n", Artisan::output()))];
    }

    /** The item the calculation of 66a7bd1 saves, through a run that is then removed. */
    protected function oldItem(Employee $employee, ?PayrollRun $run = null): ?PayrollItem
    {
        $run ??= $this->nov;
        $scratch = PayrollRun::create([
            'cutoff_start' => $run->cutoff_start, 'cutoff_end' => $run->cutoff_end, 'created_by' => $this->c->id, 'status' => 'draft',
        ]);
        (new PayrollServiceBefore017())->computePayroll($scratch);
        $item = PayrollItem::where('payroll_run_id', $scratch->id)->where('employee_id', $employee->id)->first();
        PayrollItem::where('payroll_run_id', $scratch->id)->delete();
        $scratch->delete();

        return $item;
    }

    /** @return array{0: PayrollItem, 1: PayrollItem} the old and the new item of an employee */
    protected function compare(Employee $employee, string $label = ''): array
    {
        $old = $this->oldItem($employee);
        $new = $this->item($employee);
        $this->assertNotNull($old);
        $this->assertNotNull($new);
        $this->tableRow($label, $old, $new);

        return [$old, $new];
    }

    /** Every stored amount that is pay is the same in both items. */
    protected function assertSamePay(PayrollItem $old, PayrollItem $new, string $message = ''): void
    {
        foreach (['base_pay', 'ot_pay', 'total_earnings', 'total_deductions', 'gross_pay', 'adjustments', 'final_pay'] as $field) {
            $this->assertSame($old->{$field}, $new->{$field}, trim("{$message} {$field}"));
        }
    }

    /**
     * The values of a calculation before spec 027 with the holiday pay of 027 on the dates given
     * (date => the whole day's rate): the amount in the holiday detail, the earnings line, and
     * the totals. A rest day had no row in the detail before. Nothing else is touched.
     *
     * @param array<string, float> $wholeDays
     */
    protected function withWholeHolidayPay(array $values, array $wholeDays): array
    {
        foreach ($wholeDays as $date => $rate) {
            $detail = array_column($values['holiday_earnings_detail'], null, 'date');
            $more = $rate - (float) ($detail[$date]['guaranteed'] ?? 0);
            $day = collect($values['daily_breakdown'])->firstWhere('date', $date);
            $detail[$date] ??= [
                'date' => $date, 'holiday_name' => 'Made-up Holiday', 'holiday_type' => 'regular', 'rate' => $rate, 'guaranteed' => null,
                'hours_worked' => $day['hours'],
                'hours_required' => round(Employee::find($values['employee_id'])->getShiftForDate($date)->required_work_minutes / 60, 2),
            ];
            $detail[$date]['guaranteed'] = $rate;
            ksort($detail);
            $values['holiday_earnings_detail'] = array_values($detail);

            $line = array_search('Regular Holiday Pay (Double Pay Premium)', array_column($values['earnings_breakdown'], 'name'), true);
            $this->assertNotFalse($line, "no holiday line for {$date}");
            $values['earnings_breakdown'][$line]['amount'] = round($values['earnings_breakdown'][$line]['amount'] + $more, 2);
            foreach (['total_earnings', 'final_pay'] as $total) {
                $values[$total] = round($values[$total] + $more, 2);
            }
        }

        return $values;
    }

    /** The lines add up, in cents, to the stored deductions; the minutes agree with the table's rows. */
    protected function assertLinesAddUp(PayrollItem $item, string $message = ''): void
    {
        $minutes = PayrollMinutes::of($item);
        $cents = fn ($amount) => (int) round($amount * 100);
        $this->assertSame(
            $cents($item->late_deduction) + $cents($item->early_deduction),
            array_sum(array_map(fn ($line) => $cents($line['amount']), $minutes->lines())),
            trim("{$message} the deduction lines do not add up to the stored deductions")
        );
        $this->assertSame(
            (int) $item->total_late_minutes + (int) $item->total_early_minutes,
            $minutes->late + $minutes->undertime + $minutes->missing,
            $message
        );

        if ($minutes->split) {
            $sum = ['late' => 0, 'undertime' => 0, 'missing' => 0];
            foreach ($item->daily_breakdown as $row) {
                if (in_array($row['type'], ['holiday', 'rest_day', 'rest_day_worked'], true)) {
                    continue;
                }
                $shown = $minutes->row($row);
                foreach (array_keys($sum) as $kind) {
                    $sum[$kind] += $shown[$kind];
                }
                $this->assertSame($row['late'] + $row['early'] + $row['undertime'], array_sum($shown), "{$message} {$row['date']}");
            }
            $this->assertSame(['late' => $minutes->late, 'undertime' => $minutes->undertime, 'missing' => $minutes->missing], $sum, $message);
        }
    }

    /* ── Reads ── */

    protected function row(PayrollItem $item, string $date): array
    {
        $row = collect($item->daily_breakdown)->firstWhere('date', $date);
        $this->assertNotNull($row, "no row for {$date}");

        return $row;
    }

    /** @return array<string, string> date => type of every row */
    protected function types(PayrollItem $item): array
    {
        return collect($item->daily_breakdown)->pluck('type', 'date')->all();
    }

    /** The lines of an item as "label amount", as the payslip shows them. */
    protected function lines(PayrollItem $item): array
    {
        return array_map(fn ($line) => $line['label'] . ' ' . number_format($line['amount'], 2), PayrollMinutes::of($item)->lines());
    }

    protected function payslipHtml(PayrollItem $item): string
    {
        return $this->actingAs($this->c)->get("/payroll/{$item->payroll_run_id}/payslip/{$item->id}")->assertStatus(200)->getContent();
    }

    protected function payslip(PayrollItem $item): string
    {
        return $this->text($this->payslipHtml($item));
    }

    /** The text of one row of the payslip's daily table. */
    protected function payslipRow(PayrollItem $item, string $date): string
    {
        $label = date('M d', strtotime($date));
        $found = preg_match_all('/<tr[^>]*>\s*<td[^>]*>' . $label . '<\/td>.*?<\/tr>/s', $this->payslipHtml($item), $m);
        $this->assertGreaterThan(0, $found, "no table row for {$date}");

        return $this->text($m[0][0]);
    }

    /** The queries that are not a plain read. SQLite reads the columns of a table with a pragma. */
    protected function writes(array $queries): array
    {
        return array_values(array_filter($queries, fn ($sql) => !preg_match('/^\s*(select\b|pragma table_info\()/i', $sql)));
    }

    /** The text of a page without tags, one space between words. */
    protected function text(string $html): string
    {
        $html = preg_replace('/<(script|style)\b.*?<\/\1>/s', ' ', $html);

        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5)));
    }

    /** Every row of every table, to prove that nothing was written. */
    protected function wholeDatabase(): array
    {
        return collect(DB::select("select name from sqlite_master where type = 'table' order by name"))
            ->mapWithKeys(fn ($table) => [$table->name => DB::table($table->name)->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
    }

    private function tableRow(string $label, PayrollItem $old, PayrollItem $new): void
    {
        $file = getenv('SPEC017_TABLE');
        if (!$file) {
            return;
        }
        $cells = fn (PayrollItem $item, array $minutes) => implode(' | ', [
            $item->required_mandays, $item->days_worked, $item->absent_days, ...$minutes,
            $item->absence_deduction, number_format((float) $item->late_deduction + (float) $item->early_deduction, 2, '.', ''),
            $item->base_pay, $item->final_pay,
        ]);
        $now = PayrollMinutes::of($new);
        preg_match('/^test_s_017_(\d+)_(\d+)/', $this->name(), $case);
        $name = trim(($case ? "{$case[1]}.{$case[2]}" : $this->name()) . ' ' . $label);
        file_put_contents(
            $file,
            "| {$name} | before | " . $cells($old, [$old->total_late_minutes, $old->total_early_minutes, '-']) . " |\n"
            . '| | after | ' . $cells($new, [$now->late, $now->undertime, $now->missing]) . " |\n",
            FILE_APPEND
        );
    }
}
