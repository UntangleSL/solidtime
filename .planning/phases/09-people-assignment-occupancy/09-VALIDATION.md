---
phase: "09"
slug: "people-assignment-occupancy"
status: draft
nyquist_compliant: false
wave_0_complete: false
created: "2026-12-01"
---

# Phase 09 — Validation Strategy

> Per-phase validation contract for feedback sampling during execution. Derived from 09-RESEARCH.md "Validation Architecture".

## Test Infrastructure

| Property | Value |
|----------|-------|
| **Framework** | PHPUnit 12, Vitest 4.1 (happy-dom), Playwright 1.60 |
| **Config file** | `phpunit.xml`, `vitest.config.ts`, `playwright.config.ts` |
| **Quick run command** | `phpunit tests/Unit/Profitability` (local toolchain) and `npx vitest run resources/js/profitability` |
| **Full suite command** | CI: PHPUnit (PostgreSQL), PHPStan, Pint, ESLint, typecheck, Vitest, Playwright |
| **Estimated runtime** | ~60 s local quick; CI ~25 min |

## Per-Requirement Verification Map
| Req ID | Behavior | Test Type | Automated Command | File Exists? |
|--------|----------|-----------|-------------------|-------------|
| PEOP-01 | PM/Owner/Admin write allocations; AM-only, core Manager, Employee, placeholder, foreign org get 404; placeholder member cannot be raised; project without contract can be assigned; plan mismatch never blocks | feature | `phpunit tests/Feature/Profitability/ProjectAllocationsTest.php` | no, Wave 0 |
| PEOP-01 | Plan check math (match/under/over/no plan), month window, sums, unsaved count | unit (Vitest) | `npx vitest run resources/js/profitability/assignmentsMath.test.ts` | no, Wave 0 |
| PEOP-01 | `PlannedHoursResolver` stored + projected months, closed/ended/paused/archived contracts | unit | `phpunit tests/Unit/Profitability/PlannedHoursResolverTest.php` | no, Wave 0 |
| PEOP-01 | Assignments card: read/edit/empty/loading/error states, keyboard, add/remove person, 422 per cell, no card on 404 | unit (Vitest) | `npx vitest run resources/js/profitability/ProjectAssignmentsCard.test.ts` | no, Wave 0 |
| PEOP-02 | Pure decision table: new/raised/lowered/unchanged-in-over-month/null availability/ceiling floor | unit | `phpunit tests/Unit/Profitability/AllocationRulesTest.php` | no, Wave 0 |
| PEOP-02 | Raise rejected with free hours; lower and keep allowed; months turned over-allocated by later days off kept; past month 422; `removed_member_ids`; second PM rejected after first filled the month | feature | `phpunit tests/Feature/Profitability/AllocationOverAllocationTest.php` | no, Wave 0 |
| PEOP-02 | Race safety: lock statement precedes the sum read (query-log order), sorted lock order, all-or-nothing rollback | feature | `phpunit tests/Feature/Profitability/AllocationOverAllocationTest.php --filter lock` | no, Wave 0 (true concurrency = manual UAT) |
| PEOP-03 | Calendar CRUD, duplicate name/date 422, delete calendar un-links people, holiday CRUD, per-person calendar select; Owner/Admin only, others 404; cascade on member/org delete | feature | `phpunit tests/Feature/Profitability/HolidayCalendarsTest.php` | no, Wave 0 |
| PEOP-03 | Self days off: add/remove for own member only, normalisation to weekdays, no-working-days/overlap 422, Admin edits anyone's, employee cannot touch another member (no id accepted), over-allocated-months notice in response | feature | `phpunit tests/Feature/Profitability/DaysOffTest.php` | no, Wave 0 |
| PEOP-03 | Admin overrides CRUD and Owner/Admin-only; employee payload never contains override notes | feature | `phpunit tests/Feature/Profitability/AbsenceOverridesTest.php` | no, Wave 0 |
| PEOP-04 | `AbsenceResolver` table (holiday, day off, works, extra, weekend, overlaps, precedence A1) | unit | `phpunit tests/Unit/Profitability/AbsenceResolverTest.php` | no, Wave 0 |
| PEOP-04 | `AvailableHoursCalculator` with `$absentDates`: weekdays only, dated working-week change mid-range, null without week, existing cases unchanged | unit | `phpunit tests/Unit/Profitability/AvailableHoursCalculatorTest.php` | yes, extend |
| PEOP-04 | Chargeability uses calendar absence: available = week minus absent days; logged time on absence projects changes neither available nor internal hours; `absence_seconds` = calendar hours; team totals | feature | `phpunit tests/Feature/Profitability/ChargeabilityTest.php` | yes, rewrite two tests |
| PEOP-05 | Occupancy endpoint: Owner/Admin/PM see all people; AM-only/core Manager/Employee/placeholder 404; figures per month (available, assigned, logged), future months `logged_seconds` null, month-end timezone boundary, placeholder only with time; no money key | feature | `phpunit tests/Feature/Profitability/OccupancyViewTest.php` | no, Wave 0 |
| PEOP-05 | `AccessScope::views()`/`canViewOccupancy` decision table incl. AM+PM | unit | `phpunit tests/Unit/Profitability/AccessScopeTest.php` | yes, extend |
| PEOP-05 | Occupancy view states, sort by free hours, filter, over-allocation red, no-working-week cell | unit (Vitest) | `npx vitest run resources/js/profitability/OccupancyView.test.ts` | no, Wave 0 |
| PEOP-06 | `/me/assignments`: only the caller's own rows, assigned/logged per project for the Madrid month, remaining math, days off count; placeholder/non-member 404; no money key | feature | `phpunit tests/Feature/Profitability/MyAssignmentsTest.php` | no, Wave 0 |
| PEOP-06 | `workPlanning` prop shape per role, `profitability` still exactly `['enabled'=>false]` for an employee, no money anywhere | feature | `phpunit tests/Feature/Profitability/SharedPropTest.php` | yes, extend |
| PEOP-06 | Dashboard card and days-off dialog (self/admin modes), hides on 404 | unit (Vitest) | `npx vitest run resources/js/profitability/MyAssignmentsCard.test.ts resources/js/profitability/DaysOffDialog.test.ts` | no, Wave 0 |
| All | EN/ES key parity and anchors for new groups; five rewritten keys | unit | `phpunit tests/Unit/Profitability/ProfitabilityLangTest.php` | yes, extend |
| All | Isolation: nothing outside the module names `App\Profitability`, no routes in core files, no `env()`/auditing in the module | unit | `phpunit tests/Unit/Profitability/ProfitabilityIsolationTest.php` | yes, runs as is |
| All | Authorization matrix incl. recursive forbidden money keys on every new payload | feature | `phpunit tests/Feature/Profitability/AuthorizationMatrixTest.php` | yes, extend |
| All | Browser: Admin creates calendar and assigns; PM assigns and is blocked when over; employee sees card and marks days off; PM and employee see no money | e2e | `npx playwright test e2e/profitability-people.spec.ts` | no, Wave 0 (CI) |

