# Touched core files (Phase 2: Sign in with Microsoft, Phase 3: Outlook meetings, Phase 3.1: calendar UX polish, Phase 3.2: appearance, Phase 7: upstream merge and hardening, Phase 8: project hour budgets and profitability, Phase 9: people assignment and occupancy, Phase 9.1: way of working)

Ledger for upstream merges. The Phase 7 merge rehearsal (and every later `git merge upstream/main`)
checks these files first. Everything else the fork adds lives in fork-owned paths (second table).

## Core files edited

| File | Change | Plan | Merge note |
| --- | --- | --- | --- |
| `composer.json` | Adds the `laravel/socialite` and `socialiteproviders/microsoft` requirements. Since the 2026-11-26 merge upstream requires laravel/passport ^13.10.0; the socialite line follows it. | 02-04, 07-01 | On a conflict take upstream's file, re-add the requirement, then regenerate the lock file. |
| `composer.lock` | Lock entries for the added packages. | 02-04, 07-01 | Never hand-merge: take upstream's file and run `composer update` for the added packages to regenerate it. Name only the fork packages (laravel/socialite socialiteproviders/microsoft) in the update command, never laravel/passport. |
| `config/app.php` | One `use` line and one entry in the `providers` array for `Microsoft365ServiceProvider`. | 02-01 | Re-apply the two lines after the merge. |
| `resources/js/Pages/Auth/Login.vue` | One import (`MicrosoftSignInButton`); `canRegister?: boolean` (default `false`) in upstream's typed `withDefaults(defineProps<...>())` with `v-if="canRegister"` on the register link (fed by the `FortifyServiceProvider` row); `<MicrosoftSignInButton />` immediately after upstream's `<slot name="alternatives" />`, inside `AuthenticationCard`. | 02-03, post-02 (2026-11-04), 07-01 | Take upstream's file and re-apply the import, the `canRegister` prop with its default, the `v-if` on the register link and the button element right after the alternatives slot; keep the rest of upstream's template. |
| `app/Providers/FortifyServiceProvider.php` | `loginView` passes `canRegister` (true only when APP_ENABLE_REGISTRATION=on) so the login page hides "Register here!" when registration is off/invite-only. | post-02 (2026-11-04) | Re-apply the `canRegister` line and the `RegistrationMode` import. |
| `tests/Feature/AuthenticationTest.php` | Two tests for the `canRegister` login prop (register link hidden unless registration is on). | post-02 (2026-11-04) | Keep upstream's file and re-add the two test methods. |
| `resources/js/Pages/Profile/Show.vue` | One import (`MicrosoftConnectionForm`) and `<MicrosoftConnectionForm />` immediately before `<LogoutOtherBrowserSessionsForm ...>`, after upstream's `v-if="confirmsWithPassword"` (password and two-factor) / `v-else-if="user"` (managed externally) block. | 02-10, 07-01 | Take upstream's file, add the import after upstream's imports and the element right before the browser sessions form, with one blank line on each side. |
| `.env.example` | Appended block with the seven `SOLIDTIME_MICROSOFT_*` names. | 02-09 | Keep the block at the end of the file. |
| `resources/js/packages/ui/src/FullCalendar/CalendarDayColumn.vue` | A named `overlay` slot rendered as the first child of the column root and an optional `overlayLaneWidth` prop that, only when set, insets the events container on the right by the lane width plus 4px (layout decision D-23). Days without overlay content render exactly as upstream. | 03-05 | Re-apply the slot, the optional prop and the conditional right inset after taking upstream's file. |
| `resources/js/packages/ui/src/FullCalendar/TimeEntryCalendar.vue` | An optional `dayOverlayLane(dayStr, isDayView)` prop forwarded to each day column as `overlayLaneWidth`, and a `day-overlay` slot forwarded as the column's `overlay` slot (with `minutesToPixels` and `settings`). `CalendarToolbar` became an open tag that forwards an optional `toolbar-extra` slot into the toolbar `extra` slot (`<template v-if="$slots['toolbar-extra']" #extra>`). 03-10 adds the matching `settings-extra` forwarding (`<template v-if="$slots['settings-extra']" #settings-extra>`) inside that same open tag. 03.1-01: the settings `useLocalStorage` uses `{ ...DEFAULT_CALENDAR_SETTINGS }` as defaults and the function form of `mergeDefaults` calling `sanitizeCalendarSettings`, and `useCalendarNavigation` receives a `showWeekends` getter (owner UAT 2026-11-17: `=== true`, so weekends are hidden unless chosen; `migrateWeekendsHiddenDefault(() => window.localStorage)` runs once before the `useLocalStorage` read, which now uses `CALENDAR_SETTINGS_STORAGE_KEY`). 03.1-04: `contextMenuOverlayElement` taken from `useContextMenu`; a `context-menu-overlay` scoped slot (`{ element }`) as the first `ContextMenuContent` branch, rendered only when the element is set and the slot is provided (the entry branch became `v-else-if`, items unchanged); `contextMenuOpen` and `interacting` (`isDragging \|\| isResizing \|\| isSelecting`) added to the `day-overlay` slot props; an optional `day-header-extra` scoped slot (`{ dayStr, isDayView }`) after `FullCalendarDayHeader` in each header cell. 03.1-06: `useWheelZoom({ rootRef, scrollerRef, calendarSettings, isInteracting, pixelsToMinutesFromMidnight })` called after the selection composable with the `isDragging \|\| isResizing \|\| isSelecting` guard; `CalendarZoomControls` rendered in the (formerly empty) header corner cell above the time axis; `relative` on the `.fc` root plus a `headerRef` on `.fc-header-scroll` (`useElementSize`, border-box) positioning the persistent zoom pill (`role="status"`, `data-testid="calendar-zoom-indicator"`) under the sticky header; the deep `watch(calendarSettings, ...)` narrowed to `watch(() => datesAffectingSettingsKey(calendarSettings.value), ...)` so a zoom step (slotMinutes only) never emits dates-change. | 03-05, 03-07, 03-10, 03.1-01, 03.1-04, 03.1-06 | Re-apply the prop, the `overlay-lane-width` binding, the forwarded slot template and the `toolbar-extra` and `settings-extra` forwardings after taking upstream's file; re-apply the settings import, the sanitised `mergeDefaults`, the weekends migration call and the `showWeekends` getter; re-add the `context-menu-overlay` branch before upstream's menu branches, the two extra `day-overlay` slot props and the `day-header-extra` slot in the header cell; re-add the `useWheelZoom` call, the corner `CalendarZoomControls`, the `headerRef`/`useElementSize` pill and the narrowed settings watch (if upstream adds its own zoom, prefer theirs and drop the 03.1-06 files). |
| `resources/js/packages/ui/src/FullCalendar/CalendarToolbar.vue` | One `<slot name="extra" />` as the first child of the right-hand cluster (before the week/day tabs). 03-10: `CalendarSettingsPopover` became an open tag that forwards an optional `settings-extra` slot (`<template v-if="$slots['settings-extra']" #settings-extra>`). With no slot content the toolbar renders exactly as upstream. | 03-07, 03-10 | Re-apply the one-line slot and the settings-extra forwarding after taking upstream's file. |
| `resources/js/packages/ui/src/FullCalendar/CalendarSettingsPopover.vue` | A named `settings-extra` slot rendered at the bottom of the popover content after a `Separator` (`<template v-if="$slots['settings-extra']">`), plus the `Separator` import. Without slot content the popover renders exactly as upstream (no extra Separator). 03.1-01: a first "Show weekends" row (`Field` with `FieldLabel`, the package-local `Switch` `data-testid="calendar-weekends-switch"` and a `FieldDescription`), a `showWeekends` ref synced in the props watch, `onShowWeekendsChange`, and the `Switch`/`FieldDescription` imports. | 03-10, 03.1-01 | Re-apply the import and the conditional `Separator` plus slot after taking upstream's file; re-add the weekend row, its ref, handler and imports. |
| `resources/js/packages/ui/src/FullCalendar/calendarSettings.ts` | Optional `showWeekends` field on `CalendarSettings`, the exported `SNAP_MINUTE_OPTIONS`, `SLOT_MINUTE_OPTIONS`, `DEFAULT_CALENDAR_SETTINGS` (weekends hidden by default since the owner UAT of 2026-11-17) and the pure `sanitizeCalendarSettings` (validates stored settings on read); `CALENDAR_SETTINGS_STORAGE_KEY`, `WEEKENDS_HIDDEN_DEFAULT_MIGRATION_KEY` and the one-time `migrateWeekendsHiddenDefault` (resets the stored pre-change `showWeekends: true`). | 03.1-01 | Re-add the field and the exports after taking upstream's file. |
| `resources/js/packages/ui/src/FullCalendar/useCalendarNavigation.ts` | Optional `showWeekends` getter in the callbacks; the day list split into `weekDays` (full week, drives the emitted range) and `viewDays` (week without Saturday and Sunday unless the getter returns true; a missing getter hides them); a deep link to a hidden weekend day opens in day view. | 03.1-01 | Re-apply the getter, the `weekDays`/`viewDays` split, the `weekDays`-based `emitDatesChange` and the initial-view rule after taking upstream's file. |
| `e2e/calendar.spec.ts`, `e2e/calendar-settings.spec.ts`, `e2e/breaks.spec.ts` | Weekends hidden by default (owner UAT, 2026-11-17): an import of `showCalendarWeekends` from `e2e/utils/calendar.ts`; a file-level `test.beforeEach` calling it in `calendar.spec.ts` and `calendar-settings.spec.ts` (plus one call for `employee.page` in the employee isolation test), and one call before the calendar visit in the breaks-disabled test, so tests on "today" keep passing when CI runs on a weekend. | quick 2026-11-17 | Re-add the import and the calls after taking upstream's files (drop them if upstream shows weekends by default). |
| `resources/js/packages/ui/src/FullCalendar/useSlotSelection.ts` | One selector extended in `onSlotPointerDown` (`.fc-event, [data-calendar-overlay]`) so a pointerdown on an overlay block never starts a selection. | 03-05 | Re-apply the extended selector after taking upstream's file. |
| `resources/js/packages/ui/src/FullCalendar/useContextMenu.ts` | A `contextMenuOverlayElement` ref (returned): in `handleCalendarContextMenu`, when the target has no `[data-event-id]` ancestor but a `[data-calendar-overlay]` one, the element is stored (the click time is still computed as the fallback for the default items); the entry branch and the empty-slot branch reset it to null. A keyboard-opened menu on a focused block takes the same branch. | 03.1-04 | Re-add the ref, the overlay lookup before the empty-slot path, the reset in the entry branch and the returned ref after taking upstream's file. |
| `resources/js/packages/ui/src/FullCalendar/useContextMenu.test.ts` | A second `describe` with the overlay-branch cases appended (overlay target, entry and empty-slot branches clear it, keyboard-opened menu); upstream's break tests unchanged. | 03.1-04 | Keep upstream's file and re-append the overlay `describe` block. |
| `resources/js/Pages/Calendar.vue` | Two imports, one `useOutlookMeetings(calendarStart, calendarEnd)` call, the `:day-overlay-lane` binding and a `#day-overlay` slot template with `OutlookGhostLayer` (the self-closing `TimeEntryCalendar` became an open tag). `:loading` stays bound to the time-entry query only. 03-07 adds the `OutlookCalendarControls` import and a `#toolbar-extra` slot template (rendered only when the calendar prop exists). 03-10 adds the `OutlookDismissedSetting` import and a `#settings-extra` slot template (rendered only for the connected and reconnect states). 03.1-04 adds the `OutlookMeetingContextItems` and `OutlookLaneCaption` imports and the `#context-menu-overlay` (`{ element }`) and `#day-header-extra` slot templates (both only when the Outlook labels exist). | 03-06, 03-07, 03-10, 03.1-04 | Re-apply the imports, the composable call, the binding and the five slot templates after taking upstream's file; keep upstream's props and handlers. |

