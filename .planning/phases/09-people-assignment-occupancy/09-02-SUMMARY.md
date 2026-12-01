---
phase: 09-people-assignment-occupancy
plan: 02
subsystem: profitability
tags: [absence, availability, allocation, planned-hours, pure-rules, tdd]
status: complete
requires:
  - app/Profitability/Reporting/AvailableHoursCalculator.php (Phase 8)
  - app/Profitability/Periods/PeriodCalendar.php, PlanDistributor.php (Phase 8)
  - app/Profitability/Models/ProjectContract.php, ContractPeriod.php, ContractPeriodMonth.php (Phase 8)
provides:
  - App\Profitability\Absence\AbsenceResolver (absentDates, normalizeRange, countWeekdays)
  - App\Profitability\Reporting\AvailableHoursCalculator::availableSeconds(..., array $absentDates = [])
  - App\Profitability\Allocation\AllocationRules (decide, ceiling)
  - App\Profitability\Allocation\PlannedHoursResolver (forProject, projectMonths, MAX_PROJECTED_PERIODS = 120)
affects: [09-05, 09-08, 09-09, 09-10, 09-11]
requirements-completed: [PEOP-04, PEOP-02, PEOP-01]
tech-stack:
  added: []
  patterns: [pure static rule classes, table-driven DataProvider unit tests, read-only projection mirroring PeriodMaterializer]
key-files:
  created:
    - app/Profitability/Absence/AbsenceResolver.php
    - app/Profitability/Allocation/AllocationRules.php
    - app/Profitability/Allocation/PlannedHoursResolver.php
    - tests/Unit/Profitability/AbsenceResolverTest.php
    - tests/Unit/Profitability/AllocationRulesTest.php
    - tests/Unit/Profitability/PlannedHoursResolverTest.php
  modified:
    - app/Profitability/Reporting/AvailableHoursCalculator.php
    - tests/Unit/Profitability/AvailableHoursCalculatorTest.php
decisions:
  - "Absent-day precedence pinned for all 16 combinations: extra day off > works these days > holiday / own day off, weekdays only (D-07, D-11, A1)"
  - "AllocationRules compares exact seconds; only the message ceiling is floored to 1800 s, so a value between the floored ceiling and the exact free time is still accepted"
  - "Projected stub periods (resume_on not on the 1st) are prorated with PeriodCalendar::prorateSeconds, exactly as PeriodMaterializer would store them"
completed: 2026-12-01
duration: ~30 min
actuals:
  tokens: 9000
  tasks: 3
  commits: 6
plan_head_before: ec9b94fa61fc4953d283d0579292780ee074249d
plan_head_after: 1b9145630870ed73a24db8e81188530f5a399cd4
---

# Phase 9 Plan 02: Pure absence, availability, allocation and plan rules Summary

Four DB-free rules every Phase 9 consumer shares, all built test first: AbsenceResolver decides which weekdays a person is absent (extra day off > works > holiday/day off). AvailableHoursCalculator skips those absent dates like weekends. AllocationRules decides whether a cell may change and returns a ceiling floored to the half hour. PlannedHoursResolver returns a project's monthly plan, stored or projected read-only from the contract terms.

## What was built

- **AbsenceResolver** (`app/Profitability/Absence/AbsenceResolver.php`, final, static, pure). `absentDates()` walks plain UTC calendar days in the window and returns weekday `Y-m-d => true` in date order, using `extra OR (NOT works AND (holiday OR dayOff))`. Ranges are inclusive and checked per day, so unclipped loader ranges are clipped implicitly. `normalizeRange()` returns the first and last weekday, or null when there is none. `countWeekdays()` excludes a set. Any walk longer than 3660 days throws `InvalidArgumentException` (T-09-05).
- **AvailableHoursCalculator**: optional fourth parameter `array $absentDates = []`, skipped on the same line as weekends. The docblock no longer mentions "Festivo"; it says holidays and days off arrive as absent dates (D-07, D-08). All existing cases give the same results.
- **AllocationRules** (`app/Profitability/Allocation/AllocationRules.php`, final, static, pure). `decide()` returns `{allowed, ceiling_seconds}` with `allowed = new <= existing || elsewhere + new <= (available ?? 0)`. `ceiling()` is `max(0, (available ?? 0) - elsewhere)` floored to `PeriodCalendar::HOUR_STEP_SECONDS` (T-09-04).
- **PlannedHoursResolver** (`app/Profitability/Allocation/PlannedHoursResolver.php`, injectable, no static state):
  - `projectMonths()` is pure. It repeats `PeriodCalendar::next()` from the last stored period, passing `ends_on` and `resume_on` through, and stops at null, at a period starting after the last needed month, or after 120 periods. It prorates stubs and splits each period with `PlanDistributor::evenSplit`.
  - `forProject()` is read-only. Its keys are the requested `Y-m-01` months. Months inside stored periods get the sum of `contract_period_months.planned_seconds`. Later months of a renewing contract on a non-archived project get the projection. Everything else is null. It never calls `ensureThrough`, `save()` or `insertOrIgnore`.

