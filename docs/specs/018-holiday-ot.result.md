# 018 - Result

## Plan

Base: d5c4d2f, 555 tests, 1 failure (`ApprovalsPageTest::test_s_10_1_nav_count_and_list`, date-bound), `018-evidence/baseline-d5c4d2f.txt`.

1. **One place for the multiplier.** `PayrollService::otMultiplierFor($holiday, $eligible, $beforeStart)`: 1.25, or on a holiday the employee is eligible for on that date, the holiday's worked rate × a new `$holidayOtFactor = 1.30` (next to `$otMultiplier`): regular 2.00 × 1.30 = 2.6, special 1.30 × 1.30 = 1.69. Before the start date it is always 1.25. Both OT call sites use it with the `$holiday` and `$isHolidayEligibleForDay` the loop already has, so there is no new query.
2. **`computeOtPay()`** takes the multiplier. The formula and rounding are the same: minutes / 60 / 8 × the day's rate × multiplier, rounded to the cent per day.
3. **Stored rows.** A day row with paid overtime gets `ot_multiplier`, right after `ot_rate`. A row without paid overtime gets no key, so it is stored exactly as before.
4. **Display.** The payslip reads each day's multiplier. A row stored before 018 has none and shows 1.25, which is what it was paid.
5. **`payroll:compare`** reads a stored row without `ot_multiplier` as 1.25, so ordinary overtime isn't listed as a change.
6. **Tests first** under `tests/Feature/HolidayOt/`, each compared with a copy of the calculation at d5c4d2f (`PayrollServiceBefore018`, tests only).

## What shipped

Code: c4ee889. The commit after it contains only this result, the stories' last counts and the final suite evidence.

- `app/Services/PayrollService.php`: `$holidayOtFactor`, `otMultiplierFor()`, `withOtMultiplier()`, and the multiplier passed to `computeOtPay()` at both call sites.
  - **A SIL row now keeps the overtime of the day it replaces** (see Rulings 4). Before, step 4b replaced the day's row with a SIL row showing `ot: 0`, while the OT stayed in `ot_pay`. That broke case 1.6 ("`ot_pay` = the sum of the day amounts") and would have hidden a 2.6 day from the payslip.
- `app/Models/PayrollItem.php`: `OLD_OT_MULTIPLIER = 1.25`, `overtimeDays()`, `overtimeMultipliers()` and `multiplierText()` for the payslip.
- `resources/views/payroll/payslip.blade.php`: the summary line and each day line show the real multiplier.
- `app/Console/Commands/ComparePayrollRun.php`: the 1.25 reading of old rows.
- No migration, setting, table, route, permission or outside call.

### Every place that shows overtime

