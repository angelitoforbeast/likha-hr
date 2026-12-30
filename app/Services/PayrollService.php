<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\BenefitType;
use App\Models\Employee;
use App\Models\EmployeeActiveStatus;
use App\Models\EmployeeBenefit;
use App\Models\EmployeeRate;
use App\Models\Holiday;
use App\Models\PayrollAdjustment;
use App\Models\PayRate;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Shift;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

class PayrollService
{
    /**
     * Standard working hours per day (used for minute-based deductions).
     */
    protected int $standardHoursPerDay = 8;

    /**
     * Standard working minutes per day.
     */
    protected int $standardMinutesPerDay = 480;

    /**
     * OT pay multiplier on an ordinary day (1.25 = 125% of hourly rate).
     */
    protected float $otMultiplier = 1.25;

    /**
     * Spec 018: OT on a holiday is the holiday's worked rate × this (regular 2.00 × 1.30 = 2.6,
     * special 1.30 × 1.30 = 1.69), for an employee who is holiday-eligible on that date.
     */
    protected float $holidayOtFactor = 1.30;

    /**
     * Whether OT computation is enabled. Default: false.
     */
    protected bool $otEnabled = true; // enabled — OT pay computed at 1.25x hourly rate

    /**
     * Holiday pay rates (DOLE standard).
     */
    protected float $regularHolidayWorkedRate = 2.00;    // 200% if worked
    protected float $regularHolidayNotWorkedRate = 1.00; // 100% if not worked (paid)
    protected float $specialHolidayWorkedRate = 1.30;    // 130% if worked

    /** Spec 024: the warning on a day no employment status covers. */
    public const NO_STATUS_WARNING = 'Days without an employment status are not paid. Set the status.';

    /** Spec 024: said when a person who is not paid at all has adjustments. */
    public const ADJUSTMENTS_HELD = 'The adjustments are kept. They are added when the status is set and this payroll is recomputed.';

    /**
     * Compute payroll items for a payroll run: saves exactly what calculateRun() gives.
     * Only for a draft, one compute at a time (see lockDraft).
     *
     * @throws PayrollRunRefused when the run is final or was deleted
     */
    public function computePayroll(PayrollRun $run): void
    {
        // Before anything is deleted: without the line columns the items could not be saved.
        if (!PayrollAdjustment::ready()) {
            throw new \RuntimeException(PayrollAdjustment::NOT_READY);
        }

        DB::transaction(function () use ($run) {
            $run = $this->lockDraft($run);
            $items = $this->calculateRun($run);

            // Remove existing items for this run (recompute)
            PayrollItem::where('payroll_run_id', $run->id)->delete();

            foreach ($items as $values) {
                PayrollItem::create($values);
            }
        });
    }

    /**
     * Lock a run's row until the transaction ends, and return it as it is now. Recompute and
     * finalize both start with this, so they never run together on one run.
     *
     * Call it as the first query of a transaction. MySQL (REPEATABLE READ) takes the snapshot
     * of every plain read at the first plain read, and a locking read does not take it: what
     * is read after the lock then includes all that was saved while waiting for it. A plain
     * read before it would fix an older snapshot.
     *
     * @throws PayrollRunRefused when the run is final or was deleted
     */
    public function lockDraft(PayrollRun $run): PayrollRun
    {
        $locked = PayrollRun::whereKey($run->getKey())->lockForUpdate()->first();
        if (!$locked) {
            throw new PayrollRunRefused('This payroll run no longer exists. Nothing was changed.');
        }
        if ($locked->isFinal()) {
            throw new PayrollRunRefused('This payroll run is already final. Nothing was changed.');
        }

        return $locked;
    }

    /**
     * Calculate the items of a payroll run and save nothing. computePayroll() and the
     * payroll:compare command (spec 017) both use it, so the two cannot differ.
     *
     * @return array<int, array<string, mixed>> employee id => the values of its payroll item
     */
    public function calculateRun(PayrollRun $run): array
    {
        $items = [];
        foreach (Employee::where('status', 'active')->get() as $employee) {
            $values = $this->calculateForEmployee($run, $employee, $run->cutoff_start, $run->cutoff_end);
            if ($values !== null) {
                $items[$employee->id] = $values;
            }
        }

        return $items;
    }

