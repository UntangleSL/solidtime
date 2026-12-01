---
status: awaiting_human_verify
trigger: "Two Playwright tests in e2e/profitability-people.spec.ts fail in CI run 46669325678 (chromium and firefox): :235 'a project manager assigns hours and is blocked above free hours' (Add person button never found) and :293 'an employee sees the assignment on the Dashboard and marks days off' (pickDate: calendar popover stays open after clicking a gridcell)."
created: 2026-12-01T00:00:00Z
updated: 2026-12-01T00:00:00Z
---

## Current Focus

bug_class: Bohrbug (both deterministic; failure 2 is date-dependent but deterministic for a given server date)
hypothesis: CONFIRMED (1) product a11y bug: Add person trigger named "Show popup"; (2) spec bug: pickDate clicks a day already selected in the To picker (To follows From), Reka deselects, DatePicker ignores undefined and stays open
next_action: add :aria-label to the Add person Button + vitest; rewrite pickDate to page to the target month by data-value and close with Escape when the day is already selected

reasoning_checkpoint:
  hypothesis: "(1) getByRole('button', {name:'Add person'}) never matches because Reka's ComboboxTrigger hardcodes aria-label='Show popup' and ProjectAssignmentsCard does not override it on the child Button. (2) The To pickDate clicks Dec 8, which DaysOffDialog already copied into To when From became Dec 8; Reka single-mode Calendar deselects a re-clicked selected day (emits undefined) and DatePicker.handleDateSelect returns before closing, so the popover stays open."
  confirming_evidence:
    - "CI snapshot: `button \"Show popup\" [ref=f3e196]: Add person` inside the card, card in edit mode (Save assignments / Discard changes)"
    - "reka-ui 2.10.3 ComboboxTrigger.js line 37 aria-label 'Show popup'; sibling cards (AbsenceProjectsCard, ManagersSettingsCard) pass :aria-label and ProjectAssignmentsCard does not"
    - "CI log: failure 2 at spec:325 (To), From pick at :324 passed"
    - "trace 37e6d2e1: Dec 2 selected by default, then 'Tuesday, December 8, 2026' data-selected=true in the To calendar; reka CalendarRoot.onDateChange sets modelValue undefined on same day; DatePicker returns early on undefined"
  falsification_test: "(1) If the accessible name were already 'Add person', the snapshot would show `button \"Add person\"`. (2) If the To click were not on a selected day, Dec 8 would not carry data-selected in the To calendar, or the From pick (Dec 2 selected, Dec 8 clicked) would also have stayed open"
  fix_rationale: "(1) aria-label on the child Button is the documented override (ComboboxTrigger wrapper comment) and fixes the real a11y name for screen readers; the spec's role query is correct. (2) DatePicker is an untouched upstream file (ledger policy) whose dead click is upstream behavior; the spec helper wrongly assumed every day click closes the picker. The helper now never clicks an already-selected day (Escape closes, the value is already right) and pages to the target month from the shown month, which also covers the month-end case where the default next working day falls in the next month"
  blind_spots: "Playwright cannot run locally; Escape closing only the popover relies on Reka DismissableLayer highest-layer handling (verified in source, not in a browser); the rest of test 1 after Add person (fill, Tab, save) has not been exercised in a browser"
  candidate_causes:
    - "code (product): ProjectAssignmentsCard Add person trigger lacks aria-label -> 'Show popup'"
    - "code (test): pickDate assumes any click closes the DatePicker"
    - "data/environment: server date (Dec 1) makes default next working day (Dec 2) < target (Dec 8), so To follows From to the target; on other dates (default > target) the To click would not hit a selected day"
    - "config: PM lacks can_edit -> eliminated, edit mode reached in snapshot"
  and_gate: "yes for (2): needs the To value to already equal the target (server date in the first days of the month, To-follows-From watcher) AND the click-on-selected dead click; the spec fix removes the dependence on both. No for (1): a single missing attribute"

## Symptoms

expected: both tests pass in chromium and firefox
actual: (1) `card.getByRole('button', { name: 'Add person' })` never resolves, 20 s timeout; (2) after clicking a day gridcell, `getByRole('gridcell').first()` stays visible for 5 s
errors: "locator.click: Target page, context or browser has been closed ... waiting for getByTestId('profitability-assignments-card').getByRole('button', { name: 'Add person' })"; "expect(locator).not.toBeVisible() failed Locator: getByRole('gridcell').first() Received: visible"
reproduction: CI Playwright job (no local DB/server)
started: first CI run of the 09-17 spec

## Eliminated

- hypothesis: the project manager lacks can_edit or the card never reaches edit mode
  evidence: CI snapshot shows the edit-mode footer (Unsaved changes: 0, Discard changes, Save assignments disabled) and the picker row
  timestamp: 2026-12-01T00:00:00Z

- hypothesis: the Add person button is rendered outside the card (portal) so the card-scoped locator misses it
  evidence: snapshot places the button inside the card's table row (ref f3e196 under table "Team assignments")
  timestamp: 2026-12-01T00:00:00Z

- hypothesis: pickDate is broken in general for DatePicker
  evidence: the From pick (spec:324) and the holiday pick in test 1 pass with the same helper
  timestamp: 2026-12-01T00:00:00Z

## Evidence

- timestamp: 2026-12-01T00:00:00Z
  checked: CI error-context snapshot for test :235 (199bf201...md)
  found: card is in edit mode (Save assignments [disabled], Discard changes, "Unsaved changes: 0" rendered); picker row renders `button "Show popup" [cursor=pointer]: Add person`
  implication: edit mode is reached and the PM can edit; the button exists inside the card but its accessible name is "Show popup", so getByRole name 'Add person' never matches

