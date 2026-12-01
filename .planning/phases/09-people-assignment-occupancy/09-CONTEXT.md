# Phase 9: People Assignment & Occupancy - Context

**Gathered:** 2026-12-01
**Status:** Ready for planning

<domain>
## Phase Boundary

Management assigns people to client projects with planned hours per month, and sees each person's
occupancy (assigned hours against available hours, per month). Available hours now come from each
person's working week (Phase 8), a holiday calendar and the days off they mark. Each employee sees,
on their Dashboard, their assignment per project for the month: assigned, logged and remaining hours.

Builds on the Phase 8 module `app/Profitability` / `resources/js/profitability` (contracts, monthly
plan, working weeks, chargeability). Not in this phase: a leave request/approval workflow, money for
employees, automatic creation of time entries.

</domain>

<decisions>
## Implementation Decisions

### Assignment
- **D-01:** An assignment is hours per person, per project, per calendar month (for example Ana,
  project X, March 2027, 40 h). Only people who are members of the organization (not placeholders)
  can be assigned. — **Reversibility:** costly — new table and migration; switching to percentages
  or per-period hours later means converting rows.
- **D-02:** The project's monthly plan (Phase 8, D-02) is the target. The sum of a project's
  assignments for a month is compared with that month's planned hours; a mismatch is shown as a
  warning (under- or over-assigned project), never blocked. Projects without contract terms can
  still be assigned (internal projects); they simply have no plan to compare with.
- **D-03:** Who edits: the project manager(s) of the project, and Owner/Admin (consistent with
  Phase 8 D-12, where the PM distributes the monthly plan).
- **D-04:** Over-allocation of a person is blocked: saving an assignment fails when the person's
  total assigned hours across all projects for that month would exceed their available hours for
  that month. The error says how many hours are free. If availability drops later (a new day off,
  a calendar change), existing assignments are kept and the month is shown as over-allocated in red;
  only new or increased assignments are blocked.

### Holiday calendars and days off
- **D-05:** Admin creates holiday calendars (for example "Madrid 2027") with their dates and names
  and assigns one calendar to each person. No external holiday service. A person without a calendar
  has no holidays. — **Reversibility:** costly — calendar tables and migration.
- **D-06:** Each person marks their own days off (vacation) in solidtime, without approval. Admin can
  add, edit or remove anyone's days off. Untangle has a separate leave request/approval tool that
  should be integrated later (deferred). Days off are whole days (Claude's discretion: half days only
  if cheap).
- **D-07:** Keep it simple and flexible (owner, 2026-12-01): the person's calendar is the single
  source of absence. A day is absent when it is a holiday in their calendar or a marked day off,
  unless it has a per-person override that makes it a working day. Overrides cover the owner's two
  cases: someone who ends up working on a holiday, and someone abroad who follows another calendar
  for a month (Admin marks that person's extra days off and un-marks the home holidays for that
  month, without changing their assigned calendar). — **Reversibility:** costly — changes how
  Phase 8 chargeability computes available hours.
- **D-08 (orchestrator interpretation of D-07):** Available hours = working-week hours on Monday to
  Friday minus absent days (D-07). Time logged on the "Vacaciones"/"Festivo" absence projects no
  longer lowers available hours (otherwise a marked day would count twice); Phase 8 chargeability
  switches to this calendar-based availability. Logging on those projects stays possible and is
  still excluded from internal non-billable time. Holidays pre-mark the day as absent by default;
  no time entries are created automatically (out of scope rule from PROJECT).

### Visibility
- **D-09:** Occupancy (per person and month: available, assigned, logged, free/over) is a new
  "Occupancy" / "Ocupación" tab on the Profitability page. Owner/Admin and every project manager see
  all people (hours only, never money), so a PM knows whom they can assign. Account managers who are
  not PMs and core Managers without assignment see nothing new (Phase 8 D-16).
- **D-10:** Employee view: a card on their Dashboard with, per project assigned to them this month,
  assigned hours, logged hours and remaining hours. No money. Employees also manage their own days
  off (D-06) and see their holiday calendar.

### Added after research (orchestrator, 2026-12-01)
- **D-11:** Absence precedence on a weekday: an Admin "extra day off" override wins; otherwise a "works"
  override makes the day a working day; otherwise a holiday or own day off makes it absent (research A1).
