---
phase: quick-261203-ftv
plan: "01"
subsystem: profitability / people assignment and occupancy
tags: [allocations, occupancy, per-person-editor, phase-9-follow-up]
status: complete
requires:
  - Phase 9 AllocationService, AllocationRules, AvailabilityService, AllocationTotalsQuery
  - Phase 9 OccupancyView and AccessScope (canViewOccupancy, canViewProject, canEditAllocations)
provides:
  - GET/PUT profitability/organizations/{organization}/people/{memberId}/assignments (profitability.people.allocations, profitability.people.allocations.update)
  - AllocationService::saveForMember (one locked, all-or-nothing save of one person across projects)
  - PersonAssignmentsDialog opened from a person's name in the Occupancy tab
affects:
  - resources/js/profitability/OccupancyView.vue (name cell is now a button for non-placeholders)
  - tests/Feature/Profitability/PlanningAuthorizationMatrixTest.php (23 routes)
requirements-completed: [PEOP-01, PEOP-02, PEOP-05]
tech-stack:
  added: []
  patterns:
    - "404 before body validation for every uuid the raw body names (project-level scope check)"
    - "DC-2: over-allocation decided against the person's month total after the whole save"
key-files:
  created:
    - app/Profitability/Http/Controllers/PersonAllocationsController.php
    - app/Profitability/Http/Requests/PersonAllocationRequest.php
    - app/Profitability/routes/planning-person-allocations.php
    - tests/Feature/Profitability/PersonAllocationsTest.php
    - resources/js/profitability/personAssignmentsApi.ts
    - resources/js/profitability/personAssignmentsApi.test.ts
    - resources/js/profitability/PersonAssignmentsDialog.vue
    - resources/js/profitability/PersonAssignmentsDialog.test.ts
  modified:
    - app/Profitability/Allocation/AllocationService.php
    - resources/js/profitability/OccupancyView.vue
    - resources/js/profitability/OccupancyView.test.ts
    - lang/en/profitability.php
    - lang/es/profitability.php
    - tests/Feature/Profitability/AuthorizationMatrixTest.php
    - tests/Feature/Profitability/PlanningAuthorizationMatrixTest.php
    - e2e/profitability-people.spec.ts
decisions:
  - "Per-person save shares the advisory lock key allocation:{memberId} with the project card via a private LOCK_PREFIX const and lock() helper; save() keeps its query order"
  - "Projects the caller cannot view are summed into other_months, never named (DC-1)"
  - "Spanish remove_helper ends 'Los meses pasados se conservan.' to match the existing assignments group tone"
metrics:
  duration: ~75 min
  completed: 2026-12-03
actuals:
  tokens: 50400
  tasks: 3
  commits: 3
plan_head_before: e136d84c
plan_head_after: 63cb5e9664e8d30e0e65c501b46dc3c79c6124d4
---

# Quick 261203-ftv: Per-person allocation editor in the Occupancy tab Summary

Clicking a person's name in Profitability > Occupancy opens a wide dialog with that person's planned hours per project and month (six-month window, same navigation as Occupancy), editable under the project card's rules, saved in one batched PUT through a new `AllocationService::saveForMember` that takes the same per-person advisory lock as the project card.

## What was built

**Task 1, backend (commit 5965316d)**
- `planning-person-allocations.php`: GET and PUT `profitability/organizations/{organization}/people/{memberId}/assignments`, web group, uuid constraints, read/write throttles, `check-organization-blocked` on the PUT (route canary green).
- `PersonAllocationsController`: one gate (canViewOccupancy, member of the organization, not a placeholder) that throws the same `ModelNotFoundException(Member, [id])` for every case. GET returns `months` (available/assigned), `projects` (viewable only, `can_edit` per project, `is_archived`), `other_months` (DC-1), `assignable_projects` (archived included, after the active ones) and `meta`. PUT first checks every uuid named in `cells[*].project_id` and `removed_project_ids[*]` (scoped to the organization, `canEditAllocations`) and answers 404 before `PersonAllocationRequest` is resolved. A value that is not a uuid is left to validation (422).
- `PersonAllocationRequest`: cells `{project_id, month, planned_seconds}`, `removed_project_ids`. The same bounds as AllocationRequest. A duplicate (project, month) pair or a project that is both edited and removed is a 422 (DC-6).
- `AllocationService::saveForMember`: lock first, then the projects, one read of the person's rows in the cell months, and availability. Each changed cell is checked against the month total after the whole save (DC-2). Changed past cells are rejected. All errors go into one ValidationException. Passing cells are written through the existing `write()`, and removed projects are cleared from the current month on.

