# 027: Regular holiday pay is whole, also for a half day or a late day

Weight: bounded. Risk: high (it changes pay). No migration, no new route, no new permission.

## Goal

An employee who is holiday-eligible gets 100% of the day's rate as holiday pay on a regular
holiday, however long they worked. Only the pay for the work itself follows the hours.

Today both parts follow the hours. A half day on Dec 25, 2026 at 645.00 pays 322.50 + 322.50 =
645.00, the same as an employee who stayed at home. HR's payroll pays 322.50 + 645.00 = 967.50.
The owner decided on 2026-12-30 that the payroll of HR is right.

## The rule

On a date in `regular_holiday_dates` (already limited to eligible employees):

| The employee | Pay for the work (basic) | Holiday pay |
|---|---|---|
| worked the whole day | the day's rate | the day's rate (as today) |
| worked part of it (half day, late, left early) | rate x payable / required (as today) | **the day's rate** (today: pro-rated) |
| has an attendance row with 0 payable minutes | 0 (as today) | **the day's rate** (today: 0), so a stray punch never pays less than staying at home |
| did not work | nothing | the day's rate (as today) |

A late day has one deduction, in the work: 645.00 and 36 late minutes of 480 pays
596.63 + 645.00 = 1,241.63 (the basic part keeps its present rounding).

Unchanged:
- An employee who is not holiday-eligible on that date.
- The special-holiday premium (30%): it stays pro-rated by the hours worked.
- Holiday overtime (2.6 and 1.69).
- A date before the start date with work on it: exactly as today, pro-rated (spec 017).
- A date without an employment status: not paid (spec 024).
- The rate is the rate active on the holiday, also with two rates in the cutoff.

## Stories

**S-027.1 (P1)** As the payroll maker I want whole regular-holiday pay for eligible employees.
- 1.1 half day: 645.00, 240 of 480 minutes: work 322.50, holiday 645.00.
- 1.2 late 36 minutes: the holiday pay is 645.00; the late minutes reduce only the work.
- 1.3 whole day: 645.00 + 645.00, as before.
- 1.4 not worked: 645.00, as before.
- 1.5 attendance row with 0 payable minutes: holiday pay 645.00, work 0.
- 1.6 not eligible, half day: no holiday line, as before.
- 1.7 special holiday, half day: the premium stays 30% x half, as before.
- 1.8 two regular holidays in one cutoff, one half and one whole, and a rate change between them:
  each at the rate of its own date.
- 1.9 half day on a regular holiday before the start date: as before.

**S-027.2 (P1)** As the employee I want the payslip to agree with that pay.
- 2.1 `holiday_earnings_detail` holds, for a regular holiday, the whole-day amount, and its sum
  equals the regular holiday line plus the special line; for a special holiday the detail keeps
  what it holds today.
- 2.2 The column heading and the note under the table no longer say that all premiums are pro-rated:
  regular holiday pay is a whole day; the special premium follows the hours worked.
- 2.3 The Excel check (spec 023): a half day on a regular holiday reads as 1 day of regular holiday
  on the site and agrees with an Excel that has 1.

## Done when

- One place in `PayrollService` decides the regular-holiday amount; the earnings line and the
  payslip detail both use it. The comments there say the new rule.
- A failing test first for 1.1, 1.2, 1.5 and 2.1, then the change; every case above has a test.
- An existing test that asserts the old pro-rating is changed only when this spec changes that very
  case; each one is named in the result with old and new amount.
- The whole suite passes with no new failure compared with d8436f3.

## Out of scope

Stored payroll items (a recompute applies the rule), finalized runs, the special-holiday premium,
half-day SIL, attendance and shift records.
