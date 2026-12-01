---
phase: 09-people-assignment-occupancy
plan: 13
subsystem: profitability-settings-calendars-ui
tags: [holiday-calendars, settings, owner-admin, vue, vue-query, tracer]
status: complete
requires:
  - 09-06 holiday calendar endpoints under `{organization_url}/settings` (index, show, store, update, destroy, holidays store/destroy, people/{memberId}/calendar)
  - 09-03 label keys `admin.calendars.*` (location copy, D-13)
  - Phase 8 settingsApi (useSettingsOrganizationUrl, validationErrors, useInvalidateProfitability, pickerDate)
provides:
  - calendarsApi.ts (types, parsers, useCalendarsQuery, useCalendarQuery, useCreateCalendar, useRenameCalendar, useDeleteCalendar, useAddHoliday, useDeleteHoliday, useAssignPersonCalendar, fieldError)
  - HolidayCalendarsCard.vue (test id profitability-holiday-calendars-card)
  - HolidayCalendarDialog.vue (test id profitability-holiday-calendar-dialog; props show, calendarId; emits close)
  - SettingsView card order People, Holiday calendars, Project and account managers, Absence projects
affects: [09-16, 09-17]
requirements-completed: [PEOP-03]
key-files:
  created:
    - resources/js/profitability/calendarsApi.ts
    - resources/js/profitability/calendarsApi.test.ts
    - resources/js/profitability/HolidayCalendarsCard.vue
    - resources/js/profitability/HolidayCalendarsCard.test.ts
    - resources/js/profitability/HolidayCalendarDialog.vue
    - resources/js/profitability/HolidayCalendarDialog.test.ts
  modified:
    - resources/js/profitability/SettingsView.vue
decisions:
  - "Mutations are vue-query useMutation wrappers that read the organization URL from the shared prop and invalidate ['profitability', orgId] on success; callers pass only ids and values"
  - "useCalendarsQuery returns { calendars, member_calendars } so 09-16 can read each person's calendar from the same query"
  - "Creating a calendar closes the create DialogModal and opens HolidayCalendarDialog for the new id in the same tick (two modals, one visible flow)"
  - "After a holiday is added the year filter switches to that holiday's year so it never disappears from view"
  - "The current year for the year filter comes from the user's localized clock (the calendars payload carries no server date)"
  - "The calendar delete AlertDialog adds the used_by line (People using this calendar: n) under the body, so the people count is named without a new label key"
metrics:
  duration: ~40m
  completed: 2026-12-01
estimate:
  tokens: 80000
  tasks: 3
actuals:
  tokens: 22000
  tasks: 3
  commits: 3
plan_head_before: 032774883d57965082d845c4b6d64afebdb65a96
plan_head_after: 14f3212e
---

# Phase 9 Plan 13: Holiday calendars UI Summary

Owner and Admin now manage holiday calendars from Profitability > Settings. A new card, second in the stack after People, lists each calendar with its holiday and people counts. Creating a calendar takes you straight to its editor. There you can rename it, filter holidays by year, add dated holidays quickly (Enter submits, and the date stays for the next one) and delete holidays after a confirmation. Weekend holidays carry a "Weekend" badge.

## What was built

- **calendarsApi.ts**:
  - Typed parsers that drop malformed rows. Rows are sorted by name and holidays by date, and holiday dates are cut to `YYYY-MM-DD`.
  - Plain request functions, each one checked against its URL in the spec.
  - `useCalendarsQuery()` with key `['profitability', orgId, 'calendars']`; it also carries `member_calendars` for 09-16.
  - `useCalendarQuery(id)` with key `['profitability', orgId, 'calendars', id]`.
  - Six mutations, including `useAssignPersonCalendar` (PUT `people/{memberId}/calendar`, `calendar_id` may be null). Each one refetches the whole `['profitability', orgId]` tree after a success and does nothing after a failure.
  - `fieldError(error, field)` for 422 messages.
- **HolidayCalendarsCard.vue**:
  - `CardTitle` with `CalendarDays` and an "Add holiday calendar" action, the helper line, and a table (aria-label = card title): name (15px, truncated with title), holidays and people counts right-aligned in tabular-nums, a 32px ghost `Pencil` ("Edit {name}") and a `Trash2` ("Delete {name}").
  - Create dialog: `DialogModal` lg, "Calendar name" (max 120, placeholder "For example: Madrid"), "Discard changes" and "Create calendar". Enter submits the form. A 422 shows under the field and the dialog stays open with the typed value.
  - The delete AlertDialog names the calendar and its people count, uses `DangerButton`, then toasts.
  - States: loading spinner `py-12`, load error with "Try again" calling `refetch()`, and an empty state (`py-12`) with heading, body and its own add button.
