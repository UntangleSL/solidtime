---
phase: quick-261203-ftv
plan: "01"
type: execute
wave: 1
depends_on: []
files_modified:
  - app/Profitability/Http/Controllers/PersonAllocationsController.php
  - app/Profitability/Http/Requests/PersonAllocationRequest.php
  - app/Profitability/Allocation/AllocationService.php
  - app/Profitability/routes/planning-person-allocations.php
  - tests/Feature/Profitability/PersonAllocationsTest.php
  - resources/js/profitability/personAssignmentsApi.ts
  - resources/js/profitability/personAssignmentsApi.test.ts
  - resources/js/profitability/PersonAssignmentsDialog.vue
  - resources/js/profitability/PersonAssignmentsDialog.test.ts
  - resources/js/profitability/OccupancyView.vue
  - resources/js/profitability/OccupancyView.test.ts
  - lang/en/profitability.php
  - lang/es/profitability.php
  - tests/Feature/Profitability/PlanningAuthorizationMatrixTest.php
  - tests/Feature/Profitability/AuthorizationMatrixTest.php
  - e2e/profitability-people.spec.ts
autonomous: true
requirements: [PEOP-01, PEOP-02, PEOP-05]

estimate:
  tokens: 130000
  raw_tokens: 130000
  tasks: 3
  confidence: low

must_haves:
  truths:
    - "Clicking a person's name in the Occupancy tab opens a panel for that person: one row per project they are allocated to, six month columns with the same window and navigation as Occupancy (current month from the server's meta.current_month), and footer rows Total assigned and Available per month with the AllocationMeter red over state (D-04, D-09)"
    - "Owner and Admin can edit every project row; a project manager can edit only the rows of projects they manage (AccessScope::canEditAllocations per project), other rows are read-only, and projects the caller cannot view appear only as one bare 'Other projects' total without name or id (D-03, D-09, T-09-20)"
    - "'Add project' offers every project the editor may allocate, archived ones included (badged 'Archived', listed after active ones), and the server accepts cells on archived projects; removing a project row clears that person's hours on it from the current month on and keeps past months (D-14, D-15)"
    - "Past months are read-only in the panel and a changed past cell is rejected by the server with 422; a raise that does not fit the person's free hours is rejected with the free-hours message (compared in exact seconds); lowering is always allowed; the panel saves in one batched PUT that is all-or-nothing (D-04, D-12, D-14)"
    - "GET/PUT profitability/organizations/{organization}/people/{memberId}/assignments answer the same plain 404 to anybody but Owner, Admin and project managers, for a placeholder, a foreign or an unknown member, and for a PUT naming a project the caller may not edit, before the body is validated; no answer carries a money key (D-09, Phase 8 D-16)"
    - "A panel save and a project-card save for the same person serialize on the same per-member advisory lock taken before anything is read (D-16)"
  artifacts:
    - path: app/Profitability/Http/Controllers/PersonAllocationsController.php
      provides: "show (GET) and update (PUT) of one person's allocations across projects"
      contains: "canEditAllocations"
    - path: app/Profitability/Http/Requests/PersonAllocationRequest.php
      provides: "structural validation of cells {project_id, month, planned_seconds} and removed_project_ids"
    - path: app/Profitability/Allocation/AllocationService.php
      provides: "saveForMember(): one locked, all-or-nothing save of one person's cells on several projects"
      contains: "function saveForMember"
    - path: app/Profitability/routes/planning-person-allocations.php
      provides: "routes profitability.people.allocations and profitability.people.allocations.update"
    - path: tests/Feature/Profitability/PersonAllocationsTest.php
      provides: "feature tests: access matrix, over-allocation, past month, PM limited to own projects, removal, no money"
    - path: resources/js/profitability/personAssignmentsApi.ts
      provides: "parser, query, save mutation and 422 mapping of the person endpoint"
    - path: resources/js/profitability/PersonAssignmentsDialog.vue
      provides: "the per-person allocation editor panel"
    - path: resources/js/profitability/OccupancyView.vue
      provides: "person name button that opens PersonAssignmentsDialog"
    - path: tests/Feature/Profitability/PlanningAuthorizationMatrixTest.php
      provides: "MATRIX rows for the two new routes, route count 23"
    - path: e2e/profitability-people.spec.ts
      provides: "browser proof: the Owner changes a person's hours from the Occupancy tab"
  key_links:
    - from: resources/js/profitability/OccupancyView.vue
      to: resources/js/profitability/PersonAssignmentsDialog.vue
      via: "profitability-occupancy-open-person button sets the selected person"
      pattern: "PersonAssignmentsDialog"
    - from: resources/js/profitability/personAssignmentsApi.ts
      to: app/Profitability/routes/planning-person-allocations.php
      via: "GET/PUT `${organization_url}/people/${memberId}/assignments`"
      pattern: "/people/"
    - from: app/Profitability/Http/Controllers/PersonAllocationsController.php
      to: app/Profitability/Allocation/AllocationService.php
      via: "update() calls saveForMember() under the lock key allocation:{memberId}"
      pattern: "saveForMember"
    - from: app/Profitability/Http/Controllers/PersonAllocationsController.php
      to: app/Profitability/Access/AccessScope.php
      via: "canViewOccupancy gate, canViewProject for names, canEditAllocations per project"
      pattern: "canViewOccupancy"
    - from: tests/Feature/Profitability/AuthorizationMatrixTest.php
      to: app/Profitability/Http/Controllers/PersonAllocationsController.php
      via: "PLANNING_CONTROLLERS lists the controller so its routes belong to PlanningAuthorizationMatrixTest"
      pattern: "PersonAllocationsController"
---

<objective>
Per-person allocation editor in the Profitability Occupancy tab (owner request 2026-12-03, follow-up to Phase 9). Today an owner who wants to change one person's dedication must open the "Team assignments" card of every project. After this plan, clicking a person in the Occupancy tab opens a panel with that person's hours per project and month, editable under the same rules as the project card (D-03, D-04, D-12, D-14, D-15, D-16), saved in one batched request.

Purpose: change one person's dedication across projects in one place, without weakening any Phase 9 guarantee (scope 404s, over-allocation block, past months read-only, race-safe lock, hours only, no unmanaged project names for a project manager).

Output: a new fork endpoint (GET/PUT `profitability/organizations/{organization}/people/{memberId}/assignments`) reusing AllocationService, AllocationRules, AvailabilityService and AllocationTotalsQuery; a new `PersonAssignmentsDialog.vue` opened from `OccupancyView.vue`; en/es copy; feature, matrix, vitest and Playwright proofs. Fork isolation: only `app/Profitability`, `resources/js/profitability`, `tests/Feature/Profitability` and the fork-owned files `lang/en|es/profitability.php` and `e2e/profitability-people.spec.ts` change. No core file is edited, so the `docs/m365/TOUCHED-CORE-FILES.md` ledger does not change.

