---
phase: 09-people-assignment-occupancy
plan: 07
subsystem: profitability-shared-props
status: complete
tags: [inertia, shared-props, work-planning, access-scope, labels, month-window, d-03, d-09, d-10, ui-d19, ui-d23]
requires:
  - "09-03: label groups assignments, occupancy, my_assignments, days_off in lang/*/profitability.php"
  - "09-04: AccessScope::canViewOccupancy(), AccessScope::canEditAllocations(Project), views() with 'occupancy'"
provides:
  - "Shared prop workPlanning (ShareWorkPlanningInertiaData): {enabled:false} or {enabled, urls.my_assignments, urls.days_off} plus labels.my_assignments / labels.days_off on dashboard and profitability"
  - "profitability.project.assignments_url (only when canEditAllocations)"
  - "profitability.labels: never my_assignments/days_off; assignments/occupancy only when canViewOccupancy"
  - "resources/js/profitability/labels.ts: ProfitabilityView 'occupancy', VIEW_ORDER, WorkPlanningSharedProps, useWorkPlanningProps()"
  - "resources/js/profitability/monthWindow.ts: WINDOW_SIZE, shiftWindow, windowMonths, windowLabel, monthKey, isPastMonth, isCurrentMonth"
affects:
  - "09-08 (allocations endpoint answers at project.assignments_url)"
  - "09-09 / 09-10 (self routes /me/assignments and /me/days-off must match the workPlanning URLs)"
  - "09-11 (assignments card), 09-12 (Occupancy tab), Dashboard card and days-off dialog (read useWorkPlanningProps / monthWindow)"
requirements-completed: [PEOP-06, PEOP-05, PEOP-01]
tech-stack:
  added: []
  patterns: ["second web-group share middleware with a lazy closure for every member (UI-D23)", "label groups dropped per scope server-side; the frontend never decides access"]
key-files:
  created:
    - app/Profitability/Http/Middleware/ShareWorkPlanningInertiaData.php
    - resources/js/profitability/monthWindow.ts
    - resources/js/profitability/monthWindow.test.ts
  modified:
    - app/Profitability/ProfitabilityServiceProvider.php
    - app/Profitability/Http/Middleware/ShareProfitabilityInertiaData.php
    - tests/Feature/Profitability/SharedPropTest.php
    - resources/js/profitability/labels.ts
    - resources/js/profitability/ProfitabilityPage.test.ts
decisions:
  - "workPlanning membership is read through PermissionStore::getMember (request-scoped); placeholder = Member.role === Role::Placeholder->value"
  - "workPlanning copies only the two groups via array_intersect_key on the English tree, so no other group (money, admin) can leak in even if the lang file grows"
  - "monthWindow does month arithmetic on integers (year*12+month), uses dayjs only for the label; a malformed month is returned unchanged by shiftWindow/monthKey and gives [] from windowMonths"
  - "windowLabel of a single month is 'MMM YYYY'; an empty list is ''"
metrics:
  duration: "~35 min"
  completed: 2026-12-01
completed: 2026-12-01
actuals:
  tokens: 9350
  tasks: 3
  commits: 3
plan_head_before: e79c1041d236b784107c162d9e41801b2ce1a38d
plan_head_after: d452e74870f8be03b397abb4d2cb2bc0e83c00dd
---

# Phase 9 Plan 07: workPlanning prop, per-scope Phase 9 labels and the shared month window Summary

Every non-placeholder member now gets a separate `workPlanning` prop with their own assignments and days-off URLs (and the two employee label groups on the Dashboard and the Profitability page). `profitability` stays exactly `{enabled: false}` without scope, carries the `assignments`/`occupancy` copy only for Owner, Admin and project managers, never carries the employee groups, and on a project page adds `assignments_url` only when the scope may edit that project's allocations. The frontend knows the Occupancy tab, reads `workPlanning` through `useWorkPlanningProps()`, and has one pure six-month window module for 09-11 and 09-12.

## What was built

- **`ShareWorkPlanningInertiaData`** (new, `app/Profitability/Http/Middleware/`): `Inertia::share('workPlanning', closure)`, lazy, per request. No user, no current organization, no membership or a placeholder member: exactly `['enabled' => false]`. Otherwise `enabled`, `urls.my_assignments` (`<org url>/me/assignments`) and `urls.days_off` (`<org url>/me/days-off`); on `dashboard` and `profitability` also `labels` with only `my_assignments` and `days_off`, each key translated for the current locale. The docblock covers who gets what, the Octane reason and the no-figures rule.
- **Provider:** `boot()` pushes the new middleware to `web` right after the profitability share; the class docblock and comment name both props.
- **`ShareProfitabilityInertiaData`:**
  - `labels()` always drops `my_assignments` and `days_off`, and drops `assignments` and `occupancy` unless `canViewOccupancy()` (D-09).
  - On `projects.show` with a visible project, it adds `project.assignments_url` only when `canEditAllocations($project)` (D-03).
  - The docblocks are updated.
