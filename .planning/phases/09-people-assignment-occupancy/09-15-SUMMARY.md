---
phase: 09-people-assignment-occupancy
plan: 15
subsystem: profitability-occupancy
status: complete
tags: [dashboard, my-assignments, days-off, employee, hours-only, core-seam]
requires:
  - "09-07: workPlanning shared prop (enabled, urls.my_assignments, urls.days_off, labels.my_assignments, labels.days_off)"
  - "09-10: GET {org}/me/assignments (MyAssignmentsController::show)"
  - "09-12: AllocationMeter.vue"
  - "09-14: DaysOffDialog.vue (self mode; saves invalidate ['profitability', orgId])"
provides:
  - "resources/js/profitability/myAssignmentsApi.ts (parseMyAssignments, useMyAssignmentsQuery, remainingSeconds, overSeconds, totals, sortProjects, myAssignmentsQueryKey)"
  - "resources/js/profitability/MyAssignmentsCard.vue (Dashboard row, data-testid profitability-my-assignments-card)"
  - "Core seam in resources/js/Pages/Dashboard.vue (one import, one element)"
affects: [09-17, 09-18]
requirements-completed: [PEOP-06]
tech-stack:
  added: []
  patterns: ["fork card owns its Dashboard MainContainer row and renders nothing when hidden", "dialog mounted on first use so the Dashboard asks nothing about days off until then"]
key-files:
  created:
    - resources/js/profitability/myAssignmentsApi.ts
    - resources/js/profitability/myAssignmentsApi.test.ts
    - resources/js/profitability/MyAssignmentsCard.vue
    - resources/js/profitability/MyAssignmentsCard.test.ts
  modified:
    - resources/js/Pages/Dashboard.vue
decisions:
  - "The total row's remaining is the sum of each row's remaining (hours logged over one project never cover another); the total row shows no over figure"
  - "An over row replaces the remaining value with the amber TriangleAlert + 'n h over' in 600 (the focal cell); the meter shows the red over portion"
  - "The error state shows only when there is no data: a failed background refetch (for example after a days-off save) keeps the figures on screen"
  - "DaysOffDialog is mounted on the first 'Manage days off' click, because its days-off query is enabled whenever its URL exists"
  - "'Manage days off' is a button styled as an accent link (it opens a dialog, not a page); focus returns to it on close"
  - "Below md the header row follows the same grid as the rows, so the stacked values keep their column labels above them"
completed: 2026-12-01
metrics:
  duration: "~25 min"
  completed: 2026-12-01
estimate:
  tokens: 60000
  tasks: 2
actuals:
  tokens: 10300
  tasks: 2
  commits: 2
plan_head_before: f29f91cdf872e376c63a50ba7b65474c0dd43e7e
plan_head_after: f65e0e34976806dd2e9e3d5e28de8b27ffe36372
---

# Phase 9 Plan 15: My assignments card on the Dashboard Summary

Every member's Dashboard now has a full-width "My assignments" row between the card grid and This week. It lists the projects assigned to them this month with assigned, logged and remaining hours, a compact meter per project, a total row, the days-off count and a "Manage days off" link that opens "My days off". It shows hours only, never money, and hides itself when workPlanning is off or the endpoint answers 404.

## What was built

