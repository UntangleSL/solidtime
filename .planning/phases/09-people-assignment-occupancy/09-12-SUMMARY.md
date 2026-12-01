---
phase: 09-people-assignment-occupancy
plan: 12
subsystem: profitability-occupancy-ui
status: complete
tags: [occupancy, allocation-meter, vue, tanstack-query, hours-only, a11y, d-04, d-09, ui-d16, ui-d18, ui-d19, ui-d25]
requires:
  - "09-07: useProfitabilityProps labels (occupancy, common, admin), views with 'occupancy', readQueryParam/replaceQueryParam, monthWindow.ts"
  - "09-10: GET <organization_url>/views/occupancy?from=YYYY-MM payload (rows x 6 months, meta.from/months/current_month/today/kpi)"
  - "Phase 8: ProfitabilityPage eager *View.vue discovery, PeopleView patterns (toolbar teleport, CSS-grid table, StatCard strip, settingsHref)"
provides:
  - "resources/js/profitability/AllocationMeter.vue (props value, capacity, valueText, size 'sm'|'md'; one role=meter; test id profitability-allocation-meter)"
  - "resources/js/profitability/occupancyApi.ts (parseOccupancy, parseOccupancyRow, fetchOccupancy, useOccupancyQuery, cellStatus, overMonthCount, freeForSort, sortRows, OccupancySort)"
  - "resources/js/profitability/OccupancyView.vue: the Occupancy tab (test ids profitability-occupancy-view, -row, -cell, -kpi-over, -row-flag, -no-working-week, -set-in-settings, -loading, -error, -empty, -filter)"
affects:
  - "Dashboard card plan (reuses AllocationMeter with size md)"
  - "09-18 / e2e (Occupancy tab test ids)"
requirements-completed: [PEOP-05]
tech-stack:
  added: []
  patterns: ["view-local table model (computed rows x cells with status, text and meter text precomputed)", "sort falls back to name when the sorted month leaves the window"]
key-files:
  created:
    - resources/js/profitability/AllocationMeter.vue
    - resources/js/profitability/AllocationMeter.test.ts
    - resources/js/profitability/occupancyApi.ts
    - resources/js/profitability/occupancyApi.test.ts
    - resources/js/profitability/OccupancyView.vue
    - resources/js/profitability/OccupancyView.test.ts
  modified: []
decisions:
  - "AllocationMeter is unit-agnostic: aria-valuenow/valuemax are the raw value and capacity the caller passes (Occupancy passes seconds); the spoken figures come from aria-valuetext"
  - "cellStatus compares exact seconds (as the server does): over = assigned > available, full = equal, none = available 0 and assigned 0"
  - "The sort lives in a local ref (not useTableSortState/localStorage): a month sort is tied to a visible month and falls back to name when the window moves"
  - "Clicking the Person header restores name order; month headers sort by free hours descending, over people after full ones, no working week last, ties by name then member id"
  - "Owner/Admin detection for Settings links = profitability.views includes 'settings' (server-decided); PMs get the text only"
  - "settingsHref drops ?from= when jumping to Settings, otherwise it is PeopleView's function"
metrics:
  duration: "~25 min"
  completed: 2026-12-01
completed: 2026-12-01
estimate:
  tokens: 85000
  tasks: 3
actuals:
  tokens: 20700
  tasks: 3
  commits: 3
plan_head_before: 032774883d57965082d845c4b6d64afebdb65a96
plan_head_after: 71f813554673ad906b955e04704196096e0fd2e1
---

# Phase 9 Plan 12: Occupancy tab and AllocationMeter Summary

The Profitability page now has an Occupancy tab for Owner, Admin and every project manager. It shows six months per person with "assigned of available" hours, an accessible allocation meter, free or over hours in words, and logged hours for the current and past months. The tab uses the shared AllocationMeter, which the Dashboard card can reuse. It shows hours only, never money, and never lists projects.

## What was built

- **AllocationMeter.vue** (UI-D25): one `role="meter"` element (`aria-valuemin` 0, `aria-valuemax` capacity, `aria-valuenow` value, `aria-valuetext` from the caller).
  - The track is `h-1` (sm) or `h-2` (md) on `bg-quaternary`, scaled to max(value, capacity).
  - The fill is `bg-accent-400 dark:bg-accent-200` up to the capacity.
  - Above capacity, the meter adds a red `bg-red-700 dark:bg-red-400` portion and a 2px capacity tick (12px tall on sm, 16px on md).
  - Widths animate with `motion-safe:transition-[width] duration-200`.
  - Negative inputs read as 0. With zero capacity, any value fills the whole track red.
- **occupancyApi.ts**:
  - A defensive parser that drops malformed rows and months, keeps unknown figures null, and leaves missing meta empty.
  - `useOccupancyQuery(from)`, with key `['profitability', orgId, 'occupancy', from]`, `keepPreviousData`, and no `params` when `from` is null so the server picks its current month.
  - Pure helpers: `cellStatus` (`no_week`/`none`/`full`/`free`/`over`, exact seconds), `overMonthCount`, `freeForSort` and `sortRows`.
