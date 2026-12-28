# 021: Times are shown and typed as 7:00 PM

## Goal
Times read as 19:00 in many places of Likha HR, and the time boxes follow the language of the browser, so the same day can show 19:00 on one computer and 7:00 PM on another. From now on a person sees and types 7:00 PM everywhere. What is stored, computed, compared and sent between programs stays 24-hour, and no payroll result changes.

## Decisions already made (the owner)
| # | Decision |
|---|---|
| 1 | Shown: `7:00 PM`, no leading zero. Seconds only where they matter: raw punches, audit logs, and the history of a change whose seconds are not zero. |
| 2 | Typed: one easy box on phone and computer that does not follow the browser's language. It accepts 7pm, 7:00 PM, 7:00pm and 19:00 and turns each into 7:00 PM. |
| 3 | An unclear time ("7", "7:00", "12:30") is never guessed: two buttons, 7:00 AM and 7:00 PM, ask which one. |
| 4 | Noon is 12:00 PM, midnight is 12:00 AM. A time out after midnight still says "(next day)". |
| 5 | Files that a person or another program reads as data (attendance CSV) keep their times as they are. |

## Design
- One time box, `partials/time-box.blade.php`: a normal text input marked `data-time-box`. It shows the AM/PM text and keeps the 24-hour value (with its seconds) beside it. Pages read and write it only through `TimeBox.set`, `TimeBox.get` and `TimeBox.ready`; `ready` stops a save while a box is unclear.
- A box nobody changed sends its value back as it came, seconds included, so saving another field changes nothing in it.
- On the shift form the browser sends the 24-hour value under the same field name, so the server's rules stay as they are.
- `App\Support\ClockTime::label()` turns a stored text ("19:00", "19:00:12", "2026-10-05 19:00:00") into AM/PM when a page prints it, and leaves any other text alone.
- No migration, no setting, no new package, no change to an address or to what it accepts.

## Threat model
| Who | Tries | Answer |
|---|---|---|
| Anyone | posts "7:00 PM" or other text straight to the server | refused as before: the server's rules are unchanged and accept 24-hour times only |
| Anyone | types text with HTML in a time box | the box writes text, never HTML; the text is not sent |
| Someone who edits history or audit values | stores HTML in a value | labels are escaped on the page as before |

## Stories
### S-021.1 Typing a time (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | 7pm, 7 pm, 7p, 7:00pm, 7:00 PM, 7 p.m., 7.00pm, 700pm, 19:00, 1900 → 7:00 PM, sent as 19:00 |
| .2 | edge | 12pm, 12nn, noon → 12:00 PM (12:00); 12am, 12mn, midnight, 00:00 → 12:00 AM (00:00); 12:30am and 00:30 → 12:30 AM |
| .3 | negative | 7, 7:00, 07:00, 700, 12:00 → asks AM or PM and nothing can be saved; a tap on 7:00 PM → 7:00 PM |
| .4 | negative | 25:00, 7:75, 13 pm, 0:30 pm, "abc" → "Type a time like 7:00 PM."; nothing can be saved |
| .5 | happy | for every field (time in, lunch out, lunch in, time out; the day window, bulk, the older Attendance page, changing a request, the four shift times) a time typed as 7:00 PM stores the same as 19:00 did |
| .6 | edge | a punch of 7:58:12 is shown as 7:58 AM; saving another field, or typing 7:58 AM again, keeps the 12 seconds and logs no change |
| .7 | edge | a time out typed as 1:11 AM on a day with a time in is still stored on the next date |
| .8 | negative | the server still refuses "7:00 PM" and "7" on every address |

### S-021.2 Seeing a time (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | the calendar and its day window, the older Attendance page and its print, raw punches and the punch picker, employees, shifts, imports, the biometrics card, audit and edit logs, payroll list, payslip and its PDF, users → no 24-hour time is left in the text |
| .2 | edge | a time out after midnight → 1:11 AM (next day), on the print too |
| .3 | happy | sorting the older Attendance page by a time column still goes by the clock, not by the text |

### S-021.3 Nothing else changes (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | regression | attendance CSV, the punches address, the biometrics status fields and the stored payroll breakdown keep their 24-hour values |
| .2 | regression | the existing payroll, compute and approval suites pass with the same amounts |

## Done when
- Every case above has a test that failed before and passes now; the full suite has no new failure against 3ed893e.
- No `type="time"` is left in a page.
- Pictures at 1366 and 390 show the day window, the AM/PM question, bulk, the shift form, the older Attendance page and a payslip.