    /**
     * Calculate payroll for a single employee: the values of the payroll item, or null when
     * the employee has no rate. It only reads.
     *
     * LOGIC:
     * Basic Pay = daily_rate × required_mandays - absence_deduction - late_deduction - undertime_deduction
     * Earnings = Holiday Pay + Rice Allowance (per day worked incl. holiday days), etc.
     * Deductions = SSS, PhilHealth, Pag-ibig (fixed per cutoff, if eligible)
     * Final Pay = Basic Pay + Earnings - Deductions + Adjustments
     *
     * Holiday Rules (for eligible employees):
     * - Regular Holiday + NOT worked = 100% daily rate (Holiday Pay in Earnings)
     * - Regular Holiday + WORKED = 100% daily rate in Earnings, however long the work was, on
     *   top of the pay for the hours worked in Basic Pay (spec 027, workedRegularHolidayPay)
     * - Special Non-Working + NOT worked = no pay, no deduction
     * - Special Non-Working + WORKED = 130% daily rate (in Earnings)
     *
     * For non-eligible employees: holidays are treated as regular working days.
     *
     * Employment status (spec 024): a date that no status covers is not paid and not counted
     * in any way; its row says "No status" and warns. When no day of the cutoff is left to
     * count, fixed benefits and deductions are left out too and the adjustments are held. A
     * recompute after the status is set pays everything.
     *
     * Start date (spec 017): a date before it counts, as any date, only when it has payable
     * minutes. Any other date before it is not required, absent, a holiday, a rest day or
     * SIL; only overtime approved on it is still paid.
     */
    protected function calculateForEmployee(PayrollRun $run, Employee $employee, $start, $end): ?array
    {
        $startStr = $start instanceof Carbon ? $start->format('Y-m-d') : (string) $start;
        $endStr = $end instanceof Carbon ? $end->format('Y-m-d') : (string) $end;

        // 1. Get daily rate for this employee (primary rate for display; per-day rates used in computation)
        $dailyRate = $this->getDailyRate($employee, $startStr, $endStr);
        if ($dailyRate <= 0) {
            return null; // No rate set, skip
        }

        // Check if employee has multiple rates during this cutoff
        $allRates = EmployeeRate::where('employee_id', $employee->id)
            ->where('effective_date', '<=', $endStr)
            ->where(function ($q) use ($startStr) {
                $q->whereNull('effective_until')
                  ->orWhere('effective_until', '>=', $startStr);
            })
            ->orderBy('effective_date')
            ->get();
        $hasMultipleRates = $allRates->count() > 1;

        // 2. Get attendance days (days actually worked)
        $attendanceDays = AttendanceDay::where('employee_id', $employee->id)
            ->whereBetween('work_date', [$startStr, $endStr])
            ->get();

        // Spec 017: the dates before the start date that do not count, and the ones that do
        // because they were worked.
        $startDate = EmployeeActiveStatus::startDateFor($employee->id);
        $beforeStart = [];
        $workedBeforeStart = [];
        if ($startDate !== null && $startDate > $startStr) {
            $workedDates = $attendanceDays->filter(fn ($day) => (int) $day->payable_work_minutes > 0)
                ->mapWithKeys(fn ($day) => [$day->work_date->format('Y-m-d') => true])
                ->all();
            foreach (CarbonPeriod::create($startStr, $endStr) as $day) {
                $dStr = $day->format('Y-m-d');
                if ($dStr >= $startDate) {
                    break;
                }
                if (isset($workedDates[$dStr])) {
                    $workedBeforeStart[$dStr] = true;
                } else {
                    $beforeStart[$dStr] = true;
                }
            }
        }

        // Spec 024: the dates no employment status covers. Nothing below sees their attendance;
        // it is only shown on their rows.
        $withoutStatus = array_flip($this->daysWithoutStatus([$employee], $startStr, $endStr)[$employee->id] ?? []);
        $unpaidAttendance = collect();
        if ($withoutStatus) {
            $beforeStart = array_diff_key($beforeStart, $withoutStatus);
            [$unpaidAttendance, $attendanceDays] = $attendanceDays->partition(
                fn ($day) => isset($withoutStatus[$day->work_date->format('Y-m-d')])
            );
            $unpaidAttendance = $unpaidAttendance->keyBy(fn ($day) => $day->work_date->format('Y-m-d'));
        }

        // 3. Compute required mandays
        $mandaysData = $employee->computeRequiredMandays($startStr, $endStr, $beforeStart + $withoutStatus);
        $requiredMandays = $mandaysData['required_mandays'];

        // SIL applications in this cutoff — SIL days are paid as regular working days without
        // requiring attendance. Track them so payroll adds their pay and the breakdown shows them.
        $silDatesInPeriod = \App\Models\SilApplication::where('employee_id', $employee->id)
            ->whereBetween('sil_date', [$startStr, $endStr])
            ->get()
            ->keyBy(fn ($s) => $s->sil_date->format('Y-m-d'));
        $silLeftOut = $silDatesInPeriod->intersectByKeys($beforeStart);
        $silDatesInPeriod = $silDatesInPeriod->diffKeys($beforeStart + $withoutStatus);

        // Build a set of dates that have attendance
        $attendanceDateSet = [];
        foreach ($attendanceDays as $day) {
            $dateStr = $day->work_date instanceof Carbon
                ? $day->work_date->format('Y-m-d')
                : (string) $day->work_date;
            $attendanceDateSet[$dateStr] = true;
        }

        // Spec 016: a whole-day SIL on a date actually worked is not used. The work is paid
        // as on any day, and the SIL adds nothing (it was paid twice before).
        $silDatesInPeriod = $silDatesInPeriod->reject(function ($sil, $date) use ($attendanceDays) {
            return !$sil->isHalfDay() && $attendanceDays->contains(function ($day) use ($date) {
                $d = $day->work_date instanceof Carbon ? $day->work_date->format('Y-m-d') : substr((string) $day->work_date, 0, 10);

                return $d === $date && (int) $day->payable_work_minutes > 0;
            });
        });

        // 4. Count days worked on REQUIRED days + track holiday work
        $daysWorked = 0;              // Regular working days with attendance
        $holidayDaysWorked = 0;       // Holiday days with attendance (for eligible)
        $totalWorkMinutes = 0;
        $totalLateMinutes = 0;
        $totalEarlyMinutes = 0;
        $totalOvertimeMinutes = 0;
        $otPay = 0.0; // Accumulated per-day using each day's active rate (respects rate changes mid-cutoff)
        $totalUndertimeMinutes = 0; // Actual undertime = required - payable per day
        $perDayGrossBasic = 0;        // Sum of per-day rate for each worked day
        $perDayLateDeduction = 0;     // Sum of per-day late deductions
        $perDayEarlyDeduction = 0;    // Sum of per-day early deductions
        $perDayUndertimeDeduction = 0; // Sum of per-day undertime deductions
        $perDayAbsenceDeduction = 0;  // Sum of per-day absence deductions (for required days not worked)

        // Track holiday late/UT separately (excluded from basic pay deductions)
        $holidayLateMinutes = 0;
        $holidayEarlyMinutes = 0;
        $holidayUndertimeMinutes = 0;
        $perDayHolidayLateDeduction = 0;
        $perDayHolidayEarlyDeduction = 0;
        $perDayHolidayUndertimeDeduction = 0;

        // Holiday earnings detail for separate table
        $holidayEarningsDetail = [];

        // Daily breakdown for payslip
        $dailyBreakdown = [];

        // Track holiday work details for earnings
        $regularHolidaysWorked = 0;
        $regularHolidaysNotWorked = 0;
        $specialHolidaysWorked = 0;
        $specialHolidaysNotWorked = 0;

        foreach ($attendanceDays as $day) {
            $dateStr = $day->work_date instanceof Carbon
                ? $day->work_date->format('Y-m-d')
                : (string) $day->work_date;

            $isRestDay = $employee->isDayOff($dateStr);
            $holiday = Holiday::getHolidayForDate($dateStr);
            $isHolidayEligibleForDay = $employee->isHolidayEligibleForDate($dateStr);
            // Spec 027 leaves the regular-holiday pay of these two as it was: a date before the
            // start date (spec 017) and a date with a half-day SIL.
            $keepsOldHolidayPay = isset($workedBeforeStart[$dateStr]) || $silDatesInPeriod->get($dateStr)?->isHalfDay();

            if (isset($beforeStart[$dateStr])) {
                // Before the start date and not worked: nothing is counted or deducted. The
                // punches are shown for HR to check, and approved overtime is paid as on any
                // day (none on a rest day).
                $dayOtMinutes = $isRestDay ? 0 : (int) ($day->approved_overtime_minutes ?? 0);
                $dayOtRate = null;
                $dayOtMultiplier = null;
                $dayOtAmount = 0.0;
                if ($this->otEnabled && $dayOtMinutes > 0) {
                    $dayOtRate = EmployeeRate::getActiveRate($employee->id, $dateStr) ?? $dailyRate;
                    $dayOtMultiplier = $this->otMultiplierFor($holiday, $isHolidayEligibleForDay, true);
                    $dayOtAmount = $this->computeOtPay($dayOtMinutes, $dayOtRate, $dayOtMultiplier);
                    $otPay += $dayOtAmount;
                    $totalOvertimeMinutes += $dayOtMinutes;
                }
                $hasPunches = $day->time_in || $day->lunch_out || $day->lunch_in || $day->time_out;
                $startText = Carbon::parse($startDate)->format('M d');

                $row = $this->withOtMultiplier(array_merge($this->beforeStartRow($dateStr), [
                    'time_in'    => $day->time_in ? $day->time_in->format('H:i') : null,
                    'lunch_out'  => $day->lunch_out ? $day->lunch_out->format('H:i') : null,
                    'lunch_in'   => $day->lunch_in ? $day->lunch_in->format('H:i') : null,
                    'time_out'   => $day->time_out ? $day->time_out->format('H:i') : null,
                    'ot'         => $dayOtMinutes,
                    'ot_rate'    => $dayOtRate,
                    'ot_amount'  => $dayOtAmount,
                ]), $dayOtMultiplier);
                if ($dayOtMinutes > 0) {
                    $row['warnings'][] = "Approved overtime before start date ({$startText}). Check the start date.";
                } elseif ($hasPunches) {
                    $row['warnings'][] = "Punches before start date ({$startText}). Check the start date or the missing punches.";
                }
                $dailyBreakdown[] = $row;
                continue;
            }

            if ($isRestDay) {
                // Rest day — whether worked or not, do NOT count in payroll
                // Still build breakdown entry below but skip all pay computation
            } elseif ($holiday && $isHolidayEligibleForDay) {
                // Holiday-eligible employee working on a holiday
                // Count in daysWorked so holiday worked amounts are included in basic pay
                $holidayDaysWorked++;
                $daysWorked++;
            } else {
                // Regular working day (or non-eligible employee on a holiday)
                $daysWorked++;
            }

            // Skip all accumulation for rest day work
            if ($isRestDay) {
                // Don't accumulate any minutes or deductions for rest days
                // Build breakdown entry and continue
                $dayRate = EmployeeRate::getActiveRate($employee->id, $dateStr) ?? $dailyRate;
                $dayPayable = (int) $day->payable_work_minutes;
                $dayHours = round($dayPayable / 60, 2);

                $dailyBreakdown[] = [
                    'date'       => $dateStr,
                    'type'       => $dayPayable > 0 ? 'rest_day_worked' : 'rest_day',
                    'status'     => $dayPayable > 0 ? 'RD-P' : 'Rest Day',
                    'time_in'    => $day->time_in ? $day->time_in->format('H:i') : null,
                    'lunch_out'  => $day->lunch_out ? $day->lunch_out->format('H:i') : null,
                    'lunch_in'   => $day->lunch_in ? $day->lunch_in->format('H:i') : null,
                    'time_out'   => $day->time_out ? $day->time_out->format('H:i') : null,
                    'work_mins'  => $dayPayable,
                    'hours'      => $dayHours,
                    'rate'       => $dayRate,
                    'late'       => (int) $day->computed_late_minutes,
                    'early'      => (int) $day->computed_early_minutes,
                    'undertime'  => 0,
                    'ot'         => (int) ($day->approved_overtime_minutes ?? 0),
                    'amount'     => 0, // NOT COUNTED — rest day work
                    'not_counted' => true,
                ];
                // The work is not paid, but the regular holiday is, as without attendance (spec 027).
                if ($holiday?->type === Holiday::TYPE_REGULAR && $isHolidayEligibleForDay && !$keepsOldHolidayPay) {
                    $dayRequired = $employee->getShiftForDate($dateStr)?->required_work_minutes ?? $this->standardMinutesPerDay;
                    $holidayEarningsDetail[] = [
                        'date'         => $dateStr,
                        'holiday_name' => $holiday->name ?? 'Holiday',
                        'holiday_type' => $holiday->type,
                        'rate'         => $dayRate,
                        'guaranteed'   => $this->workedRegularHolidayPay($dayRate),
                        'hours_worked' => $dayHours,
                        'hours_required' => round($dayRequired / 60, 2),
                    ];
                }
                continue; // Skip to next attendance day
            }

            // Accumulate minutes for tracking (non-rest-day only).
            // Overtime is PAY-based only: only CEO-approved OT hours are paid. Auto-computed OT
            // from punches (which is often just tiny amounts from late timeout) is ignored for pay.
            $totalWorkMinutes += $day->payable_work_minutes;
            $dayOtMinutes = (int) ($day->approved_overtime_minutes ?? 0);
            $totalOvertimeMinutes += $dayOtMinutes;

            // Accumulate OT pay using THIS day's active rate so a rate change
            // mid-cutoff pays the OT that follows it at the correct hourly rate.
            // Spec 018: and at the multiplier of the date (a holiday's, see otMultiplierFor).
            $dayOtAmount = 0.0;
            $dayOtRate = null;
            $dayOtMultiplier = null;
            if ($this->otEnabled && $dayOtMinutes > 0) {
                $dayOtRate = EmployeeRate::getActiveRate($employee->id, $dateStr) ?? $dailyRate;
                $dayOtMultiplier = $this->otMultiplierFor($holiday, $isHolidayEligibleForDay, isset($workedBeforeStart[$dateStr]));
                $dayOtAmount = $this->computeOtPay($dayOtMinutes, $dayOtRate, $dayOtMultiplier);
                $otPay += $dayOtAmount;
            }

            // Compute actual undertime per day: difference between required and payable
            $dayShift = $employee->getShiftForDate($dateStr);
            $dayRequired = $dayShift?->required_work_minutes ?? $this->standardMinutesPerDay;
            $dayPayable = (int) $day->payable_work_minutes;
            $dayLate = (int) $day->computed_late_minutes;
            $dayEarly = (int) $day->computed_early_minutes;
            $dayUndertime = 0;

            if (!$isRestDay || $dayPayable > 0) {
                $dayMissing = max(0, $dayRequired - $dayPayable);
                $dayAlreadyDeducted = $dayLate + $dayEarly;
                $dayUndertime = max(0, $dayMissing - $dayAlreadyDeducted);
            }

            // Get per-day rate
            $dayRate = EmployeeRate::getActiveRate($employee->id, $dateStr) ?? $dailyRate;

            $isHolidayDay = ($holiday && $isHolidayEligibleForDay);

            // Spec 015: half-day SIL on a regular working day with attendance. The worked part
            // is paid as a normal day's work up to its share of the required minutes (4 h of
            // an 8-hour shift), and only the minutes short of that share are deducted: late
            // first, the rest as undertime; leaving early is expected. The SIL half is paid in
            // 4b. The day is never paid above one day's rate; approved OT is as on any day.
            // A whole SIL, and a half on a holiday or rest day, keep the code below unchanged.
            $halfSil = $silDatesInPeriod->get($dateStr);
            $halfSilWorkShare = null;
            if ($halfSil && $halfSil->isHalfDay() && !$isHolidayDay) {
                $halfSilWorkShare = 1 - $halfSil->daysValue();
                $workRequired = (int) round($dayRequired * $halfSilWorkShare);
                $shortfall = max(0, $workRequired - $dayPayable);
                $dayLate = min($dayLate, $shortfall);
                $dayEarly = 0;
                $dayUndertime = $shortfall - $dayLate;
            }

            // Separate holiday late/UT from regular late/UT
            if ($isHolidayDay) {
                // Holiday late/UT — track separately, NOT deducted from basic pay
                $holidayLateMinutes += $dayLate;
                $holidayEarlyMinutes += $dayEarly;
                $holidayUndertimeMinutes += $dayUndertime;
                $perDayHolidayLateDeduction += $this->computeMinuteBasedAmount($dayLate, $dayRate);
                $perDayHolidayEarlyDeduction += $this->computeMinuteBasedAmount($dayEarly, $dayRate);
                $perDayHolidayUndertimeDeduction += $this->computeMinuteBasedAmount($dayUndertime, $dayRate);
            } else {
                // Regular day late/UT — deducted from basic pay
                $totalLateMinutes += $dayLate;
                $totalEarlyMinutes += $dayEarly;
                $totalUndertimeMinutes += $dayUndertime;
                $perDayLateDeduction += $this->computeMinuteBasedAmount($dayLate, $dayRate);
                $perDayEarlyDeduction += $this->computeMinuteBasedAmount($dayEarly, $dayRate);
                $perDayUndertimeDeduction += $this->computeMinuteBasedAmount($dayUndertime, $dayRate);
            }

            // Accumulate per-day gross basic (rate for each worked day)
            // For holiday days: use pro-rated amount (actual hours / required hours × rate)
            // For regular days: use full day rate
            if (!$isRestDay || $dayPayable > 0) {
                if ($isHolidayDay) {
                    // Pro-rated: only count what they actually worked
                    $proRatedAmount = $dayRequired > 0 ? round($dayRate * ($dayPayable / $dayRequired), 2) : 0;
                    $perDayGrossBasic += $proRatedAmount;
                } elseif ($halfSilWorkShare !== null) {
                    // The worked half only; the SIL half is added with the SIL pay.
                    $perDayGrossBasic += $dayRate * $halfSilWorkShare;
                } else {
                    $perDayGrossBasic += $dayRate;
                }
            }

            if ($halfSilWorkShare !== null) {
                // One breakdown row for the date: the punches, the minutes counted against the
                // worked half, and the whole amount paid for the day (worked half + SIL half).
                $dailyBreakdown[] = $this->withOtMultiplier([
                    'date'       => $dateStr,
                    'type'       => 'sil',
                    'status'     => $halfSil->label(),
                    'sil_days'   => $halfSil->daysValue(),
                    'time_in'    => $day->time_in ? $day->time_in->format('H:i') : null,
                    'lunch_out'  => $day->lunch_out ? $day->lunch_out->format('H:i') : null,
                    'lunch_in'   => $day->lunch_in ? $day->lunch_in->format('H:i') : null,
                    'time_out'   => $day->time_out ? $day->time_out->format('H:i') : null,
                    'work_mins'  => $dayPayable,
                    'hours'      => round($dayPayable / 60, 2),
                    'rate'       => $dayRate,
                    'late'       => $dayLate,
                    'early'      => 0,
                    'undertime'  => $dayUndertime,
                    'ot'         => $dayOtMinutes,
                    'ot_rate'    => $dayOtRate,
                    'ot_amount'  => $dayOtAmount,
                    'amount'     => round($dayRate
                        - $this->computeMinuteBasedAmount($dayLate, $dayRate)
                        - $this->computeMinuteBasedAmount($dayUndertime, $dayRate), 2),
                    'sil_reason' => $halfSil->reason,
                ], $dayOtMultiplier);
                continue;
            }

            // Build daily breakdown entry
            $dayHours = round($dayPayable / 60, 2);
            $dayDailyAmount = $dayRequired > 0 ? round($dayRate * ($dayPayable / $dayRequired), 2) : 0;

            $dayType = 'regular';
            if ($holiday && $isHolidayEligibleForDay) $dayType = 'holiday';
            elseif ($day->status === 'Absent' || $dayPayable <= 0) $dayType = 'absent';

            // For holiday days: amount = pro-rated based on actual hours worked
            // (late/UT already reflected in reduced amount, no separate deduction)
            $breakdownAmount = $dayDailyAmount;
            if ($dayType === 'holiday' && $isHolidayEligibleForDay && $holiday) {
                // Pro-rated: (actual hours / required hours) × daily rate
                // This naturally reduces amount when late or half-day
                $breakdownAmount = $dayDailyAmount; // already pro-rated from payable/required

                // Track holiday earnings detail for separate table
                $holidayEarningsDetail[] = [
                    'date'         => $dateStr,
                    'holiday_name' => $holiday->name ?? 'Holiday',
                    'holiday_type' => $holiday->type,
                    'rate'         => $dayRate,
                    // A regular holiday: a whole day (spec 027). A special one: the pay for the work.
                    'guaranteed'   => $holiday->type === Holiday::TYPE_REGULAR && !$keepsOldHolidayPay
                        ? $this->workedRegularHolidayPay($dayRate)
                        : $dayDailyAmount,
                    'hours_worked' => $dayHours,
                    'hours_required' => round($dayRequired / 60, 2),
                ];
            }

            $row = $this->withOtMultiplier([
                'date'       => $dateStr,
                'type'       => $dayType,
                'status'     => $day->status ?? 'Present',
                'time_in'    => $day->time_in ? $day->time_in->format('H:i') : null,
                'lunch_out'  => $day->lunch_out ? $day->lunch_out->format('H:i') : null,
                'lunch_in'   => $day->lunch_in ? $day->lunch_in->format('H:i') : null,
                'time_out'   => $day->time_out ? $day->time_out->format('H:i') : null,
                'work_mins'  => $dayPayable,
                'hours'      => $dayHours,
                'rate'       => $dayRate,
                'late'       => $dayLate,
                'early'      => $dayEarly,
                'undertime'  => $dayUndertime,
                'ot'         => $dayOtMinutes,
                'ot_rate'    => $dayOtRate,      // per-day rate used for OT pay (null if no OT)
                'ot_amount'  => $dayOtAmount,    // per-day OT pay amount
                'amount'     => $breakdownAmount,
            ], $dayOtMultiplier);
            if (!$isHolidayDay && $dayPayable <= 0) {
                // Says why nothing is paid (spec 017); the minutes are deducted the same way.
                $row['missing_punch'] = $this->lacksNeededPunch($day);
            }
            $dailyBreakdown[] = $row;
        }

        // 4b. Fill in "missing" dates so the payslip's Daily Breakdown shows the full cutoff.
        // Also treat SIL days as paid regular days — their per-day rate feeds into basic pay,
        // and they show up as SIL rows in the breakdown.
        $breakdownDateSet  = collect($dailyBreakdown)->pluck('date')->flip()->all();
        $period            = \Carbon\CarbonPeriod::create($startStr, $endStr);
        $restDayDateSet    = array_flip($mandaysData['rest_day_dates']    ?? []);
        $holidayDateSet    = array_flip($mandaysData['holiday_dates']     ?? []);
        $silDaysCount      = 0;
        $silPay            = 0;
        foreach ($period as $day) {
            $dStr = $day->format('Y-m-d');
            $isSil = $silDatesInPeriod->has($dStr);

            // SIL takes precedence — override any attendance record on this date.
            // Rewrite the breakdown for this date if it already exists.
            if ($isSil) {
                $dayRate = EmployeeRate::getActiveRate($employee->id, $dStr) ?? $dailyRate;
                $silApp = $silDatesInPeriod->get($dStr);
                // Spec 015: SIL pay for a date = that day's rate x its days (1 or 0.5).
                $silDays = $silApp->daysValue();
                $silDaysCount++;
                $silPay += $dayRate * $silDays;
                // SIL is a PAID day but NOT counted as "days_worked" (which represents actual work).
                // SIL pay is added separately below so users see the split clearly.
                if ($silApp->isHalfDay() && collect($dailyBreakdown)->contains(fn ($b) => ($b['date'] ?? '') === $dStr && ($b['type'] ?? '') === 'sil')) {
                    // A half day worked on a regular day: its row was built in step 4 with the punches.
                    $breakdownDateSet[$dStr] = true;
                    continue;
                }
                // Remove any prior entry for this date, then append the SIL row. A whole SIL
                // over a day without payable minutes keeps the minutes the pay deducts for
                // that day, so that every deducted minute is on a row (spec 017).
                $prior = collect($dailyBreakdown)->firstWhere('date', $dStr);
                $deducted = isset($prior['missing_punch'])
                    ? array_intersect_key($prior, array_flip(['late', 'early', 'undertime', 'missing_punch']))
                    : [];
                // Overtime paid on the date stays on its row (spec 018), so the rows add up to the
                // OT pay and the payslip lists it at its multiplier. Its amount does not change.
                $overtime = (float) ($prior['ot_amount'] ?? 0) > 0
                    ? array_intersect_key($prior, array_flip(['ot', 'ot_rate', 'ot_multiplier', 'ot_amount']))
                    : [];
                $dailyBreakdown = array_values(array_filter($dailyBreakdown, fn ($b) => ($b['date'] ?? '') !== $dStr));
                $dailyBreakdown[] = $deducted + $overtime + [
                    'date'   => $dStr, 'type' => 'sil', 'status' => $silApp->label(),
                    'sil_days' => $silDays,
                    'time_in' => null, 'lunch_out' => null, 'lunch_in' => null, 'time_out' => null,
                    'work_mins' => 0, 'hours' => 0, 'rate' => $dayRate,
                    'late' => 0, 'early' => 0, 'undertime' => 0, 'ot' => 0,
                    'amount' => round($dayRate * $silDays, 2),
                    'sil_reason' => $silApp?->reason,
                ];
                $breakdownDateSet[$dStr] = true;
                continue;
            }

            if (isset($breakdownDateSet[$dStr])) continue;

            if (isset($withoutStatus[$dStr])) {
                $dailyBreakdown[] = $this->noStatusRow($dStr, $unpaidAttendance->get($dStr));
                continue;
            }

            if (isset($beforeStart[$dStr])) {
                $dailyBreakdown[] = $this->beforeStartRow($dStr);
                continue;
            }

            $dayRate       = EmployeeRate::getActiveRate($employee->id, $dStr) ?? $dailyRate;
            $holidayForDay = Holiday::getHolidayForDate($dStr);

            if (isset($restDayDateSet[$dStr])) {
                $dailyBreakdown[] = [
                    'date'   => $dStr, 'type' => 'rest_day', 'status' => 'Rest Day',
                    'time_in' => null, 'lunch_out' => null, 'lunch_in' => null, 'time_out' => null,
                    'work_mins' => 0, 'hours' => 0, 'rate' => $dayRate,
                    'late' => 0, 'early' => 0, 'undertime' => 0, 'ot' => 0,
                    'amount' => 0, 'not_counted' => true,
                ];
            } elseif (isset($holidayDateSet[$dStr]) && $holidayForDay) {
                $dailyBreakdown[] = [
                    'date'   => $dStr, 'type' => 'holiday_not_worked', 'status' => 'Holiday (not worked)',
                    'time_in' => null, 'lunch_out' => null, 'lunch_in' => null, 'time_out' => null,
                    'work_mins' => 0, 'hours' => 0, 'rate' => $dayRate,
                    'late' => 0, 'early' => 0, 'undertime' => 0, 'ot' => 0,
                    'amount' => 0, 'holiday_name' => $holidayForDay->name ?? 'Holiday',
                ];
            } else {
                $dailyBreakdown[] = [
                    'date'   => $dStr, 'type' => 'absent', 'status' => 'Absent',
                    'time_in' => null, 'lunch_out' => null, 'lunch_in' => null, 'time_out' => null,
                    'work_mins' => 0, 'hours' => 0, 'rate' => $dayRate,
                    'late' => 0, 'early' => 0, 'undertime' => 0, 'ot' => 0,
                    'amount' => 0,
                ];
            }
        }
        // Keep the breakdown chronological now that fill-in rows have been appended.
        usort($dailyBreakdown, fn ($a, $b) => strcmp($a['date'], $b['date']));

        // Work before the start date, and pay the old rule gave on a date now left out: HR
        // must see both. A holiday with attendance paid nothing without payable minutes.
        $startText = $startDate === null ? '' : 'before start date (' . Carbon::parse($startDate)->format('M d') . ')';
        $holidaysLeftOut = array_diff_key(array_flip($mandaysData['left_out_regular_holiday_dates']), $attendanceDateSet, $withoutStatus);
        foreach ($dailyBreakdown as $i => $row) {
            if (isset($workedBeforeStart[$row['date']])) {
                $dailyBreakdown[$i]['warnings'][] = "Worked {$startText}. Check the start date.";
            }
            if ($silLeftOut->has($row['date'])) {
                $dailyBreakdown[$i]['warnings'][] = "SIL {$startText} is not paid. Check the start date.";
            }
            if (isset($holidaysLeftOut[$row['date']])) {
                $dailyBreakdown[$i]['warnings'][] = "Holiday {$startText} is not paid. Check the start date.";
            }
            if (isset($withoutStatus[$row['date']])) {
                $dailyBreakdown[$i]['warnings'][] = self::NO_STATUS_WARNING;
            }
        }
        // Spec 024: no day of the cutoff counts, so nothing is paid and nothing is taken.
        $notPaid = PayrollItem::notPaidWithoutStatus($dailyBreakdown);

        // 5. Check each holiday date to determine worked vs not worked
        // Note: holiday dates returned by computeRequiredMandays are already filtered
        // to only include dates where the employee was holiday-eligible on that specific date.
        $regularHolidayDates = $mandaysData['regular_holiday_dates'] ?? [];
        foreach ($regularHolidayDates as $hDate) {
            if (isset($attendanceDateSet[$hDate])) {
                $regularHolidaysWorked++;
            } else {
                $regularHolidaysNotWorked++;
            }
        }

        $specialHolidayDates = $mandaysData['special_holiday_dates'] ?? [];
        foreach ($specialHolidayDates as $hDate) {
            if (isset($attendanceDateSet[$hDate])) {
                $specialHolidaysWorked++;
            } else {
                $specialHolidaysNotWorked++;
                // Special Non-Working + not worked = no pay, no deduction (nothing to do)
            }
        }

        // 6. Compute absent days (only on required mandays)
        // SIL days that fell on required workdays count as PAID leave — not absent.
        $silRequiredCount = 0;
        if ($silDaysCount > 0) {
            $reqSet = array_flip($mandaysData['required_dates'] ?? []);
            foreach ($silDatesInPeriod as $key => $silApp) {
                // key is 'Y-m-d'
                if (!isset($reqSet[$key])) continue;
                if ($silApp->isHalfDay()) {
                    // Spec 015: a half day covers half the day. With attendance the date already
                    // counts as worked (its worked half is paid in step 4); without, the other
                    // half is absent.
                    if (!isset($attendanceDateSet[$key])) $silRequiredCount += $silApp->daysValue();
                } else {
                    $silRequiredCount++;
                }
            }
        }
        $absentDays = max(0, round($requiredMandays - $daysWorked - $silRequiredCount, 1));

        // 7. Total days actually worked (regular + holiday) — for Rice Allowance etc.
        // Note: daysWorked already includes holidayDaysWorked (added in the loop above)
        $totalDaysActuallyWorked = $daysWorked;

        // 8. Compute total days decimal (for backward compatibility)
        $shift = $employee->getShiftForDate($startStr);
        $requiredMinutes = $shift?->required_work_minutes ?? $this->standardMinutesPerDay;
        $totalDaysDecimal = $requiredMinutes > 0 ? round($totalWorkMinutes / $requiredMinutes, 4) : 0;

        // 9. Compute Basic Pay
        // For employees with multiple rates during the cutoff, use per-day accumulated values.
        // For single-rate employees, use the traditional formula.
        if ($hasMultipleRates) {
            // Per-day rate computation: gross basic = sum of day rates for required days
            // We need to also account for absent days using their specific day rate
            // perDayGrossBasic already has the sum of rates for days actually worked
            // For required mandays, we need to add rates for absent days too
            $grossBasic = round($perDayGrossBasic, 2);

            // Absent days: compute using the rate for each absent required day
            // Since we don't track which specific dates are absent, use average rate
            // Actually, grossBasic from per-day = sum of rates for worked days only
            // We want: grossBasic = sum of rates for ALL required days (worked + absent)
            // So we compute absence deduction separately and add absent day rates to gross
            $absenceDeduction = 0;
            if ($absentDays > 0) {
                // Get the required dates that were NOT worked AND not SIL (SIL is paid separately below)
                $requiredDates = $mandaysData['required_dates'] ?? [];
                foreach ($requiredDates as $reqDate) {
                    if (isset($attendanceDateSet[$reqDate])) continue;
                    $silOnDate = $silDatesInPeriod->get($reqDate);
                    if ($silOnDate && !$silOnDate->isHalfDay()) continue;
                    // A half-day SIL leaves the other half absent, at that day's rate (spec 015).
                    $absentShare = $silOnDate ? 1 - $silOnDate->daysValue() : 1;
                    $absentDayRate = (EmployeeRate::getActiveRate($employee->id, $reqDate) ?? $dailyRate) * $absentShare;
                    $grossBasic += $absentDayRate; // Add to gross so we can deduct it
                    $absenceDeduction += $absentDayRate;
                }
                $absenceDeduction = round($absenceDeduction, 2);
                $grossBasic = round($grossBasic, 2);
            }
            // Add SIL pay on top (paid leave — not deducted).
            if ($silPay > 0) $grossBasic = round($grossBasic + $silPay, 2);

            $lateDeduction = round($perDayLateDeduction, 2);
            $earlyDeduction = round($perDayEarlyDeduction, 2);
            $undertimeDeduction = round($perDayUndertimeDeduction, 2);
        } else {
            // Single rate: use per-day accumulated gross basic
            // This accounts for holiday days being pro-rated (not full day rate)
            // grossBasic = sum of regular day rates + pro-rated holiday amounts
            $grossBasic = round($perDayGrossBasic, 2);
            // For absent days, add their full rate to gross so we can deduct it
            $absenceDeduction = 0;
            if ($absentDays > 0) {
                $absenceDeduction = round($dailyRate * $absentDays, 2);
                $grossBasic += $absenceDeduction; // Add to gross so deduction brings it back down
            }
            // SIL is paid leave — add its days' pay to gross basic. No deduction.
            if ($silPay > 0) $grossBasic = round($grossBasic + $silPay, 2);

            $lateDeduction = $this->computeMinuteBasedAmount($totalLateMinutes, $dailyRate);
            $earlyDeduction = $this->computeMinuteBasedAmount($totalEarlyMinutes, $dailyRate);
            $undertimeDeduction = $this->computeMinuteBasedAmount($totalUndertimeMinutes, $dailyRate);
        }

        // Basic Pay = Gross Basic - Absences - Late - Early - Undertime
        $basePay = round($grossBasic - $absenceDeduction - $lateDeduction - $earlyDeduction - $undertimeDeduction, 2);
        $basePay = max(0, $basePay);

        // 10. OT Pay — already accumulated per day above (respects mid-cutoff rate changes).
        $otPay = round($otPay, 2);

        // 11. Compute Earnings (holiday premiums + benefits with category = 'earning')
        $earningsBreakdown = [];
        $totalEarnings = 0;
        $activeBenefits = $notPaid ? collect() : $employee->getActiveBenefitsForDate($endStr);

        // --- Holiday Pay Earnings (for eligible employees) ---
        // Basic pay (in breakdown) = pro-rated based on actual hours worked
        // Regular holiday pay (here) = a whole day's rate, however long the work was (spec 027)
        // Special holiday premium (here) = pro-rated based on actual hours worked

        // Regular Holiday + WORKED = the sum of the payslip's holiday detail, which has the amounts
        if ($regularHolidaysWorked > 0 && $dailyRate > 0) {
            $amount = 0;
            foreach ($holidayEarningsDetail as $detail) {
                // A date with a half-day SIL pays the work and the SIL only, as before spec 027.
                if ($detail['holiday_type'] === Holiday::TYPE_REGULAR && !$silDatesInPeriod->get($detail['date'])?->isHalfDay()) {
                    $amount += $detail['guaranteed'];
                }
            }
            $earningsBreakdown[] = [
                'name' => 'Regular Holiday Pay (Double Pay Premium)',
                'type' => 'holiday_guaranteed',
                'rate' => $dailyRate,
                'days' => $regularHolidaysWorked,
                'amount' => $amount,
            ];
            $totalEarnings += $amount;
        }

        // Regular Holiday + NOT WORKED = 100% of daily rate (Holiday Pay)
        if ($regularHolidaysNotWorked > 0 && $dailyRate > 0) {
            $amount = 0;
            $regularHolidayDatesAll = $mandaysData['regular_holiday_dates'] ?? [];
            foreach ($regularHolidayDatesAll as $hDate) {
                if (!isset($attendanceDateSet[$hDate])) {
                    $hRate = EmployeeRate::getActiveRate($employee->id, $hDate) ?? $dailyRate;
                    $amount += round($hRate * $this->regularHolidayNotWorkedRate, 2);
                }
            }
            $earningsBreakdown[] = [
                'name' => 'Holiday Pay (Regular)',
                'type' => 'holiday',
                'rate' => round($dailyRate * $this->regularHolidayNotWorkedRate, 2),
                'days' => $regularHolidaysNotWorked,
                'amount' => $amount,
            ];
            $totalEarnings += $amount;
        }

        // Special Non-Working + WORKED = pro-rated 30% premium
        // Breakdown already has pro-rated basic pay portion. Premium is also pro-rated.
        if ($specialHolidaysWorked > 0 && $dailyRate > 0) {
            $amount = 0;
            $specialHolidayDatesAll = $mandaysData['special_holiday_dates'] ?? [];
            foreach ($specialHolidayDatesAll as $hDate) {
                if (isset($attendanceDateSet[$hDate])) {
                    $hRate = EmployeeRate::getActiveRate($employee->id, $hDate) ?? $dailyRate;
                    // Pro-rated 30% premium based on actual hours
                    $hPayable = 0;
                    $hRequired = $this->standardMinutesPerDay;
                    foreach ($dailyBreakdown as $bd) {
                        if ($bd['date'] === $hDate && $bd['type'] === 'holiday') {
                            $hPayable = $bd['work_mins'] ?? 0;
                            break;
                        }
                    }
                    $hShift = $employee->getShiftForDate($hDate);
                    $hRequired = $hShift?->required_work_minutes ?? $this->standardMinutesPerDay;
                    $proRated = $hRequired > 0 ? round($hRate * ($this->specialHolidayWorkedRate - 1.00) * ($hPayable / $hRequired), 2) : 0;
                    $amount += $proRated;
                }
            }
            $earningsBreakdown[] = [
                'name' => 'Special Holiday Premium (30%)',
                'type' => 'holiday_guaranteed',
                'rate' => round($dailyRate * ($this->specialHolidayWorkedRate - 1.00), 2),
                'days' => $specialHolidaysWorked,
                'amount' => $amount,
            ];
            $totalEarnings += $amount;
        }

        // Special Non-Working + NOT WORKED = no pay (nothing added)

        // --- Benefit-based Earnings ---
        foreach ($activeBenefits as $benefit) {
            if ($benefit->benefitType->category !== 'earning') continue;

            $amount = 0;
            if ($benefit->benefitType->unit === 'per_day') {
                // Per day worked — use threshold-based logic for Rice Allowance etc.
                // For each attendance day:
                //   work_minutes > 360 → 1 full day
                //   work_minutes > 120 → 0.5 day
                //   work_minutes ≤ 120 → 0 days
                $thresholdDays = 0;
                foreach ($attendanceDays as $day) {
                    $dayDateStr = $day->work_date instanceof Carbon
                        ? $day->work_date->format('Y-m-d')
                        : (string) $day->work_date;

                    // Skip rest days for rice allowance
                    $isRestDay = $employee->isDayOff($dayDateStr);
                    if ($isRestDay) continue;

                    $dayMinutes = (int) $day->payable_work_minutes;
                    if ($dayMinutes > 360) {
                        $thresholdDays += 1.0;
                    } elseif ($dayMinutes > 120) {
                        $thresholdDays += 0.5;
                    }
                    // ≤ 120 minutes = 0 (no rice allowance for that day)
                }
                $amount = round($benefit->amount * $thresholdDays, 2);
            } elseif ($benefit->benefitType->unit === 'fixed' || $benefit->benefitType->unit === 'per_cutoff') {
                // Fixed per cutoff
                $amount = round($benefit->amount, 2);
            }

            if ($amount > 0) {
                $earningsBreakdown[] = [
                    'name' => $benefit->benefitType->name,
                    'type' => $benefit->benefitType->unit,
                    'rate' => (float) $benefit->amount,
                    'days' => $benefit->benefitType->unit === 'per_day' ? $thresholdDays : null,
                    'amount' => $amount,
                ];
                $totalEarnings += $amount;
            }
        }

        // 12. Compute Deductions (benefits with category = 'deduction')
        $deductionsBreakdown = [];
        $totalDeductions = 0;

        foreach ($activeBenefits as $benefit) {
            if ($benefit->benefitType->category !== 'deduction') continue;

            $amount = round($benefit->amount, 2);

            if ($amount > 0) {
                $deductionsBreakdown[] = [
                    'name' => $benefit->benefitType->name,
                    'amount' => $amount,
                ];
                $totalDeductions += $amount;
            }
        }

        // 13. Compute Gross Pay and Final Pay
        // Gross Pay = Basic Pay + OT Pay
        $grossPay = round($basePay + $otPay, 2);

        // Look up the master adjustment lines for this (employee, cutoff) so they
        // carry across recomputes and delete-and-recreate cycles; their sum is the adjustment.
        $adjustmentRows = PayrollAdjustment::rowsFor(
            $employee->id,
            $run->cutoff_start->format('Y-m-d'),
            $run->cutoff_end->format('Y-m-d')
        );
        $adjustmentLines  = PayrollAdjustment::snapshot($adjustmentRows);
        if ($notPaid && $adjustmentLines !== null) {
            $adjustmentLines = null;
            $dailyBreakdown[array_search('no_status', array_column($dailyBreakdown, 'type'), true)]['warnings'][] = self::ADJUSTMENTS_HELD;
        }
        $adjustmentAmount = PayrollAdjustment::sumOf($adjustmentLines);
        $adjustmentNotes  = PayrollAdjustment::notesFor($adjustmentRows);

        // Final Pay = Gross Pay + Earnings - Deductions + Adjustments
        $finalPay = round($grossPay + $totalEarnings - $totalDeductions + $adjustmentAmount, 2);
        $finalPay = max(0, $finalPay);

        // 14. The values of the payroll item
        return [
            'payroll_run_id'         => $run->id,
            'employee_id'            => $employee->id,
            'total_work_minutes'     => $totalWorkMinutes,
            'total_days_decimal'     => $totalDaysDecimal,
            'required_mandays'       => $requiredMandays,
            'days_worked'            => $totalDaysActuallyWorked, // includes holiday days worked
            'absent_days'            => $absentDays,
            'daily_rate'             => $dailyRate,
            'total_late_minutes'     => $totalLateMinutes + $totalUndertimeMinutes,
            'total_early_minutes'    => $totalEarlyMinutes,
            'total_overtime_minutes' => $totalOvertimeMinutes,
            'base_pay'               => $basePay,
            'late_deduction'         => round($lateDeduction + $undertimeDeduction, 2),
            'early_deduction'        => $earlyDeduction,
            'absence_deduction'      => $absenceDeduction,
            'ot_pay'                 => $otPay,
            'earnings_breakdown'     => $earningsBreakdown,
            'deductions_breakdown'   => $deductionsBreakdown,
            'total_earnings'         => $totalEarnings,
            'total_deductions'       => $totalDeductions,
            'gross_pay'              => $grossPay,
            'adjustments'            => $adjustmentAmount,
            'adjustment_lines'       => $adjustmentLines,
            'final_pay'              => $finalPay,
            'notes'                  => $adjustmentNotes,
            'daily_breakdown'        => $dailyBreakdown,
            'holiday_earnings_detail' => $holidayEarningsDetail,
        ];
    }

