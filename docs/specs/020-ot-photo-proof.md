# 020: An overtime request carries photo proof

## Goal
Overtime asked by HR is approved on the CEO's page from a number and a reason only. From now on a request that **adds** overtime carries at least one photo: a screenshot of the chat where the overtime was approved or asked for, or a picture. The approver sees the photos beside the hours, the reason and who asked. Payroll does not change: overtime that is not approved is still not paid.

## Decisions already made (the owner)
| # | Decision |
|---|---|
| 1 | Several photos per request, up to 10, each up to 10 MB before shrinking. Preview and remove before sending; add in several picks; camera, gallery, and paste (Ctrl+V). |
| 2 | Adding overtime (more minutes than approved now; "automatic" counts as 0) needs a photo. The button can be pressed; then the box says "Add at least one photo as proof of the overtime." The server enforces it on every path. Lowering, 0 and "revert to auto" need none and may carry some. |
| 3 | The CEO's own save needs no photo and may carry some. |
| 4 | The approvals card shows the photos as thumbnails; a tap opens them large with next and previous, on phone and computer, without sideways scroll. The batch controls say how many selected entries have photos. A request without photos shows "No photo" and can still be approved. |
| 5 | Photos stay with the request after the decision, and show in the past lists and in the day's edit history. |
| 6 | HR sees the photos of its waiting request and can add more; nobody can remove a sent photo. |

## Design
- Photos are JPG files `storage/app/ot-photos/<40 random characters>.jpg` on the private `local` disk. The names sit in the request's existing `details` JSON as `{"photos": [{"name", "at", "by"}]}`. No table, no migration, no new package.
- One class (`RequestPhotos`) checks, shrinks and stores. The rule "adding overtime needs a photo" is in `AttendanceChangeRequestService`, under the employee lock, so every caller gets it.
- The browser shrinks each photo to 1600 px on the long side (about 700 KB at most) and sends them with the request in one post. The server decodes and writes every photo again: that proves it is a picture and drops the location data and anything hidden in the file.
- One address serves a photo: `GET /attendance-requests/{request}/photos/{name}`.
- Asking again while a request waits updates that same request, as today. Its photos stay and the new ones are added.

## Threat model
| Who | Tries | Answer |
|---|---|---|
| HR user | sends a script, SVG, PDF or a huge picture named .jpg | the content is decoded, not the name; only JPG, PNG, WebP; size and pixel limits; the stored file is one the server wrote |
| HR user | skips the photo by posting straight to the server, or by raising a lowered request | the rule is in the service, on create, update and change |
| HR user | adds photos to someone else's or a decided request | refused: own and waiting only |
| HR user | tries another request's photo address | the name must belong to that request; names are random; users of the calendar may see any request's photos, as they may see the request |
| User without the calendar, guest | opens a photo address | 403 / the login page, the same whether the photo exists or not |
| Anyone | shares a photo address | useless without a sign-in; `nosniff`, `private`, checked again at every view |

## Stories
### S-020.1 Asking with proof (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | HR asks 2 h with 3 photos → one waiting request, 3 stored files, nothing official changes |
| .2 | negative | no photo → 422 with the message; no request, no file |
| .3 | negative | the same on: Save All with times and overtime, asking again with a higher value, the change address |
| .4 | happy | lowering, 0 and revert to auto without a photo → sent; with a photo → kept |
| .5 | edge | asking again on a waiting request that has photos → no new photo needed; old and new photos are kept; more than 10 in all is refused |
| .6 | happy | the CEO saves without a photo; with photos, they show in the day's history and in the Approved list |
| .7 | edge | photos sent with no overtime change → refused with a clear message, nothing stored |

### S-020.2 Files (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | negative | text, SVG, PDF, HTML or a cut picture named .jpg → refused; no request, no file |
| .2 | edge | 11 photos, or one over 10 MB → refused |
| .3 | happy | a 3000 × 2000 PNG or WebP → a JPG of 1600 × 1067 |
| .4 | happy | a photo with a location and a sideways flag → no EXIF, upright |
| .5 | negative | the disk refuses the second photo → no request, no file; the request is refused after storing → no file |

### S-020.3 Who may see and add (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | CEO, and a user with the calendar permission → the picture with `nosniff` and private headers |
| .2 | negative | a user without the permission → 403, also for a photo that does not exist; guest → login |
| .3 | negative | a photo name under another request's number, or an unknown name → 404 |
| .4 | happy | HR adds photos to its own waiting request → added; the approver must look again before approving |
| .5 | negative | another user's request, a decided one, another kind of request, a locked date → refused, no file |

### S-020.4 Seeing them (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| .1 | happy | the approvals card shows each photo, the count, and "No photo" where there is none; approving works in both cases |
| .2 | happy | approved, rejected and withdrawn lists show the photos |
| .3 | happy | the calendar shows them on the waiting request, on a rejected one, and in the edit history |
| .4 | edge | 390 px and 1366 px: no sideways scroll; the photo opens large with next and previous |

### S-020.5 Pay (P1)
Payroll before and after a request with photos is the same until it is approved.

## Done when
- A test for every case, first red, then green; the full suite adds no failure against 045912d.
- Looked at in a browser at 1366 and 390 px with invented people and pictures.
- The result lists every path that can create an overtime request, the release checks and the way back.

## Out of scope
Photos for other kinds of requests; removing sent photos; a clean-up of old photos; deploying.
