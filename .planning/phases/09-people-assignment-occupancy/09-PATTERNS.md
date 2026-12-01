# Phase 9: People Assignment & Occupancy - Pattern Map

**Mapped:** 2026-12-01
**Files analyzed:** 62 (new/modified, grouped by family) + 2 core seams
**Analogs found:** 60 / 62 (all analog paths verified git-tracked: `git ls-files` lists 140 tracked files under the Phase 8 module, frontend, tests and `Dashboard.vue`; none is a `.gsd` mirror)

Paths are relative to repo root `C:\Users\JuanHerrero\Documents\projects\solidtime`. Primary analog for everything is the Phase 8 module `app/Profitability` / `resources/js/profitability` (read this session). Backend naming: **Allocation** (Phase 8 owns `AssignmentController`, `AssignmentRequest`, `AssignmentsTest`, `routes/assignments.php`); UI copy and frontend file names keep "Assignments" (09-UI-SPEC).

## File Classification

| New / Modified File | Role | Data Flow | Closest Analog | Match |
|---|---|---|---|---|
| `app/Profitability/database/migrations/2026_12_02_000001_create_profitability_planning_tables.php` (6 tables) | migration | CRUD | `app/Profitability/database/migrations/2026_11_27_000003_create_profitability_people_tables.php` | exact |
| `app/Profitability/Models/{HolidayCalendar,CalendarHoliday,MemberHolidayCalendar,MemberDayOff,MemberAbsenceOverride,ProjectAllocation}.php` | model | CRUD | `app/Profitability/Models/MemberWorkWeek.php` | exact |
| `app/Profitability/Enums/AbsenceOverrideKind.php` | enum | n/a | `app/Profitability/Enums/ContractSchedule.php` | exact |
| `app/Profitability/Absence/AbsenceResolver.php` | utility (pure) | transform | `app/Profitability/Reporting/AvailableHoursCalculator.php` | exact |
| `app/Profitability/Absence/AbsenceLoader.php` | service | batch (set-based SQL) | `app/Profitability/Reporting/ChargeabilityService.php` (work-week loading, lines 66-78) | role-match |
| `app/Profitability/Allocation/AllocationRules.php` | utility (pure) | transform | `app/Profitability/Periods/PlanDistributor.php` + `AvailableHoursCalculator.php` | role-match |
| `app/Profitability/Allocation/AllocationService.php` | service | CRUD + locked transaction | `app/Profitability/Http/Controllers/PlanController.php` (lines 85-136) + `app/Microsoft365/Auth/MicrosoftIdentityResolver.php:79` (advisory lock) | role-match |
| `app/Profitability/Allocation/PlannedHoursResolver.php` | service | transform/CRUD read | `app/Profitability/Periods/PeriodMaterializer.php` + `PlanDistributor.php` | role-match |
| `app/Profitability/Reporting/AvailabilityService.php`, `LoggedHoursQuery.php`, `OccupancyService.php` | service | batch (SQL aggregation) | `app/Profitability/Reporting/ChargeabilityService.php`, `ChargeabilityQuery.php` | exact |
| `app/Profitability/Reporting/AvailableHoursCalculator.php` (edit: `$absentDates`) | utility | transform | itself (lines 29, 55) | exact |
| `app/Profitability/Reporting/ChargeabilityService.php` (edit: stop subtracting absence-project time) | service | batch | itself (line 105) | exact |
| `app/Profitability/Http/Controllers/HolidayCalendarsController.php` | controller | CRUD | `PeopleSettingsController.php` | exact |
| `app/Profitability/Http/Controllers/DaysOffController.php` (self + admin modes) | controller | CRUD | `PeopleSettingsController::storeWorkWeek/destroyWorkWeek` | exact |
| `app/Profitability/Http/Controllers/AbsenceOverridesController.php` | controller | CRUD | `PeopleSettingsController` | exact |
| `app/Profitability/Http/Controllers/ProjectAllocationsController.php` | controller | request-response + CRUD | `PlanController.php` (write) + `ProjectSummaryController.php` (read) | exact |
| `app/Profitability/Http/Controllers/OccupancyViewController.php` | controller | request-response | `app/Profitability/Http/Controllers/PeopleViewController.php` | exact |
| `app/Profitability/Http/Controllers/MyAssignmentsController.php` | controller | request-response | `ProjectSummaryController.php` (own-scope read) | role-match |
| `app/Profitability/Http/Requests/{Calendar,Holiday,DayOff,Override,Allocation}Request.php` | request | request-response | `PlanRequest.php`, `WorkWeekRequest.php` | exact |
| `app/Profitability/Http/Middleware/ShareWorkPlanningInertiaData.php` | middleware | request-response | `ShareProfitabilityInertiaData.php` | exact |
| `app/Profitability/routes/planning-{calendars,days-off,allocations,occupancy}.php` | route | request-response | `routes/settings.php` | exact |
| `app/Profitability/Access/AccessScope.php` (edit: `views()`, `canViewOccupancy`, `canEditAllocations`) | service/DTO | request-response | itself (`views()` lines 127-140) | exact |
| `app/Profitability/ProfitabilityServiceProvider.php` (edit: push 2nd middleware) | provider | event-driven | itself | exact |
| `lang/{en,es}/profitability.php` (edit: groups `assignments`, `occupancy`, `my_assignments`, `days_off`, `admin.calendars`) | config | n/a | same files | exact |
| `resources/js/profitability/ProjectAssignmentsCard.vue`, `assignmentsApi.ts`, `assignmentsMath.ts` | component/utility | request-response + grid edit | `PlanGrid.vue`, `planGridMath.ts`, `summaryApi.ts`, `ProjectSummaryCard.vue` | exact |
| `resources/js/profitability/OccupancyView.vue`, `occupancyApi.ts` | component | request-response | `PeopleView.vue`, `peopleApi.ts` | exact |
| `resources/js/profitability/AllocationMeter.vue` | component | transform | `BudgetMeter.vue` | exact |
| `resources/js/profitability/HolidayCalendarsCard.vue`, `HolidayCalendarDialog.vue`, `calendarsApi.ts` | component | CRUD | `AbsenceProjectsCard.vue`, `PersonSettingsDialog.vue`, `settingsApi.ts` | role-match |
| `resources/js/profitability/DaysOffDialog.vue`, `daysOffApi.ts` | component | CRUD | `PersonSettingsDialog.vue` (dated-row add + list) | exact |
| `resources/js/profitability/MyAssignmentsCard.vue`, `myAssignmentsApi.ts` | component | request-response | `ProjectSummaryCard.vue` + `resources/js/Components/Dashboard/LastSevenDaysCard.vue` | role-match |
| `resources/js/profitability/PeopleSettingsCard.vue`, `SettingsView.vue`, `labels.ts`, `AbsenceProjectsCard.vue`, `PersonSettingsDialog.vue` (edits) | component | n/a | themselves | exact |
| `resources/js/Pages/Dashboard.vue` (core seam) | page | n/a | Phase 8 seam in `resources/js/Pages/ProjectShow.vue` (ledger row at `docs/m365/TOUCHED-CORE-FILES.md:457`) | exact |
| `resources/js/Pages/ProjectShow.vue` (core seam: mount assignments card under summary card) | page | n/a | same Phase 8 seam | exact |
| `tests/Unit/Profitability/{AbsenceResolver,AllocationRules}Test.php` | test | n/a | `tests/Unit/Profitability/AvailableHoursCalculatorTest.php` | exact |
| `tests/Feature/Profitability/*` (allocations, occupancy, calendars, days off, my assignments, lock order) | test | request-response | `tests/Feature/Profitability/PlanEditingTest.php`, `AuthorizationMatrixTest.php`, `SharedPropTest.php` | exact |
| `tests/Feature/Profitability/ChargeabilityTest.php`, `tests/Unit/Profitability/AccessScopeTest.php`, `SharedPropTest.php`, `PageAccessTest.php`, `AbsenceProjectsCard.test.ts` (rewrites) | test | n/a | themselves | exact |
| `resources/js/profitability/*.test.ts` (new components) | test | n/a | `PlanGrid.test.ts`, `planGridMath.test.ts`, `summaryApi.test.ts` | exact |
| `docs/m365/TOUCHED-CORE-FILES.md` (new Phase 9 section) | docs | n/a | Phase 8 section | exact |

