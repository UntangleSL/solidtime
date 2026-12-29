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
use App\Profitability\Access\AccessScope;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Allocation\AllocationRules;
use App\Profitability\Allocation\AllocationService;
use App\Profitability\Allocation\AllocationTotalsQuery;
use App\Profitability\Allocation\PlannedHoursResolver;
use App\Profitability\Enums\ContractSchedule;
use App\Profitability\Http\Controllers\ProjectAllocationsController;
use App\Profitability\Http\Requests\AllocationRequest;
use App\Profitability\Models\ClientAccountManager;
use App\Profitability\Models\ContractPeriod;
use App\Profitability\Models\ContractPeriodMonth;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\Models\ProjectContract;
use App\Profitability\Models\ProjectManager;
use App\Profitability\Periods\PeriodBounds;
use App\Profitability\Periods\PeriodCalendar;
use App\Profitability\Periods\PeriodMaterializer;
use App\Profitability\Periods\PlanDistributor;
use App\Profitability\ProfitabilityServiceProvider;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\AvailableHoursCalculator;
use App\Profitability\Reporting\ConsumptionQuery;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

/**
 * The "Team assignments" API of a project (PEOP-01, PEOP-02, D-01, D-02, D-03, D-14, D-15): a project
 * manager, Owner or Admin reads six months of the project's allocations with every candidate's free hours
 * and the project's plan, and saves changed cells; everyone else gets a plain 404 before the body counts.
 *
 * Today is 2027-03-10 in Europe/Madrid. March 2027 has 23 weekdays, so a 40 h week gives 184 h.
 */
