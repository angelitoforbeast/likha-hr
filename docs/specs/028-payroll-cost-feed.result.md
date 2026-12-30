# 028 - Result

On top of b5a2691. One new read-only route, `GET /api/payroll-costs?from=Y-m-d&to=Y-m-d`. No migration, no new package, no page, no change to how pay is computed.

## What changed
| File | What |
|---|---|
| `app/Http/Controllers/PayrollCostFeedController.php` | picks one run per cutoff and adds up `final_pay` per department in the database |
| `app/Http/Middleware/PayrollCostFeedKey.php`, `app/Http/Kernel.php` | the key check, `X-PAYROLL-COST-KEY`, compared with `hash_equals`; an empty 401 otherwise |
| `app/Providers/RouteServiceProvider.php` | its own limit, 60 calls an hour, counted after the key |
| `routes/api.php`, `config/services.php`, `.env.example` | the route, `payroll_cost_feed.key`, the empty env line |
| `tests/Feature/PayrollCostFeed` | 20 tests |

## Sample answer (made-up numbers)
Amounts are strings in pesos with two decimals, not centavos.

```json
{"cutoffs":[
  {"cutoff_start":"2026-11-26","cutoff_end":"2026-12-10","status":"final","run_id":41,
   "departments":[{"name":"Encoding","amount":"22150.00"},{"name":"Warehouse","amount":"37810.45"},{"name":null,"amount":"1000.00"}],
   "total":"60960.45"},
  {"cutoff_start":"2026-12-11","cutoff_end":"2026-12-25","status":"draft","run_id":52,"overlaps":true,
   "departments":[{"name":"Warehouse","amount":"35002.10"}],"total":"35002.10"}
]}
```

`duplicates` and `overlaps` are there only when true. Cutoffs come oldest end first, departments by name, `null` last. Nothing in the range: `{"cutoffs":[]}`. Bad dates: 422 with `message` and `errors`. Over the limit: 429.

## Evidence per done-when item
| Asked | Test |
|---|---|
| Sum per department, two decimals, total, `null` department, one-person department | `CostAnswerTest::test_the_whole_answer_sums_final_pay_per_department` (compares the whole body) |
| `final_pay`, adjustments included | `test_the_cost_is_final_pay_and_not_another_amount_of_the_item` |
| Cutoff chosen by its end | `test_a_cutoff_belongs_to_the_day_it_ends_both_ends_of_the_range_included` |
| Seven drafts count once, the newest | `test_seven_drafts_of_one_cutoff_count_once_as_the_newest` |
| Final before draft; several finals | `test_a_final_run_wins_over_a_newer_draft`, `test_several_final_runs_count_once_as_the_newest_and_are_marked` |
| Partly overlapping cutoffs | `test_cutoffs_that_partly_overlap_are_all_returned_and_marked`, `test_an_overlap_with_a_cutoff_outside_the_range_is_marked_too` |
| Present department | `test_the_present_department_of_the_employee_is_used` |
| No name, employee id or item | `test_the_answer_holds_no_name_id_of_an_employee_or_item` |
| Key, empty config, other feeds' keys, read-only | `CostAccessTest`, first six tests |
| 422 for bad or missing dates and over 100 days | `test_422_for_a_bad_or_missing_date`, `test_100_days_are_accepted_and_101_are_not` |
| Own hourly limit after the key | `test_429_on_the_61st_call_in_an_hour_and_refused_calls_do_not_count` |

- Before the route existed, all 20 tests failed (404).
- `vendor/` is a copy, not a link. `ReflectionClass` gives this worktree's `app/` for `PayrollCostFeedController` and `PayrollRun`.
- Full suite: 809 tests, 1 failure, run once in one process at 3f4bc58. A clean copy of b5a2691, run the same way: 789 tests, the same 1 failure (the known date-bound `ApprovalsPageTest::test_s_10_1_nav_count_and_list`, line 160). No new failure.

## Decisions
1. **The 100 days count both ends**, as in the staff schedule feed: 100 is accepted, 101 refused.
2. **Overlaps are checked against every cutoff**, also one that ends outside the range. Sharing one day is an overlap. An old draft with slightly different dates therefore marks the good cutoff too; the reader decides which to use.
3. **Runs without items stay in the answer** with no departments and `0.00`. An empty newest draft therefore wins over an older filled one, as the spec says "highest id".
4. **`run_id` is in the answer** as ordered. It is the only database id there.
5. **Order of the dates is checked by hand**, not by `after_or_equal`: that rule answers 500 when `from` is sent as an array. The staff schedule feed still uses the rule and was left alone.

## Known limit
The total of a one-person department is that person's pay to anyone who knows who works there. The spec accepts this. Keep the key as private as payroll itself.

## Release
1. On the server, put a new long random value in `.env` as `PAYROLL_COST_FEED_KEY=` (not the value of another feed, never in chat or tickets), and the same value in the reading site's own setting.
2. Release the commit (a push to main deploys).
3. `php artisan config:cache && php artisan route:cache`, if the server caches them.
4. Check: without the header 401; with it and a past range, compare one final cutoff's total with its payroll page.

Until step 1 is done, the address refuses every call.

**Way back:** empty `PAYROLL_COST_FEED_KEY` and rebuild the config cache, which closes the feed at once; or revert the feature commit. No data to undo.

## Not verified
Live data and MySQL: the tests run on SQLite. Nothing was pushed.