- **OccupancyView.vue** (discovered as `occupancy` from the file name; ProfitabilityPage is unchanged):
  - **Toolbar** (teleported like PeopleView): ghost ChevronLeft/ChevronRight move the window six months and write `?from=YYYY-MM`. The window label comes from `windowLabel(meta.months)`. "This month" appears only when the server's `current_month` is off-window. A 16px spinner shows while refetching.
  - **KPI strip**: four StatCards from `meta.kpi` (Available, Assigned, Free, People over-allocated), captioned "Figures for {first month}." When the over count is above 0, the over tile adds a red OctagonAlert.
  - **Table**: `role="table"` with aria-label "Occupancy", a sticky Person column and six `minmax(136px, 1fr)` month columns. The current-month header is semibold, with "(this month)" under it.
  - **Cells**: line 1 "assigned of available"; line 2 the meter (sm); line 3 the status (free in text-secondary, or a red OctagonAlert with "n h over" in 600 and a tooltip, "No free hours", or "No available hours"); line 4 "Logged {h}", only when `logged_seconds` is not null.
  - **No working week**: the cell shows only "No working week". A "Set in Settings" link (`?view=settings&member=<id>`) appears only when `views` includes `settings`.
  - **Person cell**: the name is truncated, with a `title`. A red 14px row flag (`role="img"`, focusable, aria-label and tooltip "Over-allocated in n months") appears when the person is over in any visible month. Placeholders get the "Former member" badge.
  - **Sorting**: month headers are buttons with the sort tooltip and set `aria-sort="descending"`. The Person header sets `aria-sort="ascending"` for the default name sort and restores that order when clicked.
  - **Filter**: a name filter (TextInput with a Search icon) appears for more than 10 people. When nothing matches, the view shows "No people match this filter." and a Show all button.
  - **States**: first load shows a `py-12` `aria-busy` spinner card and `--` in all KPI tiles. A load error shows a CircleAlert card with Try again (`refetch()`). The empty state has role-specific copy: the admin body plus a "Go to Settings" link, or the PM body without a link. A refetch keeps the previous rows. When nobody is over, the over tile shows 0 with no icon.

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 | 789b1398 | feat(09-12): occupancy tab and allocation meter, end to end |
| 2 | 575d2139 | feat(09-12): occupancy sorting, filter and over-allocation flags |
| 3 | 71f81355 | feat(09-12): occupancy view states |

## Gates

- **Gate F (after each task):**
  - vitest passed on the plan specs: AllocationMeter 8, occupancyApi 15, OccupancyView 21.
  - `eslint` and `prettier --check` were clean on the six files.
  - `npm run type-check` (vue-tsc) and `npx tsc --noEmit` reported no errors.
- **Final run:** `npx vitest run resources/js/profitability` passed 29 files and 347 tests.
- **Tracer gate (Task 1):** the verify passed on the committed state, so execution continued.
- **Acceptance greps:**
  - `role="meter"` in AllocationMeter: 1.
  - `profitability-occupancy-view`: 1.
  - `aria-sort`: 2.
  - `export function sortRows`: 1.
  - `set_in_settings`: 1.
  - `empty_body_admin|empty_body_pm`: 2.
  - `aria-busy`: 1.
  - `it(` in OccupancyView.test.ts: 21.
- **Prohibitions:** the diff from base 03277488 does not touch `ProfitabilityPage.vue`, `BudgetMeter.vue` or `resources/js/packages/ui`. There are no `console.*` calls and no raw hex.
- **Playwright / wave CI:** PENDING CI (orchestrator). This plan adds no PHP and no e2e spec.

## Deviations from Plan

No change in behaviour. Notes:

- **Sort state:** the sort is held in a local ref instead of `useTableSortState`. That helper persists to localStorage, and a saved month sort would point at a month outside the next window. Both the default name sort and the month sort match the plan.
- **AllocationMeter ARIA values:** the plan says `aria-valuemax` is the capacity and `aria-valuenow` is the value. These are the raw props, which Occupancy passes in seconds. The readable figures are in `aria-valuetext`. BudgetMeter uses decimal hours here instead, so the Dashboard card plan may want to pass hours if it prefers that.
- **Error state:** it replaces the KPI strip and the table, as PeopleView does. The toolbar stays.

## Known Stubs

None.

## Threat Flags

None. T-09-31 is mitigated: the view renders only hours fields from the payload, and a spec asserts that no amount, cost, margin, revenue, rate or currency symbol appears. T-09-SC: no packages were installed.

## Self-Check: PASSED

- FOUND: resources/js/profitability/AllocationMeter.vue, AllocationMeter.test.ts, occupancyApi.ts, occupancyApi.test.ts, OccupancyView.vue, OccupancyView.test.ts
- FOUND commits: 789b1398, 575d2139, 71f81355 (ancestors of HEAD); `git rev-list --count 03277488..HEAD` = 3 before the SUMMARY commit
