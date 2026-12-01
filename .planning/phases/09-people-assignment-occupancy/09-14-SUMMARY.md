---
phase: 09-people-assignment-occupancy
plan: 14
subsystem: profitability-frontend
status: complete
tags: [days-off, absence-overrides, dialog, work-planning, over-allocation, d-04, d-06, d-07, d-10, d-11, ui-d21, ui-d22, ui-d26, ui-d27]
requires:
  - "09-07: useWorkPlanningProps() (urls.days_off, labels.days_off), useProfitabilityProps() (organization_url, labels.admin.days_off)"
  - "09-09: /me/days-off and /settings/people/{memberId}/days-off|overrides payloads, meta.over_allocated, 422 keys starts_on/ends_on/kind/note"
  - "Phase 8: DialogModal, DatePicker, pickerDate/validationErrors (settingsApi), formatHours/formatMonth (format.ts)"
provides:
  - "resources/js/profitability/DaysOffDialog.vue: props show, mode ('self'|'admin'), memberId, memberName; emits close; data-testid profitability-days-off-dialog"
  - "resources/js/profitability/daysOffApi.ts: useDaysOffQuery, useOverridesQuery, useAddDaysOff, useRemoveDaysOff, useAddOverride, useRemoveOverride, formatDayRange, formatDayDate, nextWorkingDay, overAllocatedLines, pickerValue, parsers and query keys"
affects:
  - "09-15 (Dashboard card opens the dialog in self mode)"
  - "09-16 (Settings People table opens it in admin mode with memberId/memberName)"
requirements-completed: [PEOP-03, PEOP-06]
tech-stack:
  added: []
  patterns:
    - "one dialog, two modes: self URL/copy from workPlanning, admin URLs from profitability.organization_url"
    - "query keys ['profitability', orgId, 'days-off', memberKey, year] and [..., memberKey, 'overrides', year]; every save invalidates ['profitability', orgId]"
    - "year null asks the server for its current year; year options and date defaults come from meta.today, never the browser clock"
key-files:
  created:
    - resources/js/profitability/daysOffApi.ts
    - resources/js/profitability/daysOffApi.test.ts
    - resources/js/profitability/DaysOffDialog.vue
    - resources/js/profitability/DaysOffDialog.test.ts
  modified: []
decisions:
  - "The year select starts empty (null) so the first request carries no ?year= and the server's meta.year is shown; choosing a year sends it explicitly. Options are the server today's year -1, 0, +1"
  - "From/To (and the override From/To) default to nextWorkingDay(meta.today) and reset on every opening and every member change; the DatePicker value is built at local noon (pickerValue) so pickerDate reads the same date back"
  - "A range across New Year writes both years ('Mon 27 Dec 2027 – Tue 4 Jan 2028'); same-year ranges write the year once at the end"
  - "The over-allocation notice is shown under the add row (days off or override) that produced it, and clears on the next add of either kind, on close and on reopening"
  - "Admin-set extra days off in self mode are keyed by position and start date (the self payload has no id) and carry no delete button"
  - "Days-off copy in admin mode also comes from workPlanning.labels (the Profitability page carries the days_off group for every member, 09-07); only override copy reads profitability.labels.admin.days_off"
  - "The override note is trimmed and capped at 120 characters client-side; an empty note is sent as null"
metrics:
  duration: "~40 min"
  completed: 2026-12-01
completed: 2026-12-01
actuals:
  tokens: 22150
  tasks: 3
  commits: 3
plan_head_before: 032774883d57965082d845c4b6d64afebdb65a96
plan_head_after: b8a1238520b7a4fa508937ecd3bbdfdc23893d38
---

# Phase 9 Plan 14: Days off and overrides dialog Summary

One `DaysOffDialog` now covers both modes. In self mode ("My days off"), any member adds and removes whole-day ranges without approval, sees each range's working days, sees their calendar's holidays with "Working day" badges, and sees the Admin's extra days off as read-only "Set by an Admin" rows. In admin mode ("{name}: days off and overrides"), Owner/Admin manage that person's days off and the Overrides section. Every add and delete saves on its own. A save that leaves months over-allocated shows a non-blocking notice and keeps the assignments.

## What was built

