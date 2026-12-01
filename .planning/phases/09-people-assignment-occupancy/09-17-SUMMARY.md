---
phase: 09-people-assignment-occupancy
plan: 17
subsystem: profitability-verification
status: complete
tags: [authorization-matrix, route-canary, money-scan, playwright, ledger, mergeability, d-03, d-04, d-09, d-10, peop-01, peop-02, peop-03, peop-04, peop-05, peop-06]
requires:
  - "09-04: AuthorizationMatrixTest::PLANNING_CONTROLLERS (the six Phase 9 controllers, excluded from the Phase 8 MATRIX)"
  - "09-06, 09-08, 09-09, 09-10: the 21 Phase 9 routes (calendars, days off, overrides, allocations, occupancy, my assignments)"
  - "09-11, 09-12, 09-13, 09-14, 09-15, 09-16: the Team assignments card, Occupancy view, holiday calendars card and editor, days off dialog, My assignments card, person calendar select and their test ids"
  - "Phase 8 08-19: AuthorizationMatrixTest pattern (savepoints, MONEY_KEY scan, canary), Playwright XSRF web-request pattern, ledger section format"
provides:
  - "tests/Feature/Profitability/PlanningAuthorizationMatrixTest.php: 21 routes x 7 scopes, route canary tied to PLANNING_CONTROLLERS, money-key, note, member-name and unmanaged-project scans"
  - "e2e/profitability-people.spec.ts: 4 browser proofs (calendar, allocation block, Dashboard card and days off, no money)"
  - "docs/m365/TOUCHED-CORE-FILES.md: ## Phase 9 (People assignment and occupancy) with reconciliation; ledger-check OK"
affects:
  - "09-18 (phase verification can cite the matrix, the browser proofs and the ledger check)"
  - "Wave 6 CI gate: Profitability PASS lines +5 (PlanningAuthorizationMatrixTest has 5 test methods), Playwright +4 tests"
requirements-completed: [PEOP-01, PEOP-02, PEOP-03, PEOP-04, PEOP-05, PEOP-06]
tech-stack:
  added: []
  patterns:
    - "Second matrix class sharing the Phase 8 canary: routes of PLANNING_CONTROLLERS must equal this MATRIX's keys, everything else must equal the Phase 8 MATRIX, so every profitability route is covered exactly once"
    - "Leak scans with a positive control: the scanned text (override note, other names, PB name and id) is shown to exist in an Owner or employee answer, so the negative scan cannot pass vacuously"
    - "Playwright date picking by day number between the 8th and the 14th, where the number appears once in the grid"
    - "Server months for web writes computed in Europe/Madrid with Intl.DateTimeFormat"
key-files:
  created:
    - tests/Feature/Profitability/PlanningAuthorizationMatrixTest.php
    - e2e/profitability-people.spec.ts
  modified:
    - docs/m365/TOUCHED-CORE-FILES.md
decisions:
  - "The money scan asserts that the set of scanned routes equals every MATRIX route whose success status is not 204, not only that it is non-empty"
  - "The employee is also allocated on PB in the fixture, so the project manager's PA card must carry the PB hours as a bare assigned_elsewhere_seconds total while the PB name and id stay absent"
  - "In the browser proofs the employee fixture is the project manager in tests 2 and 4 (one non-Owner user covers both roles); the money check is scoped to the fork surfaces (Occupancy view and My assignments card), not the core Dashboard"
metrics:
  duration: "~60 min"
  completed: 2026-12-01
  tasks: 3
  files: 3
estimate:
  tokens: 110000
  tasks: 3
actuals:
  tokens: 13800
  tasks: 3
  commits: 3
plan_head_before: 3e30cd3c6be03887a63ef1f19dd167f5a909ec78
plan_head_after: 5766a64e63e959550eefc4ce51ad57e6ff687ddd
---

# Phase 9 Plan 17: Phase 9 Authorization Matrix, Browser Proofs and Ledger Summary

