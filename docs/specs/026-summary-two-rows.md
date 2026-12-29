# 026: Check with Excel adds the SUMMARY rows of one person before it judges them

## Why
A person with two payslip tabs (a rate that changed in the cutoff) has two rows in SUMMARY, one amount for each tab, and the TOTAL is right. "Check with Excel" judged each row on its own, so it said twice that "The SUMMARY tab has only one of them", which is not true.

## What
All SUMMARY rows of one person are added together first, then compared once with the payslip tabs of that person.

## Cases
| Case | Type | Given / When / Then |
|---|---|---|
| S-026.1 | happy | the rows add up to the tabs together: only the note that the tabs were added together, once |
| S-026.2 | negative | only one of the tabs' amounts is there: "The SUMMARY tab has only one of them.", once |
| S-026.3 | negative | the rows add up to something else: "SUMMARY says ..., the tabs together say ...", once |
| S-026.4 | edge | a second row of the person with a zero or an empty amount counts as nothing: when the tab it belongs to is also zero, there is no warning |
| S-026.5 | negative | a person with one payslip tab listed twice with the full amount: reported |

## Out of scope
The TOTAL checks and the comparison with the site stay as they are. Deploying.