    /** The daily breakdown row of a date before the start date: no minutes, rate or amount. */
    protected function beforeStartRow(string $date): array
    {
        return [
            'date'   => $date, 'type' => 'before_start', 'status' => 'Before start',
            'time_in' => null, 'lunch_out' => null, 'lunch_in' => null, 'time_out' => null,
            'work_mins' => 0, 'hours' => 0, 'rate' => null,
            'late' => 0, 'early' => 0, 'undertime' => 0, 'ot' => 0,
            'amount' => 0,
        ];
    }

    /** The row of a date no employment status covers (spec 024): the punches, and nothing counted. */
    protected function noStatusRow(string $date, ?AttendanceDay $day): array
    {
        $row = ['type' => 'no_status', 'status' => 'No status'] + $this->beforeStartRow($date);
        foreach (['time_in', 'lunch_out', 'lunch_in', 'time_out'] as $punch) {
            $row[$punch] = $day?->{$punch}?->format('H:i');
        }

        return $row;
    }

    /**
     * Whether a punch a paid day needs is missing: the time in or out, or a lunch punch when
     * the shift the day was computed with has a lunch (as AttendanceComputeService decides).
     */
    protected function lacksNeededPunch(AttendanceDay $day): bool
    {
        if (!$day->time_in || !$day->time_out) {
            return true;
        }
        $shift = $day->shift_id ? Shift::find($day->shift_id) : null;

        return $shift && $shift->lunch_start && $shift->lunch_end && (!$day->lunch_out || !$day->lunch_in);
    }

