---
phase: 09-people-assignment-occupancy
plan: 09
subsystem: profitability
tags: [days-off, absence-overrides, availability, over-allocation, idor, hr-data]
status: complete
requires:
  - App\Profitability\Models\MemberDayOff, MemberAbsenceOverride, HolidayCalendar, CalendarHoliday, MemberHolidayCalendar (09-01)
  - App\Profitability\Absence\AbsenceResolver::normalizeRange, countWeekdays (09-02)
  - lang keys profitability.days_off.errors.* (09-03)
  - App\Profitability\Reporting\AvailabilityService::monthsFor, App\Profitability\Allocation\AllocationTotalsQuery::assignedByMemberMonth (09-05)
  - App\Service\PermissionStore::getMember, App\Profitability\Access\ProfitabilityAccess (core / Phase 8)
provides:
  - App\Profitability\Http\Controllers\DaysOffController (mine, storeMine, destroyMine, index, store, destroy)
  - App\Profitability\Http\Controllers\AbsenceOverridesController (index, store, destroy)
  - App\Profitability\Http\Requests\DayOffRequest, OverrideRequest
  - App\Profitability\Absence\OverAllocationNotice::forRange
  - routes profitability.me.days_off(.store|.destroy), profitability.settings.people.days_off(.store|.destroy), profitability.settings.people.overrides(.store|.destroy)
  - days-off and override payload contract consumed by 09-14 (DaysOffDialog)
