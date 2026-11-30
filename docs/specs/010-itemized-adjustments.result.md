# Result: spec 010 itemized adjustments

**Status:** ready for review, not released
**Date:** 2026-11-30 (built 2026-10-31)
**Branch / PR:** feat/010-itemized-adjustments-live, from live 66a7bd1; not pushed, no PR
**Preview or run link:** n/a (no deploy); rendered pages in `docs/specs/010-evidence/`

## Update 2026-11-30: what gets released

This section replaces the October deploy notes. The code commit is 1568875, 8 commits on top of 66a7bd1. Anything after it is docs and evidence only. No 017 code is included.

### Conflicts
The 7 October commits were cherry-picked onto 66a7bd1. Only `qa/stories.md` conflicted: both sides are kept, with slice 010 between 009 and 011 and its owner check in the same order. `PayrollItem.php` (`absent_days` as a float), `PayrollService.php` (specs 014 to 016) and `payslip.blade.php` (half-day SIL) merged automatically, and the live changes are still there.

### What changed since October
1. **Pay:** a row with an amount but no name was left out of the pay. Every row with an amount is now paid, shown and editable. Without a name, it is named from its note.
2. **Before the migration:** the run page and saving failed, and creating a run left an empty run behind. See "Between the push and the migration".
3. **Migration order:** `payroll_items.adjustment_lines` is the readiness check. `up()` adds it once lines can be saved, and `down()` drops it before it changes any adjustment row. A `down()` that is run again keeps the line names in the note. Row changes run in transactions, under locks. A DDL statement waits at most 10 seconds for a table lock.
4. A save checks the run and the item again under a lock, so a run finalized meanwhile is refused.
5. If an item's saved lines do not add up to its stored adjustment, that adjustment is shown as one line instead.
6. `+100` and a typed or pasted minus sign are accepted. A name made from a note can be saved again as it is, and its note stays. A backslash followed by a quote cannot end a CSV cell early.

### Tests
- The tests for items 1 to 4 and 6 failed before the fix. `test_s_010_14` (a stopped `down()`) was rewritten after that run, and was checked separately against the October migration, where it fails. Item 5 has no separate failing run: its check comes after the item 1 check in `test_s_010_12`, which stopped that test first.
- One October test changed, in `AdjustmentMigrationTest`: a name cut at 60 characters no longer ends with a space.
- Adjustments: `OK (18 tests, 413 assertions)` (11 from October, 7 new). HalfSil (22), Rates (27) and Overnight (35) passed on the cherry-picked code, and they are part of the full suite.
- Full suite on 1568875: 479 tests, 4689 assertions, 1 failure. At 66a7bd1: 461 tests, 4276 assertions, 1 failure. Both fail only `ApprovalsPageTest::test_s_10_1_nav_count_and_list`, which depends on the date.

### MySQL and the pay comparison
Run `bash docs/specs/010-evidence/mysql-check.sh`. The output is in `docs/specs/010-evidence/mysql-check.txt`: `OK (1 test, 399 assertions)` on MySQL 8.0.42. The port was closed and the data folder deleted afterwards (251 MB). The first run stopped on a check of hidden console output in the test itself. After that check was changed, both full runs passed.
- The made-up data is 3,393 adjustment rows, 4,112 items and 97 runs (63 final). It includes zero amounts, empty notes, 1,000-emoji notes, the largest amounts, two runs for one cutoff, the same employee twice in a run, items that differ from their adjustment row, and orphans. The unique key refuses duplicate adjustment rows.
- **The pay stayed the same at every step:** up, up again, down, a stop after each DDL statement and inside each data step (in both directions, each followed by a second run), and up. Each step compares every item's `adjustments`, `gross_pay` and `final_pay`, and the sum per employee and cutoff, as stored decimals. The release check gave the same output at every step with the old single adjustments. Final runs are included.
- The first `down()` gave back every adjustment row and item exactly. After several lines, `down()` leaves one row with the same total and the names in its note, and it can change item notes, also in final runs.
- A recompute with the new code gives the same adjustment, gross and final pay as 66a7bd1's own compute, for 42 employees.
- +100 Bonus and −20 House rent are two lines. The total is +80 after the save, a recompute, and deleting and recreating the run. A final run refuses changes.
- Stops were simulated by an exception right after the SQL statement. The server process was not killed.