## New files inside core directories

| File | Purpose |
| --- | --- |
| `config/microsoft365.php` | Environment-driven configuration of the integration. |
| `lang/en/microsoft365.php` | English strings. |
| `lang/es/microsoft365.php` | Spanish strings. |
| `resources/js/packages/ui/src/switch/Switch.vue`, `resources/js/packages/ui/src/switch/index.ts` | Package-local reka Switch (same classes as `resources/js/Components/ui/switch`, `cn` from `../utils/cn`), so the published `@solidtime/ui` imports no app code. Not in the package barrel. |
| `resources/js/packages/ui/src/FullCalendar/calendarSettings.test.ts` | Vitest for `sanitizeCalendarSettings`. |
| `resources/js/packages/ui/src/FullCalendar/useCalendarNavigation.test.ts` | Vitest for weekend hiding in the navigation composable. |
| `resources/js/packages/ui/src/FullCalendar/CalendarSettingsPopover.test.ts` | Vitest for the weekend switch row of the settings popover. |
| `e2e/utils/calendar.ts` | `showCalendarWeekends(page)`: init script that seeds the calendar settings with weekends shown (only when nothing is stored) and marks the weekends migration done; used by the calendar specs that work on "today". |
| `resources/js/packages/ui/src/FullCalendar/calendarZoom.ts`, `resources/js/packages/ui/src/FullCalendar/calendarZoom.test.ts` | 03.1-06: pure calendar zoom helpers (Grid Scale ladder 60/30/15/10/5, zoom percent, wheel delta normalisation, wheel accumulator, anchored scrollTop, `datesAffectingSettingsKey`) and their Vitest. Generic calendar zoom; merge note: keep beside upstream's FullCalendar files. |
| `resources/js/packages/ui/src/FullCalendar/useWheelZoom.ts`, `resources/js/packages/ui/src/FullCalendar/useWheelZoom.test.ts` | 03.1-06: non-passive Ctrl/Cmd + wheel and Safari gesture listeners on the calendar root, anchored zoom steps, zoom pill state and the button API, plus their Vitest. Merge note: keep beside upstream's FullCalendar composables. |
| `resources/js/packages/ui/src/FullCalendar/CalendarZoomControls.vue`, `resources/js/packages/ui/src/FullCalendar/CalendarZoomControls.test.ts` | 03.1-06: the two stacked zoom buttons of the header corner cell (tooltips "Zoom in (Ctrl + scroll)", aria-disabled at the ends) and their Vitest. Merge note: keep beside upstream's FullCalendar files. |

## Fork-owned paths

These paths do not exist upstream, so they never conflict.

| Path | Content |
| --- | --- |
| `app/Microsoft365/` | Service provider, routes, migrations, models, auth classes, console command. |
| `resources/js/m365/` | Vue components for the sign-in button and the profile card. |
| `resources/js/m365/calendar/` | Outlook calendar integration: ghost layer, meeting context-menu items, lane caption, layout and label helpers, meetings API helpers, the `useOutlookMeetings` composable and their tests. |
| `tests/Feature/Microsoft365/` | Feature tests. |
| `tests/Unit/Microsoft365/` | Unit tests. |
| `e2e/microsoft-signin.spec.ts` | Browser test of the sign-in page. |
| `e2e/outlook-ghosts.spec.ts` | Browser test of the Outlook ghosts (reachability beside entries, totals, no create flow); 03.1-07 appends the hover card, touch, panel layering and meeting-menu-on-top proofs. |
| `e2e/outlook-meeting-look.spec.ts` | 03.1-03: browser test of the meeting look (sky-blue project entry fixture beside a meeting, six-overlap reachability). |
| `e2e/calendar-view-options.spec.ts` | Browser tests of the calendar view options (weekends; zoom added by 03.1-06). |
| `docs/deploy/dokploy-compose.fork.yml` | Compose for Dokploy. |
| `.github/workflows/fork-image.yml` | Fork image build. |

## Hot files deliberately not touched (D-15)

Phase 2 does not edit these upstream hot spots, so they cannot conflict because of this phase
(`app/Providers/FortifyServiceProvider.php` was later touched by the register-link fix; see the first table):

- `app/Providers/AppServiceProvider.php`
- `app/Providers/RouteServiceProvider.php`
- `routes/web.php`
- `app/Http/Kernel.php`
- `app/Http/Middleware/HandleInertiaRequests.php`
- `app/Http/Middleware/ShareInertiaData.php`
- `app/Actions/Fortify/CreateNewUser.php`
- `app/Service/UserService.php`
- `app/Service/MemberService.php`
- `app/Service/DeletionService.php`
- `config/services.php`
- `config/octane.php`
- `openapi.json`
- `app/Models/User.php`

## Phase 3.2 (Appearance & Untangle branding)

Built from `git log --grep="(03.2-" --name-only b4e003e6..HEAD`; re-checked by 03.2-09 against the full diff
(including the unnumbered `(03.2)` fix commits). Owner decision D-10 (no Syne) means no
font files were added; Inter stays the only typeface.

### Core files edited

