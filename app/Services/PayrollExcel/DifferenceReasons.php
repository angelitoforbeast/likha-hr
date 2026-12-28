<?php

namespace App\Services\PayrollExcel;

use App\Models\AttendanceChangeRequest;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\EmployeeRate;
use App\Models\Holiday;
use App\Models\PayrollRun;
use App\Services\PayrollMinutes;
use App\Services\ScheduleResolver;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

/**
 * Why a line of one person is not the same in the Excel and on the site, as far as the
 * records of the site say it (spec 023). It only reads. Each reason is [text, link or null].
 *
 * A reason never holds a pay amount of the site, nor the name of an adjustment: people who
 * may not see the site's pay read them too.
 */
final class DifferenceReasons
{
    private string $from;
    private string $to;

    /** @var array<string, Holiday> date => holiday of the cutoff */
    private array $holidays = [];

    /** @var Collection<int, Collection> employee id => its waiting requests in the cutoff */
    public Collection $waiting;

    /** @var Collection<int, Collection> employee id => its waiting rates that start by the end of the cutoff */
    public Collection $waitingRates;

    public function __construct(private PayrollRun $run, private FixLinks $links)
    {
        $this->from = $run->cutoff_start->format('Y-m-d');
        $this->to = $run->cutoff_end->format('Y-m-d');
        $schedule = new ScheduleResolver([], $this->from, $this->to);
        foreach (CarbonPeriod::create($this->from, $this->to) as $day) {
            if ($holiday = $schedule->holidayFor($day->format('Y-m-d'))) {
                $this->holidays[$day->format('Y-m-d')] = $holiday;
            }
        }
        $this->waiting = AttendanceChangeRequest::where('status', AttendanceChangeRequest::STATUS_PENDING)
            ->where('field', '!=', AttendanceChangeRequest::FIELD_ASSIGNMENT)
            ->whereBetween('work_date', [$this->from, $this->to])
            ->orderBy('work_date')->orderBy('id')->get()->groupBy('employee_id');
        $this->waitingRates = EmployeeRate::anyStatus()->where('status', EmployeeRate::STATUS_PENDING)
            ->where('effective_date', '<=', $this->to . ' 23:59:59')
            ->orderBy('effective_date')->get()->groupBy('employee_id');
    }

    /**
     * @param array<string, mixed> $person of PayrollWorkbook
     * @param string[] $shown the kinds listed for this person
     * @return array<int, array{0: string, 1: ?array}>
     */
    public function of(string $kind, array $person, SitePayslip $site, Employee $employee, array $shown): array
    {
        $excel = $person['lines'][$kind] ?? ['quantity' => 0.0, 'amount' => 0.0];
        if ($site->isNotPaid()) {
            return $kind === current($shown) ? $this->withoutStatus($site, $employee) : [['Nothing is paid or deducted on the site until the employment status is set.', null]];
        }

        return match (true) {
            in_array($kind, PayrollLines::WORK, true) => $this->work($kind, $excel, $person, $site, $employee, $shown),
            $kind === 'ot' => $this->overtime($excel, $person, $site, $employee, $shown),
            in_array($kind, PayrollLines::HOLIDAYS, true) => $this->holiday($kind, $site, $employee),
            in_array($kind, PayrollLines::ALLOWANCES, true) => $this->allowance($kind, $excel, $site, $employee, $shown),
            in_array($kind, PayrollLines::DEDUCTIONS, true) => $this->deduction($kind, $excel, $site, $employee),
            default => [['One adjustment on the site speaks of more than one line. Compare it by hand with the Excel.', $this->links->adjustment($site->item)]],
        };
    }

    /** @return array<int, array{0: string, 1: ?array}> */
    public function rate(array $person, SitePayslip $site, Employee $employee): array
    {
        $reasons = [];
        foreach ($this->waitingRates->get($employee->id, []) as $rate) {
            $reasons[] = ['A new rate from ' . $rate->effective_date->format('M j, Y') . ' is waiting for approval.', $this->links->rateApproval($employee)];
        }
        if (count($person['rates']) !== count($site->rates)) {
            $many = count($person['rates']) > count($site->rates) ? 'Excel' : 'site';
            $one = $many === 'Excel' ? 'site' : 'Excel';
            $reasons[] = ["The {$many} has a rate that changes inside the cutoff, the {$one} has one rate.", $this->links->employee($employee, 'daily-rates', 'Open Daily Rates')];
        }

        return $reasons ?: [['Check Daily Rates on the employee page.', $this->links->employee($employee, 'daily-rates', 'Open Daily Rates')]];
    }