| Place | Status |
|---|---|
| Payslip, Additions: the Overtime Pay line | **Changed.** One multiplier: `(1.00h approved × 2.6)`. Mixed: `(4.00h approved, × 1.25, 1.69 and 2.6 by day)`. An old item: `× 1.25` |
| Payslip, Additions: one line per OT day | **Changed:** `↪ Nov 19: 1.00h × ₱645.00 × 2.6 +₱209.63`. An old row: `× 1.25` |
| Payslip, Total Additions, Gross and NET PAY | No change needed. They add the stored `ot_pay` |
| Payslip daily table, OT column | No change needed. It shows minutes only. A SIL row over a day with OT now shows those minutes (Rulings 4) |
| Payslip print (the page's Print button) | The same page, so it follows the payslip |
| Run list and its totals (`/payroll/{run}`) | No change needed. No OT column or multiplier; NET PAY and the totals are the stored final pay. See Questions 2 |
| Print view / PDF (`export-pdf`) | No change needed. The same columns as the list. See Questions 2 |
| CSV (`export-csv`) | No change needed. Same 18 columns in the same order. OT is inside Gross Pay and Final Pay, which are stored values |
| `payroll:compare` | **Changed:** reads an old row as 1.25 |
| Approvals, attendance calendar and viewer | No change needed. They show approved minutes, not pay |

`git grep -n "times; 1.25\|× 1.25"` now finds no screen code. What it finds: the spec, the new tests, and one existing 017 test line that expects an ordinary day's `× 1.25`. The only fallback is `PayrollItem::OLD_OT_MULTIPLIER`, used for a row stored before 018 (all OT was paid at 1.25 then) and by `payroll:compare`. A very old item with no per-day OT amounts has no day lines, and its summary also says 1.25, as today.

## Evidence per done-when item

1. **The stories' cases pass:** `tests/Feature/HolidayOt`, 14 tests, all green (in the full run below).
   - **First red run:** all 13 tests of the first commit (2fdfe9e) run on d5c4d2f's code; 12 failed (`018-evidence/red-tests-before-code.txt`). The 13th, the old item showing 1.25, passes by design because it checks what stays the same.
   - **Second red run:** three tests were added or changed after the first code. They were run on d5c4d2f's code (app/ and resources/ set back, then restored) and all three failed (`018-evidence/red-tests-added-later.txt`). They are: the SIL row test, the extended 017 fuzz, and one 017 row check that now ignores the new key.
2. **Full suite:** **569 tests, 167,410 assertions, 1 failure**, run once in one process at c4ee889; the failure is the date-bound `test_s_10_1_nav_count_and_list`, failing at the same line 160 as at d5c4d2f (`018-evidence/full-suite-after.txt`). At d5c4d2f: 555 tests and the same one failure.
   - A parallel run (12 processes) once also failed 5 import and biometric tests: `DuplicatesTest` ×2, `ImportCommitStoresFilterTest`, `OvernightComputeTest::test_s_009_1_import_of_the_whole_day`. They passed in the run before it and when run alone, and they don't touch payroll. The single-process run above is the evidence.
3. **No hard-coded multiplier on a screen:** see the grep above.
4. **Spec, result and evidence** are committed on `fix/018-holiday-ot`.
5. **Not-eligible, rest day + holiday, and overnight:** Rulings 1 to 3.

### Before and after

These figures come from the tests: Employee H at 645.00, eligible, 60 approved minutes per day unless shown. Only `ot_pay`, gross and net change, by the same amount. `total_overtime_minutes` and every other field stay the same.

| Case | OT pay before | OT pay after | Final pay change |
|---|---|---|---|
| 1.1 regular holiday | 100.78 | 209.63 | +108.85 |
| 1.2 special day | 100.78 | 136.26 | +35.48 |
| 1.3 ordinary day | 100.78 | 100.78 | 0.00 |
| 1.4 not eligible, regular + special | 201.56 | 201.56 | 0.00 |
| 1.5 rate 645 → 700 from the holiday (Nov 18 ordinary + Nov 19 regular) | 210.16 | 328.28 | +118.12 |
| 1.5 half a day (240 min) on a regular and on a special holiday | 201.56 | 345.89 | +144.33 |
| 1.5 before the start date (440.00): a holiday not worked and one worked | 137.50 | 137.50 | 0.00 |
| 1.5 rest day + regular and special holiday, plus one ordinary day | 100.78 | 100.78 | 0.00 |
| 1.5 overnight, Nov 18 → holiday and holiday → Nov 20 | 201.56 | 310.41 | +108.85 |
| 1.5 half SIL on a regular holiday + whole SIL over an unpaid ordinary day | 201.56 | 310.41 | +108.85 |
| 1.6 ordinary, regular, special, ordinary (with rice 20.00) | 403.12 | 547.45 | +144.33 |

**The live drafts, after a recompute** (from the spec's numbers, not checked here): Nov 2, 5 × +35.48 = +177.40; Nov 30, 6 × +108.85 = +653.10. That is +830.50 in all. Nothing changes before someone recomputes.

**Fuzz (S-018.1.7).** The 800 made-up employees of S-017.8 (4 seeds of 200) were run through the calculation at d5c4d2f and through the present one. The only difference is the OT of holidays the employee is eligible for, on or after the start date and not on a rest day. Each of those days changes by the amount the test works out on its own, and `ot_pay`, gross and net change by their sum. Every other field and row is the same, except SIL rows that now carry their day's OT. In every item, `ot_pay` is the sum of the day amounts. No other kind of change was found. This doesn't prove there are none.

### `git diff d5c4d2f --stat`

At c4ee889. The last commit adds this result, `018-evidence/full-suite-after.txt` and slice 018 in `qa/stories.md`.

```
 app/Console/Commands/ComparePayrollRun.php         |    5 +
 app/Models/PayrollItem.php                         |   43 +
 app/Services/PayrollService.php                    |   74 +-
 docs/specs/018-evidence/baseline-d5c4d2f.txt       |   16 +
 docs/specs/018-evidence/red-tests-added-later.txt  |   64 ++
 docs/specs/018-evidence/red-tests-before-code.txt  |  119 +++
 docs/specs/018-holiday-ot.md                       |   73 ++
 resources/views/payroll/payslip.blade.php          |   16 +-
 tests/Feature/HolidayOt/HolidayOtPayTest.php       |  284 ++++++
 tests/Feature/HolidayOt/HolidayOtScreensTest.php   |  147 +++
 tests/Feature/HolidayOt/HolidayOtTestCase.php      |  136 +++
 .../Feature/HolidayOt/PayrollServiceBefore018.php  | 1055 ++++++++++++++++++++
 tests/Feature/Payslip/CombinedPayTest.php          |   84 +-
 tests/Feature/Payslip/DeductedMinutesTest.php      |    5 +-
 14 files changed, 2097 insertions(+), 24 deletions(-)
```

## Story changes

Added slice 018 to `qa/stories.md`: S-018.1.1 to 1.7, S-018.2.1, 2.2 and S-018.3, plus one owner check (compare the drafts with Nov 2 and Nov 30 before anyone recomputes). No earlier story changed. Two 017 tests changed, and each still checks what it did:
- `CombinedPayTest` now checks the combined calculation at d5c4d2f (`PayrollServiceBefore018`), as it did before 018, and adds part (c), the 018 fuzz.
- `DeductedMinutesTest::test_s_017_2_3_other_days` compares the rows without the new `ot_multiplier` key, and checks that key is 1.25.

## Rulings

1. **Not eligible on a holiday:** OT stays 1.25. The day is a `regular` row and is paid as a working day, as before (1.4).
2. **Rest day that is also a holiday:** unchanged. The row is `rest_day_worked` with `amount` 0, and its approved minutes are shown but not paid (`ot_pay` has none of them). It gets no `ot_multiplier`, because no OT is paid. An unworked rest-day holiday is also unchanged: the holiday pay code was not touched.
3. **Overnight shift:** the approved OT sits on the attendance day whose `work_date` is **the date the shift starts on** (the time-in date), as spec 009 assigns it. A 12:00–21:00 shift that clocks out at 01:00 next day:
   - from Nov 18 (ordinary) into the Nov 19 holiday: `work_date` Nov 18, **1.25**;
   - from the Nov 19 holiday into Nov 20: `work_date` Nov 19, **2.6**.
   - The minutes past midnight aren't split between the two dates.
4. **A SIL row keeps its day's overtime** (display only; the amount paid is the same as without this). Step 4b replaces the day's row with a SIL row in two cases: a whole SIL over a day without payable minutes, and a half SIL on a holiday or rest day.
   - Until now that row showed `ot: 0` while the OT stayed in `ot_pay`. After 018, a 2.6 day would have been paid but not shown, and the payslip summary would have said 1.25.
   - The SIL row now carries the day's `ot`, `ot_rate`, `ot_multiplier` and `ot_amount`, but only when OT was paid. The rows then add up to `ot_pay` in every case, which the fuzz checks for 800 items.
   - **Effect:** on a recompute, an employee with ordinary OT on such a date gets the same pay, but `payroll:compare` lists the row change (`ot: 0 -> 60` and the new keys).
5. **Before the start date:** OT is 1.25 on every date before it.
   - That covers the `before_start` row (not worked, with approved OT) and also a date worked before the start, which 017 still runs through the old code.
   - **See Questions 1:** such a worked holiday still gets its worked-time holiday premium.
6. **The multiplier is stored rounded to 4 places** (2.6, 1.69). `1.30 × 1.30` is 1.6900000000000002 in floating point. Each day's amount is rounded to the cent as before: 80.625 × 2.6 = 209.625 → 209.63, and 80.625 × 1.69 = 136.25625 → 136.26.
   - An ordinary day uses the same 1.25 value as before, so its amount is the same to the cent.
7. **Mid-cutoff rate change:** holiday OT uses that day's active rate (`ot_rate`), as ordinary OT already did. Example: 700.00 × 2.6 for 60 min = 227.50.
8. **`payroll:compare` on a draft computed before 018** lists only the employees whose OT changes. Each gets `ot_pay`, `gross_pay`, `final_pay`, and per changed day its `ot_amount` and `ot_multiplier: 1.25 -> 2.6` (or `1.69`). Ordinary OT and employees who aren't eligible aren't listed. It writes nothing (2.2).

## Questions (stop and report)

1. **A worked holiday before the start date.** Spec 017 runs a date worked before the start through the old code, so its worked-time holiday premium is still paid (when eligible). The decision says "no holiday applies before the start date", so its OT stays 1.25. These two disagree. Should OT on such a date be the holiday rate, or should the premium go too? Nothing was changed. Any change would change pay.
2. **The run list and the print view show no OT.** Their formula says `NET PAY = Basic Pay + Earnings − Deductions + Adjustments`, which doesn't add up for anyone with OT. This was true before 018, and 018 makes the gap bigger. Add an OT column, or `+ OT` to the formula? Not changed: the spec keeps the screens' layout, and the numbers shown are right.
3. **Rest day + holiday overtime** stays unpaid (0), as today. Rest-day OT and premiums are out of scope; this only flags it.

## Merge danger

- **A push to main deploys to production.** Don't push before it's approved.
- **Stored data:** the release changes no stored item. Old payslips open and show 1.25, which is what they were paid. Final runs can't be recomputed.
- **What a recompute of a draft changes:**
  - eligible holiday OT (2.6 / 1.69), and with it `ot_pay`, gross and net;
  - the new `ot_multiplier` on every row with paid OT;
  - OT carried onto SIL rows (Rulings 4);
  - and, as always, anything else changed since the draft was computed.
- **Release order:** this is based on d5c4d2f (010 + 017). It needs no migration.
- **After the release, before anyone recomputes:** run `php artisan payroll:compare <run>` on the drafts that hold Nov 2 and Nov 30. Expect the 11 employees with +35.48 or +108.85 each. Review anything else it lists before recomputing.
- **Revert:** `git revert` of c4ee889 brings back 1.25 everywhere.
  - Items saved by 018 keep their `ot_multiplier` keys. The reverted payslip ignores them and shows 1.25 next to an amount paid at 2.6, until the draft is recomputed.
  - Recompute before finalizing after a revert.
- **Not verified:** MySQL, the real data, the real styles and printing on paper. Tests use SQLite.
