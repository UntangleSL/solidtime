---
phase: 09-people-assignment-occupancy
plan: 06
subsystem: profitability-planning-calendars
tags: [holiday-calendars, settings, owner-admin, idor, web-routes, tracer]
status: complete
requires:
  - 09-01 models HolidayCalendar, CalendarHoliday, MemberHolidayCalendar (unique keys, FK cascades)
  - 09-03 lang keys profitability.admin.calendars.errors.duplicate_name / duplicate_date
  - 09-04 HolidayCalendarsController declared in AuthorizationMatrixTest::PLANNING_CONTROLLERS
  - Phase 8 ProfitabilityAccess / AccessScope::isFull(), route-file glob in ProfitabilityServiceProvider
provides:
  - HolidayCalendarsController (index, store, show, update, destroy, storeHoliday, destroyHoliday, assign)
  - CalendarRequest, HolidayRequest (holidayDate(), name()), PersonCalendarRequest (calendarId())
  - Routes profitability.settings.calendars(.store/.show/.update/.destroy), profitability.settings.calendars.holidays.store/.destroy, profitability.settings.people.calendar
  - Payloads index {data: [{id, name, holidays_count, people_count}], meta: {member_calendars: [{member_id, calendar_id}]}}; show {data: {id, name, people_count, holidays: [{id, date, name, is_weekend}]}}; assign {data: {member_id, calendar_id}}
affects: [09-05, 09-12, 09-17]
requirements-completed: [PEOP-03]
key-files:
  created:
    - app/Profitability/Http/Controllers/HolidayCalendarsController.php
    - app/Profitability/Http/Requests/CalendarRequest.php
    - app/Profitability/Http/Requests/HolidayRequest.php
    - app/Profitability/Http/Requests/PersonCalendarRequest.php
    - app/Profitability/routes/planning-calendars.php
    - tests/Feature/Profitability/HolidayCalendarsTest.php
  modified: []
decisions:
  - "The person-calendar write is one atomic upsert on the unique member_id (explicit uuid and organization_id), so a concurrent assign can never leave two links or raise a unique violation"
  - "The holiday date accessor is holidayDate(), because Illuminate\\Http\\Request::date() already exists"
  - "Calendar names are unique by exact match (the database key); the request trims the name"
metrics:
  duration: ~45m
  completed: 2026-12-01
estimate:
  tokens: 70000
  tasks: 3
actuals:
  tokens: 15000
  tasks: 3
  commits: 3
plan_head_before: e79c1041d236b784107c162d9e41801b2ce1a38d
plan_head_after: 250c9d61
---

# Phase 9 Plan 06: Holiday calendars API Summary

Owner and Admin can now manage holiday calendars over eight web-group routes in the module: create, rename and delete calendars, add and delete dated named holidays, and set or clear each person's calendar. Every other caller gets a plain 404. The scope check runs before any id lookup or body validation.

## What was built

- **HolidayCalendarsController**: each action calls `authorizeFull` first (`isFull()`, otherwise a `ModelNotFoundException`, so 404). Next it looks up the ids inside the route organization: the calendar by `organization_id`, the holiday by organization and calendar, the member via `whereBelongsTo`. Only after that does it read the body with `app(XRequest::class)`.
  - `index` makes three queries: grouped holiday counts, the person links (ordered by `member_id`) and the calendars. Rows are sorted by `[mb_strtolower(name), id]`.
  - `store`, `update` and `storeHoliday` check for duplicates before writing. Each write runs in `DB::transaction` (a savepoint when nested), with `UniqueConstraintViolationException` mapped to the same 422 as a race guard.
  - `destroy` relies on the FK cascade to remove holidays and person links, so those people end up with "No calendar".
  - `assign`: null deletes the link, and repeating it is harmless. A calendar id from another organization, or an unknown one, gives 422 on `calendar_id` (`validation.exists`) and writes nothing. Otherwise one `upsert` keyed on `member_id` creates the link or moves it.
  - Responses are explicit arrays. `is_weekend` comes from the ISO weekday (6 or 7). Holidays are sorted by date and then id.
