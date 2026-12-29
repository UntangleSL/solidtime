---
phase: "10"
slug: "people-groups-no-minimum"
status: draft
nyquist_compliant: true
wave_0_complete: true
created: "2026-12-29"
---

# Phase 10 - Validation Strategy

| Property | Value |
|----------|-------|
| **Framework** | Vitest 4.1 and PHPUnit 12 units (local), PHPUnit features and Playwright (CI, or local PostgreSQL) |
| **Quick run** | `npx vitest run resources/js/profitability resources/js/m365` |
| **Full suite** | push the wave once, all workflows green |

| Requirement | Proof | Plan |
|-------------|-------|------|
| FLEX-01 | AvailableHoursCalculatorTest, MonthClosingTest, OccupancyViewTest, browser test | 10-01, 10-02 |
| FLEX-02 | AllocationRulesTest, ProjectAllocationsTest, PersonAllocationsTest, browser test | 10-01, 10-02 |
| FLEX-03 | PeopleSettingsTest, PersonSettingsDialog.test.ts | 10-01, 10-02 |
| USER-01 | GroupSyncPlannerTest, GroupSyncTest | 10-03, 10-04 |
| USER-02 | GroupSyncPlannerTest, GroupSyncTest | 10-03 |
| USER-03 | GroupSyncTest (failures), GroupsCard.test.ts | 10-03, 10-04 |

Manual (owner): consent in Entra, first preview with the real groups, first apply.