    /**
     * Get the daily rate for an employee.
     * Uses employee_rates table first, falls back to legacy pay_rates.
     */
    protected function getDailyRate(Employee $employee, string $startDate, string $endDate): float
    {
        // Try employee_rates table (use the rate effective at the start of the cutoff)
        $rate = EmployeeRate::getActiveRate($employee->id, $startDate);
        if ($rate !== null && $rate > 0) {
            return $rate;
        }

        // Try midpoint of cutoff
        $midDate = Carbon::parse($startDate)->addDays(
            (int) (Carbon::parse($startDate)->diffInDays(Carbon::parse($endDate)) / 2)
        )->format('Y-m-d');
        $rate = EmployeeRate::getActiveRate($employee->id, $midDate);
        if ($rate !== null && $rate > 0) {
            return $rate;
        }

        // Fall back to legacy pay_rates table
        $payRate = PayRate::where('employee_id', $employee->id)
            ->where('effective_from', '<=', $endDate)
            ->where(function ($q) use ($startDate) {
                $q->whereNull('effective_to')->orWhere('effective_to', '>=', $startDate);
            })
            ->orderByDesc('effective_from')
            ->first();

        if ($payRate && $payRate->rate_type === 'daily') {
            return (float) $payRate->amount;
        }

        // A first rate that starts after the midpoint (a new hire, spec 014): take the first
        // one that starts inside the cutoff, so the employee is not left out. The days worked
        // are still paid at each day's own rate.
        $rate = EmployeeRate::where('employee_id', $employee->id)
            ->where('effective_date', '>', $midDate)
            ->where('effective_date', '<=', $endDate)
            ->orderBy('effective_date')
            ->value('daily_rate');
        if ($rate !== null && (float) $rate > 0) {
            return (float) $rate;
        }

        return 0;
    }