**Task 2, frontend (commit 96246305)**
- `personAssignmentsApi.ts`: defensive parser, `usePersonAssignmentsQuery` (key inside `['profitability', orgId]`, 404 not retried, keepPreviousData), save mutation, `changedProjectCells`, `personCellErrorsFrom422`.
- `PersonAssignmentsDialog.vue` (DC-5, reka Dialog `sm:max-w-5xl`): local window, editable current and future cells for rows the caller may edit, read-only text for past months and other rows, the "Other projects" row, Total assigned with AllocationMeter and the red over state (icon and words), Available, Add project picker (archived projects badged, after the active ones), remove as a pending edit, edits that survive window moves, one save with a toast and a refresh, 422s mapped to their cells.
- `OccupancyView.vue`: a non-placeholder name is a `profitability-occupancy-open-person` button. A placeholder's name stays plain text. Closing returns focus to the button.

**Task 3, copy, matrix and e2e (commit 63cb5e96)**
- `occupancy.person` group in en/es with the same keys (ProfitabilityLangTest green).
- `AuthorizationMatrixTest::PLANNING_CONTROLLERS` now lists PersonAllocationsController (its own canary stays at 19). PlanningAuthorizationMatrixTest has PLANNERS rows for both routes, the body `person_allocation`, `assertCount(23, $names)`, `CoversClass(PersonAllocationsController)`, and a positive PM check: PA is listed as editable and PB appears only as `other_months['2027-03-01'] = 10 h`.
- e2e: "the owner changes a person's hours from the Occupancy tab". 999 h is blocked with the free-hours message, 12 h saves through PUT 204, and the Occupancy row shows 12 h.

## Task 1 behaviour to test map (tests/Feature/Profitability/PersonAllocationsTest.php)

| Behaviour bullet | test_ method(s) |
|------------------|-----------------|
| GET as Owner: one row per project with hours (window or from current month on), can_edit true; months carry available and assigned totals; other_months empty; assignable_projects lists every other project, archived ones with is_archived true after the active ones | test_owner_reads_every_project_row_month_totals_and_assignable_projects, test_rows_are_projects_with_hours_in_the_window_or_from_the_current_month_on |
| PUT as Owner on an archived project without hours: 204, row stored; next GET lists it with is_archived true and can_edit true | test_owner_saves_a_cell_on_an_archived_project_and_reads_it_back_as_an_editable_row |
| GET as PM of PA with person hours on unmanaged PB: PA by name with can_edit true; PB name and id absent, hours in other_months; assignable only managed projects not listed | test_project_manager_sees_unmanaged_projects_only_as_other_projects |
| GET as PM who is also account manager of client C: C's unmanaged project by name with can_edit false | test_project_manager_who_is_account_manager_sees_a_client_project_read_only |
| GET and PUT (even invalid body) as account manager without projects, core Manager, employee: plain 404, never 422; placeholder, foreign or unknown target member: plain 404 | test_other_scopes_get_404_even_with_an_invalid_body (data provider: 3 scopes), test_placeholder_foreign_and_unknown_members_get_404_even_with_an_invalid_body |
| PUT as PM naming an unmanaged, foreign or unknown project uuid: 404 before validation, nothing written, even with an invalid body; a cell on PA: 204 | test_project_manager_put_naming_a_project_they_may_not_edit_is_404_before_validation, test_project_manager_saves_a_cell_on_a_managed_project |
| PUT as Owner with project_id "not-a-uuid": 422 on cells.0.project_id, nothing written | test_project_id_that_is_not_a_uuid_answers_422 |
| PUT raising above free hours: exact message "Ana Employee has only 84 h free in Mar 2027. Assign 84 h or less."; exactly the free hours fit | test_raise_above_free_hours_is_rejected_with_the_free_hours_message |
| Full month: lower A by 10 h and raise B by 10 h in one body: 204 (DC-2); raising B alone: 422 | test_hours_move_between_projects_of_a_full_month_in_one_save, test_raising_one_project_alone_in_a_full_month_is_rejected |
| Lowering an over-allocated month: 204; changed past cell: 422 on cells.{i}.month with the past note; unchanged past cell: no-op | test_lowering_an_over_allocated_month_is_allowed, test_changed_past_cell_is_rejected_and_unchanged_past_cell_is_a_no_op |
| removed_project_ids deletes this person's rows from the current month on, keeps past rows, leaves other people's rows | test_removed_project_rows_from_the_current_month_on_are_deleted_and_past_rows_kept |
| One failing cell rolls back the whole save; the first pg_advisory_xact_lock (binding allocation:{memberId}) precedes the first project_allocations query | test_one_failing_cell_rolls_back_the_whole_save, test_lock_is_taken_before_any_allocation_is_read |
| A project both in cells and in removed_project_ids: 422; no money key in the payload; malformed ?from falls back to the current month | test_project_both_edited_and_removed_answers_422, test_payload_has_no_money_key, test_from_parameter_falls_back_to_the_current_month (plus test_the_same_project_and_month_twice_answers_422 for the duplicate pair rule) |

