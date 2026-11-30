# 017 - Result

## Plan

Base: 66a7bd1, 461 tests, 1 failure (`ApprovalsPageTest::test_s_10_1_nav_count_and_list`, date-bound).

1. **Start date, one place.** `EmployeeActiveStatus::startDateFor($employeeId)`: one query per employee. It takes the earliest row by `effective_from`. If two rows share that date, the later-created one counts, as in `ScheduleResolver`. It returns that date when the row is `active`, otherwise null (payroll works as today).
2. **Calculation** (`PayrollService`). Before the start, a date with payable minutes above 0 goes through the present code untouched. Every other date before the start is left out of required days, holidays, rest days and SIL, and out of the attendance loop. It becomes a `before_start` row with its punches. `Employee::computeRequiredMandays` gets an optional list of dates to leave out.
   - Approved overtime stays paid as today. The spec takes away no overtime, so a date with approved overtime and no payable minutes keeps it and shows a warning.
   - Warnings are stored as text on the row, so no start date is stored and an old payslip keeps what it said.
3. **Missing punch.** A regular row with attendance and no payable minutes gets `missing_punch` true or false. It is true when the times a full day needs are not all there: in and out, plus both lunch times when the shift that computed the day has a lunch. No other row gets a new key, so payslips without such a day are stored exactly as before. The stored minute and amount columns do not change.
4. **Display.** A new `PayrollMinutes` reads one stored item, for the payslip, the list, its totals, the print view and the CSV. It splits the minutes only when the rows add up to the stored totals, and the amounts only when the same rounding as the calculation gives the stored amounts. Then:
   - the split is exact to the cent: separate lines;
   - the minutes are known but the amounts cannot be split exactly: one combined line that names each kind;
   - the rows are missing or do not add up: the present lines.
5. **`payroll:compare {run}`.** `PayrollService::calculateRun()` returns the values and saves nothing. `computePayroll()` saves exactly those values, and the command compares them with the stored items. It prints ids, dates, minutes, amounts and the row type codes. Names, notes, reasons and punch times are never printed.
6. **Tests.** A copy of the calculation at 66a7bd1 is kept in `tests/` only, and every case is compared with it. Every computed case also checks that the calculation's values are the saved ones.
7. **Then:** stories, the preview page, the before-and-after table, the full suite and this result.

Nothing here changes pay beyond the decisions. The pay changes that cases 1.5 and 1.7 ask for will be listed, with their amounts, under Rulings.

## What shipped

Code: b659e95 and e49a55a. The commit after e49a55a contains only this result and the final suite evidence.

- **Start date:** `EmployeeActiveStatus::startDateFor()` is the only place with the rule, and makes one query per employee. `Employee::computeRequiredMandays()` can leave out given dates.
- **Calculation:** `PayrollService::calculateRun()` returns the values and saves nothing. `computePayroll()` deletes the old items and saves exactly those values, in one transaction as before.
  - A date before the start with payable minutes follows the old code unchanged and gets a warning.
  - Any other date before the start becomes a `before_start` row.
  - A regular day with attendance but no payable minutes gets `missing_punch` true or false. This changes no amount.
- **Display:** `PayrollMinutes` is used by the payslip, list, totals, print view and CSV.
- **Command:** `payroll:compare {run}`.
- No migration, route, permission, setting or package.

### Combined with 010 (code: 8dd4ac8, on d872bfb0)

Spec 010 is released first, at d872bfb0. The eight 017 commits, 66a7bd1..1f4f989, were cherry-picked onto it in order, followed by one combined commit, 8dd4ac8. **The commits named elsewhere in this result are the originals. On this branch, the code commits are 76b8744, 09e145e, 74a14e6 and 8dd4ac8.** No migration was added.

**Conflicts:** only in b659e95, and both behaviours were kept.
- **Run page:** 010's readiness, edit button, lines and name suggestions, plus 017's minutes.
- **CSV, start and end of each row:** 010's line columns, `csvText()` and empty escape character; 017's Late and Early values; and `csvText()` around the whole of 017's note.
- **`computePayroll()`:** 010's `ready()` check comes first, outside the transaction. Then 017's transaction starts, with `lockDraft()` as its first query.

The merged payroll methods and both views' adjustment and minutes parts were read. Against c67a13d, `PayrollService` differs only by 010's readiness check, lookup, sum, note and `adjustment_lines` value. `PayrollAdjustment`, `PayrollItem` and `saveAdjustment()` are the same as in d872bfb0.

- **Locks:** create, recompute and finalize use `lockDraft()`. Create and recompute keep 010's readiness check; finalize has none, as in 010. `saveAdjustment()` keeps 010's own lock on the run as its first query, then locks the item, then its lines. `lockDraft()` isn't used there because its exception would replace 010's 403 and 404 answers. A save that waited for a recompute gets a 404 and writes nothing. A save after finalize gets a 403 and changes nothing.
- **`payroll:compare`:** lines are compared by name, centavos, note and order, however their JSON is written. Null and an empty list are the same. A difference only in names is a label change, if the adjustment and final pay are the same. A difference only in order is a real one. Line names and notes are never printed. Items filled in by 010's migration match a fresh calculation. Before that migration, the command stops with a message and writes nothing.
- **Pay:** `CombinedPayTest` uses 800 made-up employees (4 seeds of 200) with 8 kinds of adjustments: none, one and several lines, rows without a name, note-only rows, mixes, and lines that add up to 0.
  - **017 alone (a copy of c67a13d):** every pay amount is the same when the adjustment total is the same.
  - **010 alone (a copy of d872bfb0):** adjustments, lines, notes and overtime are the same. The changes listed under Pay changes explain every other difference to within 3 centavos. Employees whose basic pay is cut off at 0 (fewer than 10 per seed) are left out of that check only.
  - The earlier fuzz script, unchanged, gives the same four pay hashes as 017 alone.
  - Example 1.1 pays **3,010.33**, and **3,090.33** with +100 and −20. A payslip with late, undertime and missing-punch lines, overtime, rice, SSS, +100 and −20 adds up line by line to its net pay.
- **Tests:** Payslip 76, Adjustments 18, HalfSil 22, Rates 27 and Overnight 35 all pass. **Full suite on 8dd4ac8, run once:** Tests: 555, Assertions: 115504, Failures: 1. The one failure is the date-bound `test_s_10_1_nav_count_and_list`, with the same pattern at line 160. Before `payroll:compare` was changed, only its five tests for this part failed. The copy of the old calculation is now made from d872bfb0, and the old save form in the tests uses lines.

### Amendment 017-1 (code: c67a13d)

**Full suite on c67a13d:** 520 tests, 84,399 assertions, 1 failure: the same date-bound `test_s_10_1_nav_count_and_list` as at 66a7bd1 (461 tests), with the same pattern at line 160. **New tests:** all 59 in `tests/Feature/Payslip` pass (80,123 assertions), and the changed PHP files pass `php -l`. Before any of its code, 27 tests failed (20 failures and 7 errors), including the existing ones that expect the new warnings list, message or last line. Item 3's tests passed at once, because the calculation doesn't change. Example 1.1 still pays **3,010.33**. The numbers elsewhere under Evidence are from e49a55a, except for the before-and-after table and the pay changes.