| File | Change | Plan | Merge note |
| --- | --- | --- | --- |
| `resources/css/app.css` | Two `@import` lines after the core imports: `./untangle-theme.css` and `./accent-presets.css`. | 03.2-01 | Re-add the two imports after taking upstream's file; keep them after `styles.css` so the fork tokens win. |
| `config/app.php` | `use App\Appearance\AppearanceServiceProvider;` and the provider added to the providers list. | 03.2-02 | Re-add the import and the one provider line. |
| `resources/views/app.blade.php` | `@include('branding.early-theme')` at the top of `<head>` (before any stylesheet or bundle); the single `theme-color` meta replaced by two `media`-scoped metas (`#1C1C1C` dark, `#F9FCFD` light). | 03.2-04 | Re-add the include first in `<head>` and the two metas after taking upstream's file. |
| `resources/views/auth/oauth/authorize.blade.php` | Upstream's inline theme script removed and replaced by `@include('branding.early-theme')` before `@vite`. | 03.2-04 | Take upstream's file, delete its inline theme script and re-add the include. |
| `resources/js/Layouts/AppLayout.vue` | Import of `useAppearance` and one `useAppearance()` call (accent class and debounced server sync). | 03.2-06 | Re-add the import and the call. |
| `resources/js/Pages/Profile/Partials/ThemeForm.vue` | `AccentPicker` after the Theme select; the "System default: …" helper replaced by the localized `theme_helper` text (computed from `theme` and the `appearance` labels); `usePreferredColorScheme` import dropped. | 03.2-06 | Re-apply the imports, the computed helper, the description binding and the `<AccentPicker />` line. |
| `resources/js/utils/theme.ts` | One leftover `console.log(preferredColor.value)` removed. | 03.2-06 | Drop the line again if upstream still has it. |
| `resources/js/utils/commandPaletteCommands.ts` | `'accent'` added to the command group union (reformatted one member per line) and `accent: 150` to `GROUP_PRIORITIES`. | 03.2-06 | Re-add the union member and the priority. |
| `resources/js/utils/useCommandPalette.ts` | Imports of `createAccentCommands` and `setAccent`, the `{ id: 'accent', heading: 'Accent color' }` group, an `accentCommands` computed and its spread into the command list. | 03.2-06 | Re-add the two imports, the group, the computed and the spread. |
| `resources/js/Components/OrganizationSwitcher.vue` | The `bg-blue-900` letter tile in the trigger replaced by `<OrganizationIcon size="sm">`; an `<OrganizationIcon>` added to each "Switch Organizations" row; `useOrganizationIcons()` for the URLs. `data-testid` and texts unchanged. | 03.2-07 | Re-apply the two imports, the composable call and the two `OrganizationIcon` usages. |
| `resources/js/Pages/Teams/Partials/UpdateTeamNameForm.vue` | `OrganizationIconField` before the Organization Name field; Save awaits `iconField.commit()` after the organization update; the reload also asks for the `appearance` prop. | 03.2-07 | Re-add the import, the ref, the `commit()` call, `'appearance'` in `only` and the field component. |
| `resources/js/packages/ui/src/TimeTrackerStartStop.vue` | Stopped (and active default) button uses the solid accent fill (`--theme-color-accent-solid` / `-hover`) with `--color-on-accent` text; `text-white` moved from the shared classes to the red running state; the break state uses `text-[#1C1C1C]`. | 03.2-03 | Re-apply the class strings after taking upstream's file (contrast gate, BRAND-04). |
| `resources/js/Pages/Teams/Partials/ExportData.vue` | Export link `text-accent-500 hover:text-accent-600 dark:text-accent-200 dark:hover:text-accent-300`. | 03.2-03 | Re-apply the light-safe class pair. |
| `resources/js/packages/ui/src/Client/ClientDropdownItem.vue` | Check icon `text-accent-500 dark:text-accent-200`. | 03.2-03 | Re-apply the class. |
| `resources/js/Components/Common/Goal/GoalProgressBar.vue` | Progress fill `bg-accent-400 dark:bg-accent-200`. | 03.2-03 | Re-apply the class. |
| `resources/js/packages/ui/src/EstimatedTimeProgress.vue` | Progress fill `bg-accent-400 dark:bg-accent-200` (when not over the estimate). | 03.2-03 | Re-apply the class. |
| `e2e/profile.spec.ts` | Theme test expects `Follows your device setting.` instead of `System default:`. | 03.2-06 | Re-apply the one expectation. |
| `e2e/command-palette.spec.ts` | Stopped-timer class assertion matches `bg-[color:var(--theme-color-accent-solid)]` instead of `bg-accent-300/70`; the organization-switch test keeps only the last (name) line of the switcher row, because the row now also renders the icon tile. | 03.2-03, 03.2 fix | Re-apply the regex and the name-line split. |
| `e2e/utils/currentTimeEntry.ts` | Same stopped-timer class assertion change. | 03.2-03 | Re-apply the regex. |

### New files inside core directories

| File | Purpose |
| --- | --- |
| `resources/css/untangle-theme.css` | Untangle token stylesheet: default palette (`html:root.light` / `html:root.dark`), accent steps, solid accent, chart and Outlook meeting tokens. |
| `resources/css/accent-presets.css` | The five non-default accent presets as `html:root.<mode>.accent-<id>` blocks. |
| `resources/views/branding/early-theme.blade.php` | Pre-paint partial: server payload plus the inline script that sets `light`/`dark` and `accent-<id>` on `<html>` before the first paint. |
| `lang/en/branding.php`, `lang/es/branding.php` | Appearance and organization icon copy shared through the `appearance` prop. |

### Fork-owned paths

| Path | Content |
| --- | --- |
| `app/Appearance/` | Service provider, routes (`PUT /user/appearance`, organization icon `POST`/`DELETE`), controllers, requests, models, the middleware sharing the `appearance` prop, listener and migrations. |
| `resources/js/branding/` | Accent state and presets, `useAppearance` sync, `AccentPicker`, organization icon components, contrast helpers and their tests. |
| `tests/Feature/Appearance/` | Feature tests (appearance persistence, pre-paint partial, organization icon). |
| `tests/Unit/Appearance/` | Unit tests (branding copy parity). |
| `e2e/appearance.spec.ts` | Browser tests of the default palette, pre-paint with bundles blocked, accent switch, picker and organization icon. |
| `docs/deploy/APPEARANCE.md` | Operator notes for the appearance features (added by 03.2-09). |

### Hot files deliberately not touched

No 03.2 commit edits these, so they cannot conflict because of this phase:

- `resources/js/packages/ui/styles.css`
- `resources/js/packages/ui/tailwind.theme.js`
- `tailwind.config.js`
- `app/Models/User.php`
- `app/Models/Organization.php`
- `app/Http/Middleware/ShareInertiaData.php`
- `routes/web.php`
- `openapi.json`
- `app/Http/Controllers/Api/V1/UserController.php`
- `app/Http/Requests/V1/User/UserUpdateRequest.php`
- `app/Http/Controllers/Web/OrganizationController.php`
- `resources/js/m365/calendar/`
- `resources/js/packages/ui/src/FullCalendar/`

## Phase 4 (Assign meetings to projects)

Built from `git log --grep="(04-" --name-only 10e21212~1..HEAD` and `git diff --name-status` over the
same range (merge commits included); 04-09 reconciles it against the final phase diff. Every core edit
is additive: optional slots and slot fills, no props, no logic, nothing rendered without fork content.

### Core files edited

| File | Change | Plan | Merge note |
| --- | --- | --- | --- |
| `resources/js/packages/ui/src/FullCalendar/FullCalendarEventContent.vue` | One `<slot name="title-prefix" />` in the title row, after the break icon and before the title span. | 04-07 | Re-add the one slot line after taking upstream's file; it renders nothing without content (guarded by `FullCalendarEventContent.test.ts`). |
| `resources/js/packages/ui/src/FullCalendar/CalendarDayColumn.vue` | The self-closing `FullCalendarEventContent` element opened up to fill `#title-prefix` with `<slot name="event-extra" :time-entry="dayEvent.event.timeEntry" />`, behind `v-if="$slots['event-extra']"`. | 04-07 | Re-apply the open tag, the template and the closing tag around upstream's props. |
| `resources/js/packages/ui/src/FullCalendar/TimeEntryCalendar.vue` | `CalendarDayColumn` forwards `event-extra` (`<template v-if="$slots['event-extra']" #event-extra="slotProps"><slot name="event-extra" v-bind="slotProps" /></template>`) beside the `day-overlay` forwarding. | 04-07 | Re-add the template next to the `day-overlay` forwarding. |
| `resources/js/Pages/Calendar.vue` | Import of `OutlookSelectionBar` and `<OutlookSelectionBar v-if="outlook.labels.value" />` after `TimeEntryCalendar` (2 lines). | 04-05 | Re-add the import and the element after the calendar. |
| `resources/js/Pages/Calendar.vue` | Import of `OutlookEntryBadge` and the `#event-extra="{ timeEntry }"` fill rendering `<OutlookEntryBadge :time-entry-id="timeEntry.id" />`, gated by `outlook.labels.value`, among the other fork slot fills. | 04-07 | Re-add the import and the slot fill. |

Accessibility note (04-07 assumption): the core event block carries its own `aria-label` (the entry
title), so the badge's `sr-only` text is not part of the entry's accessible name; the visible icon and
its `title` tooltip ("Created from an Outlook meeting") carry the origin. Changing the core `aria-label`
would add a second core touch, so the UI-SPEC's "accessible name ends with it" is accepted as not met.

### New files inside core directories

| File | Purpose |
| --- | --- |
| `resources/js/packages/ui/src/FullCalendar/FullCalendarEventContent.test.ts` | Seam guard: without `title-prefix` content the title row renders exactly as upstream; with content it comes first. |

`lang/en/microsoft365.php` and `lang/es/microsoft365.php` (fork files from earlier phases, inside the
core `lang/` directory) gained 44 calendar keys each (conversion form, multi-select, selection bar, batch
results, `from_meeting`).

### Fork-owned paths

| Path | Content |
| --- | --- |
| `app/Microsoft365/database/migrations/2026_11_17_000001_create_outlook_meeting_links_table.php` | `outlook_meeting_links` table (meeting to time entry link). |
| `app/Microsoft365/Models/OutlookMeetingLink.php` | Link model. |
| `app/Microsoft365/TimeEntries/CoreTimeEntryCreator.php` | Adapter that creates entries through the core time-entry path (contract-guarded). |
| `app/Microsoft365/Http/Requests/MeetingConversionRequest.php`, `app/Microsoft365/Http/Controllers/MeetingConversionController.php` | Single and batch conversion endpoint. |
| `app/Microsoft365/Http/Controllers/OutlookMeetingController.php`, `app/Microsoft365/Http/Middleware/ShareMicrosoftInertiaData.php`, `app/Microsoft365/routes/microsoft365.php` | Edited fork files: converted meetings leave the read and it returns `linked_time_entry_ids`; the shared `urls.convert`; the `microsoft.meetings.convert` route (web group, so `openapi.json` stays untouched). |
| `resources/js/m365/calendar/` | New: `OutlookConvertForm`, `OutlookAssignResults`, `OutlookSelectionBar`, `OutlookEntryBadge`, `useOutlookSelection`, `conversionApi`, `lastProject` (with tests); edited: ghost layer, ghost detail, hover card, context items, `meetingsApi`, `useOutlookMeetings` and `resources/js/m365/types.ts`. |
| `tests/Feature/Microsoft365/` | New `OutlookMeetingConversionTest`, `OutlookMeetingLinkLifecycleTest`; extended `OutlookCalendarPropTest`, `OutlookMeetingEndpointTest`, `OutlookMeetingPrivacyTest`. |
| `tests/Unit/Microsoft365/CoreTimeEntryCreatorContractTest.php` | Guard on the core time-entry contract the adapter relies on. |
| `e2e/outlook-convert.spec.ts` | Browser tests of single and batch conversion and the entry marker (04-08). |

### Hot files deliberately not touched

No Phase 4 commit edits these, so they cannot conflict because of this phase:

