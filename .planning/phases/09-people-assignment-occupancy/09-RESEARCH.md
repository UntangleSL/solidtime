# Phase 9: People Assignment & Occupancy - Research

**Researched:** 2026-12-01
**Domain:** Laravel 13 / PostgreSQL 15 fork module (`app/Profitability`) plus Vue 3 / Inertia fork code (`resources/js/profitability`): capacity planning (allocations of members to projects per month), calendar-based availability (holiday calendars, days off, overrides), occupancy view, employee dashboard card.
**Confidence:** HIGH for everything derived from the Phase 8 code (all read this session); MEDIUM for the concurrency mechanism (Postgres lock semantics cited from official docs, FK lock behaviour assumed); the business-rule gaps are listed in the Assumptions Log and Open Questions.

<user_constraints>
## User Constraints (from CONTEXT.md)

### Locked Decisions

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
- **D-09:** Occupancy (per person and month: available, assigned, logged, free/over) is a new
  "Occupancy" / "Ocupación" tab on the Profitability page. Owner/Admin and every project manager see
  all people (hours only, never money), so a PM knows whom they can assign. Account managers who are
  not PMs and core Managers without assignment see nothing new (Phase 8 D-16).
- **D-10:** Employee view: a card on their Dashboard with, per project assigned to them this month,
  assigned hours, logged hours and remaining hours. No money. Employees also manage their own days
  off (D-06) and see their holiday calendar.

### Claude's Discretion

- Assignment editing UI shape (grid of people × months per project on the project summary, and/or a
  person × project grid in the Occupancy tab).
- Where employees mark days off (a small dialog from the Dashboard card or a profile section).
- How many months the Occupancy tab shows (current month and the following ones is the expected
  default), and month navigation.
- Calendar admin UI placement (Profitability > Settings is the expected place).
- Whether to reuse the Phase 8 `AvailableHoursCalculator` by passing absent dates in.

### Deferred Ideas (OUT OF SCOPE)

- Integration with Untangle's leave request/approval tool (days off approved there flow into
  solidtime) — future phase.
- Phase 10 (owner: "otra cosa grande") remains separate.

(Not in this phase, per the phase boundary: a leave request/approval workflow, money for employees,
automatic creation of time entries.)
</user_constraints>

<phase_requirements>
## Phase Requirements

| ID | Description | Research Support |
|----|-------------|------------------|
| PEOP-01 | PM (or Owner/Admin) assigns members to a project with planned hours per calendar month; monthly total compared with the project's monthly plan, mismatch is a warning | `project_allocations` table; `AccessScope::canEditPlan` reuse; `PlannedHoursResolver` over `contract_period_months` (+ projection for unmaterialized months, Open Question 1); plan check computed in `assignmentsMath.ts` |
| PEOP-02 | Assignment above a person's available hours for the month is rejected stating free hours; later drops are flagged, not changed | `AllocationRules` (pure) + `AllocationService` (per-member advisory lock inside one transaction, sum read after the lock); `over_allocated_months` notice on days-off/override writes |
| PEOP-03 | Admin creates holiday calendars and assigns one per person; each person marks own days off without approval; Admin edits anyone's | Tables `holiday_calendars`, `calendar_holidays`, `member_holiday_calendars`, `member_days_off`, `member_absence_overrides`; Owner/Admin routes under `/settings`, self routes under `/me` bound to the caller's own member |
| PEOP-04 | Absent days = holidays + days off minus overrides; available = working-week hours on weekdays minus absent days; chargeability uses it instead of time on absence projects | `AbsenceResolver` (pure) + `AbsenceLoader` (DB); `AvailableHoursCalculator` gets an optional `$absentDates` argument; `ChargeabilityService` stops subtracting `absence_seconds` of the query |
| PEOP-05 | "Occupancy" tab: per person and month available, assigned, logged, free/over (hours only); Owner/Admin and all PMs see everyone | `OccupancyViewController`; `AccessScope::views()` adds `occupancy` for full scope and for any PM; `OccupancyView.vue` discovered by file name |
| PEOP-06 | Employee Dashboard card: per project assigned this month: assigned, logged, remaining; manages own days off | `MyAssignmentsController` (`/me/assignments`), separate shared prop `workPlanning`, `MyAssignmentsCard.vue` + `DaysOffDialog.vue` self mode |
</phase_requirements>

## Summary

Phase 9 extends the Phase 8 module without touching core beyond two thin Vue seams (`ProjectShow.vue`, `Dashboard.vue`). Everything the phase needs already has a Phase 8 precedent that was read this session: web-group JSON routes under `profitability/organizations/{organization}/...` with 404-not-403 scope checks, `AccessScope` as the single decision point, `PlanController` for "lock a row, then validate, then write in one transaction", `ConsumptionQuery::timezone()` for the single fixed timezone (`Europe/Madrid`), pure calculators for date arithmetic, an Octane-safe per-request Inertia share, and the English/Spanish lang parity test. The new data lives in six fork tables (calendars, holidays, member-calendar link, days off, overrides, allocations), all with cascading foreign keys to organization and member (core deletes in bulk without Eloquent events).

The two technically delicate parts are (1) the availability model, because it changes the meaning of Phase 8 chargeability (D-08) and must be computed identically for chargeability, occupancy and the over-allocation check, and (2) race-safe over-allocation blocking (D-04). For (1) build one pure `AbsenceResolver` and one DB loader and feed `AvailableHoursCalculator` an absent-date set; every consumer goes through the same pair. For (2) take a `pg_advisory_xact_lock` per affected member (sorted order, same pattern the repo already uses in `MicrosoftIdentityResolver`) at the start of the save transaction and read the person's other allocations only after the lock is held; under READ COMMITTED the post-lock read sees the previous holder's committed rows.

The UI-SPEC is approved and complete; this research adds the server contract it needs (the payload fields, who may call what, the separate `workPlanning` shared prop, the five copy keys) and flags eleven rule gaps the UI-SPEC and CONTEXT do not decide (override precedence, availability of a person without a working week, undated calendar assignment rewriting history, server enforcement of read-only past months, projected plan for not-yet-materialized periods, what "logged" and "days off this month" mean). Those need a one-line owner/orchestrator confirmation before or during planning; each has a recommended default.

**Primary recommendation:** Add one migration with six tables, two pure classes (`AbsenceResolver`, `AllocationRules`), one DB loader (`AbsenceLoader`), one write service (`AllocationService`, advisory lock per member, sum read after lock), extend `AvailableHoursCalculator` with an optional absent-date set, switch `ChargeabilityService` to it, add 7 controllers + 4 route files, a second shared prop (`workPlanning`) from a new fork middleware, and build the six Vue surfaces exactly as the UI-SPEC says.

## Project Constraints (from CLAUDE.md)

Source: `.claude/CLAUDE.md` (read this session). Treated as locked.

- Stack: Laravel 13 / PHP 8.3, Vue 3 + Inertia, PostgreSQL 15; follow `.planning/codebase/CONVENTIONS.md`.
- Every PHP file `declare(strict_types=1);`, typed params/returns, explicit `void`; Pint rules `declare_strict_types`, `strict_comparison`, `strict_param`, `no_unused_imports`, `void_return`.
- PHPStan level 7 over `app/`; **no `env()` outside `config/`** (the isolation test also scans the module for `env(`).
- Vue: `<script setup lang="ts">` only, `defineProps<{...}>()`, Tailwind theme tokens (no raw colours), 4-space indent / single quotes / printWidth 100 (Prettier), ESLint unused-imports rule.
- Test method names `test_*` snake_case; Vitest co-located `*.test.ts`; Playwright specs kebab-case in `e2e/`.
- Mergeability: fork changes isolated; touched core files are listed in `docs/m365/TOUCHED-CORE-FILES.md` (ledger) and checked by `tests/Tools/m365-merge/ledger-check.sh`.
- Fork routes never in `routes/web.php` / `routes/api.php` / `openapi.json` (enforced by `ProfitabilityIsolationTest`).
- Controllers return resources/explicit arrays, not raw models; permission checks through helpers (here: `AccessScope`).
- GSD workflow enforcement: file edits only through a GSD command (planner/executor), not directly.
- Do not commit secrets; auditing contract/trait must not be used in the module (isolation test).

