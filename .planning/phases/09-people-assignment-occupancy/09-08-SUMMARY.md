---
phase: 09-people-assignment-occupancy
plan: 08
subsystem: profitability
tags: [allocation, over-allocation, advisory-lock, project-assignments, api]
status: complete
requires:
  - App\Profitability\Allocation\AllocationRules::decide (09-02)
  - App\Profitability\Allocation\PlannedHoursResolver::forProject (09-02)
  - App\Profitability\Reporting\AvailabilityService::monthsFor (09-05)
  - App\Profitability\Allocation\AllocationTotalsQuery::assignedByMemberMonth (09-05)
  - App\Profitability\Models\ProjectAllocation (09-01)
  - AccessScope::canEditAllocations (09-04)
  - lang profitability.assignments.over_error / no_free_error / past_note (09-03)
provides:
  - App\Profitability\Allocation\AllocationService::save(Organization, Project, array $cells, array $removedMemberIds, CarbonImmutable $today)
  - App\Profitability\Http\Controllers\ProjectAllocationsController (show, update)
  - App\Profitability\Http\Requests\AllocationRequest (MAX_CELLS, MAX_SECONDS, cells(), removedMemberIds())
  - Routes profitability.projects.allocations (GET) and profitability.projects.allocations.update (PUT) at profitability/organizations/{organization}/projects/{project}/assignments
affects: [09-11, 09-17, 09-18]
requirements-completed: [PEOP-01, PEOP-02]
tech-stack:
  added: []
  patterns: [pg_advisory_xact_lock per member in ascending order before any read, collect-all-errors then one ValidationException, scope before body]
key-files:
  created:
    - app/Profitability/Allocation/AllocationService.php
    - app/Profitability/Http/Controllers/ProjectAllocationsController.php
    - app/Profitability/Http/Requests/AllocationRequest.php
    - app/Profitability/routes/planning-allocations.php
    - tests/Feature/Profitability/ProjectAllocationsTest.php
    - tests/Feature/Profitability/AllocationOverAllocationTest.php
  modified: []
decisions:
  - "An unchanged cell is a no-op before every other rule, so an unchanged past cell and an unchanged over-allocated cell both pass (D-04, D-14)"
  - "Placeholders count as 0 available even with a working week; they can be lowered and removed, never raised"
  - "Cells for removed people are applied first and then cleared by the removal (removal wins); removing an id outside the organization is a silent no-op, a cell for one is 422 on cells.{i}.member_id"
  - "Member ids are lower-cased in the request so the lock keys, the ascending order and the lookups agree"
  - "people[].months for a person with no rows in the window is serialized as {} (stdClass), not []"
completed: 2026-12-01
duration: ~40 min
actuals:
  tokens: 19900
  tasks: 3
  commits: 3
plan_head_before: 9b4211cd4ffc386aa70553f1e72d805082ad4af8
plan_head_after: 9ec763530179970cfaa04f6e15e0b3204cdc585f
---

# Phase 9 Plan 08: Project allocations API Summary

The "Team assignments" card now has its server side. One route reads six months of a project's allocations, every candidate's free hours and the project's planned hours. The same route saves the changed cells in one transaction, with locks taken first. That save blocks raises above free hours (D-04) and rewrites of past months (D-14), and it rolls back completely when any cell fails.

## What was built

- **AllocationRequest**: `cells` (present, max 600; `member_id` uuid, `month` `Y-m-d` ending in `-01`, `planned_seconds` 0..2678400) and `removed_member_ids` (max 200, uuid, distinct). A repeated (member, month) pair is a 422 on `cells`. Accessors `cells()` and `removedMemberIds()`.
- **AllocationService::save**: one `DB::transaction`.
  1. It first takes `select pg_advisory_xact_lock(hashtext('allocation:'.$memberId))` for each affected member (cells plus removals, unique, ascending).
  2. Only then does it read the members (organization-scoped), this project's rows, the totals on other projects (`assignedByMemberMonth(..., exceptProjectId)`) and availability (`monthsFor`, non-placeholders only).
  3. Per cell: an unchanged value is a no-op. An unknown member gives `cells.{i}.member_id` (`validation.exists`). A changed cell before the current Madrid month gives `cells.{i}.month` (`past_note`). Otherwise `AllocationRules::decide` runs, and a rejected cell gives `cells.{i}.planned_seconds` with `over_error` (free hours floored to 30 min, "84 h" style, month "Mar 2027" in the app locale) or `no_free_error`.
  4. All errors are collected into one `ValidationException`.
  5. Writes: 0 deletes the row, an existing row is updated, a new row is inserted with an explicit uuid and the route organization. Removed people lose their rows on this project with `month >= current month`; past rows are kept. Only `project_allocations` is written (D-15).
