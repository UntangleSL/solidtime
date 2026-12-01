---
phase: 09-people-assignment-occupancy
plan: 10
subsystem: profitability-occupancy
status: complete
tags: [occupancy, my-assignments, logged-hours, availability, access-scope, hours-only, set-based-queries]
requires:
  - "09-01: ProjectAllocation, MemberDayOff, holiday calendar tables"
  - "09-04: AccessScope::canViewOccupancy()"
  - "09-05: AvailabilityService::monthsFor / daysOffCount, AllocationTotalsQuery::assignedByMemberMonth"
  - "09-07: workPlanning.urls.my_assignments = <org url>/me/assignments"
  - "Phase 8: ConsumptionQuery::timezone(), TimezoneService::getLocalDateTimeSqlExpression, ProfitabilityAccess, PermissionStore::getMember"
provides:
  - "App\\Profitability\\Reporting\\LoggedHoursQuery (absenceProjectIds, byMemberMonth, byProjectForMember)"
  - "App\\Profitability\\Reporting\\OccupancyService::forWindow (rows + first-month KPI)"
  - "GET profitability/organizations/{organization}/views/occupancy (profitability.views.occupancy, OccupancyViewController::index)"
  - "GET profitability/organizations/{organization}/me/assignments (profitability.me.assignments, MyAssignmentsController::show)"
affects: [09-12, 09-15, 09-17, 09-18]
requirements-completed: [PEOP-05, PEOP-06]
tech-stack:
  added: []
  patterns: ["one logged-hours query for every Phase 9 view (work time on projects, absence projects excluded, Madrid month of the start)", "self route without a member id: the member comes from PermissionStore::getMember"]
key-files:
  created:
    - app/Profitability/Reporting/LoggedHoursQuery.php
    - app/Profitability/Reporting/OccupancyService.php
    - app/Profitability/Http/Controllers/OccupancyViewController.php
    - app/Profitability/Http/Controllers/MyAssignmentsController.php
    - app/Profitability/routes/planning-occupancy.php
    - app/Profitability/routes/planning-my-assignments.php
    - tests/Feature/Profitability/OccupancyViewTest.php
    - tests/Feature/Profitability/MyAssignmentsTest.php
  modified: []
decisions:
  - "A placeholder is listed in Occupancy when it has assigned seconds above 0 or logged seconds (absence projects excluded) in any window month"
  - "assignedByMemberMonth is called with memberIds null (whole organization, one grouped query); rows of members who are not listed are simply not read"
  - "My assignments reads logged hours over the whole current month (start to end), skips the logged query when the caller has no allocation, and always computes days_off_count"
  - "Project rows of My assignments are sorted by assigned desc, then lower-cased name, then project id"
completed: 2026-12-01
metrics:
  duration: "~45 min"
  completed: 2026-12-01
estimate:
  tokens: 90000
  tasks: 3
actuals:
  tokens: 17300
  tasks: 3
  commits: 3
plan_head_before: 9b4211cd4ffc386aa70553f1e72d805082ad4af8
plan_head_after: 0c16a2952157bb8b1c58016efe65339400db3d62
---

# Phase 9 Plan 10: Occupancy and My assignments read APIs Summary

The server now has the two read APIs of the phase. Occupancy returns six months per person with available, assigned and logged hours, plus first-month KPIs. It is for Owner, Admin and every project manager. My assignments returns the caller's projects this month with assigned and logged hours, plus their days off. Both payloads are hours only. Both use the shared availability pipeline and one new logged-hours query.

## What was built

- **LoggedHoursQuery** (`app/Profitability/Reporting/LoggedHoursQuery.php`)
  - `absenceProjectIds(Organization)`: the marked absence projects that belong to the organization. It uses the same query as ChargeabilityService.
  - `byMemberMonth(orgId, from, to, now, absenceIds)`: one grouped statement. It counts `type = work` entries with a non-null `project_id` that is not in the bound uuid-array literal (validated with `Str::isUuid`). The entry start must fall inside the Madrid-local window (UTC bounds). Entries are bucketed by `to_char(date_trunc('month', <local start>), 'YYYY-MM-DD')` through `TimezoneService::getLocalDateTimeSqlExpression`. A running entry counts up to `$now`, and the sum is rounded once.
  - `byProjectForMember(...)`: the same filters for one member, grouped by `project_id`.
  - Seconds only. No cost join and no money column.
