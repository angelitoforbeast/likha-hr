# 019: A day without an employment status is not holiday-eligible, and payroll warns about it

## Why
ScheduleResolver::isHolidayEligible returns true when no employee_status_history row covers the date (`return $status ? (bool) $status->holiday_eligible : true;`). On live data 35 of 52 active employees have no status row at all and 4 have gaps (one Training row ended 2026-12-03 with nothing after it, so a worked special day on 2026-12-08 got the 30% premium). The owner decided: a date with no covering status row is NOT holiday-eligible, and payroll must warn so HR fills the status.

## Decisions already made (don't reopen)
| Decision | By / reason |
|---|---|
| No covering status row on a date → not holiday-eligible (regular not-worked pay 0, no regular 2.00 / special 1.30 premium, OT on that day stays 1.25 per spec 018). Same for employees with no rows at all and for gaps after an ended row. | The owner, after being told 35 employees lose holiday pay until HR fills their status: "Not eligible + warning". |
| Do not carry the last known status forward; do not backfill any data. | Reviewer's default: the rule is "no row = not eligible", HR fills the rows. |
| Warning 1, per day: when a holiday date falls on a day the employee has no covering status row, the payroll day row gets a warning, shown like the existing ones (PayrollService `$row['warnings'][]` / `$dailyBreakdown[$i]['warnings'][]`, surfaced by PayrollMinutes as "Needs check: …"). Text (English): "No employment status on this date, so the holiday is not paid. Set the employee's status." Only on holiday dates (not every day without a status). | Reviewer's default, follows the spec 017 warnings precedent. |
| Warning 2, per run: the payroll run page (the screen where a draft run is reviewed, recomputed and finalized) shows a count and list of employees in the run who have at least one holiday date in the period without a covering status row, e.g. "3 employees have no employment status on a holiday in this period. Their holiday is not paid until the status is set." with each employee linked to where the status is edited, if such a page exists. It warns; it does not block finalize. | Reviewer's default; finalize stays the HR's call. |
| Page text is English. | Owner's standing rule. |

## Stories (add to qa/stories.md as a new section for 019)
- S-019-1 Regular holiday, employee with no status rows, not worked → no holiday pay; the day shows the warning.
- S-019-2 Regular holiday, no status rows, worked → paid as an ordinary day (no 2.00 premium), OT 1.25; warning shown.
- S-019-3 Special day worked, Training row ended before it with nothing after (the 2026-12-08 case) → no 30% premium; warning shown.
- S-019-4 Holiday covered by a Probationary/Regular row → unchanged from today (premiums, spec 018 OT multipliers); no warning.
- S-019-5 Holiday covered by a Training/Hybrid/Independent Contract row → not eligible as today, NO missing-status warning (the status exists).
- S-019-6 Holiday before the employee's start date → existing before-start behaviour and warnings unchanged; no missing-status warning added on top.
- S-019-7 Run page lists the employees with a missing status on a holiday in the run's period, with the count; a run with none shows nothing.
- S-019-8 Non-holiday days without a status → no warning, pay unchanged.

## Done when
- New tests for every story above, written first and shown failing before the fix (evidence file), passing after.
- Every other place that asks holiday eligibility (Employee::isHolidayEligibleForDate, computeRequiredMandays, PayrollService) follows the new rule through ScheduleResolver; grep shows no other "default eligible" path.
- `php artisan test` full suite: adds no new failures versus the base (known date-bound failure ApprovalsPageTest::test_s_10_1_nav_count_and_list may stay; import tests that are flaky only in parallel must pass alone; record both runs in evidence).
- Existing tests that relied on "no status = eligible" are adjusted by giving their fixture employees an explicit eligible status row, not by weakening assertions; list each adjusted test in the result.
- payroll:compare still works (run its tests).

## Out of scope
Backfilling status rows; any migration; changing which statuses are eligible; rest-day-holiday OT; the NET PAY formula on the run list/PDF; recomputing any run; deploying.