- **Requests**: `CalendarRequest` (name required, max 120, trimmed); `HolidayRequest` (date `Y-m-d` between 2000-01-01 and 2100-12-31, name max 120); `PersonCalendarRequest` (`calendar_id` present, nullable, uuid).
- **planning-calendars.php**: group `['web', 'auth:web', 'auth.session', 'verified']`, prefix `profitability/organizations/{organization}/settings`, `whereUuid` on every id, reads `throttle:120,1,profitability-read:`, writes `['check-organization-blocked', 'throttle:60,1,profitability-write:']`. The provider loads it through its glob, so the provider is not edited.
- **HolidayCalendarsTest**: 17 test methods. One is a `#[DataProvider('calendarRoutes')]` over the 8 routes, so CI reports 24 test cases. Coverage:
  - the end-to-end tracer;
  - duplicate name and duplicate date, each answered with the UI-SPEC copy;
  - the same name allowed in another organization;
  - rename keeps holidays and people;
  - input validation;
  - deleting a calendar unlinks its people;
  - deleting a holiday keeps the calendar;
  - show order and the weekend flag;
  - index sorting and counts;
  - moving and removing a person's calendar;
  - a foreign calendar id in `assign` answers 422;
  - Owner and Admin reach all 8 routes;
  - five non-full scopes get 404 on all 8 routes and change nothing;
  - invalid bodies still get 404 for those scopes, while an Admin gets 422;
  - foreign or unknown calendar, holiday and member ids get 404;
  - a guest gets 401 on JSON requests and a login redirect otherwise.

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 | d24ec9bf | feat(09-06): holiday calendars for Owner and Admin, end to end |
| 2 | e77584d0 | test(09-06): calendar rename, delete and duplicate rules |
| 3 | 250c9d61 | test(09-06): calendar routes answer 404 outside Owner and Admin |

## Gates

- **Gate R** (route:list through the worktree-first artisan loader): exactly the eight expected lines. Read routes show `4 0` and write routes `4 1`.
- **Gate P**: `php -l` passes on all six files. Pint `--test app/Profitability tests/Feature/Profitability` passed. Full-app PHPStan (level 7, worktree-first `--autoload-file`) reported `[OK] No errors` after every task.
- **Extra check**: a tests-scoped PHPStan at level 7 on HolidayCalendarsTest.php reports only the repo-wide `TestResponse` generics notice and nothing else.
- **DB-free unit PHPUnit**: `tests/Unit/Profitability` OK (175 tests, includes ProfitabilityIsolationTest). `tests/Unit/Microsoft365/ForkIsolationTest.php` OK (2 tests).
- **Acceptance greps**: `Route::` = 9; `app(...Request::class)` = 4; `UniqueConstraintViolationException` = 4; duplicate copy keys = 2; `DataProvider` = 2; `assertNotFound` = 3; `function test_` = 17. Diffing against BASE shows only the six plan files (no routes/web.php, routes/api.php or openapi.json).
- **HolidayCalendarsTest**: PENDING CI (orchestrator). Postgres feature tests cannot run locally.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 3 - Blocking] HolidayRequest date accessor renamed**
- **Found during:** Task 1 (PHPStan fatal)
- **Issue:** `HolidayRequest::date(): string` clashes with `Illuminate\Http\Request::date($key, $format, $tz)`, which is a fatal incompatible declaration.
- **Fix:** Renamed the accessor to `holidayDate()`. `name()` is unchanged.
- **Commit:** d24ec9bf

### Other differences (no behaviour change against the plan)
- `assign` writes through a single `upsert` on the unique `member_id`, with an explicit uuid and `organization_id`, inside `DB::transaction`. It does not do select-then-insert-or-update. The result is the same, and it is race-free.
- Index counts come from grouped queries, not `withCount`, because `holidays()` carries an `orderBy('date')`.
- I added one test beyond the plan list, `test_holiday_and_calendar_input_is_validated`, for a total of 17 (the plan asks for at least 16).
- The `profitability.settings.calendars.update` body in the access tests is "Madrid 2027", so it does not collide with the "Valencia" created by the store call in the same sequence.

## Open items

- **CI test-case count**: the data-provider test runs 8 data sets, so HolidayCalendarsTest adds 24 test cases (17 methods). The wave's expected "Profitability PASS lines" total should be recounted to match. The plan's "+4 CI PASS lines" figure looks like a per-file or other count. Confirm it against the CI log.

## Known Stubs

None.

## Threat Flags

None. The surface matches the plan's threat model:
- T-09-11 is mitigated: ids are looked up inside the route organization, a holiday inside its calendar, and the tests cover each id kind.
- T-09-12 is mitigated: `isFull()` runs first in every action, and the data-provider test covers five non-full scopes.
- T-09-13 is mitigated: throttles are set, names are capped at 120 characters, and holiday dates must fall between 2000 and 2100.

## Self-Check: PASSED

- FOUND: all six files in key-files.created
- FOUND: d24ec9bf, e77584d0, 250c9d61 (ancestors of HEAD)