    /**
     * Compute a minute-based deduction/amount.
     * Formula: (minutes / 60 / 8) × daily_rate
     */
    public function computeMinuteBasedAmount(int $minutes, float $dailyRate): float
    {
        if ($minutes <= 0 || $dailyRate <= 0) {
            return 0;
        }

        return round(($minutes / 60 / $this->standardHoursPerDay) * $dailyRate, 2);
    }

    /**
     * The dates of the period that no employment status covers, for each employee: they are not
     * paid until HR sets the status (spec 024). Before the start date only a date with work or
     * approved overtime is one: nothing is paid on the others anyway (spec 017). The payroll
     * day rows and the run page both ask this, so the two agree.
     *
     * @param iterable<Employee> $employees
     * @return array<int, string[]> employee id => the dates, for the employees with at least one
     */
    public function daysWithoutStatus(iterable $employees, string $from, string $to): array
    {
        $employees = collect($employees);
        $schedule = new ScheduleResolver($employees, $from, $to);
        $period = array_map(fn ($day) => $day->format('Y-m-d'), CarbonPeriod::create($from, $to)->toArray());

        $found = [];
        foreach ($employees as $employee) {
            $dates = array_filter($period, fn (string $date) => $schedule->employmentStatusFor($employee, $date) === null);
            $startDate = $dates ? EmployeeActiveStatus::startDateFor($employee->id) : null;
            if ($startDate !== null && $startDate > min($dates)) {
                $worked = AttendanceDay::where('employee_id', $employee->id)
                    ->whereBetween('work_date', [$from, $to])
                    ->where(fn ($q) => $q->where('payable_work_minutes', '>', 0)->orWhere('approved_overtime_minutes', '>', 0))
                    ->pluck('work_date')
                    ->map(fn ($date) => Carbon::parse($date)->format('Y-m-d'))
                    ->all();
                $dates = array_filter($dates, fn (string $date) => $date >= $startDate || in_array($date, $worked, true));
            }
            if ($dates) {
                $found[$employee->id] = array_values($dates);
            }
        }

        return $found;
    }