| `up()` step | If it stops after this step | Time in the MySQL check |
|---|---|---|
| 1. add `name` | Writes refused | 6 ms |
| 2. add the plain index | Writes refused | 17 ms |
| 3. name the rows (one transaction) | Writes refused; a stop inside it changes no row | 930 ms of locks on `payroll_adjustments` rows |
| 4. drop the unique key | Writes refused | 5 ms |
| 5. add `adjustment_lines` | Writes open; an item without saved lines shows its adjustment as one line | 10 ms |
| 6. save each item's line (one transaction) | Finished; a stop inside it is the same as after step 5 | 1,333 ms of locks on `payroll_items` rows |

After any stop, run the same command again. `down()` goes in this order: item notes, drop `adjustment_lines` (writes refused from here), one row per employee and cutoff, unique key back, drop the plain index, drop `name`. Run it again after a stop too. It took 120 ms with one line per employee and cutoff. These are times on this computer with nobody else using the database. Live will differ, and other queries can wait behind a DDL statement while it waits for its lock (up to 10 seconds each).

### Between the push and the migration
| Code and tables | What works | What doesn't |
|---|---|---|
| New code, old tables | The payroll list, create, run, payslip, print and CSV pages. The run page shows a message that payroll is being updated. | Saving an adjustment (503), and creating or recomputing a run (both send you back with the message). Nothing is changed. **Finalize and Delete still work: don't use them until the release is finished.** A deleted run can't be recreated until the migration has run. |
| New code, `up()` stopped before step 5 | As above | As above |
| New code, `up()` stopped after step 5 | Everything | Nothing is refused. Run the migration again anyway. |
| **Old code, new tables** | Pages that only show data. A payslip shows the total as one adjustment. | **Wrong pay: a compute or recompute pays only one of an employee's lines, and a save changes only one of them.** A save can also leave an old name and old lines behind. Never compute, recompute or save in this state. |
| Old code, after `down()` | Everything, with one adjustment per employee and cutoff | |

A payroll page left open from before the push sends the old form, and its save is refused: 503 before the migration, 422 after it.

### Release
**Not checked on live:** the app folder, the database name, whether root can use `mysql` there through the local socket, and the MySQL version. Fill in the first two. If `sudo mysql` can't connect, stop: do not put a password in a command. Nobody should use payroll until step 7 is done.

```bash
DB=<database>; APP=<app folder>; M=2026_10_31_000001_itemize_payroll_adjustments
```
1. **Before the push, check the tables (read-only).** Live has at least one column that no migration creates, so stop if the unique key on (employee_id, cutoff_start, cutoff_end) isn't named `unique_emp_cutoff_adj`, a table isn't InnoDB, a `name` or `adjustment_lines` column is already there, or an amount is over 1,000,000 (staff would have to change that line before saving any line of that employee for that cutoff).
```bash
sudo mysql -B "$DB" -e "SELECT VERSION();
SELECT table_name, engine FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('payroll_adjustments','payroll_items','payroll_runs');
SELECT index_name, non_unique, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS cols FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='payroll_adjustments' GROUP BY index_name, non_unique;
SELECT COUNT(*) AS new_columns FROM information_schema.columns WHERE table_schema=DATABASE() AND ((table_name='payroll_adjustments' AND column_name='name') OR (table_name='payroll_items' AND column_name='adjustment_lines'));
SELECT COUNT(*) AS over_a_million FROM payroll_adjustments WHERE ABS(amount) > 1000000;"
```
2. **Back up.** This prints only row counts, the size and a checksum. The row counts are read after the dump, so they match it only if nobody used payroll meanwhile. On MariaDB, leave out `--set-gtid-purged=OFF`.
```bash
sudo bash -c 'set -euo pipefail; umask 077; mkdir -p /root/backup-010; chmod 700 /root/backup-010
F=/root/backup-010/payroll-$(date +%Y%m%d-%H%M%S).sql.gz
mysqldump --single-transaction --no-tablespaces --set-gtid-purged=OFF "$1" payroll_adjustments payroll_items payroll_runs | gzip > "$F"
gzip -t "$F"
for t in payroll_adjustments payroll_items payroll_runs; do echo "$t $(mysql -N -B "$1" -e "SELECT COUNT(*) FROM $t")"; done
stat -c "%s bytes" "$F"; sha256sum "$F"' _ "$DB"
```
3. **Push the reviewed commit** (this deploys it). Don't run any other migration.
4. **Check that the new code is running:** open a draft run in the browser. It must say "Payroll is being updated". If it doesn't, stop: old code must never run on the new tables.
5. **Save the numbers from before the migration** (read-only; totals and checksums only):
```bash
sudo bash -c 'set -euo pipefail; umask 077; mysql -B "$1" < "$2/docs/specs/010-evidence/release-check.sql" > /root/backup-010/before.txt; cat /root/backup-010/before.txt' _ "$DB" "$APP"
```
6. **Run only this migration**, as the app's usual user. If it stops, run the same command again.
```bash
cd "$APP" && php artisan migrate --path="database/migrations/$M.php" --force && php artisan migrate:status --path="database/migrations/$M.php" && php artisan view:clear
```
7. **Compare the numbers.** `diff` must print nothing, `unnamed` and `without_lines` must be 0, and `lines_column` must be 1. If not, stop and keep payroll closed. Don't restore the backup over newer data without a decision. If someone saved after step 6, check the audit log before calling a difference an error.
```bash
sudo bash -c 'set -euo pipefail; umask 077; mysql -B "$1" < "$2/docs/specs/010-evidence/release-check.sql" > /root/backup-010/after.txt; diff /root/backup-010/before.txt /root/backup-010/after.txt && echo SAME
mysql -B "$1" -e "SELECT COUNT(*) AS unnamed FROM payroll_adjustments WHERE name IS NULL AND amount <> 0; SELECT COUNT(*) AS without_lines FROM payroll_items WHERE adjustment_lines IS NULL AND adjustments <> 0; SELECT COUNT(*) AS lines_column FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=\"payroll_items\" AND column_name=\"adjustment_lines\""' _ "$DB" "$APP"
```
Then open a draft run: the message is gone, and Edit Adjustments opens.

