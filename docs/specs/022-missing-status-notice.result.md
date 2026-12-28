# 022 - Result

Base: 3ed893e (live). Code: 70b71e9. **No migration, no table, no setting, no new package.**

## What shipped
- **The count and the notice** (`layouts/app.blade.php`, `partials/missing-status-notice.blade.php`): "Missing Status" with a red number under Employees, and "33 active employees have no employment status." with "Fix now" on the Dashboard and the Employees list. Both sit in the layout, so the Dashboard and Employees views did not change and the count is read once per page.
- **The screen** `/employees/missing-status` (`MissingStatusController`, `MissingStatusService`, `employees/missing-status.blade.php` and two partials).
- **One path for saving:** `Employee::addEmploymentStatus()` and `Employee::addActiveStatus()` hold what the employee page did; that page and this screen both use them. `Employee::missingStatus()` is the question "active and no status row covers today".
- **Undo:** the employee page's own "remove" routes, which return to this screen when it asked.

## Evidence
1. **Tests first:** `tests/Feature/MissingStatus`, 29 tests, all red before any code (`022-evidence/red-tests-before-code.txt`). Now 30 tests, 347 assertions, green. The 30th (undo one of several) came from looking at the screen.
2. **Full suite:** 621 tests (591 + the 30 new), 168,057 assertions, **1 failure**, one process, at 70b71e9 (`022-evidence/full-suite-after.txt`). It is the known date-bound `ApprovalsPageTest::test_s_10_1_nav_count_and_list`, at the same line 160.
3. **Same row as the employee page:** the tests save one employee here and a twin on the employee page, and compare the rows and the audit entries of both fixes.
4. **Looked at** in a headless Chrome on a local copy (SQLite, invented names, 29 missing) at 1366 and 390 px: many rows, a refusal, the calendar, one saved, undo, 26 ticked and saved after the question, only one of the two permissions, no rows, no permission. No page is wider than the screen and there is no script error. The pictures are kept outside the repository.
5. **Trial merges**, undone afterwards: see "Merging".

## Rulings (what HR and the owner will notice)
1. **Who sees it:** anyone who may open Employees and may edit Employment Status **or** Basic Information. These are the permissions the employee page uses for its two sections. With only one of them, only that part is shown. An admin or HR account without either sees nothing.
2. **One button, "Does not work here"**, for someone who left, a second entry, or someone who was never an employee.
3. **The inactive row starts the day after the last day,** with "Does not work here. Last day: Jun 10, 2025." in the remarks.
4. **Records made after the person left.** The active rows of old employees were created with the date of the record, often later than the last attendance. An inactive row before such a row would change nothing: the person would stay active. The inactive row then starts the day after the active row starts; the true last day is in the remarks. No existing row is changed. If the active row starts today, the save is refused with a pointer to the employee page.
5. **Last day:** yesterday at the latest, because the `status` column is only brought up to date when a row is saved: a later date would leave the person active. Not before the first attendance. It may be empty only for someone who never came in; then the person is inactive from today.
6. **"Since" is today or earlier,** and is not filled in: a guessed date would be saved unread. The employee page still accepts later dates.
7. **Overlaps:** the employee page has no overlap check on statuses, so there is none here. The row that starts last counts, as everywhere.
8. **Last attendance** is the last day with a time, or the last punch when old punches have no computed day. A time out after midnight belongs to the day before.
9. **30 days:** the lower group is people last seen 30 days ago or more, and people never seen whose record is 30 days old or more. A new record without attendance is in the upper group.
10. **"The last days may not be paid yet"** shows when the person has attendance inside a draft payroll, or after the last final one. It warns only.
11. **Several at once:** a wrong day does not stop the others; that row stays, with its message.
12. **Undo stays available** until another page is opened. Later: the employee page, Active / Inactive Status.

## What a fix does to pay and attendance (as on the employee page today)
- Nothing stored changes: draft items and attendance days stay as they are.
- **Inactive:** the next compute or recompute of any draft leaves the person out completely, also for days worked before the last day. New punches are not computed into days, and the person leaves the calendar and the lists. Hence ruling 10.
- **A status:** the next recompute uses it for holidays from "Since" on. After spec 019 a holiday before "Since" is not paid.

## The Deactivate button of the Employees list
It changes `employees.status` only: no `employee_active_statuses` row, and no audit entry (it updates in bulk, past the audit code). It was not changed here.

| Reads the `status` column | Reads the rows |
|---|---|
| Payroll compute and recompute (who is included) | Payroll start date (earliest row) |
| Attendance compute, also after an import and from the biometric feed | Staff schedule feed `/api/staff-schedule` (the row of the date first; the column only when no row covers it) |
| Attendance Calendar, Attendance Viewer, Day Off Calendar | Active / Inactive Status list on the employee page |
| Dashboard count, Employees list and its filter, badge on Departments and on the employee page | |
| The overnight repair command | |
| **This count and this screen** | |

- Someone set inactive with the button is **not counted** and not listed here (test S-022.1.6).
- Their rows still say active. `syncEmployeeStatus` writes the column from the rows, and with no covering row it writes active. It runs whenever an active/inactive row is added, edited or removed on the employee page. **So after the button, any such save makes the person active again** (unless the saved row itself says inactive today); then they are counted here again.
- Until then the staff schedule feed still lists them as scheduled.
- Someone saved on this screen has both, and stays inactive. **HR should use this screen instead of the button.** For someone already deactivated with the button: add an inactive row on the employee page.

## Also found, not changed
- The addresses that add, edit and remove active/inactive rows check only "may open Employees"; the page hides the form without the Basic Information permission, the server does not refuse. This screen does refuse.
- An inactive row dated in the future on the employee page does not make the person inactive on that day: nothing runs the sync by date.

## Merging
| With | Files that meet | Trial merge |
|---|---|---|
| 021 (de72994) | None in code: 021 changes one line of `employees/index.blade.php`, which 022 leaves alone, and not the layout. `qa/stories.md`: both add a slice before "Owner checks"; keep both | Clean before the stories were written; 022's 30 and 021's 35 tests pass |
| 019 (2c4228a) | `app/Models/Employee.php` merges by itself. `qa/stories.md`: keep both slices | 022's 30 and 019's 13 tests pass |

019 may later use `ScheduleResolver::employmentStatusFor()` and 022 uses `Employee::missingStatus()`: the same rule, once for a date of a loaded employee and once as a count in the database.

## Release and way back
Nothing to run besides the usual clearing of the compiled views. After the release: the number in the menu should be the number of active employees without a status (33 on 2026-12-29, fewer if the button was used).

Way back: set the code back to the version before. Nothing to undo in the database; rows saved here are ordinary rows of the employee page.

## Not verified
- MySQL: the tests and the local copy use SQLite, with the date columns made to keep only the date as MySQL does.
- Two people saving in the same instant. One after the other is tested; the employee's row is locked while saving.
- The live permissions of the HR and admin accounts, and the live number.
- A real phone.