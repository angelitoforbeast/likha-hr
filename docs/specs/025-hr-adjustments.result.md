# 025 - Result

Base: 05e8417 (live). **One migration: one nullable column, `payroll_adjustments.created_by`, and three rows in `feature_permissions`. No table, no new package.**

## What shipped
- **Additions and deductions**: a button on each draft of the payroll list, and the page `/payroll/{run}/additions` (`PayrollAdditionsController`, `payroll/additions.blade.php`): the people of the run, the lines HR entered, Add, change and remove.
- **One save for both pages**: `PayrollAdjustmentService` holds what the run page did (rules, lock, lines, snapshot, net pay). The run page and the new page both call it; for HR it only touches the lines HR entered.
- **Nothing is lost**: a page sends what it was opened with. When the lines of the person changed meanwhile, nothing is saved, the page lists what is saved now, and what was typed stays. The run page of the CEO does the same, so the CEO does not delete a line HR just added.
- **Who added it**: under each name on the run page, and in the Edit Adjustments window. A held line is there too, marked as not in the pay.
- **The permission** `payroll_adjustments` on the Feature Permissions page. The payroll list and the menu open with it alone.

## Evidence
1. **Tests first:** 27 new tests and two older ones that list the payroll addresses, 29 of 29 red before any code (`025-evidence/red-tests-before-code.txt`; the two passes there are older cases that do not name the new addresses). A 28th was added for held lines, also red first. Two of the first tests were corrected while building: when Check with Excel is offered, and which run has no button. All green now.
2. **Full suite**, with spec 026 on top: at c739242: 771 tests, 212,118 assertions, 1 failure, the known date-bound `ApprovalsPageTest::test_s_10_1_nav_count_and_list` (`025-evidence/full-suite-after.txt`).
3. **No pay for HR** (`NoPayAnywhereTest`, as HR Staff and as Admin): the new page is in the list of payroll addresses HR may use and in the sweep over every GET address. Every answer of it (saved, changed meanwhile, not valid, a line that is not theirs, a person outside the run, the page, the page as JSON, a database error while saving) is searched in the body, the headers, the messages and the log for any pay of the site, and for the name and amount of a CEO line.
4. **Used in a browser** on a local copy with invented people, at 1366 and 390 px: add, a refused save with what was typed still there, change, remove, a change by someone else meanwhile, HTML in a name, then the run page and a save as CEO. No page is wider than the screen, no script error. The pictures are kept outside the repository.

## Rulings
1. **Whose line it is follows the permission of today.** A line counts as HR's when the role of its author may not open the payroll now. If `nav_payroll` is ever given to Admin, the lines of Admin become "the CEO's" for HR Staff; if it is taken away again, the lines an Admin entered show to HR.
2. A line of a deleted account counts as the CEO's, because the site can no longer tell. The CEO sees "added by a deleted account". The column has no foreign key for that reason.
3. The CEO may open the new page too and sees it as HR does: the lines of HR, and how many others. A line the CEO adds there is the CEO's.
4. When the CEO adds a line while HR has the page open, HR's save is stopped once and says so, before the same thing is added twice.
5. The author is not stored in the draft's snapshot, so the snapshot, payslip, print and CSV stay as they were. The run page finds the author by the name and amount of the line, else by its name.
6. The run page (GET) of a final run for HR's page goes back to the list with a message; a save gets 403.
7. **Before the migration HR has no permission row yet, so for HR nothing is new: no button, and 403.** The message that payroll is being updated is for whoever can open the page then: the CEO, or HR when the rows exist without the column.
8. An open run page from before the release still saves as before, without the check for changes, until it is reloaded.

## What HR could still work out
- That the CEO added lines for a person, and how many. Not the names or amounts.
- A line HR entered that the CEO changed shows the new name and amount to HR, and the new name is offered while typing. **The CEO should not write an amount or a private note into a line of HR.**
- A held line tells that the person is not paid at all in this draft. HR sets the status and sees it missing already.
- The Excel check still says "the same" when the site's net pay is what the Excel says (spec 023). HR can now change the site's side too, by its own lines. No amount is shown by that.

## Known limits
- The lines belong to the cutoff, not to one run, as before. After a run is final, HR can still change them through another draft of the same cutoff. The final run keeps its amounts, but a line that was renamed or removed since has no author on its page any more. The audit log has it.

## Release
1. Push. Until step 2 HR sees nothing new. The CEO sees the button; the page says payroll is being updated. The run page works as before.
2. `php artisan migrate --force` in `/var/www/hr-attendance`. It runs only `2026_12_29_000002_add_author_to_payroll_adjustments`: the column first, then the three rows. It waits at most 10 seconds for the table and can be run again after a stop.
3. Check: the column and the three rows are there; an HR account sees the button on a draft and the page opens; `/payroll/{run}` answers 403 for it.

**Way back**
- Only HR's right: untick the row on Settings, Feature Permissions. At once, no deploy. The lines stay and are paid.
- The code: the commit before. The column and the rows may stay; the old code does not read them, and lines it saves have no author.
- The migration: `php artisan migrate:rollback --step=1 --force`, when it is the last one run. The lines and amounts stay, but **who added each line is lost**: after a new migrate all of them count as the CEO's.

## Not verified
- On MySQL: the tests and the local copy use SQLite. That one save really waits for another, and the time the column takes, cannot be shown there. The order of the locks is the one tested for spec 017.
- A real HR account on the live site and a real phone.
