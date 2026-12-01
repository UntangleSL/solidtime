---
phase: 09-people-assignment-occupancy
plan: 03
subsystem: profitability-copy
status: complete
tags: [lang, i18n, copy, profitability, people-view, d-08, d-13]
requires: []
provides:
  - "lang/en|es/profitability.php: tabs.occupancy, common.previous_months|next_months|this_month|window"
  - "lang groups assignments, occupancy, my_assignments, days_off, admin.calendars, admin.days_off"
  - "server 422 copy: assignments.over_error|no_free_error, admin.calendars.errors.duplicate_name|duplicate_date, days_off.errors.end_before_start|no_working_days|already_marked"
  - "admin.people.kpi.absence_hours_caption, admin.people.columns.absence_tooltip"
  - "D-08 rewrite of admin.settings.dialog.work_week_helper, admin.settings.absence_helper, admin.settings.absence_empty"
affects: [09-06, 09-08, 09-09, all Phase 9 Vue surfaces, ShareProfitabilityInertiaData label tree]
requirements-completed: [PEOP-01, PEOP-02, PEOP-03, PEOP-04, PEOP-05, PEOP-06]
tech-stack:
  added: []
  patterns: ["single lang inventory written in wave 1; later plans only read keys"]
key-files:
  created: []
  modified:
    - lang/en/profitability.php
    - lang/es/profitability.php
    - tests/Unit/Profitability/ProfitabilityLangTest.php
    - resources/js/profitability/PeopleView.vue
    - resources/js/profitability/PeopleView.test.ts
    - resources/js/profitability/AbsenceProjectsCard.vue
    - resources/js/profitability/AbsenceProjectsCard.test.ts
decisions:
  - "Both new People-view keys (absence_hours_caption, absence_tooltip) were added in Task 1 with the rest of the inventory; Task 2 only rewrote the three D-08 values and wired the UI"
  - "Count floor of the parity test raised from 180 to 420 (flattened count is 427)"
metrics:
  duration: "~25 min"
  completed: 2026-12-01
actuals:
  tokens: 9900
  tasks: 2
  commits: 2
plan_head_before: ec9b94fa61fc4953d283d0579292780ee074249d
plan_head_after: 8194e5b73fd2f1bc77448fd59dcf0c2cb9a4feaf
---

# Phase 9 Plan 03: Phase 9 copy and D-08 absence wording Summary

All Phase 9 copy now exists in English and Spanish under one parity-tested inventory (427 flattened keys in each language). The calendar examples name a location ("Madrid") per D-13. The three Phase 8 strings that said absence-project time lowers available hours now say available hours are the working week minus holidays and days off (D-08). The People view shows a "Holidays and days off" caption under the absence tile, and the Absence column header has a tooltip explaining the new meaning.

## What was built

- **Lang inventory (Task 1):** in both languages, `tabs.occupancy`, four `common.*` window keys, new top-level groups `assignments`, `occupancy`, `my_assignments` and `days_off` (placed after `toasts`, before `money`, each with a comment saying who receives it), and `admin.calendars` and `admin.days_off` placed after `admin.settings`. Placeholders are the same in both languages. No key outside `money`/`admin` has an amount, cost or margin name.
- **Parity test:** `ANCHORS` gained 33 Phase 9 paths, including every anchor the plan requires plus `common.previous_months|next_months|this_month`, `assignments.check.over|saved`, `occupancy.empty_body_admin|pm`, `my_assignments.meter_valuetext`, `days_off.errors.end_before_start`, `admin.calendars.delete_calendar.body`, `admin.calendars.person_select_aria`, `admin.days_off.open_aria` and `admin.people.columns.absence_tooltip`. The count floor went from 180 to 420.
- **D-08 copy (Task 2):** `work_week_helper`, `absence_helper` and `absence_empty` now use the UI-SPEC wording in both languages.
- **PeopleView.vue:** the absence StatCard slot renders the value (`data-testid="profitability-people-absence"`) and a 12px `text-text-secondary` caption (`profitability-people-absence-caption`). The Absence column header is wrapped in `TooltipProvider/Tooltip/TooltipTrigger/TooltipContent`, following the ClientsView pattern. The visible label is unchanged, the trigger is focusable (`tabindex="0"`) and has `data-testid="profitability-people-absence-header"`.
- **AbsenceProjectsCard.vue:** only the header comment changed. It now says absence projects keep their time out of internal hours and no longer change available hours (D-08).

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 | 9e35b400 | feat(09-03): Phase 9 copy in English and Spanish |
| 2 | 8194e5b7 | fix(09-03): absence copy follows calendar-based availability |

