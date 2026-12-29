---
phase: 10-people-groups-no-minimum
plan: 01
subsystem: profitability
tags: [no-minimum, working-week, availability, allocations, chargeability, closing]
status: complete
requires: []
provides:
  - "member_work_weeks.no_minimum; chargeability_target_percent nullable"
  - "AvailabilityService::noMinimumMonths() and a public workWeeks() that callers can read once and pass on"
  - "AvailableHoursCalculator::hasNoMinimum()"
  - "no_minimum in every payload row that carries available_seconds"
  - "copy keys for the screens (common, my_assignments, admin.settings.dialog)"
affects: [10-02, 10-03, 10-04, 10-05]
tech-stack:
  added: []
  patterns: [a dated flag on the working week row, unlimited argument in AllocationRules]
key-files:
  created:
    - app/Profitability/database/migrations/2026_12_30_000001_add_no_minimum_to_member_work_weeks.php
  modified:
    - app/Profitability/Reporting/AvailableHoursCalculator.php
    - app/Profitability/Reporting/AvailabilityService.php
    - app/Profitability/Allocation/AllocationRules.php
    - app/Profitability/Allocation/AllocationService.php
    - app/Profitability/Reporting/OccupancyService.php
    - app/Profitability/Reporting/ChargeabilityService.php
decisions:
  - "A month is no_minimum when any calendar day of it is under such a row; available_seconds is null only when no weekday of it is ordinary"
  - "A mixed month keeps its ordinary available and missing hours, also in the Occupancy team row"
metrics:
  completed: 2026-12-29
  duration: "not recorded"
actuals:
  tokens: 31066
  tasks: 2
  commits: 2
plan_head_before: 280c8ff6a709f397e022053184dd48279bcd2a52
plan_head_after: f8d0ac0f07f7455a553bc0c52e147213d4aab7e7
---

# Phase 10 Plan 01: People Without Minimum Hours, Server Side Summary

A dated "no minimum hours" row in the working week history removes the planning ceiling, the missing hours
and the chargeability of those days, and every payload with available hours says so.

## Commits

- `edbb2155` feat(10-01): people without minimum hours can be planned
- `f8d0ac0f` feat(10-01): no minimum hours in occupancy, closing and chargeability

## Payload keys

`no_minimum: bool`, next to `available_seconds`:

| Endpoint | Where |
|----------|-------|
| Occupancy | `data[].months[].no_minimum` |
| People view | `data[].no_minimum` (any such day in the range) |
| Project allocations | `data.candidates[].months.{month}.no_minimum` |
| Person allocations | `data.months.{month}.no_minimum` |
| My months, list | `data.ended[].no_minimum`, `data.current.no_minimum` |
| My months, detail | `data.no_minimum` |
| Month review | `data.people[].no_minimum` (current and past months) |
| My assignments | `data.no_minimum` |
| Settings, people | `data[].no_minimum` (row in force today), `data[].work_weeks[].no_minimum` |
| Settings, new working week | request `no_minimum` (optional); response `data.no_minimum` |

`target_percent` can now be null in the settings rows, the working week rows and the People view.

## Checks

| Check | Result |
|-------|--------|
| Unit tests, `tests/Unit/Profitability` | OK (284 tests, some of them from the HR work in the same checkout) |
| Pint, `app/Profitability lang tests` | passed |
| PHPStan, whole project | no errors |
| Feature tests | PENDING CI (orchestrator): no PostgreSQL here |
| Migration up and down | PENDING CI (orchestrator): never run against a database |

## Deviations from Plan

1. **[Rule 3] `ChargeabilityService` types changed in Task 1.** The nullable target would have broken
   PHPStan in the first commit. The behaviour came in Task 2.
2. **`weekly_seconds` and `target_percent` also accept an explicit null** when `no_minimum` is true, so a form
   can send empty fields. Without the mark a null is still refused.
3. **The `OverAllocationNotice` test is in `AvailabilityServiceTest`**, as a direct call: the plan lists no
   days-off or overrides test file.

## For the next plans

- In a mixed month the Occupancy team row adds the person's ordinary available hours and all their planned
  hours, so 200 h planned on 80 h raises the team %. The plan only excludes them from `over_count`.
- The move-hours payload has `available_seconds` without the flag. It is not in the plan's list, and null
  already means no missing hours there.

## Known Stubs

None. The screens that use the flag and the copy are in the later plans of this phase.

## Self-Check: PASSED