### Sampling Rate
- **Per task commit:** `phpunit tests/Unit/Profitability` and `npx vitest run resources/js/profitability`
- **Per wave merge:** full PHPUnit in CI + `composer analyse` + `composer fix` (check) + `npm run lint` + `npm run type-check` + `npm run test:unit`; CI log gate `PASS.*Tests.(Feature|Unit).Profitability.` equals 4 x (27 + new Profitability test classes) and `PASS.*Tests.(Feature|Unit).Microsoft365.` >= 196 (rule inherited from `08-VALIDATION.md`)
- **Phase gate:** all ten workflows green on the release sha, ledger-check OK, e2e green, then `/gsd-verify-work`

### Wave 0 Gaps
- [ ] New unit classes: `AbsenceResolverTest`, `AllocationRulesTest`, `PlannedHoursResolverTest` (+ extend `AvailableHoursCalculatorTest`, `AccessScopeTest`, `ProfitabilityLangTest`)
- [ ] New feature classes: `HolidayCalendarsTest`, `DaysOffTest`, `AbsenceOverridesTest`, `ProjectAllocationsTest`, `AllocationOverAllocationTest`, `OccupancyViewTest`, `MyAssignmentsTest` (7 new; with the 3 new unit classes the gate becomes 4 x (27 + 10) = 148 if the planner keeps exactly these ten; recompute if classes are merged or split)
- [ ] Rewrite in place (no class count change): `ChargeabilityTest` two tests, `SharedPropTest`, `PageAccessTest`, `AuthorizationMatrixTest`
- [ ] Vitest files for every new component/module in the UI-SPEC list (`assignmentsMath`, `assignmentsApi`, `occupancyApi`, `calendarsApi`, `daysOffApi`, `myAssignmentsApi`, six components); update `AbsenceProjectsCard.test.ts` constant
- [ ] `e2e/profitability-people.spec.ts` (fixtures `admin`, `employee` from `playwright/fixtures.ts`, as the Phase 8 specs)
- [ ] A shared fixture helper for calendars/days off/allocations in `tests/Feature/Profitability` (Phase 8 builds rows with `::query()->create`)
- No framework installs needed.


## Manual-Only Verifications

| Behavior | Requirement | Why Manual | Test Instructions |
|----------|-------------|------------|-------------------|
| Two PMs saving allocations for the same person and month at the same time | PEOP-02 | RefreshDatabase wraps each test in one transaction; true concurrency cannot be reproduced | Two browser tabs, both raise the same person in the same month close to the limit, save together: exactly one succeeds |
| Chargeability shift at deploy (absence-project time no longer deducted) | PEOP-04 | Depends on production data | Create calendars and days off before reviewing chargeability |

## Validation Sign-Off

- [ ] All tasks have `<automated>` verify or Wave 0 dependencies
- [ ] Sampling continuity: no 3 consecutive tasks without automated verify
- [ ] Wave 0 covers all MISSING references
- [ ] No watch-mode flags
- [ ] Feedback latency < 120s
- [ ] `nyquist_compliant: true` set in frontmatter

**Approval:** pending