- **`myAssignmentsApi.ts`**
  - `parseMyAssignments`: a defensive parser of the 09-10 payload. It needs a `YYYY-MM-DD` month and a project list. It drops rows without an id or name, reads unknown figures as 0, turns an empty colour into null and keeps only the five known project keys, so no money key can pass.
  - `sortProjects`: assigned hours descending, then name (case-insensitive), then id. The server already sorts this way; the client keeps the order stable.
  - `useMyAssignmentsQuery()`: the URL comes from `workPlanning.urls.my_assignments` and is used only when `workPlanning.enabled` is true. The key is `['profitability', orgId, 'my-assignments']`. A 404 is never retried, any other error is retried once, and `staleTime` is 30 s.
  - Pure math: `remainingSeconds` = `max(assigned - logged, 0)`, `overSeconds` = `max(logged - assigned, 0)`, and `totals` (assigned, logged, and the sum of each row's remaining).
- **`MyAssignmentsCard.vue`** (UI-SPEC Surface 5)
  - The root is the card's own `MainContainer` (`pt-3 sm:pt-5 pb-4 sm:pb-6 border-b border-default-background-separator`, `data-testid="profitability-my-assignments-card"`). It renders only when the URL exists and the query did not end in 404, so no empty Dashboard row is left.
  - Inside is a `DashboardCard` titled "My assignments" with the `CalendarClock` icon, and a 12px month caption (`MMM YYYY`).
  - The `role="table"` (aria-label "My assignments") has a 12px text-tertiary header row (Project, Assigned, Logged, Remaining). Each row has:
    - a 12px colour dot (ProjectShow markup) and the project name as plain text (truncated, with `title`);
    - assigned and logged hours;
    - remaining in 600 with a 96px `AllocationMeter` `size="sm"` (logged against assigned, valuetext "Logged 12 h of 40 h").
  - When logged exceeds assigned, the remaining cell shows an amber `TriangleAlert` and "n h over" (`text-amber-800 dark:text-amber-400`), and the meter adds its red over portion.
  - The total row is in 600. Below `md` each row stacks: the name, then the three values inline, then the meter under remaining.
  - States: a `LoadingSpinner` in `h-40`; an error line with a ghost "Try again" (`refetch()`), shown only when there is no data; a compact `py-6` empty state ("No hours assigned to you in Mar 2027" plus the body) that keeps the footer.
  - Footer (`border-t`, `py-3`, 13px): "Days off this month: n" on the left. On the right, an accent `CalendarOff` "Manage days off" button opens `DaysOffDialog` with `mode="self"`. The dialog is mounted on first use, and focus returns to the link on close. The dialog's saves invalidate `['profitability', orgId]`, which refetches the card and updates the count.
  - Every string comes through `t()` from `workPlanning.labels` (`my_assignments.*`). No `console.*`, and no edits under `packages/ui` or `Components/Dashboard`.
- **`Pages/Dashboard.vue`**: one import (`MyAssignmentsCard`) and one `<MyAssignmentsCard />` element between the card-grid `MainContainer` and the `ThisWeekOverview` container. The ledger row is owned by 09-17.

## Tests

- **`myAssignmentsApi.test.ts`** (9 tests): parsing the exact payload; null for a malformed body; dropping malformed rows with the defaults; no money key in parsed rows; sort order; remaining; over; totals (one over row does not reduce another's remaining); the query key prefix.
- **`MyAssignmentsCard.test.ts`** (12 tests):
  - rows, month caption, column headers and the total row from a mocked GET;
  - remaining is the 600 value, and the compact meter carries value, max and valuetext;
  - an over row shows the amber icon, "5 h over" and the red over portion of the meter;
  - nothing renders and nothing is requested when workPlanning is disabled;
  - nothing renders on a 404, which is not retried;
  - loading spinner, then the error line with Try again, which recovers;
  - no amount, cost, margin or currency text;
  - the count, and the link opening the real `DaysOffDialog` in self mode (no days-off GET before the click);
  - closing the dialog returns focus to the link;
  - adding days off through the dialog (POST to the self URL) refetches the card, and the count goes from 3 to 4;
  - the empty state keeps the footer;
  - a failed background refetch keeps the rows.

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 | a3160592 | feat(09-15): my assignments card on the Dashboard, end to end |
| 2 | f65e0e34 | feat(09-15): manage days off from the Dashboard card |

## Gates

- **Gate F, Task 1:** vitest on both specs (16 passed), eslint, prettier --check, `npm run type-check` (vue-tsc) and `npx tsc --noEmit` all passed.
- **Tracer gate (Task 1):** the specs were re-run on the committed state and passed, so execution continued.
- **Gate F, Task 2:** card spec (12 passed, no Vue warnings), eslint, prettier, vue-tsc and tsc all passed. `npx vitest run resources/js/profitability`: 39 files and 500 tests passed.
- **Acceptance greps:**
  - Dashboard diff against `origin/feature/m365-integration` has 2 added lines.
  - `profitability-my-assignments-card` appears 1 time in the card, and `useWorkPlanningProps` 2 times.
  - There is no diff under `resources/js/Components/Dashboard` or `resources/js/packages/ui`.
  - `DaysOffDialog` appears 2 times, `mode="self"` 1 time, and the card spec has 12 tests.
- **Playwright (`e2e/dashboard.spec.ts`, `e2e/profitability-access.spec.ts`):** PENDING CI (orchestrator). The card's texts are "My assignments", "Project", "Assigned", "Logged", "Remaining", "Total", "Days off this month: n" and "Manage days off". None of them matches an existing unscoped `getByText`/`getByRole` in those specs ("Recent Time Entries", "Last 7 Days", "Activity Graph", "Team Activity", "This Week", "Duration", "Cost", "Spent Time", "Billable Time", "Billable Amount", the "Time"/"Profitability" links).

## Deviations from Plan

None. The plan was executed as written. The choices that the plan left open are listed under `decisions` in the frontmatter: the total row's remaining, mounting the dialog on first click, and showing the error only when there is no data.

## Known Stubs

None.

## Threat Flags

None. The card reads only the caller's own endpoint (T-09-34). Project names are plain text, not links. Both specs assert that no money text appears.

## Self-Check: PASSED

- FOUND: resources/js/profitability/myAssignmentsApi.ts, myAssignmentsApi.test.ts, MyAssignmentsCard.vue, MyAssignmentsCard.test.ts
- FOUND: a3160592, f65e0e34 (ancestors of HEAD)