- **OccupancyService::forWindow(Organization, months, now)**
  - Loads the members with their users once. It calls `monthsFor`, `assignedByMemberMonth`, `absenceProjectIds` and `byMemberMonth` once each.
  - Each row is `{member_id, name, is_placeholder, months: [{month, available_seconds|null, assigned_seconds, logged_seconds|null}] x 6}`. `logged_seconds` is null after the current Madrid month.
  - Every non-placeholder member is listed. A placeholder is listed only with an allocation or logged time in the window. Rows are sorted by `[mb_strtolower(name), id]`.
  - The KPI for the first month has four values. `available` is the sum of the non-null values. `assigned` is the sum over all rows. `free` is the sum, over people with a working week, of `max(available - assigned, 0)`. `over_count` counts people with a working week whose assigned hours exceed their available hours.
- **OccupancyViewController::index**: returns 404 (`ModelNotFoundException` on Organization) unless `canViewOccupancy()`.
  - `?from=YYYY-MM` is accepted only for years 2000-2100 and months 01-12. Any other value falls back to the current Madrid month.
  - It builds six months with `addMonthsNoOverflow`.
  - The response is `{data, meta: {from, months, current_month, today, kpi}}`.
- **MyAssignmentsController::show**
  - The caller's member comes from `PermissionStore::getMember`. A null result or a placeholder gets 404.
  - Allocations are joined to `projects`. Both `project_allocations.organization_id` and `projects.organization_id` must equal the route organization, and `planned_seconds` must be above 0, for the current Madrid month.
  - Logged hours per project come from `byProjectForMember` over the month. `days_off_count` comes from `daysOffCount` over the month, so holidays are not counted.
  - The response is `{data: {month, projects: [{project_id, name, color, assigned_seconds, logged_seconds}], days_off_count}, meta: {current_month, today}}`.
- **Routes**
  - Both are in the web group (`web`, `auth:web`, `auth.session`, `verified`), with prefix `profitability`, `whereUuid('organization')` and `throttle:120,1,profitability-read:`.
  - `planning-occupancy.php` serves `/organizations/{organization}/views/occupancy`.
  - `planning-my-assignments.php` serves `/organizations/{organization}/me/assignments`. The path has no member id, and it matches the `workPlanning.urls.my_assignments` URL from 09-07.

## Tests (feature, Postgres)

- **OccupancyViewTest** (13 tests, one with a 5-case data provider):
  - The owner reads six months: 176 h available (23 weekdays minus the holiday on 19 March), 80 h assigned and 10 h logged. Logged is null in May.
  - A PM sees every person.
  - These callers get 404: an AM who manages no project, a core Manager, an employee, a placeholder holding a stale PM row, and the owner of another organization.
  - Logged hours: future months are null (February 0, March a number). Absence projects, breaks (even with a project) and time without a project are excluded. The Madrid month is used (`2027-03-31 22:30` UTC counts in April). A running entry counts up to now.
  - Placeholders: one with an allocation in the window, one with time in the window, one with both outside the window, and one idle. Only the first two are listed.
  - Available hours are null without a working week, and also before a week that starts in May.
  - KPI: 368 h available, 310 h assigned, 84 h free, 1 person over. An April allocation is ignored.
  - The `from` fallbacks are covered, plus a window that crosses the year boundary.
  - The payload has no money key, and neither the name nor the id of the managed or the unmanaged project appears.
  - The query count is the same for 3 people and 12 people (`enableQueryLog`, after a warm-up request).