Branch: feature/m365-integration (current branch; do not create another).

## Source coverage

| Source item | Covered by |
|-------------|------------|
| Owner request: click a person in OccupancyView opens a panel | Task 2 |
| Rows per project, six month columns, same window and navigation, server current_month | Task 1 (payload), Task 2 (panel) |
| Footer rows Total assigned vs Available with AllocationMeter red over state | Task 1 (months figures), Task 2 |
| Owner/Admin edit every row; PM only managed rows; others read-only | Task 1 (can_edit per row, PUT 404), Task 2 |
| Add project (only projects the editor may allocate, archived included per D-15) | Task 1 (assignable_projects with is_archived, PUT accepts archived), Task 2 (Archived badge, archived after active) |
| Remove project row clears current and future months | Task 1 (removed_project_ids), Task 2 |
| Past months read-only, 422 server-side | Task 1, Task 2 |
| Raise above free hours rejected with the free-hours message (exact seconds); lowering allowed | Task 1, Task 2 |
| One batched save, all-or-nothing | Task 1, Task 2 |
| Endpoint path, ?from=YYYY-MM, reuse of AllocationService (lock D-16), AllocationRules, AvailabilityService, AllocationTotalsQuery | Task 1 |
| Access: Owner/Admin and any PM; 404 otherwise; 404 for placeholder or foreign member; PUT on non-editable project 404 before body validation | Task 1, Task 3 (matrix) |
| Hours only, no money keys | Task 1, Task 3 (matrix money scan) |
| en/es copy, same keys (ProfitabilityLangTest) | Task 3 |
| Feature tests, matrix rows + PLANNING_CONTROLLERS + route count, vitest panel + API, one e2e step | Tasks 1, 2, 3 |
| PEOP-01, PEOP-02, PEOP-05 | Tasks 1, 2, 3 |
| D-01, D-03, D-04, D-09, D-12, D-14, D-15, D-16 | cited in the task actions |

## Claude's discretion choices (documented, owner may revisit)

- DC-1 (protects T-09-20, T-09-26, T-09-37): a project the caller cannot view (`AccessScope::canViewProject` false, i.e. a project manager looking at a project they neither manage nor account-manage) is never named. Its hours are folded into one read-only "Other projects" row (`other_months`, bare totals per month). The owner's "other rows read-only" holds; the existing matrix scan that forbids unmanaged project names in any PM answer keeps passing.
- DC-2: within one save, the over-allocation check uses the person's month total after the whole save (stored rows of every project, with the edited cells at their new values and removed projects at 0 from the current month on). Per cell, `AllocationRules::decide(existing, new, available, totalAfter - new)`. Effect: hours can move from project A to project B in one save even when the month is full; a raise still never fits above the person's available hours. The project card's rule is the special case of a single project.
- DC-3: the rows are the projects with an allocation of the person in a window month or in any month from the current month on.
- DC-4 (honours D-15, "allocations on archived projects are allowed"): "Add project" offers every project the caller may allocate, archived ones included. `assignable_projects` carries `is_archived`; the picker shows an "Archived" badge on them and lists them after the active ones. The PUT accepts cells on archived projects exactly like active ones, and an archived project that already has hours is an editable row.
- DC-5: the panel is a wide dialog (`Dialog` + `DialogContent` with `sm:max-w-5xl` from `@/packages/ui/src/dialog`, as `resources/js/Components/Billing/TrialUpgradeModal.vue` uses them) because `DialogModal` caps at `2xl` and cannot hold six month columns. It opens directly editable (no separate edit mode); its window is local (starts at the Occupancy window, not written to the URL); edits survive window moves; closing discards pending edits.
- DC-6: a project named both in `cells` and in `removed_project_ids` is a 422.
- UI-SPEC Surface 2 said Occupancy rows "are not links": the owner's request overrides it for the person name only (a button), the month cells stay plain.
</objective>

<execution_context>
@~/.claude/gsd-core/workflows/execute-plan.md
@~/.claude/gsd-core/templates/summary.md
</execution_context>

<context>
@.planning/STATE.md
@.claude/CLAUDE.md
@.planning/phases/09-people-assignment-occupancy/09-CONTEXT.md
@.planning/phases/09-people-assignment-occupancy/09-UI-SPEC.md
@.planning/phases/09-people-assignment-occupancy/09-08-SUMMARY.md
@.planning/phases/09-people-assignment-occupancy/09-11-SUMMARY.md
@.planning/phases/09-people-assignment-occupancy/09-12-SUMMARY.md
@.planning/phases/09-people-assignment-occupancy/09-17-SUMMARY.md

<interfaces>
Contract shared by the three tasks (Task 1 produces it, Task 2 consumes it, Task 3 proves it).

Routes (new file app/Profitability/routes/planning-person-allocations.php, web group, prefix `profitability`, same middleware stack as app/Profitability/routes/planning-allocations.php):
- GET  `/organizations/{organization}/people/{memberId}/assignments` -> PersonAllocationsController@show, name `profitability.people.allocations`, `whereUuid(['organization', 'memberId'])`, `throttle:120,1,profitability-read:`
- PUT  same path -> PersonAllocationsController@update, name `profitability.people.allocations.update`, `whereUuid(['organization', 'memberId'])`, middleware `check-organization-blocked` and `throttle:60,1,profitability-write:`

