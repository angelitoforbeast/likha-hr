# Spec 010: payroll adjustments as itemized lines

## Why
Today a payroll run's "Edit Adjustments" holds ONE signed number and one note per employee per cutoff (e.g. transport allowance entered as 240). The owner wants several named lines: "pwedeng per item yun, ex: -1000 house rent, +500 bonus etc".

## Parallel work (read first)
Spec 009 (overnight time-out; branch feat/009-overnight-timeout, worktree overnight-009) is being built at the same time from the same base and may touch app/Services/PayrollService.php and the compute service. Keep your PayrollService changes confined to the adjustments part (where the single adjustment is read and added to net) and avoid reformatting other code, so the two branches merge cleanly. Never touch the 009 worktree.

## Stories (S-010)
P1:
- .1 In the payroll run's Edit Adjustments modal, staff with payroll access add, edit and remove lines per employee: a name (free text, required, max 60, with suggestions from names used before in the company) and a signed amount (₱, 2 decimals, non-zero). The modal shows the lines and their sum.
- .2 Net pay = today's net computation with the sum of the lines in place of the single adjustment; totals on the run page, the payslip, print and CSV equal it to the centavo.
- .3 Payslip/print: positive lines listed under Earnings, negative lines under Deductions, each with its name and amount (no single "Adjustment" row anymore); CSV: one column per distinct line name in the run (or a clearly documented layout) plus the total.
- .4 Lines survive Recompute exactly as the single adjustment does today; a FINAL run's lines cannot be changed (same lock as today).
- .5 Existing data: each existing non-zero adjustment becomes one line named from its note (or "Adjustment" when the note is empty), amount unchanged — by an idempotent migration; down() restores the single values. A run's net before and after the migration is identical (test it on seeded runs).
- .6 Every add/edit/remove is recorded (who, when, old → new) in the existing audit/edit-log style.
- .7 Validation: no empty name, no zero amount, amount within a sane bound (e.g. |amount| ≤ ₱1,000,000), server-side.
P2: .8 phone width modal usable.

## Decisions (do not reopen)
| # | Decision | Why |
|---|---|---|
| 1 | Itemized named signed lines per employee per run. | Owner. |
| 2 | The old single adjustment becomes one line; nothing is lost. | Safe migration. |
| 3 | No change to how other earnings/deductions (benefits, rice, SSS…) are computed. | Narrow change. |

## Threat model and risk
Trusted: signed-in staff with payroll access. Untrusted: line names (escape everywhere, including CSV — guard against formula injection by prefixing `=`, `+`, `-`, `@` names with a quote) and amounts. Risk tier: high (pay). Run a skeptic reviewer on the money paths.

## Done when
P1 pass with tests (failing first); full suite no new failures vs 89b9676; evidence: rendered run page, modal and payslip HTML with seeded lines under docs/specs/010-evidence/; deploy notes (migration, backup of the payroll tables first); result with the final line.

## Out of scope
Recurring adjustments across cutoffs, approval of adjustments, Finalize changes, deploying.

## Budget
Medium job. At most 2 attempts at the same failing step, then stop and write what you tried and what you need into the result.
