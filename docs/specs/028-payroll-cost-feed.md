# 028: payroll cost per department, for the owner's profit page

## Goal
The main site needs the pay cost of each department per cutoff. Give it one read-only address. No person's pay, name or count of days ever leaves through it.

## Stories
1. **P1. The site asks for a date range and gets one entry per cutoff.** `GET /api/payroll-costs?from=Y-m-d&to=Y-m-d` returns every cutoff whose `cutoff_end` is in the range: `cutoff_start`, `cutoff_end`, `status` (`final` or `draft`), `run_id`, `departments: [{name, amount}]` (sum of `payroll_items.final_pay`, two decimals, as strings or integers of centavos, stated in the result), `total`.
2. **P1. One cutoff is counted once.** Live data has many draft runs for the same dates (seven for Nov 26 to Dec 10). Of the runs with the same start and end: the final one; if there is none, the newest draft (highest id). If there are several final ones, the newest, and `duplicates: true`. Runs whose dates only partly overlap another cutoff are returned with `overlaps: true`, never silently dropped or added up.
3. **P1. Without the key: nothing.** Header `X-PAYROLL-COST-KEY`, own middleware like the staff schedule feed, `config/services.php` `payroll_cost_feed.key` from `PAYROLL_COST_FEED_KEY`. Empty config refuses every call. The schedule and biometrics keys do not open it. Compared in constant time. Own hourly limit, counted after the key.
4. **P2.** An employee without a department is summed under `null`. A department with one person is still only a department total. A bad or missing date, or over 100 days: 422.

## Decisions already made
| Point | Decision |
|---|---|
| What counts as cost | `final_pay`, as the payslip shows it, adjustments included |
| Which day a cutoff belongs to | its `cutoff_end` |
| Department | the employee's present one, as payroll pages show it |

## Threat model
Untrusted: everything in the request. Risk tier: high (pay data). A leak of one person's pay is the worst outcome; assert in a test that the answer holds no name, id of an employee, or item.

## Out of scope
Any page, any change to how pay is computed, any migration, the 13th month.

## Done when
- Tests for every case above, seven drafts of one cutoff included, pass; the full suite adds no new failure.
- The result file has a sample answer and the release steps (which env line, no value).
- Committed on `feat/028-payroll-cost-feed`. **Not pushed anywhere: pushing main deploys.**