- `app/Http/Controllers/Api/V1/TimeEntryController.php`
- `app/Http/Requests/V1/TimeEntry/TimeEntryStoreRequest.php`
- `app/Models/TimeEntry.php`
- `app/Service/DeletionService.php`
- `app/Service/MemberService.php`
- `routes/api.php`
- `routes/web.php`
- `openapi.json`
- `resources/js/utils/useTimeEntriesMutations.ts`
- `resources/js/packages/ui/src/TimeEntry/TimeEntryCreateModal.vue`
- `resources/js/packages/ui/src/TimeTracker/TimeTrackerProjectTaskDropdown.vue`
- `resources/js/packages/ui/src/Tag/TagDropdown.vue`

### Reconciliation (04-09)

Checked against the real phase diff before the release:
`git diff --name-only 4678af6e HEAD -- . ':!resources/js/m365' ':!app/Microsoft365' ':!tests/Feature/Microsoft365' ':!tests/Unit/Microsoft365' ':!docs' ':!.planning' ':!lang/en/microsoft365.php' ':!lang/es/microsoft365.php'`
(base `4678af6e`, the commit that added the Phase 4 plans) lists six paths, and each one has a row
above: `Calendar.vue`, `CalendarDayColumn.vue`, `FullCalendarEventContent.vue`,
`FullCalendarEventContent.test.ts`, `TimeEntryCalendar.vue` and `e2e/outlook-convert.spec.ts`. None
of the hot files listed above appears in the diff. No core path is left unexplained by a Phase 4 plan.

After the plans merged, four test-only fixes under `tests/Feature/Microsoft365/` (fork-owned) aligned
exact assertions with the shipped behaviour: `linked_time_entry_ids` in the meetings response
(`OutlookMeetingEndpointTest`, `OutlookMeetingPrivacyTest`) and the resolved `:attribute` in one
validation message (`OutlookMeetingConversionTest`). No core file changed.

## Phase 5 (Smart meeting suggestions)

Built from the Phase 5 plan summaries and reconciled by 05-14 against the real phase diff. Phase 5
was designed to edit no core file; one orchestrator follow-up to 05-11 widened an existing fork slot
condition in `Calendar.vue`. Everything else lives in fork-owned paths.

### Core files edited

| File | Change | Plan | Merge note |
| --- | --- | --- | --- |
| `resources/js/Pages/Calendar.vue` | The existing `#toolbar-extra` fill condition (line 174) widened from `outlook.calendar.value` to `outlook.calendar.value \|\| outlook.canAct.value`, so `OutlookCalendarControls` (and its Confirm-all button) mounts whenever meetings can be acted on, test-hook mode included. One line, no new import or element. | 05-11 follow-up (`b0412651`, "fix(05-11)") | Re-apply the widened condition on the `#toolbar-extra` template when taking upstream's file. |

### New files inside core directories

None.

`lang/en/microsoft365.php` and `lang/es/microsoft365.php` (fork files from earlier phases, inside the
core `lang/` directory) gained 46 calendar keys each (pre-assignment, suggestion reasons, series
actions, Confirm-all), and `show_dismissed_help` was reworded in both to mention ignored series. In
the Spanish file `create_entry` was also shortened to "Crear registro" so the panel footer fits
(`3077bdb3`, "fix(05-10)").

### Fork-owned paths

| Path | Content |
| --- | --- |
| `app/Microsoft365/Suggestions/` | New: `ProjectSuggestionEngine`, `MeetingSuggester`, `MeetingSignals`, `MeetingSignalInput`, `SeriesAssignmentResolver`, `SeriesKey`, `SubjectTokenizer`, `SuggestionHistory`, `BookableProjects`, `Assignment`, `Suggestion`, `Reason`, `MeetingHints`. |
| `app/Microsoft365/database/migrations/2026_11_18_000001_add_series_and_signals_to_outlook_meeting_links.php`, `..._000002_add_attendees_to_outlook_meetings.php`, `..._000003_create_outlook_series_settings_table.php` | Additive migrations with `down()`: series, signal and prefill columns on `outlook_meeting_links` (with backfill), attendee columns on `outlook_meetings`, the `outlook_series_settings` table. |
| `app/Microsoft365/Models/OutlookSeriesSetting.php`, `app/Microsoft365/Http/Controllers/OutlookSeriesController.php` | New: per-user series settings (ignore, forget) and their endpoints. |
| `app/Microsoft365/Http/Controllers/OutlookMeetingController.php`, `MeetingConversionController.php`, `app/Microsoft365/Http/Requests/MeetingConversionRequest.php`, `app/Microsoft365/Http/Resources/OutlookMeetingResource.php`, `app/Microsoft365/Graph/OutlookMeetingSyncService.php`, `app/Microsoft365/Graph/GraphCalendarClient.php`, `app/Microsoft365/Models/OutlookMeeting.php`, `app/Microsoft365/Models/OutlookMeetingLink.php`, `app/Microsoft365/routes/microsoft365.php` | Edited fork files: suggestions and pre-assignment in the meetings read, series-aware conversion and Confirm-all, attendee sync (Graph `$select` gains `attendees`, same `Calendars.Read` scope), series routes (web group, `openapi.json` untouched). |
| `resources/js/m365/calendar/` | New: `OutlookPreassignment`, `OutlookProjectDot`, `OutlookSuggestionPicks`, `OutlookConfirmAll`, `suggestions.ts`, `suggestionReason.ts` (with tests); edited: ghost layer, ghost detail, meeting summary, hover card, context items, convert form, calendar controls, assign results, selection bar test, `useOutlookMeetings`, `conversionApi` and `resources/js/m365/types.ts`. |
| `resources/js/branding/contrast.test.ts` | Fork test file (Phase 3.2): new `projectDotRingCases` rows for the project dot ring against the meeting fill, hover fill and popover surface. |
| `tests/Feature/Microsoft365/` | New `OutlookMeetingSuggestionTest`, `OutlookSeriesAssignmentTest`, `OutlookSeriesSettingsTest`; extended `OutlookCalendarPropTest`, `OutlookMeetingConversionTest`, `OutlookMeetingEndpointTest`, `OutlookMeetingPrivacyTest`, `OutlookMeetingSyncTest`. |
| `tests/Unit/Microsoft365/` | New `MeetingSignalsTest`, `ProjectSuggestionEngineTest`, `SubjectTokenizerTest`; extended `GraphCalendarClientTest`. |
| `docs/m365/DECISIONS-graph.md` | Phase 5 Graph decision D-09: `attendees` added to the production `$select` (same `Calendars.Read` scope) and its storage rules. |
| `e2e/outlook-suggestions.spec.ts` | Browser proofs of one-click confirm, bulk confirm, the learned prefill and the series actions (05-13). |

### Hot files deliberately not touched

No Phase 5 commit edits these: `app/Http/Controllers/Api/V1/TimeEntryController.php`,
`app/Http/Requests/V1/TimeEntry/TimeEntryStoreRequest.php`, `app/Models/TimeEntry.php`,
`app/Models/Project.php`, `app/Service/DeletionService.php`, `app/Service/MemberService.php`,
`routes/api.php`, `routes/web.php`, `openapi.json`, `resources/js/utils/useTimeEntriesMutations.ts`,
`resources/js/packages/ui/src/TimeEntry/TimeEntryCreateModal.vue`,
`resources/js/packages/ui/src/TimeTracker/TimeTrackerProjectTaskDropdown.vue`,
`resources/js/packages/ui/src/Tag/TagDropdown.vue`. `Calendar.vue` appears only with the one-line
05-11 follow-up above.

### Reconciliation (05-14)

Checked against the real phase diff before the release:
`git diff --name-only d71c5311 HEAD -- . ':!resources/js/m365' ':!app/Microsoft365' ':!tests/Feature/Microsoft365' ':!tests/Unit/Microsoft365' ':!docs' ':!.planning' ':!lang/en/microsoft365.php' ':!lang/es/microsoft365.php'`
(base `d71c5311`, the commit that added the Phase 5 plans) lists three paths, and each one has a row
above: `resources/js/Pages/Calendar.vue`, `resources/js/branding/contrast.test.ts` and
`e2e/outlook-suggestions.spec.ts`. None of the hot files listed above appears in the diff. No core
path is left unexplained by a Phase 5 plan.

After the plans merged, five follow-up fixes landed: `7bee5345` (distinct Microsoft object id for a colleague in
`OutlookSeriesAssignmentTest`), `b0412651` (the `Calendar.vue` condition above), `3077bdb3` (shorter Spanish
`create_entry` and the matching `e2e/outlook-suggestions.spec.ts` assertions),
`e535b485` (Confirm-all popover anchored to its toolbar button through `:reference`, working around a
reka-ui nested-trigger issue, fork file `OutlookConfirmAll.vue`) and `2bb51e9c` (More actions menu
test hook rendered inside the menu, fork file `OutlookGhostDetail.vue`). Only `b0412651` touches a core file.

## Phase 6 (Out-of-sync detection)

Phase 6 makes two additive core edits, both in plan 06-16 and both marked in the code with a
"Fork seam (m365, Phase 6)" comment; no other core file changes (D-13). Everything else (the
out-of-sync detection, the daily job, the review endpoints and the calendar components) lives in
fork-owned paths.

### Core files edited

