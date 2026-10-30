# Result: spec 010 itemized adjustments

**Status:** done
**Date:** 2026-10-31
**Branch / PR:** feat/010-itemized-adjustments (worktree `.claude/worktrees/adjust-010`), from main 89b9676; not pushed, no PR
**Preview or run link:** n/a (no deploy); rendered pages in `docs/specs/010-evidence/`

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

## Merge danger
Two-way door with care. Blast radius: every payroll net (compute, save, recompute) and the payroll CSV columns. Reverting: run `php artisan migrate:rollback --step=1` while this code is still deployed (down() folds the lines back into one row per employee and cutoff with their sum, restores the unique key and drops `name` and `adjustment_lines`), then deploy the previous commit. Reverting the code without the rollback breaks saving (the old code's upsert meets several rows per key). Merge with spec 009: the only `PayrollService.php` change is the adjustment lookup and one key in the `PayrollItem::create` array (lines ~680–720); nothing else in that file was touched.

## Deploy notes
1. Back up the payroll tables first (all four, same moment):
   `mysqldump --single-transaction <db> payroll_adjustments payroll_items payroll_runs audit_logs > payroll-before-010.sql`
2. Optional size check: `SELECT COUNT(*) FROM payroll_adjustments WHERE amount<>0;` and `SELECT COUNT(*) FROM payroll_items WHERE adjustments<>0;` (the migration pages by id, so any size is fine).
3. `php artisan migrate --force` runs `2026_10_31_000001_itemize_payroll_adjustments`: adds `payroll_adjustments.name`, adds the plain index before dropping `unique_emp_cutoff_adj` (the employee foreign key keeps an index at every step), adds `payroll_items.adjustment_lines`, names the rows and writes the snapshots. No amount or note is changed.
4. Check: `SELECT COUNT(*) FROM payroll_adjustments WHERE name IS NULL AND amount<>0;` = 0 and `SELECT COUNT(*) FROM payroll_items WHERE adjustment_lines IS NULL AND adjustments<>0;` = 0; spot-check one run's net total before and after (identical).
5. `php artisan view:clear` (changed Blade views). No queue workers or caches depend on this.
6. The migration has run only on sqlite in tests; its MySQL path (index order, `information_schema.statistics` lookup) was reviewed but not executed. Running it once on a copy of the production database before the real one is advised.

## Tests
`tests/Feature/Adjustments/`: `ItemizedAdjustmentsTest` (S-010.1, .2, .3, .3b, .4, .6, .7, .8) and `AdjustmentMigrationTest` (S-010.5, .5b, .5c), on the slice-002 fixtures through `AdjustmentsTestCase`. They cover the save endpoint (add, edit, remove, every refused input, FINAL lock, permission), the compute service, Recompute and delete-and-recreate, the run page, modal, payslip, print and CSV, the audit log, and the migration up/up/down/up on production-shaped data including a FINAL run and 2,500 rows. Run: `php vendor/bin/phpunit --testdox tests/Feature/Adjustments`. Latest: `OK (11 tests, 339 assertions)`; full suite `OK (330 tests, 3267 assertions)`.
A skeptic review of the money paths found one blocker (the migration's offset paging skipped rows past 1,000, which would have zeroed those adjustments on the next Recompute) and some minors. Fixed: paging by id; a digit bound on amounts (an 18-digit amount overflowed into ₱40.96); invisible characters refused in names; strict, unique CSV columns; the sqlite-only schema switch turned back off. The rest are under Deferred minors.

MySQL check (follow-up request): not run. The local MySQL 8.0 service is on this machine, but the project's only local database connection is its `.env` (absent in this worktree; the main checkout's `.env` is off limits to this work), `phpunit.xml` configures sqlite in memory only, and `config/database.php` falls back to the placeholder user `forge` with no password. With no configured MySQL credentials available, no throwaway database was created, no password was tried, and the spec-010 tests were not run against MySQL. See Open questions.

`php artisan test` warnings: `php artisan test` reports `Tests: 2 warnings, 328 passed (3267 assertions)`; `php vendor/bin/phpunit` reports `OK (330 tests, 3267 assertions)` with no warning. The two are S-010.5 and S-010.5b, and the warning is `file_get_contents(<worktree>\.env): Failed to open stream: No such file or directory` at `vendor\vlucas\phpdotenv\src\Store\File\Reader.php:73`. That line reads `.env` with an `@`-suppressed `file_get_contents`, and the worktree has no `.env` (it is not in git). No assertion fails. The warning should not appear where a `.env` exists. Why the Collision runner shows it for only these two tests was not pinned down within two attempts.

## Open questions
- The MySQL check of the 010 migration needs local MySQL credentials for a throwaway database (e.g. `likhahr_010_check`). Who can provide them, either as a phpunit/MySQL config this work may read or as a run by someone who has the local `.env`? Until then, the advice to run the migration once on a copy of production MySQL (Deploy notes step 6) stands.

## Process suggestions
- A payroll migration that rewrites rows should always be tested past one chunk (1,000 rows): the offset-paging bug passed every small test and was found only by the review.

## Proposed tasks
- Run the 010 migration once on a copy of the production MySQL database before release — the tests run on sqlite only — high.
- Owner check S-010.8 on a real phone (390 px, site styles) — normal.

010: done — itemized named adjustment lines per employee per run, with migration, audit, payslip/CSV layout and 330 passing tests; nothing deployed
