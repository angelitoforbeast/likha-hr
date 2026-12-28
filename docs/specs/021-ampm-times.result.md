# 021 - Result

## Plan

Base: 3ed893e (spec 020), 591 tests, 1 failure (`ApprovalsPageTest::test_s_10_1_nav_count_and_list`, date-bound, recorded in `020-evidence`).

1. Pages print times with `g:i A`. Stored text that a page prints goes through `App\Support\ClockTime::label()`.
2. One time box (`partials/time-box.blade.php`) replaces every `type="time"`. It shows AM/PM and keeps the 24-hour value, with its seconds, for the save.
3. **No migration, no setting, no new package. The server's rules, addresses, services and stored values are not changed.**

## What shipped

### Places a person types a time: all 14 boxes, on 3 pages

| Page | Boxes |
|---|---|
| Attendance Calendar, day window | Time In, Lunch Out, Lunch In, Time Out (also used by "Change" on a waiting request) |
| Attendance Calendar, bulk | Time In, Lunch Out, Lunch In, Time Out |
| Attendance Calendar, "Edit Time" window | the time |
| Attendance Viewer, "Edit Time" | the time |
| Shift form, new and edit | Start, End, Lunch Start, Lunch End |

### Places a person sees a time, changed to 7:00 PM

| Place | Was |
|---|---|
| Calendar cells with "Show Shift" | "8am-5pm", and a shift of 11:30 to 8:30 read "11am-8pm"; now "8:00 AM - 5:00 PM" on two lines |
| Day window: the four boxes, the shift list, the punch picker, the edit history | 07:58:12, 08:00-17:00, 16:59:00, 17:00:00 |
| Raw Punches window (calendar and viewer) | "16:59:00  (4:59:00 PM)", now "4:59:00 PM" |
| Attendance Viewer: table, hover text of an edited time, label "New Time (HH:MM)" | 07:58 |
| Attendance print | 07:58; a time out after midnight now also says "(next day)" |
| Employees page, shift list of the bulk action | 08:00-17:00 |
| Payslip: the In, L-Out, L-In and Out columns, "Generated on" | 07:58, 07:05 PM |
| Payroll list, payroll PDF, users (list and edit), import runs, edit logs | 19:05 |
| Audit logs: list (with seconds), detail, and the old and new values | 19:05:09, 08:00:00 |
| Import page, office PC warning | "No contact since 19:00", now "7:00 PM" |

Already AM/PM and not touched: approvals, rate approvals, shifts and departments lists, employee profile, lock and leave notes, dashboard. A page for the "overnight until" setting does not exist; it is a server setting.

### Left 24-hour, and why

| What | Why |
|---|---|
| Database, attendance compute, overnight rules, payroll and its stored daily breakdown, approvals store | Stored and compared; must not change |
| What the pages send and what the server accepts (HH:MM or HH:MM:SS) | One clear format between the page and the server |
| `time` and `raw` values in the pages' data and the `data-*` attributes | Read by scripts; the person sees the text beside them |
| **Attendance CSV** (Time In, Lunch Out, Lunch In, Time Out) | HR opens it in Excel and may compute with it or paste it in sheets. No program in this repository reads it. It can be changed later if HR wants |
| Payroll CSV | Holds no clock times |
| Import file parsing, biometrics feed and its status address, staff schedule feed | Read by programs. The status address repeats the page's warning sentence, so that sentence there also says 7:00 PM; its code and time fields are the same |
| Output of the maintenance command that repairs overnight time outs, server settings, logs | Read by whoever runs the server |

## Evidence per done-when item

1. **Tests first.** `tests/Feature/AmPm`, 35 tests. On 3ed893e's code 34 were red (`021-evidence/red-run.txt`); the one that passed is the regression test of the CSV, the punches address and the payroll breakdown. All green now (506 assertions).
2. **7:00 PM stores what 19:00 stored**, for every field: the pages' own save scripts and the box run in node, what they send is posted to the real addresses, and the day row, its computed minutes and the logged changes are compared with those of a 19:00 post.
3. **Seconds are kept:** a day punched at 7:58:12, 12:01:44, 12:59:07 and 5:03:31, where only the time out is changed, keeps the other three to the second and logs one change.
4. **Full suite:** 626 tests (591 + the 35 new), 168,219 assertions, **1 failure**, one process, at 0805201 (`021-evidence/full-suite-after.txt`). The failure is the date-bound `ApprovalsPageTest::test_s_10_1_nav_count_and_list` at line 160, the same one as at 3ed893e. No new failure; the payroll and compute suites pass with their amounts as they were.
5. **No `type="time"` is left**, checked by a test over all pages.
6. **Looked at** on a local copy (SQLite, invented people) in a separate headless Chrome **set to German**, whose own clock shows 19:00:00, at 1366 and 390 px, with typed keys: 0 script errors, no page wider than the screen. Also a short look in the built-in browser at 390 px. Pictures: `projects/general/docs/likha-hr-ampm/`.

### Existing tests adjusted (only the clock text they expect)

- `HeartbeatAndStatusTest` (2 lines), `OvernightDisplayTest` (3), `OvernightRawPunchesTest` (5), `DeductedMinutesTest` (1).
- `PageUpdatesTest`: loads the time box beside the calendar's script and types "8:20 AM"; what is sent is still 08:20.

## Rulings (behaviour the owner and HR will notice)

1. **Any time from 1 to 12 without AM or PM is asked**, also "07:00" and "0700". Only 0:xx and 13 to 23 can be nothing but 24-hour, so those are turned into AM/PM at once.
2. On a phone the numbers are enough: "700", then a tap on 7:00 PM.
3. "12:00" asks "12:00 AM (midnight)" or "12:00 PM (noon)". 12nn, noon, 12mn and midnight also work.
4. **The day window hides the seconds** of a punch but keeps them. Raw punches, the punch picker and the edit history show them (the history only when they are not zero).
5. A wrong or unclear time stops the save with "Check the time first: choose AM or PM, or type a time like 7:00 PM."
6. **The browser's own time picker (the clock icon) is gone** from these boxes. It follows the language of the browser and cannot be told to show AM/PM.
7. Attendance Viewer: opening a time and saving it as it is used to drop the seconds of the punch; now they stay. Sorting is by the clock.
8. "Copy Table" on the Attendance Viewer copies what is shown, so it now copies 7:00 PM. Excel reads that as a time, except next to "(next day)", as before.
9. The date boxes still follow the browser's language; that was not asked.

## Release steps

1. Base: this branch sits on 3ed893e (spec 020). Release 020 first, or both together; then 020's release steps apply too.
2. No migration and no setting. Push as usual (the owner's go) and clear the compiled views as every release does.
3. Ask HR to reload pages that were open during the release. A page opened before keeps working as it was, because the server takes the same values.
4. Check: open a day on the calendar (times read like 7:58 AM), type "7" in Time Out (it asks AM or PM), close without saving; open a payslip.

## Way back

Set the code back to 3ed893e and clear the compiled views. Nothing to undo in the database: this release stores the same values in the same form.

## Not verified

- A real phone. The phone size was a browser at 390 px.
- The live site and its data: no access was used.
- The payroll PDF as a file: only its text was checked, not a finished PDF.

## Seen on the way, not changed

The edit history of a day sorts by the date text, so "10:00 AM" can come before "9:00 AM" of the same day. It was so before.