## Pattern Assignments

### Migration `..._create_profitability_planning_tables.php` (migration, CRUD)

**Analog:** `app/Profitability/database/migrations/2026_11_27_000003_create_profitability_people_tables.php` (lines 9-97). Copy: anonymous `return new class extends Migration`, `declare(strict_types=1)`, class docblock saying cascade lives in the DB because core bulk-deletes without Eloquent events, `uuid('id')->primary()`, `organization_id` FK + `member_id` FK both `->cascadeOnDelete()->cascadeOnUpdate()`, `timestamps()`, composite `unique([...])`, `dropIfExists` in reverse order in `down()`.

```php
Schema::create('member_work_weeks', function (Blueprint $table): void {
    $table->uuid('id')->primary();
    $table->uuid('organization_id');
    $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete()->cascadeOnUpdate();
    $table->uuid('member_id');
    $table->foreign('member_id')->references('id')->on('members')->cascadeOnDelete()->cascadeOnUpdate();
    $table->date('effective_from');
    $table->integer('weekly_seconds');
    $table->timestamps();
    $table->unique(['member_id', 'effective_from']);
});
```

Apply to: `holiday_calendars` (unique `[organization_id, name]`), `calendar_holidays` (FK to calendar, unique `[calendar_id, date]`), `member_holiday_calendars` (member_id unique; calendar FK cascade, so deleting a calendar leaves "No calendar" per UI-SPEC 3d), `member_days_off` (`date starts_on`, `date ends_on`), `member_absence_overrides` (`kind` string, `starts_on`, `ends_on`, nullable `note`), `project_allocations` (`project_id` FK cascade, `member_id`, `date month`, `integer planned_seconds`, unique `[project_id, member_id, month]`). Migrations load without a provider edit: `loadMigrationsFrom(__DIR__.'/database/migrations')`.