### Rollback (tables first, then the code)
1. Nobody uses payroll. Run the step 2 backup again, and the step 5 check, saved as `/root/backup-010/rollback-before.txt`.
2. **With the new code still on the server**, roll back only this migration. Never run it without `--path`. If it says the migration wasn't found, or anything other than this file is listed, stop. (It rolls back only from the newest batch. If another migration ran after this one, stop and ask.)
```bash
cd "$APP" && php artisan migrate:status --path="database/migrations/$M.php" && php artisan migrate:rollback --path="database/migrations/$M.php" --force
```
If it stops, run the rollback command again.

3. Run the check again, saved as `/root/backup-010/rollback-after.txt`, and compare the two files. Only `row_count` and `non_zero` in the last block ("adjustment rows") may differ, where several lines became one. Every other number must be the same. The run page shows "Payroll is being updated" again.
4. Revert the release's commits and push that (this also deploys). Open a draft run: the message must be gone.

**If the code is reverted first by mistake:** keep payroll closed and change nothing, put the 010 code back, and then start at step 1. If the old code saved, computed or recomputed anything meanwhile, the pay may already be wrong. Don't roll back yet: check those changes with the owner first.

### Not verified, and limits
- Nothing was pushed or run on live. The release and rollback shell commands were not run. The check did run the artisan migrate and rollback of this one file through the app, and the release-check queries. There was no browser or real-phone check.
- If two people edit the same employee's lines at the same time, the last save replaces the whole set, so it can remove a line the other person just added. The old single number also kept only the last save. The audit log has both.
- Finalize and Recompute in the same moment are not locked against each other. That is also true on live today.
- Left for a docs-only commit after the release: the preview, the new stories, and the notes for combining with 017.

# The October build (2026-10-31)

Where this part and the update above differ, the update is right.

## Summary
An employee's adjustment in a payroll run is now a set of named, signed lines (e.g. "House rent" -1,000.00, "Bonus" +500.00) instead of one number and a note. No new table: each `payroll_adjustments` row is one line once it has a `name` (the unique key per employee and cutoff became a plain index), so the lines keep surviving Recompute and delete-and-recreate, and every add, edit and remove is audited by the existing `Auditable` trait. Each run keeps a snapshot of the lines in the new `payroll_items.adjustment_lines` JSON column, and `payroll_items.adjustments` stays as their sum (added in centavos), so net pay, the run totals, the print and Finalize are computed exactly as before. The Edit Adjustments modal edits the lines with a live sum and name suggestions; the payslip lists positive lines under Additions and negative ones under Deductions; the CSV has one column per line name plus the total. An idempotent migration turns every existing non-zero adjustment into one line named from its note, and its down() gives back the single values.