- **MyAssignmentsTest** (9 tests):
  - Exact payload, own rows only (the colleague's rows, days off and id are absent), and sorting (assigned desc, then case-insensitive name; a 0 h row is excluded).
  - Logged hours exclude absence projects, breaks, February and the Madrid-April entry.
  - Days off: 3 weekdays plus 31 March = 4. The holiday, the weekend and February are not counted.
  - With no assignment this month, the response has an empty list and the days off.
  - A placeholder and a non-member get 404.
  - Rows naming a project of another organization, or filed under another organization, never appear.
  - There is no money key, and the project keys match exactly.

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 | 45668f3d | feat(09-10): occupancy per person and month, end to end |
| 2 | dac2297f | test(09-10): occupancy access, logged-time rules and KPIs |
| 3 | 0c16a295 | feat(09-10): my assignments this month for every member |

## Gates

- **Gate P:**
  - `php -l` passed on all eight files.
  - `pint --test app/Profitability tests/Feature/Profitability` passed.
  - Full-app PHPStan level 7 with the worktree-first `--autoload-file` (`wt-autoload-a7f3.php`) reported `[OK] No errors` after every task. The first run of Task 1 aborted with the known "while running parallel worker" error, and the immediate rerun was clean.
  - Both new test classes were also checked with level-7 Larastan. They raise only the `TestResponse` generics notice that every existing Profitability feature test has, so this is not a gate.
- **Gate R:** the output is exactly `GET|HEAD profitability/organizations/{organization}/me/assignments 4 0` and `GET|HEAD profitability/organizations/{organization}/views/occupancy 4 0`.
- **Gate U:** `phpunit tests/Unit/Profitability` with the worktree-first bootstrap passed: OK (175 tests, 48985 assertions). This includes ProfitabilityIsolationTest.
- **Acceptance greps:**
  - `getLocalDateTimeSqlExpression` in LoggedHoursQuery: 1.
  - Money columns in the non-comment lines of LoggedHoursQuery and OccupancyService: 0.
  - `canViewOccupancy()` in OccupancyViewController: 1.
  - `2027-03-31 22:30` in OccupancyViewTest: 1 or more; `enableQueryLog` there: 1 or more.
  - Tests: 13 in OccupancyViewTest and 9 in MyAssignmentsTest.
  - `getMember(` in MyAssignmentsController: 1; `memberId` in the my-assignments route file: 0.
- **Tracer gate (Task 1):** the verify passed again on the committed state, so execution continued.
- **OccupancyViewTest and MyAssignmentsTest: PENDING CI (orchestrator).** They need Postgres and add 2 Profitability classes, which is +8 PASS lines. Both controllers are already declared in `AuthorizationMatrixTest::PLANNING_CONTROLLERS`, so the Phase 8 canary skips their routes.

## Deviations from Plan

None in behaviour. Notes:

- The OccupancyViewController docblock names "the AccessScope occupancy gate" instead of the literal method, so the acceptance grep for `canViewOccupancy()` returns exactly 1.
- The query-count test sends a warm-up request before it measures, so request-cached state (session hash, permission cache) cannot make the two counts differ.
- Each person in the query-count test gets their own holiday calendar name, because of the unique key `(organization_id, name)`.
- When the caller has no allocation this month, MyAssignmentsController skips the logged and absence-project queries.

## Known Stubs

None.

## Threat Flags

None beyond the plan's threat model:

- T-09-25 is covered by the gate and the data-provider 404 test.
- T-09-26 is covered because there is no per-project breakdown and a test scans for the project names and ids.
- T-09-27 is covered because the route takes no id, the member comes from `getMember`, and a test checks the colleague's rows.
- T-09-28 is covered because the queries read seconds only and both payloads get a recursive money-key scan.

## Self-Check: PASSED

- FOUND: app/Profitability/Reporting/LoggedHoursQuery.php, app/Profitability/Reporting/OccupancyService.php, app/Profitability/Http/Controllers/OccupancyViewController.php, app/Profitability/Http/Controllers/MyAssignmentsController.php, app/Profitability/routes/planning-occupancy.php, app/Profitability/routes/planning-my-assignments.php, tests/Feature/Profitability/OccupancyViewTest.php, tests/Feature/Profitability/MyAssignmentsTest.php
- FOUND commits: 45668f3d, dac2297f, 0c16a295 (ancestors of HEAD); `git rev-list --count 9b4211cd..HEAD` = 3 before the SUMMARY commit