    private function work(string $kind, array $excel, array $person, SitePayslip $site, Employee $employee, array $shown): array
    {
        if ($kind === 'by_hand') {
            return [['The site has an adjustment for a half day, SIL or absence. The Excel counts it in the days.', $this->links->adjustment($site->item)]];
        }
        if ($this->onlyTheRate($kind, $excel, $person, $site)) {
            return [['Both have the same ' . ($kind === 'late' ? 'minutes' : 'days') . '. The daily rate makes it different.', null]];
        }

        $reasons = [];
        // The days are told once, on the first of these lines that is shown.
        $first = current(array_intersect(['absences', 'days', 'late'], $shown));
        if ($kind === $first) {
            array_push($reasons, ...$this->withoutStatus($site, $employee), ...$this->days($person['days'], $site, $employee));
            foreach (PayrollMinutes::of($site->item)->warnings as $warning) {
                // Said above, with the days.
                if (!str_contains($warning, 'without an employment status')) {
                    $reasons[] = [$warning, $this->links->employee($employee, '', 'Open the employee')];
                }
            }
        }
        if ($kind === 'late') {
            array_push($reasons, ...$this->minutes($person['days'], $site, $employee));
        }

        return $reasons ?: [['Compare the days with the Attendance Calendar.', $this->links->calendar($employee, $this->from, $this->to)]];
    }

    /** "Nov 12, Nov 13" */
    public static function dates(array $dates): string
    {
        return implode(', ', array_map(fn ($date) => Carbon::parse($date)->format('M j'), $dates));
    }

    /** The days the site does not pay because no employment status covers them (spec 024). */
    private function withoutStatus(SitePayslip $site, Employee $employee): array
    {
        $dates = $site->datesWithoutStatus();
        if (!$dates) {
            return [];
        }
        $one = count($dates) === 1;
        $days = $site->isNotPaid() ? 'the whole cutoff' : self::dates($dates);
        $these = $one ? 'this day' : 'these days';
        $recompute = $this->links->run() ? 'recompute the run.' : 'ask the CEO to recompute the run.';
        $isSetNow = !array_filter($dates, fn ($date) => !$employee->getStatusForDate($date));
        $text = $isSetNow
            ? "No employment status for {$these} when the run was computed: {$days}. The status is set now: {$recompute}"
            : "No employment status for {$these}: {$days}. The site " . ($site->isNotPaid() ? 'pays nothing' : 'does not pay ' . ($one ? 'it' : 'them')) . ". Set the status, then {$recompute}";

        return [[$text, $this->links->employee($employee, 'employment-status', 'Open Employment Status')]];
    }

    /** The same on a line besides the days: in full only when the days are not a line of their own. */
    private function alsoWithoutStatus(string $kind, SitePayslip $site, Employee $employee, array $shown): array
    {
        return $kind === current(array_intersect(['absences', 'days', 'late', 'ot', 'rice'], $shown)) ? $this->withoutStatus($site, $employee) : [];
    }
    /** As many days, minutes or hours on both sides, at another daily rate. */
    private function onlyTheRate(string $kind, array $excel, array $person, SitePayslip $site): bool
    {
        return $excel['quantity'] > 0 && abs($excel['quantity'] - (float) $site->quantity($kind)) < 0.01
            && array_diff(array_map('strval', $person['rates']), array_map('strval', $site->rates));
    }