| Item | Result | Tests |
|---|---|---|
| 1 Warnings for SIL or holiday pay left out | Fixed. A row can now have several warnings (`warnings`, a list). 017 was never released, so no stored item uses the old single one. A holiday with an unpaid punch paid nothing before, so only the punch is shown | `StartDateTest::test_s_017_1_8_*` |
| 2 Locks | Fixed, see below. `payroll_runs` has no `finalized_at`. A stale second click could still change who locked the dates, and when; now it changes nothing | `RunLockTest` (8 tests) |
| 3 Pay changes | Added and tested without changing the calculation. **0.02 wasn't the largest**: 0.03 and 0.06 are tested too | `StartDateTest::test_s_017_1_9_*` |
| 4 Start after the cutoff | Fixed. The new message is on all four screens and files; pay stays 300.00 | `StartDateTest::test_s_017_1_2_*` |
| 5 `payroll:compare` | Fixed. An employee with only the new mark isn't listed, but is counted in `Label changes only`. Someone with other changes is listed, with the mark. The output and help say what it can't show | `CompareCommandTest::test_s_017_4_4_*`, `test_s_017_4_5_*` |
| 6 CSV notes | Fixed. The note comes after HR's, with the same 18 columns | `RunAndFilesTest::test_s_017_3_3_*` |

**How the lock works.** `PayrollService::lockDraft()` is the first query in the recompute and finalize transactions. It locks the run's row with `FOR UPDATE` and reads it again. It stops if the run is final or deleted, with a clear message and no changes.
- By default, MySQL uses REPEATABLE READ. A transaction's plain reads all use one snapshot, taken at its **first plain read**. A locking read gets the latest saved row and doesn't take that snapshot. So everything the calculation reads after the lock includes all changes saved while it waited, including another recompute. A plain read before the lock would keep an older snapshot. Nothing calls `computePayroll()` inside another transaction; new code mustn't either.
- The page's own read of the run comes before the transaction, so it doesn't affect the snapshot. The calculation uses the run from the lock, including its dates.
- Finalize now sets the run to final and locks its dates together, or does neither. Because this holds several date locks at once, it tries up to 3 times if it hits a deadlock or a lock wait times out.
- A second recompute waits for the first. If it waits longer than MySQL allows (50 seconds by default), it stops with an ordinary error page and changes nothing.
- `payroll:compare` uses the same calculation without a lock or a transaction. Changes saved while it runs can mix old and new data, so run it when nobody is editing.

| Path that changes a run or its items | Shares the lock? |
|---|---|
| Create and compute, Recompute, Finalize | Yes |
| Save adjustment (010) | **Yes, with 010's own lock on the same row.** It locks the run, then the item, then its lines. After a recompute, the old item isn't found, so it writes nothing. After finalize, it changes nothing. This replaces the old adjustment save that amendment 017-1 listed here |
| Delete run | **No, not worse.** Deleting the run's row waits for the lock, then the database deletes the items. A recompute that comes later says the run no longer exists. A final run can still be deleted, as today, and its dates stay locked |
| Database cascades (deleting an employee, or the user who created the run) | No. They work as before |
| `payroll:compare`, screens and exports | They change nothing and take no lock |

**What SQLite can't show:** one session waiting for another, deadlocks and retries, lock timeouts, MySQL's snapshot, or the real `FOR UPDATE` (the tests put it in as a comment). The tests check the order of the queries, that the calculation uses changes made just after the lock, the final and deleted checks, that an error in recompute or finalize rolls everything back, and that compare takes no lock.

**Known points, left as they are:** an unpaid half-day SIL keeps its present label; a day opened with no times is a missing-punch day; the combined line; the rounding rules; the rate rules. **Not updated yet:** the preview (it still matches e49a55a, without the new warnings).

### Every place that shows these numbers

| Place | Status |
|---|---|
| Payslip and its browser print (top, deduction lines, daily table, totals) | **Changed:** split minutes, `Missing punch`, `Before start`, warnings |
| Payroll run list and its totals | **Changed:** Late, UT and a new Missing Punch Min column; check text with an icon; the formula names missing punch |
| Print / PDF (`export-pdf`, a page for the browser to print) | **Changed:** Late, UT and a new Missing Punch column; check text. Its totals are amounts only and stay as they are |
| CSV | **Changed, same columns and order:** Late Min and Late Ded. are late only. Early Min and Early Ded. hold undertime plus missing punch, so the two deductions still add up. Notes keeps HR's note and adds the missing punch and any check. An item whose late amount isn't known keeps its stored values in all four columns |
| Required days, days worked, absent days and absence deduction (payslip, list, print view, CSV) | No display change needed, because their names are right. Their values follow the new start date only after a recompute |
| `payroll:compare` | **New:** prints the stored columns, not the split display |
| List of payroll runs, dashboard | No change needed, because they show only run and item counts |
| `PayrollItem::basic_pay_breakdown` | No change needed, because nothing uses it |
| Saving an adjustment | No change needed, because it returns only the final pay |
| Attendance calendar, viewer, CSV and print; approval previews; staff schedule feed | No change needed, because they show attendance or schedules, not payroll items. The calendar is out of scope |

## Evidence per done-when item

1. **Every case has a passing test:** 43 tests, 79,027 assertions (`017-evidence/case-tests-green.txt`).
   - First red run: all 43 failed, but only because the new code didn't exist.
   - Second red run, with only `calculateRun()`, the command and a temporary reader showing the old numbers: **31 failed and 12 passed**. `017-evidence/red-tests-before-code.txt` lists which.
   - So 7 of the 9 command tests were only red while the command didn't exist. The other 5 that passed check that something stays the same.
   - After the red runs I corrected my own test data and expectations: punches that attendance assigns differently, a count of paid combinations, an hours total, and Windows line endings. I also added the damaged rows (red first), the `12.0` minutes and the one-centavo case. No expected pay was changed to make a test pass, except that correcting the punches changed the amounts they produce.
2. **Full suite:** 504 tests, 83,303 assertions and 1 failure at e49a55a. At 66a7bd1 it was 461 tests and the same failure: `ApprovalsPageTest::test_s_10_1_nav_count_and_list`, the same date pattern at line 160 (`017-evidence/`). All 12 changed or new PHP classes pass `php -l`. The tests render all three changed views.
3. **Before and after:** the table below. Example 1.1 is **3,010.33 before and after**.
4. **Places:** the table above.
5. **Stories:** slice 017 is in `qa/stories.md`. The diff is at the end of this section.
6. **Preview:** `017-preview.html` was rendered from the real old and new payslip and list views with made-up people. Nothing loads from outside, and the styles are simplified. I checked its screenshot, which showed dates wrapping onto two lines. I fixed that on the page and checked the first pair again.
7. **Local commits only:** nothing was pushed, fetched, pulled or merged. Merge danger is below.

### Before and after

From the final full run. **Before** is what the payslip's top section showed with the 66a7bd1 calculation: Late included the remaining undertime and every missing-punch minute, and UT was only the early minutes. **After** is the new calculation and display. "Minutes deducted" is the amount for Late, UT and Missing punch together.