One feature class checks all 21 Phase 9 routes for each of the 7 scopes. It also carries a route canary and scans every answer for money keys, override notes, other people's names and unmanaged projects. Four Playwright proofs cover calendars, the allocation block, the Dashboard card with days off, and the hours-only views. A `## Phase 9` ledger section brings `ledger-check: OK`.

## What was built

**Task 1, `PlanningAuthorizationMatrixTest` (commit `f6e2a448`).** The fixture is pinned to 2027-03-10. It has:
- client A with billable PA on a monthly contract, and client B with PB ("Quokka Rebrand");
- a "Madrid" calendar with a holiday on 19 March, followed by the employee;
- for the employee: a day off on 15 and 16 March, an extra day off on 25 March with an Admin note, and a 40 h working week;
- the employee's allocations on PA (20 h) and PB (10 h) this month, plus 2 h logged on PA;
- seven callers with distinct names: Owner, Admin, the account manager of A (manages no project), the project manager of PA, the employee, a core Manager, and a foreign Owner pointed at the tested organization.

Every route takes `{memberId}`, never `{member}`. Each write has a valid body, so the scope check answers and not validation. Expected statuses:
- **Owner and Admin only:** calendars, admin days off and overrides. All other scopes get 404.
- **Owner, Admin and the project manager:** allocations on PA and the Occupancy view.
- **Every member:** `/me/assignments` and `GET`/`POST /me/days-off`. The foreign Owner gets 404.
- **The employee only:** `DELETE /me/days-off/{dayOff}` on the employee's own day off. Owner and Admin included, everyone else gets 404 (IDOR proof).

The class has five tests:
- `test_every_planning_route_answers_as_the_matrix_says_for_every_scope`: 147 requests, each in a rolled-back savepoint. The failure message names route, scope and body. It also checks the employee's own `me.assignments` rows (PA 20 h with 2 h logged, then PB 10 h).
- `test_every_planning_route_is_in_the_matrix`: the names of routes served by a `PLANNING_CONTROLLERS` controller must equal the MATRIX keys. There must be 21 of them, every listed controller must serve at least one route, and every row must name the seven scopes in order.
- `test_no_planning_answer_carries_a_money_key`: a recursive `MONEY_KEY` scan over every 2xx JSON answer of every scope. The set of scanned routes must equal every route that answers with a body.
- `test_employee_answers_never_carry_override_notes_or_other_members`: no employee answer, whatever its status, contains the note or the six other names. `admin_days_off` comes without the note. Positive control: the Owner's overrides answer has the note and the Owner's Occupancy answer has the names.
- `test_project_manager_never_receives_names_of_projects_they_do_not_manage`: PB's name and id appear in no project manager answer. The PA card does show the employee's PB hours as a bare 10 h elsewhere. Positive control: the employee's own assignments do name PB.

**Task 2, `e2e/profitability-people.spec.ts` (commit `4c763829`).** Four tests:
1. **Holiday calendar.** The Owner opens `/profitability?view=settings` and adds the "Madrid" holiday calendar. The editor opens on it. The Owner adds "Founders Day", a weekday next month (POST 201, toast "Holiday added."), and closes the editor. Then the Owner picks "Madrid" for the employee in the People table (PUT 200, toast "Holiday calendar updated.").
2. **Allocation block.** Through web routes with the session and XSRF token, the Owner gives the employee a 40 h working week and makes them project manager. The employee opens the project, presses "Edit assignments", adds themselves and types 999 h. The cell error says "... has only ... free" and "Save assignments" is disabled. At 8 h the error clears, the save answers PUT 204, the toast says "Assignments saved." and the cell shows 8.
3. **Dashboard card and days off.** The Owner assigns 8 h this month through the web route. The employee's Dashboard card lists the project. "Manage days off" opens the "My days off" dialog. The employee adds one weekday (POST 201, toast "Days off added.", one row) and closes the dialog. The card's "Days off this month" line is visible.
4. **No money.** As project manager, the employee opens the Occupancy view, which lists their name. Neither that view nor the My assignments card on the Dashboard contains "Amount", "Cost", "Margin" or €/$/£.

