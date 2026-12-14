# 018 - Approved overtime on a holiday is paid at the holiday OT rate

**Project:** Likha HR (Laravel), payroll
**Shape:** bug · **Weight:** bounded · **Risk tier:** high (people's pay)

Save this spec text (from the heading "# 018" down to the end of "Out of scope") verbatim as `docs/specs/018-holiday-ot.md` in your first commit. Fill `docs/specs/018-holiday-ot.result.md` in the style of `docs/specs/017-payslip-start-date-undertime.result.md`.

## Why
`app/Services/PayrollService.php` pays approved overtime (`approved_overtime_minutes`) through `computeOtPay()` (about :1042). The formula is minutes/60/8 × the day's rate × 1.25, the same on every day. It runs in the before-start branch (about :270) and on the normal day (about :346). It never applies a holiday rate. The holiday premiums cover only worked time, not OT: about :747-777 for regular holidays and :801-826 for special. The payslip also hard-codes "× 1.25" (`resources/views/payroll/payslip.blade.php`, about :176 and :188).

Live data, read-only, 2026-12-14:
- Nov 2 (special day): 5 holiday-eligible employees each worked 480 minutes plus 60 approved OT minutes. Each was paid 100.78 for the OT at rate 645 instead of 136.26.
- Nov 30 (regular holiday): 6 employees had the same pattern. Each was paid 100.78 instead of 209.63.
- All of these are in draft runs, none final.

## Decisions already made (do not reopen)
| Topic | Decision |
|---|---|
| Regular holiday OT | An employee who is holiday-eligible on that date (`isHolidayEligibleForDate`) is paid OT on a regular holiday at hourly × 2.00 × 1.30 = **2.6**. Hourly is that day's active rate divided by 8, as today. |
| Special (non-working) day OT | The same employee is paid OT on a special holiday at hourly × 1.30 × 1.30 = **1.69**. |
| Ordinary days | Ordinary OT stays at 1.25. |
| Not eligible on a holiday | An employee who isn't holiday-eligible on that date keeps 1.25 OT. This matches how the app already pays their worked holiday time without a premium. |
| Before start date | No holiday applies before the start date (spec 017), so OT there stays 1.25. |
| Rest day | Rest-day work is excluded from payroll today, and OT on a rest day is 0. A rest day that is also a holiday stays as it is; report it in the result. |
| Where the rate lives | Derive it from the existing `$regularHolidayWorkedRate` / `$specialHolidayWorkedRate` and one holiday-OT factor of 1.30, placed next to `$otMultiplier`. Add no setting, migration or table. |
| Display | Each day row in `daily_breakdown` gets the multiplier it used (e.g. `ot_multiplier`). The payslip's Overtime line and per-day lines show each day's real multiplier instead of the hard-coded 1.25. When the days use mixed multipliers, the summary line names them or drops the single "× 1.25". Old stored items without `ot_multiplier` show 1.25, as today. Find every other place that shows OT (run list, totals, PDF, CSV, print, exports) and make it consistent. Keep the CSV's columns and their order. |
| Stored runs | Don't change, recompute or finalize any stored run. `payroll:compare {run}` (spec 017) must show the new OT for the affected employees on a draft run without saving. |

## Threat model
Payroll data is private. Trusted: the records HR saves (holidays, eligibility, approved OT). Untrusted: nothing new. Add no route, permission or outside call. Tests use made-up employees and rates; no real names or pay.

## Stories
**S-018.1 Holiday OT**
- 1.1 happy: on a regular holiday, an eligible employee works 480 min plus 60 approved OT min at rate 645. OT = 209.63, the day row shows multiplier 2.6, and the payslip line reads 2.6.
- 1.2 happy: the same on a special day. OT = 136.26, multiplier 1.69.
- 1.3 ordinary day: OT stays 100.78 at 1.25. Every other day's pay and every other field are unchanged to the cent.
- 1.4 negative: an employee who isn't eligible keeps 1.25, on both a regular and a special holiday.
- 1.5 edge cases:
  - A rate change mid-cutoff: holiday OT uses that day's rate.
  - Half a day worked on a holiday, with OT.
  - OT on a holiday before the start date keeps 1.25.
  - A rest day that is also a holiday is unchanged.
  - A night shift crossing midnight from a holiday into an ordinary day, or the reverse, uses the work date the app already assigns the OT to. Report which date that is.
- 1.6 a cutoff with both holiday OT and ordinary OT:
  - `ot_pay` = the sum of the day amounts.
  - `total_overtime_minutes` is unchanged.
  - Gross and net move by exactly the OT difference.

**S-018.2 Screens and compare**
- 2.1 the payslip, run list, totals, PDF, CSV and print agree. An old stored item without `ot_multiplier` still opens and shows 1.25.
- 2.2 `payroll:compare` on a draft run with holiday OT lists only `ot_pay`, gross, net and the changed day rows, for the affected employees. It writes nothing.

## Constraints
- Keep the change small. Put the multiplier choice in one place, used by both OT call sites. Avoid an extra query per day: `$holiday` and `$isHolidayEligibleForDay` are already computed in the loop.
- Don't change attendance computing, approval, import, rates, adjustments, rounding, the holiday premiums for worked time, or who is included.
- Any pay change beyond the decisions above: stop and report it as a question. Don't decide it yourself.
- TDD: write failing tests first under `tests/Feature/HolidayOt/` and save their red output in `docs/specs/018-evidence/`.
- Commits are conventional, e.g. `fix(payroll): overtime on a holiday is paid at the holiday OT rate (spec 018)`. No Co-Authored-By, Claude-Session or "Generated with" lines, and no person names in commits, code or docs.
- PHP and composer come from Herd: `C:\Users\Forbeast\.config\herd\bin\php.bat` and `composer.bat` (not on the bash PATH; call them from PowerShell or with their full path). If `vendor/` is missing in the worktree, run `composer install` there first. Tests use the app's test DB config (phpunit.xml). Never point anything at a live database.

## Done when
- The stories' cases pass as tests.
- The full suite adds no new failures. `ApprovalsPageTest::test_s_10_1_nav_count_and_list` is a known date-bound failure on main. Save the full-suite output in `docs/specs/018-evidence/`.
- `git grep -n "times; 1.25\|× 1.25"` shows no hard-coded multiplier left on a screen that can show holiday OT. Old-item fallbacks are explained.
- The spec, the result and the evidence are committed on `fix/018-holiday-ot`.
- The result lists:
  - every screen touched;
  - how the not-eligible and rest-day-plus-holiday cases behave;
  - the work date used for an overnight shift;
  - the exact commit.

## Out of scope
Night differential, rest-day OT and premiums, holiday premiums for worked time, duplicate draft runs, recomputing or finalizing any run, and deployment.