| Case | | Required | Worked | Absent | Late | UT | Missing punch | Absence ded. | Minutes deducted | Basic pay | Final pay |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 1.1 example | before | 14 | 8 | 6 | 492 | 64 | - | 2640.00 | 509.67 | 3010.33 | 3010.33 |
| | after | 7 | 7 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3010.33 | 3010.33 |
| 1.2 start before the cutoff | before | 15 | 1 | 14 | 0 | 0 | - | 6160.00 | 0.00 | 440.00 | 440.00 |
| | after | 15 | 1 | 14 | 0 | 0 | 0 | 6160.00 | 0.00 | 440.00 | 440.00 |
| 1.2 start on its first day | before | 15 | 1 | 14 | 0 | 0 | - | 6160.00 | 0.00 | 440.00 | 440.00 |
| | after | 15 | 1 | 14 | 0 | 0 | 0 | 6160.00 | 0.00 | 440.00 | 440.00 |
| 1.2 start on its last day | before | 15 | 1 | 14 | 0 | 0 | - | 6160.00 | 0.00 | 440.00 | 440.00 |
| | after | 1 | 1 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 440.00 | 440.00 |
| 1.2 start after it | before | 15 | 0 | 15 | 0 | 0 | - | 6600.00 | 0.00 | 0.00 | 0.00 |
| | after | 0 | 0 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 0.00 | 0.00 |
| 1.2 start after it, fixed allowance 500 and SSS 200 | before | 15 | 0 | 15 | 0 | 0 | - | 6600.00 | 0.00 | 0.00 | 300.00 |
| | after | 0 | 0 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 0.00 | 300.00 |
| 1.3 no rows | before | 14 | 8 | 6 | 492 | 64 | - | 2640.00 | 509.67 | 3010.33 | 3010.33 |
| | after | 14 | 8 | 6 | 12 | 64 | 480 | 2640.00 | 509.67 | 3010.33 | 3010.33 |
| 1.3 inactive first | before | 14 | 8 | 6 | 492 | 64 | - | 2640.00 | 509.67 | 3010.33 | 3010.33 |
| | after | 14 | 8 | 6 | 12 | 64 | 480 | 2640.00 | 509.67 | 3010.33 | 3010.33 |
| 1.4 two worked days before the start | before | 14 | 10 | 4 | 632 | 94 | - | 1760.00 | 665.50 | 3734.50 | 3904.50 |
| | after | 9 | 9 | 0 | 32 | 214 | 0 | 0.00 | 225.50 | 3734.50 | 3904.50 |
| 1.5 regular holidays, one worked, eligible | before | 12 | 9 | 3 | 492 | 64 | - | 1320.00 | 509.67 | 3450.33 | 4330.33 |
| | after | 7 | 8 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3450.33 | 3890.33 |
| 1.5 regular holidays, one worked, not eligible | before | 14 | 9 | 5 | 492 | 64 | - | 2200.00 | 509.67 | 3450.33 | 3450.33 |
| | after | 8 | 8 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3450.33 | 3450.33 |
| 1.5 special holidays, one worked, eligible | before | 12 | 9 | 3 | 492 | 64 | - | 1320.00 | 509.67 | 3450.33 | 3582.33 |
| | after | 7 | 8 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3450.33 | 3582.33 |
| 1.5 special holidays, one worked, not eligible | before | 14 | 9 | 5 | 492 | 64 | - | 2200.00 | 509.67 | 3450.33 | 3450.33 |
| | after | 8 | 8 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3450.33 | 3450.33 |
| 1.5 regular holiday with one punch | before | 13 | 9 | 4 | 492 | 64 | - | 1760.00 | 509.67 | 3010.33 | 3010.33 |
| | after | 7 | 7 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3010.33 | 3010.33 |
| 1.5 rest days, one worked | before | 12 | 8 | 4 | 492 | 64 | - | 1760.00 | 509.67 | 3010.33 | 3010.33 |
| | after | 7 | 7 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3010.33 | 3010.33 |
| 1.5 a regular holiday on the unworked rest day | before | 12 | 8 | 4 | 492 | 64 | - | 1760.00 | 509.67 | 3010.33 | 3450.33 |
| | after | 7 | 7 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3010.33 | 3010.33 |
| 1.5 whole SIL without work | before | 14 | 8 | 5 | 492 | 64 | - | 2200.00 | 509.67 | 3450.33 | 3450.33 |
| | after | 7 | 7 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3010.33 | 3010.33 |
| 1.5 half SIL without work | before | 14 | 8 | 5.5 | 492 | 64 | - | 2420.00 | 509.67 | 3230.33 | 3230.33 |
| | after | 7 | 7 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3010.33 | 3010.33 |
| 1.5 half SIL with one punch | before | 14 | 9 | 5 | 732 | 64 | - | 2200.00 | 729.67 | 3230.33 | 3230.33 |
| | after | 7 | 7 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3010.33 | 3010.33 |
| 1.5 whole SIL with one punch | before | 14 | 9 | 4 | 972 | 64 | - | 1760.00 | 949.67 | 3450.33 | 3450.33 |
| | after | 7 | 7 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3010.33 | 3010.33 |
| 1.5 half SIL with 3 hours of work | before | 14 | 10 | 4 | 1032 | 64 | - | 1760.00 | 1004.67 | 3395.33 | 3395.33 |
| | after | 8 | 8 | 0 | 12 | 124 | 0 | 0.00 | 124.67 | 3395.33 | 3395.33 |
| 1.5 whole SIL with 3 hours of work | before | 14 | 10 | 4 | 1092 | 244 | - | 1760.00 | 1224.67 | 3175.33 | 3175.33 |
| | after | 8 | 8 | 0 | 12 | 364 | 0 | 0.00 | 344.67 | 3175.33 | 3175.33 |
| 1.5 overtime 120 min on a worked day | before | 14 | 9 | 5 | 492 | 64 | - | 2200.00 | 509.67 | 3450.33 | 3587.83 |
| | after | 8 | 8 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3450.33 | 3587.83 |
| 1.5 and 60 min on the day of one punch | before | 14 | 9 | 5 | 492 | 64 | - | 2200.00 | 509.67 | 3450.33 | 3656.58 |
| | after | 8 | 8 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3450.33 | 3656.58 |
| 1.5 the same day as a rest day | before | 13 | 8 | 5 | 12 | 64 | - | 2200.00 | 69.67 | 3450.33 | 3587.83 |
| | after | 8 | 8 | 0 | 12 | 64 | 0 | 0.00 | 69.67 | 3450.33 | 3587.83 |
| 1.5 a night before and a night after the start | before | 15 | 2 | 13 | 0 | 0 | - | 5720.00 | 0.00 | 880.00 | 880.00 |
| | after | 9 | 2 | 7 | 0 | 0 | 0 | 3080.00 | 0.00 | 880.00 | 880.00 |
| 1.5 22:00–06:00 shift, no payable minutes, both sides | before | 15 | 2 | 13 | 960 | 0 | - | 5720.00 | 880.00 | 0.00 | 0.00 |
| | after | 8 | 1 | 7 | 0 | 0 | 480 | 3080.00 | 440.00 | 0.00 | 0.00 |
| 1.6 a rate from the start | before | 14 | 9 | 5 | 499 | 64 | - | 2200.00 | 516.09 | 3443.91 | 3443.91 |
| | after | 8 | 8 | 0 | 19 | 64 | 0 | 0.00 | 76.09 | 3443.91 | 3443.91 |
| 1.6 a rate from before the start | before | 14 | 9 | 5 | 499 | 64 | - | 2200.00 | 516.09 | 3443.91 | 3443.91 |
| | after | 8 | 8 | 0 | 19 | 64 | 0 | 0.00 | 76.09 | 3443.91 | 3443.91 |
| 1.6 a rate from after the start | before | 14 | 9 | 5 | 499 | 64 | - | 2200.00 | 516.09 | 3443.91 | 3443.91 |
| | after | 8 | 8 | 0 | 19 | 64 | 0 | 0.00 | 76.09 | 3443.91 | 3443.91 |
| 1.6 two rates, the second after the start | before | 14 | 9 | 5 | 499 | 64 | - | 2200.00 | 516.09 | 3505.91 | 3505.91 |
| | after | 8 | 8 | 0 | 19 | 64 | 0 | 0.00 | 76.09 | 3505.91 | 3505.91 |
| 1.6 two rates, the second on the start | before | 14 | 9 | 5 | 499 | 64 | - | 2000.00 | 477.95 | 3510.55 | 3510.55 |
| | after | 8 | 8 | 0 | 19 | 64 | 0 | 0.00 | 77.95 | 3510.55 | 3510.55 |
| 1.6 two rates, the second before the start | before | 14 | 9 | 5 | 499 | 64 | - | 2166.50 | 534.26 | 3565.24 | 3565.24 |
| | after | 8 | 8 | 0 | 19 | 64 | 0 | 0.00 | 78.76 | 3565.24 | 3565.24 |
| 1.6 one rate after the midpoint (spec 014) | before | 14 | 9 | 5 | 499 | 64 | - | 2200.00 | 516.09 | 3443.91 | 3443.91 |
| | after | 8 | 8 | 0 | 19 | 64 | 0 | 0.00 | 76.09 | 3443.91 | 3443.91 |
| 1.7 rice 20 a day and SSS 250 | before | 14 | 9 | 5 | 612 | 274 | - | 2200.00 | 812.17 | 3147.83 | 3047.83 |
| | after | 8 | 8 | 0 | 12 | 394 | 0 | 0.00 | 372.17 | 3147.83 | 3047.83 |
| 1.7 a 7-hour shift, one punch | before | 14 | 8 | 6 | 420 | 0 | - | 2640.00 | 385.00 | 3135.00 | 3135.00 |
| | after | 7 | 7 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 3080.00 | 3080.00 |
| 1.7 a 9-hour shift, one punch | before | 14 | 8 | 6 | 540 | 0 | - | 2640.00 | 495.00 | 3025.00 | 3025.00 |
| | after | 7 | 7 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 3080.00 | 3080.00 |
| 1.7 late 300 and early 300 | before | 14 | 8 | 6 | 300 | 300 | - | 2640.00 | 550.00 | 2970.00 | 2970.00 |
| | after | 7 | 7 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 3080.00 | 3080.00 |
| 1.7 late 72 and undertime 408 at 455.50 | before | 14 | 8 | 6 | 480 | 0 | - | 2733.00 | 455.51 | 3188.49 | 3188.49 |
| | after | 7 | 7 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 3188.50 | 3188.50 |
| 1.7 undertime 480 at 455.50 | before | 14 | 8 | 6 | 480 | 0 | - | 2733.00 | 455.50 | 3188.50 | 3188.50 |
| | after | 7 | 7 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 3188.50 | 3188.50 |
| 1.7 the same, with 72 undertime after the start | before | 14 | 8 | 6 | 552 | 0 | - | 2733.00 | 523.82 | 3120.18 | 3120.18 |
| | after | 7 | 7 | 0 | 0 | 72 | 0 | 0.00 | 68.33 | 3120.17 | 3120.17 |
| 1.8 a late start date: SIL 1, ½, ½ and 3 regular holidays | before | 12 | 7 | 3.5 | 0 | 0 | - | 1540.00 | 0.00 | 3960.00 | 5280.00 |
| | after | 8 | 7 | 1 | 0 | 0 | 0 | 440.00 | 0.00 | 3080.00 | 3080.00 |
| 1.8 not eligible, unworked holidays | before | 15 | 0 | 15 | 0 | 0 | - | 6600.00 | 0.00 | 0.00 | 0.00 |
| | after | 8 | 0 | 8 | 0 | 0 | 0 | 3520.00 | 0.00 | 0.00 | 0.00 |
| 1.8 no start date, SIL and unworked holidays | before | 11 | 0 | 10 | 0 | 0 | - | 4400.00 | 0.00 | 440.00 | 1760.00 |
| | after | 11 | 0 | 10 | 0 | 0 | 0 | 4400.00 | 0.00 | 440.00 | 1760.00 |
| 1.9 400 to Nov 10, 440 from Nov 14, one punch | before | 14 | 8 | 6 | 480 | 0 | - | 2400.00 | 400.00 | 3120.00 | 3120.00 |
| | after | 7 | 7 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 3080.00 | 3080.00 |
| 1.9 440 to Nov 10, 400 from Nov 14, one punch | before | 14 | 8 | 6 | 480 | 0 | - | 2640.00 | 440.00 | 2760.00 | 2760.00 |
| | after | 7 | 7 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 2800.00 | 2800.00 |
| 1.9 pay_rates 400, rate 440 from Nov 19, one punch | before | 14 | 4 | 10 | 480 | 0 | - | 4000.00 | 400.00 | 1360.00 | 1360.00 |
| | after | 3 | 3 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 1320.00 | 1320.00 |
| 1.9 pay_rates 440, rate 400 from Nov 19, one punch | before | 14 | 4 | 10 | 480 | 0 | - | 4400.00 | 440.00 | 1160.00 | 1160.00 |
| | after | 3 | 3 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 1200.00 | 1200.00 |
| 1.9 rounding, -0.02 | before | 14 | 8 | 6 | 524 | 25 | - | 2733.00 | 520.97 | 3123.03 | 3123.03 |
| | after | 7 | 7 | 0 | 2 | 67 | 0 | 0.00 | 65.49 | 3123.01 | 3123.01 |
| 1.9 rounding, +0.02 | before | 14 | 8 | 6 | 421 | 69 | - | 2733.00 | 465.00 | 3179.00 | 3179.00 |
| | after | 7 | 7 | 0 | 5 | 5 | 0 | 0.00 | 9.48 | 3179.02 | 3179.02 |
| 1.9 rounding, three unpaid days | before | 14 | 10 | 4 | 1424 | 399 | - | 3273.60 | 3108.23 | 5075.77 | 5075.77 |
| | after | 7 | 7 | 0 | 117 | 266 | 0 | 0.00 | 653.00 | 5075.80 | 5075.80 |
| 1.9 rounding, several rates and six unpaid days | before | 14 | 13 | 1 | 2880 | 0 | - | 455.50 | 2733.06 | 3126.44 | 3126.44 |
| | after | 7 | 7 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 3126.50 | 3126.50 |
| 1.9 half SIL, one punch, 7-hour shift | before | 14 | 8 | 6 | 210 | 0 | - | 2640.00 | 192.50 | 3327.50 | 3327.50 |
| | after | 7 | 7 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 3080.00 | 3080.00 |
| 1.9 half SIL, one punch, 8-hour shift | before | 14 | 8 | 6 | 240 | 0 | - | 2640.00 | 220.00 | 3300.00 | 3300.00 |
| | after | 7 | 7 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 3080.00 | 3080.00 |
| 1.9 half SIL, one punch, 9-hour shift | before | 14 | 8 | 6 | 270 | 0 | - | 2640.00 | 247.50 | 3272.50 | 3272.50 |
| | after | 7 | 7 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 3080.00 | 3080.00 |
| 1.9 whole SIL, one punch, 7-hour shift | before | 14 | 8 | 5 | 420 | 0 | - | 2200.00 | 385.00 | 3575.00 | 3575.00 |
| | after | 7 | 7 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 3080.00 | 3080.00 |
| 1.9 whole SIL, one punch, 8-hour shift | before | 14 | 8 | 5 | 480 | 0 | - | 2200.00 | 440.00 | 3520.00 | 3520.00 |
| | after | 7 | 7 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 3080.00 | 3080.00 |
| 1.9 whole SIL, one punch, 9-hour shift | before | 14 | 8 | 5 | 540 | 0 | - | 2200.00 | 495.00 | 3465.00 | 3465.00 |
| | after | 7 | 7 | 0 | 0 | 0 | 0 | 0.00 | 0.00 | 3080.00 | 3080.00 |
| 2.1 four kinds and all four | before | 15 | 5 | 10 | 74 | 204 | - | 4400.00 | 254.83 | 1945.17 | 1945.17 |
| | after | 8 | 5 | 3 | 74 | 204 | 0 | 1320.00 | 254.83 | 1945.17 | 1945.17 |
| 2.1 a morning only | before | 15 | 1 | 14 | 130 | 0 | - | 6160.00 | 119.17 | 320.83 | 320.83 |
| | after | 8 | 1 | 7 | 10 | 120 | 0 | 3080.00 | 119.17 | 320.83 | 320.83 |
| 2.2 15 combinations, with lunch | before | 15 | 15 | 0 | 5280 | 0 | - | 0.00 | 4840.00 | 1760.00 | 1760.00 |
| | after | 15 | 15 | 0 | 720 | 720 | 3840 | 0.00 | 4840.00 | 1760.00 | 1760.00 |
| 2.2 15 combinations, without lunch | before | 15 | 15 | 0 | 5280 | 0 | - | 0.00 | 4840.00 | 1760.00 | 1760.00 |
| | after | 15 | 15 | 0 | 0 | 0 | 5280 | 0.00 | 4840.00 | 1760.00 | 1760.00 |
| 2.2 15 combinations, no shift | before | 15 | 15 | 0 | 7200 | 0 | - | 0.00 | 6600.00 | 0.00 | 0.00 |
| | after | 15 | 15 | 0 | 0 | 1920 | 5280 | 0.00 | 6600.00 | 0.00 | 0.00 |
| 2.2 one punch on Nov 20 | before | 14 | 8 | 6 | 972 | 64 | - | 2640.00 | 949.67 | 2570.33 | 2690.33 |
| | after | 7 | 7 | 0 | 12 | 64 | 480 | 0.00 | 509.67 | 2570.33 | 2690.33 |
| 2.2 four days without payable minutes | before | 15 | 4 | 11 | 1440 | 480 | - | 4840.00 | 1760.00 | 0.00 | 0.00 |
| | after | 8 | 4 | 4 | 0 | 960 | 960 | 1760.00 | 1760.00 | 0.00 | 0.00 |
| 2.3 holidays, rest days, SIL and overtime | before | 11 | 5 | 4.5 | 300 | 0 | - | 1980.00 | 275.00 | 2090.00 | 2578.13 |
| | after | 11 | 5 | 4.5 | 30 | 270 | 0 | 1980.00 | 275.00 | 2090.00 | 2578.13 |
| 2.3 whole SIL and one punch | before | 15 | 1 | 13 | 480 | 0 | - | 5720.00 | 440.00 | 440.00 | 440.00 |
| | after | 15 | 1 | 13 | 0 | 0 | 480 | 5720.00 | 440.00 | 440.00 | 440.00 |
| 2.5 no exact split | before | 15 | 2 | 13 | 492 | 0 | - | 5921.50 | 466.88 | 444.12 | 444.12 |
| | after | 15 | 2 | 13 | 12 | 0 | 480 | 5921.50 | 466.88 | 444.12 | 444.12 |
| 2.5 two rates and a missing punch | before | 15 | 3 | 12 | 494 | 6 | - | 5342.00 | 474.16 | 876.84 | 876.84 |
| | after | 8 | 3 | 5 | 14 | 6 | 480 | 2262.00 | 474.16 | 876.84 | 876.84 |
| 3.1 a second employee | before | 15 | 1 | 14 | 30 | 60 | - | 6160.00 | 82.50 | 357.50 | 357.50 |
| | after | 15 | 1 | 14 | 30 | 60 | 0 | 6160.00 | 82.50 | 357.50 | 357.50 |
| 3.1 every place | before | 15 | 5 | 10 | 1102 | 64 | - | 4400.00 | 1068.84 | 1131.16 | 1131.16 |
| | after | 8 | 4 | 4 | 22 | 184 | 480 | 1760.00 | 628.84 | 1131.16 | 1131.16 |

