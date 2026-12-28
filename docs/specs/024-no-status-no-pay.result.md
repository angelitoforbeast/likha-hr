# 024 - Result

Base: b8b636b (live: 021 and 022). The branch also holds 019, whose holiday rule stays inside this one. Code: 29297d1; tests: 8a7dea5. The commit after them holds documents only.

## What shipped

- **The rule** (`PayrollService::daysWithoutStatus`): one place gives the days no employment status covers. The payroll calculation, the run page and the old-draft question all ask it.
- **The calculation:** such a day is a "No status" row with its punches and a warning, and counts for nothing. With no day left that counts: no benefits, no deductions, adjustments held.
- **Run page (drafts):** who is not paid, the days, Fix now; a second notice when the stored pay and the statuses do not agree; both repeated by Finalize.
- **Old drafts:** a recompute that would lower a pay for days without a status changes nothing at first. It shows each name, the days, and the pay before and after, and runs only when exactly that list is confirmed.
- **Missing Status screen:** a "Since" later than days the person came in says how many days will not be paid, while choosing and after the save.
- `payroll:compare` knows the new day type. The buttons of the run page wrap on a phone (the page was 18 px too wide at 390 px).
- No migration, setting, package, route or permission. The release recomputes nothing.

The choices for benefits, deductions, SIL and adjustments are in the table of the spec.

## Evidence

1. **Red first:** `024-evidence/red-tests-before-code.txt`: 17 of 21 failed before the code, the other 4 check what stays the same. For the old-draft question, 4 of 5 failed; the fifth checks when it is not asked.
2. **Full suite:** **682 tests, 169,939 assertions, 1 failure** at 8a7dea5, one process, 5:47 (`024-evidence/full-suite-8a7dea5.txt`): the known date-bound `ApprovalsPageTest::test_s_10_1_nav_count_and_list`, line 160.
   The first full run, on 29297d1, had one more failure: `NewHireRateTest::test_s_014_1_rate_after_midpoint_is_paid`, whose made-up employee had no status. Its fixture got one; no product code changed after 29297d1.
3. **Found by existing tests and corrected before the commit:** a stored item with damaged day rows crashed the run page; a native pop-up on the payroll page (now a notice).
4. **Browser**, 1366 and 390 px, invented people: run page, two payslips, the "Since" note, the old-draft question, its confirmation, and Finalize. No sideways scroll, no script error.
5. **Live, read-only, counts only,** with the code of 29297d1 in memory on the server (HEAD b8b636b), 2026-12-29 05:33 Manila:

| Cutoff (newest draft) | Would lose pay | Reason |
|---|---|---|
| Dec 11 to 25 | 0 | |
| Nov 26 to Dec 10 | 0 | |
| Nov 11 to 25 | 0 | |
| Oct 26 to Nov 10 | 1 | gap |
| Oct 11 to 25 | 1 | gap |
| Sep 26 to Oct 10 | 1 | gap |
| Sep 11 to 25, Aug 11 to 25 | 0 | |
| Feb 11 to Apr 10 (4 cutoffs) | 2 each | the first status starts after the cutoff |

3 different people. Nothing changes for them unless an old draft is recomputed, and that now asks first: 30 of the 74 drafts would ask. 33 active employees have no status today; none has a rate or a payroll item.

## Existing tests that changed

| Test | Why |
|---|---|
| `ApprovalsTestCase` (Employee One and Two), `OvernightTestCase`, `AdjustmentMigrationTest`, `NewHireRateTest` | The made-up employees had no status, so they would not be paid. They get a Training status; no assertion changed |
| `PayslipTestCase::hire` | The status starts in January instead of on the start date, so the cases of 017 about work before the start date stay paid |
| `NoStatusPayTest` (019) | The six cases about the pay of a day without a status are replaced by `NoPayTest`; S-019-6 expects the new row and warning |
| `NoStatusRunPageTest` (019) | Rewritten for the new texts |

## Behaviour to know

- **Work before the start date** is now paid only when a status covers that day (before: always, with a warning).
- **The "Since" note is on the Missing Status screen only.** The Employment Status card of the employee page does not say it.
- **An employee set inactive** is left out by a recompute, as before. The old-draft question does not count that, only days without a status.
- **The question covers a loss through missing statuses only.** A pay that becomes lower for another reason (attendance, rates) is recomputed without a question, as before.
- The staff schedule feed follows 019: someone without a status is listed as due to work on a holiday.

## Release

1. On the server: HEAD is b8b636b and `git status` is clean, no import is running, the queue is idle, `/login` gives 200; note the number of errors in the log.
2. Take the live count again: nobody in the draft of the current cutoff has a day without a status.
3. Backup of the three payroll tables, as root:

   ```
   umask 077; F=/root/backup/hr-payroll-before-024-$(date +%Y%m%d-%H%M).sql.gz
   set -o pipefail; mysqldump --single-transaction hr_attendance payroll_runs payroll_items payroll_adjustments | gzip > "$F" && gzip -t "$F" && ls -l "$F"
   ```

4. Push this commit to main (a fast-forward of b8b636b); the hook deploys it. No migration.
5. Check: HEAD, `php -l` on the changed files, restart `hr-queue-worker.service`, `/login` 200, no new error in the log, `php artisan payroll:compare <the current draft>` runs. **Do not recompute anything.**

## Way back

1. `git push origin +b8b636baeea9fd563d0dbe9e0e8670202e330f2c:main` (a forced push has not been tried on this server; otherwise a commit that restores that tree), clear views and routes, restart the worker.
2. No table changed shape. A draft recomputed in between keeps its new amounts: recompute it with the old code, or restore it from the backup. Restoring the three tables also undoes every other payroll change made after the backup.

## Not checked

MySQL was used for the read-only calculation only, not for saving. The dump command and the forced push were not run.