## Case table
| Case | Test | Result |
|---|---|---|
| S-010.1 add, edit, remove lines; modal, sum, suggestions | `ItemizedAdjustmentsTest::test_s_010_1_add_edit_remove_lines` | pass: `✔ S-010.1 lines are added, edited and removed per employee; the run page modal shows them, their sum and name suggestions` |
| S-010.2 net and totals to the centavo | `ItemizedAdjustmentsTest::test_s_010_2_net_and_totals` | pass: `✔ S-010.2 net pay is the untouched computation plus the sum of the lines; run page, payslip, print and CSV agree to the centavo` |
| S-010.3 payslip sections, CSV layout, escaping, formula guard | `ItemizedAdjustmentsTest::test_s_010_3_payslip_and_csv_layout` | pass: `✔ S-010.3 payslip lists positive lines under Additions and negative ones under Deductions; CSV has a column per line name; names are escaped and formula-guarded` |
| S-010.3b CSV column names strict and unique | `ItemizedAdjustmentsTest::test_s_010_3b_csv_column_names` | pass: `✔ S-010.3b CSV: numeric-looking names stay separate columns and a name like a fixed column gets a suffix, so the line columns add up to the total` |
| S-010.4 Recompute, delete-and-recreate, FINAL lock | `ItemizedAdjustmentsTest::test_s_010_4_recompute_and_final_lock` | pass: `✔ S-010.4 lines survive Recompute and delete-and-recreate; a FINAL run refuses changes and keeps them` |
| S-010.5 migration, nets identical, idempotent, down() | `AdjustmentMigrationTest::test_s_010_5_migration` | pass: `✔ S-010.5 each non-zero single adjustment becomes one line named from its note; nets before and after are identical; up() twice is a no-op; down() restores the single values` |
| S-010.5b down() after itemizing | `AdjustmentMigrationTest::test_s_010_5b_down_after_itemizing` | pass: `✔ S-010.5b down() after itemizing folds the lines of each employee and cutoff into one row with their sum, so the old code pays the same` |
| S-010.5c migration past 1,000 rows | `AdjustmentMigrationTest::test_s_010_5c_migration_pages_through_all_rows` | pass: `✔ S-010.5c up() names every row and snapshots every item when far more than one page (1,000) qualifies` |
| S-010.6 audit who, when, old → new | `ItemizedAdjustmentsTest::test_s_010_6_audit` | pass: `✔ S-010.6 every add, edit and remove is in the audit log with who, when, old and new` |
| S-010.7 server-side validation | `ItemizedAdjustmentsTest::test_s_010_7_validation` | pass: `✔ S-010.7 a line without a name, with a zero, oversized or over-precise amount, or of another employee is refused server-side and nothing changes` |
| S-010.8 phone width (P2) | `ItemizedAdjustmentsTest::test_s_010_8_phone_width` + `docs/specs/010-evidence/modal.html` | pass in the HTML: `✔ S-010.8 the modal is usable at phone width: full screen below 576 px, line rows wrap, no fixed widths`; a real phone is an owner check |
| S-010.9 existing suites | full suite | pass: `OK (330 tests, 3267 assertions)` (baseline 89b9676: `OK (319 tests, 2928 assertions)`) |

Tests first: `docs/specs/010-evidence/spec-010-tests-red.txt` shows all 9 first cases failing before the code (`Tests: 9, Assertions: 18, Errors: 3, Failures: 6.`). S-010.3b, S-010.5c and the new S-010.7 inputs were added after the review and failed on the pre-fix code (3 failures) before the fix.

## Story changes
- Added "Slice 010 – Payroll adjustments as itemized lines" to `qa/stories.md`: cases S-010.1 to S-010.9 (S-010.3b, S-010.5b and S-010.5c split out as edges of .3 and .5; S-010.9 is the existing-suites case), and the owner check "S-010.8 on a real phone". Reason: the slice had no stories yet; the splits are the review findings turned into cases.

