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

Only on dates before the start date **with no payable minutes**. The test amounts use a 440.00 rate unless shown.

| Date before the start | Change | Why |
|---|---|---|
| Unworked regular holiday, eligible employee (also on a rest day) | −440.00 | Decided: no holiday pay before the start |
| Whole-day SIL, without work or with punches that give no pay | −440.00 | Decided: no SIL pay before the start. The SIL still counts against the balance |
| Half-day SIL, without work or with punches that give no pay | −220.00 | As above |
| Unpaid punches, shift of 7 required hours | −55.00 | The old pay takes 420 minutes out of a 480-minute day, so it still paid 60 of them |
| Unpaid punches, shift of 9 required hours | +55.00 | The old pay took 540 minutes out of a 480-minute day |
| Unpaid punches, late + early above the required minutes (300 + 300) | +110.00 | The old pay took all 600 minutes |
| Unpaid punches on an 8-hour shift, rounding | **±0.01** | Each total is rounded once. Without the unpaid day, a half-centavo can round the other way. The tests pin +0.01 (late 72 and undertime 408 at 455.50) and **−0.01 (3,120.18 → 3,120.17)**, with 72 undertime minutes on a day **after** the start. Changing this would mean changing the rounding, which the spec rules out |

The last four rows follow from leaving out the day (cases 1.5 and 1.7). They aren't separate decisions.
- **No pay change:** example 1.1; every worked day before the start, with its allowances, overtime, holiday pay and SIL; special holidays; ineligible employees; rest days (unless also an eligible regular holiday); the night work tested; the rates in 1.6. Days worked doesn't decide any allowance: rice uses each day's payable minutes.
- Final pay can't go below 0, so if it is already at 0, a change can be smaller than the one shown.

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
2. **A start after the whole cutoff leaves fixed allowances, deductions and adjustments as today.** Case 1.2 says "without pay". I took that as pay for days, because removing a fixed allowance is a pay change nobody decided. With a 500.00 allowance and 200.00 of SSS, pay stays 300.00. **Please confirm this one.**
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
- **Check the start dates.** The March 31 migration gave each existing employee a status row from the day they were added to the app, which may not be their hire date. It only matters for cutoffs that include or come before that date. **A first active row dated too late drops unworked regular-holiday and SIL pay before it, with no warning if there are no punches, overtime or work.** The compare output shows the change.
- **After release, in this order:**
  1. Run `php artisan payroll:compare <run id>` on the chosen draft. It's read-only.
  2. Review every difference, above all final pay and employees on one side only, **before anyone recomputes**.
  3. HR corrects any wrong start dates or punches. Run the compare again.
  4. HR has the draft recomputed (only the CEO account can). HR reviews the pay and warnings before finalizing.
- **Reverting:** revert e49a55a and b659e95. There's no migration to undo, but the deploy still needs approval. Items saved with the new code keep their numbers and new rows, and the old page shows a `before_start` row as `Regular` with the daily rate and 0.00. Recompute drafts after a revert, and review the pay first. Runs finalized in between keep their pay but show that label.
- **Not verified:** real data, MySQL and a real `payroll:compare` run. Tests use SQLite, and one imitates how MySQL stores JSON. Also not checked: the real Bootstrap styles, printing on paper (the warning makes the Type column wider), narrow screens, and speed on a large run. The calculation adds one query per employee, plus one for each unpaid day with both a time in and a time out. I also haven't checked whether real start dates are right.