## Commits

| Task | Commit | Subject |
|------|--------|---------|
| 1 RED | 0fbe245a | test(09-02): failing absence rule and absent-date availability |
| 1 GREEN | 10301eb9 | feat(09-02): absent-day rule and availability minus absent dates |
| 2 RED | d627ea75 | test(09-02): failing over-allocation decision table |
| 2 GREEN | 41fcba71 | feat(09-02): over-allocation decision with a step-floored ceiling |
| 3 RED | c7cc5915 | test(09-02): failing plan projection |
| 3 GREEN | 1b914563 | feat(09-02): planned hours per month with read-only projection |

## TDD Gate Compliance

Each task has a `test(09-02)` RED commit (the new classes did not exist yet, so the runs ended in errors; the calculator's absent-date tests failed on their values) followed by a `feat(09-02)` GREEN commit. After Task 1 (tracer), Gate U re-ran on AbsenceResolverTest and AvailableHoursCalculatorTest and passed before Task 2 started.

## Gates (local)

- Gate U: `tests/Unit/Profitability` passed, OK (173 tests, 48144 assertions). This includes AbsenceResolverTest, AllocationRulesTest, PlannedHoursResolverTest, the extended AvailableHoursCalculatorTest, PeriodCalendarTest, PlanDistributorTest and ProfitabilityIsolationTest. Run with a worktree-first bootstrap (scratchpad `wt-phpunit-bootstrap-af99.php`).
- Gate P: Pint `--test app/Profitability tests/Unit/Profitability` passed. Full-app PHPStan (level 7, `--autoload-file` worktree loader `wt-autoload-af99.php`) reported no errors.
- Acceptance greps: AbsenceResolver functions 3; `array $absentDates = []` 1; "Festivo" 0; no DB or clock in AbsenceResolver (0); AllocationRules functions 2, HOUR_STEP_SECONDS 2; "545400" in the test 3; PlannedHoursResolver functions 2; no write calls (0).
- Feature PHPUnit (Postgres) and Playwright: PENDING CI (orchestrator). The database path of `forProject()` is proven by ProjectAllocationsTest (09-08, CI).

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 2 - Correctness] Stub periods in the projection are prorated**
- **Found during:** Task 3
- **Issue:** The plan says each projected period's months get `evenSplit($budgetSeconds, count($months))`. When `resume_on` is not on the 1st of a month, PeriodMaterializer stores a stub with prorated hours (`PeriodCalendar::prorateSeconds`). Splitting the full budget there would project more hours than the materializer later stores.
- **Fix:** `projectMonths()` prorates stub periods exactly as the materializer does. The method signature is unchanged. Covered by `test_resume_date_skips_the_paused_months_and_prorates_the_stub`.
- **Files modified:** app/Profitability/Allocation/PlannedHoursResolver.php
- **Commit:** 1b914563

**2. [Rule 3 - Blocking] No join in the stored-plan query**
- **Found during:** Task 3 (Gate P)
- **Issue:** Larastan rejected the qualified `contract_period_months.*` / `contract_periods.*` columns of a join query (argument.type).
- **Fix:** Used a `whereIn('period_id', <ContractPeriod id subquery>)` with unqualified columns. It gives the same result in a single SQL statement.
- **Commit:** 1b914563

**3. [Rule 1 - Test bug] Ceiling expectation corrected**
- **Found during:** Task 2 GREEN
- **Issue:** A test expected `ceiling(5399, 0)` to be 1800 s, but 5399 s floors to 3600 s.
- **Fix:** The test input is now 3599 s, which floors to 1800 s. Folded into commit 41fcba71.

Additional table cases were added beyond the plan's lists: all 16 precedence combinations, one second over, exact-second acceptance above the floored ceiling, an uneven quarter, a resume stub, and months before the next period.

## Notes for consumers

- `AllocationRules::decide()` accepts a value between the floored ceiling and the exact free seconds; for example, 545904 s is accepted when exactly 545904 s are free, while the ceiling is 545400 s. The browser mirror (09-11) must compare exact seconds the same way.
- `forProject()` returns only nulls when no period is stored yet, so callers must materialize first. Projection keys are normalized to `Y-m-01` from whatever `Y-m[-d]` is passed.

## Known Stubs

None.

## Self-Check: PASSED

- FOUND: app/Profitability/Absence/AbsenceResolver.php, app/Profitability/Allocation/AllocationRules.php, app/Profitability/Allocation/PlannedHoursResolver.php, tests/Unit/Profitability/AbsenceResolverTest.php, tests/Unit/Profitability/AllocationRulesTest.php, tests/Unit/Profitability/PlannedHoursResolverTest.php
- FOUND commits: 0fbe245a, 10301eb9, d627ea75, 41fcba71, c7cc5915, 1b914563
