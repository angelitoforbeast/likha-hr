# 020 - Result

## Plan

Base: 045912d (live main), 569 tests, 1 failure (`ApprovalsPageTest::test_s_10_1_nav_count_and_list`, date-bound; recorded in `018-evidence` and in the evidence of spec 019).

1. The rule "overtime above what is approved now needs a photo" sits in `AttendanceChangeRequestService`, under the employee lock, so every caller gets it. The page has no copy of the rule: it shows the server's answer beside the box.
2. `RequestPhotos` opens every photo as a picture, writes it again as a JPG and keeps it on the private disk. Files are written before the request and taken away when the request fails.
3. The photo names sit in the `details` JSON the table already has. **No migration, no table, no new package, no new setting.** Every reader of `details` looks at shift assignment rows only, so none is confused.

## What shipped

- `app/Services/RequestPhotos.php` (new): checks, shrinks, stores, cleans up.
- `app/Http/Controllers/RequestPhotoController.php` (new) and two routes: `GET /attendance-requests/{id}/photos/{name}` and `POST /attendance-requests/{id}/photos`.
- `app/Services/AttendanceChangeRequestService.php`: the rule, photos in `submit()`, `addPhotos()`, and the row that keeps the photos of a CEO's direct save.
- `app/Http/Controllers/AttendanceCalendarController.php` (`saveAll`, edit history), `app/Models/AttendanceChangeRequest.php`.
- Pages: the overtime box and the waiting-request panel on the calendar, the approvals cards and lists, the photo viewer, and the layout (menu on a phone).

### Every path that can create or raise an overtime request

| Path | Overtime? | Photo asked for |
|---|---|---|
| `POST /attendance-calendar/save-all`, HR and admin (the overtime box, also with times in the same save) | Yes | Yes |
| The same, asking again while one's own request waits | Yes, updates that request | Yes, unless it already has photos |
| `POST /attendance-requests/{id}/change` (own waiting request) | Yes, can raise it. The page has no button for this on overtime, but the address takes it | Yes, unless it already has photos |
| `AttendanceChangeRequestService::submit()` called by any future code | Yes | Yes, the rule is inside |
| `POST /attendance-calendar/save-all`, CEO | Official at once, no request | No |
| `POST /attendance-calendar/bulk-action`, `POST /attendance/override`, fill from shift, imports and the office device | No: none of them takes overtime hours | - |
| `POST /attendance-requests/{id}/photos` | Adds photos, never hours | - |

## Evidence per done-when item

1. **Tests first.** `tests/Feature/OtPhotos`, 22 tests, all red on 045912d's code (`020-evidence/red-tests-before-code.txt`), all green now (291 assertions).
2. **Full suite:** 591 tests (569 + the 22 new), 167,710 assertions, **1 failure**, one process, 3 minutes, at c32c5e3 (`020-evidence/full-suite-after.txt`). The failure is the date-bound `ApprovalsPageTest::test_s_10_1_nav_count_and_list` at line 160, the same one as at 045912d. No new failure.
3. **Payroll and attendance unchanged:** the payroll, attendance and approvals suites pass with their assertions as they were. `test_s_020_5` compares the whole payroll item before and after a request with photos: the same until it is approved.
4. **Adjusted existing tests** (no assertion changed): the shared helper `ApprovalsTestCase::saveAll` attaches an invented photo when anyone but the CEO asks for overtime above 0 (used by `ApprovalPreviewTest`, `PayrollUntouchedTest`, `RequestOtherKindsTest`, `OvernightApprovalsTest`); `RequestTimesTest` passes the service its new second part.
5. **Looked at** with a local copy (SQLite, invented people and pictures, PHP limited to its defaults of 2 MB a file and 8 MB a post):
   - The whole walk ran in a separate headless Chrome at 1366 and 390 px: refusal without a photo, two photos picked and one pasted, one removed, an iPhone HEIC file refused with a message, sent, one more added to the waiting request, approvals card, batch question, photo large, next by button and by key, approve, Approved list, edit history. No script error; the page is as wide as the screen in all of them. The paste was a paste event with a picture made by the script, not a real Ctrl+V.
   - In the built-in browser at 390 px: sign-in, the refusal, and a sent request's photos opened large with next. Picking a file there needs an approval on the computer that was not given, so files were picked only in the headless Chrome.
   - Ten photos of pure noise (the hardest to shrink) were 676 KB each, 6.8 MB in all, and went through the 8 MB limit. Ordinary ones were 27 to 62 KB as sent.