| File | Change | Plan | Re-apply after an upstream merge |
| --- | --- | --- | --- |
| `resources/js/packages/ui/src/FullCalendar/TimeEntryCalendar.vue` | New optional slot `context-menu-entry-extra` (`{ timeEntry }`) rendered as the first child of the completed-entry context menu branch (`contextMenuTimeEntry.end !== null`), only when the slot is filled, so without it the menu is exactly as before. `currentDate` is now destructured from `useCalendarNavigation`, and a new `goToDate(date)` sets it to that local day (`getLocalizedDayJsFromMinutes(date, 0)`) and calls `emitDatesChange()`, keeping the view mode; exposed through `defineExpose({ goToDate })`. No markup, style or behaviour change otherwise. | 06-16 | Re-add the slot right before upstream's Edit item in the completed-entry branch and re-add `goToDate` with `defineExpose`. If upstream gains its own navigation API (an exposed method or a prop that moves the current date), prefer it and point `Calendar.vue`'s navigator at it. |
| `resources/js/Pages/Calendar.vue` | Three imports (`OutlookSyncFlagMarker`, `OutlookEntryMenuItems`, `OutlookSyncFlagPanel`) and `onUnmounted`; a typed `calendarRef` on `TimeEntryCalendar` with `outlook.setCalendarNavigator((date) => calendarRef.value?.goToDate(date))` on mount and `outlook.setCalendarNavigator(null)` on unmount; `OutlookSyncFlagMarker` after `OutlookEntryBadge` in the existing `#event-extra` fill; a new `#context-menu-entry-extra` fill with `OutlookEntryMenuItems`; `OutlookSyncFlagPanel` right after `OutlookSelectionBar`. Every new fill is gated by `outlook.labels.value` like the existing ones; core props and handlers are unchanged. | 06-16 | Take upstream's file, then re-apply the fork fills and imports of every phase in this ledger, including these. |

### New files inside core directories

| File | Content | Plan |
| --- | --- | --- |
| `e2e/outlook-out-of-sync.spec.ts` | Browser proofs of the out-of-sync review: a moved flag reviewed from its marker and adjusted to Outlook, Keep, the confirmed Delete with the counter, the week jump, the entry menu, D-03 Move my entry here and a second entry. | 06-17 |

The new migration lives under the fork-owned `app/Microsoft365/database/migrations/`.

`lang/en/microsoft365.php` and `lang/es/microsoft365.php` (fork files inside the core `lang/`
directory) gained 47 calendar keys each (flag marker, review panel, counter, entry menu, moved
meeting, reasons and confirmations); no existing key changed.

### Fork-owned paths

| Path | Content |
| --- | --- |
| `app/Microsoft365/OutOfSync/` | New: `OutOfSyncRules`, `OutOfSyncApplier`, `OutOfSyncFlags`, `OutOfSyncLookups`, `OutOfSyncScope`, `LinkedSightings`, `Observation`, `ObservationKind`, `LinkState`, `Decision`, `DecisionAction`, `ApplyResult`. |
| `app/Microsoft365/Jobs/CheckOutOfSyncForUser.php`, `app/Microsoft365/Console/CheckOutOfSyncCommand.php` | New: the per-user check job and `m365:check-out-of-sync` (with `--dry-run`), scheduled daily at 05:30 Europe/Madrid from `Microsoft365ServiceProvider`, not from `app/Console/Kernel.php`. |
| `app/Microsoft365/Http/Controllers/OutOfSyncController.php`, `app/Microsoft365/TimeEntries/CoreTimeEntryUpdater.php`, `app/Microsoft365/Graph/EventLookup.php`, `EventLookupStatus.php` | New: the review endpoints (keep, adjust, move, delete), the single seam that updates or deletes a core time entry through the core model, and the direct `GET /me/events/{id}` lookup result. |
| `app/Microsoft365/database/migrations/2026_11_23_000001_add_sync_state_to_outlook_meeting_links.php` | Additive migration with `down()`: sync-state columns and snapshot backfill on `outlook_meeting_links`, the partial active-link unique index replacing the plain one, a lookup index. Already applied in production by the `sha-6d8a5cc` deploy. |
| `app/Microsoft365/Graph/GraphCalendarClient.php`, `OutlookMeetingSyncService.php`, `SyncOutcome.php`, `app/Microsoft365/Http/Controllers/OutlookMeetingController.php`, `MeetingConversionController.php`, `app/Microsoft365/Http/Middleware/ShareMicrosoftInertiaData.php`, `app/Microsoft365/Http/Resources/OutlookMeetingResource.php`, `app/Microsoft365/Models/OutlookMeetingLink.php`, `app/Microsoft365/Suggestions/MeetingHints.php`, `app/Microsoft365/Microsoft365ServiceProvider.php`, `app/Microsoft365/routes/microsoft365.php` | Edited fork files: detection during the interactive sync, flags in the meetings read and the Inertia props, review routes (web group, `openapi.json` untouched), the daily schedule. |
| `config/microsoft365.php` | Fork config file: new `out_of_sync` block (lookup budgets, stagger, daily time and timezone, lock and note lifetimes), plain values, no new environment variables (D-11). |
| `resources/js/m365/calendar/` | New: `OutlookSyncFlagMarker`, `OutlookSyncFlagPanel`, `OutlookSyncFlagCounter`, `OutlookEntryMenuItems`, `OutlookMovedMeeting`, `syncFlagReason.ts`, `describeBlock.ts` (with tests); edited: entry badge, calendar controls, context items, ghost layer, ghost detail, hover card, `useOutlookMeetings`, `meetingsApi`, `conversionApi` and `resources/js/m365/types.ts`. |
| `resources/js/branding/contrast.test.ts` | Fork test file (Phase 3.2): amber flag contrast rows (06-04). |
| `tests/Feature/Microsoft365/` | New `CoreTimeEntryUpdaterTest`, `OutOfSyncApplierTest`, `OutlookMovedMeetingTest`, `OutlookOutOfSyncActionTest`, `OutlookOutOfSyncJobTest`, `OutlookOutOfSyncReadTest`, `OutlookOutOfSyncScheduleTest`, `OutlookOutOfSyncSyncTest`; extended `OutlookCalendarPropTest`, `OutlookMeetingEndpointTest`, `OutlookMeetingLinkLifecycleTest`, `OutlookMeetingPrivacyTest`, `OutlookMeetingSuggestionTest`. |
| `tests/Unit/Microsoft365/` | New `CoreTimeEntryUpdaterContractTest`, `GraphEventLookupTest`, `OutOfSyncRulesTest`. |
| `docs/deploy/dokploy-compose.fork.yml` | `SOLIDTIME_MICROSOFT_*` interpolation also on scheduler and queue (06-15, D-20); release pin by 06-18. |
| `.claude/CLAUDE.md`, `.planning/PROJECT.md` | Project docs: the D-12 data-safety wording (06-05). Not application code. |

### Hot files deliberately not touched

No Phase 6 commit is meant to edit these:
`resources/js/packages/ui/src/FullCalendar/CalendarDayColumn.vue`,
`resources/js/packages/ui/src/FullCalendar/FullCalendarEventContent.vue`,
`resources/js/packages/ui/src/FullCalendar/useCalendarNavigation.ts` (only read: `goToDate` lives in
`TimeEntryCalendar.vue`), `app/Http/Controllers/Api/V1/TimeEntryController.php`,
`app/Http/Requests/V1/TimeEntry/TimeEntryUpdateRequest.php`, `app/Console/Kernel.php`,
`routes/api.php` and `openapi.json`. The daily out-of-sync job is scheduled from the fork provider,
not from the core console kernel.

### Reconciliation (06-18)

Checked against the real phase diff before the release:
`git diff --name-only e3c56fc1 HEAD -- . ':!resources/js/m365' ':!app/Microsoft365' ':!tests/Feature/Microsoft365' ':!tests/Unit/Microsoft365' ':!docs' ':!.planning' ':!lang/en/microsoft365.php' ':!lang/es/microsoft365.php'`
(base `e3c56fc1`, the commit that added the Phase 6 plans) lists seven paths:
`resources/js/packages/ui/src/FullCalendar/TimeEntryCalendar.vue` and `resources/js/Pages/Calendar.vue`
(06-16, core files edited above), `e2e/outlook-out-of-sync.spec.ts` (06-17, new file above),
`config/microsoft365.php` (06-02, plus the `docs(06)` comment fix `75896711`),
`resources/js/branding/contrast.test.ts` (06-04) and `.claude/CLAUDE.md` (06-05), each with a row
above, and `e2e/outlook-convert.spec.ts`, which no Phase 6 plan explains: one added wait in the
create-project test (`6d8a5ccf`, "test(e2e)", an orchestrator CI-stability follow-up to the Phase 5
browser proofs, shipped in `sha-6d8a5cc`; fork test file, no application behaviour). None of the hot
files listed above appears in the diff (nor `TimeEntryStoreRequest.php` or `app/Models/TimeEntry.php`).

## Phase 7 (Hardening & release)

### Upstream merge (07-01)

On 2026-11-26 the fork merged upstream solidtime-io/solidtime `main` at `d0f5e745`
(merge base `b46f0157`, 67 upstream commits) with a two-parent merge commit, never a rebase or a
squash (procedure: `docs/m365/UPSTREAM-MERGE.md`). The merge preview and the merge itself
conflicted in exactly four files, all ledgered in the first table:

| File | Resolution |
| --- | --- |
| `composer.json` | Upstream's `"laravel/passport": "^13.10.0"` followed by the fork's `"laravel/socialite": "^5.31"`; `socialiteproviders/microsoft` merged as is. |
| `composer.lock` | Upstream's lock (`git checkout --theirs composer.lock`), then `composer update laravel/socialite socialiteproviders/microsoft --no-scripts --no-install --ignore-platform-reqs`: 4 installs (laravel/socialite, league/oauth1-client, socialiteproviders/manager, socialiteproviders/microsoft), 0 updates; laravel/passport stays at upstream's v13.10.0. |
| `resources/js/Pages/Auth/Login.vue` | Upstream's file (typed props, `error` and `alternatives` slots) plus the import, `canRegister?: boolean` with default `false`, `v-if="canRegister"` on the register link and `<MicrosoftSignInButton />` right after the alternatives slot. |
| `resources/js/Pages/Profile/Show.vue` | Upstream's file (`confirmsWithPassword` block, managed-externally card) plus the import and `<MicrosoftConnectionForm />` right before the browser sessions form. |