## Done-when checklist
- [x] P1 pass with tests (failing first): S-010.1 to S-010.7 all pass; red run in `docs/specs/010-evidence/spec-010-tests-red.txt`, green run in `docs/specs/010-evidence/spec-010-tests.txt`.
- [x] Full suite no new failures vs 89b9676: baseline `OK (319 tests, 2928 assertions)` (`docs/specs/010-evidence/baseline-89b9676.txt`); branch `OK (330 tests, 3267 assertions)` (`docs/specs/010-evidence/full-suite.txt`). No existing test was changed.
- [x] Evidence: rendered run page, modal and payslip HTML with seeded lines under `docs/specs/010-evidence/`: `run-page.html`, `modal.html`, `payslip-e1.html`, plus `print.html`, `export.csv`, `save-reply.json`, `refused-reply.json`. Seed: E1 (SSS 300) House rent -1,000, Bonus +500, `<script>alert(1)</script>` +25.50; E2 Transport allowance +240, `=HYPERLINK("http://x")` -10. Checked in them: E1 Basic 5,196.75 + Additions 525.50 - Deductions 1,300.00 = NET PAY 4,422.25 on the payslip, and 4,422.25 on the run page, the print and the CSV; run totals Adj. -244.50 and NET 9,332.25; the script name appears only escaped (`&lt;script&gt;`, 0 raw occurrences in the three HTML files); the CSV header has `'=HYPERLINK(""http://x"")`.
- [x] Deploy notes (migration, backup of the payroll tables first): below.
- [x] Result with the final line: below.

## How to run
```
git checkout feat/010-itemized-adjustments
composer install
php artisan test                                   # or: php vendor/bin/phpunit
php vendor/bin/phpunit --testdox tests/Feature/Adjustments
```
Tests use sqlite in memory from `phpunit.xml`; no `.env` needed.

