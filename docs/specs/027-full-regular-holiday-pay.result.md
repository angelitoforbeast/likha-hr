# 027 - Result

On top of d8436f3. No migration, no new route or permission.

## What shipped
`PayrollService::workedRegularHolidayPay` is the one place that decides the holiday pay of a regular holiday with an attendance row: a whole day at the rate of that date. The payslip's holiday detail holds it and the earnings line adds the detail up. The payslip says "Holiday Pay", and the note under the table says which part follows the hours.

## Evidence
1. **Tests first:** `027-evidence/red-tests-before-code.txt`. 18 new tests in `tests/Feature/HolidayPay`, green now (937 assertions).
2. **Full suite:** 789 tests; the only one left red is the known date-bound `ApprovalsPageTest::test_s_10_1_nav_count_and_list` (`027-evidence/full-suite-after.txt` says how the parallel run was settled).

## Existing tests changed
| Test | Old | New |
|---|---|---|
| `HolidayOtPayTest` S-018.1.5 half day | 322.50 | 645.00 |
| `HolidayOtPayTest` S-018.1.5 rest day on a holiday | 0 | 645.00 |
| `DeductedMinutesTest` S-017.2.3 (420 of 480 minutes) | 385.00 | 440.00 |
| `CombinedPayTest` S-017.8.1 (c), 200 random employees a seed | compared with the pay before 018 | the same, with the whole holiday pay worked out on its own |

`HolidayOtTestCase` and `PayslipTestCase` got the helper for that. The frozen old copies of the service are untouched.

## Rulings
1. **Work on a rest day that is a regular holiday:** the work stays unpaid, and the holiday pay is now a whole day, as without attendance. It paid 0 before.
2. **A date with a half-day SIL** keeps its old pay (out of scope).
3. **A date before the start date** keeps its old pay.
4. **A special holiday in the payslip's holiday detail** keeps what it held: the pay for the work, not the 30% premium. So "Total Holiday Pay" under that table is higher than the earnings lines when a special holiday was worked, as before. The net pay is right. For a follow-up.

## Release
A push to main. Stored items change only when a draft is recomputed. Way back: d8436f3.

## Not verified
A real payslip on the live site. Owner check S-027.1.
