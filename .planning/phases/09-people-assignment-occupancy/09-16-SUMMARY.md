---
phase: 09-people-assignment-occupancy
plan: 16
subsystem: profitability-frontend
status: complete
tags: [holiday-calendars, days-off, absence-overrides, settings-people, select, d-05, d-06, d-07, d-13, ui-d20, peop-03]
requires:
  - "09-13: calendarsApi.ts useCalendarsQuery() (calendars + member_calendars) and useAssignPersonCalendar() (PUT {calendar_id: uuid | null}, invalidates ['profitability', orgId])"
  - "09-14: DaysOffDialog.vue (show, mode 'self'|'admin', memberId, memberName; emits close)"
  - "09-03: labels admin.calendars.* (person_column, no_calendar, create_first, person_select_aria, toasts.person_updated), admin.days_off.open_aria, common.save_error"
  - "Phase 8: PeopleSettingsCard.vue table, usePeopleSettingsQuery, Select and Tooltip families"
provides:
  - "PeopleSettingsCard.vue: 'Holiday calendar' column (data-testid profitability-settings-person-calendar) saving on change"
  - "PeopleSettingsCard.vue: CalendarOff days-off button per row (data-testid profitability-settings-days-off) opening DaysOffDialog in admin mode"
affects:
  - "09-17/09-18 (e2e and verification of Settings > People can target the two new test ids)"
requirements-completed: [PEOP-03]
tech-stack:
  added: []
  patterns:
    - "inline save-on-change Select with a per-row pending value: shown while the PUT runs, cleared after the mutation (whose onSuccess refetches the calendars), so an error falls back to the server value"
    - "sentinel 'none' for the 'No calendar' SelectItem (Reka Select needs a non-empty value); disabled select gets model-value undefined and the placeholder"
    - "tooltip on a disabled control through a focusable wrapper span as TooltipTrigger, Tooltip :disabled when calendars exist"
key-files:
  created: []
  modified:
    - resources/js/profitability/PeopleSettingsCard.vue
    - resources/js/profitability/PeopleSettingsCard.test.ts
decisions:
  - "The calendar select shows the server value unless a request for that row is in flight; re-choosing the current value sends nothing; the select is disabled while its own request runs"
  - "A member_calendars link to a calendar missing from the list shows as 'No calendar' (defensive; the server clears links when a calendar is deleted)"
  - "Days-off focus return is explicit (nextTick focus of the clicked button) instead of relying on the dialog's own focus restoration"
metrics:
  duration: "~20 min"
  completed: 2026-12-01
  tasks: 2
  files: 2
estimate:
  tokens: 40000
  tasks: 2
actuals:
  tokens: 6836
  tasks: 2
  commits: 2
plan_head_before: f29f91cdf872e376c63a50ba7b65474c0dd43e7e
plan_head_after: 1280495f577d03d713f4d7ab9aa489a37db97139
---

# Phase 9 Plan 16: People table holiday calendar and days-off entry Summary

Each row of Profitability > Settings > People now has an inline "Holiday calendar" select that saves on change (PUT with the row's member id, toast, reverts on error, neutral "No calendar") and a 32px CalendarOff button that opens that person's days off and overrides in the admin-mode DaysOffDialog (PEOP-03; D-05, D-06, D-07, D-13; UI-D20).

## What was built

### Task 1 (tracer): holiday calendar per person, end to end
- New column header `admin.calendars.person_column` after "Since".
- Per row: `Select` with `SelectTrigger size="sm"`, `aria-label` "Holiday calendar for {name}", `data-testid="profitability-settings-person-calendar"`. Options: "No calendar" first (text-secondary), then every calendar by name (from `useCalendarsQuery()`; current value from `member_calendars`).
- On change: `useAssignPersonCalendar().mutateAsync({ memberId, calendarId | null })`; success toast "Holiday calendar updated."; failure toast `common.save_error` and the select returns to the previous value. The chosen value shows (and the select is disabled) while the request runs.
- No calendars: every select is disabled with the "No calendar" placeholder; a focusable wrapper shows the tooltip "Create a holiday calendar first."
- "No calendar" never gets the amber icon or "Not set".
- Tracer gate: the full `<verify>` chain (vitest, eslint, prettier, vue-tsc, tsc) passed on the committed tree before expanding to Task 2.

### Task 2: days off and overrides from the People table
- Next to the Pencil: 32px ghost `Button` with `CalendarOff`, `aria-label` and `Tooltip` "Days off and overrides for {name}", `data-testid="profitability-settings-days-off"`.
- Opens `<DaysOffDialog mode="admin">` with the row's `member_id` and `name`; closing returns the focus to that button. The dialog stays idle (no member id, no requests) while closed.
- Actions column widened from `w-14` to `w-24` for the two buttons. The Pencil and `PersonSettingsDialog` behaviour are unchanged.

### Spec (PeopleSettingsCard.test.ts, 7 to 15 tests)
- Current calendar per person, aria-label, neutral "No calendar" (no amber, no "Not set").
- Change sends PUT `{calendar_id: 'cal-mad'}` for the row's member and toasts; "No calendar" sends `null`; re-choosing the current value sends nothing.
- Error: pending value shown and select disabled while the request runs, then the error toast and the previous value.
- No calendars: disabled, placeholder, focusable wrapper with the create-first tooltip.
- Days-off button opens the admin-mode dialog for the clicked person (person days-off and overrides URLs, Overrides section, title with the name); closing returns the focus to the row's button.
- The notification mock now uses one hoisted `addNotification` so toasts are assertable; GETs are routed by URL (people, calendars, days-off, overrides).

## Commits

| Task | Commit | Subject |
| ---- | ------ | ------- |
| 1 | 737b9971 | feat(09-16): holiday calendar per person from the People table, end to end |
| 2 | 1280495f | feat(09-16): days off and overrides from the People table |

## Gates

- `npx vitest run resources/js/profitability/PeopleSettingsCard.test.ts`: 15/15 passed
- `npx vitest run resources/js/profitability`: 37 files, 487 tests passed
- `npx eslint` and `npx prettier --check` on both files: clean
- `npm run type-check` (vue-tsc) and `npx tsc --noEmit`: exit 0
- Acceptance greps: `profitability-settings-person-calendar` 1, `useAssignPersonCalendar` 2, `create_first` 1, `mode="admin"` 1, `profitability-settings-days-off` 1, `profitability-settings-edit-person` 1
- Feature PHPUnit and Playwright: PENDING CI (orchestrator). No PHP touched; no e2e spec references the People settings table.

## Deviations from Plan

None in behaviour. Notes:
- The wrapper span that carries the disabled-state tooltip has its own test id `profitability-settings-calendar-cell` (named so the `profitability-settings-person-calendar` acceptance grep still prints 1).
- The plan ledger file (`gsd-plan-head-before-09-16`) was not written to the git dir because the worktree sandbox blocks git-dir writes; the base is the brief's BASE `f29f91cd`, recorded above as `plan_head_before`.

## Known Stubs

None.

## Threat Flags

None. T-09-35 mitigated: the PUT names the row's `member_id` from the server list; on error the select reverts and the toast says nothing changed.

## Self-Check: PASSED

- FOUND: resources/js/profitability/PeopleSettingsCard.vue
- FOUND: resources/js/profitability/PeopleSettingsCard.test.ts
- FOUND: 737b9971 (ancestor of HEAD)
- FOUND: 1280495f (ancestor of HEAD)