Five files changed on both sides and merged cleanly with their fork seams intact: `.env.example`,
`app/Providers/FortifyServiceProvider.php`, `e2e/calendar-settings.spec.ts`, `e2e/profile.spec.ts`
and `tests/Feature/AuthenticationTest.php`. No conflict outside the ledger. Upstream added no
workflow file.

Check before and after every merge: `sh tests/Tools/m365-merge/ledger-check.sh` (every fork-modified
path is a row, every fork-added path is a row or sits under a ledgered directory, and the merge
preview conflicts only inside the ledger).

### Fork-owned paths

These paths were added before Phase 7 but not ledgered until now (except `tests/Tools/m365-merge/`,
new in 07-01). They do not exist upstream, so they never conflict.

| Path | Content |
| --- | --- |
| `docs/m365/` | Entra administrator guide, Entra app runbook, Graph decisions, this ledger and the upstream merge procedure (`UPSTREAM-MERGE.md`). |
| `docs/deploy/MICROSOFT-SIGNIN.md` | Operator notes for Microsoft sign-in on the Dokploy deployment. |
| `docs/deploy/backup-2026-10-19/` | Snapshot of the Dokploy compose taken on 2026-10-19 before the fork deploy, with its README. |
| `docs/deploy/github-support-ticket.md` | Draft of the GitHub support ticket about the fork's Actions. |
| `tests/Fixtures/M365/` | Sanitised Microsoft Graph captures (calendar view pages, lookups, scenarios, series, token response shape) used by the PHP tests. |
| `tests/Tools/m365-spike/` | Node spike tooling: Graph capture, sanitiser, fixture and docs validators, with their tests. |
| `tests/Tools/m365-merge/` | `ledger-check.sh`, the ledger completeness check and merge preview (07-01). |
| `tests/Unit/M365/` | Unit test over the Graph fixtures (`CalendarViewFixturesTest`). |

### New files inside core directories

| File | Content | Plan |
| --- | --- | --- |
| `e2e/outlook-off-switch.spec.ts` | Browser proof of the off switch (OPS-02): with the integration not configured, `/calendar` shows the user's time entry and no Outlook element (controls, lane, entry badge, selection bar, out-of-sync marker, sync button), and the page sends no request to `/m365/` or `/auth/microsoft/`. | 07-04 |

### Fork changes (no core file)

Phase 7 changes no core file after the merge. Its code and tests live in fork-owned paths:

| Path | Change | Plan |
| --- | --- | --- |
| `app/Microsoft365/Http/Middleware/EnsureNotImpersonating.php` | New: answers 404 while an administrator impersonates (`GraphAccessGuard::blocked()`); last middleware of `DELETE /user/microsoft`. | 07-02 |
| `app/Microsoft365/routes/microsoft365.php` | The Disconnect route gains `EnsureNotImpersonating`. | 07-02 |
| `app/Microsoft365/Http/Controllers/MicrosoftAuthController.php` | Connect (`redirect()` connect branch) and `callback()` answer 404 while impersonating, before any session write or gateway call; guest sign-in unchanged. | 07-02 |
| `app/Microsoft365/Http/Middleware/ShareMicrosoftInertiaData.php` | No `microsoft.account` on the profile while impersonating, so the Microsoft 365 card is hidden. | 07-02 |
| `app/Microsoft365/Graph/OutlookMeetingSyncService.php` | `purgeIfDisconnected()`: after traversing, the sync re-checks the account under its row lock and deletes the meetings and sync windows it stored when the user disconnected meanwhile; the sync then answers `not_connected`. | 07-03 |
| `tests/Feature/Microsoft365/MicrosoftImpersonationMatrixTest.php`, `MicrosoftDataCleanupTest.php`, `MicrosoftOffSwitchTest.php`, `tests/Unit/Microsoft365/ForkIsolationTest.php` | New test classes: the 14-route impersonation matrix with its route canary (07-02), the deletion matrix with the cascade guard and the disconnect-during-sync race (07-03), the off-switch sweep (07-04), and the static canaries (fork jobs dispatched only from fork console commands; every ledger path exists) (07-02). | 07-02, 07-03, 07-04 |
| `docs/m365/UPSTREAM-MERGE.md`, `tests/Tools/m365-merge/ledger-check.sh` | Merge procedure and ledger check (07-01, rows above). | 07-01 |
| `docs/deploy/MICROSOFT-SIGNIN.md`, `docs/deploy/dokploy-compose.fork.yml` | Operator doc brought in line with Phase 7; scheduler and queue run the image's own `healthcheck` script. | 07-05 |

### Hot files deliberately not touched