---

### Models (6 new) (model, CRUD)

**Analog:** `app/Profitability/Models/MemberWorkWeek.php` (lines 1-70). Copy: `use App\Models\Concerns\HasUuids;`, `@property` for every column, docblock "organization_id is set by code from the route organization, never from request input" and "Deliberately not audited and not in Filament", explicit `$table`, `$fillable` (excluding `organization_id`; code uses `forceFill`), `$casts` with `'immutable_date'` for dates and `'integer'` for seconds, `BelongsTo` relations typed `@return BelongsTo<Member, $this>`.

```php
protected $casts = [
    'effective_from' => 'immutable_date',
    'weekly_seconds' => 'integer',
];
```

Enum `AbsenceOverrideKind` (`works`, `day_off`): copy shape of `app/Profitability/Enums/ContractSchedule.php`; validate with `Rule::enum(...)`.

---

### `Absence/AbsenceResolver.php` and edit of `AvailableHoursCalculator.php` (pure, transform)

**Analog:** `app/Profitability/Reporting/AvailableHoursCalculator.php`. `final class`, static, no DB, no clock, plain-calendar-day walk, weekend skip. Add the fourth optional param `array $absentDates = []` (set keyed `Y-m-d`) and skip at the existing weekend line; update the docblock lines 16-17 (holidays no longer arrive as "Festivo" time).

Current signature and walk (lines 29, 50-58):
```php
public static function availableSeconds(array $workWeeks, CarbonImmutable $from, CarbonImmutable $to): ?int
...
for ($day = CarbonImmutable::createFromFormat('!Y-m-d', $from->format('Y-m-d'), 'UTC'); $day !== null && $day->format('Y-m-d') <= $toDate; $day = $day->addDay()) {
    $date = $day->format('Y-m-d');
    while ($index + 1 < $count && $rows[$index + 1]['date'] <= $date) { $index++; }
    if ($index < 0 || $day->isWeekend()) { continue; }   // add: || isset($absentDates[$date])
    $total += $rows[$index]['weekly_seconds'] / 5;
}
return (int) round($total);
```

`AbsenceResolver::absentDates(...)` copies the same `createFromFormat('!Y-m-d', ..., 'UTC')` loop and implements D-11: `absent = weekday AND (extraDayOff OR (NOT works AND (holiday OR dayOff)))`. Header docblock lists rules in evaluation order with D-ids (style of `AvailableHoursCalculator` docblock). Test: copy `tests/Unit/Profitability/AvailableHoursCalculatorTest.php` structure, table-driven over every override combination, weekend holiday, Fri-Mon inclusive range.

---

### `Absence/AbsenceLoader.php`, `Reporting/AvailabilityService.php`, `LoggedHoursQuery.php`, `OccupancyService.php` (service, batch)

**Analog:** `ChargeabilityService.php` (lines 66-84: load all work weeks of the organization once, grouped by `member_id`, then `Member::query()->whereBelongsTo($organization, 'organization')->with('user')`). Same shape for the four absence queries (calendar+holidays join, days off, overrides): one query each per request, grouped in memory, never per member per month.

```php
/** @var array<string, list<array{effective_from: CarbonImmutable, weekly_seconds: int, target_percent: int}>> $workWeeks */
$workWeeks = [];
MemberWorkWeek::query()
    ->where('organization_id', '=', $organization->getKey())
    ->orderBy('effective_from')
    ->get()
    ->each(function (MemberWorkWeek $week) use (&$workWeeks): void {
        $workWeeks[$week->member_id][] = [...];
    });
```

