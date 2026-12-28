# 023 - Result

Base: b8b636b, merged with ac6becc (019 and 024, live). **One migration: six rows in `feature_permissions`. No table, no column, no new package.**

## What shipped
- **Check with Excel** on the payroll list, the run page and `/payroll/{run}/check-excel` (`PayrollExcelCheckController`, `payroll/check-excel.blade.php`).
- **Reading and comparing** in `app/Services/PayrollExcel/`: `XlsxReader` (the file, with limits), `PayrollWorkbook` (what the Excel says), `NameMatcher`, `SitePayslip` (a stored item in the lines of the Excel), `PayrollExcelCheck` (the answer), `DifferenceReasons` (why), `FixLinks` (where to fix it).
- **HR creates and checks:** `payroll_create` and `payroll_excel_check` on the Feature Permissions page. The `feature:` middleware takes several keys; any of them opens the address.
- **A second draft of a cutoff is asked first**, for everyone, with a link to check the one that exists.
- **The log:** when a payroll statement fails in the database, Laravel wrote it with its values, which are people's pay. Now only the error and the place are written.

## Evidence
1. **Tests first:** 43 tests, 42 red before any code (`023-evidence/red-tests-before-code.txt`; the one pass: the other payroll addresses are refused for HR already today). Now 56 tests, green. The added ones came from the real files, from spec 024 and from the proof below.
2. **Full suite** on the merged code, at 2340409: 737 tests, 205,176 assertions, 1 failure, the known date-bound `ApprovalsPageTest::test_s_10_1_nav_count_and_list` at line 160 (`023-evidence/full-suite-after.txt`).
3. **No pay for HR** (`NoPayAnywhereTest`, as HR Staff and as Admin): every GET address of the site as page and as JSON, every payroll address with every method, every answer of the check, creating a run, and a database error while creating. Two of the invented people have days without an employment status, and what a recompute would pay is looked for too. Looked for in the body, the headers (file names), the messages for the next page and the log. A payroll address added later fails this test until it is refused or listed on purpose.
4. **Over HTTP** on a local copy (PHP at 2 MB a file, 8 MB a post, 128 MB memory): upload, check again and a 3 MB file as CEO and as HR; a 9 MB file as CEO only.
5. **Looked at** at 1366 and 390 px with invented people: no page is wider than the screen. The pictures are kept outside the repository.

## The four real files against the live runs (read only, counts only)
| Cutoff | Run | People | Matched | Same | Rounding | Not the same | Lines that differ |
|---|---|---|---|---|---|---|---|
| Aug 11–25 | 136 | 12 | 12 | 8 | 3 | 1 | special holiday 1 |
| Sep 11–25 | 143 | 12 | 12 | 9 | 3 | 0 | |
| Sep 26–Oct 10 | 145 | 12 | 12 | 8 | 0 | 4 | daily rate 4, other deductions 4 |
| Oct 26–Nov 10 | 152 | 14 | 14 | 12 | 2 | 0 | |

- Nobody had to be picked by hand. No unmatched, no unread cell.
- Needs checking: in September five people have two payslip tabs and SUMMARY takes only one of them; in October–November one TOTAL leaves out one person.
- A recompute would change 1 person in run 136, 1 in run 145 and 5 in run 152: the site, or its rules, changed after they were computed.
- **Runs 145 and 152 each still pay one person for days without an employment status. A recompute would not pay them** (spec 024). The page names the person and the days, and says to set the status first.
- A cutoff has several drafts on the live site; only the newest was compared. Reading takes under 0.1 s and comparing 1.0 to 1.4 s, with 42 MB of memory.

## Rulings
1. The stored run is compared, not a fresh calculation. When a recompute would change someone, the page says so.
2. Under 1 peso is rounding, listed apart. 1 peso is a difference.
3. When both sides have as many paid days and only the rate differs, one line says so.
4. Names between the tabs of one Excel may differ in one first name. Between the Excel and the site only a certain match counts; the rest is asked.
5. When a TOTAL leaves out someone and two people have that amount, both are named.
6. The amounts follow `nav_payroll`. **Whoever gets that permission later also sees the amounts here.**

## What HR could still work out
- **"The same" tells HR that the site's net pay is what their Excel says** (within 1 peso). That is the purpose of the check.
- By uploading changed Excels again and again, someone could find an amount for a person. No higher or lower is shown, so it is guessing. Nothing counts or limits the tries.
- HR sees the days, minutes and hours the site counted, and on the employee page already sees and sets rates and deductions. With those, most of a payslip can be computed by hand, as today.
- Names of adjustments and their amounts are not shown; that one exists can be told when the line is not listed as different.

## Days without an employment status (024)
| Case | What the check says |
|---|---|
| Some days have no status | "No employment status for these days: Nov 12, Nov 13. The site does not pay them. Set the status, then recompute the run." with a link to the status. Overtime on such a day and the rice allowance say it too |
| The whole cutoff | The same, "the site pays nothing", and no other reason that would mislead |
| The status was set after the compute | "The status is set now: recompute the run." |
| An older draft still pays the days | Under Needs checking: "A recompute will not pay them. Set the status first." |

HR reads "ask the CEO to recompute the run". The merge had one conflict, in the import lines of `PayrollController`; both were kept.

## Release
1. Push. Until step 2 HR sees nothing new; the CEO accounts can already check.
2. `php artisan migrate --force` in `/var/www/hr-attendance`. It runs only `2026_12_29_000001_add_payroll_create_and_check_permissions` and adds six rows, on for `ceo`, `admin` and `hr_staff`. On the live site that gives the new right to **3 accounts: 2 Admin, 1 HR Staff** (3 CEO accounts have it anyway).
3. Check: the six rows are there; an HR account opens `/payroll`; `/payroll/{run}` answers 403 for it.

**Way back**
- Only HR's right: untick the two rows on Settings, Feature Permissions. At once, no deploy.
- The rows: `php artisan migrate:rollback --step=1 --force`, when this migration is the last one run.
- The code: the commit before. The rows may stay; the old code does not read them. Runs HR created are ordinary drafts.

## Not verified
- A 9 MB file sent by HR over HTTP (the local server stopped answering in that try, and it was not tried again). A test covers the answer for a post that is too large.
- A real HR account on the live site, a real phone, and an Excel saved by something other than Excel (tested: HR's four files and the layout built in the tests).
- The page inside the live web server. Its limits were read (2 MB a file, 8 MB a post, 128 MB, 30 s) and used in the local copy.
