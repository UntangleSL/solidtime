---
phase: quick-261203-jh7
plan: "01"
subsystem: profitability / occupancy
tags: [occupancy, month-window, owner-request, phase-9-follow-up]
status: complete
requires:
  - Phase 9 OccupancyViewController, OccupancyService, OccupancyView, monthWindow.ts
  - quick-261203-ftv PersonAssignmentsDialog (kept on its six-month window)
provides:
  - "Query parameter months=1|3|6|12 on profitability.views.occupancy (default 3, other values 422); meta.window_months"
  - "monthWindow.windowMonths(from, size = WINDOW_SIZE)"
  - "occupancyApi: OCCUPANCY_WINDOW_LENGTHS, DEFAULT_OCCUPANCY_WINDOW_LENGTH, parseWindowLength, readStoredWindowLength, storeWindowLength, occupancyParams"
  - "Months select in the Occupancy toolbar (localStorage profitability.occupancy.months + ?months=)"
  - "lang keys occupancy.window_length, occupancy.window_length_option, occupancy.window_length_option_one (en, es)"
affects:
  - resources/js/profitability/OccupancyView.vue (toolbar, query key gains months)
  - tests/Feature/Profitability/OccupancyViewTest.php (default now 3 months)
requirements-completed: []
tech-stack:
  added: []
  patterns:
    - "Access check (404) before query validation (422), so outsiders learn nothing from a bad months value"
    - "Viewer preference: URL first, then localStorage (try/catch), then default"
key-files:
  created: []
  modified:
    - app/Profitability/Http/Controllers/OccupancyViewController.php
    - resources/js/profitability/monthWindow.ts
    - resources/js/profitability/occupancyApi.ts
    - resources/js/profitability/OccupancyView.vue
    - resources/js/profitability/OccupancyView.test.ts
    - resources/js/profitability/occupancyApi.test.ts
    - resources/js/profitability/monthWindow.test.ts
    - tests/Feature/Profitability/OccupancyViewTest.php
    - lang/en/profitability.php
    - lang/es/profitability.php
decisions:
  - "Occupancy window length is 1, 3, 6 or 12 months, default 3; ?months= wins over the stored choice"
  - "Changing the length keeps the window start; arrows step by the chosen length"
  - "The assignments card and the person dialog stay on six months (WINDOW_SIZE)"
completed: 2026-12-03
plan_head_before: 62a1d1c9
plan_head_after: 8caabf2b
actuals:
  tokens: 11800
  tasks: 1
  commits: 1
---

# Quick 261203-jh7: Occupancy window length selectable, default 3 months

The Occupancy tab now shows 3 months by default. A "Months" select in its toolbar offers 1, 3, 6 or 12. The server accepts `months` from the same whitelist and returns exactly that many months.

## What was built

**Backend** (`OccupancyViewController`)
- Optional `months` query parameter: `sometimes|integer|in:1,3,6,12`, default 3. Any other value is a 422 on `months`. Validation runs after the access check, so anyone without Occupancy access still gets the plain 404.
- Builds that many months from `from` (the first month is always present, which is also what makes PHPStan's `non-empty-list` contract hold). KPIs stay on the first month.
- `meta.window_months` added to the response.

**Frontend**
- `monthWindow.ts`: `windowMonths(from, size = WINDOW_SIZE)`. `WINDOW_SIZE` stays 6, so `ProjectAssignmentsCard` and `PersonAssignmentsDialog` behave as before.
- `occupancyApi.ts`: window-length constants and helpers (parse, read/store in localStorage, both wrapped in try/catch). `fetchOccupancy` always sends `months` and sends `from` only when it is set. The query key is now `['profitability', orgId, 'occupancy', from, months]`, which still matches the `['profitability', orgId]` invalidation prefix. `meta.window_months` is parsed.
- `OccupancyView.vue`: `Select` in the toolbar before the arrows (`aria-label` "Months", options "1 month", "3 months", "6 months", "12 months"). The initial value comes from a valid `?months=` first, then localStorage `profitability.occupancy.months`, then 3. A change is stored and mirrored to `?months=` with replaceState. The arrows move by the chosen length. The grid has one column per month the server sent. A month sort that leaves the window falls back to name order (existing rule, unchanged). The Settings link drops `months` the same way it drops `from`.
- Lang: `occupancy.window_length` (Months / Meses), `occupancy.window_length_option` (:count months / :count meses), `occupancy.window_length_option_one` (1 month / 1 mes). The `t()` helper has no plural support, so the singular is its own key, as the plan allowed.

## Commits

| Commit | Subject |
|--------|---------|
| 8caabf2b | feat(quick-261203-jh7): selectable Occupancy window length, default 3 months |

## Gates

| Gate | Result |
|------|--------|
| `npx vitest run resources/js/profitability` | 41 files, 561 tests passed |
| `npx eslint resources/js/profitability` | clean |
| `npx prettier --check resources/js/profitability` | clean |
| `npm run type-check` (vue-tsc) | clean |
| Pint (touched PHP files) | passed |
| PHPStan full app (worktree-first autoload) | No errors (after one fix, see Deviations) |
| PHPUnit `tests/Unit/Profitability` (DB-free, incl. ProfitabilityLangTest) | 175 tests OK |
| Feature PHPUnit (`OccupancyViewTest`, Postgres) | PENDING CI (orchestrator) |
| Playwright | PENDING CI (orchestrator); `e2e/profitability-people.spec.ts` only checks the current month and the person dialog, so the 3-month default does not affect it |

## Deviations from Plan

1. **[Rule 1 - Bug] PHPStan `non-empty-list` on `OccupancyService::forWindow()`.** Once the loop length became a variable, PHPStan could no longer prove the month list was non-empty. The fix seeds the list with the first month and loops from 1. No behaviour change. Found during: Task 1. Commit: 8caabf2b.
2. **`windowLabel` keeps its `windowLabel(months)` signature.** The plan's artifact list names `windowLabel(from, size)`. The existing function already takes the month list and labels any length, and the card and the dialog call it that way. Changing the signature would have touched files outside this plan, so it stays as is. New tests cover 1-, 3- and 12-month labels.
3. **Changing the length keeps the current start.** When no `?from=` is set, the request carries only `months`, and the server starts at its current month. The vitest expectation reflects this.
4. **Extra 422 cases and a 404-before-422 test.** Beyond the plan's default/12/5 tests, the feature tests also cover 1 and 6 months, `0`, `24`, `-3`, `6.5` and `many`, plus an outsider sending `months=5` and getting 404. The client parser rejects `06`, matching the server's string comparison.

## Known Stubs

None.

## Threat Flags

None. T-261203-jh7-01 is mitigated by the 1/3/6/12 whitelist (the loop runs at most 12 times). No new data is exposed.

## Self-Check: PASSED

- FOUND: all 10 modified files listed in key-files
- FOUND: commit 8caabf2b on HEAD
- `grep -c "WINDOW_MONTHS = 6" app/Profitability/Http/Controllers/OccupancyViewController.php` prints 0