- **HolidayCalendarDialog.vue** (`DialogModal` 2xl):
  - Title is the calendar name, with "People using this calendar: n" under it. Loading and error states are included.
  - Rename: a field whose "Rename calendar" button shows only once the trimmed name differs. Enter also renames. A 422 shows under the field.
  - Holidays `FieldSet`:
    - A Year select (`size="sm"`) offers the years that have holidays plus the current and next year. It defaults to the current year, or to the first holiday's year when the current year has none.
    - Add row: DatePicker, name (max 120, Enter submits) and "Add holiday". After an add the name clears and the date stays. A duplicate date shows `FieldError`. The helper text sits under the row.
  - Holiday list:
    - Shows the selected year in ascending order, dated `ddd D MMM YYYY` as a local date, inside `max-h-[60vh]` scrolling.
    - Weekend holidays get a Weekend `Badge` with a tooltip (keyboard focusable).
    - Each row has a `Trash2` button whose aria label is "Delete holiday {name} on {date}". It opens the destructive AlertDialog, then the holiday is deleted and a toast appears.
    - Empty: "No holidays in {year} yet."
  - The footer only closes.
- **SettingsView.vue**: renders `HolidayCalendarsCard` between `PeopleSettingsCard` and `ManagersSettingsCard`. The header comment is updated.

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 (tracer) | 781ad77d | feat(09-13): holiday calendars card and create flow, end to end |
| 2 | 36412cc3 | feat(09-13): holiday calendar editor |
| 3 | 14f3212e | feat(09-13): delete and edit holiday calendars, card states |

## Gates

- **Gate F** after every task:
  - Vitest: calendarsApi 13 tests, HolidayCalendarsCard 11, HolidayCalendarDialog 12, all passing.
  - eslint: clean.
  - `prettier --check`: clean.
  - `npm run type-check` (vue-tsc): clean.
  - `npx tsc --noEmit`: clean.
- **Tracer feedback gate (Task 1)**: the automated verify was re-run end to end and passed before expanding.
- **Full module suite** `npx vitest run resources/js/profitability`: 29 files, 339 tests passed.
- **Acceptance greps**:
  - SettingsView order is People, HolidayCalendars, Managers.
  - `export function useAssignPersonCalendar` = 1.
  - `profitability-holiday-calendars-card` = 1.
  - `profitability-holiday-calendar-dialog` = 1.
  - `weekend_badge` = 1.
  - `AlertDialog` ≥ 1.
  - `delete_calendar` = 4.
  - `empty_title` = 1.
  - 11 `it(` in HolidayCalendarsCard.test.ts (at least 7 required).
- **Feature PHPUnit and Playwright**: PENDING CI (orchestrator). This plan has no PHP or e2e changes.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 1 - Bug] DangerButton has no `loading` prop**
- **Found during:** Task 2
- **Issue:** `DangerButton` only accepts `type`, so `:loading` would have fallen through as a meaningless attribute.
- **Fix:** Used `:disabled="deleting"` on both delete confirmations instead.
- **Commit:** 36412cc3

**2. [Rule 3 - Blocking, test-only] Enter tests with a frozen clock**
- **Found during:** Task 2
- **Issue:** Vue skips an event whose `_vts` timestamp is not later than its listener's attach time. With `Date` frozen, the Modal's keydown capture listener stamps the event first, so the input's Enter listener never runs.
- **Fix:** The three keyboard tests switch back to the real clock. They do not depend on the current year. A comment in the spec explains why.
- **Commit:** 36412cc3

### Other differences (no behaviour change against the plan)
- The calendar table and the holiday list are native `<table>` elements with `aria-label` (implicit `role="table"`), the same as `PeopleSettingsCard`, rather than CSS-grid tables with an explicit role.
- The 3d confirmation must name the people count. The calendar delete body therefore adds the existing `admin.calendars.used_by` line under `delete_calendar.body`. No label key was added.
- The copy needed no change for D-13: the 09-03 labels already name a location ("For example: Madrid", "one calendar per location").

## Open items

- None for this plan. 09-16 consumes `useCalendarsQuery().data.member_calendars` and `useAssignPersonCalendar` for the People table select.

## Known Stubs

None.

## Threat Flags

None. No new endpoint or trust boundary. T-09-32 is mitigated by both destructive AlertDialogs, each with explicit keep and delete buttons and consequence text. T-09-SC: no package installs.

## Self-Check: PASSED

- FOUND: all six created files and SettingsView.vue
- FOUND: 781ad77d, 36412cc3, 14f3212e (ancestors of HEAD)
