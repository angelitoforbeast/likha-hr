# 022: HR is told who has no employment status, and fixes it in one place

## Why
On 2026-12-29 the live site has 52 employees marked active; 33 of them have no `employee_status_history` row that covers today. Nothing tells HR. Only one of the 33 has attendance in December 2026: most last came in during 2025, three never. So the right fix is often "does not work here", not "give a status". None of the 33 was ever in a payroll; 31 have no Actual Name, and several are second entries of someone who has a proper record. The owner wants HR to know there is a problem, and a click to lead straight to where it is fixed.

## What
1. A red count in the left menu, and a short notice with "Fix now" at the top of the Dashboard and the Employees list. Only for people who can fix it. Both disappear at 0.
2. One screen, `/employees/missing-status`, with exactly those employees. In each row: name (Actual Name and the biometric name and ID), department, last attendance, whether the person was ever in payroll (yes or no only), and both fixes: a status with its first day, or "Does not work here" with the last day. Several can be ticked and saved as "does not work here", each with its own last day.
3. Nothing changes on its own. No pay is shown. No new table, no migration.

## Decisions
| # | Decision |
|---|---|
| 1 | "Missing" means: marked active (the `status` column, as payroll and the lists use it) and no status row covers today. Same meaning as spec 019: no rows, a gap, a row that ended yesterday, or a row that starts later. |
| 2 | Who sees it: may open Employees, and may edit **Employment Status** or **Basic Information**: the two permissions the employee page uses for these two sections. Each person gets only the part they may save, and the server checks it. |
| 3 | A status is saved as the employee page saves it: the same row, the same audit log. "Since" must be today or earlier, or the employee would still be without a status today. |
| 4 | "Does not work here" adds an inactive row to `employee_active_statuses` from the day after the last day and syncs the `status` column: the employee page's own path. The last day is written in the remarks. |
| 5 | An active row that starts after the last day (a record made later than the person left) would win over the new row. The inactive row then starts the day after that row starts, so the person does become inactive. No existing row is changed or removed. |
| 6 | The last day is needed, except for a person who never came in: then empty means "inactive from today". It cannot be before the first attendance, today, or later. |
| 7 | People who did not come in for 30 days or more, or never did and were added 30 days ago or more, are listed under their own heading. |
| 8 | Undo removes the row that was just added, through the employee page's own "remove". |
| 9 | One action, "Does not work here", fits someone who left, a second entry, and someone who was never an employee. |
| 10 | Payroll leaves out inactive people when a draft is computed. That stays. A row whose last days may still have to be paid says so. |

## Threat model
| Who | Tries | Answer |
|---|---|---|
| User without the permissions | opens the screen or posts to it | 403; no count, no notice |
| User with one of the two permissions | posts the other fix | 403, nothing saved |
| Two people | save the same row | the second is told it was already fixed; the employee's row is locked while saving |
| Anyone | sends another employee's number, an inactive one, a wrong date | refused with a plain message, nothing saved |

## Stories
### S-022.1 HR knows (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | missing employees → the count in the menu on every page, the notice with "Fix now" on the Dashboard and the Employees list |
| .2 | negative | no permission to fix → no count, no notice; may not open Employees → none either |
| .3 | edge | no rows, ended yesterday, starts tomorrow → counted; covers today, ends today, starts today → not; inactive → not |
| .4 | edge | none missing → no menu entry, no notice; the screen says all is well |
| .5 | edge | the same number of queries whatever the number of employees |
| .6 | edge | set inactive with the Deactivate button of the Employees list (which changes only the `status` column) → not counted |

### S-022.2 Giving a status (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | saved → the same row and audit entry as the employee page; the row is gone and the count drops |
| .2 | negative | no status, no date, a wrong date, a date after today → a message in the row, nothing saved |
| .3 | negative | already fixed by someone else → told so, no second row |
| .4 | happy | Undo → the row is removed, the employee is back in the list |

### S-022.3 Does not work here (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | the last day is filled in with the last attendance; saved → inactive from the day after, audit entry, the row is gone |
| .2 | edge | the record says active from a later day → still becomes inactive, no row changed |
| .3 | negative | no last day; before the first attendance; today or later → a message, nothing saved |
| .4 | edge | never came in, no last day → inactive from today |
| .5 | negative | someone else saved it first → told so, no second row |
| .6 | happy | several, each with its own day; a wrong one stays with its message, the others are saved |
| .7 | happy | Undo → active again |

### S-022.4 The screen (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | exactly the missing employees, in two groups, with names, department, last attendance or "Never", and "Never in payroll"; no pay |
| .2 | negative | without the permissions → 403 on the page and on both saves; with one of them → only that part |
| .3 | edge | the last attendance is the work date, also after a shift past midnight; a day without times does not count; punches without a day do |
| .4 | edge | 390 and 1366 px without sideways scroll |

### S-022.5 Pay (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | negative | a stored draft item does not change by either fix; a recompute afterwards gives the same as after the employee page's own save |
| .2 | happy | a row with attendance in a draft, or after the last final payroll, warns before "Does not work here" |

## Done when
A test for each case, first red, then green; the full suite adds no failure; looked at in a browser at 1366 and 390 px with invented names.

## Out of scope
Changing the Deactivate button or what payroll does with inactive people, checks on the employee page itself, filling in the live data, deploying.
