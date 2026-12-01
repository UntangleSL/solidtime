---
phase: 09-people-assignment-occupancy
plan: 01
subsystem: profitability-planning-data
tags: [migration, models, absence, allocation, postgres, tracer]
status: complete
requires:
  - Phase 8 module app/Profitability (ProfitabilityServiceProvider loadMigrationsFrom, model conventions)
provides:
  - Tables holiday_calendars, calendar_holidays, member_holiday_calendars, member_days_off, member_absence_overrides, project_allocations
  - Models HolidayCalendar, CalendarHoliday, MemberHolidayCalendar, MemberDayOff, MemberAbsenceOverride, ProjectAllocation
  - Enum AbsenceOverrideKind (Works, DayOff)
  - AbsenceLoader::forMembers(string $organizationId, array $memberIds, CarbonImmutable $from, CarbonImmutable $to) -> per member {holidays, days_off, works, extra}
affects: [09-02, 09-05, 09-06, 09-07, 09-08, 09-09]
requirements-completed: []
key-files:
  created:
    - app/Profitability/database/migrations/2026_12_02_000001_create_profitability_planning_tables.php
    - app/Profitability/Models/HolidayCalendar.php
    - app/Profitability/Models/CalendarHoliday.php
    - app/Profitability/Models/MemberHolidayCalendar.php
    - app/Profitability/Models/MemberDayOff.php
    - app/Profitability/Models/MemberAbsenceOverride.php
    - app/Profitability/Models/ProjectAllocation.php
    - app/Profitability/Enums/AbsenceOverrideKind.php
    - app/Profitability/Absence/AbsenceLoader.php
    - tests/Feature/Profitability/AbsenceLoaderTest.php
  modified: []
decisions:
  - "AbsenceLoader returns raw inputs only (holidays as a Y-m-d set, ranges as stored and unclipped); the absent-day rule is left to AbsenceResolver (09-02)"
  - "Holiday query filters both the link's and the holiday's organization_id, so a foreign member id or a foreign calendar never leaks"
metrics:
  duration: ~35m
  completed: 2026-12-01
estimate:
  tokens: 70000
  tasks: 3
actuals:
  tokens: 10200
  tasks: 3
  commits: 3
plan_head_before: ec9b94fa61fc4953d283d0579292780ee074249d
plan_head_after: 8e6b02639fb981e120d94c9858664e851d6f303d
---

# Phase 9 Plan 01: Planning tables and absence loader Summary

Six cascading, organization-scoped planning tables (calendars, holidays, calendar links, days off, overrides, monthly allocations) with their models, and a three-query, read-only `AbsenceLoader` that returns each member's holidays, days off and works/extra override ranges for a local date range.

## What was built

- **Migration** `2026_12_02_000001_create_profitability_planning_tables.php` (loaded by the existing `loadMigrationsFrom`, no provider edit): six tables, each with `organization_id`; 13 foreign keys, all `cascadeOnDelete()->cascadeOnUpdate()` (6 organization, 4 member, 2 calendar, 1 project). Unique keys: `holiday_calendars(organization_id, name)`, `calendar_holidays(calendar_id, date)`, `member_holiday_calendars.member_id`, `project_allocations(project_id, member_id, month)`. Indexes on `(member_id, starts_on)` for days off and overrides, `(member_id, month)` for allocations. `down()` drops in reverse dependency order.
- **Models**: all use `HasUuids`, explicit `$table`, `@property` docblocks, no `organization_id` in `$fillable`, no auditing, "Deliberately not audited and not in Filament". `HolidayCalendar::holidays()` is ordered by date; `MemberAbsenceOverride::kind` casts to `AbsenceOverrideKind`; dates cast `immutable_date`; `ProjectAllocation::planned_seconds` cast `integer`.
- **AbsenceLoader::forMembers**: returns an entry for every requested member id (empty when the member has no rows). It runs no query for an empty list and exactly three queries otherwise: (1) holidays from `calendar_holidays` joined to `member_holiday_calendars`, (2) days off overlapping the range, (3) overrides overlapping the range, split into `works` and `extra`. Every query filters by `organization_id`, and the loader never writes.
- **AbsenceLoaderTest**: 12 feature tests. They cover end-to-end loading, override split, a member without a calendar, bulk-delete cascades for a member, a calendar and a project, unique keys (each duplicate raises `UniqueConstraintViolationException` inside a savepoint, and the same name in another organization is accepted), range edges (including an unclipped spanning day off), organization isolation with a foreign member id, every member present in the result, three queries for ten members, and no query for an empty list.

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 | 19e8c43a | feat(09-01): planning tables and absence loader, end to end for holidays and days off |
| 2 | a24a9002 | feat(09-01): absence overrides and allocation rows with cascades and unique keys |
| 3 | 8e6b0263 | test(09-01): absence loader stays inside its organization and range |

## Gates

- `php -l` on all touched files: pass.
- Pint `--test app/Profitability tests/Feature/Profitability`: passed.
- PHPStan (full app, level 7, worktree-first `--autoload-file`): `[OK] No errors`, run after each task.
- DB-free unit PHPUnit `tests/Unit/Profitability` (including ProfitabilityIsolationTest): OK (118 tests). `tests/Unit/Microsoft365/ForkIsolationTest.php`: OK (2 tests).
- Acceptance greps: Schema::create = 6, cascadeOnDelete = 13, organization_id in $fillable = 0, `function forMembers` = 1, enum cases = 2, `AbsenceOverrideKind::class` in the model = 1, UniqueConstraintViolationException present, enableQueryLog = 2, write calls in the loader = 0, test count = 12.
- `tests/Feature/Profitability/AbsenceLoaderTest.php`: PENDING CI (orchestrator). Postgres feature tests cannot run locally.

## Deviations from Plan

The plan was followed with two small differences:
- The holiday query also filters `calendar_holidays.organization_id` as well as the link's organization, as extra protection against T-09-03.
- The query-count tests use the `TestCaseWithDatabase::enableQueryLog()` / `assertQueryCount()` helpers, which flush the log and call `DB::enableQueryLog()`, instead of calling `DB::enableQueryLog()` directly.

## Known Stubs

None.

## Threat Flags

None. No endpoints, and no surface beyond what the plan's threat model covers (T-09-01, T-09-02 and T-09-03 are mitigated and tested).

## Self-Check: PASSED

- All 10 created files exist in the worktree.
- Commits 19e8c43a, a24a9002 and 8e6b0263 are ancestors of HEAD; `git rev-list --count ec9b94fa..HEAD` = 3.