## Rulings (behaviour the owner and HR will notice)

1. **"Automatic" counts as 0.** Overtime that is still automatic is not approved overtime, so any hours above 0 need a photo.
2. **A second request by the same person changes the waiting one, as before.** Its photos stay and new ones are added, up to 10 in all. When the waiting request already has a photo, a higher value needs no new one. Someone else's waiting request still refuses the save, as before.
3. **After a withdrawal or a rejection** the next request is a new one and needs its own photo. The old one keeps its photos.
4. **Adding photos to a waiting request** makes an approvals page that was opened before say that the request changed, so the CEO looks again.
5. **Photos without an overtime change are refused**, also on a day without attendance ("Enter the times first, then the overtime"). They are never dropped in silence.
6. **The CEO's own save with photos** is written at once, as before. The photos are kept on a row of the requests table that is approved from the start; it shows in the Approved list as "Saved directly by the CEO". Without photos no such row is made.
7. **The CEO cannot edit the hours while approving.** The request for this change says so, but the page and the service have no such field today. Nothing was added.
8. **Phone layout, all pages:** below 768 px the side menu is now behind a "Menu" button. Before, the fixed 250 px menu left 140 px for the page on a phone. Computers see no difference.
9. **"Take photo"** shows only on touch screens; "or paste a screenshot (Ctrl+V)" only on others.
10. **HEIC:** the server cannot read it (no such support in its picture library). iPhones hand over a JPG when a page asks for JPG, PNG or WebP, as this one does. Where a browser cannot open the file, it says to use a JPG or PNG or a screenshot.
11. **Any user who may open the calendar can see the photos of any request**, as they can see the request itself today.
12. A picture above 20 million pixels sent straight to the server is refused. Through the page this does not come up, because the page shrinks first.
13. **A lowering request without a photo** can become an increase if the approved value drops before the decision. It shows "No photo" and can still be approved.

## Release steps

No migration. Check on the live server **before** the push:

1. `php -m` for the PHP that serves the site (FPM, not only the command line) lists **gd**, **exif** and **fileinfo**, and `gd_info()` shows JPEG, PNG and WebP. **Without gd nobody but the CEO can ask for added overtime: stop.** Without exif everything works, only a sideways photo sent past the page would stay sideways.
2. PHP: `upload_max_filesize` at least 2M, `post_max_size` at least 8M, `max_file_uploads` at least 10, `memory_limit` at least 128M, `file_uploads` on.
3. Web server: nginx `client_max_body_size` at least 8M (its default is 1M, too small). A too-big post is answered on the page with "The photos are too big to send together...".
4. `storage/app` in the site's folder can be written by the web server's user. Photos go to `storage/app/ot-photos/`; the folder is made at the first photo.
5. Free disk: an ordinary photo is about 30 to 400 KB. As an example, 20 requests a day with 3 photos of 400 KB is about 9 GB a year.
6. **Add `storage/app/ot-photos/` to the backup.** The database backup holds only the names.

Then push as usual (the owner's go). Tell HR before it goes live: from then on added overtime needs a photo. After the push, clear the compiled views as every release does, and check: a request without a photo is refused, one with a photo from a phone arrives, the CEO opens it, and the photo's address opened in a private window leads to the login page.

**The photos survive a deploy:** git ignores everything under `storage/app` (`storage/app/.gitignore`), so an update of the checked-out files leaves them alone. A `git clean -x` or a new copy of the site folder would lose them; neither is part of the deploy as documented.

## Way back

Set the code back to 045912d; there is nothing to undo in the database. The photo files stay on the disk and the names stay in `details`; the old code ignores both, and no page shows the photos until this release returns, when they show again. Waiting requests stay and can be approved. Rows "Saved directly by the CEO" then read as asked and approved by the CEO. Do not delete the folder: it is the proof of approved overtime.

## Not verified

- A real phone (camera, gallery, an iPhone's HEIC hand-over) and a real Ctrl+V of a screenshot.
- The live server's extensions, limits, folder rights, disk and backup: no access was used.
- The JSON and locks on MySQL: the tests run on SQLite. The column and the locks are the ones requests already use.
- Two people acting on one request at the same instant.
- Old photos are never cleaned up; there is no rule for it yet.

## Questions

1. May a waiting request that already has photos be raised without a new one? Built: yes (ruling 2).
2. How long must photos be kept? Built: for good.

## Merge danger

Spec 019 (2c4228a, not released) changes other files. Only `qa/stories.md` meets: both add a slice before "Owner checks"; keep both.
