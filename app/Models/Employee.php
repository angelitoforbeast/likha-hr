<?php

namespace App\Models;

use App\Services\BiometricFeedService;
use App\Services\ScheduleResolver;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends Model
{
    use HasFactory, Auditable;

    protected $fillable = [
        'zkteco_id',
        'full_name',
        'actual_name',
        'status',
        'default_shift_id',
        'department_id',
        'schedule_mode',
        'night_differential_eligible',
        'sil_eligible',
    ];

    protected $casts = [
        'status' => 'string',
        'schedule_mode' => 'string',
        'night_differential_eligible' => 'boolean',
        'sil_eligible' => 'boolean',
    ];

    /**
     * Punches the office biometric sent for this ID before the employee existed were held
     * (spec 012). When HR adds the employee, or gives one this ID, they are applied through
     * the import path. It never fails the save; if it cannot run now, the next import does it.
     */
    protected static function booted(): void
    {
        static::saved(function (Employee $employee) {
            if ($employee->wasRecentlyCreated || $employee->wasChanged('zkteco_id')) {
                app(BiometricFeedService::class)->applyHeldForEmployee($employee);
            }
        });
    }

    /* ── Schedule Mode Constants ── */
    const MODE_DEPARTMENT = 'department';
    const MODE_MANUAL     = 'manual';

    /**
     * Get the display name: actual_name if set, otherwise full_name (ZKTeco name).
     */
    public function getDisplayNameAttribute(): string
    {
        return $this->actual_name ?: $this->full_name;
    }

    public function isDepartmentMode(): bool
    {
        return $this->schedule_mode === self::MODE_DEPARTMENT;
    }

    public function isManualMode(): bool
    {
        return $this->schedule_mode === self::MODE_MANUAL;
    }

    /* ── Existing Relationships ── */

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function defaultShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'default_shift_id');
    }

    public function shiftAssignments(): HasMany
    {
        return $this->hasMany(EmployeeShiftAssignment::class)->orderByDesc('effective_date');
    }

    public function employeeRates(): HasMany
    {
        return $this->hasMany(EmployeeRate::class)->orderByDesc('effective_date');
    }

    public function attendanceLogs(): HasMany
    {
        return $this->hasMany(AttendanceLog::class);
    }

    public function attendanceDays(): HasMany
    {
        return $this->hasMany(AttendanceDay::class);
    }

    public function overrides(): HasMany
    {
        return $this->hasMany(AttendanceOverride::class);
    }

    public function payRates(): HasMany
    {
        return $this->hasMany(PayRate::class);
    }

    public function payrollItems(): HasMany
    {
        return $this->hasMany(PayrollItem::class);
    }

    /* ── New Relationships ── */

    public function statusHistory(): HasMany
    {
        return $this->hasMany(EmployeeStatusHistory::class)->orderByDesc('effective_from');
    }

    public function benefits(): HasMany
    {
        return $this->hasMany(EmployeeBenefit::class)->orderByDesc('effective_from');
    }

    public function restDayPatterns(): HasMany
    {
        return $this->hasMany(RestDayPattern::class)->orderByDesc('effective_from');
    }

    public function dayOffs(): HasMany
    {
        return $this->hasMany(DayOff::class);
    }

    public function activeStatuses(): HasMany
    {
        return $this->hasMany(EmployeeActiveStatus::class)->orderByDesc('effective_from');
    }

    public function cashAdvances(): HasMany
    {
        return $this->hasMany(CashAdvance::class)->orderByDesc('date_granted');
    }

    /* ── Shift Helpers ── */

    /** The rule lives in ScheduleResolver, shared with the calendar and the schedule feed. */
    public function getShiftForDate(string $date): ?Shift
    {
        return ScheduleResolver::forEmployee($this, $date)->shiftFor($this, $date);
    }

    public function getRateForDate(string $date): ?float
    {
        return EmployeeRate::getActiveRate($this->id, $date);
    }

    public function getCurrentShift(): ?Shift
    {
        return $this->getShiftForDate(now()->toDateString());
    }

    public function getCurrentRate(): ?float
    {
        return $this->getRateForDate(now()->toDateString());
    }

    /* ── Employment Status Helpers ── */

    /**
     * Get the active employment status on a given date.
     */
    public function getStatusForDate(string $date): ?EmploymentStatus
    {
        $history = $this->statusHistory()
            ->where('effective_from', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('effective_until')
                  ->orWhere('effective_until', '>=', $date);
            })
            ->orderByDesc('effective_from')
            ->first();

        return $history ? $history->employmentStatus : null;
    }

    public function getCurrentStatus(): ?EmploymentStatus
    {
        return $this->getStatusForDate(now()->toDateString());
    }

    /** Marked active, and no employment status row covers today (spec 022). */
    public function scopeMissingStatus(Builder $query): void
    {
        $today = now()->toDateString();

        $query->where('status', 'active')->whereDoesntHave('statusHistory', fn ($q) => $q
            ->where('effective_from', '<=', $today . ' 23:59:59')
            ->where(fn ($w) => $w->whereNull('effective_until')->orWhere('effective_until', '>=', $today)));
    }

    /** Adds an employment status row. The employee page and the Missing Status screen both use it. */
    public function addEmploymentStatus(array $fields): EmployeeStatusHistory
    {
        return $this->statusHistory()->create($fields);
    }

    /** Adds an active/inactive row and brings the status column up to date, for the same two screens. */
    public function addActiveStatus(array $fields): EmployeeActiveStatus
    {
        $row = $this->activeStatuses()->create($fields);
        EmployeeActiveStatus::syncEmployeeStatus($this->id);

        return $row;
    }

    /* ── Rest Day Helpers ── */

    /**
     * Check if a given date is a day off for this employee: a day_off row, or a rest-day
     * pattern not cancelled by a cancel_day_off row. The rule lives in ScheduleResolver.
     */
    public function isDayOff(string $date): bool
    {
        return ScheduleResolver::forEmployee($this, $date)->isDayOff($this, $date);
    }

    /* ── Benefits Helpers ── */

    /**
     * Get active benefit for a specific type on a given date.
     */
    public function getBenefitForDate(int $benefitTypeId, string $date): ?EmployeeBenefit
    {
        return $this->benefits()
            ->where('benefit_type_id', $benefitTypeId)
            ->where('effective_from', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('effective_until')
                  ->orWhere('effective_until', '>=', $date);
            })
            ->where('is_eligible', true)
            ->orderByDesc('effective_from')
            ->first();
    }

    /**
     * Get all active benefits on a given date.
     */
    public function getActiveBenefitsForDate(string $date): \Illuminate\Support\Collection
    {
        return $this->benefits()
            ->with('benefitType')
            ->where('effective_from', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('effective_until')
                  ->orWhere('effective_until', '>=', $date);
            })
            ->where('is_eligible', true)
            ->get();
    }

    /* ── Required Mandays Helpers ── */

    /**
     * Compute required mandays for a date range.
     * Required Mandays = calendar days - rest days - holidays
     * Returns an array with breakdown.
     *
     * @param array<string, mixed> $leaveOut dates (as keys) that are neither required, a rest
     *                                       day nor a holiday: the ones before the start date
     */
    public function computeRequiredMandays(string $startDate, string $endDate, array $leaveOut = []): array
    {
        $period = \Carbon\CarbonPeriod::create($startDate, $endDate);
        $calendarDays = 0;
        $restDays = 0;
        $holidays = 0;
        $regularHolidays = 0;
        $specialHolidays = 0;
        $requiredDays = 0;
        $requiredDates = [];
        $holidayDates = [];
        $regularHolidayDates = [];
        $specialHolidayDates = [];
        $restDayDates = [];
        $leftOutRegularHolidayDates = [];

        foreach ($period as $day) {
            $dateStr = $day->format('Y-m-d');
            $calendarDays++;
            if (isset($leaveOut[$dateStr])) {
                // Spec 017's warning for a regular holiday before the start date stays as it was
                // (spec 019, S-019-6). A status row usually starts on the start date, so a date
                // before it has none: only a status that is not eligible leaves the warning out.
                // This decides a warning only; nothing before the start date is paid.
                if (Holiday::getHolidayForDate($dateStr)?->type === Holiday::TYPE_REGULAR
                    && ScheduleResolver::forEmployee($this, $dateStr)->employmentStatusFor($this, $dateStr)?->holiday_eligible !== false) {
                    $leftOutRegularHolidayDates[] = $dateStr;
                }
                continue;
            }

            $isRestDay = $this->isDayOff($dateStr);
            $holiday = Holiday::getHolidayForDate($dateStr);
            $isHolidayEligibleForDay = $this->isHolidayEligibleForDate($dateStr);

            if ($isRestDay) {
                $restDays++;
                $restDayDates[] = $dateStr;
                // DOLE Rule: If the rest day is ALSO a holiday (and the employee is
                // holiday-eligible), we still track it as a holiday date so holiday
                // pay is applied. The rest-day flag keeps the date OUT of required
                // mandays (no absence deduction), but holiday earnings kick in:
                //   - Regular Holiday not worked  = 100% daily rate
                //   - Regular Holiday worked      = 200% (Option A default; 260% needs
                //                                   a rest-day premium multiplier - Option B)
                //   - Special Non-Working not worked = 0
                //   - Special Non-Working worked  = 130% (150% with rest-day premium)
                if ($holiday && $isHolidayEligibleForDay) {
                    $holidays++;
                    $holidayDates[] = $dateStr;
                    if ($holiday->type === Holiday::TYPE_REGULAR) {
                        $regularHolidays++;
                        $regularHolidayDates[] = $dateStr;
                    } else {
                        $specialHolidays++;
                        $specialHolidayDates[] = $dateStr;
                    }
                }
            } elseif ($holiday && $isHolidayEligibleForDay) {
                // Only count as holiday if employee is eligible on this specific date
                $holidays++;
                $holidayDates[] = $dateStr;
                if ($holiday->type === Holiday::TYPE_REGULAR) {
                    $regularHolidays++;
                    $regularHolidayDates[] = $dateStr;
                } else {
                    $specialHolidays++;
                    $specialHolidayDates[] = $dateStr;
                }
            } else {
                // Not eligible for holiday OR no holiday = treated as regular working day
                $requiredDays++;
                $requiredDates[] = $dateStr;
            }
        }

        return [
            'calendar_days' => $calendarDays,
            'rest_days' => $restDays,
            'holidays' => $holidays,
            'regular_holidays' => $regularHolidays,
            'special_holidays' => $specialHolidays,
            'required_mandays' => $requiredDays,
            'required_dates' => $requiredDates,
            'holiday_dates' => $holidayDates,
            'regular_holiday_dates' => $regularHolidayDates,
            'special_holiday_dates' => $specialHolidayDates,
            'rest_day_dates' => $restDayDates,
            'left_out_regular_holiday_dates' => $leftOutRegularHolidayDates,
        ];
    }

    /**
     * Check if employee is holiday-eligible on a specific date: the employment status that
     * covers the date says so. A date without a covering status row is not eligible (spec 019).
     */
    public function isHolidayEligibleForDate(string $date): bool
    {
        return ScheduleResolver::forEmployee($this, $date)->isHolidayEligible($this, $date);
    }

    /* ── SIL (Service Incentive Leave) Helpers ── */

    /**
     * Get or create the SIL balance row for this employee/year.
     * Default total is 0 — the CEO must manually set it (mid-year adjustments, tenure, etc.).
     */
    public function getSilBalance(int $year): EmployeeSilBalance
    {
        return EmployeeSilBalance::firstOrCreate(
            ['employee_id' => $this->id, 'year' => $year],
            ['total_days' => 0.00]
        );
    }

    /**
     * SIL days already applied for the given year: the sum of their days, so a half
     * day counts 0.5 (spec 015). A whole day on a date worked is not used (spec 016).
     */
    public function getSilUsedDays(int $year): float
    {
        return (float) SilApplication::where('employee_id', $this->id)
            ->whereYear('sil_date', $year)
            ->used()
            ->sum('days');
    }

    /**
     * Compute remaining SIL days = total_days - used_days for the year.
     */
    public function getSilRemainingDays(int $year): float
    {
        $balance = $this->getSilBalance($year);
        return (float) $balance->total_days - $this->getSilUsedDays($year);
    }

    /**
     * True if the given date is marked as an SIL day for this employee.
     */
    public function isDateSil(string $date): bool
    {
        return SilApplication::where('employee_id', $this->id)
            ->whereDate('sil_date', $date)
            ->exists();
    }

    /** The days of the SIL applied on the date (1.0 or 0.5), or null when none is. */
    public function silDaysOn(string $date): ?float
    {
        $days = SilApplication::where('employee_id', $this->id)
            ->whereDate('sil_date', $date)
            ->value('days');

        return $days === null ? null : (float) $days;
    }

    /* ── Cash Advance Helpers ── */

    /**
     * Get active cash advances.
     */
    public function getActiveCashAdvances(): \Illuminate\Support\Collection
    {
        return $this->cashAdvances()->active()->get();
    }
}