## Rulings
Ruling: no new table; each `payroll_adjustments` row is one line (new nullable `name` string(60)), and the unique key (employee, cutoff_start, cutoff_end) becomes the plain index `idx_emp_cutoff_adj_lines` — the table already holds the per-cutoff master and is already audited — cost if wrong: a later move to a separate lines table; the data is easy to copy.
Ruling: the per-run snapshot is a new JSON column `payroll_items.adjustment_lines` (`[{name, amount, note?}]`); `payroll_items.adjustments` stays and is always the sum — FINAL runs keep showing their own lines and every total, the print and Finalize stay untouched — cost if wrong: one extra column.
Ruling: an old zero-amount row that only carried a note keeps `name` null and is not a line; its note still reaches the item note (Notes column of the CSV) as before — nothing is lost — cost if wrong: an old note that staff cannot clear from the modal (see Deferred minors).
Ruling: the old `notes` column stays on migrated rows; the payslip shows it in small italics under the line only when it says more than the name (e.g. a note longer than 60 characters); renaming a migrated line clears its old note — the name becomes the source of truth once edited, and the audit log keeps the old note — cost if wrong: a cleared note readable only in the audit log.
Ruling: a migrated name is the note with whitespace and control characters collapsed to single spaces, first 60 characters, or "Adjustment" when the note is empty — matches the 60-character limit of new names — cost if wrong: longer notes are truncated in the name (the full note stays, see above).
Ruling: "print" on the payslip is the payslip page's print; the run summary print (`export-pdf`) keeps one "Adjust." column per employee holding the sum — a column per name does not fit a landscape summary — cost if wrong: add the names there later.
Ruling: CSV layout: one column per distinct line name in the run, sorted case-insensitively, placed between "Gross Pay" and the "Adjustments" total; the header is the name itself; a name equal to a fixed column gets " (adjustment)"; names are compared strictly ("1" and "1.0" are two columns); an employee's lines of the same name are added together; the cell is blank where an employee has none; amounts are formatted like the other columns (thousands comma) — cost if wrong: a spreadsheet that reads fixed column positions after "Gross Pay" must be adjusted (Adjustments, Final Pay and Notes keep their names).
Ruling: the formula guard prefixes a quote to every staff-typed text cell (line-name headers, employee and department names, notes) starting with `=`, `+`, `-`, `@`, tab or carriage return — the same injection applies to all of them — cost if wrong: an employee name starting with "-" shows a leading quote in the CSV.
Ruling: validation beyond the spec: at most 50 lines per employee and cutoff; amount at most 7 whole digits and 2 decimals (1.005 is refused, not rounded); names refuse control and invisible formatting characters (bidi overrides, zero-width, line separators) and names made only of spaces; the same name twice for one employee is allowed — sane bounds, no silent rounding — cost if wrong: a staff member retypes an amount.
Ruling: the save request carries the whole set of lines for the item (`lines[] = {id?, name, amount}`); lines left out are removed; an id that is not this employee's line in this cutoff refuses the whole save (422) before anything is written — one request, one transaction, nothing half-saved — cost if wrong: none known.
Ruling: the modal is filled from the master lines (not the run's snapshot) so it always shows what a save changes; the JSON reply now returns `adjustments`, `final_pay` and `lines` — only this page's modal uses the endpoint — cost if wrong: another caller of the endpoint would need the new shape.
Ruling: `payroll_item_id` is checked as an integer and then looked up inside the run (404 otherwise) instead of `exists:payroll_items,id` — the scoped lookup was already the real check — cost if wrong: none.
Ruling: name suggestions are the 200 most used names across all employees and cutoffs (one company), offered through a `<datalist>` — cost if wrong: a longer list later.
Ruling: the amount field is a text field with `inputmode="decimal"`, not `type="number"` — phone number keypads often have no minus sign — cost if wrong: none.
Ruling: payslip section totals include the lines (Total Additions = OT + earnings + positive lines; Total Deductions = benefit deductions + negative lines) so the printed arithmetic ends at NET PAY — cost if wrong: none.
Ruling: down() leaves an untouched migrated line exactly as it was; a group with several lines (or a renamed line) becomes one row with the sum and the note "name: amount; …" (the item note likewise, except an item whose single line still carries its old note) — the old code then pays the same — cost if wrong: names readable only in the note after a rollback.

## Deferred minors
- Old zero-amount, note-only rows (name null) cannot be cleared from the modal, and their note keeps reaching the item note and the CSV Notes column. Accepted: it is how those notes show today, nothing changes pay, and clearing them would delete data the spec says to keep.
- When net pay is clamped at 0 (deductions larger than pay), the payslip shows NET PAY ₱0.00 below sections that add up to a negative number. Accepted: unchanged behaviour from before this spec (`max(0, …)`), out of scope.
- down() on an item with several lines rewrites its note to the list of names and amounts, so a legacy note kept on one of those lines is not in the item note after a rollback. Accepted: rollback only; the master row and the audit log keep it.

## Tests
`tests/Feature/Adjustments/`: `ItemizedAdjustmentsTest` (S-010.1, .2, .3, .3b, .4, .6, .7, .8) and `AdjustmentMigrationTest` (S-010.5, .5b, .5c), on the slice-002 fixtures through `AdjustmentsTestCase`. They cover the save endpoint (add, edit, remove, every refused input, FINAL lock, permission), the compute service, Recompute and delete-and-recreate, the run page, modal, payslip, print and CSV, the audit log, and the migration up/up/down/up on production-shaped data including a FINAL run and 2,500 rows. Run: `php vendor/bin/phpunit --testdox tests/Feature/Adjustments`. Latest: `OK (11 tests, 339 assertions)`; full suite `OK (330 tests, 3267 assertions)`.
A skeptic review of the money paths found one blocker (the migration's offset paging skipped rows past 1,000, which would have zeroed those adjustments on the next Recompute) and some minors. Fixed: paging by id; a digit bound on amounts (an 18-digit amount overflowed into ₱40.96); invisible characters refused in names; strict, unique CSV columns; the sqlite-only schema switch turned back off. The rest are under Deferred minors.

`php artisan test` warnings: `php artisan test` reports `Tests: 2 warnings, 328 passed (3267 assertions)`; `php vendor/bin/phpunit` reports `OK (330 tests, 3267 assertions)` with no warning. The two are S-010.5 and S-010.5b, and the warning is `file_get_contents(<worktree>\.env): Failed to open stream: No such file or directory` at `vendor\vlucas\phpdotenv\src\Store\File\Reader.php:73`. That line reads `.env` with an `@`-suppressed `file_get_contents`, and the worktree has no `.env` (it is not in git). No assertion fails. The warning should not appear where a `.env` exists. Why the Collision runner shows it for only these two tests was not pinned down within two attempts.

## Process suggestions
- A payroll migration that rewrites rows should always be tested past one chunk (1,000 rows): the offset-paging bug passed every small test and was found only by the review.

## Proposed tasks
- Owner check S-010.8 on a real phone (390 px, site styles) — normal.

010: ready for review on 66a7bd1, not released; see the 2026-11-30 update