    /** The days that are something else in the Excel's ATTENDANCE tab than on the site. */
    private function days(array $days, SitePayslip $site, Employee $employee): array
    {
        $words = ['worked' => 'work', 'half' => 'half a day', 'sil' => 'SIL', 'absent' => 'an absence', 'off' => 'a day off'];
        $reasons = [];
        foreach ($site->days() as $date => $row) {
            $excel = $days[$date] ?? null;
            $there = SitePayslip::dayKind($row);
            if (!$excel || !$there || !isset($words[$excel['kind']]) || $excel['kind'] === $there[0]
                || ($excel['kind'] === 'absent' && in_array($there[0], ['punch', 'before'], true))
                || ($excel['kind'] === 'off' && $there[0] === 'before')) {
                continue;
            }
            $times = $excel['times'] === '' ? '' : " ({$excel['times']})";
            $waits = $this->waiting->get($employee->id, collect())->contains(fn ($request) => $request->dateString() === $date);
            $reasons[] = [
                Carbon::parse($date)->format('M j') . ": the Excel has {$words[$excel['kind']]}{$times}, the site has {$there[1]}." . ($waits ? ' A change for this day is waiting for approval.' : ''),
                $waits ? $this->links->approval($employee, $date, $date) : $this->links->calendar($employee, $date, $date),
            ];
        }

        return $reasons;
    }

    /** The days with other late or undertime minutes. The Excel has them in its remarks. */
    private function minutes(array $days, SitePayslip $site, Employee $employee): array
    {
        $reasons = [];
        foreach ($site->days() as $date => $row) {
            $there = SitePayslip::lateOf($row);
            if ($there === null || ($days[$date]['kind'] ?? '') !== 'worked') {
                continue;
            }
            $here = (float) ($days[$date]['late'] ?? 0);
            if (abs($here - $there) >= 1) {
                $reasons[] = [
                    Carbon::parse($date)->format('M j') . ': ' . PayrollLines::number($here) . ' min in the Excel, ' . PayrollLines::number($there) . ' min on the site.',
                    $this->links->calendar($employee, $date, $date),
                ];
            }
        }

        return $reasons;
    }

    private function overtime(array $excel, array $person, SitePayslip $site, Employee $employee, array $shown): array
    {
        if ($this->onlyTheRate('ot', $excel, $person, $site)) {
            return [['Both have the same hours. The daily rate makes it different.', null]];
        }
        $reasons = [];
        $dates = $site->datesWithoutStatus();
        $unpaid = $dates ? AttendanceDay::where('employee_id', $employee->id)->whereBetween('work_date', [$this->from, $this->to])->where('approved_overtime_minutes', '>', 0)
            ->orderBy('work_date')->get()->filter(fn ($day) => in_array($day->work_date->format('Y-m-d'), $dates, true)) : [];
        foreach ($unpaid as $day) {
            $reasons = $reasons ?: $this->alsoWithoutStatus('ot', $site, $employee, $shown);
            $reasons[] = ['Overtime on ' . $day->work_date->format('M j') . ' (' . (int) $day->approved_overtime_minutes . ' min) is not paid: no employment status on that day.', null];
        }
        foreach ($this->waiting->get($employee->id, collect())->where('field', AttendanceChangeRequest::FIELD_OVERTIME) as $request) {
            $date = $request->dateString();
            $reasons[] = ['Overtime on ' . Carbon::parse($date)->format('M j') . ' (' . (int) $request->new_value . ' min) is waiting for approval.', $this->links->approval($employee, $date, $date)];
        }
        $calendar = $this->links->calendar($employee, $this->from, $this->to);
        $approved = implode(', ', array_map(fn ($day) => Carbon::parse($day['date'])->format('M j') . ' (' . (int) $day['ot'] . ' min)', $site->item->overtimeDays()));
        if ($approved !== '') {
            $reasons[] = ["The site has approved overtime on {$approved}.", $calendar];
        } elseif (!$reasons) {
            $reasons[] = $excel['quantity'] > 0
                ? ['The site has no approved overtime in this cutoff. It pays only approved overtime.', $calendar]
                : ['The site has overtime, the Excel has none.', $calendar];
        }

        return $reasons;
    }

