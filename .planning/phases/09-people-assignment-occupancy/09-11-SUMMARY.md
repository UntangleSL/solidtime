---
phase: 09-people-assignment-occupancy
plan: 11
subsystem: profitability-frontend
status: complete
tags: [vue, tanstack-query, assignments, over-allocation, project-page, ui-d14, ui-d15, ui-d19, ui-d26]
requires:
  - "09-07: useProfitabilityProps().project.assignments_url, labels groups assignments/common, monthWindow.ts"
  - "09-08: GET/PUT <assignments_url> payload contract and 422 keys cells.{i}.*"
provides:
  - "resources/js/profitability/assignmentsApi.ts: parseAssignments, fetchAssignments, useProjectAssignmentsQuery, saveAssignments, useSaveAssignments, cellErrorsFrom422, isNotFound re-export"
  - "resources/js/profitability/assignmentsMath.ts: ALLOCATION_STEP_SECONDS, planCheck, freeSeconds, ceilingSeconds, isRaised, cellError, cellKey, changedCells, unsavedCount, monthTotals, rowTotal"
  - "resources/js/profitability/ProjectAssignmentsCard.vue (test ids profitability-assignments-card, -plan-check, -cell, -cell-error, -add-person)"
  - "Core seam in resources/js/Pages/ProjectShow.vue: one import, one element under ProjectSummaryCard"
affects:
  - "09-17 (ledger row for the ProjectShow.vue seam)"
  - "09-18 (owner UAT of the card, Playwright on the project page)"
requirements-completed: [PEOP-01, PEOP-02]
tech-stack:
  added: []
  patterns:
    - "typed values kept in a separate edits map keyed member|month, so window moves and refetches never overwrite them"
    - "availability cached across windows so the Save gate covers cells that are no longer visible"
    - "server 422 messages mapped back to the sent cells by index"
key-files:
  created:
    - resources/js/profitability/assignmentsApi.ts
    - resources/js/profitability/assignmentsApi.test.ts
    - resources/js/profitability/assignmentsMath.ts
    - resources/js/profitability/assignmentsMath.test.ts
    - resources/js/profitability/ProjectAssignmentsCard.vue
    - resources/js/profitability/ProjectAssignmentsCard.test.ts
  modified:
    - resources/js/Pages/ProjectShow.vue
decisions:
  - "useProjectAssignmentsQuery takes (url, projectId, from); key ['profitability', orgId, 'assignments', projectId, from] (UI-D27 key plus the window)"
  - "cellErrorsFrom422(error, sentCells) returns {cells, general} or null: cell messages by cellKey, any other field (removed_member_ids, cells, message) as one general line in the footer"
  - "A server cell error blocks Save until that cell is changed again (same 'Fix the highlighted months' reason)"
  - "Removing a person added in the same edit just drops the row and its edits (no removed_member_ids entry); removed persisted people stay visible with a struck-through name and cleared current/future cells"
  - "'This month' clears ?assign_from (the default window); the arrows write it"
  - "After a 204 the card awaits the profitability invalidation before leaving edit mode, so the saved values do not flicker"
completed: 2026-12-01
duration: ~45 min
actuals:
  tokens: 27200
  tasks: 3
  commits: 6
plan_head_before: 032774883d57965082d845c4b6d64afebdb65a96
plan_head_after: edd29449a6c3afca541d77a73cf298d49d68dc5a
---

# Phase 9 Plan 11: Team assignments card on the project page Summary

Project managers of a project, Owners and Admins now get a "Team assignments" card under the contract card. It shows six months of hours per person and a plan check per month, and it edits in place. The editor shows each person's free hours live, blocks a raise above them with the same message the server sends, and saves every change in one request.

## What was built

- **assignmentsApi.ts**
  - Defensive parser of the 09-08 contract. Malformed people and candidates are dropped. `months: {}` and `[]` both mean "no rows". `null` availability and `null` plan months are kept.
  - `fetchAssignments(url, from)` sends `?from` only when it is set.
  - `useProjectAssignmentsQuery` uses `keepPreviousData`, does not retry a 404 and is disabled without a URL.
  - `useSaveAssignments` (one PUT) and `cellErrorsFrom422`.
- **assignmentsMath.ts** mirrors `AllocationRules` exactly:
  - A raise must fit in exact seconds.
  - Keeping or lowering a cell is always allowed.
  - `null` availability counts as 0.
  - The ceiling is floored to 1800 s, and a 0 ceiling gives the "no free hours" copy.
  - Also covers the plan check, changed cells, the unsaved count and the totals.