Sorting convention (also Pitfall 11): `usort($people, fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['member_id']] <=> [mb_strtolower($b['name']), $b['member_id']]);` (ChargeabilityService line 126). Placeholders: listed only when they have time (`$isPlaceholder && ! $hasTime` skip, lines 90-94); occupancy adds "or an allocation".

**ChargeabilityService edit (line 105):** replace
```php
$available = $gross === null ? null : max(0, $gross - $memberTime['absence_seconds']);
```
with `AvailableHoursCalculator::availableSeconds(..., $absentDates[$memberId] ?? [])` and report `absence_seconds = gross - available`. Keep `$memberTime['absence_seconds']` only for the `$hasTime` placeholder test (line 91). `ChargeabilityQuery.php` is unchanged: its `internal_seconds` already excludes absence projects (line 61, `not $isAbsence and "billable" = false`), which is exactly D-08. Update its docblock line 19-20 ("it lowers available hours") only. Rewrite `ChargeabilityTest::test_chargeability_is_billable_over_available_minus_absence` and `::test_team_totals` in place (keeps the CI class count).

**LoggedHoursQuery:** copy `ChargeabilityQuery::byMemberForRange` (lines 44-67): `TimeEntry::query()->toBase()`, `where('type', '=', TimeEntryType::Work->value)`, local-timezone window `CarbonImmutable::parse($date, $timezone)->startOfDay()->utc()`, `$duration = 'extract(epoch from (coalesce("end", CAST(? AS timestamp)) - "start"))'`, absence ids as one bound uuid-array literal (`'{'.implode(',', $ids).'}'` after `Str::isUuid` filter). Select seconds only (no cost joins, Pitfall 9). Month bucketing: `TimezoneService::getLocalDateTimeSqlExpression('start', $tz)` as in `ConsumptionQuery::secondsByMonth` (lines 53-80; column name must match `/^[a-z_]+$/i`).

---

### `Allocation/AllocationService.php` (service, locked transaction)

**Analogs:** (a) `PlanController.php` lines 85-136, scope first then body, then `DB::transaction` with lock, then validate, then write; (b) `app/Microsoft365/Auth/MicrosoftIdentityResolver.php:79`.

```php
// PlanController: lock inside a transaction, validate against locked state, collect messages, throw ValidationException
DB::transaction(function () use ($contract, $period, $planned, $today): void {
    ProjectContract::query()->whereKey($contract->getKey())->lockForUpdate()->first();
    ...
    if ($delta !== 0) {
        throw ValidationException::withMessages(['months' => [self::label('profitability.validation.plan_sum', [...])]]);
    }
```
```php
// MicrosoftIdentityResolver:79 (advisory lock precedent)
DB::select('select pg_advisory_xact_lock(hashtext(?))', ['microsoft:'.$tenantId.':'.$objectId]);
```

Copy for allocations: one transaction; per affected member in ascending id order `DB::select('select pg_advisory_xact_lock(hashtext(?))', ['allocation:'.$id])`; only afterwards read other-project sums and availability; collect ALL failing cells and throw one `ValidationException::withMessages` keyed `cells.{i}.planned_seconds` (D-16, RESEARCH Pattern 3); `planned_seconds = 0` deletes the row; `removed_member_ids` deletes rows with `month >= current_month`; past-month cells 422. Reuse the private `hours()`, `hoursNumber()` and `label()` helpers verbatim from `PlanController` lines 144-168 (floor the free-hours ceiling to the 1800 s step, Pitfall 5). Idempotent insert: `Model::query()->insertOrIgnore([... 'id' => Str::uuid()->toString(), 'organization_id' => ..., 'created_at' => $now, 'updated_at' => $now])` (Phase 8 PATTERNS "Idempotent insert"). Test the lock honestly: query-log order test (lock before sum read), sorted lock order, sequential second-PM rejection; state the single-connection residual gap in the plan.

---

### Controllers (family)

**Owner/Admin-only controllers** (`HolidayCalendarsController`, `AbsenceOverridesController`, admin mode of `DaysOffController`, person-calendar write). **Analog:** `PeopleSettingsController.php`. Copy the constructor, `authorizeFull`, `findMember`, `today()`, duplicate-date 422 with unique-violation catch, `noContent()` on delete, explicit array shapes (never models):

