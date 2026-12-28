<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\EmployeeActiveStatus;
use App\Models\EmployeeStatusHistory;
use App\Models\EmploymentStatus;
use App\Models\FeaturePermission;
use App\Models\PayrollRun;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Active employees without an employment status today (spec 022): who they are, who is told,
 * and the two fixes. Both fixes save through Employee, as the employee page does.
 */
class MissingStatusService
{
    /** Not seen for this many days: the person probably does not work here any more. */
    public const LONG_AWAY_DAYS = 30;

    /* ── Who may fix it ── */

    public static function maySetStatus(?User $user): bool
    {
        return self::mayEdit($user, 'employment_status');
    }

    /** The employee page shows its Active / Inactive form to who may edit Basic Information. */
    public static function maySetInactive(?User $user): bool
    {
        return self::mayEdit($user, 'basic_information');
    }

    protected static function mayEdit(?User $user, string $section): bool
    {
        return $user !== null
            && FeaturePermission::canAccessNav($user->role, 'nav_employees')
            && FeaturePermission::canEdit($user->role, $section);
    }

    /** The number shown to this user: 0 for someone who cannot fix it. One query, on every page. */
    public static function countFor(?User $user): int
    {
        return self::maySetStatus($user) || self::maySetInactive($user) ? Employee::missingStatus()->count() : 0;
    }

    /* ── The screen ── */

    /**
     * The employees of the screen, by name, each with what a row shows:
     * first_seen and last_seen (dates of attendance, or null), long_away, pay_open,
     * was_in_payroll, other_statuses ("Training ended Dec 3, 2026") and open_days (unpaidDays).
     */
    public function employees(): Collection
    {
        $drafts = PayrollRun::where('status', 'draft')->get(['cutoff_start', 'cutoff_end']);
        $paidUntil = self::day(PayrollRun::where('status', 'final')->max('cutoff_end'));
        $today = now()->toDateString();
        $longAgo = now()->subDays(self::LONG_AWAY_DAYS)->toDateString();

        $people = $this->withAttendance(Employee::missingStatus())
            ->with(['department', 'statusHistory.employmentStatus'])
            ->withExists('payrollItems as was_in_payroll')
            ->get();
        $openDays = $this->unpaidDays($people);

        return $people
            ->each(function (Employee $e) use ($drafts, $paidUntil, $today, $longAgo, $openDays) {
                $e->open_days = $openDays[$e->id] ?? [];
                [$e->first_seen, $e->last_seen] = self::seen($e);
                $e->long_away = ($e->last_seen ?? self::day($e->created_at) ?? '') <= $longAgo;
                // Attendance in a draft, or after the last final payroll: payroll leaves out
                // inactive people, so their last pay has to be finished first.
                $e->pay_open = $e->last_seen !== null && (
                    $drafts->contains(fn ($run) => $e->last_seen >= self::day($run->cutoff_start) && $e->first_seen <= self::day($run->cutoff_end))
                    || ($paidUntil !== null && $e->last_seen > $paidUntil)
                );
                $e->other_statuses = $this->otherStatuses($e->statusHistory, $today);
            })
            ->sortBy(fn (Employee $e) => mb_strtolower($e->display_name))
            ->values();
    }

    /**
     * The days each employee came in that no employment status covers, in order, without the
     * days of a final cutoff (spec 024): a new status that starts after them leaves them unpaid.
     *
     * @param Collection<int, Employee> $employees
     * @return array<int, string[]> employee id => dates
     */
    public function unpaidDays(Collection $employees): array
    {
        $final = PayrollRun::where('status', 'final')->get(['cutoff_start', 'cutoff_end'])
            ->map(fn ($run) => [self::day($run->cutoff_start), self::day($run->cutoff_end)]);
        $history = $employees->mapWithKeys(fn (Employee $e) => [$e->id => $e->statusHistory
            ->map(fn ($h) => [self::day($h->effective_from), self::day($h->effective_until) ?? '9999-12-31'])]);
        $inside = fn (Collection $ranges, string $day) => $ranges->contains(fn ($range) => $day >= $range[0] && $day <= $range[1]);

        return AttendanceDay::whereIn('employee_id', $employees->pluck('id'))
            ->where(self::cameIn())
            ->orderBy('work_date')
            ->toBase()->get(['employee_id', 'work_date'])
            ->map(fn ($row) => [$row->employee_id, self::day($row->work_date)])
            ->reject(fn ($row) => $inside($final, $row[1]) || $inside($history[$row[0]], $row[1]))
            ->groupBy(0)->map(fn ($rows) => $rows->pluck(1)->all())->all();
    }

    /** "Came in on 2 days before this date, from ...", or an empty text when no day is lost. */
    public function lostBefore(Employee $employee, string $since): string
    {
        $days = array_filter($this->unpaidDays(collect([$employee->load('statusHistory')]))[$employee->id] ?? [], fn (string $day) => $day < $since);

        return match (count($days)) {
            0       => '',
            1       => 'Came in on 1 day before this date, ' . self::shown(reset($days)) . '. That day will not be paid.',
            default => 'Came in on ' . count($days) . ' days before this date, from ' . self::shown(reset($days)) . '. Those days will not be paid.',
        };
    }

    protected function otherStatuses(Collection $history, string $today): array
    {
        $ended = $history->filter(fn ($h) => $h->effective_until && self::day($h->effective_until) < $today)->sortByDesc('effective_until')->first();
        $next = $history->filter(fn ($h) => self::day($h->effective_from) > $today)->sortBy('effective_from')->first();

        return array_values(array_filter([
            $ended ? "{$ended->employmentStatus->name} ended " . self::shown($ended->effective_until) : null,
            $next ? "{$next->employmentStatus->name} starts " . self::shown($next->effective_from) : null,
        ]));
    }

