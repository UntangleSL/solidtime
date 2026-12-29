---
phase: 10-people-groups-no-minimum
plan: 02
subsystem: profitability
tags: [no-minimum, working-week, occupancy, assignments, dashboard, e2e]
status: complete
requires:
  - 10-01 (no_minimum beside every available_seconds, dated rows without minimum hours, label keys)
provides:
  - The "No minimum hours" checkbox and history rows of the person dialog
  - Client allocation check without a ceiling in months without minimum hours
  - Texts for people without minimum hours in Settings, Occupancy, People, Dashboard and the close dialog
  - e2e/profitability-people.spec.ts case "a person without minimum hours is planned without a limit" (not yet run)
affects: [10-05]
requirements: [FLEX-01, FLEX-02, FLEX-03]
tech-stack:
  added: []
  patterns: ["the flag alone lifts the ceiling; the text needs the flag and null available hours"]
key-files:
  created: []
  modified:
    - resources/js/profitability/PersonSettingsDialog.vue
    - resources/js/profitability/PeopleSettingsCard.vue
    - resources/js/profitability/settingsApi.ts
    - resources/js/profitability/assignmentsMath.ts
    - resources/js/profitability/occupancyApi.ts
    - resources/js/profitability/OccupancyView.vue
    - resources/js/profitability/PersonAssignmentsDialog.vue
    - resources/js/profitability/ProjectAssignmentsCard.vue
    - resources/js/profitability/CloseMonthDialog.vue
    - resources/js/profitability/MyAssignmentsCard.vue
    - resources/js/profitability/PeopleView.vue
    - e2e/profitability-people.spec.ts
decisions:
  - "A mixed month shows its free hours while there are some; once they are used up it says No minimum hours, not No free hours or over"
  - "The empty states of Occupancy and People no longer appear when somebody has no minimum hours: there is nothing to set for them"
  - "A past Occupancy month without minimum hours says so where the missing hours would be"
metrics:
  completed: 2026-12-29
  duration: "about 10 min (first task commit 20:29, last check 20:36)"
actuals:
  tokens: 11562
  tasks: 2
  commits: 2
plan_head_before: 107e09a0933a22cef42512047ef475afb18a77b1
plan_head_after: 8d0675757121725d74a073170583e78df7395da2
---

# Phase 10 Plan 02: Screens of people without minimum hours Summary

A checkbox in the person dialog marks a person as having no minimum hours from a date. From then on their hours are planned without a limit, and every screen says "No minimum hours" instead of a limit, a missing figure or "ask an Admin".

`commits: 2` counts this plan's commits only. The range between the two heads holds 5, because plans 10-03 and 10-04 were committed from the same checkout in between.

## What changed

- **Settings, person dialog:** checked, it hides hours and target and sends only `{ effective_from, no_minimum: true }`. Unchecked, it sends today's body plus `no_minimum: false`. History rows read "No minimum hours", or "No minimum hours · 30 h" with reference hours. A null target reads "--".
- **Settings, People table:** "No minimum hours" in Working week and "--" in Target, without the "Not set" warning.
- **Planning (project card and Occupancy dialog):** no ceiling, no message and no "over" state in a month with the flag.
- **Occupancy:** planned and logged hours with "No minimum hours"; no %, meter, missing hours or Settings link. Such months never count for the row flag.
- **Mixed month:** available, missing and logged hours as before; only the ceiling and the "over" state go.
- **People:** "No minimum hours" in Available and Chargeability, without "Set in Settings".
- **Dashboard card and close dialog:** "No minimum hours" in the footer, and its own notice in the dialog. Closing works as before.

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 | `f85ada8d` | feat(10-02): mark a person as having no minimum hours |
| 2 | `8d067575` | feat(10-02): no minimum hours in planning, occupancy and closing |

## Checks

| Check | Result |
|-------|--------|
| `npx vitest run resources/js/profitability` | Pass: 52 files, 795 tests |
| `npm run type-check` | Pass |
| `npm run lint` | Pass: 0 errors, 76 warnings, none in `resources/js/profitability` |
| `npm run format:check` | Pass |
| Strict `tsc` on the Playwright spec (the project's tsconfig leaves `e2e/` out) | Pass |
| Playwright, new case in `e2e/profitability-people.spec.ts` | PENDING CI (orchestrator): it is listed by Playwright, never run |
| 375 px and 1280 px, light and dark | NOT DONE: the spec has no screenshot helpers and no server was started. Only existing theme tokens and wrapping rows were used |

## Deviations from Plan

**1. [Rule 1 - Bug] False empty states.** With nobody but people without minimum hours, Occupancy and People showed "Set each person's working week in Settings". Both now list the people. Files: `OccupancyView.vue`, `PeopleView.vue`. Commit `8d067575`.

**2. Tests and code share one commit per task.** The plan names one commit per task, so there is no separate failing-test commit.

## Known Stubs

None. `monthReviewApi.ts` reads the flag, as the plan lists, but no screen uses it yet.

## Open

- The browser case and the visual check at both widths, in light and dark.

## Self-Check: PASSED

Both commits are ancestors of HEAD and the listed files exist.