Cases not in the table:
- **1.3 start-date rule, 1.6 no rate:** the rule returns a date or null; without a rate there is no payslip, before or after.
- **2.4 and the 2.5 rounding check:** they read stored items, so nothing is recalculated. The checks cover 17 stored shapes and 10,080 combinations. The lines add up to the cent in all of them.
- **3.1 text and CSV, 3.2, and all of 4:** they check screens, files or the command on the example or on 3.1's employee. In 4.1, the changed punch is 3,010.33 → 2,982.83, as expected for 30 late minutes.

### Pay changes

Updated for amendment 017-1. These only affect dates before the start date **with no payable minutes**. The owner has accepted all of them. Amounts use a 440.00 rate unless shown, and can be smaller if pay is already cut off at 0. If several apply, they add up.

| Date before the start | Change | Why |
|---|---|---|
| Unworked regular holiday, eligible employee (also on a rest day) | minus that day's rate | No holiday pay before the start. **Warning shown** |
| Whole or half SIL, no work | minus the day's rate × 1 or 0.5 | No SIL pay before the start. The balance is still used. **Warning shown** |
| Whole SIL and an unpaid punch, 7/8/9-hour shift | −495.00 / −440.00 / −385.00 | The SIL pay, plus what the unpaid day paid or cost. **Warning shown** |
| Half SIL and an unpaid punch, 7/8/9-hour shift | −247.50 / −220.00 / −192.50 | The same, for half the shift. **Warning shown** |
| Unpaid punch, 7-hour or 9-hour shift | −55.00 / +55.00 | The old pay took 420 or 540 minutes out of a 480-minute day |
| Unpaid punches, late + early above the required minutes (300 + 300) | +110.00 | The old pay took all 600 minutes |
| Unpaid punch in a gap between rates (400 until Nov 10, 440 from Nov 14; or swapped) | −40.00 / +40.00 | The day was paid at its own rate and deducted at the item's rate |
| Unpaid punch, item rate from the old `pay_rates` (400, with 440 from Nov 19; or swapped) | −40.00 / +40.00 | As above |
| Rounding, one rate: each total is rounded once | ±0.01 and ±0.02 found, and **+0.03** (818.40, three unpaid days) | Leaving out the day moves half-centavos |
| Rounding, several rates: each day is rounded on its own | 0.01 for each unpaid day: **+0.06** for six (late 72 + undertime 408 at 455.50) | It adds up with each unpaid day |

