# 017 - Payroll starts at the employee's first active date, and the payslip shows every minute it deducts

**Project:** Likha HR (Laravel), payroll
**Shape:** bug · **Weight:** bounded · **Risk tier:** high (people's pay)

## Why
1. Payroll counts every working day of the cutoff, even those before the employee started. Employee A's active status, rate, shift and employment status all start on Nov 18, but the payslip for Nov 11-25 shows Nov 11-15 and Nov 17 as Absent, with 14 required days and 6 absences. The absences are added to Gross Basic and then deducted, so they don't change the pay, but the payslip is wrong. No separate start date is stored.
2. On Nov 16, before the start date, there's one punch (10:27) and no shift. Nothing is paid for that day, but it's counted as a day worked (8 instead of 7). Its 480 minutes show in the table's UT column, and in the top section as Tardiness.
3. On Nov 18, the shift is 8:00-17:00 with lunch from 14:00 to 15:00. Lunch out was 12:56 and lunch in 15:12. The pay rightly deducts 12 late minutes and 64 early minutes (76 minutes, 69.67 of the 440.00 rate, so 370.33 is paid). The table shows 12 late and no UT: its UT column uses only the remaining `undertime` and leaves out `early`. The top section shows the 64 minutes as Undertime.

## Decisions already made (do not reopen)
| Topic | Decision |
|---|---|
| Start date | Use the employee's earliest active-status row by effective_from. If its status is `active`, that effective_from is the start date. If the earliest row is inactive, or there are none, there's no start date and payroll works as today. Later inactive and active rows don't move the start. Add no new field. |
| Days before the start | Except for worked days (next row), a day before the start isn't required, absent, a holiday, a rest day or SIL, and earns no holiday or SIL pay. The table shows it in grey as `Before start`, with no minutes and no amount. |
| Work before the start | A day before the start with payable minutes above 0 is **paid and counted exactly as today**, so nobody loses pay for recorded work. Its row and the top of the payslip show `Worked before start date (Nov 18). Check the start date.` The date is the employee's actual start date. |
| Punches with no pay before the start | A day before the start with punches but no payable minutes (Nov 16) isn't required, worked, absent, late or undertime. Its row shows the punches, `Before start`, and a warning that HR must check the date or the missing punches. The payroll run's list also shows that this employee needs a check. |
| Missing punches after the start | A required day with attendance and no payable minutes counts as today, with the same pay, days worked and allowances. The payslip's table shows `Missing punch` instead of late or undertime for its minutes, and the top section shows them on their own line, `Less: Missing punch (1 day, 480 min)`, separate from Tardiness. Check every case where payable minutes are 0. Use this label only when a needed punch is missing. Otherwise, keep the present label and report the case. |
| UT column | UT = `early` + `undertime` for each counted day. Late stays `late`. For each counted row, Late + UT + missing-punch minutes equal the minutes the pay deducts for that day. The totals equal the sum of the rows and match the top section's minutes, apart from the holiday and rest-day rows, which are treated as today. |
| Top section | Tardiness = the late minutes; Undertime = `early` + `undertime`; Missing punch = its own minutes. **The total deducted and each person's basic and final pay don't change.** Use the stored amounts so the lines add up to exactly the same total, including cents. If rounding or different rates make an exact split impossible, keep one combined, correctly named line for that payslip and explain it in the result. |
| Old payslips | Stored payroll items aren't changed or recomputed. The new display works with every stored shape and never shows a wrong split. If an old item has too little information to split its minutes, its present lines stay. |
| Other screens | Find everywhere that shows payroll minutes, days or absences (the run's list, its totals, PDF, CSV, print, and any export). Where a number and its name disagree in the same way, use the same rules. List every place and what it does. Keep the CSV's columns and their order. |
| Safety check | Add a read-only command, `payroll:compare {run}`. It calculates the run's items with the present code, **without saving anything**, and compares them with the stored items. For each employee ID with a difference, it prints each changed field, old and new. It also lists employees found on only one side, and whether they're active. It never prints names. Its last line gives the number compared, the number with different final pay, and the total pay difference. Make the calculation return its values, and have the normal compute save those same values, so the two can't differ. It can run on draft and finalized runs and never changes either. |

## Threat model
Payroll data is private. Trusted: the records HR saves. Untrusted: biometric punches, which may be missing, repeated or misdated. Names and notes are escaped on every screen. The command prints ids, dates, minutes and amounts only, and writes nothing to the database, cache, files or the audit log. Check this with a full before-and-after comparison of the tables in a test. No new route or permission.

## Stories
**S-017.1 Start date**
- 1.1 happy (the example): the start is Nov 18 and the cutoff is Nov 11-25, with one punch on Nov 16, the Nov 18 times above, full days from Nov 19 to 24, and Nov 25 as a rest day. Result: 7 required, 7 worked, 0 absent; Late 12, UT 64, Missing punch 0; basic and final pay 3,010.33, the same as today. Nov 11-17 show `Before start`, and Nov 16 also shows its punch and the warning.
- 1.2 edge: the start is the first or last day of the cutoff, before it, or after it. If it's after the whole cutoff, the result is explained, without pay or absences and without an error.
- 1.3 edge: no active-status rows; the earliest row is inactive; active, then inactive, then active again; two rows with the same date (the one the app uses today); and a row added later with an earlier date. Each gives the start this spec says.
- 1.4 negative: real work before the start is paid as today and shows the warning. Compare its pay to the cent with the base.
- 1.5 edge: before the start: a regular holiday, worked or not, for an eligible employee and one who isn't; a special holiday; a rest day, worked or not; whole and half-day SIL, with or without work; approved overtime; and night shifts across midnight on both sides of the start date. Days that were worked keep their present pay. Say which other days change pay, and why.
- 1.6 edge: several rates in one cutoff, including a rate that starts on, before or after the start, and a start date with no rate. A new hire whose rate starts after the cutoff's midpoint is still paid (spec 014).
- 1.7 edge: allowances and benefits that depend on days worked. Report any pay change caused by leaving out a day with no pay before the start. Pay for days after the start doesn't change.

**S-017.2 Minutes on the payslip**
- 2.1 happy: early lunch, late return from lunch, late arrival, leaving early, and all four on one day. For each row and the totals, Late + UT + Missing punch equal the deducted minutes, and the amount doesn't change.
- 2.2 happy: each missing-punch combination, with and without a lunch in the shift, and a day with no shift, shows the right label and the same pay as today. A partly paid day isn't called a missing-punch day with no pay.
- 2.3 edge: holidays, rest days, SIL (whole and half, with and without attendance) and overtime show and pay as today. Minutes that aren't deducted from basic pay are never shown as deducted from it.
- 2.4 edge: stored items from before specs 015, 016 and 017, with missing fields, no daily rows, or several rates. The payslip still opens, and its deduction lines add up to the stored total.
- 2.5 edge: rounding: the displayed lines add up to exactly the stored deductions and basic pay for 1 to 480 minutes, with rates such as 440.00 and 455.50, and with two rates.

**S-017.3 Run, list and files**
- 3.1 the run's list, totals, PDF, CSV, print and payslip agree with each other. An employee who needs a check shows a clear warning that isn't based on colour alone.
- 3.2 recomputing a draft keeps its manual adjustments, as today. Viewing, exporting or comparing a run never changes a stored item, draft or final.

**S-017.4 Compare command**
- 4.1 on an unchanged run, it shows no differences. After one punch changes, it shows only that employee's changed fields and the right totals.
- 4.2 it writes nothing (a full comparison of the tables before and after), makes no outside call, and stops with a clear message if the run doesn't exist.
- 4.3 its values are exactly the ones a normal recompute saves, for every case in this spec.

## Constraints
- Keep the change small. Put the start-date rule in one place, and reuse `EmployeeActiveStatus` and `ScheduleResolver` where they fit. Avoid one extra query per day.
- No migration, stored start date, package, setting, route, permission or change to saved data. Don't change how attendance is computed, approved or imported; rates; overtime rules; adjustments; rounding; or who is included because of their present status.
- Don't delete payroll runs or stop duplicate ones from being created.
- Every pay change beyond the decisions above is a stop-and-report question. Tests compare each result with a copy of the old calculation (kept in the tests only).

## Done when
1. Every case has a passing test. The result says which were red first.
2. The full suite passes, apart from failures also seen at the base. The PHP files are syntax-checked.
3. The result has the before-and-after table for every case, with each pay change and its reason. Example 1.1 has the same 3,010.33 final pay before and after.
4. The result lists every place that shows these numbers, marked changed or "no change needed, because...".
5. qa/stories.md has the S-017 stories in its present format. `git diff 66a7bd1f --stat` is in the result and shows no migration and no unrelated file.
6. A static preview with made-up data is saved as docs/specs/017-preview.html, with nothing loaded from outside. It shows the payslip and the run's list before and after, a worked day before the start, and a missing-punch day after the start.
7. Everything is committed locally on the branch, nothing is pushed, and the result gives the final commit. Merge danger covers: that a push deploys; display changes on old payslips; what Recompute will change in existing drafts; that finalized items stay the same; reverting; and the steps after release: run `payroll:compare` read-only on the chosen draft and review it **before anyone recomputes**, then have HR recompute and review the pay.

## Out of scope
Correcting an employee's records, start date, punches or shift; choosing, deleting or preventing duplicate draft runs; recomputing or finalizing a run; an employee's end date or final pay; the attendance calendar; and changing how missing punches are paid.
