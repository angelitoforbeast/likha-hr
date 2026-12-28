# 023: HR uploads the payroll Excel and is told if it tallies with the site

## Why
HR makes the payroll in Excel and the site computes it too. Today someone compares the two by eye. The owner wants HR to upload the Excel and be told whether it is the same as the site's payroll, who is not the same and on which line, and what must be checked. HR must also be able to create the payroll run it checks against, but may not see the pay the site computed yet.

## What
1. **Check with Excel**: a button on each run of the payroll list and on the run page. One .xlsx is uploaded; the answer is on the page.
2. The first line answers: "Everything is the same" or "3 people are not the same".
3. Each person who differs has the lines behind it, a plain reason where the site knows one, and a link to where it is fixed.
4. A **Needs checking** list. People who are the same are folded away.
5. **HR may create a run and check it**, and sees no pay amount of the site.

## Decisions
| # | Decision |
|---|---|
| 1 | The Excel is compared with the **stored items of the run**, what the payslips show. For a draft it also says when the site has newer data than the run. |
| 2 | Values are found by their labels, inside the EARNINGS and DEDUCTIONS halves of a payslip tab, not by fixed cells. A payslip tab has exactly one "Name:" label. A tab with several (the old template "Payslip") is not read, and the page says so. |
| 3 | A person with two payslip tabs (a rate that changed in the cutoff) is one person: the tabs are added together. When the SUMMARY takes only one of them, that is said. |
| 4 | Names: an exact match, or all the site's names found in the Excel name with the last name and a first name among them (the site has no middle names). Anything less certain is asked, never guessed. |
| 5 | Compared to the centavo. Under 1 peso, with every line under 1 peso, is "rounding": listed apart, never hidden. |
| 6 | Days, absences and late/undertime are one group: when they differ but add up to the same pesos (two half days are one absence in the Excel, 480 minutes on the site) it is not a difference. |
| 7 | The site's manual adjustments are compared with the line their name speaks of (transportation, rent, PhilHealth, OT, half day). |
| 8 | Nothing is saved: no table, no file, no session. What was read from the Excel goes back to the page encrypted, tied to the user, and is good for 12 hours: so HR can answer "who is this?" and press **Check again** after fixing something without uploading again. |
| 9 | A cutoff that is not the run's is said before anything is compared, with a button to the run that has it. "Check with this run anyway" remains, for a cutoff mistyped in the Excel. |
| 10 | Two permissions beside the existing ones, on the Feature Permissions page: `payroll_create` and `payroll_excel_check`. On for Admin and HR Staff. The CEO can always do both. Six rows in the existing table, added by a migration; no new table or column. |
| 11 | The site's amounts are shown only to who may open the payroll itself (`nav_payroll`: the CEO accounts today). |
| 12 | Names of manual adjustments are typed by hand and can hold an amount, so they are shown only with the amounts. |
| 13 | When a draft for the cutoff exists, creating asks first and offers the check of that draft. "Create another one anyway" stays, for everyone. |

## Threat model
| Who | Tries | Answer |
|---|---|---|
| HR without `nav_payroll` | opens the run page, a payslip, CSV, print, or posts adjustment, recompute, finalize, delete | 403, no amount in the answer |
| HR | reads the site's pay in the page source of the list, the create answer or the check | no amount of the site is given to the view |
| HR | uploads made-up Excels until a person is "the same" | possible, said in the result: no higher/lower is shown, and HR already sees each rate and deduction on the employee page |
| Anyone | a zip bomb, external entities, a huge sheet, another file named .xlsx | limits on file, parts, unpacked size, tabs, rows and cells; a DOCTYPE is refused; no network; plain message |
| Anyone | formulas or macros in the file | never run: only the values saved in the file are read |
| Anyone | changes the encrypted text, or uses another user's | refused: "upload again" |
| Excel text (names, remarks) | HTML in a name | shown as text |

## Stories
### S-023.1 Upload and cutoff (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | the button is on the list and the run page; the form takes one .xlsx |
| .2 | negative | the file's cutoff is not the run's: both are named, nothing is compared, the run with that cutoff is one click away |
| .3 | edge | check anyway |
| .4 | negative | not an Excel, old .xls, password-protected, damaged, too big, no payslips, numbers not saved: each has its own plain message |
| .5 | negative | DOCTYPE, too much unpacked, too many rows: refused |
| .6 | edge | rows and columns moved, another order of labels: the same values are read |

### S-023.2 The answer (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | all the same: "Everything is the same", both totals, people folded away |
| .2 | happy | one person differs: name, both nets, the difference, the lines, the reason and the link |
| .3 | edge | two half days as one absence in the Excel, 480 minutes on the site: the same |
| .4 | edge | a difference under 1 peso is listed as rounding |
| .5 | happy | reasons: pending OT, allowance missing on the site, a day without attendance, a pending request on the day, no employment status on a holiday, a deduction only on one side, another rate |
| .6 | edge | two payslip tabs of one person are added together |
| .7 | edge | attendance changed after the run was computed: it says so and what a recompute gives |

### S-023.3 Needs checking (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | only in the Excel, only on the site |
| .2 | happy | a name that fits no one or two people: HR picks once, the answer changes, nothing is uploaded or saved |
| .3 | edge | paid while inactive |
| .4 | edge | sums that don't add up: a TOTAL that leaves someone out, a SUMMARY amount that isn't the payslip's net, hours paid 0.00 |
| .5 | happy | pending approvals inside the cutoff |
| .6 | edge | the same net pay with different lines is listed, not hidden |

### S-023.4 Nothing changes (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | negative | the whole database is the same before and after a check, a pick and a check again; only reads were run; no file is left |
| .2 | negative | the encrypted text changed, of another user, or older than 12 hours: upload again |

### S-023.5 HR creates and checks without seeing pay (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | HR and Admin see Payroll in the menu, the list, Create, and Check with Excel; a created run is the same draft as the CEO's |
| .2 | negative | every other payroll address is 403 for them and carries no amount |
| .3 | negative | the list, the create answer and the check hold no amount of the site, whatever differs; adjustment names are not shown |
| .4 | happy | HR's check: who, which line, the days and minutes, what to check, and the amounts of the Excel |
| .5 | edge | each permission alone gives only its own part; none gives 403 |
| .6 | edge | a draft of the same cutoff exists: asked first, with a link to check it |
| .7 | edge | the migration adds the six rows once and its way back removes them; a CEO's own setting is not overwritten |

## Done when
A test for each case, first red, then green; the full suite adds no failure; the four real files are compared with live data, read-only, counts only; looked at at 1366 and 390 px with invented people.

## Out of scope
Changing payroll, employees or approvals from this page; remembering a name match; reading other Excel layouts; making the Excel from the site; deploying.