0.02 was the largest rounding change in the review. The 0.03 and 0.06 cases are larger, and **none of these amounts is a proven limit**.

No other kind of change was found. I compared the old and new calculations for 800 random made-up employees, covering shifts, rates, holidays, rest days, SIL, overtime and unpaid days. Seventeen were skipped because their basic pay is cut off at 0. For the other 783, these kinds explain the change to within 3 centavos. This doesn't prove there are no others. Between b58c2cd5 and c67a13d, the combined hash of their pay amounts, days and minutes is the same (four seeds).

Every changed row in the table above:

| Case | Old final pay | New final pay | Change |
|---|---|---|---|
| 1.5 regular holidays, one worked, eligible | 4330.33 | 3890.33 | -440.00 |
| 1.5 a regular holiday on the unworked rest day | 3450.33 | 3010.33 | -440.00 |
| 1.5 whole SIL without work | 3450.33 | 3010.33 | -440.00 |
| 1.5 half SIL without work | 3230.33 | 3010.33 | -220.00 |
| 1.5 half SIL with one punch | 3230.33 | 3010.33 | -220.00 |
| 1.5 whole SIL with one punch | 3450.33 | 3010.33 | -440.00 |
| 1.7 a 7-hour shift, one punch | 3135.00 | 3080.00 | -55.00 |
| 1.7 a 9-hour shift, one punch | 3025.00 | 3080.00 | +55.00 |
| 1.7 late 300 and early 300 | 2970.00 | 3080.00 | +110.00 |
| 1.7 late 72 and undertime 408 at 455.50 | 3188.49 | 3188.50 | +0.01 |
| 1.7 the same, with 72 undertime after the start | 3120.18 | 3120.17 | -0.01 |
| 1.8 a late start date: SIL 1, ½, ½ and 3 regular holidays | 5280.00 | 3080.00 | -2200.00 |
| 1.9 400 to Nov 10, 440 from Nov 14, one punch | 3120.00 | 3080.00 | -40.00 |
| 1.9 440 to Nov 10, 400 from Nov 14, one punch | 2760.00 | 2800.00 | +40.00 |
| 1.9 pay_rates 400, rate 440 from Nov 19, one punch | 1360.00 | 1320.00 | -40.00 |
| 1.9 pay_rates 440, rate 400 from Nov 19, one punch | 1160.00 | 1200.00 | +40.00 |
| 1.9 rounding, -0.02 | 3123.03 | 3123.01 | -0.02 |
| 1.9 rounding, +0.02 | 3179.00 | 3179.02 | +0.02 |
| 1.9 rounding, three unpaid days | 5075.77 | 5075.80 | +0.03 |
| 1.9 rounding, several rates and six unpaid days | 3126.44 | 3126.50 | +0.06 |
| 1.9 half SIL, one punch, 7-hour shift | 3327.50 | 3080.00 | -247.50 |
| 1.9 half SIL, one punch, 8-hour shift | 3300.00 | 3080.00 | -220.00 |
| 1.9 half SIL, one punch, 9-hour shift | 3272.50 | 3080.00 | -192.50 |
| 1.9 whole SIL, one punch, 7-hour shift | 3575.00 | 3080.00 | -495.00 |
| 1.9 whole SIL, one punch, 8-hour shift | 3520.00 | 3080.00 | -440.00 |
| 1.9 whole SIL, one punch, 9-hour shift | 3465.00 | 3080.00 | -385.00 |