**Task 3, ledger (commit `5766a64e`).**
- Line 1 now lists Phase 9.
- New section `## Phase 9 (People assignment and occupancy)` with:
  - an intro: module extended, six `planning-*.php` route files, the `workPlanning` prop from the fork middleware, no core route, no openapi change;
  - "Core files edited": `resources/js/Pages/Dashboard.vue` (09-15) and the second `resources/js/Pages/ProjectShow.vue` element (09-11), each with how to re-apply it;
  - "Core files edited earlier and changed again": the two lang files (09-03);
  - "New files inside core directories": the new e2e spec;
  - the four fork-owned paths with their Phase 9 content;
  - the eight hot files deliberately not touched;
  - the reconciliation.

## Gate results

- **Task 1:**
  - `php -l`: OK.
  - Pint `--test`: passed.
  - Full-app PHPStan (`phpstan.neon`, worktree autoload file): `[OK] No errors`.
  - Extra check: level-7 PHPStan on the test file alone, `[OK] No errors`, after adding `TestResponse<Response>` generics.
- **Route canary:** `artisan route:list --path=profitability --json`, filtered by the six controllers, prints `21 19`. All 21 names have a MATRIX row (`missing: []`).
- **Acceptance greps:** `PLANNING_CONTROLLERS` 2, route rows 21, `function test_` 5.
- **Task 2:** ESLint clean; Prettier "All matched files use Prettier code style!"; `playwright test --list` shows "Total: 4 tests in 1 file". Acceptance greps: test ids 6, `XSRF-TOKEN` 2.
- **Task 3:**
  - After `git fetch upstream --no-tags`, `sh tests/Tools/m365-merge/ledger-check.sh` prints `ledger-check: OK (modified 44, added 804, conflicts 0)`. That is against upstream `ec74a1d8`, merge base `d0f5e745`, re-run after the commit.
  - Before the section it printed `NOT IN LEDGER: resources/js/Pages/Dashboard.vue`, `NOT COVERED: e2e/profitability-people.spec.ts` and FAILED.
  - Isolation canaries `ProfitabilityIsolationTest` and `ForkIsolationTest`: `OK (6 tests, 205 assertions)`.
  - Acceptance greps: `^## Phase 9` 1, `Dashboard.vue` 3, the spec 3.
- **Reconciliation:** the diff from `ec9b94fa` (the parent of the first Phase 9 commit `19e8c43a`) lists five paths, each with a ledger row.
- **PlanningAuthorizationMatrixTest:** PENDING CI (orchestrator). If CI shows a status mismatch, that is a defect to report, never an expectation to weaken.
- **e2e/profitability-people.spec.ts:** PENDING CI (orchestrator, Playwright Tests).

## Deviations from Plan

**1. [Rule 3 - Blocking] Gate commands run in their worktree form.** As in 08-19, artisan, PHPStan and PHPUnit ran through worktree-first loaders kept in the scratchpad: `wt-artisan-a40b.php`, `wt-autoload-a40b.php` and `wt-phpunit-bootstrap-a40b.php`. The route canary ran from a scratchpad `.cjs` script. The checks are the same as the plan's.

**2. [Interpretation] The project manager and the employee are one user in the browser.** The Playwright fixtures give one non-Owner user. In tests 2 and 4 that employee is made project manager, so one person proves both "project manager" and "employee". The money check covers the two fork surfaces, the Occupancy view and the My assignments card. It does not scan the whole core Dashboard, whose core cards are outside this phase.

**3. [Robustness] Days-off count not asserted as an exact number.** The browser picks dates in its UTC month, while the server counts the Madrid month. Test 3 therefore asserts that the "Days off this month" line is visible, plus one row in the dialog, and not the exact count. Months sent to the server are computed in Europe/Madrid.

No production code changed.

## Known Stubs

None.

## Threat Flags

None. The plan adds tests and docs only.

## Self-Check: PASSED

- FOUND: tests/Feature/Profitability/PlanningAuthorizationMatrixTest.php
- FOUND: e2e/profitability-people.spec.ts
- FOUND: docs/m365/TOUCHED-CORE-FILES.md (## Phase 9)
- FOUND: f6e2a448, 4c763829, 5766a64e (ancestors of HEAD)
