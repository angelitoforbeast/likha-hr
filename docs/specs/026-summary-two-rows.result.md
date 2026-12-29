# 026 - Result

On top of spec 025, on the same branch. No migration.

## What shipped
`PayrollWorkbook` collects the SUMMARY rows of each person first and compares their sum once with the payslip tabs of that person. When more than one row was added, the message says how many: "SUMMARY says ₱5,640.00 (2 rows), the tabs together say ₱5,720.00."

## Evidence
1. **Tests first:** `ExcelCheck\SummaryRowsTest`, one test for each case, 5 of 5 red on the old code (`026-evidence/red-tests-before-code.txt`), green now. The older tests of the Excel check are unchanged and green.
2. **Full suite**, one run for 025 and 026: at c739242: 771 tests, 212,118 assertions, 1 failure, the known date-bound `ApprovalsPageTest::test_s_10_1_nav_count_and_list` (`025-evidence/full-suite-after.txt`).

## Rulings
1. "Only one of them" is said when one row with an amount is there and it is the amount of one tab. Two rows that by chance add up to the other tab are "something else".
2. **A person with one payslip tab listed twice was not reported before**, because each row was right on its own. Now it is.
3. A person in SUMMARY without a payslip tab is still said for each row, as before.

## Known limit, not changed
A group of SUMMARY in which nobody has an amount, with a TOTAL of 0.00, is compared with the group above it and gives a wrong "A TOTAL in SUMMARY says ₱0.00". That is in the TOTAL checks, which this spec leaves as they are.

## Release
With spec 025, or alone. Way back: the commit before.

## Not verified
The real Excel in which it was seen. The case was built with invented people: two tabs, two rows with the same name, a right TOTAL.