- **`daysOffApi.ts`**
  - Defensive parsers for the days-off payload (calendar, own ranges, admin ranges, holidays, `meta.year/today/current_month`), the overrides payload (only `works`/`day_off`; a blank note becomes null) and `meta.over_allocated`. Lists come back ascending.
  - `useDaysOffQuery(url, year, memberKey)` and `useOverridesQuery(url, year, memberKey)`. A null URL keeps the query idle and a null year asks the server for its default.
  - Four mutations that post or delete and invalidate `['profitability', orgId]`, which also refreshes `my-assignments`. They return `{ row, overAllocated }`.
  - Pure helpers: `formatDayRange`, `formatDayDate`, `nextWorkingDay` (the next Monday to Friday after the server's today), `overAllocatedLines(meta, format, numberFormat)` (`MMM YYYY` plus `formatHours`) and `pickerValue`.
- **`DaysOffDialog.vue`** (`DialogModal` 2xl, `data-testid="profitability-days-off-dialog"`)
  - Header: title per mode, a 13px calendar line ("Holiday calendar: X" or "No holiday calendar") and the Year select.
  - **Days off:** the add row comes first (From, To, `Plus` "Add days off"). Moving From past To moves To with it. Below it: the 422 `FieldError`, the `role="status"` `Info` notice, the helper for the mode, and the ascending list. Each row shows the range, "Working days: n" and a 32px `Trash2` remove button with no confirmation. Past ranges are shown in text-secondary. Self mode merges the Admin's extra days off into the list, with the badge and no delete. The empty line reads "No days off in :year.".
  - **Holidays in :year:** read-only date and name. A `Badge` "Working day" with a tooltip (self or admin copy) marks holidays that an override makes a working day. The empty copy differs per mode.
  - **Overrides** (only when `mode === 'admin'`):
    - Helper text.
    - Add row: a Type select (default "Works these days"), From/To, a note `TextInput` (max 120, with placeholder) and "Add override".
    - Its own 422 line and its own notice.
    - Ascending list: type badge, range, truncated note and a remove button with no confirmation. The empty line reads "No overrides.".
  - States: loading spinner with `aria-busy`, a load error with "Try again", and the same states for the overrides list. A failed add keeps the dates and shows the save-error toast. Footer: "Close days off".

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 | 38d5372f | feat(09-14): my days off dialog, end to end |
| 2 | 192dca72 | feat(09-14): holidays, admin days off, errors and the over-allocation notice |
| 3 | b8a12385 | feat(09-14): admin mode with overrides |

## Gates

- **Gate F** after every task:
  - `npx vitest run` on both specs passed: 19 daysOffApi tests and 26 DaysOffDialog tests at the end.
  - eslint and `prettier --check` were clean on the four files.
  - `npm run type-check` (vue-tsc) and `npx tsc --noEmit` reported no errors.
- **Final:** `npx vitest run resources/js/profitability` passed: 28 files, 348 tests.
- **Tracer gate (Task 1):** the verify passed before the commit and nothing changed in between, so execution continued.
- **Acceptance greps:**
  - `useWorkPlanningProps`: 2. `profitability-days-off-dialog`: 1. `formatDayRange|nextWorkingDay` exports: 2.
  - `role="status"`: at least 1. `admin_badge|working_day_badge`: 2. `overAllocatedLines` export: 1.
  - `admin.days_off.overrides_legend`: 1. `isAdmin`: 10. `it(` lines in the dialog spec: 26.
- **Not run locally:** no Playwright or PHPUnit tests are in this plan. The wave CI gate is **PENDING CI (orchestrator)**.

## Deviations from Plan

None in behaviour. Small notes:

- **Notice placement:** the over-allocation notice from an override add shows under the Overrides add row, not under the days-off row, so it sits next to the action that caused it. The copy and the clear rules are the ones in the plan.
- **Extra helpers in `daysOffApi`:** `formatDayDate` (holiday date), `pickerValue` (DatePicker value from a calendar date), parsers and query-key helpers, all used by the dialog and covered by the spec.
- **`overAllocatedLines` input:** it accepts either a response `meta` or the parsed list of a `SaveResult`.
- **Split across tasks:** `overAllocatedLines` was written with the Task 1 API module, then held back and committed in Task 2 as the plan orders.

## Known Stubs

None. The dialog is not mounted anywhere yet. 09-15 (Dashboard card, self mode) and 09-16 (Settings People table, admin mode) open it, as the plan states.

## Threat Flags

None beyond the plan's threat model. T-09-33 is mitigated: the Overrides fieldset renders only when `mode === 'admin'`. Self mode issues no overrides request and shows no note. A spec covers this even when the payload carries a stray note and the user is Owner/Admin. T-09-SC: no packages were installed.

## Self-Check: PASSED

- FOUND: resources/js/profitability/daysOffApi.ts
- FOUND: resources/js/profitability/daysOffApi.test.ts
- FOUND: resources/js/profitability/DaysOffDialog.vue
- FOUND: resources/js/profitability/DaysOffDialog.test.ts
- FOUND: 38d5372f, 192dca72, b8a12385 (ancestors of HEAD)