### `git diff 66a7bd1 --stat`

At e49a55a. The last commit changes only this file and `017-evidence/full-suite-after.txt`.

```
 app/Console/Commands/ComparePayrollRun.php         |  160 ++
 app/Http/Controllers/PayrollController.php         |   31 +-
 app/Models/Employee.php                            |    8 +-
 app/Models/EmployeeActiveStatus.php                |   16 +
 app/Services/PayrollMinutes.php                    |  283 +++
 app/Services/PayrollService.php                    |  177 +-
 docs/specs/017-evidence/baseline-66a7bd1.txt       |    4 +
 docs/specs/017-evidence/case-tests-green.txt       |   45 +
 docs/specs/017-evidence/full-suite-after.txt       |    3 +
 docs/specs/017-evidence/red-tests-before-code.txt  |   49 +
 docs/specs/017-payslip-start-date-undertime.md     |   70 +
 .../017-payslip-start-date-undertime.result.md     |   30 +
 docs/specs/017-preview.html                        | 2402 ++++++++++++++++++++
 qa/stories.md                                      |   50 +
 resources/views/payroll/payslip.blade.php          |   80 +-
 resources/views/payroll/pdf.blade.php              |   21 +-
 resources/views/payroll/show.blade.php             |   31 +-
 tests/Feature/Payslip/CompareCommandTest.php       |  210 ++
 tests/Feature/Payslip/DeductedMinutesTest.php      |  419 ++++
 tests/Feature/Payslip/PayrollServiceBefore017.php  |  962 ++++++++
 tests/Feature/Payslip/PayslipTestCase.php          |  371 +++
 tests/Feature/Payslip/RunAndFilesTest.php          |  188 ++
 tests/Feature/Payslip/StartDateTest.php            |  526 +++++
 23 files changed, 6065 insertions(+), 71 deletions(-)
```

## Story changes

Added slice 017 (S-017.1 to S-017.4, plus the full-suite row S-017.5) and two owner checks: compare before anyone recomputes, and check the real payslip and its print layout. No earlier story changed.

## Rulings

None of these changes pay beyond the table above.

1. **Approved overtime on a date before the start with no payable minutes is still paid.** The spec doesn't take it away, and real work must be paid. The `Before start` row therefore shows the overtime minutes, and the payslip lists their amount. The warning says `Approved overtime before start date (Nov 18). Check the start date.` Rest-day overtime stays unpaid, as today.
2. **A start after the whole cutoff leaves fixed allowances, deductions and adjustments as today.** Case 1.2 says "without pay". I took that as pay for days, because removing a fixed allowance is a pay change nobody decided. With a 500.00 allowance and 200.00 of SSS, pay stays 300.00. **The owner has accepted this.** The message is the one in amendment 017-1, item 4.
3. **Missing punch:** time in and time out are always needed. Both lunch punches are needed when the shift saved on that attendance day has a lunch, as in the attendance rules. A day HR opened with no times also counts as missing punches.
4. **Days with no payable minutes that keep the present label (`Absent`, with minutes under Late/UT).** These are the cases to report, where every needed punch is there:
   - a day computed with no shift that has both a time in and a time out;
   - punches outside the shift's hours.
   - A shift that ends after midnight (22:00–06:00) also gets 0 payable minutes. Attendance never found its lunch punches in the test, so that day shows `Missing punch`. If all four punches were there, it would show `Absent`.
   - The app always asks for a lunch on a shift. The no-lunch rule is tested by making those two columns nullable in the test only.