```php
public function __construct(
    private readonly ProfitabilityAccess $access,
    private readonly ConsumptionQuery $consumption,
) {}

private function authorizeFull(Request $request, Organization $organization): void
{
    $user = $request->user();
    assert($user instanceof User);
    if (! $this->access->forUser($organization, $user)->isFull()) {
        throw (new ModelNotFoundException)->setModel(Member::class);
    }
}
private function findMember(Organization $organization, string $memberId): Member
{
    /** @var Member $model */
    $model = Member::query()->whereBelongsTo($organization, 'organization')->whereKey($memberId)->firstOrFail();
    return $model;
}
```
Store pattern (lines 160-189): check existing, `try { (new X)->forceFill([... 'organization_id' => $organization->getKey() ...])->save(); } catch (UniqueConstraintViolationException) { throw $this->duplicateDate(); }`, `return new JsonResponse(['data' => ...], 201)`. Delete pattern (lines 191-205): look the row up filtered by `organization_id`, `member_id` and `whereKey($id)->firstOrFail()`. Responses sorted with the `usort` name+id convention.

**Self mode (`/me/...`, `MyAssignmentsController`):** no member id from the client. Resolve the caller's member with `app(PermissionStore::class)->getMember($organization, $user)` (404 when null or placeholder), as Phase 8 PATTERNS "AccessScope" prescribes. Filter every row by that member id.

**`ProjectAllocationsController`** (read + write). **Analog:** `PlanController::update` (lines 50-67) for scope-then-project-then-`canEditPlan` 404 chain, then `app(AllocationRequest::class)->...` after scope (no 422 oracle, line 85-86):

```php
$scope = $this->access->forUser($organization, $user);
if (! $scope->hasAnyAccess()) { throw (new ModelNotFoundException)->setModel(Project::class, [$project]); }
$model = Project::query()->whereBelongsTo($organization, 'organization')->whereKey($project)->firstOrFail();
if (! $scope->canEditPlan($model)) { throw (new ModelNotFoundException)->setModel(Project::class, [$project]); }
// Only now, inside the caller's scope, does the body count (no 422 oracle for outsiders)
$planned = app(PlanRequest::class)->plannedByMonth();
$today = now()->setTimezone($this->consumption->timezone())->toImmutable()->startOfDay();
```
Read side: `ProjectSummaryController::show` (line 79-81) computes `$localToday = $now->setTimezone($this->consumption->timezone())->startOfDay(); $this->materializer->ensureThrough($contract, $localToday);` before reading months; `PlannedHoursResolver` follows it, with read-only projection via `PeriodCalendar::next/months` and `PlanDistributor::evenSplit` for unmaterialized months. Always return `meta.current_month` and `meta.today` (Pattern 4).

**`OccupancyViewController`:** analog `PeopleViewController.php` (scope gate then service). Gate = `canViewOccupancy()` (new) else 404. Hours only; assert no `amount|cost|margin|rate|cents` key (AuthorizationMatrixTest recursive forbidden-key helper).

---

### Form Requests