No Phase 7 commit after the merge edits these: `app/Service/DeletionService.php`,
`app/Service/MemberService.php` (deletion cleanup is database cascades from `users` and
`time_entries`, proven by `MicrosoftDataCleanupTest`), `app/Console/Kernel.php` (the daily check
stays scheduled from the fork provider), `routes/web.php`, `openapi.json`, `docker/prod/Dockerfile`
and `docker/prod/deployment/healthcheck` (the scheduler and queue health check lives in the fork
compose, which calls the image's existing script).

### Reconciliation (07-05)

Checked against the real tree before the release:
`git diff --name-only adcd05cb HEAD -- . ':!app/Microsoft365' ':!resources/js/m365' ':!tests/Feature/Microsoft365' ':!tests/Unit/Microsoft365' ':!docs' ':!.planning' ':!tests/Tools'`
(base `adcd05cb`, the 07-01 merge commit) lists one path, `e2e/outlook-off-switch.spec.ts`
(07-04, new file above). Before this section `sh tests/Tools/m365-merge/ledger-check.sh` printed
`NOT COVERED: e2e/outlook-off-switch.spec.ts`; with it the check prints
`ledger-check: OK (modified 40, added 580, conflicts 0)` against upstream `d0f5e745`. None of the
hot files above appears in the diff.

## Phase 8 (Project hour budgets and profitability)

Phase 8 lives in its own module, `app/Profitability/`, loaded by one provider. Core knows it through
two lines in `config/app.php`, one card on the project page and one sidebar item. Its routes are web
routes in the module (session and CSRF, never under `api/`), so `routes/web.php`, `routes/api.php` and
`openapi.json` are untouched. Project and account managers are fork tables, not core roles. Billable
enforcement (D-05) is a `TimeEntry::saving` listener and the renewal pause (D-18) a `Project::updated`
listener, both registered from the fork provider. The daily renewal is scheduled from the provider
too, never from `app/Console/Kernel.php`. `tests/Unit/Profitability/ProfitabilityIsolationTest.php`
checks these rules on every CI run.

### Core files edited

| File | Change | Plan | Re-apply after an upstream merge |
| --- | --- | --- | --- |
| `config/app.php` | One `use App\Profitability\ProfitabilityServiceProvider;` line and one `ProfitabilityServiceProvider::class` entry in the `providers` array, after `AppearanceServiceProvider::class`. | 08-01 | Re-add both lines next to the Microsoft 365 and appearance providers. |
| `resources/js/Pages/ProjectShow.vue` | One import (`ProjectSummaryCard` from `@/profitability/ProjectSummaryCard.vue`) and one `<ProjectSummaryCard :project-id="projectId" />` between the header `MainContainer` and the next `MainContainer`. The card renders nothing unless the shared `profitability` prop carries the project's summary URL. | 08-06 | Take upstream's file, then re-add the import and the element after the header container. |
| `resources/js/Layouts/AppLayout.vue` | One import (`useProfitabilityNav` from `@/profitability/labels`), `const profitabilityNav = useProfitabilityNav();`, and one `NavigationSidebarItem v-if="profitabilityNav.visible"` (title, icon, current and href from it) right after the Goals item. | 08-12 | Take upstream's file, then re-add the import, the const and the item after Goals. |
| `e2e/time.spec.ts` | One test (near line 1817) renamed to "...with a manually chosen Non Billable on a billable project is saved as billable (fork D-05)", with a "Fork seam (profitability, Phase 8, D-05)" comment: it now expects `billable: true` after both saves and the Billable option in the reopened modal. Upstream asserted the manual override was kept. | 08-07 | Keep upstream's file and re-apply the rename, the comment and the `true` assertions to that one test. If upstream changes the test, re-derive it from D-05: time on a billable project is always billable. |
| `e2e/calendar.spec.ts` | The same D-05 change to the calendar edit-modal test (near line 166): renamed, commented, expects `billable: true` and the Billable option. | 08-07 | As for `e2e/time.spec.ts`. The file also carries the weekends seam of the first table. |
| `tests/Unit/Endpoint/Api/V1/TimeEntryEndpointTest.php` | In `test_update_multiple_refreshes_billable_rate_on_updates_time_entries`, the second entry (created not billable on a billable project) is asserted `billable: true` with the project's `billable_rate`, under a "Fork seam (profitability, Phase 8, D-05)" comment. | orchestrator `80b2670e` (08) | Keep upstream's file and re-apply the two expected values and the comment to that one assertion. |

### New files inside core directories

| File | Content | Plan |
| --- | --- | --- |
| `config/profitability.php` | Fork config: the profitability timezone (Europe/Madrid), the daily renewal time and the module defaults. Plain values, no `env()` call. | 08-02 |
| `lang/en/profitability.php`, `lang/es/profitability.php` | The module's copy (UI-SPEC copywriting contract), with the same keys in both files (`ProfitabilityLangTest`). Money copy sits under `money`, admin copy under `admin`. | 08-02 |
| `resources/js/Pages/Profitability.vue` | The Inertia page entry: a thin wrapper that renders `resources/js/profitability/ProfitabilityPage.vue`. | 08-12 |
| `e2e/profitability-contract.spec.ts` | Browser proof of the contract workflow: monthly terms from the project card (hours sold and consumed), an uneven quarter planned in the plan grid, the project in the Profitability Projects tab. | 08-19 |
| `e2e/profitability-access.spec.ts` | Browser proof of access and money redaction: an unassigned employee sees no item and gets a 404; made project manager in Settings, they see only the Projects tab and no money text. | 08-19 |

### Fork-owned paths

| Path | Content |
| --- | --- |
| `app/Profitability/` | The module: provider, routes (contracts, plan, views, settings, assignments), migrations (contract, assignment and people tables), models, access scope, period calendar and materializer, reporting (consumption, balances, projection, client rollup, chargeability), billable enforcement and the two console commands. |
| `resources/js/profitability/` | The frontend: project summary card, Profitability page and its Projects, Clients, People and Settings views, contract editor, plan grid, charts, API clients and formatting, each with its Vitest spec. |
| `tests/Feature/Profitability/` | Feature tests of the module, including `AuthorizationMatrixTest` (every route against every scope, route canary, money-key scans, 08-19). |
| `tests/Unit/Profitability/` | Unit tests of the module, including `ProfitabilityIsolationTest` (static isolation canaries, 08-19). |

### Hot files deliberately not touched

No Phase 8 commit edits these: `routes/web.php`, `routes/api.php`, `openapi.json`,
`app/Service/PermissionStore.php`, `app/Enums/Role.php`, `app/Models/TimeEntry.php`,
`app/Models/Project.php`, `app/Http/Controllers/Api/V1/TimeEntryController.php` and
`app/Console/Kernel.php`. Billable enforcement and the renewal pause are model listeners registered
from the fork provider. Core roles and permissions stay as upstream ships them.

### Reconciliation (08-19)

Checked against the real tree before the release:
`git diff --name-only 5971ab1a HEAD -- . ':!app/Profitability' ':!resources/js/profitability' ':!tests/Feature/Profitability' ':!tests/Unit/Profitability' ':!docs' ':!.planning'`
(base `5971ab1a`, the parent of the first Phase 8 commit `832fa661`) lists twelve paths. Each one has a
row above. The core files edited are `config/app.php` (08-01), `resources/js/Pages/ProjectShow.vue`
(08-06), `e2e/time.spec.ts` and `e2e/calendar.spec.ts` (08-07), `resources/js/Layouts/AppLayout.vue`
(08-12) and `tests/Unit/Endpoint/Api/V1/TimeEntryEndpointTest.php` (orchestrator `80b2670e`). The new
files are `config/profitability.php`, `lang/en/profitability.php` and `lang/es/profitability.php` (08-02),
`resources/js/Pages/Profitability.vue` (08-12), and `e2e/profitability-contract.spec.ts` and
`e2e/profitability-access.spec.ts` (08-19). None of the hot files above appears in the diff. Before this
section, `sh tests/Tools/m365-merge/ledger-check.sh` reported `e2e/time.spec.ts`,
`resources/js/Pages/ProjectShow.vue` and `tests/Unit/Endpoint/Api/V1/TimeEntryEndpointTest.php` as not in
the ledger. It also reported `config/profitability.php`, `resources/js/Pages/Profitability.vue` and every
file of the four fork-owned directories as not covered. With this section the check prints
`ledger-check: OK (modified 43, added 725, conflicts 0)` against upstream `d0f5e745`.

## Phase 9 (People assignment and occupancy)

Phase 9 extends the Phase 8 module, `app/Profitability/`; it adds no module and no provider. Each
concern has its own web-group route file in the module (`planning-calendars.php`,
`planning-days-off.php`, `planning-overrides.php`, `planning-allocations.php`,
`planning-occupancy.php`, `planning-my-assignments.php`, all under `app/Profitability/routes/`), loaded
by the existing provider: session and CSRF, never under `api/`. The Dashboard card reads a second
shared prop, `workPlanning`, from the fork middleware
`app/Profitability/Http/Middleware/ShareWorkPlanningInertiaData.php`, which the fork provider pushes onto
the `web` group; core `ShareInertiaData` stays untouched. No core route is added and `openapi.json` does
not change. Backend names say "allocation" (Phase 8 owns "assignment" for project and account
managers); the UI says "assignments". `tests/Unit/Profitability/ProfitabilityIsolationTest.php` keeps
checking these rules on every CI run.

### Core files edited

| File | Change | Plan | Re-apply after an upstream merge |
| --- | --- | --- | --- |
| `resources/js/Pages/Dashboard.vue` | One import (`MyAssignmentsCard` from `@/profitability/MyAssignmentsCard.vue`) and one `<MyAssignmentsCard />` element between the card grid `MainContainer` and the `MainContainer` of `ThisWeekOverview`. The card renders nothing unless the shared `workPlanning` prop is enabled for the caller. | 09-15 | Take upstream's file, then re-add the import and the element before the This week container. |
| `resources/js/Pages/ProjectShow.vue` | A second fork element: one import (`ProjectAssignmentsCard` from `@/profitability/ProjectAssignmentsCard.vue`) and one `<ProjectAssignmentsCard :project-id="projectId" />` right after the Phase 8 `<ProjectSummaryCard :project-id="projectId" />`. The card renders nothing unless the shared `profitability` prop carries the project's assignments URL. | 09-11 | Take upstream's file, re-add the Phase 8 summary card (see the Phase 8 table), then this import and element right after it. |
| `.github/workflows/phpunit.yml` | `timeout-minutes` 10 to 20: with the fork suites (2,800+ tests) one PostgreSQL job finished its tests right at the 10-minute limit and was cancelled. | orchestrator (Phase 9) | Take upstream's file, then set `timeout-minutes: 20` on the `phpunit` job again. |

### Core files edited earlier and changed again

| File | Change | Plan |
| --- | --- | --- |
| `lang/en/profitability.php`, `lang/es/profitability.php` | The Phase 9 groups (assignments, occupancy, my assignments, days off, holiday calendars and overrides under `admin`), with the same keys in both files (`ProfitabilityLangTest`). Fork files since 08-02, so no upstream conflict is expected. | 09-03 |

### New files inside core directories

| File | Content | Plan |
| --- | --- | --- |
| `e2e/profitability-people.spec.ts` | Browser proofs of Phase 9: an Admin creates a holiday calendar and assigns it to a person; a project manager is blocked above the person's free hours, then saves; an employee sees the Dashboard card and marks days off; the project manager and the employee see no money. | 09-17 |

### Fork-owned paths

| Path | Phase 9 content |
| --- | --- |
| `app/Profitability/` | The planning tables (holiday calendars and holidays, the calendar of each person, days off, absence overrides, project allocations) in `2026_12_02_000001_create_profitability_planning_tables.php`, the absence loader and resolver, the availability, allocation, occupancy and over-allocation services, six controllers (holiday calendars, days off, overrides, project allocations, Occupancy view, my assignments), their requests, the six `planning-*.php` route files and the `ShareWorkPlanningInertiaData` middleware. |
| `resources/js/profitability/` | The Team assignments card of the project page, the Occupancy view, the My assignments Dashboard card, the days off dialog, the holiday calendars card and editor, the allocation meter and their API clients, each with its Vitest spec. |
| `tests/Feature/Profitability/` | Feature tests of the planning routes and services, including `PlanningAuthorizationMatrixTest` (the 21 Phase 9 routes against every scope, route canary, money-key, note, member and project scans, 09-17). |
| `tests/Unit/Profitability/` | Unit tests of the absence resolver, the allocation rules, the available hours calculator and the isolation canaries. |

### Hot files deliberately not touched

No Phase 9 commit edits these: `routes/web.php`, `routes/api.php`, `openapi.json`,
`app/Service/PermissionStore.php`, `app/Enums/Role.php`, `app/Http/Middleware/ShareInertiaData.php`,
`resources/js/Components/Dashboard/DashboardCard.vue` and `resources/js/packages/ui/src/Modal.vue`.
Project managers and Owner/Admin access come from the Phase 8 access scope; core roles and permissions
stay as upstream ships them. The Dashboard card and the dialogs reuse the core card and modal
components without changing them.

### Reconciliation (09-17)

Checked against the real tree before the release:
`git diff --name-only ec9b94fa HEAD -- . ':!app/Profitability' ':!resources/js/profitability' ':!tests/Feature/Profitability' ':!tests/Unit/Profitability' ':!docs' ':!.planning'`
(base `ec9b94fa`, the parent of the first Phase 9 commit `19e8c43a`) lists five paths. Each one has a
row above: the core files edited `resources/js/Pages/Dashboard.vue` (09-15) and
`resources/js/Pages/ProjectShow.vue` (09-11), the fork language files `lang/en/profitability.php` and
`lang/es/profitability.php` (09-03), and the new `e2e/profitability-people.spec.ts` (09-17). None of
the hot files above appears in the diff. Before this section, `sh tests/Tools/m365-merge/ledger-check.sh`
reported `resources/js/Pages/Dashboard.vue` as not in the ledger and `e2e/profitability-people.spec.ts`
as not covered. With this section the check prints
`ledger-check: OK (modified 44, added 804, conflicts 0)` against upstream `ec74a1d8`
(merge base `d0f5e745`).

## Phase 9.1 (Way of working: plan vs actual)

Phase 9.1 extends the Phase 8 module, `app/Profitability/`; it adds no module, no provider and edits no
core file. Month closing, moving hours, the month review and plan against actual live in the module,
with four more web-group route files (`closing-months.php`, `closing-move.php`, `closing-settings.php`,
`closing-review.php`, all under `app/Profitability/routes/`), loaded by the existing provider: session
and CSRF, never under `api/`. No core route is added and `openapi.json` does not change.

### Core files edited

None.

### Core files edited earlier and changed again

| File | Change | Plan |
| --- | --- | --- |
| `lang/en/profitability.php`, `lang/es/profitability.php` | The Phase 9.1 copy (closed-month errors, my month, close and move dialogs, month review, closing settings, occupancy cells and team figures), with the same keys in both files (`ProfitabilityLangTest`); the tile label `occupancy.kpi.assigned` became "Assigned (team average)". Fork files since 08-02, so no upstream conflict is expected. | 09.1-01, 09.1-07 |
| `e2e/profitability-people.spec.ts` | The last assertion of the Occupancy-tab test reads the assigned hours from the meter's value text: the cell now shows a share of the available hours. | 09.1-07 |

### New files inside core directories

| File | Content | Plan |
| --- | --- | --- |
| `e2e/profitability-closing.spec.ts` | Browser proofs of Phase 9.1: the Owner saves the closing rules and an employee closes, is refused a time entry and reopens; an employee moves part of an entry of last month and the target project's month review lists it; the employee and the project manager see no money. | 09.1-09 |

### Fork-owned paths

| Path | Phase 9.1 content |
| --- | --- |
| `app/Profitability/` | The closing tables (settings, lengths, month closures, project moves) in `2026_12_29_000001_create_profitability_closing_tables.php`, the `Closing/` calendar, guard and services, the closed-month exception, the `AtomicBulkTimeEntries` middleware, three new controllers and their requests, and the four `closing-*.php` route files. |
| `resources/js/profitability/` | The month lines, close and move dialogs, month review, closing settings card and the plan against actual figures of Occupancy and the Dashboard card, with their API clients and Vitest specs. |
| `tests/Feature/Profitability/` | Feature tests of the lock, the closing, move, settings and review routes, the support trait `Support/InteractsWithClosing.php` and the extended access matrices. |
| `tests/Unit/Profitability/` | Unit tests of the closing calendar, missing hours and the split plan. |
| `docs/deploy/CIERRE-DE-MES.md` | One-page owner note in Spanish: how a month closes, what each role does and what to prepare before the first close. |

### Hot files deliberately not touched

No Phase 9.1 commit edits these: `app/Models/TimeEntry.php`,
`app/Http/Controllers/Api/V1/TimeEntryController.php`, `app/Http/Kernel.php`, `routes/web.php`,
`routes/api.php`, `openapi.json`, `app/Service/PermissionStore.php`,
`app/Http/Middleware/ShareInertiaData.php`, `resources/js/Pages/Dashboard.vue`,
`resources/js/Pages/ProjectShow.vue` and `resources/js/packages/ui/src/Modal.vue`. The new screens sit
inside the Phase 8 and Phase 9 cards that those pages already render.

### Seams a merge must check

The closed-month lock hangs on core behaviour that no core file of the fork shows. A merge can switch it
off without a conflict, so check both after every upstream merge. `ClosedMonthLockTest` covers the write
endpoints in CI.

| Seam | What it depends on | If upstream changes it |
| --- | --- | --- |
| The `saving`, `deleting` and `updated` listeners of `TimeEntry`, registered in `app/Profitability/ProfitabilityServiceProvider.php` | Core writes and deletes time entries through Eloquent model events. | A write path moved to a query-builder insert, update or delete, or one that mutes model events, bypasses the lock (`saving`, `deleting`) and the record of moved hours (`updated`). Put it back on model writes or call `ClosedMonthGuard` from the new path. |
| `app/Profitability/Http/Middleware/AtomicBulkTimeEntries.php`, pushed to the `api` group by the same provider | The route names `api.v1.time-entries.update-multiple` and `api.v1.time-entries.destroy-multiple`, the `api` middleware group, and a refusal ending as an answer of 400 or above. | With a renamed route a bulk request stops being all or nothing and can leave half a selection changed. Update the names in the middleware's `ROUTES`. |

### Reconciliation (09.1-09)

Checked against the real tree:
`git diff --name-only 337f62cd HEAD -- . ':!app/Profitability' ':!resources/js/profitability' ':!tests/Feature/Profitability' ':!tests/Unit/Profitability' ':!docs' ':!.planning'`
(base `337f62cd`, the parent of the first Phase 9.1 commit `bd40fa8e`) lists four paths. Each one has a
row above: the fork language files `lang/en/profitability.php` and `lang/es/profitability.php`, the
changed `e2e/profitability-people.spec.ts` and the new `e2e/profitability-closing.spec.ts`. No core file
appears in the diff. Before this section, `sh tests/Tools/m365-merge/ledger-check.sh` reported
`e2e/profitability-closing.spec.ts` as not covered. With this section the check prints
`ledger-check: OK (modified 45, added 873, conflicts 11)` against upstream `b4ee40a3` (merge base
`d0f5e745`). The eleven files that conflict in a merge preview all have a row from an earlier phase;
Phase 9.1 touches none of them. Upstream still uses the two bulk route names above at that commit.

## Phase 10: people from the HR app and people without minimum hours

No core file is edited. Everything sits in paths that belong to the fork; `config/hr.php` is a new file.

| Path | Phase 10 content |
| --- | --- |
| `config/hr.php` | Address and read key of the HR app, from `HR_API_URL` and `HR_API_TOKEN`. |
| `app/Profitability/` | The `Hr/` client, rules and sync service, the hourly `profitability:sync-hr` command, the `hr_people` and `hr_syncs` tables, the `no_minimum` and `from_hr` columns and the `app/Profitability/routes/hr.php` routes. |
| `app/Microsoft365/Auth/MicrosoftUserProvisioner.php` | `create()`, shared by the first Microsoft sign-in and the HR sync. |
| `resources/js/profitability/` | The HR app card, the "No minimum hours" option and texts, and the read-only states of what the HR app owns. |
| `tests/Feature/Profitability/` and `tests/Unit/Profitability/` | Tests of the sync, its rules, its client and the access matrix rows. |
| `lang/en/profitability.php` and `lang/es/profitability.php` | The texts of both. |
| `e2e/profitability-people.spec.ts` | The browser case of a person without minimum hours. |
| `docs/deploy/CONEXION-RRHH.md` | One-page owner note in Spanish: how to connect it and what changes. |

### Seams a merge must check

| Seam | What it depends on | If upstream changes it |
| --- | --- | --- |
| `app/Microsoft365/Auth/MicrosoftUserProvisioner.php`, used by the HR sync | `MemberService::addMember` returns the member, and turns a placeholder with the same address into it. | People from the HR app are created without a member, or twice. `HrSyncTest` covers it in CI. |

## Phase 11: reminders

Two core pages get one small fork seam each, and all emails of the app carry the Untangle brand. Everything else sits in paths that belong to the fork.

| Path | Phase 11 content | On a merge |
| --- | --- | --- |
| `resources/js/Layouts/AppLayout.vue` | One import (`useRemindersNav` from `@/profitability/remindersApi`), `const remindersNav = useRemindersNav();` and one `NavigationSidebarItem v-if="remindersNav.visible"` after "Dashboard". | Keep upstream and add the three pieces again. |
| `resources/js/Pages/Profile/Show.vue` | One import (`ReminderEmailsForm` from `@/profitability/ReminderEmailsForm.vue`) and `<ReminderEmailsForm />` after the block of `NotificationSettingsForm`. It draws its own `SectionBorder`. | Keep upstream and add both again. |
| `app/Profitability/` | The items (Reminders folder), the email, its queued job, the `profitability:send-reminders` command, two controllers, `app/Profitability/routes/reminders.php` and the `reminder_*` tables. | Fork path. |
| `app/Microsoft365/Models/OutlookMeeting.php` | The scopes `notOfIgnoredSeries` and `notConverted`, shared by the calendar and the reminders. | Fork path. |
| `resources/views/emails/profitability-reminder.blade.php` | The email. | New file. |
| `config/mail.php` | `markdown.theme` is `untangle` instead of `default`. | Keep upstream and set the theme again. |
| `resources/views/vendor/mail/html/header.blade.php` | The Untangle logo on a dark bar, instead of the app name or the solidtime logo. | Keep the fork version. |
| `resources/views/vendor/mail/html/layout.blade.php` | The title, and `.header-bar` in the phone styles. | Keep upstream and add both again. |
| `resources/views/vendor/mail/html/message.blade.php` and `resources/views/vendor/mail/text/message.blade.php` | "Untangle" in the header and the footer, instead of the app name. | Keep upstream and change the name again. |
| `resources/views/vendor/mail/html/themes/untangle.css` | The email colours and type of the brand. `default.css` stays as upstream has it. | New file. |
| `public/images/untangle-mail-logo.png` | The logo of the emails, with its dark background baked in so dark mode cannot hide it. | New file. |
| `lang/en.json` | Rewords the three upstream email lines that name solidtime. | New file. The keys must match the texts in `resources/views/emails/`. |
| `resources/js/Pages/Reminders.vue` | The Inertia page entry of `/notifications`. | New file. |
| `resources/js/profitability/` | The Notifications page, the profile section and the Settings card. | Fork path. |
| `lang/en/profitability.php` and `lang/es/profitability.php` | The `reminders` and `admin.reminders` groups. | Fork path. |
| `e2e/profitability-reminders.spec.ts` | Browser proof of the page and the profile choice. | New file. |

If upstream adds its own `/notifications` page, the fork route of `app/Profitability/routes/reminders.php` has to move.