#[CoversClass(ProjectAllocationsController::class)]
#[CoversClass(AllocationRequest::class)]
#[CoversClass(AllocationService::class)]
#[UsesClass(AllocationRules::class)]
#[UsesClass(AllocationTotalsQuery::class)]
#[UsesClass(PlannedHoursResolver::class)]
#[UsesClass(AvailabilityService::class)]
#[UsesClass(AvailableHoursCalculator::class)]
#[UsesClass(AbsenceLoader::class)]
#[UsesClass(AbsenceResolver::class)]
#[UsesClass(ProfitabilityAccess::class)]
#[UsesClass(AccessScope::class)]
#[UsesClass(ConsumptionQuery::class)]
#[UsesClass(MemberWorkWeek::class)]
#[UsesClass(ProjectAllocation::class)]
#[UsesClass(ProjectManager::class)]
#[UsesClass(ClientAccountManager::class)]
#[UsesClass(ProjectContract::class)]
#[UsesClass(ContractPeriod::class)]
#[UsesClass(ContractPeriodMonth::class)]
#[UsesClass(ContractSchedule::class)]
#[UsesClass(PeriodBounds::class)]
#[UsesClass(PeriodCalendar::class)]
#[UsesClass(PeriodMaterializer::class)]
#[UsesClass(PlanDistributor::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class ProjectAllocationsTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    /** 23 weekdays x 8 h */
    private const int MARCH_40H = 662400;

    /** 40 hours sold per month */
    private const int MONTHLY_PLAN = 144000;

    private const array WINDOW = ['2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01', '2027-07-01', '2027-08-01'];

    protected function setUp(): void
    {
        parent::setUp();
        // 2027-03-10 11:00 in Europe/Madrid
        Carbon::setTestNow('2027-03-10 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(Organization $organization, string $name = 'Ana Employee'): Member
    {
        $user = User::factory()->create(['name' => $name]);

        return Member::factory()->forUser($user)->forOrganization($organization)->role(Role::Employee)->create();
    }

    private function workWeek(Member $member, string $effectiveFrom = '2026-01-01', int $weeklyHours = 40): void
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
    }

    /**
     * No minimum hours from a date on (O-01).
     */
    private function noMinimum(Member $member, string $effectiveFrom = '2026-01-01'): void
    {
        $week = new MemberWorkWeek;
        $week->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'effective_from' => $effectiveFrom,
            'weekly_seconds' => 0,
            'chargeability_target_percent' => null,
            'no_minimum' => true,
        ]);
        $week->save();
    }

    private function placeholder(Organization $organization, string $name = 'Former Person'): Member
    {
        $user = User::factory()->placeholder()->create(['name' => $name]);

        return Member::factory()->forUser($user)->forOrganization($organization)->role(Role::Placeholder)->create();
    }

    private function allocation(Project $project, Member $member, string $month, int $hours): ProjectAllocation
    {
        $row = new ProjectAllocation;
        $row->forceFill([
            'organization_id' => $project->organization_id,
            'project_id' => $project->getKey(),
            'member_id' => $member->getKey(),
            'month' => $month,
            'planned_seconds' => $hours * self::HOUR,
        ]);
        $row->save();

        return $row;
    }

    /**
     * Monthly contract terms of 40 h from March 2027, renewing without an end date.
     */
    private function monthlyContract(Project $project): ProjectContract
    {
        $contract = new ProjectContract;
        $contract->forceFill([
            'organization_id' => $project->organization_id,
            'project_id' => $project->getKey(),
            'service' => 'SEO retainer',
            'schedule' => 'monthly',
            'starts_on' => '2027-03-01',
            'ends_on' => null,
            'amount_cents' => 300000,
            'budget_seconds' => self::MONTHLY_PLAN,
        ]);
        $contract->save();

        return $contract;
    }

    private function seconds(Project $project, Member $member, string $month): ?int
    {
        /** @var ProjectAllocation|null $row */
        $row = ProjectAllocation::query()
            ->where('project_id', '=', $project->getKey())
            ->where('member_id', '=', $member->getKey())
            ->where('month', '=', $month)
            ->first();

        return $row?->planned_seconds;
    }

    private function assignAccountManager(Client $client, Member $member): void
    {
        $assignment = new ClientAccountManager(['client_id' => $client->getKey(), 'member_id' => $member->getKey()]);
        $assignment->organization_id = $client->organization_id;
        $assignment->save();
    }

    /**
     * Fails when any key at any depth of the JSON matches the pattern: money must be absent, not null.
     *
     * @param  array<array-key, mixed>  $json
     */
    private function assertNoKeyMatches(array $json, string $pattern, string $path = ''): void
    {
        foreach ($json as $key => $value) {
            $keyPath = $path === '' ? (string) $key : $path.'.'.$key;
            $this->assertDoesNotMatchRegularExpression($pattern, (string) $key, 'Forbidden key at '.$keyPath);
            if (is_array($value)) {
                $this->assertNoKeyMatches($value, $pattern, $keyPath);
            }
        }
    }

    private function assignProjectManager(Project $project, Member $member): void
    {
        $assignment = new ProjectManager(['project_id' => $project->getKey(), 'member_id' => $member->getKey()]);
        $assignment->organization_id = $project->organization_id;
        $assignment->save();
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
     * @param  array<string, mixed>  $query
     */
    private function getAllocations(Organization $organization, string $projectId, array $query = []): TestResponse
    {
        return $this->getJson(route('profitability.projects.allocations', [
            'organization' => $organization->getKey(),
            'project' => $projectId,
        ] + $query, false));
    }

    /**
     * @param  list<array{member_id: string, month: string, planned_seconds: int}>  $cells
     * @param  list<string>  $removed
     */
    private function putAllocations(Organization $organization, string $projectId, array $cells, array $removed = []): TestResponse
    {
        return $this->putJson(route('profitability.projects.allocations.update', [
            'organization' => $organization->getKey(),
            'project' => $projectId,
        ], false), ['cells' => $cells, 'removed_member_ids' => $removed]);
    }

    /**
     * @return array{member_id: string, month: string, planned_seconds: int}
     */
    private function cell(Member $member, string $month, int $hours): array
    {
        return ['member_id' => $member->getKey(), 'month' => $month, 'planned_seconds' => $hours * self::HOUR];
    }

    public function test_project_manager_saves_hours_for_a_member_and_reads_them_back(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->assignProjectManager($project, $data->member);
        $person = $this->employee($data->organization);
        $this->workWeek($person);
        $this->actAs($data->user);

        // Act
        $save = $this->putAllocations($data->organization, $project->getKey(), [$this->cell($person, '2027-03-01', 40)]);
        $read = $this->getAllocations($data->organization, $project->getKey());

        // Assert
        $save->assertNoContent();
        $this->assertDatabaseHas('project_allocations', [
            'organization_id' => $data->organization->getKey(),
            'project_id' => $project->getKey(),
            'member_id' => $person->getKey(),
            'month' => '2027-03-01',
            'planned_seconds' => 144000,
        ]);
        $read->assertOk();
        $read->assertJsonPath('data.can_edit', true);
        $read->assertJsonPath('data.people.0.member_id', $person->getKey());
        $read->assertJsonPath('data.people.0.name', 'Ana Employee');
        $read->assertJsonPath('data.people.0.is_placeholder', false);
        $read->assertJsonPath('data.people.0.months', ['2027-03-01' => 144000]);
        $read->assertJsonCount(1, 'data.people');

        $candidate = collect($read->json('data.candidates'))->firstWhere('member_id', $person->getKey());
        $this->assertIsArray($candidate);
        $this->assertSame(self::MARCH_40H, $candidate['months']['2027-03-01']['available_seconds']);
        // The project's own hours are not "elsewhere"
        $this->assertSame(0, $candidate['months']['2027-03-01']['assigned_elsewhere_seconds']);

        $read->assertJsonPath('meta.from', '2027-03');
        $read->assertJsonPath('meta.current_month', '2027-03-01');
        $read->assertJsonPath('meta.today', '2027-03-10');
        $read->assertJsonPath('meta.months', ['2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01', '2027-07-01', '2027-08-01']);
        // No contract terms: no plan to compare with
        $read->assertJsonPath('data.planned', [
            '2027-03-01' => null, '2027-04-01' => null, '2027-05-01' => null,
            '2027-06-01' => null, '2027-07-01' => null, '2027-08-01' => null,
        ]);
    }

    public function test_owner_and_admin_can_edit_any_project(): void
    {
        foreach ([Role::Owner, Role::Admin] as $role) {
            // Arrange: nobody manages the project
            $data = $this->createUserWithRole($role);
            $project = Project::factory()->forOrganization($data->organization)->create();
            $person = $this->employee($data->organization);
            $this->workWeek($person);
            $this->actAs($data->user);

            // Act
            $save = $this->putAllocations($data->organization, $project->getKey(), [$this->cell($person, '2027-04-01', 20)]);
            $read = $this->getAllocations($data->organization, $project->getKey());

            // Assert
            $save->assertNoContent();
            $read->assertOk();
            $read->assertJsonPath('data.can_edit', true);
            $read->assertJsonPath('data.people.0.months', ['2027-04-01' => 20 * self::HOUR]);
            $this->assertSame(20 * self::HOUR, $this->seconds($project, $person, '2027-04-01'), $role->value);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function outsideScopes(): array
    {
        return [
            'account manager of the client managing no project' => ['account_manager'],
            'core manager' => ['manager'],
            'employee' => ['employee'],
            'placeholder with a project manager row' => ['placeholder'],
            'owner of another organization' => ['foreign_owner'],
        ];
    }

    #[DataProvider('outsideScopes')]
    public function test_other_scopes_get_404(string $scope): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $organization = $data->organization;
        $client = Client::factory()->forOrganization($organization)->create();
        $project = Project::factory()->forOrganization($organization)->forClient($client)->billable()->create();
        $person = $this->employee($organization);
        $this->workWeek($person);
        $routeOrganization = $organization;

        if ($scope === 'foreign_owner') {
            $foreign = $this->createUserWithRole(Role::Owner);
            $user = $foreign->user;
            $routeOrganization = $foreign->organization;
        } else {
            $role = $scope === 'manager' ? Role::Manager : Role::Employee;
            $user = User::factory()->create();
            $member = Member::factory()->forUser($user)->forOrganization($organization)->role($role)->create();
            if ($scope === 'account_manager') {
                $this->assignAccountManager($client, $member);
            }
            if ($scope === 'placeholder') {
                $this->assignProjectManager($project, $member);
                $member->role = Role::Placeholder->value;
                $member->save();
            }
        }
        $this->actAs($user);

        // Act
        $read = $this->getAllocations($routeOrganization, $project->getKey());
        $save = $this->putAllocations($routeOrganization, $project->getKey(), [$this->cell($person, '2027-03-01', 10)]);

        // Assert
        $read->assertNotFound();
        $this->assertNull($read->json('data'));
        $save->assertNotFound();
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    public function test_outsider_with_an_invalid_body_gets_404_not_422(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->actAs($data->user);

        // Act
        $response = $this->putJson(route('profitability.projects.allocations.update', [
            'organization' => $data->organization->getKey(),
            'project' => $project->getKey(),
        ], false), ['cells' => 'not a list', 'removed_member_ids' => ['not-a-uuid']]);

        // Assert
        $response->assertNotFound();
        $this->assertNull($response->json('errors'));
    }

    public function test_project_without_contract_can_be_assigned_and_has_no_plan(): void
    {
        // Arrange: a billable project without contract terms
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->billable()->create();
        $person = $this->employee($data->organization);
        $this->workWeek($person);
        $this->actAs($data->user);

        // Act
        $save = $this->putAllocations($data->organization, $project->getKey(), [$this->cell($person, '2027-03-01', 10)]);
        $read = $this->getAllocations($data->organization, $project->getKey());

        // Assert
        $save->assertNoContent();
        $read->assertOk();
        $read->assertJsonPath('data.planned', array_fill_keys(self::WINDOW, null));
        $this->assertSame(0, ProjectContract::query()->count());
    }

    public function test_planned_months_come_from_the_stored_plan_and_the_projection(): void
    {
        // Arrange: monthly 40 h from March; the read materializes March and April only
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->billable()->create();
        $contract = $this->monthlyContract($project);
        $this->actAs($data->user);

        // Act
        $read = $this->getAllocations($data->organization, $project->getKey());

        // Assert: six months planned, months three to six projected without being stored
        $read->assertOk();
        $read->assertJsonPath('data.planned', array_fill_keys(self::WINDOW, self::MONTHLY_PLAN));
        $stored = ContractPeriod::query()
            ->where('contract_id', '=', $contract->getKey())
            ->orderBy('starts_on')
            ->get()
            ->map(fn (ContractPeriod $period): string => $period->starts_on->format('Y-m-d'))
            ->all();
        $this->assertSame(['2027-03-01', '2027-04-01'], $stored);
    }

    public function test_plan_mismatch_never_blocks_saving(): void
    {
        // Arrange: 40 h planned in March
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->billable()->create();
        $this->monthlyContract($project);
        $person = $this->employee($data->organization);
        $this->workWeek($person);
        $this->actAs($data->user);

        // Act: 100 h assigned, far above the plan
        $save = $this->putAllocations($data->organization, $project->getKey(), [$this->cell($person, '2027-03-01', 100)]);
        $read = $this->getAllocations($data->organization, $project->getKey());

        // Assert
        $save->assertNoContent();
        $this->assertSame(100 * self::HOUR, $this->seconds($project, $person, '2027-03-01'));
        $read->assertJsonPath('data.planned.2027-03-01', self::MONTHLY_PLAN);
    }

    public function test_archived_project_can_be_assigned(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->archived()->create();
        $this->assignProjectManager($project, $data->member);
        $person = $this->employee($data->organization);
        $this->workWeek($person);
        $this->actAs($data->user);

        // Act
        $save = $this->putAllocations($data->organization, $project->getKey(), [$this->cell($person, '2027-03-01', 8)]);
        $read = $this->getAllocations($data->organization, $project->getKey());

        // Assert
        $save->assertNoContent();
        $read->assertOk();
        $read->assertJsonPath('data.people.0.months', ['2027-03-01' => 8 * self::HOUR]);
    }

    public function test_allocating_does_not_add_a_project_member(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->employee($data->organization);
        $this->workWeek($person);
        $this->actAs($data->user);

        // Act
        $save = $this->putAllocations($data->organization, $project->getKey(), [$this->cell($person, '2027-03-01', 16)]);

        // Assert
        $save->assertNoContent();
        $this->assertSame(16 * self::HOUR, $this->seconds($project, $person, '2027-03-01'));
        $this->assertDatabaseMissing('project_members', ['project_id' => $project->getKey()]);
        $this->assertDatabaseMissing('project_members', ['member_id' => $person->getKey()]);
    }

    public function test_candidates_exclude_placeholders_and_show_only_totals_elsewhere(): void
    {
        // Arrange: the person has 30 h and 20 h in March on two other projects
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $secret = Project::factory()->forOrganization($data->organization)->create(['name' => 'Secret Other Project']);
        $another = Project::factory()->forOrganization($data->organization)->create(['name' => 'Hidden Second Project']);
        $person = $this->employee($data->organization, 'Ana Employee');
        $this->workWeek($person);
        $placeholder = $this->placeholder($data->organization);
        $this->allocation($secret, $person, '2027-03-01', 30);
        $this->allocation($another, $person, '2027-03-01', 20);
        $this->allocation($secret, $person, '2027-05-01', 5);
        $this->actAs($data->user);

        // Act
        $read = $this->getAllocations($data->organization, $project->getKey());

        // Assert
        $read->assertOk();
        $candidateIds = collect($read->json('data.candidates'))->pluck('member_id')->sort()->values()->all();
        $expected = [$data->ownerMember->getKey(), $person->getKey()];
        sort($expected);
        $this->assertSame($expected, $candidateIds);
        $this->assertNotContains($placeholder->getKey(), $candidateIds);

        $candidate = collect($read->json('data.candidates'))->firstWhere('member_id', $person->getKey());
        $this->assertIsArray($candidate);
        $this->assertSame(self::WINDOW, array_keys($candidate['months']));
        $this->assertSame(50 * self::HOUR, $candidate['months']['2027-03-01']['assigned_elsewhere_seconds']);
        $this->assertSame(0, $candidate['months']['2027-04-01']['assigned_elsewhere_seconds']);
        $this->assertSame(5 * self::HOUR, $candidate['months']['2027-05-01']['assigned_elsewhere_seconds']);
        $this->assertSame(['available_seconds', 'no_minimum', 'assigned_elsewhere_seconds'], array_keys($candidate['months']['2027-03-01']));
        // The owner has no working week: no availability to show
        $owner = collect($read->json('data.candidates'))->firstWhere('member_id', $data->ownerMember->getKey());
        $this->assertIsArray($owner);
        $this->assertNull($owner['months']['2027-03-01']['available_seconds']);
        $this->assertFalse($owner['months']['2027-03-01']['no_minimum']);
        // Nothing names the other projects
        $read->assertJsonPath('data.people', []);
        $content = (string) $read->getContent();
        foreach ([$secret->getKey(), $another->getKey(), 'Secret Other Project', 'Hidden Second Project'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $content);
        }
    }

    public function test_people_include_a_person_allocated_only_outside_the_window(): void
    {
        // Arrange: one person only in December, a placeholder in March
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->employee($data->organization, 'Zoe Later');
        $placeholder = $this->placeholder($data->organization, 'Abel Former');
        $this->allocation($project, $person, '2027-12-01', 12);
        $this->allocation($project, $placeholder, '2027-03-01', 6);
        $this->actAs($data->user);

        // Act
        $read = $this->getAllocations($data->organization, $project->getKey());

        // Assert: sorted by name; the outside-window person has no window months
        $read->assertOk();
        $read->assertJsonCount(2, 'data.people');
        $read->assertJsonPath('data.people.0.member_id', $placeholder->getKey());
        $read->assertJsonPath('data.people.0.is_placeholder', true);
        $read->assertJsonPath('data.people.0.months', ['2027-03-01' => 6 * self::HOUR]);
        $read->assertJsonPath('data.people.1.member_id', $person->getKey());
        $read->assertJsonPath('data.people.1.is_placeholder', false);
        $read->assertJsonPath('data.people.1.months', []);
        $this->assertStringContainsString('"months":{}', (string) $read->getContent());
    }

    public function test_member_of_another_organization_answers_422(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $foreign = $this->createUserWithRole(Role::Owner);
        $outsider = $this->employee($foreign->organization);
        $this->workWeek($outsider);
        $this->actAs($data->user);

        // Act
        $response = $this->putAllocations($data->organization, $project->getKey(), [$this->cell($outsider, '2027-03-01', 10)]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['cells.0.member_id']);
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    public function test_zero_hours_delete_the_row(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->employee($data->organization);
        $this->workWeek($person);
        $this->allocation($project, $person, '2027-03-01', 10);
        $this->actAs($data->user);

        // Act: clear March, and send 0 for a month that has no row
        $response = $this->putAllocations($data->organization, $project->getKey(), [
            $this->cell($person, '2027-03-01', 0),
            $this->cell($person, '2027-04-01', 0),
        ]);

        // Assert
        $response->assertNoContent();
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    public function test_from_parameter_falls_back_to_the_current_month(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->actAs($data->user);

        // Act / Assert: missing, malformed and out-of-range values read the current Madrid month
        foreach ([[], ['from' => 'garbage'], ['from' => '1999-12'], ['from' => '2101-01'], ['from' => '2027-13'], ['from' => '2027-5']] as $query) {
            $read = $this->getAllocations($data->organization, $project->getKey(), $query);
            $read->assertOk();
            $read->assertJsonPath('meta.from', '2027-03');
            $read->assertJsonPath('meta.months', self::WINDOW);
        }

        $may = $this->getAllocations($data->organization, $project->getKey(), ['from' => '2027-05']);
        $may->assertOk();
        $may->assertJsonPath('meta.from', '2027-05');
        $may->assertJsonPath('meta.months', ['2027-05-01', '2027-06-01', '2027-07-01', '2027-08-01', '2027-09-01', '2027-10-01']);
        $may->assertJsonPath('meta.current_month', '2027-03-01');
        $may->assertJsonPath('meta.today', '2027-03-10');
    }

    public function test_payload_has_no_money_key(): void
    {
        // Arrange: contract terms with an amount, people and candidates
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->billable()->create();
        $this->monthlyContract($project);
        $person = $this->employee($data->organization);
        $this->workWeek($person);
        $this->allocation($project, $person, '2027-03-01', 40);
        $this->actAs($data->user);

        // Act
        $read = $this->getAllocations($data->organization, $project->getKey());

        // Assert
        $read->assertOk();
        $json = $read->json();
        $this->assertIsArray($json);
        $this->assertNoKeyMatches($json, '/(amount|cost|margin|revenue|cents)/i');
    }

    public function test_project_manager_plans_hours_without_a_ceiling_for_a_person_without_minimum(): void
    {
        // Arrange: a freelancer without minimum hours, somebody whose rule changes on Monday 15 March, a
        // person nobody set a working week for and one with an ordinary week of 0 h
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->assignProjectManager($project, $data->member);
        $other = Project::factory()->forOrganization($data->organization)->create();
        $freelancer = $this->employee($data->organization, 'Fran Freelancer');
        $this->noMinimum($freelancer);
        $this->allocation($other, $freelancer, '2027-03-01', 300);
        $mixed = $this->employee($data->organization, 'Mia Mixed');
        $this->workWeek($mixed);
        $this->noMinimum($mixed, '2027-03-15');
        $unset = $this->employee($data->organization, 'Uma Unset');
        $zeroWeek = $this->employee($data->organization, 'Zoe Zero');
        $this->workWeek($zeroWeek, '2026-01-01', 0);
        $this->actAs($data->user);

        // Act
        $save = $this->putAllocations($data->organization, $project->getKey(), [
            $this->cell($freelancer, '2027-03-01', 60),
            $this->cell($mixed, '2027-03-01', 200),
        ]);
        $refusedUnset = $this->putAllocations($data->organization, $project->getKey(), [$this->cell($unset, '2027-03-01', 60)]);
        $refusedZero = $this->putAllocations($data->organization, $project->getKey(), [$this->cell($zeroWeek, '2027-03-01', 60)]);
        $read = $this->getAllocations($data->organization, $project->getKey());

        // Assert
        $save->assertNoContent();
        $this->assertSame(60 * self::HOUR, $this->seconds($project, $freelancer, '2027-03-01'));
        $this->assertSame(200 * self::HOUR, $this->seconds($project, $mixed, '2027-03-01'));
        $refusedUnset->assertStatus(422);
        $refusedZero->assertStatus(422);
        $this->assertNull($this->seconds($project, $unset, '2027-03-01'));
        $this->assertNull($this->seconds($project, $zeroWeek, '2027-03-01'));
        $marchOf = static fn (Member $member): mixed => collect($read->json('data.candidates'))->firstWhere('member_id', $member->getKey())['months']['2027-03-01'] ?? null;
        $this->assertSame(['available_seconds' => null, 'no_minimum' => true, 'assigned_elsewhere_seconds' => 300 * self::HOUR], $marchOf($freelancer));
        $this->assertSame(['available_seconds' => 80 * self::HOUR, 'no_minimum' => true, 'assigned_elsewhere_seconds' => 0], $marchOf($mixed));
        $this->assertSame(['available_seconds' => null, 'no_minimum' => false, 'assigned_elsewhere_seconds' => 0], $marchOf($unset));
        $this->assertSame(['available_seconds' => 0, 'no_minimum' => false, 'assigned_elsewhere_seconds' => 0], $marchOf($zeroWeek));
    }

    public function test_the_ceiling_stays_in_the_months_before_the_change(): void
    {
        // Arrange: no minimum from April on
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->employee($data->organization);
        $this->workWeek($person);
        $this->noMinimum($person, '2027-04-01');
        $this->actAs($data->user);

        // Act
        $march = $this->putAllocations($data->organization, $project->getKey(), [$this->cell($person, '2027-03-01', 200)]);
        $april = $this->putAllocations($data->organization, $project->getKey(), [$this->cell($person, '2027-04-01', 200)]);

        // Assert
        $march->assertStatus(422);
        $march->assertJsonValidationErrors(['cells.0.planned_seconds']);
        $april->assertNoContent();
        $this->assertNull($this->seconds($project, $person, '2027-03-01'));
        $this->assertSame(200 * self::HOUR, $this->seconds($project, $person, '2027-04-01'));
    }

    public function test_former_member_without_minimum_cannot_be_given_hours(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $former = $this->placeholder($data->organization);
        $this->noMinimum($former);
        $this->actAs($data->user);

        // Act
        $response = $this->putAllocations($data->organization, $project->getKey(), [$this->cell($former, '2027-03-01', 1)]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['cells.0.planned_seconds']);
        $this->assertNull($this->seconds($project, $former, '2027-03-01'));
    }
}
