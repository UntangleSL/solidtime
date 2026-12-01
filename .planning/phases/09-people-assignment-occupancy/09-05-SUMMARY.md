---
phase: 09-people-assignment-occupancy
plan: 05
subsystem: profitability
tags: [availability, chargeability, absence, allocation, set-based-queries]
status: complete
requires:
  - App\Profitability\Absence\AbsenceLoader::forMembers (09-01)
  - App\Profitability\Models\ProjectAllocation, MemberDayOff, MemberAbsenceOverride, HolidayCalendar, CalendarHoliday, MemberHolidayCalendar (09-01)
  - App\Profitability\Absence\AbsenceResolver::absentDates (09-02)
  - App\Profitability\Reporting\AvailableHoursCalculator::availableSeconds(..., $absentDates) (09-02)
  - App\Profitability\Reporting\ChargeabilityService, ChargeabilityQuery (Phase 8)
provides:
  - App\Profitability\Reporting\AvailabilityService (rangeFor, monthsFor, daysOffCount)
  - App\Profitability\Allocation\AllocationTotalsQuery::assignedByMemberMonth
  - ChargeabilityService on calendar absence (available = working week minus holidays and days off; absence = gross minus available)
affects: [09-08, 09-09, 09-10, 09-11, 09-18]
requirements-completed: [PEOP-04, PEOP-02]
tech-stack:
  added: []
  patterns: [one availability pipeline for every consumer, one work-week query plus one loader call (4 queries) regardless of members or months, grouped sum for totals]
key-files:
  created:
    - app/Profitability/Reporting/AvailabilityService.php
    - app/Profitability/Allocation/AllocationTotalsQuery.php
    - tests/Feature/Profitability/AvailabilityServiceTest.php
  modified:
    - app/Profitability/Reporting/ChargeabilityService.php
    - app/Profitability/Reporting/ChargeabilityQuery.php
    - tests/Feature/Profitability/ChargeabilityTest.php
decisions:
  - "People view absence_seconds now means calendar absence in range (gross minus available, 0 without a working week); the JSON shape is unchanged"
  - "Time logged on absence projects is kept only for the placeholder 'has time' rule; it is neither deducted nor internal (D-08)"
  - "monthsFor keys months as Y-m-01 in ascending order and accepts any date inside a month; daysOffCount passes holidays as empty to the resolver so works overrides still cancel days off and extra days off still count (A8)"
  - "ChargeabilityService keeps its own member_work_weeks read for weekly_seconds and target_percent; AvailabilityService does a second, member-filtered read (two small set-based queries, no per-member query)"
completed: 2026-12-01
duration: ~35 min
actuals:
  tokens: 12200
  tasks: 3
  commits: 3
plan_head_before: e79c1041d236b784107c162d9e41801b2ce1a38d
plan_head_after: 6ebedeb3ac09ef8cff632c9bc49a9a3a31c6c25f
---

# Phase 9 Plan 05: One availability pipeline and chargeability on calendar absence Summary

AvailabilityService (working week minus holidays, days off and overrides, per range or per month, plus a days-off count) and a grouped AllocationTotalsQuery now feed every Phase 9 figure. Phase 8 chargeability uses that service, so time on Vacaciones/Festivo projects no longer counts twice.

## What was built

- **AvailabilityService** (`app/Profitability/Reporting/AvailabilityService.php`)
  - `rangeFor(Organization, list<memberId>, from, to)`: `gross_seconds` and `available_seconds` per requested member (both null without a working week, D-12). One `member_work_weeks` query (organization and members), one `AbsenceLoader::forMembers` call, then `AbsenceResolver::absentDates` and `AvailableHoursCalculator::availableSeconds` per member.
  - `monthsFor(Organization, list<memberId>, list<month>)`: available seconds per member and month (`Y-m-01`, oldest first). Loads once over the whole window (4 queries in total, proven by a query-count test with ten members over six months) and runs the resolver and calculator once per month.
  - `daysOffCount(Organization, memberId, from, to)`: weekdays absent because of a day off or an extra-day-off override, less works overrides; holidays not counted (D-14/A8).
