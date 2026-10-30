# Plan: spec 010, payroll adjustments as itemized lines

## Shape (no new table)
- `payroll_adjustments` already holds the master adjustment per (employee, cutoff) and is audited
  through the `Auditable` trait. Each row becomes one line: add `name` (string 60, nullable), and
  replace the unique (employee, cutoff_start, cutoff_end) index with a plain index. A row with a
  `name` is a line; a legacy zero-amount, note-only row keeps `name` null and is not a line.
- `payroll_items` gets one JSON column, `adjustment_lines`: the per-run snapshot of the lines
  (`[{name, amount, note?}]`), written wherever `adjustments` is written today (compute, recompute,
  save). `payroll_items.adjustments` stays and always equals the sum of the snapshot, so every
  existing total, the PDF column and Finalize keep working unchanged.

## Migration (idempotent)
- up(): add the column/index only when missing; name every non-zero row with a null name from its
  note (whitespace collapsed, first 60 characters) or "Adjustment"; amounts and notes untouched.
  Backfill `payroll_items.adjustment_lines` for items with a non-zero adjustment and no snapshot.
- down(): per (employee, cutoff), collapse the lines back into one row (amount = sum; notes
  rebuilt from the names only when they no longer match the original note), restore the unique
  index, drop `name` and `adjustment_lines`. An untouched migrated row comes back byte-identical.
- MySQL: the new plain index is created before the unique index is dropped, because the employee
  foreign key needs an index that starts with employee_id.

## Code
- `PayrollAdjustment`: `rowsFor()`, `snapshot()` (lines in id order, amounts summed in centavos),
  `notesFor()`, `derivedName()`.
- `PayrollService::computeForEmployee`: only the adjustment lookup changes (sum of lines; snapshot
  column added to the create array).
- `PayrollController::saveAdjustment`: takes `lines[] = {id?, name, amount}` for one item; diffs
  against the master rows of that employee and cutoff (create / update / delete through Eloquent,
  so each change is audited with who, when, old and new); refuses ids of other employees or
  cutoffs; refreshes the item snapshot and net; FINAL stays 403.
- Validation server-side: name required, trimmed, max 60, no control characters; amount numeric,
  at most 2 decimals, non-zero, |amount| <= 1,000,000; at most 50 lines.
- `show`: master lines per employee for the modal, name suggestions (distinct names used before).
- Modal: lines editor built with DOM APIs (no innerHTML with names), datalist suggestions, live sum,
  per-line errors, `modal-fullscreen-sm-down` and wrapping rows for phone width.
- Payslip: positive lines under Additions, negative under Deductions, each named; no single
  "Manual Adjustment" row; totals include them so the shown arithmetic equals NET PAY.
- CSV: one column per distinct line name in the run (sorted), placed before the Adjustments total;
  every text cell guarded against formula injection (=, +, -, @, tab, CR prefixed with a quote).
- Print (run summary PDF): keeps the Adjust. total column per employee.

## Tests first (tests/Feature/Adjustments/)
One test per story case S-010.1 to S-010.8, on the slice-002 fixtures; see them fail, then build.
Migration test: down() to the old shape, seed legacy rows and runs, record nets, up(), recompute,
compare; up() twice; down() restores the single values.
