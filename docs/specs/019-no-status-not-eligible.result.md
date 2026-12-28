# 019 - Result

## Plan

Base: 045912d (live main, 018 on top of 010 + 017), 569 tests, 1 failure (`ApprovalsPageTest::test_s_10_1_nav_count_and_list`, date-bound), `019-evidence/baseline-045912d.txt`.

1. **The rule in one place.** `ScheduleResolver::employmentStatusFor()` returns the status of the row that covers the date, or null. `isHolidayEligible()` is now `(bool) employmentStatusFor()?->holiday_eligible`: no covering row (none at all, or a gap after a row ended) is not eligible. `Employee::isHolidayEligibleForDate`, `computeRequiredMandays`, `PayrollService` (worked holiday, not-worked holiday, OT multiplier of 018) and `resolve()` all ask it, so they all follow it. No status is carried forward and no data is written.
2. **Warning 1, per day.** `PayrollService::holidaysWithoutStatus($employees, $from, $to)` gives, per employee, the holidays of the period from the start date on that no status row covers. The payroll day row of each such date gets `warnings[]` = "No employment status on this date, so the holiday is not paid. Set the employee's status." (`PayrollService::MISSING_STATUS_WARNING`). It is shown like the 017 warnings: on the payslip (top and the day's row), in the print view and in the CSV notes as "Needs check: …", all through `PayrollMinutes`.
3. **Warning 2, per run.** The run page asks the same method for every employee with an item in the run (whatever the list's filters) and, on a draft, shows the count, the sentence of the spec, and each name linked to `/employees/{id}/edit#employment-status` (the Employment Status card, which got that id) with the dates. The finalize confirmation repeats the count. Finalize is not blocked.
4. **Tests first** under `tests/Feature/NoStatus/`, red on 045912d.

## What shipped

Code: 55856c5. The commit after it contains only this result, the stories and the suite evidence.

- `app/Services/ScheduleResolver.php`: `employmentStatusFor()`, and `isHolidayEligible()` without the "no status = eligible" default.
- `app/Models/Employee.php`: the docblock of `isHolidayEligibleForDate`, and the spec 017 "left out before the start date" check (see Rulings 1).
- `app/Services/PayrollService.php`: `MISSING_STATUS_WARNING`, `holidaysWithoutStatus()`, and the warning in the loop that adds the 017 warnings.
- `app/Http/Controllers/PayrollController.php`: `missingStatusOf($run)` for the run page (drafts only).
- `resources/views/payroll/show.blade.php`: the warning block above the run's buttons, and a line in the finalize confirmation.
- `resources/views/employees/edit.blade.php`: `id="employment-status"` on the Employment Status card, for the link.
- `app/Services/PayrollMinutes.php`: a docblock only.
- No migration, setting, table, route, permission or outside call. Nothing is backfilled.

### Every place that asks holiday eligibility

`git grep -n "isHolidayEligible\|holiday_eligible" -- app` after the change:

| Place | Follows the new rule |
|---|---|
| `ScheduleResolver::isHolidayEligible` | Is the rule |
| `ScheduleResolver::resolve` (the staff schedule feed, `/api/staff-schedule`) | Yes: a holiday without a status is now `scheduled: true` on the employee's shift, as for any not-eligible status (see Rulings 3) |
| `Employee::isHolidayEligibleForDate` | Yes, through ScheduleResolver |
| `Employee::computeRequiredMandays` (required days, holiday dates) | Yes, through `isHolidayEligibleForDate` |
| `PayrollService` (worked holiday, not worked, OT multiplier, required days) | Yes, through `isHolidayEligibleForDate` |
| `Employee::computeRequiredMandays`, dates before the start date (017 warning) | Asks the status directly; a warning only (Rulings 1) |
| `EmploymentStatusController`, settings page | The flag of a status, not a date |

No other "default eligible" path: the old `: true` default is gone. The only `?->holiday_eligible !== false` is the 017 warning of Rulings 1, which decides a warning and no pay. SIL, rates, benefits and attendance don't read holiday eligibility. The Attendance Calendar doesn't either (it reads only rest days and shifts from ScheduleResolver).

## Evidence per done-when item

1. **New tests for every story, red first, green after.** `tests/Feature/NoStatus`, 13 tests.
   - **First red run** (`019-evidence/red-tests-before-fix.txt`, the first commit d152f2d on 045912d's code): 12 tests, 8 failed. The 4 that passed check what stays the same: S-019-4 (eligible rows), S-019-5 (not-eligible rows, no warning), S-019-8 (no holiday) and the "nothing to show" case of S-019-7.
   - **Second red run** (`019-evidence/red-tests-final-on-base.txt`): the tests as committed with the fix, run on 045912d's code (app/ and resources/ set back, then restored). 9 of 13 failed, the same 4 passed. Changed after the first run: S-019-1 reads the payslip of the item saved last (each compute saves new items), S-019-3's earnings are listed in the order the calculation adds them, S-019-7 also checks the finalize confirmation, and the compare test is new. The three adjusted existing tests pass on 045912d's code too.
2. **One rule through ScheduleResolver:** the table above, and `NoStatusPayTest::test_s_019_one_rule_for_every_caller`.
3. **Full suite:** **582 tests, 168,515 assertions, 1 failure**, run once in one process at 55856c5 (`019-evidence/full-suite-after.txt`). The failure is the date-bound `ApprovalsPageTest::test_s_10_1_nav_count_and_list`, at the same line 160 as at 045912d. At 045912d: 569 tests and the same one failure (`019-evidence/baseline-045912d.txt`). Both runs also show the 2 warnings of `AdjustmentMigrationTest` (the worktree has no `.env` file to read). No import or biometrics test failed, so none needed a run alone; no parallel run was made.
4. **Adjusted existing tests** (each relied on "no status = eligible"; each employee now gets an explicit eligible status row from 2026-01-01; no assertion changed):
   - `HalfSil/HalfDaySilTest::test_s_015_6_half_sil_on_special_holiday` (Employee Two of the Approvals fixtures has no status row).
   - `ScheduleFeed/FeedScheduleTest::test_a_holiday_with_its_name_and_not_for_an_ineligible_status` (Employee One).
   - `ScheduleFeed/FeedShapeTest::test_exact_keys_and_no_forbidden_field` (Employee Holiday).
5. **payroll:compare still works:** `Payslip/CompareCommandTest` (5 tests) and `HolidayOt/HolidayOtScreensTest::test_s_018_2_2_compare` pass in the full run, and every `item()` call of the 017/018/019 tests runs compare and checks it finds no difference with what was saved. New: `NoStatusPayTest::test_s_019_compare`: on a draft computed while the holiday was paid, compare lists only that employee (`total_earnings: 645.00 -> 0.00`, `daily_breakdown 2026-11-19 type: holiday_not_worked -> absent`, the new `warnings`, total −645.00) and writes nothing.

### Before and after

Figures from the tests: made-up employees at 645.00, the twin has a Regular row.

| Case | Before (no status = eligible) | After |
|---|---|---|
| S-019-1 regular holiday not worked | Holiday Pay 645.00 | day absent, 0.00; warning |
| S-019-2 regular holiday worked, 60 OT min | premium 645.00, OT 209.63 at 2.6 | no premium, OT 100.78 at 1.25; net −753.85; warning |
| S-019-3 special day worked after an ended Training row | 30% premium 193.50 | none; warning |
| S-019-4 Probationary / Regular row | net 3,119.39 | the same |
| S-019-5 Training / Hybrid / Independent Contract row | not eligible | the same, no warning |
| S-019-6 holiday before the start date, not worked | nothing paid, "Holiday before start date" warning | the same |
| S-019-6 holiday worked before the start date, no row on that date | regular-holiday premium 645.00 | none (see Questions 1) |
| S-019-8 no holiday | — | the same to the cent, no warning |

### `git diff 045912d --stat`

At 55856c5. The last commit adds this result, `019-evidence/full-suite-after.txt`, `019-evidence/red-tests-final-on-base.txt` and slice 019 in `qa/stories.md`.

```
 app/Http/Controllers/PayrollController.php       |  26 +-
 app/Models/Employee.php                          |  11 +-
 app/Services/PayrollMinutes.php                  |   2 +-
 app/Services/PayrollService.php                  |  47 +++-
 app/Services/ScheduleResolver.php                |  24 +-
 docs/specs/019-evidence/baseline-045912d.txt     |  14 +
 docs/specs/019-evidence/red-tests-before-fix.txt | 198 ++++++++++++++
 docs/specs/019-no-status-not-eligible.md         |  33 +++
 resources/views/employees/edit.blade.php         |   2 +-
 resources/views/payroll/show.blade.php           |  17 +-
 tests/Feature/HalfSil/HalfDaySilTest.php         |   4 +
 tests/Feature/NoStatus/NoStatusPayTest.php       | 312 +++++++++++++++++++++++
 tests/Feature/NoStatus/NoStatusRunPageTest.php   | 100 ++++++++
 tests/Feature/NoStatus/NoStatusTestCase.php      | 119 +++++++++
 tests/Feature/ScheduleFeed/FeedScheduleTest.php  |   3 +
 tests/Feature/ScheduleFeed/FeedShapeTest.php     |   3 +
 16 files changed, 902 insertions(+), 13 deletions(-)
```

## Story changes

Added slice 019 to `qa/stories.md`: S-019-1 to S-019-8 as in the spec, plus S-019.1.9 (one rule for every caller), S-019.1.10 (compare) and S-019.3 (the full suite), and one owner check (run `payroll:compare` on the drafts before anyone recomputes). No earlier story changed; the three adjusted tests keep their stories and assertions.

## Rulings

1. **S-019-6, the 017 warning "Holiday before start date (…) is not paid. Check the start date."** It was given only when the employee was eligible on that date. A status row usually starts on the start date, so a date before it has no row; under the new rule the warning would have disappeared for almost everyone. To keep it "unchanged" as S-019-6 says, its check now asks "is there a status that says not eligible" instead of "is the employee eligible": no row still warns, a Training row still doesn't. **This is an exception to "no row = not eligible", for a warning only;** nothing before the start date is paid either way. If the owner prefers the strict rule there too, it is a one-line change and the warning then shows only for employees with an eligible row before their start.
2. **Which days get the missing-status warning:** every payroll day row on a holiday (regular or special) on or after the start date that no status row covers: worked, not worked, a rest day, or SIL. Dates before the start date never get it (S-019-6). An employee without a start date gets it on every such holiday.
3. **The staff schedule feed changes too.** `ScheduleResolver::resolve()` decides "holiday" only for eligible employees, so an employee without a status is now listed as `scheduled: true` on their shift on a holiday (before: `reason: holiday`), the same as a Training employee today. Payroll counts that day as a working day, so the two agree. Whatever reads the feed will see these employees as due to work on holidays (see Questions 2).
4. **The run page warning reads the status rows as they are now**, not the stored items. After HR sets a status the employee leaves the list at once, but the draft still holds the old pay until it is recomputed. It is shown on drafts only (as the pending-requests warning); a final run shows nothing.
5. **A gap counts:** a date between a row that ended and one that starts later has no status (S-019-3).

## Questions (stop and report)

1. **A holiday worked before the start date** with no status row on that date: before 019 it got the holiday premium (017 runs a worked day before the start through the normal code, see 018 Questions 1); now it is not eligible and gets none, with only the "Worked before start date" warning. That follows "no row = not eligible", but S-019-6 says before-start behaviour is unchanged. Keep it as is, or pay the premium there? Nothing else was changed.
2. **The staff schedule feed** (Rulings 3): about 35 employees will show as scheduled on holidays until HR sets their status. Is that wanted, or should the feed keep "holiday" for them?
3. **The run page list after a status is set** (Rulings 4): it disappears before the recompute. Should it say "then recompute", or should it follow the stored items instead?

## Merge danger

- **A push to main deploys to production.** Don't push before it's approved.
- **Stored data:** nothing is changed. Stored items keep what they paid. Final runs can't be recomputed.
- **What a recompute of a draft changes:** for every employee without a status on a holiday of the period: no Holiday Pay on a not-worked regular holiday (the day becomes absent), no regular or special premium on a worked one, OT 1.25 instead of 2.6 / 1.69, and the new warning on the row. On live data that is up to 35 employees with no rows and 4 with gaps, on every holiday of the period.
- **Before anyone recomputes:** HR sets the missing statuses (the run page lists them), then run `php artisan payroll:compare <run>` on each draft and review it.
- **Revert:** `git revert` of 55856c5 brings back "no status = eligible". Items saved after 019 keep their warnings until recomputed.
- **Not verified:** MySQL, the real data, the real styles. Tests use SQLite.

## Release on top of 021 and 022 (2026-12-29)

Merged on b8b636b (live, 021 and 022). One change to 019 itself: the names in the run page's warning lead to the person's row on the Missing Status screen when they are active, have no status today and the user may open that screen; else to the Employment Status card of the employee page, as before (a gap in the past, an inactive employee).

**The owner's order (2026-12-29): the statuses are fixed first.** Release only when both hold:

1. The number of active employees without a status today is 0. Read-only, on the server:

   ```
   mysql hr_attendance -N -e "SET SESSION TRANSACTION READ ONLY; SET @d = DATE(UTC_TIMESTAMP() + INTERVAL 8 HOUR); SELECT @d, COUNT(*) FROM employees e WHERE e.status = 'active' AND NOT EXISTS (SELECT 1 FROM employee_status_history h WHERE h.employee_id = e.id AND h.effective_from <= @d AND (h.effective_until IS NULL OR h.effective_until >= @d))"
   ```

2. Nobody with an item in a current draft gets a lower pay from the rule. That count of 0 does not prove it: a status entered with a later first day leaves the earlier holidays uncovered.

**Later the same day** the owner made the rule wider: a day without a status is not paid at all (spec 024, `024-no-status-no-pay.result.md`). What this file says about the pay of such a day, its warning text, the run page list and the release conditions is replaced by 024. The one rule for holiday eligibility stays as here.
