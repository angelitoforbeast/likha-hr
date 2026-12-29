# 025: HR adds lines to a payroll without seeing the pay

## Why
Double pay, rent, transportation and other additions and deductions are typed by hand into a payroll run. Only the CEO accounts can do that today, because it is done on the run page, which shows everyone's pay. HR knows these amounts and should enter them. The owner does not want HR to see the payroll yet.

## What
1. **Additions and deductions**: a button on each draft run of the payroll list, for whoever has the new permission. It opens a page with the people of the run (name and department) and, for each, the lines HR entered, with Add, change and remove.
2. No pay of the site is on that page or in any answer of it: no rate, basic, gross, net, total of the payroll, or the CEO's lines.
3. The run page of the CEO shows, for every line, who added it.

## Decisions
| # | Decision |
|---|---|
| 1 | One new permission on the Feature Permissions page: `payroll_adjustments`, "Payroll: add additions and deductions (does not show pay)". On for ceo, admin and hr_staff, added by a migration the way 2026_12_29_000001 does it: a setting that exists is not overwritten, and the way back removes the rows. `nav_payroll` is not changed: it stays CEO only. |
| 2 | One new nullable column `payroll_adjustments.created_by` (user id). No new table. Old lines and lines without it count as the CEO's. The code works before the migration has run (the page then says payroll is being updated); the CEO's page keeps working. |
| 3 | HR sees and changes only lines entered by a user who may not open the payroll itself (Admin and HR Staff share theirs). For a person who also has other lines, the page says "The CEO added 1 line" with no name and no amount, so HR asks before adding it twice. |
| 4 | Saving from the HR page never changes or removes a line of the CEO, whatever the request holds. The CEO can change and remove every line; `created_by` stays the first author. |
| 5 | A saved line reaches the draft at once, exactly as a save by the CEO does (same rules for names, amounts and number of lines counting all lines of the person, the same lock, the same snapshot and net pay, the same audit log). Share that code; do not write it twice. |
| 6 | HR types a positive amount and picks "Add" or "Deduct", so a sign is not forgotten. Stored signed, as today. |
| 7 | A finalized run cannot be changed; its button is not shown to HR. Finalize, recompute, delete, the run page, payslips, CSV and print stay closed to HR. |
| 8 | Names used before are offered while typing only from lines HR entered, because a name typed by the CEO can hold an amount. |
| 9 | After saving, the page offers "Check with Excel" to whoever may use it. |

## Threat model
| Who | Tries | Answer |
|---|---|---|
| HR without `nav_payroll` | opens the run page, payslip, CSV, print, or posts to the CEO's adjustment address, recompute, finalize, delete | 403, no amount in the answer, as today |
| HR | reads pay in the page source, the JSON answer, the headers, the flash messages, a validation error or the log of the new page | nothing of the site's pay and nothing of the CEO's lines is given to the view or the answer |
| HR | sends the id of a CEO line, of another person or of another cutoff | refused, nothing changed, and the answer does not say whose it is |
| HR | sends a person who is not in the run | refused |
| HR | saves while the CEO finalizes or recomputes | the lock of today: either saved before, or refused |
| HR | adds money to their own pay | possible, and visible: the CEO's run page shows who added each line, the audit log keeps it, and only the CEO finalizes |
| Line name | HTML | shown as text |

## Stories
### S-025.1 HR adds a line (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | HR opens the page from the list, adds "Double pay" Add 718.00 and "House rent" Deduct 1000.00 to one person: both are saved signed, the draft's snapshot and net pay match what the same save by the CEO gives |
| .2 | happy | HR changes and removes a line HR entered |
| .3 | happy | the lines survive a recompute and a new run of the same cutoff |
| .4 | negative | no name, 0, a negative amount, 3 decimals, too large, too many lines: a plain message, nothing saved, what was typed stays |
| .5 | edge | a person without an employment status for the cutoff: the line is kept and the page says it is held, without an amount of the site |
| .6 | edge | two HR users: each sees the other's lines |
| .7 | edge | the page was open while someone else changed the same person's lines: no line entered meanwhile is lost silently |

### S-025.2 HR sees no pay (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | negative | page, answers, errors, headers and log hold no amount of the site and no name or amount of a CEO line |
| .2 | negative | every other payroll address stays 403 for HR |
| .3 | happy | a person with CEO lines: only how many is said |
| .4 | negative | a CEO line id, another person's line, another cutoff, a person outside the run: refused, nothing changed |

### S-025.3 The CEO sees who added what (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | the run page shows the author of each line; an old line has none |
| .2 | happy | the CEO changes and removes a line HR entered; the author stays on a changed line |
| .3 | edge | payslip, print and CSV are as before (no author on them) |

### S-025.4 Permission and release (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | edge | the permission off: no button, 403; on alone, without create or check: the list and this page only |
| .2 | edge | the migration adds its rows once, keeps an existing setting, and its way back removes rows and column |
| .3 | edge | the code before the migration: HR's page says it is being updated, the CEO's page works as today |
| .4 | negative | a finalized run: refused, no button for HR |

## Done when
A test for each case, first red, then green; the test that lists every payroll address without pay covers the new ones; the full suite adds no failure beside the known date-bound one; the page is looked at at 1366 and 390 px with invented people, pictures kept outside the repository.

## Out of scope
An approval step for these lines, the same line for many people at once, showing HR any pay, changing how pay is computed, deploying.