5. **SIL:** a half SIL with attendance keeps its present row and is never a missing-punch day, because it's partly paid. A whole SIL over an unpaid punch (after the start) pays as today. Its row used to hide the 480 minutes the pay deducts; now it shows them, because the UT decision says every row must. This is the one SIL row that changes (2.3 says SIL shows as today).
6. **Combined line:** used when the exact rounding of the parts doesn't add up to the stored total. In the 10,080 combinations, only a late missing-punch day at one rate needed it. Example: late 12 and missing punch 480 at 455.50 would be 466.89, but 466.88 was deducted. It shows `Less: Tardiness (12 min) and Missing punch (1 day, 480 min)`. It's also used when neither known rounding gives the stored amounts. If the cutoff's rows have several rates, the per-day rounding is tried first; otherwise, the totals. If both fit, the first is used, so a line can differ by a centavo from how the pay was rounded inside, but the lines still add up.
7. **Old payslips:** split only if every needed value is there and the rows add up to the stored minutes. An old day with no payable minutes and no time in or out is a missing punch whatever the shift. With all four punches, it isn't. If only lunch punches are missing, it depends on a shift the item doesn't store, so that payslip keeps its present lines and table. An old payslip can also keep its present lines because of one such day.
8. **Warnings are stored as text on the daily row.** No start date is stored, and an old payslip keeps its warning if the start date is corrected later. The payslip warnings also appear when it's printed.
9. **CSV:** there's no missing-punch column, so its minutes and amount are in Early, and Notes says so. This keeps the two deductions equal to the total. For a combined line, Late Ded. is the late minutes' own amount and Early Ded. is the rest. If neither known rounding fits, the four columns keep their stored values while the list shows the split minutes, so the CSV and the list differ for that item.
10. **`payroll:compare`:**
    - "Compared" counts every employee on either side. Someone on one side only counts as 0.00 on the other, so the last line includes someone a recompute would remove.
    - It prints only the row type codes from the JSON. Names, notes, reasons, warnings and **punch times** show as `(changed, not shown)`, as the threat model says.
    - It ignores differences that are only in how the stored JSON is written. If one side lacks a value, an empty value on the other isn't a difference.
11. **Two active-status rows on the same date:** the later-created one counts, as in `ScheduleResolver`. The app's other lookup (`getStatusForDate`) has no rule for this, and I didn't change it.

### Amendment 017-1, as given

Amendment 017-1. An independent review of b58c2cd5 found no blocker, and no pay change for employees who have no start date, or whose start is on or before the cutoff's first day. Make the fixes below in C:\mira\mira\projects\likha-hr-wt017, with the same working rules. **Never push anything, to any remote.** Save this amendment word for word under Rulings, without naming anyone. Check each finding in the code and write its failing test first. If a finding is wrong, give your evidence instead of changing the code. **Don't change anyone's pay beyond b58c2cd5.**

**Must be fixed**
1. **Pay removed without a warning** (PayrollService 140-167, 531-533). A start date that's too late removes unworked SIL and eligible regular-holiday pay before it with no warning. A new or already recomputed run also can't be compared with the old rule. Add a clear warning to every row before the start whose SIL or eligible regular-holiday pay was left out, including a holiday on a rest day and SIL with an unpaid punch: `SIL before start date (Nov 18) is not paid. Check the start date.` or `Holiday before start date (Nov 18) is not paid. Check the start date.`, with the employee's real start date. Show both if both apply. They appear everywhere the present warnings do: payslip, list, print view and CSV. Pay is unchanged. Test a long-time employee with a wrongly late first active row and no punches, with whole-day and half-day SIL, a regular holiday, and a holiday on a rest day. Also check that special holidays, employees who aren't eligible for holidays, and worked days don't get a false warning.
2. **Finalizing during a recompute** (PayrollService 53-65; PayrollController 133-139 and 241). The run must not be recomputed after it's final. Two recomputes must run one at a time, and each must use data read after it got the lock. As the transaction's first query, lock the run row (`lockForUpdate`), check that it's still a draft, and only then calculate and save. Keep the calculation shared with payroll:compare, and make compare take no lock. Finalize must also lock and check the row again, so a second click can't change finalized_at or anything else. Show a clear English message when a run is already final. On MySQL's default isolation level, make sure the calculation doesn't use an older snapshot: the lock must be the transaction's first read. Explain this in the result. Check every other path that changes or deletes a run's items (delete run, adjustments and so on), and list which ones share the lock and which don't. Change them only if this change makes their race worse. On SQLite, test the order of the queries, the final check, an error that rolls everything back, and that compare takes no lock. Say what SQLite can't show. Don't use a real MySQL.
3. **The list of pay changes was incomplete.** Add each of these to the result's table and pin it with a test, without changing the calculation:
   a. A gap between rates. Rate 400 until Nov 10 and 440 from Nov 14, cutoff Nov 11-25, start Nov 18, and one punch on Nov 16 with an 8-hour shift: the change is −40.00, and +40.00 with the rates swapped. Also the old pay_rates case.
   b. Rounding up to ±0.02: the example 3,123.03 to 3,123.01, and a +0.02 one. Say that 0.02 is the largest one found, not a proven limit.
   c. A half-day SIL with an unpaid punch: −247.50 with a 7-hour shift and −192.50 with a 9-hour shift (at 440).
   If you find any other kind of change while checking, report it and don't change the rule.
4. **The message for a start after the whole cutoff** must not say or suggest that there's no pay when there is. Use: `No regular workday is counted before the start date. Fixed benefits, deductions, approved overtime and adjustments may still apply.` Test it with the 300.00 example. The amount stays as it is.
5. **payroll:compare shows changes that are only a new label** (ComparePayrollRun 102-115). Don't list an employee only because of the new `missing_punch` mark when the old row doesn't have it. Count these in the last line as `label changes only`. Keep showing real minute, amount, day and warning differences. Also say clearly in the command's output and help that on a run computed with 017, it compares the same rule with itself and **can't show what 017 changed**. It can only show that on a draft computed before 017.
6. **CSV notes** (PayrollMinutes 139-144): when the list splits an old item's minutes but the CSV keeps the stored, unsplit ones, Notes must say so, without changing the columns or HR's note.

**Don't change:** the unpaid half-day SIL keeps its present label (case 2.3 says SIL shows as today). A day opened with no times, the combined line, the rounding rules and the rate rules also stay. Put these in Rulings as known points.