- **ProjectAssignmentsCard.vue**
  - Renders nothing without `assignments_url` or on a 404.
  - States: loading (160 px spinner), error (with Try again), empty (Assign people), refetch (16 px spinner next to the window label).
  - Month navigation is stored in `?assign_from`. The "This month" button appears only when the window does not start at the server's current month.
  - Read-only grid: Person (name truncated with `title`, "Former member" badge), six month columns (the current month is bold with "(this month)"), Total, and the Assigned, Planned and Plan check foot rows, plus the plan caption.
  - Edit mode:
    - Current and future months become 0.5 h `NumberField` inputs that select their content on focus. Past months stay read-only, with a note.
    - Each input shows a live free-hours caption ("n h free", or a red `OctagonAlert` "n h over").
    - A `FieldError` appears on a raised cell that goes over the free hours.
    - The footer shows "Unsaved changes: n", or the reason when Save is disabled, plus Discard and Save.
    - The "Add person" combobox lists members only. The new row's first input gets focus.
    - The Trash2 button removes a person. Enter moves down to the next row. Focus returns to "Edit assignments" after Save or Discard.
- **ProjectShow.vue:** exactly one import and one `<ProjectAssignmentsCard :project-id="projectId" />` element (2 added lines against the base).

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 (tracer) | 8918609d | feat(09-11): team assignments card, read-only, end to end |
| 2 (RED) | d57a4b00 | test(09-11): failing assignments grid math |
| 2 (GREEN) | ff356a49 | feat(09-11): assignments grid math mirroring the server rule |
| 2 (fix) | 27113a97 | test(09-11): type the grid math fixture rows for vue-tsc |
| 2 | 325e28bb | feat(09-11): assignment editing with the free-hours rule and batched save |
| 3 | edd29449 | feat(09-11): add and remove people in the assignments grid |

## Gates

- **Gate F, after every task:**
  - vitest passed on the plan specs: assignmentsApi 9, assignmentsMath 13 and ProjectAssignmentsCard 29 tests.
  - eslint and `prettier --check` were clean on all plan files.
  - `npm run type-check` (vue-tsc) exited 0, and `npx tsc --noEmit` exited 0.
- **Final:** `npx vitest run resources/js/profitability` passed: 29 files, 354 tests.
- **Tracer gate (Task 1):** the verify passed on the committed state before expansion.
- **Acceptance greps:**
  - ProjectShow diff added lines: 2.
  - `profitability-assignments-card`: 1. `assign_from`: 2.
  - The four math exports: 4.
  - `dayjs()` in the card and the math: 0. `isPastMonth` in the card: 2.
  - amount/cost/margin in the card: 0.
  - `removed_member_ids` present (card 1, api 2). `profitability-assignments-add-person`: 1.
  - Card spec `it(`: 29.
  - No diff under `resources/js/packages/ui`.
- **Playwright and the wave CI:** PENDING CI (orchestrator). The card is scoped under its own `data-testid`. In existing e2e flows nobody is assigned, so the card shows its empty state and no `role="row"` exists that an unscoped `getByRole('row').first()` (project-members.spec) could hit.

## TDD Gate Compliance

- RED: d57a4b00. The spec failed because `./assignmentsMath` did not exist.
- GREEN: ff356a49 passed all 13 math tests.
- After GREEN, vue-tsc flagged a union-typed fixture in the RED spec. 27113a97 types it. There was no behaviour change.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 3 - Blocking] vue-tsc error in the RED spec fixture**
- **Found during:** Task 2 GREEN gate.
- **Issue:** the `rows` fixture in `assignmentsMath.test.ts` inferred a union with optional `undefined` keys, which is not assignable to `Record<string, number>`.
- **Fix:** typed the fixture `Record<string, number>[]`.
- **Commit:** 27113a97

### Notes (no behaviour change against the plan)

- `useProjectAssignmentsQuery` also takes `projectId` (the plan listed `(url, from)`), because the plan's own query key includes the project id.
- `cellErrorsFrom422` takes the sent cells as a second argument (the plan says "using the sent cells") and also returns a `general` message for non-cell 422 keys.
- A cell carrying a server 422 message keeps Save disabled until that cell is edited. The footer shows the same disabled reason.
- Removed people stay visible (name struck through, current and future cells cleared) until Save or Discard.

## Known Stubs

None. The card reads and writes the live 09-08 endpoint.

## Threat Flags

None. T-09-29: the card exists only with the server-shared URL and a 200, and a 404 renders nothing. T-09-30: names render only through text interpolation with a `title` attribute; there is no `v-html`. T-09-SC: no package was installed.

## Self-Check: PASSED

- FOUND: resources/js/profitability/assignmentsApi.ts, assignmentsApi.test.ts, assignmentsMath.ts, assignmentsMath.test.ts, ProjectAssignmentsCard.vue, ProjectAssignmentsCard.test.ts; resources/js/Pages/ProjectShow.vue modified
- FOUND commits (ancestors of HEAD): 8918609d, d57a4b00, ff356a49, 27113a97, 325e28bb, edd29449