- **AllocationTotalsQuery** (`app/Profitability/Allocation/AllocationTotalsQuery.php`): `assignedByMemberMonth(orgId, months, ?memberIds, ?exceptProjectId)`. One grouped `sum(planned_seconds)` by member and month, organization-scoped, optional member filter and excluded project; missing pairs mean 0; an empty member list returns `[]` without a query.
- **ChargeabilityService**: takes AvailabilityService; calls `rangeFor` once with every member; `available_seconds` from the calendar, `absence_seconds` = gross minus available. The line that subtracted logged absence-project time is gone; that figure only decides whether a placeholder is listed. Team totals sum the calendar absence. Docblock updated.
- **ChargeabilityQuery**: docblock only (absence-project time no longer changes availability). No SQL change; `internal_seconds` already excluded absence projects.

## Tests

- `ChargeabilityTest` (7 to 13 tests): `test_chargeability_is_billable_over_available_minus_absence` rewritten around two days off (152 h available, 16 h absence, 100/152); `test_team_totals` rewritten (owner holiday, employee two days off at 6.4 h, person without a week adds no absence); added `test_logged_time_on_an_absence_project_no_longer_lowers_available_hours`, `test_holiday_on_a_weekend_changes_nothing`, `test_works_override_on_a_holiday_keeps_the_day_available`, `test_extra_day_off_override_lowers_available_hours` (extra day off beats a month-wide works override), `test_internal_time_still_excludes_absence_projects`, `test_placeholder_with_only_absence_project_time_is_still_listed`.
- `AvailabilityServiceTest` (new, 7 tests): per-month absence, null without a working week (months and range), working-week change per month, days-off count, totals grouping and project exclusion, organization scoping (totals and work weeks), query count at most 4.

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 | 20846ba0 | feat(09-05): chargeability uses calendar absence, end to end |
| 2 | 4142b037 | feat(09-05): availability per month, days-off count and allocation totals |
| 3 | 6ebedeb3 | test(09-05): chargeability edges under calendar absence |

## Gates

- Gate P: `php -l` on every touched file; Pint `--test app/Profitability tests/Feature/Profitability` passed; PHPStan level 7 full app with the worktree-first `--autoload-file`: `[OK] No errors` after each task (the first run in Task 1 crashed with a parallel-worker error and passed unchanged on rerun).
- Gate U: `phpunit tests/Unit/Profitability` OK (175 tests, 48985 assertions) after Tasks 1 and 3.
- Acceptance greps: no `$gross - $memberTime['absence_seconds']`; one `rangeFor(` in ChargeabilityService; 13 tests in ChargeabilityTest; 7 in AvailabilityServiceTest; no `lowers available hours` in ChargeabilityQuery; ChargeabilityQuery diff is comment-only; no money column in the two new classes.
- Feature tests `ChargeabilityTest` and `AvailabilityServiceTest`: PENDING CI (orchestrator). Expected Profitability PASS lines: +6 ChargeabilityTest, +7 AvailabilityServiceTest.

## Deviations from Plan

None in behavior. Notes:
- `test_team_totals` adds one more fixture than the plan named (a day off for the person without a working week) to prove such a person adds 0 absence.
- `AvailabilityServiceTest` also checks `rangeFor` for a member without a working week, and that `monthsFor` does not read another organization's working week.

## Known Stubs

None.

## Open items

- UAT note (09-18): historic chargeability changes until calendars and days off are entered (D-07 rated costly).

## Self-Check: PASSED

- FOUND: app/Profitability/Reporting/AvailabilityService.php
- FOUND: app/Profitability/Allocation/AllocationTotalsQuery.php
- FOUND: tests/Feature/Profitability/AvailabilityServiceTest.php
- FOUND commits: 20846ba0, 4142b037, 6ebedeb3 (ancestors of HEAD)
