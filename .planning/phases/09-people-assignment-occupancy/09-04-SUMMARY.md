---
phase: 09-people-assignment-occupancy
plan: 04
subsystem: profitability-access
status: complete
tags: [access-scope, authorization, occupancy, allocations, canary]
requires:
  - "Phase 8 AccessScope (app/Profitability/Access/AccessScope.php) and the AuthorizationMatrixTest canary (08-19)"
provides:
  - "AccessScope::canViewOccupancy(), AccessScope::canEditAllocations(Project), views() with 'occupancy'"
  - "AuthorizationMatrixTest::PLANNING_CONTROLLERS (public const, six Phase 9 controller names)"
affects:
  - "app/Profitability/Http/Middleware/ShareProfitabilityInertiaData.php (profitability.views now carries 'occupancy' for full scope and project managers)"
  - "09-06, 09-08, 09-09, 09-10 (their controllers are pre-declared in the canary), 09-17 (Phase 9 matrix)"
requirements-completed: [PEOP-01, PEOP-05]
tech-stack:
  added: []
  patterns: ["single access decision point: Phase 9 controllers ask AccessScope, never roles"]
key-files:
  created: []
  modified:
    - app/Profitability/Access/AccessScope.php
    - tests/Unit/Profitability/AccessScopeTest.php
    - tests/Feature/Profitability/PageAccessTest.php
    - tests/Feature/Profitability/SharedPropTest.php
    - tests/Feature/Profitability/AuthorizationMatrixTest.php
decisions:
  - "views() for non-full scopes is built in order projects, clients (account manager), occupancy (project manager); an AM + PM gets ['projects', 'clients', 'occupancy'] (D-09)"
  - "canEditAllocations(Project) delegates to canEditPlan(Project): Owner, Admin or a project manager of that project (D-03)"
  - "The Phase 8 canary matches controllers by the action name before '@', against string literals (the Phase 9 classes do not exist yet)"
metrics:
  duration: "~20 min"
  completed: 2026-12-01
completed: 2026-12-01
actuals:
  tokens: 9000
  tasks: 2
  commits: 2
plan_head_before: ec9b94fa61fc4953d283d0579292780ee074249d
plan_head_after: 7fb28a121c5390a0fcdbd9bb61a086ed7421956c
---

# Phase 9 Plan 04: Occupancy and allocation access in AccessScope Summary

AccessScope now grants the Occupancy view to Owner, Admin and every project manager, and allocation editing to whoever edits the project's plan. The Phase 8 route canary still proves its 19 routes, while routes of the six declared Phase 9 controllers can land wave by wave.

## What was built

- **AccessScope** (`app/Profitability/Access/AccessScope.php`)
  - `views()`: full scope `['projects', 'clients', 'people', 'occupancy', 'settings']`. Other scopes build the list in order: `projects` when any assignment exists, `clients` for an account manager, `occupancy` for a project manager. No assignment gives `[]`.
  - `canViewOccupancy()`: `full || managedProjectIds !== []` (D-09).
  - `canEditAllocations(Project)`: delegates to `canEditPlan()` (D-03).
  - The decision-table docblock gains "edit allocations" and "occupancy" columns, a combined AM + PM row, and D-03/D-09 notes.
- **AccessScopeTest**: four `views()` assertions updated (full, PM only, AM only unchanged, AM + PM). Two tests added:
  - `test_occupancy_is_for_full_scope_and_any_project_manager`: full, PM, AM only, AM + PM, none.
  - `test_allocations_follow_the_plan_rule`: full on any project, PM on their project only, AM never, none never.
- **PageAccessTest / SharedPropTest**: the expected `views` now include `occupancy` for Owner/Admin (both tests) and for the PM. The AM-only case stays `['projects', 'clients']`. The Owner/Admin test was renamed from `..._all_four_views` to `..._all_five_views`.
- **AuthorizationMatrixTest**:
  - `public const array PLANNING_CONTROLLERS` lists the six Phase 9 controllers (HolidayCalendars, DaysOff, AbsenceOverrides, ProjectAllocations, OccupancyView, MyAssignments) as string literals.
  - `test_every_profitability_route_is_in_the_matrix` skips the routes of those controllers. It keeps the equality with `MATRIX`, `assertCount(19, ...)` and the per-row scope check. A comment says that any other profitability controller still fails the equality.

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 | 961ef572 | feat(09-04): occupancy view and allocation editing in the access scope |
| 2 | 7fb28a12 | test(09-04): route canary scoped to Phase 8 controllers, Phase 9 controllers declared |

## Gates

- Gate U: `phpunit tests/Unit/Profitability/AccessScopeTest.php` passed with OK (14 tests, 126 assertions). It used the worktree-first bootstrap. Because the main checkout has no `canViewOccupancy`, the pass shows the worktree class was loaded.
- Gate P: Pint `--test` passed on `app/Profitability tests/Unit/Profitability tests/Feature/Profitability`. Full-app PHPStan reported `[OK] No errors` (worktree autoload file `wt-autoload-ae6f.php`). It was run after each task.
- `php -l` passed on PageAccessTest, SharedPropTest and AuthorizationMatrixTest.
- Feature tests: PageAccessTest, SharedPropTest and AuthorizationMatrixTest are **PENDING CI (orchestrator)**, because they need Postgres.
- Tracer feedback gate (Task 1): the verify was re-run on the committed state and passed, so execution continued to Task 2.

## Deviations from Plan

- **[Minor, own scope] Renamed a test**: `test_owner_and_admin_get_the_page_with_all_four_views` became `..._all_five_views` in PageAccessTest, so the name matches the new assertion. The test count does not change.

Otherwise the plan was executed as written.

## Notes

- The frontend `visibleViews()` (`resources/js/profitability/labels.ts`) filters the server views through `VIEW_ORDER`, so the extra `occupancy` entry is ignored until a later plan adds the tab. No frontend change was needed.
- `ScopedSummaryAccessTest` asserts only `[]` for the no-access scope, which is unchanged.

## Threat Flags

None. No new endpoints. T-09-07 is mitigated: occupancy and allocation access depend only on full scope or managed projects, and the unit tests cover AM only, PM only, AM + PM and none. T-09-08 is mitigated: the canary rejects any controller that is outside MATRIX and outside the six declared names.

## Known Stubs

None.

## Self-Check: PASSED

- FOUND: app/Profitability/Access/AccessScope.php (canViewOccupancy, canEditAllocations: 2 matches)
- FOUND: tests/Feature/Profitability/AuthorizationMatrixTest.php (PLANNING_CONTROLLERS 1, controller names 6, assertCount(19 1)
- FOUND: 961ef572, 7fb28a12 in HEAD history; `git rev-list --count ec9b94fa..HEAD` = 2 before the SUMMARY commit