GET ?from=YYYY-MM (missing, malformed or outside 2000-2100: the current month in Europe/Madrid) answers 200 with JSON:
- data.member_id: string; data.name: string (the person's user name)
- data.months: object keyed by the six window months `YYYY-MM-01`, each { available_seconds: int|null (null = no working week, D-12), assigned_seconds: int (the person's total on every project, AllocationTotalsQuery) }
- data.projects: list sorted by lower-cased name then id, each { project_id, name, color, client_name: string|null, is_archived: bool, can_edit: bool, months: object `YYYY-MM-01` -> seconds for window months that have a row (empty object `{}` when none) }. Only projects the caller can view (canViewProject).
- data.other_months: object `YYYY-MM-01` -> seconds summed over projects the caller cannot view (empty object `{}` when none; always `{}` for Owner/Admin)
- data.assignable_projects: list with active projects first, then archived ones, each group sorted by lower-cased name then id, each { project_id, name, color, client_name: string|null, is_archived: bool }: every project of the organization the caller may allocate (canEditAllocations), archived included (D-15), that is not already in data.projects
- meta: { from: `YYYY-MM`, months: six `YYYY-MM-01`, current_month: `YYYY-MM-01` (Europe/Madrid), today: `YYYY-MM-DD` }
- No key matching /(amount|cost|margin|revenue|cents)/i at any depth.

PUT body: { cells: [{ project_id: uuid, month: `YYYY-MM-01`, planned_seconds: int 0..2678400 }] (present, max 600), removed_project_ids?: [uuid] (max 200, distinct) }. Archived projects are accepted like active ones (D-15). Answers 204; 422 with errors keyed `cells.{i}.planned_seconds` (free-hours message), `cells.{i}.month` (past note), `cells.{i}.project_id`, `cells`, `removed_project_ids`; 404 as described in the truths. A project id that is not a uuid is a 422 from validation (it names no project); a well-formed uuid of an unknown, foreign or not-editable project is a 404 raised before validation.

Server copy reused (no new backend key): `profitability.assignments.over_error` (":name has only :free free in :month. Assign :free or less."), `profitability.assignments.no_free_error`, `profitability.assignments.past_note`, `validation.distinct`, `validation.exists`.

Frontend copy keys (Task 3 adds them to both lang files under the existing `occupancy` group, which the shared prop already sends only to scopes that may view occupancy; Task 2 uses exactly these paths):
- occupancy.person.open_aria (":name"), occupancy.person.title (":name"), occupancy.person.description
- occupancy.person.columns.project
- occupancy.person.rows.total, occupancy.person.rows.available
- occupancy.person.other_projects, occupancy.person.other_projects_tooltip
- occupancy.person.read_only_note, occupancy.person.archived
- occupancy.person.add_project, occupancy.person.search_projects, occupancy.person.picker_empty
- occupancy.person.remove_aria (":project", ":name"), occupancy.person.remove_helper
- occupancy.person.cell_aria (":project", ":month")
- occupancy.person.empty_title, occupancy.person.empty_body
- occupancy.person.load_error, occupancy.person.close
Existing keys reused by the panel: common.total, common.this_month, common.this_month_suffix, common.previous_months, common.next_months, common.window, common.try_again, common.save_error, common.discard_changes, assignments.save, assignments.saved, assignments.unsaved, assignments.save_disabled_reason, assignments.over_error, assignments.no_free_error, assignments.past_note, occupancy.cell.free, occupancy.cell.over, occupancy.cell.full, occupancy.cell.none, occupancy.no_working_week, occupancy.meter_valuetext, occupancy.meter_no_free.

Panel test ids (Task 2 renders them, Task 3's e2e uses them): profitability-occupancy-open-person (in OccupancyView), profitability-person-assignments-dialog, -row (with data-project-id), -other-row, -cell (input), -value (read-only text), -cell-error, -total (with data-month and data-status), -available, -add-project, -project-option, -remove, -save, -discard, -unsaved, -previous, -next, -this-month, -window, -loading, -error, -read-only-note, -past-note (all prefixed profitability-person-assignments-).
</interfaces>
</context>

<tasks>

<task type="auto" tdd="true">
  <name>Task 1: Per-person allocations endpoint (GET/PUT) on AllocationService, with feature tests</name>
  <files>app/Profitability/Http/Controllers/PersonAllocationsController.php, app/Profitability/Http/Requests/PersonAllocationRequest.php, app/Profitability/Allocation/AllocationService.php, app/Profitability/routes/planning-person-allocations.php, tests/Feature/Profitability/PersonAllocationsTest.php</files>
  <read_first>
    - app/Profitability/Http/Controllers/ProjectAllocationsController.php (the analog: 404 helper before the body, today(), fromParameter(), stdClass for empty maps, JSON shape and docblock style)
    - app/Profitability/Allocation/AllocationService.php (save(), the lock statement, write(), overMessage(), monthLabel(), hours(), label())
    - app/Profitability/Allocation/AllocationRules.php and app/Profitability/Allocation/AllocationTotalsQuery.php
    - app/Profitability/Http/Requests/AllocationRequest.php (rules, after(), cells(), MAX_* constants)
    - app/Profitability/routes/planning-allocations.php (middleware stack and comment style)
    - app/Profitability/Access/AccessScope.php (canViewOccupancy, canViewProject, canEditAllocations, isFull, managedProjectIds)
    - app/Profitability/Reporting/AvailabilityService.php (monthsFor signature)
    - tests/Feature/Profitability/ProjectAllocationsTest.php and tests/Feature/Profitability/AllocationOverAllocationTest.php (fixture helpers, CoversClass/UsesClass lists, setTestNow 2027-03-10, exact message assertions, query-log lock tests)
  </read_first>
  <behavior>
    - GET as Owner: one row per project with hours of the person (window month or any month from the current month on), each with can_edit true; months carry available_seconds and assigned_seconds totals; other_months is empty; assignable_projects lists every other project of the organization, archived ones included with is_archived true and listed after the active ones (D-15).
    - PUT as Owner with a cell on an archived project the person has no hours on: 204 and the row is stored (D-15); the next GET lists that project as a row with is_archived true and can_edit true.
    - GET as the project manager of PA when the person also has hours on PB (not managed): PA appears by name with can_edit true; PB's name and id are absent and its hours appear in other_months; assignable_projects holds only managed projects not already listed.
    - GET as a PM who is also account manager of client C: a project of C the PM does not manage appears by name with can_edit false.
    - GET and PUT (even with an invalid body) as an account manager who manages no project, a core Manager, an employee: plain 404, never 422. Target member that is a placeholder, of another organization, or unknown: plain 404.
    - PUT as PM with a cell on an unmanaged project (or a project of another organization, or an unknown uuid): 404 before validation, nothing written, even when the rest of the body is invalid. A cell on PA: 204.
    - PUT as Owner with a project_id that is not a uuid (for example "not-a-uuid"): 422 on cells.0.project_id, nothing written (a malformed id names no project, so validation answers, not the 404 check).
    - PUT raising above free hours: 422 on cells.{i}.planned_seconds with exactly "Ana Employee has only 84 h free in Mar 2027. Assign 84 h or less." (40 h week, March 2027 = 23 weekdays = 184 h available, 100 h stored elsewhere); exactly the free seconds fit (204).
    - PUT in a full month lowering project A by 10 h and raising project B by 10 h in the same body: 204 (DC-2); raising B alone: 422.
    - PUT lowering an over-allocated month: 204. Changed past cell: 422 on cells.{i}.month with the past note; unchanged past cell: no-op.
    - PUT with removed_project_ids: rows of that project for this person from the current month on are deleted, past rows kept, other people's rows untouched.
    - One failing cell rolls back the whole save. The first pg_advisory_xact_lock query (binding allocation:{memberId}) precedes the first project_allocations query.
    - A project both in cells and in removed_project_ids: 422. Payload keys never match the money pattern. ?from malformed falls back to the current month.
  </behavior>
  <action>
Build the per-person endpoint as a sibling of ProjectAllocationsController, reusing the Phase 9 services (D-01, D-03, D-04, D-09, D-12, D-14, D-15, D-16). Follow the contract in the plan's interfaces block exactly.

1. Route file app/Profitability/routes/planning-person-allocations.php: copy the structure, middleware and comment style of planning-allocations.php; the two routes, names, uuid constraints and throttles are listed in the interfaces block. The provider already loads every file of the routes directory; do not touch the provider or any core route file.

2. PersonAllocationRequest (FormRequest, authorize true): rules mirror AllocationRequest but each cell is `array:project_id,month,planned_seconds` with `project_id` required string uuid, and the removal list is `removed_project_ids` (sometimes, array, max AllocationRequest::MAX_REMOVED, each required string uuid distinct). Reuse AllocationRequest::MAX_CELLS and MAX_SECONDS. after(): a (project_id, month) pair appears once (error on `cells`, validation.distinct), and a project id may not appear both in cells and in removed_project_ids (error on `removed_project_ids`, validation.distinct, DC-6). Accessors cells() (list of project_id lower-cased, month, planned_seconds int) and removedProjectIds() (lower-cased list), typed for PHPStan level 7.

3. AllocationService::saveForMember(Organization $organization, Member $member, array $cells, array $removedProjectIds, CarbonImmutable $today): void. Return early when both lists are empty. Inside one DB::transaction: first statement is the same advisory lock save() takes, with the same key `allocation:` plus the member id (D-16; extract a private const or helper for the prefix so both methods share it, without changing save()'s behaviour or its query order). After the lock: load the referenced projects scoped to the organization keyed by id (an unknown id adds `cells.{i}.project_id` with validation.exists; defense in depth, the controller already 404s); read every ProjectAllocation row of this member in the cell months across all projects (one query); read availability with AvailabilityService::monthsFor for this member and those months (a placeholder counts as 0 available, D-12). Compute per month the total after the save: stored seconds of every project, with edited cells at their new value and removed projects at 0 when the month is on or after the current month. Per cell, in body order: unchanged value is skipped (also in the past); a changed cell before the current month (decided from $today, Europe/Madrid) errors on `cells.{i}.month` with profitability.assignments.past_note (D-14); otherwise AllocationRules::decide(existing, new, available, totalAfter - new) and a refusal errors on `cells.{i}.planned_seconds` with the existing overMessage() (D-04, DC-2). Collect every error and throw one ValidationException (all-or-nothing). Then write passing cells through the existing private write() (0 deletes the row) and delete this member's rows of the removed projects from the current month on (past kept). Writes only project_allocations; organization_id always from the route organization. Update the class docblock to describe both entry points.

4. PersonAllocationsController (constructor injects ProfitabilityAccess, ConsumptionQuery, AvailabilityService, AllocationTotalsQuery, AllocationService). A private gate resolves the scope with ProfitabilityAccess::forUser; when it cannot view occupancy (D-09), or the member is not in the organization, or is a placeholder (role Role::Placeholder), throw the same ModelNotFoundException setModel(Member::class, [$memberId]) in every case (no oracle). Reuse the today() and fromParameter() logic of ProjectAllocationsController as private methods (do not edit that controller).
   - show(): window of six months from `from`; rows query: this member's allocations in the organization where the month is in the window or on/after the current month (DC-3); load those projects with their client in one query; split into viewable (canViewProject: listed with name, color, client name, is_archived, can_edit = canEditAllocations, window seconds) and not viewable (summed per window month into other_months, DC-1, never named). months from AvailabilityService::monthsFor and AllocationTotalsQuery::assignedByMemberMonth (one call each). assignable_projects: every organization project, archived included (D-15, DC-4; restricted to managedProjectIds when the scope is not full), filtered by canEditAllocations, minus listed projects, each with is_archived; sorted active first then archived, each group by lower-cased name then id. Do not filter on archived_at anywhere in this controller or in saveForMember. Empty maps serialize as objects (stdClass); the projects list is sorted by lower-cased name then id. Hours only: no money key.
   - update(): run the gate first; then, before the FormRequest is resolved, collect every project id named in the raw input (cells[*].project_id and removed_project_ids[*], only strings matching a uuid, lower-cased, unique); load them scoped to the organization (archived projects included, D-15); if any is missing or the scope cannot edit its allocations (canEditAllocations), throw ModelNotFoundException setModel(Project::class, [that id]) so the caller gets a plain 404 before body validation (owner request, like ProjectAllocationsController). Values that are not uuid strings are skipped by this pre-check and left to PersonAllocationRequest, which answers 422 on `cells.{i}.project_id` (a malformed id names no project, so a 422 reveals nothing); a well-formed uuid of an unknown, foreign or not-editable project is always the 404. Only then resolve PersonAllocationRequest via app(), call saveForMember with today(), answer 204.
   - Class docblock in the style of ProjectAllocationsController explaining access, DC-1, DC-2 and the 404-before-body rule.

5. tests/Feature/Profitability/PersonAllocationsTest.php (TestCaseWithDatabase, setTestNow 2027-03-10 10:00 UTC, CoversClass PersonAllocationsController, PersonAllocationRequest, AllocationService, UsesClass list copied from ProjectAllocationsTest): implement every case of the behavior block as its own test method (at least 18 test_ methods; a data provider for the outside scopes counts once). Assert exact 422 messages and keys, the database state after each write, the 404 bodies carrying no person name, the lock order through the query log, and a recursive money-key scan of the GET JSON. Feature PHPUnit runs only in CI: run php -l, Pint and PHPStan locally and report the feature run as PENDING CI. The SUMMARY must include a table that maps each behavior bullet of this task to the test_ method name(s) that prove it, with no bullet left unmapped.

Do not modify ProjectAllocationsController, AllocationRequest, AllocationRules or any core file.
  </action>
  <verify>
    <automated>export PHP_BIN="${PHP_BIN:-C:/Users/JuanHerrero/.local/solidtime-php-toolchain/phprun/php.exe}"; for f in app/Profitability/Http/Controllers/PersonAllocationsController.php app/Profitability/Http/Requests/PersonAllocationRequest.php app/Profitability/Allocation/AllocationService.php app/Profitability/routes/planning-person-allocations.php tests/Feature/Profitability/PersonAllocationsTest.php; do "$PHP_BIN" -l "$f" || exit 1; done && "$PHP_BIN" vendor/bin/pint --test app/Profitability tests/Feature/Profitability && "$PHP_BIN" -d memory_limit=2G vendor/bin/phpstan analyse --configuration=phpstan.neon --no-progress && "$PHP_BIN" vendor/bin/phpunit tests/Unit/Profitability && grep -q "function saveForMember" app/Profitability/Allocation/AllocationService.php && test "$(grep -c 'function test_' tests/Feature/Profitability/PersonAllocationsTest.php)" -ge 18 && "$PHP_BIN" artisan route:list --path=profitability --json | node -e "let s='';process.stdin.on('data',d=>s+=d).on('end',()=>{const r=JSON.parse(s).filter(x=>/^profitability\.people\.allocations/.test(x.name||''));const put=r.find(x=>x.method.includes('PUT'));console.log(r.map(x=>x.method+' '+x.uri).join('\n'));process.exit(r.length===2&&put&&put.middleware.some(m=>/CheckOrganizationBlocked/.test(m))?0:1)})"</automated>
    <fails_when>A new PHP file has a syntax error, Pint or PHPStan level 7 reports anything, the Profitability unit tests (isolation canary included) fail, saveForMember is missing, the feature class has fewer than 18 tests, or route:list does not show exactly the two profitability.people.allocations routes with check-organization-blocked on the PUT. The feature tests themselves run in CI (PENDING CI).</fails_when>
  </verify>
  <acceptance_criteria>
    - Routes `profitability.people.allocations` (GET) and `profitability.people.allocations.update` (PUT) exist under the web group with uuid constraints and throttles; the PUT has check-organization-blocked.
    - AllocationService::saveForMember takes the advisory lock with the key `allocation:{memberId}` before any project_allocations read, decides each changed cell with AllocationRules::decide against the month total after the save, rejects changed past cells, throws one ValidationException for all failing cells, and deletes removed projects' rows from the current month on only.
    - PersonAllocationsController answers the identical plain 404 for every out-of-scope caller and every placeholder, foreign or unknown member, and 404 for a PUT naming (as a uuid) a project the caller may not edit, or an unknown or foreign project, before PersonAllocationRequest is resolved; a non-uuid project_id is a 422 on cells.{i}.project_id.
    - Archived projects are accepted by the PUT and offered in assignable_projects with is_archived true, after the active ones (D-15).
    - The GET payload follows the interfaces contract; projects the caller cannot view are only in other_months; no money key.
    - tests/Feature/Profitability/PersonAllocationsTest.php holds at least 18 test methods covering every behavior bullet.
  </acceptance_criteria>
  <done>Local gates green (php -l, Pint, PHPStan, unit Profitability tests, route canary); the new feature class is written and pending CI; no core file and no existing allocation class other than AllocationService changed; the SUMMARY maps every Task 1 behavior bullet to its test_ method name(s).</done>
</task>

<task type="auto" tdd="true">
  <name>Task 2: Person assignments panel opened from the Occupancy tab, with vitest</name>
  <files>resources/js/profitability/personAssignmentsApi.ts, resources/js/profitability/personAssignmentsApi.test.ts, resources/js/profitability/PersonAssignmentsDialog.vue, resources/js/profitability/PersonAssignmentsDialog.test.ts, resources/js/profitability/OccupancyView.vue, resources/js/profitability/OccupancyView.test.ts</files>
  <read_first>
    - resources/js/profitability/assignmentsApi.ts and resources/js/profitability/assignmentsApi.test.ts (defensive parser, query with keepPreviousData and 404 no-retry, PUT mutation, cellErrorsFrom422, axios mocking)
    - resources/js/profitability/assignmentsMath.ts (cellError, ceilingSeconds, cellKey, unsavedCount, ALLOCATION_STEP_SECONDS)
    - resources/js/profitability/ProjectAssignmentsCard.vue (edit grid, NumberField cells, free/over captions, Combobox picker, remove as pending edit, footer, save flow with useInvalidateProfitability, keyboard behaviour, edits map that survives window moves, availability cached across windows)
    - resources/js/profitability/OccupancyView.vue and resources/js/profitability/OccupancyView.test.ts (row markup, labels, month window, AllocationMeter usage, cellStatus, test harness mocks)
    - resources/js/profitability/occupancyApi.ts (cellStatus, organization_url use, query key shape)
    - resources/js/profitability/monthWindow.ts, resources/js/profitability/format.ts, resources/js/profitability/labels.ts, resources/js/profitability/settingsApi.ts (useInvalidateProfitability)
    - resources/js/Components/Billing/TrialUpgradeModal.vue (direct use of the dialog primitives)
    - .planning/phases/09-people-assignment-occupancy/09-UI-SPEC.md sections "Surface 1" and "Surface 2"
  </read_first>
  <behavior>
    - personAssignmentsApi: parse drops malformed projects and assignable entries, reads `{}` and `[]` month maps as empty, keeps null available_seconds, rejects a payload without meta; fetch sends `from` only when set and builds `${organization_url}/people/${memberId}/assignments`; save PUTs `{ cells, removed_project_ids }`; personCellErrorsFrom422 maps `cells.{i}.planned_seconds|month|project_id` to `cellKey(project_id, month)` of the i-th sent cell and any other field to `general`, and returns null for non-422 failures; changedProjectCells leaves out unchanged cells and cells of removed projects.
    - Dialog: renders one row per project with the project name, archived badge when archived, and the "Other projects" read-only row only when other_months has hours in the window.
    - Rows with can_edit false and past months render read-only text (no input); the read-only note shows only when some row is read-only; the past-months caption shows when the window holds a past month.
    - Typing a raise that makes the month total exceed available shows the over_error (or no_free_error) with the person's name and the floored free hours, and Save is disabled with the save_disabled_reason; lowering project A and raising project B by the same amount in a full month shows no error (DC-2).
    - Footer: Total assigned per month reflects typed values (server total plus deltas) with an AllocationMeter and red over state (icon plus words); Available shows hours or "No working week".
    - Add project lists only assignable_projects not already rows, archived ones included with an "Archived" badge and listed after the active ones (D-15), and adds an editable row (an archived project added this way is editable and saves like any other); removing a persisted row strikes it and clears its current and future cells; removing a just-added row drops it.
    - personAssignmentsApi parses is_archived on assignable projects (missing or non-boolean reads as false).
    - Save sends one PUT with changed cells and removed_project_ids, toasts "Assignments saved." and refreshes the profitability queries; a 422 keeps the edits and shows the server message on the cell; a transport error toasts common.save_error.
    - OccupancyView: a non-placeholder person's name is a button that opens the dialog for that member with the Occupancy window's from; a placeholder's name stays plain text.
  </behavior>
  <action>
Per the owner request and D-03, D-04, D-09, D-12, D-14, D-15, build the panel on the Task 1 contract (interfaces block). Copy patterns from ProjectAssignmentsCard rather than inventing new ones.

1. personAssignmentsApi.ts: header comment in the style of assignmentsApi.ts. Types PersonAssignmentsPayload (data: member_id, name, months, projects, other_months, assignable_projects; meta: from, months, current_month, today), PersonProjectRow, AssignableProject, PersonMonth. Defensive parsePersonAssignments(value) returning null when malformed. fetchPersonAssignments(url, from). usePersonAssignmentsQuery(memberId, from): URL from useProfitabilityProps().organization_url plus `/people/${memberId}/assignments`, key `['profitability', orgId, 'person-assignments', memberId, from]` (inside the `['profitability', orgId]` prefix so useInvalidateProfitability refreshes it), enabled only with a URL and a member id, 404 not retried, keepPreviousData. savePersonAssignments(url, body) and useSavePersonAssignments(). Pure helpers exported and tested here: changedProjectCells(edits, removedProjectIds) and personCellErrorsFrom422(error, sentCells) (regex for cells.{i}.(planned_seconds|month|project_id), using validationErrors from contractsApi and cellKey from assignmentsMath with the project id as first part). Reuse isNotFound from summaryApi.

2. PersonAssignmentsDialog.vue (the file name must not end in View.vue: ProfitabilityPage discovers tabs by that suffix). Props: show, memberId, memberName, initialFrom (YYYY-MM or null); emit close. Built on Dialog/DialogContent (class sm:max-w-5xl)/DialogHeader/DialogTitle/DialogDescription/DialogFooter from @/packages/ui/src/dialog (DC-5). Content:
   - Title occupancy.person.title with the person's name (payload name once loaded, prop before), description line, and the month navigation group of the Occupancy toolbar (previous, window label, next, This month when the window does not hold the server's current month) driving a local `from` that starts at initialFrom; a 16px LoadingSpinner while refetching.
   - Table (role="table", CSS grid like the card, Project column sticky left): one row per project (colour dot, name truncated with title, client name in 12px text-secondary, archived badge), six month columns (current month header 600 with common.this_month_suffix), Total column. Current and future months of rows with can_edit render NumberField inputs (step 0.5, min 0, select on focus, aria-label occupancy.person.cell_aria, Enter moves to the same month in the next editable row, as in the card); past months and rows with can_edit false render text. Each editable row has a 32px ghost Trash2 remove button (aria-label occupancy.person.remove_aria). The "Other projects" row (other_months) is read-only with a tooltip occupancy.person.other_projects_tooltip.
   - Footer rows (border-t): Total assigned per month = server assigned_seconds plus the deltas of edited cells minus the original hours of removed persisted rows for months on or after the current month; an AllocationMeter (value total, capacity available, size sm) and the status line from occupancyApi.cellStatus with occupancy.cell.* copy (red OctagonAlert plus words when over, never colour alone, D-04). Available row: hours, or occupancy.no_working_week when null.
   - Over-allocation mirror (D-04, D-12, DC-2): for each changed, raised cell use assignmentsMath.cellError with elsewhere = month total after edits minus the typed value; show assignments.over_error or assignments.no_free_error (name = person, month = formatMonth, free = formatHours of ceilingSeconds) in a FieldError under the input. Save is disabled while any such error or an unresolved server cell error exists, with assignments.save_disabled_reason replacing the unsaved line.
   - Add project: Combobox with UserPlus trigger occupancy.person.add_project, search occupancy.person.search_projects, items from assignable_projects not already rows (name plus client), archived projects included with a Badge occupancy.person.archived and ordered after the active ones (keep the server order: active first, then archived; D-15, DC-4), empty text occupancy.person.picker_empty; choosing adds an editable row (also for an archived project, which keeps its archived badge in the row) and focuses its first input. Helper line occupancy.person.remove_helper under the picker.
   - Edits map keyed cellKey(projectId, month) survives window moves; per-month figures (available, server total, original per project) are cached from every fetched window so the Save gate and the Total row stay right for months no longer visible (same technique as the card).
   - Footer (aria-live unsaved count via assignments.unsaved and unsavedCount, Discard via common.discard_changes, PrimaryButton assignments.save with loading). Save: one mutateAsync with changedProjectCells and removed_project_ids; on success toast assignments.saved, await useInvalidateProfitability(), then clear edits and stay open showing the saved figures; on 422 map with personCellErrorsFrom422 and keep edits; otherwise toast common.save_error.
   - States: loading (LoadingSpinner, aria-busy), error line occupancy.person.load_error with Try again (refetch), empty (occupancy.person.empty_title/empty_body plus the Add project picker for editors). Closing (X or Escape, occupancy.person.close) emits close and drops pending edits.
   - Every element listed in the interfaces block carries its data-testid; rows carry data-project-id, total cells data-month and data-status.

3. OccupancyView.vue: for rows that are not placeholders wrap the name in a button (type button, data-testid profitability-occupancy-open-person, aria-label occupancy.person.open_aria, text-left truncate, hover underline, focus-visible ring) keeping the inner span with data-testid profitability-occupancy-name; placeholders keep the plain span. Clicking stores the selected member id and name; render one PersonAssignmentsDialog bound to that selection with initialFrom = meta.from (or the current from), and on close clear the selection and return focus to the button that opened it. Update the header comment: the person name opens the per-person editor (owner request 2026-12-03); month cells stay plain and still never break hours down by project.

4. Tests (vitest + @vue/test-utils with the same mocks as OccupancyView.test.ts and assignmentsApi.test.ts): personAssignmentsApi.test.ts covers the API behavior bullets; PersonAssignmentsDialog.test.ts covers every dialog bullet (label tree in the mocked props can carry the occupancy.person keys; the t() fallback returns the path otherwise, so assert on test ids and on substituted values such as the person's name and free hours); OccupancyView.test.ts gains a test that the open-person button opens the dialog for a non-placeholder and is absent for a placeholder. Adjust any existing OccupancyView assertion that assumed no interactive element in the name cell, citing the owner request.
  </action>
  <verify>
    <automated>test -f resources/js/profitability/personAssignmentsApi.test.ts && test -f resources/js/profitability/PersonAssignmentsDialog.test.ts && npx vitest run resources/js/profitability && npx eslint resources/js/profitability && npx prettier --check "resources/js/profitability/**/*.{ts,vue}" && npm run type-check</automated>
    <fails_when>A new test file is missing, any vitest test under resources/js/profitability fails (existing OccupancyView and assignments tests included), ESLint reports an error, Prettier reports an unformatted file, or vue-tsc reports a type error.</fails_when>
  </verify>
  <acceptance_criteria>
    - Clicking a non-placeholder name in OccupancyView mounts PersonAssignmentsDialog for that member; the dialog requests `${organization_url}/people/${memberId}/assignments` with the Occupancy window's from.
    - The dialog shows one row per project, read-only text for past months and for rows with can_edit false, an "Other projects" row only for other_months hours, footer Total assigned (with AllocationMeter and red over state) and Available per month.
    - A raised cell that does not fit shows the free-hours message and disables Save; moving hours between projects within a full month shows no error.
    - Add project lists only assignable_projects, archived ones included with an "Archived" badge after the active ones; removing a row is a pending edit; Save sends exactly one PUT and refreshes the profitability queries; 422 messages land on their cells.
    - vitest, ESLint, Prettier and vue-tsc are green.
  </acceptance_criteria>
  <done>The Occupancy tab opens a working per-person editor, all frontend gates green, no file outside resources/js/profitability touched.</done>
</task>

<task type="auto">
  <name>Task 3: en/es copy, authorization matrix rows and the Occupancy e2e step</name>
  <files>lang/en/profitability.php, lang/es/profitability.php, tests/Feature/Profitability/PlanningAuthorizationMatrixTest.php, tests/Feature/Profitability/AuthorizationMatrixTest.php, e2e/profitability-people.spec.ts</files>
  <read_first>
    - lang/en/profitability.php and lang/es/profitability.php (the `assignments` and `occupancy` groups, tone of the Spanish copy)
    - tests/Unit/Profitability/ProfitabilityLangTest.php
    - tests/Feature/Profitability/PlanningAuthorizationMatrixTest.php (MATRIX, PLANNERS, validBody, fixture with PA and PB "Quokka Rebrand", the PM name scan test, assertCount(21, $names))
    - tests/Feature/Profitability/AuthorizationMatrixTest.php (PLANNING_CONTROLLERS)
    - e2e/profitability-people.spec.ts (webRequest, setWorkWeek, assignHours, billableProject, memberName, serverMonth, the allocation-block test)
  </read_first>
  <action>
1. Copy (owner request; ProfitabilityLangTest requires the same nested keys in both files): add an `occupancy.person` group with exactly the keys of the interfaces block to lang/en/profitability.php and lang/es/profitability.php, inside the existing `occupancy` group so the shared prop keeps sending it only to scopes that may view occupancy (D-09). English: open_aria "Open the assignments of :name"; title ":name: assignments"; description "Hours per project and month. Changes are saved together."; columns.project "Project"; rows.total "Total assigned"; rows.available "Available"; other_projects "Other projects"; other_projects_tooltip "Hours on projects you do not manage."; read_only_note "You can change the projects you manage. Other rows are read-only."; archived "Archived"; add_project "Add project"; search_projects "Search projects"; picker_empty "No more projects to add."; remove_aria "Remove :project from the assignments of :name"; remove_helper "Removing a project clears this person's hours on it from this month on. Past months stay."; cell_aria ":project, :month, assigned hours"; empty_title "No assignments in these months"; empty_body "Add a project to plan this person's hours."; load_error "Couldn't load the assignments. Try again."; close "Close assignments". Spanish, same placeholders: "Abrir las asignaciones de :name"; ":name: asignaciones"; "Horas por proyecto y mes. Los cambios se guardan juntos."; "Proyecto"; "Total asignado"; "Disponible"; "Otros proyectos"; "Horas en proyectos que no gestionas."; "Puedes cambiar los proyectos que gestionas. El resto de filas es de solo lectura."; "Archivado"; "Añadir proyecto"; "Buscar proyectos"; "No hay más proyectos que añadir."; "Quitar :project de las asignaciones de :name"; "Quitar un proyecto borra las horas de esta persona en él desde este mes. Los meses pasados se mantienen."; ":project, :month, horas asignadas"; "Sin asignaciones en estos meses"; "Añade un proyecto para planificar las horas de esta persona."; "No se han podido cargar las asignaciones. Inténtalo de nuevo."; "Cerrar asignaciones". Match the existing Spanish tone of the `assignments` group if it differs.

2. Authorization matrix (D-03, D-09): in AuthorizationMatrixTest add `App\Profitability\Http\Controllers\PersonAllocationsController` to PLANNING_CONTROLLERS (its own canary count of 19 stays). In PlanningAuthorizationMatrixTest: import and add #[CoversClass(PersonAllocationsController::class)]; MATRIX rows `profitability.people.allocations` (GET, params organization + memberId => employee_member, body null, success 200, expect PLANNERS) and `profitability.people.allocations.update` (PUT, same params, body `person_allocation`, success 204, expect PLANNERS); validBody `person_allocation` = one cell on project_a for April 2027 with 20 h (far below the employee's free hours); assertCount(21, $names) becomes assertCount(23, $names); the docblocks say seven controllers and 23 routes. In test_project_manager_never_receives_names_of_projects_they_do_not_manage add the positive checks that the PM's person answer lists PA (by project id) and carries the employee's PB hours only as other_months['2027-03-01'] = 10 h. Never weaken an existing expectation; a mismatch in CI is a defect to report.

3. e2e/profitability-people.spec.ts: add one test "the owner changes a person's hours from the Occupancy tab" (update the file header comment to mention it). Arrange with the existing helpers: employee name, billableProject("Dedication project"), setWorkWeek for the employee, assignHours 8 h. As the Owner (page) open /profitability?view=occupancy, click profitability-occupancy-open-person inside the occupancy row with data-member-id of the employee, expect profitability-person-assignments-dialog visible and the project row (data-project-id) first profitability-person-assignments-cell to have value 8. Fill 999 and Tab: profitability-person-assignments-cell-error contains the employee's name and "has only", Save disabled. Fill 12 and Tab: no cell error, Save enabled; click Save while waiting for a PUT response to /people/{employee.memberId}/assignments with status 204; expect the toast "Assignments saved." and the employee's Occupancy row to contain "12 h". Playwright runs only in CI: locally run ESLint, Prettier and playwright test --list.

4. Profitability CI expectation for the summary: one new feature class (PersonAllocationsTest) brings the Profitability PASS lines from 160 (40 classes x 4) to 164 (41 classes x 4). Do not edit docs/m365/TOUCHED-CORE-FILES.md (no core file touched).
  </action>
  <verify>
    <automated>export PHP_BIN="${PHP_BIN:-C:/Users/JuanHerrero/.local/solidtime-php-toolchain/phprun/php.exe}"; for f in lang/en/profitability.php lang/es/profitability.php tests/Feature/Profitability/PlanningAuthorizationMatrixTest.php tests/Feature/Profitability/AuthorizationMatrixTest.php; do "$PHP_BIN" -l "$f" || exit 1; done && "$PHP_BIN" vendor/bin/pint --test tests/Feature/Profitability lang/en/profitability.php lang/es/profitability.php && "$PHP_BIN" vendor/bin/phpunit tests/Unit/Profitability && "$PHP_BIN" -r '$en = require "lang/en/profitability.php"; $es = require "lang/es/profitability.php"; exit(isset($en["occupancy"]["person"]["open_aria"], $es["occupancy"]["person"]["open_aria"]) ? 0 : 1);' && test "$(grep -c "'profitability.people.allocations" tests/Feature/Profitability/PlanningAuthorizationMatrixTest.php)" -ge 2 && grep -q 'assertCount(23, $names)' tests/Feature/Profitability/PlanningAuthorizationMatrixTest.php && grep -q 'PersonAllocationsController' tests/Feature/Profitability/AuthorizationMatrixTest.php && test "$(grep -c '^test(' e2e/profitability-people.spec.ts)" -ge 5 && grep -q "from the Occupancy tab" e2e/profitability-people.spec.ts && npx eslint e2e/profitability-people.spec.ts && npx prettier --check e2e/profitability-people.spec.ts && npx playwright test --list e2e/profitability-people.spec.ts && npx vitest run resources/js/profitability</automated>
    <fails_when>A changed PHP file has a syntax error or fails Pint, ProfitabilityLangTest (inside the unit run) finds a key in one language only or an empty value, occupancy.person is missing in either lang file, the matrix lacks the two route rows or still asserts 21 routes, PLANNING_CONTROLLERS lacks the new controller, the e2e spec holds fewer than 5 tests or lacks the Occupancy test or fails ESLint, Prettier or listing, or the frontend tests break. PlanningAuthorizationMatrixTest and Playwright run in CI (PENDING CI).</fails_when>
  </verify>
  <acceptance_criteria>
    - Both lang files carry the same occupancy.person keys with non-empty values; ProfitabilityLangTest passes locally.
    - PlanningAuthorizationMatrixTest has PLANNERS rows for both new routes, asserts 23 routes, covers PersonAllocationsController, and checks that the PM's person answer names PA and folds PB into other_months; AuthorizationMatrixTest::PLANNING_CONTROLLERS lists PersonAllocationsController.
    - e2e/profitability-people.spec.ts has 5 tests; the new one blocks 999 h, saves 12 h through PUT 204 and sees 12 h in the Occupancy row.
    - The SUMMARY states the expected Profitability PASS count 164 (41 classes x 4).
  </acceptance_criteria>
  <done>Copy, matrix and browser proof in place; local gates green; CI-only suites marked PENDING CI.</done>
</task>

</tasks>

<threat_model>
## Trust Boundaries

| Boundary | Description |
|----------|-------------|
| browser -> web route (session + CSRF) | The panel's GET/PUT body, `memberId` and `from` are untrusted |
| project manager scope -> other projects | A PM may read every person's totals (D-09) but may edit and name only what AccessScope grants |
| concurrent saves -> project_allocations | Project card and person panel can write the same person's month at once |

## STRIDE Threat Register

| Threat ID | Category | Component | Severity | Disposition | Mitigation Plan |
|-----------|----------|-----------|----------|-------------|-----------------|
| T-ftv-01 | Elevation of privilege | PersonAllocationsController::update | high | mitigate | Every project id in the raw body is loaded inside the route organization and checked with canEditAllocations before validation; any miss is a plain 404 and nothing is written (feature tests for PM on unmanaged and foreign projects; matrix PLANNERS row) |
| T-ftv-02 | Information disclosure | PersonAllocationsController::show | high | mitigate | Projects failing canViewProject are summed into other_months without id or name (DC-1); matrix test scans every PM answer for PB's name and id and checks the bare 10 h total |
| T-ftv-03 | Information disclosure | Member lookup | medium | mitigate | Out-of-scope caller, placeholder, foreign and unknown member all raise the same ModelNotFoundException(Member, [memberId]) before the body is read; tests send invalid bodies and expect 404 not 422 |
| T-ftv-04 | Tampering | AllocationService::saveForMember | medium | mitigate | Same advisory lock key allocation:{memberId} as save(), taken first in the transaction; query-log test proves lock before read; month total computed under the lock |
| T-ftv-05 | Tampering | Past months | medium | mitigate | Changed cells before the Madrid current month rejected with 422 on cells.{i}.month; UI renders past months as text |
| T-ftv-06 | Information disclosure | GET payload | high | mitigate | Hours only; recursive money-key scan in PersonAllocationsTest and in PlanningAuthorizationMatrixTest's money test (the new GET is part of the scanned set) |
| T-ftv-07 | Denial of service | PUT body | low | mitigate | At most 600 cells and 200 removals, seconds bounded to one month; throttle 60/min write and 120/min read |
| T-ftv-08 | Spoofing | Web routes | medium | mitigate | web group with auth:web, auth.session, verified and CSRF; check-organization-blocked on the PUT; never under api/ |
| T-ftv-SC | Tampering | npm/pip/cargo installs | high | accept | No package is installed by this plan; existing dependencies only |
</threat_model>

<verification>
- Task 1, 2 and 3 automated gates green locally (Pint, PHPStan, unit Profitability PHPUnit incl. ProfitabilityLangTest and ProfitabilityIsolationTest, route canary, vitest, ESLint, Prettier, vue-tsc, playwright --list).
- CI (orchestrator): PersonAllocationsTest, PlanningAuthorizationMatrixTest, AuthorizationMatrixTest and the full Profitability feature suite green, Profitability PASS lines 164 (41 classes x 4); Playwright e2e/profitability-people.spec.ts 5 tests green.
- No file outside app/Profitability, resources/js/profitability, tests/Feature/Profitability, lang/en|es/profitability.php and e2e/profitability-people.spec.ts in the diff.
</verification>

<success_criteria>
- An owner opens Profitability > Occupancy, clicks a person, changes that person's hours on several projects in one panel and saves once; the Occupancy table refreshes.
- A project manager sees the same panel but can change only the projects they manage; other viewable projects are read-only and unmanaged ones appear only as "Other projects".
- Over-allocation, past months, removal and all-or-nothing behave exactly as on the project card, enforced by the server.
</success_criteria>

<output>
Create `.planning/quick/261203-ftv-per-person-allocation-editor-in-occupanc/261203-ftv-SUMMARY.md` when done. It must contain a table mapping each Task 1 behavior bullet to the test_ method name(s) in tests/Feature/Profitability/PersonAllocationsTest.php that prove it (no bullet unmapped), and the expected CI Profitability PASS count 164 (41 classes x 4).
</output>
