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

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