affects: [09-14, 09-17, 09-18]
requirements-completed: [PEOP-03, PEOP-02, PEOP-04]
tech-stack:
  added: []
  patterns: [/me routes resolve the caller's own member and take no id, scope before body (app(XRequest::class) after the check), per-member pg_advisory_xact_lock around overlap check and insert, read-only over-allocation notice after availability writes]
key-files:
  created:
    - app/Profitability/Http/Controllers/DaysOffController.php
    - app/Profitability/Http/Controllers/AbsenceOverridesController.php
    - app/Profitability/Http/Requests/DayOffRequest.php
    - app/Profitability/Http/Requests/OverrideRequest.php
    - app/Profitability/Absence/OverAllocationNotice.php
    - app/Profitability/routes/planning-days-off.php
    - app/Profitability/routes/planning-overrides.php
    - tests/Feature/Profitability/DaysOffTest.php
    - tests/Feature/Profitability/AbsenceOverridesTest.php
  modified: []
decisions:
  - "Days-off working days = weekdays of the range that are not holidays of the person's calendar; a range with none is 422 no_working_days. Holidays inside a range are not trimmed, only weekends (the plan's 2027-03-29..04-04 -> 03-29..04-02 case)"
  - "Overrides only need one weekday (holidays are not excluded): a works override on a holiday-only range is the main use case"
  - "A range may span at most 366 calendar days, both ends included (DayOffRequest::MAX_DAYS); 367 is a 422 on ends_on with validation.before_or_equal"
  - "OverrideRequest extends DayOffRequest so both share the date rules and the end-before-start / length checks"
  - "Days off and overrides share one advisory lock key per member ('absence:'.memberId)"
  - "meta.over_allocated is computed for both override kinds and for days off: months from max(range start month, current month) to the range end month where assigned > available (null available counts as 0); months without allocations are never reported"
  - "Admin routes accept any member of the organization (placeholders included), as PeopleSettings and HolidayCalendars do; the /me routes reject placeholders"
  - "Self payload lists the Admin's extra days off as {starts_on, ends_on, working_days} without id or note; the admin payload has no admin_days_off key (the Admin sees them in the overrides list)"
completed: 2026-12-01
duration: ~40 min
actuals:
  tokens: 23000
  tasks: 3
  commits: 3
plan_head_before: 9b4211cd4ffc386aa70553f1e72d805082ad4af8
plan_head_after: 5563fbd681318ab3b4d687a1c26071b32a1903bf
---

# Phase 9 Plan 09: Days off, absence overrides and the over-allocation notice Summary

Every member now marks and removes their own whole-day days off through `/me/days-off` routes that take no member id, Owner/Admin manage anyone's days off and the per-person "works" / "extra day off" overrides, and every store reports the months it leaves over-allocated without touching a single allocation.

## What was built

- **DayOffRequest**: `starts_on` and `ends_on` required, `Y-m-d`, 2000-01-01 to 2100-12-31. Once both are valid, an end before the start is a 422 on `ends_on` ("The end date must be on or after the start date.") and a range longer than 366 days is a 422 on `ends_on`. Accessors `startsOn()`, `endsOn()`.
- **OverrideRequest** (extends DayOffRequest): `kind` with `Rule::enum(AbsenceOverrideKind::class)`, `note` nullable string up to 120 characters (trimmed, empty becomes null). Accessors `kind()`, `note()`.
- **DaysOffController**
  - Self: `mine`, `storeMine`, `destroyMine` resolve the caller with `PermissionStore::getMember`. No membership or a placeholder is a plain 404. The body is read only after that.
  - Admin: `index`, `store`, `destroy` for `{memberId}`. `isFull()` is checked first and anyone else gets a 404. The member is then looked up inside the route organization.
  - GET payload: `{ data: { calendar, days_off: [{id, starts_on, ends_on, working_days}], admin_days_off (self only), holidays: [{date, name, works}] }, meta: { year, today, current_month } }`.
    - Ranges overlapping the year, ascending.
    - Holidays are loaded over the union of the year and the listed ranges, so a range that crosses New Year counts its working days correctly.
    - `?year=` outside 2000-2100, or not a number, falls back to the current Madrid year.
  - Store:
    - Normalises the range to weekdays. No weekday, or only holidays, is a 422 `no_working_days`.
    - Takes the advisory lock `absence:<memberId>`. An overlap with one of the person's own ranges is a 422 `already_marked`.
    - Inserts with `organization_id` from the route and answers 201 with `meta.over_allocated`.
  - Delete looks the row up by organization, member and id with `firstOrFail`, then answers 204.
- **AbsenceOverridesController** (Owner/Admin only)
  - `index` lists the year's overrides, ascending, with notes.
  - `store`:
    - Normalises the range to weekdays; none is a 422.
    - Takes the same per-member lock. A same-kind overlap is a 422 `already_marked`; different kinds may overlap.
    - Answers 201 with `meta.over_allocated`.
  - `destroy` answers 204.
- **OverAllocationNotice::forRange(Organization, memberId, from, to, currentMonth)**
  - Read-only: one grouped allocation sum and one `AvailabilityService::monthsFor` call over at most 13 months.
  - Lists `{month, assigned_seconds, available_seconds}` for the months from the current month on where assigned is above available.
- **Routes**: `planning-days-off.php` (3 `/me` plus 3 admin routes) and `planning-overrides.php` (3 routes).
  - Web group plus `auth:web`, `auth.session` and `verified`.
  - `whereUuid` on every id. Read throttle 120/min, write throttle 60/min plus `check-organization-blocked` on writes.
  - Both controllers were already declared in `AuthorizationMatrixTest::PLANNING_CONTROLLERS`, so the Phase 8 canary stays green.

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 | 583ae9be | feat(09-09): own days off for every member, end to end |
| 2 | 2d0426d7 | feat(09-09): admin days off, overrides and the over-allocation notice |
| 3 | 5563fbd6 | test(09-09): days-off rules and route access |

## Gates

- **Gate P** (after every task): `php -l` on every file. Pint `--test app/Profitability tests/Feature/Profitability` passed. Full-app PHPStan level 7 (worktree-first `--autoload-file`) found no errors.
- **Gate R**: exactly the nine expected lines: `profitability.me.days_off 4 0`, `.destroy 4 1`, `.store 4 1`, `profitability.settings.people.days_off 4 0`, `.destroy 4 1`, `.store 4 1`, `profitability.settings.people.overrides 4 0`, `.destroy 4 1`, `.store 4 1`.
- **Acceptance greps** all hold:
  - `getMember(` count is 1. No `memberId` on `/me/` lines; `/me/days-off` count is 3. `absence:` count is 1.
  - `Rule::enum(AbsenceOverrideKind::class)` count is 1. `over_allocated` appears in both controllers.
  - OverAllocationNotice has no writes. No `Log::` in either controller.
  - Both test classes use a DataProvider. DaysOffTest has 17 tests, AbsenceOverridesTest has 9.
- **Request probe**: DayOffRequest and OverrideRequest were checked against the booted app (no DB):
  - Valid ranges pass, including exactly 366 days.
  - Reversed dates, 367 days, malformed dates, out-of-bounds years and an unknown kind are rejected with the expected fields and copy.
- **DaysOffTest** (17) and **AbsenceOverridesTest** (9): PENDING CI (orchestrator). They need Postgres and add 2 Profitability PASS lines.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 1 - Bug] DayOffRequest helper name collided with Request::date()**
- **Found during:** Task 1 (PHPStan fatal: "Access level to DayOffRequest::date() must be public")
- **Fix:** renamed the private helper to `parseDate()`.
- **Files modified:** app/Profitability/Http/Requests/DayOffRequest.php
- **Commit:** 583ae9be

### Ordering

- The admin actions (`index`, `store`, `destroy`) were written into DaysOffController in Task 1, because they share the private builders. Their routes and the over-allocation notice were wired in Task 2, as planned. Task 1 stored `meta.over_allocated` as `[]`, and Task 2 replaced it with the notice.
- Task 3 needed no controller correction.

## Known Stubs

None.

## Threat Flags

None. Every surface is in the plan's threat register:
- T-09-21: /me routes take no id, foreign ids are 404, isFull() runs before the body.
- T-09-22: no note or override id in the self payload.
- T-09-23: 366-day cap, year bounds, throttles.
- T-09-24: per-member advisory lock.

## Open items

- Feature PHPUnit and the wave CI gate are run by the orchestrator after the merge.
- DELETE of a works override lowers availability but answers 204 with no notice, as the payload contract says. The over-allocation then shows in Occupancy.

## Self-Check: PASSED

- FOUND: all 9 files listed under key-files.created
- FOUND: 583ae9be, 2d0426d7, 5563fbd6 (ancestors of HEAD)