**Release notes:** add these to Merge danger and the steps for the release:
- **Before the push:** make a protected, read-only copy of all the items of draft runs 153-157, including their daily rows, on the server in a root-only folder, readable only by root (gzip, umask 077). Never bring it to this PC. The deployer does this. Give the exact command, limited to those run ids. It must print only the row count, the file size and its checksum, never employee data. Check it with `gzip -t`.
- **After the release:** run `payroll:compare` on the chosen draft, which was computed before 017. Until its result has been reviewed, nobody creates, recomputes or finalizes a run.

Update the stories, preview and result. Run your tests and then the full suite, in the foreground, and compare any failure with the base. Commit locally, with plain messages and no attribution lines.

**Report:** for each item, fixed (with its test) or not needed (with your evidence); the final local commit; the test counts; the full updated pay-change table; confirmation that example 1.1 is still 3,010.33 and nothing was pushed; and anything not verified. Leave nothing running. If a permission check denies a command, stop that part and report its exact text. Never get the same result another way.

## Merge danger

- **A push to main deploys to production. Don't push this before it's approved.** origin also has two push addresses.
- **Display changes on release, with no recompute:** old payslips, the list, the print view and the CSV show the split for every item whose rows add up, **including final ones**. Remaining undertime moves from Tardiness to Undertime, and missing-punch days get their own name. Other items keep their present lines. Anyone who reads the CSV's Late/Early columns by name will see different values on old runs too.
- **Stored data:** release changes no stored item. Final runs can't be recomputed, so their stored pay and numbers stay the same.
- **What Recompute changes in existing drafts:** required, worked and absent days, the absence deduction, minutes and rows before each start date, plus the pay changes listed above. As today, it also picks up changes since the draft in attendance, rates, SIL, holidays, benefits, adjustments and who is active. `payroll:compare` shows all of these together and can't tell you which change caused a difference.
- **Check the start dates.** The March 31 migration gave each existing employee a status row from the day they were added to the app, which may not be their hire date. It only matters for cutoffs that include or come before that date. **A first active row dated too late removes unworked regular-holiday and SIL pay before it.** Each of those dates now has a warning. For a draft computed before 017, the compare output also shows the change.
- **Combined with 010:** this branch already has both specs. Keep 010's `ready()` check before the transaction and the run's lock as each transaction's first query. Never call `computePayroll()` inside another transaction.
- **Release steps, in order.** **First, finish 010's release:** push d872bfb0, run its migration, and pass its checks (010's result, "Release", steps 1 to 7). Don't push 017 before that. Without the migration, the combined code refuses to compute, as 010 does, but Finalize and Delete still work. 017 has no migration. Then:
  1. **After 010's migration and before 017's push,** the deployer makes a protected copy of the items of draft runs 153–157, with their daily rows, on the server. It's readable only by root and **never leaves the server**. Set `APP` to the app folder from the saved deploy procedure, then run this exact command. If it works, it prints only the row count, file size and checksum. If it fails, it removes its file and prints `Copy failed and was removed. Do not push.`

```bash
sudo APP="${APP:?set APP to the app folder in the saved deploy procedure}" bash -s <<'ROOT'
set -Eeuo pipefail
umask 077
DIR=/root/likha-hr-017
install -d -o root -g root -m 700 "$DIR"
OUT="$DIR/payroll_items-runs-153-157-$(date +%Y%m%d-%H%M%S).ndjson.gz"
trap 'rm -f "$OUT"; echo "Copy failed and was removed. Do not push." >&2' ERR
cd "$APP"
runuser -u "$(stat -c %U storage/logs)" -- php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = $app->make("db")->connection();
if ($db->getDriverName() === "mysql") { $db->unprepared("START TRANSACTION READ ONLY"); }
$rows = $db->table("payroll_items")->whereIn("payroll_run_id", [153, 154, 155, 156, 157])->orderBy("id")->cursor();
foreach ($rows as $row) { echo json_encode($row, JSON_THROW_ON_ERROR), PHP_EOL; }
' 2>/dev/null | gzip -c > "$OUT"
chmod 400 "$OUT"
gzip -t "$OUT"
ROWS=$(gzip -dc "$OUT" | wc -l)
test "$ROWS" -gt 0
echo "rows=$ROWS bytes=$(stat -c %s "$OUT") sha256=$(sha256sum "$OUT" | cut -d" " -f1)"
ROOT
```

     The checks in the command include `gzip -t`. Write down the line it prints. It only reads the database: the app's own connection starts a read-only transaction. The app's user runs PHP, so no password is handled or printed, and no app file becomes owned by root. This text was tested on a made-up SQLite database, replacing only what needs a Linux root user (`sudo`, the owner, `runuser` and the folder). It copied only the runs listed, and both failures tested removed the file. It hasn't been run with MySQL, real root permissions or on the server.
  2. Push the approved combined commit. This deploys 017. Don't run any migration.
  3. **After the release, nobody creates, recomputes or finalizes a run** until step 5's review is done.
  4. Run `php artisan payroll:compare <run id>` on the chosen draft, which was **computed before 017** (by 010's code or earlier). It's read-only. On a run computed with 017, it can't show what 017 changed.
  5. Review every difference, especially final pay, warnings and employees on only one side.
  6. HR corrects any wrong start dates or punches. Run the compare again and review it.
  7. HR has the draft recomputed (only the CEO account can), then reviews the pay and warnings before finalizing.
- **Reverting only 017's code, back to 010:** this is safe **without rolling back 010's migration**. Don't roll it back: 010 needs those tables.
  - Revert every commit after d872bfb0, newest first: `git revert --no-edit d872bfb0..<released commit>`. The files are then the same as d872bfb0. Reverting only the four code commits can conflict with the docs commits in `qa/stories.md` (not tried). Pushing the revert deploys it, so it needs approval.
  - **Checked on SQLite:** 010's own payslip and print pages opened an item saved by the combined code, showed its net pay (3,090.33, with +100 and −20) and didn't change it. 010's own calculation then recomputed it on the same tables: the lines and the +80.00 stayed, and the 440.00 of holiday pay before the start came back (3,530.33). The app code's changes since d872bfb0 also reverse cleanly.
  - Saved pay, adjustments and lines stay the same. On 010's payslip, a saved `before_start` row shows as `Regular` with the daily rate and 0.00, a warning isn't shown, and missing-punch minutes go back under the old names. Finalized runs keep those rows.
  - **Recomputing a draft after the revert uses 010's rules again.** Holiday and SIL pay before the start date comes back, and so do the other listed changes. Nobody should create, recompute or finalize until that is decided and the pay reviewed. `payroll:compare` and 017's locks are gone too.
  - **To undo 010 as well,** revert 017 first, then follow 010's rollback (tables first, then its code). The combined code also refuses to compute or save adjustments once the migration is rolled back. **Never run code from before 010 on 010's tables.**
- **Not verified:** real data, MySQL and a real `payroll:compare` run. Tests use SQLite, and one imitates how MySQL stores JSON. Also not checked: the real Bootstrap styles, printing on paper (the warning makes the Type column wider), narrow screens, and speed on a large run. The calculation adds one query per employee, plus one for each unpaid day with both a time in and a time out. I also haven't checked whether real start dates are right.