    private function holiday(string $kind, SitePayslip $site, Employee $employee): array
    {
        $isRegular = str_starts_with($kind, 'regular');
        $name = $isRegular ? 'regular' : 'special';
        $dates = array_keys(array_filter($this->holidays, fn (Holiday $holiday) => ($holiday->type === Holiday::TYPE_REGULAR) === $isRegular));
        if (!$dates) {
            return [["The Holiday Calendar has no {$name} holiday in this cutoff.", $this->links->holidays()]];
        }
        $rows = $site->days();
        $reasons = [];
        foreach ($dates as $date) {
            $day = Carbon::parse($date)->format('M j');
            $status = $employee->getStatusForDate($date);
            $minutes = (int) ($rows[$date]['work_mins'] ?? 0);
            $type = $rows[$date]['type'] ?? '';
            if ($status && $type === 'no_status') {
                $reasons[] = ["{$day} is a holiday, but the employee had no employment status on that day when the run was computed. The status is set now: " . ($this->links->run() ? 'recompute the run.' : 'ask the CEO to recompute the run.'), null];
            } elseif (!$status) {
                $reasons[] = ["{$day} is a holiday, but the employee has no employment status on that day. Set it on the employee page.", $this->links->employee($employee, 'employment-status', 'Open Employment Status')];
            } elseif (!$status->holiday_eligible) {
                $reasons[] = ["{$day}: the employment status \"{$status->name}\" has no holiday pay.", $this->links->employee($employee, 'employment-status', 'Open Employment Status')];
            } elseif (in_array($type, ['rest_day', 'rest_day_worked', 'before_start'], true)) {
                $reasons[] = ["{$day}: the site has " . SitePayslip::dayKind($rows[$date])[1] . ' on this holiday.', $this->links->calendar($employee, $date, $date)];
            } else {
                $reasons[] = [
                    $minutes > 0 ? "{$day}: the site has " . PayrollLines::number($minutes / 60) . ' hours of work on this holiday.' : "{$day}: the site has no work on this holiday" . ($isRegular ? '.' : ', and a special holiday is paid only when worked.'),
                    $this->links->calendar($employee, $date, $date),
                ];
            }
        }

        return $reasons;
    }

    private function allowance(string $kind, array $excel, SitePayslip $site, Employee $employee, array $shown): array
    {
        $fromBenefits = $kind === 'rice';
        $benefits = $this->links->employee($employee, 'benefits', 'Open Benefits & Deductions');
        $adjustment = $this->links->adjustment($site->item);
        if (abs($site->amount($kind)) < 0.01) {
            return [$fromBenefits
                ? ['The Excel has it, the site has none. Check Benefits & Deductions on the employee page.', $benefits]
                : ['The Excel has it, the site has none. On the site it is added by hand as an adjustment.' . ($adjustment ? '' : ' Ask the CEO to add it.'), $adjustment]];
        }
        if (abs($excel['amount']) < 0.01) {
            return [['The site has it, the Excel does not.', $fromBenefits ? $benefits : $adjustment]];
        }
        $days = $site->quantity($kind);
        if ($days !== null && abs($excel['quantity'] - $days) >= 0.01) {
            $dates = $excel['quantity'] > $days ? $site->datesWithoutStatus() : [];

            return array_merge($dates ? $this->alsoWithoutStatus($kind, $site, $employee, $shown) : [], [['The Excel counts ' . PayrollLines::quantity($kind, $excel['quantity']) . ', the site ' . PayrollLines::quantity($kind, $days)
                . '. The site counts a day with more than 6 hours as 1, and with more than 2 hours as half'
                . ($dates ? ', and does not count a day without an employment status.' : '.'), $this->links->calendar($employee, $this->from, $this->to)]]);
        }

        return [['Both have it, but not the same amount.', $fromBenefits ? $benefits : $adjustment]];
    }

    private function deduction(string $kind, array $excel, SitePayslip $site, Employee $employee): array
    {
        $byHand = $kind === 'other' || isset($site->adjustments[$kind]);
        $link = $byHand ? $this->links->adjustment($site->item) : $this->links->employee($employee, 'benefits', 'Open Benefits & Deductions');

        return [match (true) {
            abs($site->amount($kind)) < 0.01 && $kind === 'other' => ['The Excel deducts it, the site does not. On the site it is added by hand as an adjustment, with a minus sign.' . ($link ? '' : ' Ask the CEO to add it.'), $link],
            abs($site->amount($kind)) < 0.01 => ['The Excel deducts it, the site does not. Check Benefits & Deductions on the employee page.', $link],
            abs($excel['amount']) < 0.01 => ['The site deducts it, the Excel does not.', $link],
            default => ['Both deduct it, but not the same amount.', $link],
        }];
    }
}