- **ProjectAllocationsController**: `show` and `update`. Both resolve the scope and the organization-scoped project first and return a plain 404 unless `canEditAllocations`. `update` resolves `app(AllocationRequest::class)` only after that check.
  - `show` materializes the contract through today (`ensureThrough`), then returns `data.{can_edit, people, candidates, planned}` and `meta.{from, months, current_month, today}`, exactly as in the plan's payload contract.
  - `?from` falls back to the current Madrid month when it is missing, malformed or outside 2000-2100.
  - People and candidates are sorted by `[mb_strtolower(name), id]`.
- **Routes** (`app/Profitability/routes/planning-allocations.php`): web group, `whereUuid`, read throttle on GET, `check-organization-blocked` and the write throttle on PUT.

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 (tracer) | e9cc2dec | feat(09-08): project allocations read and save, end to end |
| 2 | de76ed17 | feat(09-08): over-allocation, past-month and removal rules with ordered locks |
| 3 | 9ec76353 | test(09-08): allocation payload and 404 access rules |

## Gates

- Gate R: exactly `GET|HEAD profitability/organizations/{organization}/projects/{project}/assignments 4 0` and `PUT profitability/organizations/{organization}/projects/{project}/assignments 4 1`. Run through the worktree-first artisan loader `wt-artisan-a405.php` in the scratchpad.
- Gate P, after every task: `php -l` on the touched files passed, and Pint `--test app/Profitability tests/Feature/Profitability` passed. Full-app PHPStan level 7 with the worktree-first `--autoload-file` (`wt-autoload-a405.php`) reported `[OK] No errors`.
- Extra local check: PHPStan level 5 with Larastan on the two new test classes passed. It caught a private `put()` helper that clashed with `TestCase::put()`; the helper was renamed `saveCells()` before the commit.
- DB-free unit tests: `tests/Unit/Profitability` OK (175 tests, 48985 assertions), including ProfitabilityIsolationTest.
- Acceptance greps: `pg_advisory_xact_lock` 1; `app(AllocationRequest::class)` 1; `project_members|ProjectMember` outside comments 0; message keys 3; `enableQueryLog` 2; `2027-03-31 22:30:00` 1; `ensureThrough` 1; money-key scan 3; AllocationOverAllocationTest 13 tests; ProjectAllocationsTest 15 tests.
- Feature PHPUnit: ProjectAllocationsTest and AllocationOverAllocationTest are **PENDING CI (orchestrator)** and add 8 Profitability PASS lines (2 classes x 4 jobs). The Phase 8 canary `test_every_profitability_route_is_in_the_matrix` stays green because ProjectAllocationsController is already listed in `PLANNING_CONTROLLERS`.

## Residual gap (concurrency)

PHPUnit under RefreshDatabase cannot open a second committed connection, so the tests cannot prove true concurrency directly. Three tests cover it instead:
- the advisory lock is issued before the first `project_allocations` read (query log);
- the locks are taken in ascending member order;
- a sequential case: a second project manager is rejected after the first filled the month.

The real two-browser race needs the manual two-tab check in the owner UAT (09-18).

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 3 - Blocking] Test helper name clash**
- **Found during:** Task 2 (local PHPStan on tests)
- **Issue:** A private `put()` helper in AllocationOverAllocationTest redeclares the public `TestCase::put()`, which is a fatal error when the class loads.
- **Fix:** Renamed it to `saveCells()`.
- **Commit:** de76ed17

Other notes, with no behavior change:
- The over-allocation messages were wired in Task 1 together with the decision, because a rejected cell needs some text. Task 2 added the past-month rule and the removal rule as planned.
- Some tests go beyond the plan's names: an exact-free-seconds acceptance after the floored message, an unchanged past cell passing, an April save passing at the Madrid month boundary, a placeholder in the removal, and a check that only two periods are stored while months three to six are projected.

## Known Stubs

None.

## Threat Flags

None. The routes, the lock and the 404 rules are the ones in the plan's threat model (T-09-16 to T-09-20).

## Self-Check: PASSED

- FOUND: app/Profitability/Allocation/AllocationService.php, app/Profitability/Http/Controllers/ProjectAllocationsController.php, app/Profitability/Http/Requests/AllocationRequest.php, app/Profitability/routes/planning-allocations.php, tests/Feature/Profitability/ProjectAllocationsTest.php, tests/Feature/Profitability/AllocationOverAllocationTest.php
- FOUND commits: e9cc2dec, de76ed17, 9ec76353 (ancestors of HEAD)