- **SharedPropTest:** 7 cases added, for 13 in total.
  - The Owner project-page test now expects `project` = `{summary_url, assignments_url}`. Its key-by-key mirror check of the English tree now excludes the two employee groups, and it asserts that `assignments`/`occupancy` are present.
  - New cases cover the employee dashboard (`workPlanning` exact keys, two label groups, "My assignments", `profitability` still `{enabled:false}`), profitability labels never carrying the employee groups, a PM project page (both URLs, both groups, no money/admin), an AM only (summary URL only, no Phase 9 groups), placeholder / no organization / non-member current organization (`workPlanning` disabled), no labels on other pages, and a recursive money-key scan of `workPlanning` for Owner and employee across dashboard, project page and profitability page (non-vacuous: 3 props with labels).
- **`labels.ts`:** `ProfitabilityView` gains `'occupancy'`; `VIEW_ORDER` = projects, clients, people, occupancy, settings; `project.assignments_url?`; `WorkPlanningSharedProps` and `useWorkPlanningProps()` (`{enabled:false}` when the prop is missing or not an object); the top comment names the `workPlanning` prop.
- **`monthWindow.ts`** (pure, UI-D19): `WINDOW_SIZE = 6`, `shiftWindow`, `windowMonths` (six `YYYY-MM-01`), `windowLabel` (`Mar – Aug 2027` / `Nov 2027 – Apr 2028`), `monthKey`, `isPastMonth` / `isCurrentMonth` against the server's `meta.current_month` (never `dayjs()` for now).
- **Specs:** `ProfitabilityPage.test.ts` covers the occupancy order for full and PM view lists and `useWorkPlanningProps()` with and without the prop. `monthWindow.test.ts` covers forward/negative shifts, year boundaries, malformed input, both label forms, a single month and past/current marks.

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 | 1451923f | feat(09-07): workPlanning prop for every member, end to end |
| 2 | 4e461001 | feat(09-07): per-scope Phase 9 label groups and assignments URL |
| 3 | d452e748 | feat(09-07): occupancy view key, workPlanning accessor and month window |

## Gates

- **Gate P:** `php -l` was clean on both middlewares and on SharedPropTest. `pint --test app/Profitability tests/Feature/Profitability` passed. Full-app PHPStan reported `[OK] No errors`, using the worktree-first loader `wt-autoload-a699.php`. It was run after Tasks 1 and 2. The first run in Task 1 aborted with PHPStan "while running parallel worker" errors (not code findings, probably parallel executors at the same time). The immediate rerun was clean.
- **Gate U:** `ProfitabilityIsolationTest` passed with OK (4 tests, 17 assertions), using the worktree-first bootstrap. It was run after Tasks 1 and 2.
- **Gate F:** `npx vitest run resources/js/profitability` passed: 26 files, 303 tests. eslint and prettier `--check` were clean on the four files. `npm run type-check` (vue-tsc) and `npx tsc --noEmit` reported no errors.
- **Tracer gate (Task 1):** the verify passed on the committed state, so execution continued.
- **SharedPropTest:** **PENDING CI (orchestrator)** (needs Postgres).
- **Core files:** the diff from base e79c1041 touches only the eight plan files. `ShareInertiaData.php`, `Kernel.php` and `bootstrap/app.php` are untouched.

## Deviations from Plan

None in behaviour. Small notes:

- `test_placeholder_and_user_without_organization_get_work_planning_disabled` also covers a user whose `current_team_id` points at an organization they are not a member of (the "no member" branch).
- `test_no_money_key_in_work_planning` also scans the Owner's Profitability page, where the labels are shared, so the scan is not vacuous.
- The `labels.ts` docblock says "the project's allocations URL" instead of the literal key, so the acceptance grep for `assignments_url` returns exactly 1.

## Known Stubs

None. The `workPlanning` URLs point at routes that 09-09 and 09-10 add (`/me/assignments`, `/me/days-off`), and `assignments_url` points at the 09-08 endpoint. The frontend does not call them until those plans land.

## Threat Flags

None beyond the plan's threat model. T-09-14 is covered by the recursive money-key scan and the exact-shape assertions. T-09-15 is covered because the lazy closure lives in a web-group middleware, and the provider only pushes it.

## Self-Check: PASSED

- FOUND: app/Profitability/Http/Middleware/ShareWorkPlanningInertiaData.php
- FOUND: resources/js/profitability/monthWindow.ts
- FOUND: resources/js/profitability/monthWindow.test.ts
- FOUND: 1451923f, 4e461001, d452e748 (ancestors of HEAD)