- **D-12:** A person with no working week in force has 0 available hours: allocation raises for them
  are rejected (A2).
- **D-13:** The person-to-calendar link is undated; calendars are multi-year per location ("Madrid"),
  not per year, so changing a person's calendar is rare and rewrites availability for all months (A3).
- **D-14:** Past months are read-only for allocations, enforced on the server (422) as well as in the
  UI (A6). "Logged" = work time on projects excluding absence projects (A7). "Days off this month"
  excludes holidays (A8). The plan for months beyond the materialized periods is projected read-only
  from the contract terms (A9).
- **D-15:** Allocating a person does not add them as a project member; allocations on archived
  projects are allowed. Backend naming uses "Allocation" (Phase 8 already owns "Assignment" for
  PM/AM); UI copy keeps "Assignments".
- **D-16:** Over-allocation check is race-safe: per-member Postgres advisory transaction lock taken in
  sorted order before reading the person's other allocations and availability.

### Claude's Discretion
- Assignment editing UI shape (grid of people × months per project on the project summary, and/or a
  person × project grid in the Occupancy tab).
- Where employees mark days off (a small dialog from the Dashboard card or a profile section).
- How many months the Occupancy tab shows (current month and the following ones is the expected
  default), and month navigation.
- Calendar admin UI placement (Profitability > Settings is the expected place).
- Whether to reuse the Phase 8 `AvailableHoursCalculator` by passing absent dates in.

</decisions>

<canonical_refs>
## Canonical References

Downstream agents MUST read these before planning or implementing.

- `.planning/phases/08-project-hour-budgets-profitability/08-CONTEXT.md` — Phase 8 decisions D-01..D-19
  (monthly plan, working week, absence projects, roles and visibility).
- `.planning/phases/08-project-hour-budgets-profitability/08-UI-SPEC.md` — visual contract of the
  Profitability page this phase extends.
- `.planning/phases/08-project-hour-budgets-profitability/08-RESEARCH.md` and `08-PATTERNS.md` —
  module layout, access scope and test patterns.
- `.planning/REQUIREMENTS.md` — BUDG/CHRG requirements; Phase 9 requirements are to be added.
- `.planning/codebase/CONVENTIONS.md`, `.planning/codebase/ARCHITECTURE.md` — fork conventions.

</canonical_refs>

<code_context>
## Existing Code Insights

### Reusable Assets
- `app/Profitability/Reporting/AvailableHoursCalculator.php` — working-week availability per date
  range; its docblock already anticipates holiday calendars from this phase.
- `app/Profitability/Reporting/ChargeabilityService.php`, `ChargeabilityQuery.php` — currently deduct
  hours logged on absence projects; to switch to calendar absence (D-08).
- `app/Profitability/Models/ContractPeriodMonth.php` — monthly planned hours (assignment target).
- `app/Profitability/Models/ProjectManager.php`, `Access/ProfitabilityAccess.php`, `AccessScope.php`
  — who is PM, what each scope may see/edit.
- `app/Profitability/Models/MemberWorkWeek.php`, `AbsenceProject.php`.
- Frontend: `resources/js/profitability/ProfitabilityPage.vue` (tabs), `PeopleView.vue`,
  `PlanGrid.vue` / `planGridMath.ts` (month grid editing), `SettingsView.vue`, `labels.ts`.
- Dashboard cards: `resources/js/Components/Dashboard/DashboardCard.vue` and siblings.

### Established Patterns
- Fork routes in `app/Profitability/routes/*.php`, loaded by `ProfitabilityServiceProvider`; module
  migrations in `app/Profitability/database/migrations`. Route params use `{memberId}` (core binds
  `{member}`).
- Money keys omitted (not nulled) for scopes without money.

### Integration Points
- Profitability page tabs, project summary card, Settings view, core Dashboard page (one small
  fork seam to mount the card).

</code_context>

<specifics>
## Specific Ideas

- Owner example: someone working on a public holiday, and a person abroad following another country's
  calendar for one month without changing their assigned calendar.
- Untangle already uses a leave request/approval tool; integration is a later phase.

</specifics>

<deferred>
## Deferred Ideas

- Integration with Untangle's leave request/approval tool (days off approved there flow into
  solidtime) — future phase.
- Phase 10 (owner: "otra cosa grande") remains separate.

</deferred>

---

*Phase: 09-people-assignment-occupancy*
*Context gathered: 2026-12-01*