## Gates

- Gate U: `ProfitabilityLangTest` passed, OK (6 tests, 2158 assertions). Run with the worktree-first bootstrap in the scratchpad.
- Gate P: Pint `--test` passed on both lang files and the test. `php -l` reports no errors on either lang file.
- Gate F: Vitest PeopleView plus AbsenceProjectsCard passed 16/16. ESLint and Prettier `--check` are clean on the four files. `npm run type-check` (vue-tsc) and `npx tsc --noEmit` both exit 0.
- PHPStan, full app, with the worktree autoload file: no errors.
- Feature PHPUnit (Postgres) and Playwright: PENDING CI (orchestrator).

## Acceptance criteria

- `'occupancy' => 'Ocupación'` appears once in the Spanish file.
- "Madrid 2027" appears 0 times in either lang file.
- `'assignments.over_error'` appears once in the test.
- `admin.calendars` has the same count in both languages.
- "minus time on absence projects" appears 0 times. "holidays count as internal time" appears 0 times in the en lang file and in AbsenceProjectsCard.test.ts.
- `absence_hours_caption` and `absence_tooltip` each appear once in PeopleView.vue.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 1 - Bug] An existing KPI assertion broke because of the new caption**
- **Found during:** Task 2
- **Issue:** The test "fetches this month by default…" compared every `<dd>` text with `['112 h', '160 h', '8 h']`. The absence `<dd>` now also holds the caption, so its text became "8 hHolidays and days off".
- **Fix:** the test now compares `values.slice(1, 3)` and checks the absence figure through `profitability-people-absence`. A new test covers the caption (inside the `<dd>`) and the focusable Absence header trigger.
- **Files modified:** resources/js/profitability/PeopleView.test.ts
- **Commit:** 8194e5b7

**2. [Rule 1 - Consistency] Updated the stale absence_helper fixture in AbsenceProjectsCard.test.ts**
- The fixture's `absence_helper` read "Time on these projects counts as absence." No test asserts on it, but it contradicted D-08, so it now reads "Time on these projects is logged as usual.". Same file and commit as the `EMPTY` change (8194e5b7).

**3. [Minor] Added an HTML comment in PeopleView.vue above the absence tile** explaining D-08. It has no effect on rendering.

## Open items

- `app/Profitability/Http/Controllers/AbsenceProjectsController.php` line 23 has a docblock that still says time on absence projects "counts as absence for chargeability". It is outside this plan's files; the plan that rewires chargeability (D-08) should update it.
- The middleware (`ShareProfitabilityInertiaData`) does not yet drop or scope the new top-level groups (`assignments`, `occupancy`, `my_assignments`, `days_off`). That belongs to the plans that build the shared props. `admin.calendars` and `admin.days_off` already sit under `admin`, which is Owner/Admin only.

## Threat model

- T-09-06 is mitigated: no Phase 9 key outside `money`/`admin` has a money name (`test_money_named_keys_live_under_money_or_admin` passes), and the calendar and override copy lives under `admin`.
- T-09-SC is mitigated: this plan installed no packages.

## Self-Check: PASSED

- FOUND: lang/en/profitability.php, lang/es/profitability.php, tests/Unit/Profitability/ProfitabilityLangTest.php, resources/js/profitability/PeopleView.vue, resources/js/profitability/PeopleView.test.ts, resources/js/profitability/AbsenceProjectsCard.vue, resources/js/profitability/AbsenceProjectsCard.test.ts
- FOUND: 9e35b400, 8194e5b7 (ancestors of HEAD)