**Analogs:** `app/Profitability/Http/Requests/PlanRequest.php` (month-keyed accessor `plannedByMonth()`), `WorkWeekRequest.php` (`effectiveFrom()`), `AssignmentRequest.php`. Copy: extend `FormRequest`, `authorize(): bool { return true; }` (the controller's `AccessScope` check authorizes), typed `rules()` with `@return array<string, array<int, ...>>`, `date_format:Y-m-d`, `integer|min:0`, `Rule::enum(...)`, public const limits, typed accessors over `validated()`; organization id never from the body. Allocation request: `cells.*.member_id` uuid, `cells.*.month` date_format Y-m-d first-of-month, `cells.*.planned_seconds` integer min 0 multiple of 1800, `removed_member_ids.*` uuid distinct.

---

### Routes `planning-*.php` (route, request-response)

**Analog:** `app/Profitability/routes/settings.php` (lines 13-47, quoted above in RESEARCH Pattern 1). Copy exactly the group wrapper and per-route middleware:

```php
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])
    ->prefix('profitability/organizations/{organization}/settings')
    ->group(function (): void {
        Route::get('/people', [PeopleSettingsController::class, 'index'])
            ->whereUuid('organization')
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.settings.people');
        Route::post('/people/{memberId}/work-weeks', [PeopleSettingsController::class, 'storeWorkWeek'])
            ->whereUuid(['organization', 'memberId'])
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.settings.people.work_weeks.store');
```
Rules: param literally `{organization}`; never `{member}` (core binds it), use `{memberId}`, `{calendar}`, `{holiday}`, `{override}`, `{dayOff}` each with `whereUuid`; self routes under `/me`; do NOT reuse `routes/assignments.php`. Files auto-load (`glob(...); sort(...)` in the provider), no provider edit. Header comment per file stating who may call and the 404-not-403 rule, as in `settings.php` lines 9-12.

---

### `Http/Middleware/ShareWorkPlanningInertiaData.php` (middleware, request-response)

**Analog:** `ShareProfitabilityInertiaData.php` (lines 39-94, 144-166). Copy: constructor-injected access class, `Inertia::share('workPlanning', function () use ($request): array {...})` lazy closure, `Auth::guard('web')->user()` + `Organization::query()->whereKey($user->current_team_id)->first()`, `['enabled' => false]` guard clauses, `resolve()`/`translate()` helpers walking `trans('profitability', [], 'en')`, Octane docblock. Differences: gate = non-placeholder member of the org (not `hasAnyAccess()`); share only the `my_assignments` and `days_off` label groups, and only on `routeIs('dashboard')` or `routeIs('profitability')`; `urls` from `url('profitability/organizations/'.$organization->getKey().'/me/...')`. Register next to the existing push in `ProfitabilityServiceProvider::boot()`: `$router->pushMiddlewareToGroup('web', ShareWorkPlanningInertiaData::class);` Do not edit core `ShareInertiaData.php` (`ProfitabilityIsolationTest` fails on any `App\Profitability` reference outside the module). In `ShareProfitabilityInertiaData::labels()` extend the drop list (lines 134-139):
```php
if (! $scope->hasAnyMoney()) { unset($english['money']); }
if (! $scope->isFull()) { unset($english['admin']); }
// add: unset my_assignments/days_off (ride workPlanning), and assignments/occupancy unless scope may view occupancy/allocations
```

---

### `AccessScope.php` edit

Current `views()` (lines 127-140): `full` returns before AM/PM branches. New: add `'occupancy'` for full and for any `managedProjectIds !== []` (also when the user is AM and PM, whose branch currently returns early); add `canViewOccupancy(): bool` (`full || managedProjectIds !== []`) and `canEditAllocations(Project $p)` delegating to `canEditPlan`. Update the decision-table docblock and `tests/Unit/Profitability/AccessScopeTest.php`, `SharedPropTest`, `PageAccessTest`.

---

### Frontend: assignments grid (`ProjectAssignmentsCard.vue`, `assignmentsApi.ts`, `assignmentsMath.ts`)

**Analogs:** `PlanGrid.vue` (edit-grid with half-hour inputs, sum state, server error), `planGridMath.ts` (pure math, mirror as `assignmentsMath.ts`), `summaryApi.ts` (defensive parsers + query hook), `ProjectSummaryCard.vue` (404 renders nothing).

Imports to copy (PlanGrid.vue lines 2-25):
```ts
import { computed, ref, watch } from 'vue';
import dayjs from 'dayjs';
import { CircleCheck, OctagonAlert, TriangleAlert } from '@lucide/vue';
import Button from '@/packages/ui/src/Buttons/Button.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import { NumberField, NumberFieldContent, NumberFieldInput } from '@/packages/ui/src/number-field';
import { useNotificationsStore } from '@/utils/notification';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { formatHours, formatHoursNumber, formatMonth } from './format';
import { t, useProfitabilityProps } from './labels';
```
Label access (lines 43-49): `const profitability = useProfitabilityProps(); const labels = computed(() => profitability.value.labels ?? null); function label(path, params?) { return t(labels.value, path, params); }`. Hours: `formatHours(Math.abs(seconds), numberFormat.value)` with `numberFormat` from `useOrganizationQuery(getCurrentOrganizationId() ?? '')` (lines 51-56). Typed-hours state: `planned = ref<(number | null)[]>([])`, filled once per opening via `watch([show, period], ..., { immediate: true })` guarded by `initialized` so refetch never overwrites edits (lines 79-99); `hoursFromSeconds`/`secondsFromHours` from `contractsApi`. Over/under tone classes (lines 118-124): `text-red-700 dark:text-red-400` over, `text-text-secondary` neutral. "Past" check uses a server-sent month, NOT `dayjs()` (PlanGrid line 103 `todayMonth = dayjs().format('YYYY-MM')` is the pattern NOT to copy; Phase 9 takes `meta.current_month`).

API module (`summaryApi.ts` lines 1-10, 68-90): global `axios` with the comment "fork routes are web-group routes...", `isRecord`/`isString`/`isNumber` parsers, `useQuery` with `keepPreviousData`, query key `['profitability', orgId, ...]`. Keep money keys absent, never fabricate (here there are none).

Tests: copy `PlanGrid.test.ts`, `planGridMath.test.ts` (pure), `summaryApi.test.ts` (parsers).

### Frontend: Occupancy tab (`OccupancyView.vue`, `occupancyApi.ts`, `AllocationMeter.vue`)

**Analogs:** `PeopleView.vue` / `peopleApi.ts` (CSS-grid `role="table"`, `StatCard` KPI strip, `useTableSortState`, toolbar teleport via `useViewToolbarTarget()`), `BudgetMeter.vue` (meter + tick; copy for `AllocationMeter` with `role="meter"` and `aria-valuetext`). File is discovered by name: `viewKeyFromPath` maps `OccupancyView.vue` to `occupancy` (labels.ts lines 138-141); only `labels.ts` changes:

```ts
export type ProfitabilityView = 'projects' | 'clients' | 'people' | 'occupancy' | 'settings';
export const VIEW_ORDER: readonly ProfitabilityView[] = ['projects','clients','people','occupancy','settings'];
```
Query-param state with `readQueryParam('from')` / `replaceQueryParam('from', ...)` (labels.ts lines 110-124). Do not edit `ProfitabilityPage.vue`.

### Frontend: calendars, days-off dialog (`HolidayCalendarsCard.vue`, `HolidayCalendarDialog.vue`, `DaysOffDialog.vue`, `calendarsApi.ts`, `daysOffApi.ts`)

**Analogs:** `AbsenceProjectsCard.vue` (settings card with load/error/empty states), `PersonSettingsDialog.vue` + `PersonSettingsDialog.test.ts` (DialogModal with add-row above a dated history list, per-add toast and `FieldError`), `settingsApi.ts` (mutation hooks + `validationErrors`). Edit `SettingsView.vue` (lines 2-4, 14-18): import `HolidayCalendarsCard` and place between `PeopleSettingsCard` and `ManagersSettingsCard`. `PeopleSettingsCard.vue` gets the "Holiday calendar" select column and `CalendarOff` button.

### Frontend: Dashboard card (`MyAssignmentsCard.vue`, `myAssignmentsApi.ts`) and core seams

**Analogs:** `ProjectSummaryCard.vue` (renders nothing on 404, reads URL from shared prop) and `resources/js/Components/Dashboard/LastSevenDaysCard.vue` / `DashboardCard.vue` (wrapper markup, `LoadingSpinner h-40`). Read its URL and labels from `usePage().props.workPlanning`, not `profitability` (UI-D23); add a sibling `useWorkPlanningProps()` in `labels.ts` modelled on `useProfitabilityProps()` (lines 40-47).

Core seam in `Pages/Dashboard.vue` (file read this session, lines 37-47): add one import (alongside lines 2-9) and one container between the card grid (ends line 44) and `ThisWeekOverview` (line 45):
```vue
<MainContainer class="pt-3 sm:pt-5 pb-4 sm:pb-6 border-b border-default-background-separator">
    <MyAssignmentsCard />
</MainContainer>
```
Ledger it (`docs/m365/TOUCHED-CORE-FILES.md`, row format at line 457: file | what changed | plan id | "Take upstream's file, then re-add the import and the element ..."). Same for the `ProjectShow.vue` mount (`<ProjectAssignmentsCard :project-id="projectId" />` in its own `MainContainer` with `pt-6`, directly under the `ProjectSummaryCard` element).

---

### Tests

- **Pure unit** (`AbsenceResolverTest`, `AllocationRulesTest`): analog `tests/Unit/Profitability/AvailableHoursCalculatorTest.php`; extends `Tests\TestCase`, `#[CoversClass]`, `#[DataProvider]`, no DB.
- **Feature** (all new `tests/Feature/Profitability/*Test.php`): analog `PlanEditingTest.php`: `extends TestCaseWithDatabase`, one `#[CoversClass]` per controller/request plus `#[UsesClass]` for each collaborator (lines 45-61), `Carbon::setTestNow('2026-11-18 10:00:00')` in `setUp` and reset in `tearDown` (lines 69-80), rows via `Model::query()->create([...])`, `Project::factory()->forOrganization($organization)->forClient($client)->billable()->create()`, users via `$this->createUserWithRole(Role::Employee)`. Sort expected arrays (uuid order, Pitfall 11).
- **Boundary:** entry at 22:30 UTC on 30 Nov (Madrid already 1 Dec) for logged-hours month bucketing; `setTestNow` around month end for the past-month 422.
- **CI gate arithmetic:** each new Profitability class adds 4 PASS lines (4 jobs). Current 27 classes x 4 = 108; plan must state `4 x (27 + N)`.
- **Vitest:** `PlanGrid.test.ts` style: `mount`, label fixtures cast to the label type, co-located `*.test.ts`.

## Shared Patterns

### 404 instead of 403
**Source:** `PlanController.php` lines 55-67, `PeopleSettingsController::authorizeFull` lines 207-215. Throw `(new ModelNotFoundException)->setModel(Project::class, [$id])` for every out-of-scope, foreign or unknown id; scope first, body validation second.

### Web-group route stack, throttles, blocked-org
**Source:** `routes/settings.php` lines 13-23. Read `throttle:120,1,profitability-read:`; write `['check-organization-blocked', 'throttle:60,1,profitability-write:']`; `whereUuid` on every param.

### One fixed timezone
**Source:** `ConsumptionQuery::timezone()` (line 38; `config('profitability.timezone')`, `Europe/Madrid`). Today: `now()->toImmutable()->setTimezone($this->consumption->timezone())` (`PeopleSettingsController::today()` lines 231-234). Return `meta.current_month` and `meta.today`; client never decides "this month".

### Money redaction
**Source:** Phase 8 rule (keys absent, never null) + `AuthorizationMatrixTest` forbidden-key recursion. Phase 9 payloads contain no money at all; assert it in tests.

### organization_id from code
**Source:** `PeopleSettingsController::storeWorkWeek` lines 175-181 (`forceFill(['organization_id' => $organization->getKey(), ...])`). Never from request input, never in `$fillable`.

### Localization parity
**Source:** `lang/{en,es}/profitability.php` + `tests/Unit/Profitability/ProfitabilityLangTest.php`. Every new key in both files with `:name` placeholders (not `{name}`); the 09-UI-SPEC copy tables are the source of strings. Controller-side messages use the `label()`/`__()` helper from `PlanController` lines 160-168.

### Fork isolation + ledger
**Source:** `docs/m365/TOUCHED-CORE-FILES.md` Phase 8 section, `ProfitabilityIsolationTest`, `tests/Tools/m365-merge/ledger-check.sh`. Phase 9 ledger rows: `resources/js/Pages/Dashboard.vue`, `resources/js/Pages/ProjectShow.vue` (second element), plus new files in core dirs (`lang/en/profitability.php` etc. already exist, so only edits). Backticked paths must exist and contain no globs/braces/colons/whitespace. No `env()` in the module.

## No Analog Found

| File | Role | Data Flow | Reason |
|---|---|---|---|
| `Allocation/AllocationService.php` per-member advisory-lock section | service | concurrency control | Closest is `MicrosoftIdentityResolver.php:79` (advisory lock) and `PlanController` (row lock); no existing multi-key sorted lock. Use RESEARCH Pattern 3 skeleton |
| `AllocationMeter.vue` over/under compact meter with 8px and 4px tracks | component | transform | `BudgetMeter.vue` is the nearest base; extending to over-portion plus tick follows 09-UI-SPEC UI-D25 (no further analog) |

## Metadata

**Analog search scope:** `app/Profitability` (all subdirs), `resources/js/profitability`, `tests/Feature/Profitability`, `tests/Unit/Profitability`, `resources/js/Pages/Dashboard.vue`, `docs/m365/TOUCHED-CORE-FILES.md`
**Files read this session:** PlanController, PeopleSettingsController, AvailableHoursCalculator, ChargeabilityService, ChargeabilityQuery, MemberWorkWeek, AccessScope (lines 90-151), ShareProfitabilityInertiaData, people-tables migration, settings routes, PlanGrid (lines 1-140), summaryApi, labels.ts, SettingsView, Dashboard.vue, PlanEditingTest (lines 1-90) plus the four phase docs
**Not read in full (rely on names and Phase 8 PATTERNS):** PeopleView.vue, BudgetMeter.vue, PersonSettingsDialog.vue, AbsenceProjectsCard.vue, LastSevenDaysCard.vue, PlanRequest.php, WorkWeekRequest.php, AssignmentRequest.php. Executor must open these before copying
**Note:** 09-RESEARCH.md (lines 524-725) and 09-UI-SPEC.md (lines 505-681) were truncated in the read; the unread tails hold assumptions/open questions, validation architecture and remaining copy tables
**Pattern extraction date:** 2026-12-01
