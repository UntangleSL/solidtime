<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Profitability\Absence\AbsenceLoader;
use App\Profitability\Absence\AbsenceResolver;
use App\Profitability\Absence\OverAllocationNotice;
use App\Profitability\Access\AccessScope;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Allocation\AllocationTotalsQuery;
use App\Profitability\Enums\AbsenceOverrideKind;
use App\Profitability\Http\Controllers\AbsenceOverridesController;
use App\Profitability\Http\Controllers\DaysOffController;
use App\Profitability\Http\Requests\DayOffRequest;
use App\Profitability\Http\Requests\OverrideRequest;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\ClientAccountManager;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberAbsenceOverride;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\Models\ProjectManager;
use App\Profitability\ProfitabilityServiceProvider;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\AvailableHoursCalculator;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(AbsenceOverridesController::class)]
#[CoversClass(OverrideRequest::class)]
#[CoversClass(OverAllocationNotice::class)]
#[UsesClass(DaysOffController::class)]
#[UsesClass(DayOffRequest::class)]
#[UsesClass(AbsenceResolver::class)]
#[UsesClass(AbsenceLoader::class)]
#[UsesClass(AvailabilityService::class)]
#[UsesClass(AvailableHoursCalculator::class)]
#[UsesClass(AllocationTotalsQuery::class)]
#[UsesClass(MemberAbsenceOverride::class)]
#[UsesClass(HolidayCalendar::class)]
#[UsesClass(CalendarHoliday::class)]
#[UsesClass(MemberHolidayCalendar::class)]
#[UsesClass(MemberWorkWeek::class)]
#[UsesClass(ProjectAllocation::class)]
#[UsesClass(ProjectManager::class)]
#[UsesClass(ClientAccountManager::class)]
#[UsesClass(ProfitabilityAccess::class)]
#[UsesClass(AccessScope::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class AbsenceOverridesTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-10 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * createUserWithRole associates the current organization of a non-owner without saving it.
     */
    private function actAs(User $user): void
    {
        $user->save();
        $this->actingAs($user);
    }

    /**
     * An Admin and an employee (with a user) of the same organization.
     *
     * @return object{admin: User, organization: Organization, employeeUser: User, employee: Member}
     */
    private function adminAndEmployee(): object
    {
        $data = $this->createUserWithRole(Role::Admin);
        $data->user->save();
        $employeeUser = User::factory()->create();
        $employee = Member::factory()->forUser($employeeUser)->forOrganization($data->organization)->role(Role::Employee)->create();

        return (object) [
            'admin' => $data->user,
            'organization' => $data->organization,
            'employeeUser' => $employeeUser,
            'employee' => $employee,
        ];
    }

    /**
     * @param  array<string, string>  $query
     */
    private function getOverrides(Organization $organization, string $memberId, array $query = []): TestResponse
    {
        return $this->getJson(route('profitability.settings.people.overrides', [
            'organization' => $organization->getKey(),
            'memberId' => $memberId,
            ...$query,
        ], false));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postOverride(Organization $organization, string $memberId, array $body): TestResponse
    {
        return $this->postJson(route('profitability.settings.people.overrides.store', [
            'organization' => $organization->getKey(),
            'memberId' => $memberId,
        ], false), $body);
    }

    private function deleteOverride(Organization $organization, string $memberId, string $overrideId): TestResponse
    {
        return $this->deleteJson(route('profitability.settings.people.overrides.destroy', [
            'organization' => $organization->getKey(),
            'memberId' => $memberId,
            'override' => $overrideId,
        ], false));
    }

    private function getMine(Organization $organization): TestResponse
    {
        return $this->getJson(route('profitability.me.days_off', [
            'organization' => $organization->getKey(),
        ], false));
    }

    private function calendarWith(Member $member, string $date, string $name): HolidayCalendar
    {
        $calendar = new HolidayCalendar;
        $calendar->forceFill(['organization_id' => $member->organization_id, 'name' => 'Madrid']);
        $calendar->save();

        $holiday = new CalendarHoliday;
        $holiday->forceFill([
            'organization_id' => $member->organization_id,
            'calendar_id' => $calendar->getKey(),
            'date' => $date,
            'name' => $name,
        ]);
        $holiday->save();

        $link = new MemberHolidayCalendar;
        $link->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'calendar_id' => $calendar->getKey(),
        ]);
        $link->save();

        return $calendar;
    }

    private function workWeek(Member $member, string $effectiveFrom, int $weeklyHours): MemberWorkWeek
    {
        $week = new MemberWorkWeek;
        $week->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'effective_from' => $effectiveFrom,
            'weekly_seconds' => $weeklyHours * self::HOUR,
            'chargeability_target_percent' => 75,
        ]);
        $week->save();

        return $week;
    }

    private function override(Member $member, AbsenceOverrideKind $kind, string $startsOn, string $endsOn, ?string $note = null): MemberAbsenceOverride
    {
        $override = new MemberAbsenceOverride;
        $override->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'kind' => $kind,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'note' => $note,
        ]);
        $override->save();

        return $override;
    }

    private function allocate(Project $project, Member $member, string $month, int $plannedHours): ProjectAllocation
    {
        $allocation = new ProjectAllocation;
        $allocation->forceFill([
            'organization_id' => $project->organization_id,
            'project_id' => $project->getKey(),
            'member_id' => $member->getKey(),
            'month' => $month,
            'planned_seconds' => $plannedHours * self::HOUR,
        ]);
        $allocation->save();

        return $allocation;
    }

    public function test_works_override_makes_a_holiday_a_working_day(): void
    {
        // Arrange: April 2027 has 22 weekdays; Good Friday (2 April) is a holiday of the employee's calendar
        $fixture = $this->adminAndEmployee();
        $this->calendarWith($fixture->employee, '2027-04-02', 'Viernes Santo');
        $this->workWeek($fixture->employee, '2027-01-01', 40);
        $availability = app(AvailabilityService::class);
        $before = $availability->monthsFor($fixture->organization, [$fixture->employee->getKey()], ['2027-04-01']);
        $this->actAs($fixture->admin);

        // Act
        $store = $this->postOverride($fixture->organization, $fixture->employee->getKey(), [
            'kind' => 'works',
            'starts_on' => '2027-04-02',
            'ends_on' => '2027-04-02',
        ]);
        $after = $availability->monthsFor($fixture->organization, [$fixture->employee->getKey()], ['2027-04-01']);
        $this->actAs($fixture->employeeUser);
        $mine = $this->getMine($fixture->organization);

        // Assert
        $store->assertCreated();
        $store->assertExactJson([
            'data' => [
                'id' => (string) $store->json('data.id'),
                'kind' => 'works',
                'starts_on' => '2027-04-02',
                'ends_on' => '2027-04-02',
                'note' => null,
            ],
            'meta' => ['over_allocated' => []],
        ]);
        $this->assertSame(21 * 8 * self::HOUR, $before[$fixture->employee->getKey()]['2027-04-01']);
        $this->assertSame(22 * 8 * self::HOUR, $after[$fixture->employee->getKey()]['2027-04-01']);
        $mine->assertOk();
        $this->assertSame([['date' => '2027-04-02', 'name' => 'Viernes Santo', 'works' => true]], $mine->json('data.holidays'));
    }

    public function test_extra_day_off_appears_to_the_employee_as_admin_day_off_without_note(): void
    {
        // Arrange
        $fixture = $this->adminAndEmployee();
        $this->actAs($fixture->admin);

        // Act: Monday 10 to Friday 14 May
        $store = $this->postOverride($fixture->organization, $fixture->employee->getKey(), [
            'kind' => 'day_off',
            'starts_on' => '2027-05-10',
            'ends_on' => '2027-05-14',
            'note' => 'Local holidays abroad',
        ]);
        $this->actAs($fixture->employeeUser);
        $mine = $this->getMine($fixture->organization);

        // Assert
        $store->assertCreated();
        $this->assertSame('Local holidays abroad', $store->json('data.note'));
        $mine->assertOk();
        $this->assertSame([], $mine->json('data.days_off'));
        $this->assertSame([
            ['starts_on' => '2027-05-10', 'ends_on' => '2027-05-14', 'working_days' => 5],
        ], $mine->json('data.admin_days_off'));
    }

    public function test_same_kind_overlap_answers_422_and_different_kinds_may_overlap(): void
    {
        // Arrange
        $fixture = $this->adminAndEmployee();
        $this->override($fixture->employee, AbsenceOverrideKind::Works, '2027-04-05', '2027-04-09');
        $this->actAs($fixture->admin);

        // Act
        $sameKind = $this->postOverride($fixture->organization, $fixture->employee->getKey(), [
            'kind' => 'works',
            'starts_on' => '2027-04-08',
            'ends_on' => '2027-04-12',
        ]);
        $otherKind = $this->postOverride($fixture->organization, $fixture->employee->getKey(), [
            'kind' => 'day_off',
            'starts_on' => '2027-04-08',
            'ends_on' => '2027-04-12',
        ]);
        $list = $this->getOverrides($fixture->organization, $fixture->employee->getKey());

        // Assert
        $sameKind->assertUnprocessable();
        $sameKind->assertJsonValidationErrors(['starts_on' => 'These days are already marked.']);
        $otherKind->assertCreated();
        $list->assertOk();
        $this->assertSame(['works', 'day_off'], array_column((array) $list->json('data'), 'kind'));
        $this->assertSame(['2027-04-05', '2027-04-08'], array_column((array) $list->json('data'), 'starts_on'));
        $this->assertSame(['year' => 2027], $list->json('meta'));
        $this->assertSame(2, MemberAbsenceOverride::query()->where('member_id', '=', $fixture->employee->getKey())->count());
    }

    public function test_override_note_never_reaches_the_employee(): void
    {
        // Arrange
        $fixture = $this->adminAndEmployee();
        $this->override($fixture->employee, AbsenceOverrideKind::DayOff, '2027-06-07', '2027-06-11', 'Private stay in Lisbon');
        $this->override($fixture->employee, AbsenceOverrideKind::Works, '2027-06-14', '2027-06-14', 'Covering the release');
        $this->actAs($fixture->employeeUser);

        // Act
        $mine = $this->getMine($fixture->organization);

        // Assert
        $mine->assertOk();
        $this->assertStringNotContainsString('Private stay in Lisbon', (string) $mine->getContent());
        $this->assertStringNotContainsString('Covering the release', (string) $mine->getContent());
        $this->assertStringNotContainsString('"note"', (string) $mine->getContent());
        $this->assertSame([
            ['starts_on' => '2027-06-07', 'ends_on' => '2027-06-11', 'working_days' => 5],
        ], $mine->json('data.admin_days_off'));
    }

    public function test_store_reports_over_allocated_months_and_keeps_allocations(): void
    {
        // Arrange: 40 h a week gives 176 h in April 2027 (22 weekdays); 160 h are assigned
        $fixture = $this->adminAndEmployee();
        $this->workWeek($fixture->employee, '2027-01-01', 40);
        $project = Project::factory()->forOrganization($fixture->organization)->create();
        $allocation = $this->allocate($project, $fixture->employee, '2027-04-01', 160);
        $this->actAs($fixture->admin);

        // Act: a week of extra days off leaves 136 h available
        $store = $this->postOverride($fixture->organization, $fixture->employee->getKey(), [
            'kind' => 'day_off',
            'starts_on' => '2027-04-12',
            'ends_on' => '2027-04-16',
        ]);

        // Assert
        $store->assertCreated();
        $this->assertSame([
            ['month' => '2027-04-01', 'assigned_seconds' => 160 * self::HOUR, 'available_seconds' => 136 * self::HOUR],
        ], $store->json('meta.over_allocated'));
        $fresh = $allocation->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame(160 * self::HOUR, $fresh->planned_seconds);
        $this->assertSame(1, ProjectAllocation::query()->where('member_id', '=', $fixture->employee->getKey())->count());
    }

    public function test_weekend_only_override_answers_422(): void
    {
        // Arrange
        $fixture = $this->adminAndEmployee();
        $this->actAs($fixture->admin);

        // Act: Saturday 10 and Sunday 11 April
        $response = $this->postOverride($fixture->organization, $fixture->employee->getKey(), [
            'kind' => 'day_off',
            'starts_on' => '2027-04-10',
            'ends_on' => '2027-04-11',
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['starts_on' => 'These dates have no working days to mark.']);
        $this->assertSame(0, MemberAbsenceOverride::query()->count());
    }

    public function test_admin_removes_an_override(): void
    {
        // Arrange
        $fixture = $this->adminAndEmployee();
        $override = $this->override($fixture->employee, AbsenceOverrideKind::DayOff, '2027-04-05', '2027-04-09', 'Abroad');
        $kept = $this->override($fixture->employee, AbsenceOverrideKind::Works, '2027-04-05', '2027-04-09');
        $this->actAs($fixture->admin);

        // Act
        $response = $this->deleteOverride($fixture->organization, $fixture->employee->getKey(), $override->getKey());

        // Assert
        $response->assertNoContent();
        $this->assertNull($override->fresh());
        $this->assertNotNull($kept->fresh());
    }

    /**
     * The override routes (name, method) crossed with every caller who is not Owner or Admin of the
     * organization: profitability assignments, plain employee, core Manager, placeholder and the owner of
     * another organization.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function nonAdminCalls(): array
    {
        $routes = [
            'index' => ['profitability.settings.people.overrides', 'GET'],
            'store' => ['profitability.settings.people.overrides.store', 'POST'],
            'destroy' => ['profitability.settings.people.overrides.destroy', 'DELETE'],
        ];
        $cases = [];
        foreach (['project_manager', 'account_manager', 'employee', 'core_manager', 'placeholder', 'foreign_owner'] as $scope) {
            foreach ($routes as $key => [$name, $method]) {
                $cases[$scope.' '.$key] = [$scope, $name, $method];
            }
        }

        return $cases;
    }

    /**
     * The caller of a scope and the organization whose override routes it calls.
     *
     * @return array{0: User, 1: Organization}
     */
    private function nonAdminActor(string $scope): array
    {
        if ($scope === 'foreign_owner') {
            $target = $this->createUserWithRole(Role::Owner);
            $outsider = $this->createUserWithRole(Role::Owner);

            return [$outsider->user, $target->organization];
        }

        $role = match ($scope) {
            'core_manager' => Role::Manager,
            'placeholder' => Role::Placeholder,
            default => Role::Employee,
        };
        $data = $this->createUserWithRole($role);
        if ($scope === 'project_manager') {
            $project = Project::factory()->forOrganization($data->organization)->billable()->create();
            $assignment = new ProjectManager(['project_id' => $project->getKey(), 'member_id' => $data->member->getKey()]);
            $assignment->organization_id = $data->organization->getKey();
            $assignment->save();
        }
        if ($scope === 'account_manager') {
            $client = Client::factory()->forOrganization($data->organization)->create();
            $assignment = new ClientAccountManager(['client_id' => $client->getKey(), 'member_id' => $data->member->getKey()]);
            $assignment->organization_id = $data->organization->getKey();
            $assignment->save();
        }

        return [$data->user, $data->organization];
    }

    #[DataProvider('nonAdminCalls')]
    public function test_non_admin_scopes_get_404(string $scope, string $name, string $method): void
    {
        // Arrange
        [$user, $organization] = $this->nonAdminActor($scope);
        $employee = Member::factory()->forOrganization($organization)->role(Role::Employee)->create();
        $override = $this->override($employee, AbsenceOverrideKind::DayOff, '2027-04-05', '2027-04-09', 'Abroad');
        $this->actAs($user);
        $parameters = ['organization' => $organization->getKey(), 'memberId' => $employee->getKey()];
        if ($method === 'DELETE') {
            $parameters['override'] = $override->getKey();
        }
        $body = $method === 'POST' ? ['kind' => 'works', 'starts_on' => '2027-05-10', 'ends_on' => '2027-05-14'] : [];

        // Act
        $response = $this->json($method, route($name, $parameters, false), $body);
        $invalid = $method === 'POST' ? $this->json($method, route($name, $parameters, false), ['kind' => 'holiday']) : null;

        // Assert: a plain 404, also for an invalid body (no 422 oracle), and nothing changed
        $response->assertNotFound();
        $this->assertStringNotContainsString('Abroad', (string) $response->getContent());
        if ($invalid !== null) {
            $invalid->assertNotFound();
            $this->assertArrayNotHasKey('errors', (array) $invalid->json());
        }
        $this->assertSame(1, MemberAbsenceOverride::query()->count());
        $this->assertNotNull($override->fresh());
    }

    public function test_foreign_member_or_override_id_gets_404(): void
    {
        // Arrange
        $fixture = $this->adminAndEmployee();
        $colleague = Member::factory()->forOrganization($fixture->organization)->role(Role::Employee)->create();
        $colleagues = $this->override($colleague, AbsenceOverrideKind::Works, '2027-04-05', '2027-04-09');
        $other = $this->createUserWithRole(Role::Owner);
        $foreign = $this->override($other->member, AbsenceOverrideKind::DayOff, '2027-04-05', '2027-04-09', 'Abroad');
        $unknown = '00000000-0000-4000-8000-000000000000';
        $body = ['kind' => 'works', 'starts_on' => '2027-05-10', 'ends_on' => '2027-05-14'];
        $this->actAs($fixture->admin);

        // Act
        $responses = [
            'list of a foreign member' => $this->getOverrides($fixture->organization, $other->member->getKey()),
            'list of an unknown member' => $this->getOverrides($fixture->organization, $unknown),
            'store for a foreign member' => $this->postOverride($fixture->organization, $other->member->getKey(), $body),
            'delete a foreign override under its member' => $this->deleteOverride($fixture->organization, $other->member->getKey(), $foreign->getKey()),
            'delete a foreign override under an own member' => $this->deleteOverride($fixture->organization, $fixture->employee->getKey(), $foreign->getKey()),
            'delete a colleague override under another member' => $this->deleteOverride($fixture->organization, $fixture->employee->getKey(), $colleagues->getKey()),
            'delete an unknown override' => $this->deleteOverride($fixture->organization, $fixture->employee->getKey(), $unknown),
            'list in another organization' => $this->getOverrides($other->organization, $other->member->getKey()),
        ];

        // Assert
        foreach ($responses as $label => $response) {
            $this->assertSame(404, $response->status(), $label);
        }
        $this->assertNotNull($colleagues->fresh());
        $this->assertNotNull($foreign->fresh());
        $this->assertSame(2, MemberAbsenceOverride::query()->count());
    }
}