## Architectural Responsibility Map

| Capability | Primary Tier | Secondary Tier | Rationale |
|------------|-------------|----------------|-----------|
| Over-allocation rule (D-04) | API / Backend | Browser (live free-hours caption) | The server is the only authority and the only place that can serialize concurrent saves; the browser mirrors the rule for instant feedback only |
| Absent-day resolution and available hours (D-07, D-08) | API / Backend | — | One implementation feeds chargeability, occupancy and the allocation check; the client never recomputes availability, it renders payload numbers |
| Holiday calendars, days off, overrides storage | Database / Storage | API / Backend | Dated rows, cascade deletes live in the DB (core bulk-deletes without events) |
| Who may see/edit (D-03, D-09, D-10) | API / Backend (`AccessScope`) | Frontend Server (shared props carry flags and labels) | Phase 8 invariant: the frontend renders what payloads and shared props contain, never decides access |
| Month windows, "this month", past-month read-only | API / Backend (timezone `Europe/Madrid`) | Browser | Server sends `current_month` and `today` so a browser in another timezone cannot disagree |
| Occupancy figures per person and month | API / Backend | Browser (free/over derived) | Aggregation over time entries and allocations is SQL; free = available − assigned is trivial and derived |
| Employee dashboard card | API / Backend (`/me/assignments`, caller's own member only) | Browser | No member id is ever accepted from the client for self endpoints |
| Labels for employees | Frontend Server (second shared prop) | — | `profitability` must stay `{enabled:false}` without scope; employees need their own label channel |

## Standard Stack

No new libraries. Everything is already in the repo [VERIFIED: `.claude/CLAUDE.md` stack list; modules read this session].

### Core
| Library | Version | Purpose | Why Standard |
|---------|---------|---------|--------------|
| Laravel | 13.x | routes, Eloquent, validation, migrations | project framework [CITED: .claude/CLAUDE.md] |
| PostgreSQL | 15 | advisory locks, `date` columns, aggregate SQL | project database [CITED: .claude/CLAUDE.md] |
| Carbon / CarbonImmutable | bundled | plain-calendar-day arithmetic | `AvailableHoursCalculator` already walks plain UTC days |
| Vue 3.5 + Inertia + TanStack Vue Query | in repo | six new fork components, query keys `['profitability', orgId, ...]` | Phase 8 pattern (UI-D12, UI-D27) |
| dayjs | in repo | month/range labels (`format.ts`) | already used by `format.ts` |
| reka-ui via `@solidtime/ui` (Combobox, NumberField, DatePicker, Select, DialogModal) | in repo | UI primitives listed in UI-SPEC Component Inventory | no new component needed |

### Supporting
| Library | Version | Purpose | When to Use |
|---------|---------|---------|-------------|
| PHPUnit 12 / Vitest 4.1 / Playwright 1.60 | in repo | tests | see Validation Architecture |
| `@lucide/vue` | in repo | new icons verified by the UI-SPEC (`CalendarOff`, `CalendarDays`, `CalendarClock`, `UserPlus`, `ChevronLeft`, `Search`) | UI |

### Alternatives Considered
| Instead of | Could Use | Tradeoff |
|------------|-----------|----------|
| `pg_advisory_xact_lock` per member | `SELECT ... FOR NO KEY UPDATE` on `members` rows (`->lock('for no key update')`) | Row lock touches a core table's rows and makes the lock visible to core writers; advisory lock does not. Both serialize correctly if taken in sorted-id order. Plain `lockForUpdate()` (= `FOR UPDATE`) on `members` is the weakest choice: it also blocks inserts that take FOR KEY SHARE on the member row (time entries) for the transaction's duration |
| Range rows for days off | One row per day | Per-day rows simplify set math but the UI is range-based ("Remove days off {range}") and weekends/holidays bridge ranges; ranges normalised to weekdays are simpler to list/delete and overlap-check |
| Server computes KPI strip | Client sums the first month | Either works; recommended server-side `meta.kpi` so one source of truth for "People over-allocated" |

**Installation:** none (`composer require` / `npm install` not needed).

**Version verification:** not applicable, no package is added. [VERIFIED: nothing to install]

## Package Legitimacy Audit

No external packages are installed in this phase; the audit gate is not applicable.

| Package | Registry | Age | Downloads | Source Repo | Verdict | Disposition |
|---------|----------|-----|-----------|-------------|---------|-------------|
| (none) | — | — | — | — | — | — |

**Packages removed due to [SLOP] verdict:** none
**Packages flagged as suspicious [SUS]:** none

## Architecture Patterns

### System Architecture Diagram

```
                      ┌──────────────── Inertia page shells (core) ───────────────┐
 Dashboard.vue ──seam──► MyAssignmentsCard ──GET /me/assignments───────────────┐   │
 ProjectShow.vue ─seam─► ProjectAssignmentsCard ─GET/PUT /projects/{p}/assignments ─┐ │
 Profitability page ───► OccupancyView ─GET /views/occupancy?from=            ──┐ │ │
 Settings tab ─────────► HolidayCalendarsCard / People table / DaysOffDialog(admin)│ │ │
 Dashboard card link ──► DaysOffDialog(self) ─GET/POST/DELETE /me/days-off ─────┐ │ │ │
                                                                                ▼ ▼ ▼ ▼
        web group: auth:web, auth.session, verified  (+ check-organization-blocked, throttle on writes)
                                   │
              AccessScope / own-member resolution (404 for everyone else)
                                   │
   ┌───────────────┬───────────────┼────────────────────┬────────────────────────┐
   ▼               ▼               ▼                    ▼                        ▼
 AllocationService  OccupancyService  MyAssignments     DaysOff/Override/Calendar  ChargeabilityService
 (advisory lock     (members, work    (caller member,   controllers (Owner/Admin    (switched to calendar
  per member, sum    weeks, allocs,    logged by         + self)                    availability, D-08)
  after lock)        logged, absence)  project)               │                            │
   │                      │                │                  │                            │
   └──────────┬───────────┴────────────────┴──────────────────┴────────────┬───────────────┘
              ▼                                                             ▼
   AvailabilityService ── AbsenceLoader (DB) ──► AbsenceResolver (pure)   LoggedHoursQuery (SQL,
      │                        holidays via member calendar,                time_entries, Madrid tz,
      ▼                        days off ranges, overrides                  absence projects excluded)
   AvailableHoursCalculator(workWeeks, from, to, absentDates)  (pure, weekdays only)
              │
              ▼
   PostgreSQL: project_allocations, holiday_calendars, calendar_holidays, member_holiday_calendars,
               member_days_off, member_absence_overrides  (+ Phase 8: member_work_weeks,
               contract_period_months, project_managers, profitability_absence_projects, time_entries)
```

### Recommended Project Structure

```
app/Profitability/
├── Absence/
│   ├── AbsenceResolver.php        # pure: sets in, absent-date set out (D-07)
│   └── AbsenceLoader.php          # DB: holidays (via member calendar), days off, overrides -> resolver
├── Allocation/
│   ├── AllocationRules.php        # pure: may this cell change? (D-04)
│   ├── AllocationService.php      # transaction, advisory lock, write, per-cell errors
│   └── PlannedHoursResolver.php   # planned seconds per month of a project (+ projection, OQ1)
├── Enums/AbsenceOverrideKind.php  # works | day_off
├── Http/Controllers/
│   ├── HolidayCalendarsController.php   # Owner/Admin: calendars + holidays + per-person calendar
│   ├── DaysOffController.php            # self (/me) and admin (/settings/people/{memberId}) modes
│   ├── AbsenceOverridesController.php   # Owner/Admin
│   ├── ProjectAllocationsController.php # PM/Owner/Admin read + write
│   ├── OccupancyViewController.php      # Owner/Admin + any PM
│   └── MyAssignmentsController.php      # any non-placeholder member, caller's own member
├── Http/Middleware/ShareWorkPlanningInertiaData.php  # second shared prop (UI-D23)
├── Http/Requests/ (CalendarRequest, HolidayRequest, DayOffRequest, OverrideRequest, AllocationRequest)
├── Models/ (HolidayCalendar, CalendarHoliday, MemberHolidayCalendar, MemberDayOff, MemberAbsenceOverride, ProjectAllocation)
├── Reporting/ (AvailabilityService, LoggedHoursQuery, OccupancyService; AvailableHoursCalculator and ChargeabilityService edited)
├── database/migrations/2026_12_02_000001_create_profitability_planning_tables.php
└── routes/ (planning-calendars.php, planning-days-off.php, planning-allocations.php, planning-occupancy.php)
resources/js/profitability/  (new files exactly as UI-SPEC "Core Files and New Files")
tests/Feature/Profitability/ , tests/Unit/Profitability/ , resources/js/profitability/*.test.ts , e2e/profitability-people.spec.ts
```

Naming: Phase 8 already owns `AssignmentController`, `AssignmentRequest`, `AssignmentsTest` and `routes/assignments.php` for **project/account manager** assignments (BUDG-07) [VERIFIED: `app/Profitability` file listing this session]. Phase 9 backend code therefore uses **Allocation** (`ProjectAllocation`, `ProjectAllocationsController`, `AllocationService`) and keeps "assignments" only in UI copy and the UI-SPEC's frontend file names. Do not create `AssignmentsController` or reuse `routes/assignments.php`.

### Pattern 1: Route and scope conventions (copy Phase 8)

Every route uses this middleware stack and these per-route additions [VERIFIED: `app/Profitability/routes/settings.php`, quoted]:

```php
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])
    ->prefix('profitability/organizations/{organization}/settings')
    ...
            ->middleware('throttle:120,1,profitability-read:')
...
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
```

- Parameter must be literally `{organization}` (blocked-org middleware reads it). Core binds only `member`, `invitation`, `apiToken` [VERIFIED: `app/Providers/AppServiceProvider.php:137-139` `Route::model('member', Member::class);` `Route::model('invitation', OrganizationInvitation::class);` `Route::model('apiToken', Token::class);`]. Use `{memberId}`, `{calendar}`, `{holiday}`, `{override}`, `{dayOff}` with `->whereUuid(...)`.
- The route provider loads every `routes/*.php` in sorted order [VERIFIED: `ProfitabilityServiceProvider` `$routeFiles = glob(__DIR__.'/routes/*.php'); ... sort($routeFiles);`], so new files need no provider edit; migrations too (`loadMigrationsFrom`).
- Scope first, body second: `PlanController` resolves the scope and 404s **before** `app(PlanRequest::class)->plannedByMonth()` validates the body, so outsiders get no 422 oracle [VERIFIED: PlanController.php comment "Only now, inside the caller's scope, does the body count (no 422 oracle for outsiders)"]. Do the same for allocation, calendar and override writes.
- Owner/Admin-only gate = `isFull()` alone (`PeopleSettingsController::authorizeFull`), failing with `ModelNotFoundException` -> 404.

Proposed endpoints (names are suggestions):

| Verb + path (under `profitability/organizations/{organization}`) | Who | Name |
|---|---|---|
| `GET /projects/{project}/assignments?from=YYYY-MM` | `canEditPlan(project)` (PM of it, Owner, Admin) else 404 | `profitability.projects.allocations.show` |
| `PUT /projects/{project}/assignments` | same | `profitability.projects.allocations.update` |
| `GET /views/occupancy?from=YYYY-MM` | `isFull()` or manages any project | `profitability.views.occupancy` |
| `GET /me/assignments` | any non-placeholder member of the org | `profitability.me.assignments` |
| `GET/POST /me/days-off`, `DELETE /me/days-off/{dayOff}` | any non-placeholder member; always the caller's own member | `profitability.me.days_off.*` |
| `GET/POST /settings/calendars`, `PUT/DELETE /settings/calendars/{calendar}`, `POST /settings/calendars/{calendar}/holidays`, `DELETE /settings/calendars/{calendar}/holidays/{holiday}` | `isFull()` | `profitability.settings.calendars.*` |
| `PUT /settings/people/{memberId}/calendar` | `isFull()` | `profitability.settings.people.calendar` |
| `GET/POST /settings/people/{memberId}/days-off`, `DELETE .../days-off/{dayOff}` | `isFull()` | `profitability.settings.people.days_off.*` |
| `GET/POST /settings/people/{memberId}/overrides`, `DELETE .../overrides/{override}` | `isFull()` | `profitability.settings.people.overrides.*` |

The self (`/me`) endpoints take no member id: the member comes from `PermissionStore::getMember($organization, $user)` (404 when null or placeholder). This removes the IDOR class entirely.

### Pattern 2: One availability pipeline (D-07, D-08)

**Absent day rule.** D-07 gives: absent when holiday or marked day off, unless an override makes it a working day; override type "Extra days off" adds absence. Define the weekday-only predicate (precedence is Assumption A1):

```
absent(d) = isWeekday(d) AND ( extraDayOff(d) OR ( NOT worksOverride(d) AND ( holiday(d) OR dayOff(d) ) ) )
```

`extraDayOff` wins over `worksOverride` so the "person abroad" case works with a single month-wide "Works these days" range plus individual "Extra days off" for the local holidays (otherwise the admin would have to enter the home-holiday dates one by one).

**Pure resolver** (new, DB-free, unit-tested like `AvailableHoursCalculatorTest`):

```php
// Proposed skeleton: new code, not existing values.
final class AbsenceResolver
{
    /**
     * @param  array<string, true>  $holidays      Y-m-d of the member's calendar
     * @param  list<array{0:string,1:string}>  $daysOff   inclusive Y-m-d ranges
     * @param  list<array{0:string,1:string}>  $works     overrides that make days working
     * @param  list<array{0:string,1:string}>  $extra     overrides that add absence
     * @return array<string, true>  absent weekdays Y-m-d within [$from, $to]
     */
    public static function absentDates(array $holidays, array $daysOff, array $works, array $extra, string $from, string $to): array;
}
```

Walk plain days exactly as `AvailableHoursCalculator` does [VERIFIED: AvailableHoursCalculator.php:49-58 "Walk the dates as plain calendar days (no timezone arithmetic, DST cannot shift a day)" and `$day->isWeekend()`].

**Calculator extension** (additive, existing tests and call sites keep working). Current signature [VERIFIED: AvailableHoursCalculator.php:29]:

```php
public static function availableSeconds(array $workWeeks, CarbonImmutable $from, CarbonImmutable $to): ?int
```

Add a fourth optional parameter `array $absentDates = []` (set keyed by `Y-m-d`) and `continue` on those days at the same place weekends are skipped (line 55: `if ($index < 0 || $day->isWeekend()) { continue; }`). Update the class docblock: it currently says holidays arrive as time on a "Festivo" project (lines 16-17); after this phase they arrive as `$absentDates`.

**Loader** (`AbsenceLoader::forMembers(string $orgId, array $memberIds, string $from, string $to): array<memberId, array<date,true>>`): four set-based queries (member calendars + holidays in range via join, days off overlapping the range, overrides overlapping the range) then the pure resolver per member. Org sizes are small (tens of members); never query per member per month.

**Consumers, all through the same pair:**
1. `ChargeabilityService::forRange` (switch, see Pitfall 1).
2. `OccupancyService` (six months, all listed members).
3. `AllocationService` (one member, the months of the cells).
4. `MyAssignmentsController` ("days off this month").
5. Days-off/override writes (over-allocated months notice).

### Pattern 3: Race-safe over-allocation (D-04)

Mechanism: **one transaction; first statement per affected member is `pg_advisory_xact_lock`, member ids in ascending order; only then read the member's other allocations and compute availability; write; commit releases the locks.** Precedent in this repo [VERIFIED: `app/Microsoft365/Auth/MicrosoftIdentityResolver.php:79` `DB::select('select pg_advisory_xact_lock(hashtext(?))', ['microsoft:'.$tenantId.':'.$objectId]);`]. Row-lock precedent in the module [VERIFIED: PlanController: `ProjectContract::query()->whereKey($contract->getKey())->lockForUpdate()->first();` inside `DB::transaction`].

Why it is correct:
- Transaction-level advisory locks are released automatically at transaction end [CITED: https://www.postgresql.org/docs/current/explicit-locking.html "Transaction-level lock requests ... are automatically released at the end of the transaction, and there is no explicit unlock operation."].
- Default isolation is READ COMMITTED; the sum is read in a statement started after the lock was acquired, so it sees everything the previous lock holder committed. (`SELECT FOR UPDATE` under READ COMMITTED likewise waits and then "will then lock and return the updated row" [CITED: same page].) Do **not** read the person's allocations before taking the lock, and do not use REPEATABLE READ/SERIALIZABLE (it would turn the race into serialization errors).
- Sorted lock order prevents deadlock when two saves touch overlapping sets of people.
- Lock key is per member (not per month): simple, and the critical section is a few queries.
- hash collisions in `hashtext` only cause unnecessary waiting, never a wrong result. [ASSUMED: general Postgres behaviour; not re-verified this session]

If the planner prefers a row lock instead: `->lock('for no key update')` on `members` rows ordered by id. Laravel's PostgreSQL grammar passes a string lock value through verbatim [VERIFIED: `vendor/.../PostgresGrammar.php` `compileLock`: `if (! is_string($value)) { return $value ? 'for update' : 'for share'; } return $value;`]. `FOR NO KEY UPDATE` does not block `FOR KEY SHARE` [CITED: PostgreSQL explicit-locking docs, row-level lock modes]; an insert into a table with an FK to `members` takes a key-share lock on the member row [ASSUMED], which is why plain `FOR UPDATE` on `members` would also stall that member's time-entry inserts. The advisory lock avoids the question.

Decision rule (pure `AllocationRules`, DB-free, unit-testable) for each submitted cell:

```
existing  = this project's current seconds for (member, month) (0 if none)
elsewhere = sum of that member's allocations for the month on OTHER projects
available = AvailabilityService for (member, month), null treated as 0 (Assumption A2)
allowed   = new <= existing                       // keep or lower is always allowed (D-04)
         || elsewhere + new <= available          // new or raised must fit
ceiling   = max(0, available - elsewhere)         // "Assign :free or less" uses this, floored to 30 min
```

An unchanged cell in an already over-allocated month is allowed; raising it is not. Collect **all** failing cells, then throw one `ValidationException` keyed `cells.{i}.planned_seconds` so the client can show per-cell errors (UI-SPEC: "422 per cell with the same free-hours text"), rolling the whole save back. Freeze the message's hours the way `PlanController` does (`hours()` helper) but floor the ceiling to the 30-minute input step, otherwise "Assign 151.64 h or less" cannot be typed into a 0.5-step field (Pitfall 5).

**Write semantics:** payload = changed cells only (`member_id`, `month` first-of-month `Y-m-d`, `planned_seconds`) plus `removed_member_ids` (UI "Remove person" clears from the current month on, including months outside the visible window, so it must be an explicit operation, not a cell list). `planned_seconds = 0` deletes the row (sparse table). Upsert with explicit uuid + `organization_id` set from the route (Phase 8 pattern: `insertOrIgnore` with `Str::uuid()`, `organization_id` from code never from input).

**Testing the race honestly:** PHPUnit under `RefreshDatabase` cannot open a second committed connection. Prove (a) the lock statement is issued before the sum read (query-log order test), (b) the deterministic sequential case (second save by another PM is rejected after the first filled the month), (c) sorted lock order. Add a manual two-tab UAT line. State this residual gap in the plan.

### Pattern 4: Timezone and "today" (one rule)

Phase 8 uses **one fixed organization-wide timezone**, not the user's: [VERIFIED: `config/profitability.php`] `'timezone' => 'Europe/Madrid',` and `ConsumptionQuery::timezone()` reads `config('profitability.timezone', 'Europe/Madrid')`; every controller computes today as `now()->toImmutable()->setTimezone($this->consumption->timezone())`. Phase 9 keeps this:

- Allocation months, days off, holidays, overrides are plain `date` columns (no time, no zone). "Past month" and "this month" are decided in `Europe/Madrid`.
- The server returns `meta.current_month` (`Y-m-01`) and `meta.today` in every Phase 9 payload; the client never calls `dayjs()` to decide "this month" or "past" (a browser in Mexico would disagree around month boundaries).
- Logged time per month groups by the local month of the entry's start using `TimezoneService::getLocalDateTimeSqlExpression('start', $tz)` exactly as `ConsumptionQuery::secondsByMonth` does; a running entry counts up to now; an entry belongs to the month its start falls in (Goals convention, Phase 8 Pitfall 2).
- Test the boundary: entry at 22:30 UTC on 30 Nov (Madrid already 1 Dec), and `Carbon::setTestNow` around month end for the past-month rule.

### Pattern 5: Shared props for employees (UI-D23)

Invariant to keep: for users without a Profitability scope the `profitability` prop is exactly `['enabled' => false]` [VERIFIED: ShareProfitabilityInertiaData.php: `if (! $scope->hasAnyAccess()) { return ['enabled' => false]; }` and `SharedPropTest::test_employee_gets_only_enabled_false`].

Recommendation (answers the UI-SPEC "planner decides"): a **new fork middleware class `ShareWorkPlanningInertiaData`**, pushed to the `web` group from the provider next to the existing one (`$router->pushMiddlewareToGroup('web', ...)`), sharing a second lazy closure `Inertia::share('workPlanning', fn () => ...)`. Do **not** edit core `ShareInertiaData.php`: `ProfitabilityIsolationTest::test_module_is_referenced_only_by_the_provider_line` fails if any file outside the module names `App\Profitability` [VERIFIED: test scans `app/` for `/App\\{1,2}Profitability\b/`], so a core-side share would break it and add a ledger entry.

Shape: `{ enabled: false }` for no user/org/membership/placeholder; otherwise `{ enabled: true, urls: { my_assignments, days_off }, labels: { my_assignments, days_off } }` with the label groups only on the routes that need them: `dashboard` (verified route name `->name('dashboard')` in `routes/web.php:39`) and `profitability` (Owner/Admin open the days-off dialog from Settings). Evaluate lazily inside the closure, never at `boot()` (Octane flushes shared props per request, as the existing class documents). Money groups can never appear (only the two label groups are copied).

The `profitability.labels` tree additionally drops the new groups per scope: `assignments` and `occupancy` unless the scope may view occupancy; `my_assignments`/`days_off` never go there (they ride `workPlanning`); `admin.*` stays Owner/Admin only (existing `unset($english['admin'])`).

### Pattern 6: AccessScope changes

Current `views()` [VERIFIED: AccessScope.php:127-140]:

```php
if ($this->full) { return ['projects', 'clients', 'people', 'settings']; }
if ($this->accountClientIds !== []) { return ['projects', 'clients']; }
if ($this->managedProjectIds !== []) { return ['projects']; }
return [];
```

New behaviour: `occupancy` for full scope and for **any** scope with `managedProjectIds !== []`, including a user who is both account manager and PM (today that user's branch returns before the PM branch). Order is irrelevant server-side (`VIEW_ORDER` sorts client-side). Add `canViewOccupancy(): bool` (`full || managedProjectIds !== []`) and `canEditAllocations(Project)` delegating to `canEditPlan` (same rule: Owner/Admin/PM of that project; an AM who is not PM gets 404 on the allocation endpoints). Update the decision-table docblock and `tests/Unit/Profitability/AccessScopeTest.php` (it pins the table), `SharedPropTest`, `PageAccessTest` (views lists change).

### Pattern 7: Occupancy payload (D-09, UI-SPEC Surface 2)

```
GET .../views/occupancy?from=YYYY-MM      (unknown/malformed -> current month; clamp to a sane range)
data: [ { member_id, name, is_placeholder, months: [ { month:'YYYY-MM-01',
          available_seconds: int|null,      // null = no working week in force
          assigned_seconds: int,            // all projects, all of the org
          logged_seconds: int|null          // null for future months (omit the line, never "Logged 0 h")
        } x6 ] } ]
meta: { from, months:[...], current_month, today, kpi:{available,assigned,free,over_count} for first month }
```

No money key, no per-project breakdown (UI-D18: a PM would learn names of projects they do not manage). Listed people: every non-placeholder member; placeholders only when they have an allocation or logged time in the window. Free/over is derived by the client (`available - assigned`).

### Pattern 8: Project allocations payload (UI-SPEC Surface 1)

```
GET .../projects/{project}/assignments?from=YYYY-MM
data: { can_edit: true,
        people:     [ { member_id, name, is_placeholder, months: { '2027-03-01': assigned_seconds_on_this_project } } ],  // everyone with >=1 allocation on the project, any month
        candidates: [ { member_id, name, months: { '2027-03-01': { available_seconds|null, assigned_elsewhere_seconds } } } ],  // non-placeholder members, window months
        planned:    { '2027-03-01': planned_seconds|null } }
meta: { from, months, current_month, today }
```

`assigned_elsewhere` is a bare total across other projects (never names). Reading materializes periods as `ProjectSummaryController` does (`PeriodMaterializer::ensureThrough`), then `PlannedHoursResolver` sums `contract_period_months.planned_seconds` by month for the project's contract (join `contract_periods` -> `project_contracts` on `project_id`). Months are disjoint across periods in the Phase 8 model, so a plain SUM per month is safe.

### Anti-Patterns to Avoid

- **Per-member-per-month queries in loops** (N+1) in Occupancy/Chargeability: load work weeks, absence inputs, allocations, logged time once per request, group in memory.
- **Reading the person's total before taking the lock** (the race the lock exists to prevent).
- **Client-side authority for availability or "this month"**: the client mirrors, the server decides.
- **Putting employee labels into `profitability.labels` or relaxing the `{enabled:false}` invariant.**
- **Naming collisions with Phase 8 "assignments"** (managers) in PHP classes, route names or test classes.
- **Editing core files for shared props, route model binding or routes** (isolation test, ledger).
- **Auto-creating time entries or touching time entries** for holidays/days off (out of scope).
- **Calendar named per year with an undated person->calendar link** (Pitfall 4).

## Don't Hand-Roll

| Problem | Don't Build | Use Instead | Why |
|---------|-------------|-------------|-----|
| Weekday/absent-day arithmetic | New date loops per feature | `AvailableHoursCalculator` (+ `$absentDates`) and `AbsenceResolver`, both used by every consumer | Single definition; DST-safe plain-day walk already proven |
| Month bucketing of logged time | New timezone SQL | `TimezoneService::getLocalDateTimeSqlExpression` as in `ConsumptionQuery::secondsByMonth` | Handles named zones, month-end edge cases (Phase 8 Pitfall 2) |
| Locking | Ad-hoc `SELECT` then `INSERT` | advisory lock + transaction (Pattern 3) | Check-then-act race |
| Idempotent inserts/uniqueness | PHP-only duplicate checks | DB unique keys + catch `UniqueConstraintViolationException` (as `PeopleSettingsController::storeWorkWeek`) | Concurrent duplicates |
| Plan distribution / month lists of a period | New splitting | `PeriodCalendar::months`, `PlanDistributor::evenSplit` for the projected plan | Already unit-tested |
| Access decisions | Role checks in controllers/Vue | `AccessScope` / `ProfitabilityAccess` | Single decision point (Phase 8 D-10) |
| Labels | Hard-coded strings in Vue | lang files + shared props + `t()` | Parity test, Spanish prepared |
| Hours/month formatting | New formatters | `format.ts` (`formatHours`, `formatHoursNumber`, `formatMonth`, `fill`) | UI-D1 formats |
| Grid math | Inline component logic | `assignmentsMath.ts` pure module mirroring `planGridMath.ts` | Vitest-able |
| Dialogs, selects, date pickers | New primitives | the components listed in the UI-SPEC inventory | no `packages/ui` edits allowed |

**Key insight:** every figure on all four surfaces (chargeability, occupancy, allocation check, dashboard) is a function of the same four inputs (work weeks, absent days, allocations, logged time); build them once and share, or the numbers will disagree between tabs.

## Runtime State Inventory

Phase 9 is mostly additive, but D-08 changes how an existing, deployed computation works and rewrites existing copy, so the five categories are answered explicitly.

| Category | Items Found | Action Required |
|----------|-------------|------------------|
| Stored data | Phase 8 `profitability_absence_projects` rows (Vacaciones/Festivo marked by Owner/Admin) stay valid: they still exclude those projects from internal non-billable time. `member_work_weeks` unchanged. No stored figure derives from absence (all computed live) | None for data. Code edit only: `ChargeabilityService` stops subtracting absence-project time |
| Live service config | None in this repo's scope. Production DB (Dokploy) will receive the new migration on deploy; no calendar rows exist yet, so every person starts with no holidays and no days off | Deploy migration; UAT: Admin creates the calendar(s), assigns people, optionally enters historic vacation as days off. Until then **available hours rise** (absence-project time no longer deducted) and chargeability of past months changes; warn the owner in the verification notes |
| OS-registered state | None (no scheduler task is added; `profitability:renew-periods` unchanged) | None |
| Secrets / env vars | None (module reads no env; `config/profitability.php` only) | None |
| Build artifacts / installed packages | `openapi.json` must stay untouched (fork routes are web-group); Ziggy not used (URLs come from shared props) | Run `ProfitabilityIsolationTest` |

**Canonical question answered:** after the code is updated, historic chargeability numbers (any range that includes days where someone logged on Vacaciones/Festivo) will change because those hours are no longer deducted and no days off/holidays exist yet to replace them. That is by decision (D-08) but is a visible data discontinuity: record it in the plan and the UAT checklist, and consider seeding the holiday calendar(s) before the owner reviews chargeability.

## Common Pitfalls

### Pitfall 1: Double-deducting or silently dropping absence in chargeability
**What goes wrong:** `ChargeabilityService` today computes `$available = $gross === null ? null : max(0, $gross - $memberTime['absence_seconds'])` [VERIFIED: ChargeabilityService.php:105] where `absence_seconds` is time logged on absence projects. Leaving it deducts logged Vacaciones time **and** the new calendar absence (D-08 says that would count twice).
**How to avoid:** `available = AvailableHoursCalculator(..., $absentDates)`; output `absence_seconds = gross - available` (calendar absence in range, UI-SPEC "Hours of holidays and days off"); keep `$memberTime['absence_seconds']` (time on absence projects) only for the placeholder "has time" test and do not subtract it. `ChargeabilityQuery` itself needs no change: `internal_seconds` already excludes absence projects (`not $isAbsence and "billable" = false`) which is exactly D-08's "still excluded from internal non-billable time" [VERIFIED: ChargeabilityQuery.php:61].
**Warning signs / tests to rewrite:** `ChargeabilityTest::test_chargeability_is_billable_over_available_minus_absence` (asserts `158 * HOUR` available, `10 * HOUR` absence from logged time) and `::test_team_totals` (`absence_seconds` = 8 h) assert the old behaviour and must be rewritten around marked days off; add a test that logged time on an absence project changes neither available nor internal hours. `AbsenceProjectsCard.test.ts` hard-codes the old `absence_empty` string [VERIFIED: line 26 "...holidays count as internal time and lower chargeability."].

### Pitfall 2: Holiday/day-off logic on weekends and inclusive ranges
**What goes wrong:** off-by-one on inclusive ranges, weekend holidays counted, overrides on weekends changing availability.
**How to avoid:** resolver is weekday-only; ranges inclusive on both ends; tests: holiday on Sat/Sun changes nothing; range Fri-Mon counts 2 weekdays; "Works" override on a weekend does nothing (D-08: working week is Monday to Friday).

### Pitfall 3: Override precedence ambiguity
**What goes wrong:** with D-07 read literally, a month-wide "Works these days" range also cancels the person's own vacation and any "Extra days off" inside it.
**How to avoid:** adopt the explicit formula in Pattern 2 (extra beats works beats holiday/day off), document it in the dialog helper text if the owner agrees (Assumption A1), and cover with a table-driven unit test of every combination.

### Pitfall 4: Undated calendar assignment rewrites history
**What goes wrong:** the person->calendar link has no effective date (D-05, UI-D20 inline select). If calendars are created per year ("Madrid 2027") and a person is moved to "Madrid 2028" in January, all 2027 holidays disappear from that person, so past months' available hours and chargeability silently change.
**How to avoid:** the UI-SPEC editor already supports many years in one calendar (Year select). Recommend in the helper/UAT: one calendar per location holding several years ("Madrid"), reassign only when someone really moves. Phase 8 solved the same problem for working weeks with dated rows; do not add dated assignment here (UI contract fixes a single select) but record the risk (Assumption A3, Open Question 2).

### Pitfall 5: Free-hours message that cannot be satisfied
**What goes wrong:** available hours come from fractional daily shares (`weekly_seconds / 5`, rounded once), e.g. 151.64 h; message "Assign 151.64 h or less" cannot be typed in a 0.5 h step field, and client one-decimal rounding can round **up** past the real limit.
**How to avoid:** server and client both floor the ceiling to the 30-minute step (`PlanDistributor`/`planGridMath` already use `1800`) for the message and the `NumberField` max hint; compare in exact seconds.

### Pitfall 6: Null availability (person without a working week)
**What goes wrong:** `AvailableHoursCalculator` returns `null` when no working week is in force on or before the range end. Treating null as "unlimited" lets anyone be over-assigned; treating it as an error 500s.
**How to avoid:** null counts as 0 for the D-04 check (blocks raises, message "has no free hours"), and the payloads carry `available_seconds: null` so the UI can say "No working week" (Assumption A2).

### Pitfall 7: Past-month writes and window-outside removal
**What goes wrong:** UI-D17 makes past months read-only only in the UI; a crafted PUT can rewrite history, and "Remove person" for months outside the visible window cannot be expressed as cells.
**How to avoid:** server rejects (422) any changed cell whose month is before `current_month` (Madrid), and `removed_member_ids` deletes all of a person's rows for months >= `current_month` on that project (Assumption A6).

### Pitfall 8: Unmaterialized future periods make "No plan this month" lie
**What goes wrong:** `PeriodMaterializer` creates periods up to today's plus exactly one after [VERIFIED: class docblock "Every missing period up to the one containing today, plus exactly one after it"]. For a monthly renewing contract, months 3-6 of the six-month window have no `contract_period_months` row, so the plan check would say "No plan this month" for a contract that does renew with the same hours.
**How to avoid:** `PlannedHoursResolver` returns stored months and, for a renewing, non-archived, non-paused contract, a pure projection of later months from the template using `PeriodCalendar::next` / `months` / `PlanDistributor::evenSplit` (read-only, nothing written). Cap iterations (`MAX_NEW_PERIODS` style). If the planner rejects projection, accept "No plan this month" for unmaterialized months and say so in the UAT notes (Open Question 1).

### Pitfall 9: Money leakage via convenience reuse
**What goes wrong:** reusing `ProjectBalanceService`/`ConsumptionQuery::periodTotals` (which can include cost) for "logged" pulls cost joins.
**How to avoid:** new `LoggedHoursQuery` selects seconds only; recursive forbidden-key test on every Phase 9 payload (keys matching `amount|cost|margin|rate|cents`), reusing the Phase 8 `AuthorizationMatrixTest` helper.

### Pitfall 10: Route param/name collisions and ordering
**What goes wrong:** `{member}` is bound by core `Route::model` (Phase 8 gotcha); route files load in sorted order, a static path like `/me/days-off` vs `{memberId}` patterns.
**How to avoid:** `{memberId}` + `whereUuid`; give self routes the distinct `/me/` prefix; name files `planning-*.php`.

### Pitfall 11: PostgreSQL uuid ordering in tests
**What goes wrong:** tests that assume insertion order of uuid keys (Phase 8 gotcha).
**How to avoid:** order by explicit columns (name, then id) in controllers (`usort` with `[mb_strtolower($name), $id]` is the Phase 8 pattern) and sort expected arrays in assertions.

### Pitfall 12: CI gate arithmetic
**What goes wrong:** the CI gate counts `PASS.*Tests.(Feature|Unit).Profitability.` log lines: 4 jobs x test classes. Current = 27 classes (19 Feature + 8 Unit files verified by `ls`) x 4 = 108 [VERIFIED: `08-VERIFICATION.md` "108 Profitability PASS lines = 27 classes x 4 jobs"; `08-VALIDATION.md` gate text]. Every new Profitability test class adds 4; Microsoft365 floor stays 196.
**How to avoid:** the plan states the expected total (4 x (27 + N new classes)); keep one class per concern and do not delete classes (rewriting `ChargeabilityTest` in place keeps the count).

### Pitfall 13: Employees assigned to private projects
**What goes wrong:** a PM can assign someone to a project they cannot see/track in core (core project visibility via `is_public` / project members). The employee's dashboard shows the project but they cannot log time on it.
**How to avoid:** out of scope to auto-add project members; surface in UAT and Open Question 5.

## Code Examples

Existing values the examples depend on (quoted verbatim, see sources above): route middleware stack `['web', 'auth:web', 'auth.session', 'verified']`; throttles `'throttle:120,1,profitability-read:'` and `['check-organization-blocked', 'throttle:60,1,profitability-write:']`; `Role::Placeholder->value` (member role test used in `ChargeabilityService`: `$member->role === Role::Placeholder->value`); `ConsumptionQuery::timezone()`; step constant `public const int HOUR_STEP_SECONDS = 1800;` in `PeriodCalendar`; unique-violation handling `catch (UniqueConstraintViolationException)`.

### Allocation save skeleton (new code; names proposed)

```php
// Proposed: AllocationService::save(Organization $org, Project $project, array $cells, array $removed, CarbonImmutable $today)
DB::transaction(function () use (...): void {
    $memberIds = collect($cells)->pluck('member_id')->merge($removed)->unique()->sort()->values();
    foreach ($memberIds as $id) {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['allocation:'.$id]);  // pattern of MicrosoftIdentityResolver
    }
    // Only now read: other-project sums per (member, month), existing cell values, availability.
    $errors = [];
    foreach ($cells as $i => $cell) {
        $decision = AllocationRules::decide($existing, $cell['planned_seconds'], $available, $elsewhere);
        if (! $decision->allowed) { $errors["cells.$i.planned_seconds"] = [message($decision->ceilingSeconds)]; }
    }
    if ($errors !== []) { throw ValidationException::withMessages($errors); }   // rolls back
    // upsert/delete rows; delete removed members' rows with month >= current_month
});
```

### Logged hours by member and month (new query, mirrors ChargeabilityQuery/ConsumptionQuery)

```php
// Proposed: LoggedHoursQuery::byMemberMonth(orgId, from, to, now, absenceProjectIds)
// work entries only, project_id IS NOT NULL, NOT on an absence project (Postgres uuid[] literal bound
// as one parameter, as ChargeabilityQuery does), month = to_char(date_trunc('month', <local start>), 'YYYY-MM-DD'),
// seconds = round(sum(extract(epoch from (coalesce("end", CAST(? AS timestamp)) - "start")))), grouped by member and month.
```

### Occupancy over-allocation on availability change (days-off / override write response)

```php
// After storing a range, for the months it touches from current_month on:
// meta.over_allocated = [ ['month' => '2027-03-01', 'assigned_seconds' => ..., 'available_seconds' => ...], ... ]
// (hours only; assignments are never changed, D-04)
```

## State of the Art

| Old approach (Phase 8) | Current approach (Phase 9) | When changed | Impact |
|------------------------|---------------------------|--------------|--------|
| Absence = time logged on Vacaciones/Festivo marker projects, deducted from available hours | Absence = holidays of the person's calendar + days off - overrides (calendar-based) | D-08, this phase | Chargeability history shifts until calendars/days off are entered; marker projects stay only to exclude their time from internal hours |
| `AvailableHoursCalculator` docblock: holidays arrive as time on "Festivo" | Optional `$absentDates` argument | this phase | Existing call sites/tests unchanged |
| `views()` = projects/clients/people/settings | + `occupancy` for full scope and any PM | this phase | Update pinned `AccessScopeTest` |

**Deprecated/outdated:** the five Phase 8 copy keys listed in the UI-SPEC (see below) and `AbsenceProjectsCard.test.ts`'s `ABSENCE_EMPTY` constant. CHRG-02 text in REQUIREMENTS.md is superseded by PEOP-04 (marked in the orchestrator note).

### Five Phase 8 copy keys to rewrite (both `lang/en` and `lang/es`, plus tests that hard-code them)

Current English values read this session [VERIFIED: `lang/en/profitability.php` lines 320, 362, 363]:
- `admin.settings.dialog.work_week_helper` = `'Available hours are the working week spread over Monday to Friday, minus time on absence projects.'`
- `admin.settings.absence_helper` = `'Time on these projects counts as absence: it lowers available hours instead of counting as internal time. For example Vacaciones and Festivo.'`
- `admin.settings.absence_empty` = `'No absence projects marked. Until you mark them, holidays count as internal time and lower chargeability.'`
- `admin.people.kpi.absence_hours` = `'Absence hours'` (add a caption key, e.g. `admin.people.kpi.absence_hours_caption`: "Holidays and days off")
- `admin.people.columns.absence` = `'Absence'` (header unchanged; add a tooltip key for the new meaning)

New copy goes in new groups `assignments`, `occupancy`, `my_assignments`, `days_off`, `admin.calendars`, `admin.days_off`; extend `ProfitabilityLangTest::ANCHORS`. Placeholders use Laravel `:name` syntax (the UI-SPEC prose uses `{name}`; the lang test checks `/:[a-z_]+/`).

## Assumptions Log

| # | Claim | Section | Risk if Wrong |
|---|-------|---------|---------------|
| A1 | Override precedence: `extra day off` beats `works` beats `holiday/own day off`; overlaps between different override types are allowed, same-type overlaps rejected with "These days are already marked." | Pattern 2, Pitfall 3 | Owner's "abroad" case behaves differently; confirm with owner (one sentence) |
| A2 | A person without a working week in force has 0 available hours for the D-04 check, so raises are blocked with "no free hours" | Pitfall 6 | Alternative is to allow assigning people with no working week (then occupancy has no denominator). Orchestrator can confirm |
| A3 | The person->calendar link stays undated (UI-D20); changing it re-computes past months | Pitfall 4 | If the owner wants frozen history, a dated link is a schema change later (costly) |
| A4 | An FK insert takes `FOR KEY SHARE` on the referenced `members` row (basis for preferring advisory locks) | Pattern 3 | If wrong the row-lock alternative is simply cheaper; advisory lock remains correct |
| A5 | Days-off ranges are normalised to their first/last weekday at write; a range with no weekday that is not a holiday of the person's calendar is rejected ("These dates have no working days to mark.") | Data model | Different normalisation changes the list display and overlap messages |
| A6 | The server enforces read-only past months (422 for changed cells before `current_month`) and clears a removed person from `current_month` on | Pitfall 7 | If owner wants PMs to correct history, relax the check (UI-D17/UI-A1 is a UI-only assumption today) |
| A7 | "Logged" = work time on projects (`project_id` not null) excluding absence projects, in the Madrid-local month, running entries up to now | Occupancy | UI-A3 says "time on projects excluding absence projects"; no-project time excluded is my reading |
| A8 | Dashboard "Days off this month: n" = count of weekdays that month absent because of a marked day off or Admin extra day off (holidays not counted) | Dashboard payload | A different definition changes one number on the card |
| A9 | Months beyond materialized periods of a renewing contract get a projected plan (read-only projection) instead of "No plan this month" | Pitfall 8 | Without it the plan check is empty for months 3-6 of every window on monthly contracts |
| A10 | Placeholders (former members): server allows decreasing/removing their rows, rejects raising; they are not in the candidate list | Allocations | Minor; UI shows them read-only |
| A11 | Allocation writes are allowed on archived projects (no rule in CONTEXT) | Allocations | Could allow planning on dead projects; trivial to forbid |
| A12 | `planned_seconds` is validated as an integer 0..`ContractTermsRequest::MAX_SECONDS`; no server-side 1800 step validation (UI quantizes), mirroring `PlanRequest` | Requests | Odd-second values could be stored via crafted requests; harmless |

## Open Questions

1. **Projected plan for months the materializer has not created** (A9)
   - What we know: the materializer creates up to current + one future period; the UI window shows six months.
   - What's unclear: whether the owner expects the comparison for far months.
   - Recommendation: implement the read-only projection in `PlannedHoursResolver` (pure, reuses `PeriodCalendar`); fall back to "No plan this month" only for non-renewing/ended/paused/archived contracts.

2. **Calendar assignment undated** (A3)
   - Recommendation: keep it, document "one calendar per location with all years" in the Settings helper and the UAT; revisit only if the owner moves people between calendars.

3. **Override precedence and overlaps** (A1)
   - Recommendation: adopt Pattern 2 formula, show the rule in the overrides helper only if it needs one more sentence; ask the owner to confirm with the abroad example.

4. **People without a working week** (A2)
   - Recommendation: block raises (0 available) and show "No working week" in Occupancy; Admin fixes it in Settings.

5. **Assigned person cannot see/track the private project**
   - What we know: assignment does not touch core project membership; out of scope to automate.
   - Recommendation: do nothing in code; list in UAT notes.

6. **Employee dashboard visibility for non-employees**
   - The card shows for every non-placeholder member (UI-A6), including Owner/Admin/PM, who also have Profitability access; no conflict.

## Environment Availability

| Dependency | Required By | Available | Version | Fallback |
|------------|------------|-----------|---------|----------|
| PHP | pure unit tests, Pint, PHPStan | yes | 8.3 (`C:/Users/JuanHerrero/.local/solidtime-php-toolchain/phprun/php.exe`, path existence checked this session) | — |
| Node | Vitest, ESLint, vue-tsc | yes | v24.13.1 (`node --version`) | — |
| PostgreSQL / `pg_isready` / `docker` | feature tests (advisory lock, uuid[] SQL, lateral joins) | no (`pg_isready: command not found`, `docker` not on PATH in this shell) | — | Feature tests run in CI only; keep SQL in `LoggedHoursQuery`/loader classes and cover rules with DB-free unit tests locally (same as Phase 8) |
| Playwright browsers | e2e | not probed | — | CI |

**Missing dependencies with no fallback:** none.
**Missing dependencies with fallback:** local PostgreSQL -> CI (so allocation locking and SQL aggregates are verified in CI, not locally).

## Validation Architecture

`workflow.nyquist_validation` is `true` [VERIFIED: `.planning/config.json`].

### Test Framework
| Property | Value |
|----------|-------|
| Framework | PHPUnit 12 (+ paratest), Vitest 4.1 (happy-dom), Playwright 1.60 |
| Config file | `phpunit.xml`, `vitest.config.ts`, `playwright.config.ts` |
| Quick run command | `C:/Users/JuanHerrero/.local/solidtime-php-toolchain/phprun/php.exe vendor/bin/phpunit tests/Unit/Profitability` and `npx vitest run resources/js/profitability` |
| Full suite command | `composer test` (CI, needs PostgreSQL), `npm run test:unit`, `npm run test:e2e` (CI), `composer analyse`, `composer fix`, `npm run lint`, `npm run type-check` |

DB-free unit tests extend `Tests\TestCase` (run locally); DB feature tests extend `Tests\TestCaseWithDatabase` (`RefreshDatabase`, CI only). Create fork rows with `::query()->create([...])` as Phase 8 tests do (e.g. `MemberWorkWeek::query()->create([...])` in `ChargeabilityTest`).

### Phase Requirements -> Test Map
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

## Security Domain

`security_enforcement` is enabled, ASVS level 1, block on high [VERIFIED: `.planning/config.json`].

### Applicable ASVS Categories

| ASVS Category | Applies | Standard Control |
|---------------|---------|-----------------|
| V2 Authentication | no (reuses `auth:web`, `auth.session`, `verified`) | existing middleware stack |
| V3 Session Management | yes | web group + XSRF on writes, global axios on the client |
| V4 Access Control | **yes (primary)** | `AccessScope`; self endpoints bound to the caller's own member (no member id accepted); Owner/Admin gates via `isFull()`; 404 not 403; org-bound lookups for every id; recursive forbidden-key tests |
| V5 Input Validation | yes | Form Requests: `date_format:Y-m-d`, first-of-month rule for `month`, `integer` bounds, `uuid`, max cells per request, max range length (bound loops), `max:120` names; org-scoped existence of calendar/holiday/member |
| V6 Cryptography | no | — |
| V7/V8 Data protection | yes | days off and calendars are HR-ish data: no audit trait, no logging of dates/notes, override notes never in employee payloads, PMs get only aggregated available/assigned hours |
| V13 API | yes | throttle `profitability-read:` / `profitability-write:` as Phase 8 |

### Known Threat Patterns for this stack

| Pattern | STRIDE | Standard Mitigation |
|---------|--------|---------------------|
| IDOR on `memberId`, `calendar`, `holiday`, `override`, `dayOff`, `project` | Information disclosure / Tampering | look every id up inside `{organization}` (and inside the parent calendar/member); mismatch = same plain 404 |
| Employee edits another person's days off | Tampering / Elevation | `/me` routes take no member id; Admin routes `isFull()` only |
| PM edits allocations of a project they do not manage | Elevation | `canEditPlan(project)` before body validation |
| Concurrent saves defeat the over-allocation rule | Tampering | advisory lock per member + sum after lock (Pattern 3) |
| Past-month rewrite via crafted PUT | Tampering | server-side past-month check (A6) |
| Resource exhaustion: huge date ranges / cell arrays | DoS | cap range length (e.g. 366 days), cap `cells` count, bounded loops; set-based queries |
| Money/cost leak through new payloads or shared prop | Information disclosure | hours-only queries; `workPlanning` carries only flags/URLs/two label groups; forbidden-key scan |
| CSRF on writes | Tampering | web group XSRF, no GET writes |
| Impersonating admin edits | Repudiation | access computed from the authenticated (impersonated) user, as Phase 8 |

## Sources

### Primary (HIGH confidence) — read this session
- `.planning/phases/09-people-assignment-occupancy/09-CONTEXT.md`, `09-UI-SPEC.md` (all 681 lines), `.planning/REQUIREMENTS.md`, `.planning/STATE.md`, `.planning/config.json`, `.claude/CLAUDE.md`
- `.planning/phases/08-project-hour-budgets-profitability/08-PATTERNS.md`, `08-RESEARCH.md` (sections: Pitfalls, Validation, Security, Environment), `08-VERIFICATION.md` / `08-VALIDATION.md` (CI gate text)
- `app/Profitability/Access/{AccessScope,ProfitabilityAccess}.php`, `Reporting/{AvailableHoursCalculator,ChargeabilityService,ChargeabilityQuery,ConsumptionQuery,ReportRange}.php`, `Periods/{PeriodMaterializer,PeriodCalendar}.php`, `Models/{MemberWorkWeek,ContractPeriodMonth,ContractPeriod,ProjectManager,AbsenceProject}.php`, `Http/Controllers/{PeopleViewController,PeopleSettingsController,PlanController,ProjectSummaryController,ProfitabilityPageController}.php`, `Http/Requests/{WorkWeekRequest,PlanRequest}.php`, `Http/Middleware/ShareProfitabilityInertiaData.php`, `ProfitabilityServiceProvider.php`, `routes/*.php`, `database/migrations/*.php`, `config/profitability.php`
- `app/Providers/AppServiceProvider.php:137-139` (route model bindings), `app/Service/PermissionStore.php::getMember`, `app/Service/TimezoneService.php::getLocalDateTimeSqlExpression`, `app/Microsoft365/Auth/MicrosoftIdentityResolver.php` (advisory lock precedent), `vendor/laravel/framework/.../PostgresGrammar.php::compileLock`
- `tests/Unit/Profitability/{ProfitabilityIsolationTest,ProfitabilityLangTest,AccessScopeTest}.php`, `tests/Feature/Profitability/ChargeabilityTest.php`, `tests/TestCaseWithDatabase.php`
- `resources/js/profitability/{labels.ts,ProfitabilityPage.vue,SettingsView.vue,PeopleSettingsCard.vue,planGridMath.ts,format.ts}`, `resources/js/Pages/{Dashboard,ProjectShow}.vue`, `lang/en/profitability.php`, `docs/m365/TOUCHED-CORE-FILES.md` (head), `tests/Tools/m365-merge/ledger-check.sh` (head)

### Secondary (MEDIUM confidence)
- PostgreSQL docs, explicit locking: https://www.postgresql.org/docs/current/explicit-locking.html (row-level lock modes, transaction-level advisory locks, READ COMMITTED lock-wait behaviour; the page does not describe FK-insert locking)

### Tertiary (LOW confidence)
- FK inserts taking key-share locks on the referenced row, `hashtext` collision harmlessness: training knowledge, tagged [ASSUMED] above

## Metadata

**Confidence breakdown:**
- Standard stack: HIGH, no new packages; all components already used in Phase 8
- Architecture: HIGH for module wiring, access, shared props, availability pipeline (read from code); MEDIUM for the lock mechanism (docs cited, FK behaviour assumed, true concurrency only provable in CI/manual)
- Pitfalls: HIGH for code-derived ones (chargeability double deduction, materializer horizon, isolation test, CI arithmetic); MEDIUM for business-rule ones (A1-A12)

**Research date:** 2026-12-01
**Valid until:** 2026-12-31 (stable internal codebase; re-check if Phase 8 code changes before planning)