    /**
     * Who would lose pay in a recompute of this draft for days without an employment status
     * (spec 024), by name: the stored item pays such a day, or the net pay becomes lower. It
     * only reads.
     *
     * @return list<array{id: int, name: string, dates: string[], from: float, to: float}>
     */
    public function lossesWithoutStatus(PayrollRun $run): array
    {
        $items = PayrollItem::with('employee')->where('payroll_run_id', $run->id)->get()->filter(fn ($item) => $item->employee !== null);
        $found = $this->daysWithoutStatus($items->pluck('employee'), $run->cutoff_start->format('Y-m-d'), $run->cutoff_end->format('Y-m-d'));
        if (!$found) {
            return [];
        }

        $calculated = $this->calculateRun($run);
        $losses = [];
        foreach ($items as $item) {
            $dates = $found[$item->employee_id] ?? [];
            [$from, $to] = [round((float) $item->final_pay, 2), round((float) ($calculated[$item->employee_id]['final_pay'] ?? 0), 2)];
            $paid = array_filter(PayrollItem::dayRows($item->daily_breakdown), fn ($row) => in_array($row['date'] ?? null, $dates, true)
                && (float) ($row['amount'] ?? 0) + (float) ($row['ot_amount'] ?? 0) > 0);
            if ($dates && ($paid || $to < $from)) {
                $losses[] = ['id' => $item->employee_id, 'name' => $item->employee->display_name, 'dates' => $dates, 'from' => $from, 'to' => $to];
            }
        }
        usort($losses, fn ($a, $b) => mb_strtolower($a['name']) <=> mb_strtolower($b['name']) ?: $a['id'] <=> $b['id']);

        return $losses;
    }

