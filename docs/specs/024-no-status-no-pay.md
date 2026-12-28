# 024: Without an employment status there is no pay

## Goal
An employee without an employment status gets no pay until HR sets the status. This is wider than spec 019, which took away only the holiday pay; 019's rule (a date without a status is not holiday-eligible) stays inside it. Nobody may lose pay in silence: the run page says who is not paid and leads to the place where it is fixed, and a recompute afterwards pays everything.

## Decisions already made (the owner)
| # | Decision |
|---|---|
| 1 | A cutoff in which no status covers any day: no pay at all. |
| 2 | A day inside the cutoff that no status covers: that day is not paid. |
| 3 | HR sets the status, the draft is recomputed, and the pay is as usual: attendance, overtime and adjustments are never touched. |
| 4 | Finalize asks once more and repeats the count. A final run never changes. |
| 5 | It goes live when nobody in the current cutoff loses pay by it (see Release). |
| 6 | A recompute of an old draft may not lower a pay by accident: it first shows who loses pay for days without a status, and asks. |

## Choices made here (the smallest correct treatment)
| Item | A day without a status | No day of the cutoff has a status |
|---|---|---|
| Work, overtime, SIL, holiday, rest day | Not paid and not counted: not required, not absent, no late or undertime. The row says "No status", shows the punches, and has a warning. | The same, for every day |
| Benefit per day worked (rice) | Only for the paid days | None |
| Fixed benefit per cutoff | In full, as today for someone who starts inside the cutoff. No new pro-rating rule. | None |
| Fixed deduction (SSS, PhilHealth, Pag-ibig, others) | In full, as today for someone who worked only part of the cutoff | **None**: nothing is taken for a period without pay |
| Manual adjustments | As today | **Held**: kept as saved, not in this pay, and added by the recompute after the status is set. A warning says so. An adjustment saved meanwhile is held too. |
| SIL balance | The application stays as it is; the day is paid after the status is set | The same |

- Net pay is not below 0, as today.
- **Before the start date** (spec 017): a day nobody worked stays "Before start" without a new warning, or every new hire would be listed. A day worked, or with approved overtime, before the start date is paid only when a status covers it. This changes 017 for that case.
- An employee without a rate has no payroll item, as today, so this list does not name them. The Missing Status screen does.
- The staff schedule feed stays as 019 left it.

## Screens
1. **Run page, draft, on top:** "N employees have no employment status, so they are not paid in this payroll." When some of them are paid for other days: "N employees have no employment status on some days of this payroll, so those days are not paid." Each with the dates (or "whole cutoff") and **Fix now**: the Missing Status screen when the person has no status today and the user may open it, else the Employment Status card of the employee page.
2. **When the stored pay and the statuses do not agree** (a status changed after the compute, or a draft from before this spec), the page says "The pay of N employees does not match their employment status yet. When the status is right, recompute this payroll." Without it, a person would leave the first list and be finalized without pay.
3. **Finalize** repeats both sentences in its confirmation. It does not block.
4. **Payslip, print, CSV:** the warnings, like those of 017.
5. **Recompute of an old draft:** the first press changes nothing when somebody would lose pay for days without a status. The page shows each name, the days, the pay now and the pay after, with "Keep it as it is" and "Recompute anyway". "Old" is a cutoff that ended more than one cutoff (its own number of days) ago: Nov 26 to Dec 10 from Dec 26 on. The yes counts for exactly the list shown; if the list changed meanwhile, it asks again. Somebody is on it when the stored pay has an amount on such a day, or when the net pay becomes lower.
6. **Missing Status screen:** when "Since" is later than a day the person came in, in a cutoff that is not final, the row says "Came in on N days before this date, from Dec 22, 2026. Those days will not be paid." The message after the save says it too.

## Threat model
| Who | Tries | Answer |
|---|---|---|
| Someone who may see payroll only | uses Fix now | gets the employee page's own access rules; no new right |
| Anyone | saves an adjustment on an unpaid item, to pay it anyway | kept, but not in the pay of the item |
| The CEO | sends the recompute of an old draft without, or with an old, confirmation | nothing is changed, the present list is shown; checked on the server |
| Anyone | recomputes or finalizes at the same moment as a status change | the run's lock is as before; the page says when the stored pay is old |

## Stories
| Case | Type | Given / When / Then |
|---|---|---|
| S-024.1.1 | happy | No status row; worked days, overtime, a holiday, SIL, benefits and deductions → every amount 0, every day "No status" with the warning and its punches, not absent |
| S-024.1.2 | happy | Then a status from before the cutoff, and a recompute → the same item as a twin who always had it, adjustments included |
| S-024.1.3 | edge | Adjustments on an unpaid item: held with a warning; one saved meanwhile is held too; the master lines stay |
| S-024.2.1 | happy | A gap in the middle, a late start and an ended status → only the covered days are paid; the others warn |
| S-024.2.2 | edge | Fixed benefit and fixed deduction with some paid days: in full |
| S-024.2.3 | edge | A regular holiday, SIL and a rest day inside a gap: not paid, not counted |
| S-024.2.4 | edge | Several rates in the cutoff: the paid days at their own rates |
| S-024.2.5 | edge | Before the start date: not worked → as before, no new warning; worked without a status → not paid, listed |
| S-024.2.6 | negative | A status on every day → pay exactly as before, no warning |
| S-024.3.1 | happy | Run page: whole cutoff, some days, one or several, the dates and the link |
| S-024.3.2 | happy | A status set after the compute → the page asks for a recompute; after it, nothing is shown |
| S-024.3.3 | happy | Finalize repeats the count and still goes through; a final run shows nothing and never changes |
| S-024.3.4 | regression | `payroll:compare` shows the new day type and writes nothing |
| S-024.4.1 | happy | The screen gives each row the unpaid days the person came in, without days in a final cutoff or under an earlier status |
| S-024.4.2 | happy | Saving a later "Since" says how many days will not be paid; an early one says nothing |
| S-024.5.1 | happy | Recompute of an old draft with a loss: nothing changes; the name, days and both amounts are shown |
| S-024.5.2 | negative | Confirmed: recomputed. A wrong confirmation, or one for another list: asked again |
| S-024.5.3 | edge | Not asked: ended one cutoff ago or less, nobody loses, or the days were not paid before. Asked from the first day after |
| S-024.5.4 | edge | A loss hidden by a higher net pay, and an item without day rows, are shown too |

## Release
The owner approved it on 2026-12-29 for when it passes and nobody in the current cutoff loses pay by it. The live count is taken again right before the release. The active employees without a status (command in 019's result) are not in any payroll now; they get no pay until HR sets the status.

No migration, setting, or package. Nothing is recomputed by the release.

## Done when
- Every case has a test that failed before and passes now; the full suite has no new failure.
- Tests of 017 and 019 changed only where this rule changes the pay, each named in the result.
- Looked at in a browser at 1366 and 390 px: the run page, a payslip, the Missing Status screen.