    /** First and last attendance: days with a time, and punches (an old import may have no days). */
    protected function withAttendance(Builder $query): Builder
    {
        $came = fn ($q) => $q->where(self::cameIn());

        return $query
            ->withMin(['attendanceDays as first_day' => $came], 'work_date')
            ->withMax(['attendanceDays as last_day' => $came], 'work_date')
            ->withMax(['attendanceDays as last_time_out' => $came], 'time_out')
            ->withMin('attendanceLogs as first_punch', 'punched_at')
            ->withMax('attendanceLogs as last_punch', 'punched_at');
    }

    /** A day with at least one time. */
    protected static function cameIn(): \Closure
    {
        return fn ($q) => $q->whereNotNull('time_in')->orWhereNotNull('lunch_out')->orWhereNotNull('lunch_in')->orWhereNotNull('time_out');
    }

    /** @return array{0: ?string, 1: ?string} the first and last date the employee came in */
    protected static function seen(Employee $e): array
    {
        $first = array_filter([self::day($e->first_day), self::day($e->first_punch)]);
        $last = [self::day($e->last_day)];
        // A punch up to the last time out belongs to that work date, also after midnight.
        if ($e->last_punch !== null && ($e->last_time_out === null || (string) $e->last_punch > (string) $e->last_time_out)) {
            $last[] = self::day($e->last_punch);
        }
        $last = array_filter($last);

        return [$first ? min($first) : null, $last ? max($last) : null];
    }

    /* ── The two fixes ── */

    /**
     * Give the employee a status from a day on, as the employee page does.
     *
     * @throws MissingStatusRefused
     */
    public function giveStatus(int $employeeId, mixed $statusId, mixed $since): EmployeeStatusHistory
    {
        return DB::transaction(function () use ($employeeId, $statusId, $since) {
            $employee = $this->stillMissing($employeeId);

            if (!is_scalar($statusId) || (string) $statusId === '') {
                throw new MissingStatusRefused('Choose a status.');
            }
            $status = EmploymentStatus::find((int) $statusId);
            if (!$status) {
                throw new MissingStatusRefused('This status no longer exists. Choose another one.');
            }
            $since = $this->typedDay($since) ?? throw new MissingStatusRefused('Enter the first day of this status.');
            if ($since > now()->toDateString()) {
                throw new MissingStatusRefused('"Since" must be today or earlier.');
            }

            return $employee->addEmploymentStatus([
                'employment_status_id' => $status->id,
                'effective_from'       => $since,
                'effective_until'      => null,
                'remarks'              => null,
            ]);
        });
    }

    /**
     * Make the employee inactive after the last day, as the employee page does.
     *
     * An active row that starts after the last day (a record made later than the person left)
     * would win over an inactive row before it. The inactive row then starts the day after
     * that row, and no existing row is changed.
     *
     * @throws MissingStatusRefused
     */
    public function setInactive(int $employeeId, mixed $lastDay): EmployeeActiveStatus
    {
        return DB::transaction(function () use ($employeeId, $lastDay) {
            $employee = $this->stillMissing($employeeId);
            [$first] = self::seen($this->withAttendance(Employee::whereKey($employeeId))->first());
            $today = now()->toDateString();
            $lastDay = $this->typedDay($lastDay);

            if ($lastDay === null && $first !== null) {
                throw new MissingStatusRefused('Enter the last day.');
            }
            if ($lastDay !== null && $lastDay >= $today) {
                throw new MissingStatusRefused('The last day must be yesterday or earlier.');
            }
            if ($lastDay !== null && $first !== null && $lastDay < $first) {
                throw new MissingStatusRefused('The last day cannot be before the first attendance (' . self::shown($first) . ').');
            }

            $from = $lastDay === null ? $today : Carbon::parse($lastDay)->addDay()->toDateString();
            $latest = self::day($employee->activeStatuses()->whereDate('effective_from', '<=', $today)->max('effective_from'));
            if ($latest !== null && $latest >= $from) {
                if ($latest >= $today) {
                    throw new MissingStatusRefused("The employee's page says active from " . self::shown($latest) . '. Open the page and change it there.');
                }
                $from = Carbon::parse($latest)->addDay()->toDateString();
            }

            return $employee->addActiveStatus([
                'status'          => 'inactive',
                'effective_from'  => $from,
                'effective_until' => null,
                'remarks'         => 'Does not work here. ' . ($lastDay !== null ? 'Last day: ' . self::shown($lastDay) . '.' : 'Never came in.'),
            ]);
        });
    }

    /** The employee, locked until the transaction ends, when there still is something to fix. */
    protected function stillMissing(int $employeeId): Employee
    {
        $employee = Employee::whereKey($employeeId)->lockForUpdate()->first();
        if (!$employee) {
            throw new MissingStatusRefused('This employee no longer exists. Nothing was changed.', true);
        }
        if ($employee->status !== 'active') {
            throw new MissingStatusRefused("{$employee->display_name} is already inactive. Nothing was changed.", true);
        }
        if (!Employee::missingStatus()->whereKey($employeeId)->exists()) {
            throw new MissingStatusRefused("{$employee->display_name} already has an employment status. Nothing was changed.", true);
        }

        return $employee;
    }

    /* ── Dates ── */

    /** A date from a form as Y-m-d, or null when it was left empty. */
    protected function typedDay(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new MissingStatusRefused('This is not a date.');
        }
        if ($m[1] < 2000 || $m[1] > 2100) {
            throw new MissingStatusRefused('Check the year.');
        }

        return $value;
    }

    protected static function day(mixed $value): ?string
    {
        return $value === null ? null : ($value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10));
    }

    public static function shown(mixed $day): string
    {
        return Carbon::parse($day)->format('M j, Y');
    }
}