    /**
     * The holiday pay of a regular holiday with an attendance row (spec 027), the one place that
     * decides it: a whole day at the rate of that date, however long the work was, also with no
     * payable minutes. The payslip detail holds it and the earnings line adds the detail up.
     */
    protected function workedRegularHolidayPay(float $dayRate): float
    {
        return round($dayRate * ($this->regularHolidayWorkedRate - 1.00), 2);
    }

    /**
     * The OT multiplier of a date (spec 018), the one place that chooses it: on a holiday the
     * employee is eligible for on that date, the holiday's worked rate × the holiday-OT factor
     * (regular 2.6, special 1.69); on any other date, and on any date before the start date
     * (spec 017: no holiday applies before it), 1.25.
     */
    protected function otMultiplierFor(?Holiday $holiday, bool $isHolidayEligible, bool $beforeStart): float
    {
        if (!$holiday || !$isHolidayEligible || $beforeStart) {
            return $this->otMultiplier;
        }
        $workedRate = $holiday->type === Holiday::TYPE_REGULAR ? $this->regularHolidayWorkedRate : $this->specialHolidayWorkedRate;

        return round($workedRate * $this->holidayOtFactor, 4);
    }

    /**
     * The day row with the multiplier its overtime was paid at, after its OT rate (spec 018). A
     * row without paid overtime gets no key, so it is stored exactly as before.
     */
    protected function withOtMultiplier(array $row, ?float $multiplier): array
    {
        if ($multiplier === null) {
            return $row;
        }
        $at = array_search('ot_rate', array_keys($row), true) + 1;

        return array_slice($row, 0, $at, true) + ['ot_multiplier' => $multiplier] + array_slice($row, $at, null, true);
    }

    /**
     * Compute OT pay.
     * Formula: (ot_minutes / 60 / 8) × daily_rate × the day's OT multiplier
     */
    protected function computeOtPay(int $otMinutes, float $dailyRate, float $multiplier): float
    {
        if ($otMinutes <= 0 || $dailyRate <= 0) {
            return 0;
        }

        return round(($otMinutes / 60 / $this->standardHoursPerDay) * $dailyRate * $multiplier, 2);
    }
}