- timestamp: 2026-12-01T00:00:00Z
  checked: resources/js/packages/ui/src/combobox/ComboboxTrigger.vue and node_modules/reka-ui/dist/Combobox/ComboboxTrigger.js
  found: Reka hardcodes aria-label="Show popup"; the wrapper comment says to pass :aria-label on the child element to name the trigger. AbsenceProjectsCard.vue and ManagersSettingsCard.vue do that; ProjectAssignmentsCard.vue line ~831 does not
  implication: product a11y bug in ProjectAssignmentsCard: the Add person trigger is announced as "Show popup"

- timestamp: 2026-12-01T00:00:00Z
  checked: CI log lines 88-89 / 250-251 (stack of failure 2)
  found: failure 2 is at spec line 325, the SECOND pickDate (the To picker); the From pick at line 324 passed, and test 1 (holiday pickDate with nextClicks=1) passes
  implication: pickDate works in general; something specific to the To picker after From was picked

- timestamp: 2026-12-01T00:00:00Z
  checked: DaysOffDialog.vue lines 138-171, daysOffApi.nextWorkingDay
  found: From and To both default to the next working day after server today (Dec 1 2026 -> Dec 2); `watch(from)` moves To to From whenever To < From
  implication: after picking From = Dec 8, To is already Dec 8, so the To picker opens with Dec 8 selected

- timestamp: 2026-12-01T00:00:00Z
  checked: node_modules/reka-ui@2.10.3 dist/Calendar/CalendarRoot.js onDateChange; packages/ui Input/DatePicker.vue handleDateSelect
  found: single-mode Calendar sets modelValue = undefined when the clicked day equals the selected day (preventDeselect false); DatePicker.handleDateSelect returns early on undefined, before `open.value = false`
  implication: clicking the already-selected day is a dead click: the popover stays open and the value is unchanged

- timestamp: 2026-12-01T00:00:00Z
  checked: CI trace 37e6d2e1.../0-trace.trace (days-off test) DOM snapshots
  found: actions are gridcell /^8$/ twice; snapshots show "Wednesday, December 2, 2026" data-selected (defaults) and later "Tuesday, December 8, 2026" data-selected="true" when the To calendar is open
  implication: confirms the To click lands on the already-selected day -> deselect -> popover stays open

- timestamp: 2026-12-01T00:00:00Z
  checked: git log of resources/js/packages/ui/src/Input/DatePicker.vue; docs/m365/UPSTREAM-MERGE.md
  found: DatePicker.vue is an untouched upstream file; every fork change to an upstream file needs a ledger row (ledger-check in CI)
  implication: the dead click is upstream behavior; the spec helper assumed any day click closes the picker

## Resolution

root_cause: "(1) Product a11y bug: in ProjectAssignmentsCard the Add person Button inside `<ComboboxTrigger as-child>` had no aria-label, so Reka's hardcoded aria-label 'Show popup' was its accessible name and getByRole('button', {name: 'Add person'}) never matched; (2) Spec bug, AND-gated on the server date: DaysOffDialog defaults From/To to the next working day (Dec 2) and moves To along with From, so after From = Dec 8 the To picker already held Dec 8; pickDate clicked it, Reka's single-date Calendar deselects a re-clicked selected day (emits undefined), the upstream DatePicker ignores undefined before closing, and the popover stayed open"
fix: "(1) `:aria-label=\"label('assignments.add_person')\"` on the Add person trigger Button (same pattern as AbsenceProjectsCard / ManagersSettingsCard / TimezoneCombobox) plus a vitest asserting the name. (2) pickDate takes a YYYY-MM-DD date, pages from the month the calendar shows (first in-view `data-value`) to the date's month with 'Next page' / 'Previous page', and when the day is already `data-selected` closes the calendar with Escape instead of clicking it; the days-off test also asserts the POST body is {starts_on: day, ends_on: day}. Upstream DatePicker.vue untouched (ledger policy)"
oracle_type: "specified (UI-SPEC: Add person trigger text 'Add person'; ComboboxTrigger wrapper contract: name the trigger via :aria-label on the child) / derived (posted days-off range equals the picked day)"
verification:
  regression_test: "ProjectAssignmentsCard.test.ts 'names the Add person trigger \"Add person\", not Reka’s \"Show popup\"' RED before the fix (Received 'Show popup'), GREEN after"
  suite: "npx vitest run resources/js/profitability: 39 files, 510 tests passed"
  static: "prettier --check, eslint on the 3 changed files: clean; vue-tsc --noEmit: exit 0; tsc -p scratchpad/tsconfig.e2e-a781.json: no errors in e2e/profitability-people.spec.ts (pre-existing strict-index errors only in untouched e2e/utils/api.ts, e2e/utils/mailpit.ts, playwright/fixtures.ts)"
  e2e: "not runnable locally (no DB/server); spec path reasoned against trace 37e6d2e1 DOM (data-value / data-selected / data-outside-view on the cell triggers) and reka-ui 2.10.3 source (DismissableLayer Escape only dismisses the highest layer, so the days-off Dialog stays open)"
  guardrail_verdict: accepted (pending CI)
files_changed:
  - resources/js/profitability/ProjectAssignmentsCard.vue
  - resources/js/profitability/ProjectAssignmentsCard.test.ts
  - e2e/profitability-people.spec.ts