22 test methods, with a 3-row data provider on one of them.

## Gates

| Gate | Result |
|------|--------|
| php -l on every new/changed PHP file | pass |
| Pint (app/Profitability, tests/Feature/Profitability, lang files) | pass |
| PHPStan level 7, full app (worktree autoloader) | pass, no errors |
| PHPUnit tests/Unit/Profitability (ProfitabilityLangTest, ProfitabilityIsolationTest included) | pass, 175 tests |
| Route canary (exactly two profitability.people.allocations routes, CheckOrganizationBlocked on PUT) | pass |
| vitest resources/js/profitability | pass, 41 files / 541 tests |
| ESLint resources/js/profitability and e2e spec | pass |
| Prettier check resources/js/profitability/**, e2e spec | pass |
| vue-tsc (npm run type-check) | pass |
| playwright test --list e2e/profitability-people.spec.ts | 5 tests listed |
| Feature PHPUnit (PersonAllocationsTest, PlanningAuthorizationMatrixTest, AuthorizationMatrixTest, full Profitability suite) | PENDING CI (orchestrator) |
| Playwright e2e/profitability-people.spec.ts (5 tests) | PENDING CI (orchestrator) |

Expected CI Profitability PASS count: **164 (41 classes x 4)**, up from 160 (40 x 4), because PersonAllocationsTest is one new feature class.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 3 - Blocking] The dialog test id sits on an inner wrapper**
- **Found during:** Task 2
- **Issue:** `data-testid` on `DialogContent` falls through to reka's `DialogPortal`, which renders no element, so the dialog could not be found.
- **Fix:** an inner `<div data-testid="profitability-person-assignments-dialog">` wraps the dialog content.
- **Files:** resources/js/profitability/PersonAssignmentsDialog.vue
- **Commit:** 96246305

**2. [Rule 3 - Test harness] Opening the picker in happy-dom**
- **Found during:** Task 2
- **Issue:** in happy-dom, the Add project Combobox closes as soon as it opens when focus sits on another button of the dialog (the dialog auto-focuses its close button). A real click puts focus on the trigger first.
- **Fix:** the test helper `openPicker()` focuses the trigger before it opens the list, the same way a click does. The component did not change.
- **Commit:** 96246305

### Other notes
- The plan asked for a `common.window` key, but the panel shows the window with `windowLabel()`, like the Occupancy toolbar. The `occupancy.person.*` keys are used exactly as listed.
- The plan's Spanish `remove_helper` text was changed to end with "se conservan". This follows the plan's own instruction to match the tone of the existing `assignments` group.
- Besides the listed test ids, the panel adds a few more: `-close`, `-retry`, `-empty`, `-month`, `-name`, `-archived`, `-status`, `-add-project-trigger`, `-picker-empty`, `-general-error` and `-refetching`.
- No core file was touched, so `docs/m365/TOUCHED-CORE-FILES.md` did not change.

## Known Stubs

None.

## Threat Flags

None. The new endpoint is covered by T-ftv-01..08 in the plan's threat model, and every `mitigate` item is implemented and tested.

## Self-Check: PASSED

- FOUND: every file listed under key-files (created and modified)
- FOUND: commits 5965316d, 96246305 and 63cb5e96 are ancestors of HEAD
