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
use App\Profitability\Http\Controllers\PersonAllocationsController;
use App\Profitability\Http\Requests\PersonAllocationRequest;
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
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

/**
 * One person's allocations panel in the Occupancy tab (owner request 2026-12-03; PEOP-01, PEOP-02,
 * PEOP-05, D-03, D-04, D-09, D-12, D-14, D-15, D-16): whoever may view Occupancy reads one person's hours
 * per project and month and saves changed cells of the projects they may edit in one locked,
 * all-or-nothing request; projects they cannot view are only a bare "other projects" total, and everyone
 * else gets a plain 404 before the body counts.
 *
 * Today is 2027-03-10 in Europe/Madrid. March 2027 has 23 weekdays, so a 40 h week gives 184 h; April has
 * 22 weekdays (176 h). PostgreSQL orders uuids, so no assertion relies on insertion order.
 */
#[CoversClass(PersonAllocationsController::class)]
#[CoversClass(PersonAllocationRequest::class)]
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
class PersonAllocationsTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    /** 23 weekdays x 8 h */
    private const int MARCH_40H = 662400;

    /** 22 weekdays x 8 h */
    private const int APRIL_40H = 633600;

    private const array WINDOW = ['2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01', '2027-07-01', '2027-08-01'];

    private const string PAST_NOTE = 'Past months are read-only.';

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

    private function employee(Organization $organization, string $name = 'Ana Employee', ?int $weeklyHours = 40): Member
    {
        $user = User::factory()->create(['name' => $name]);
        $member = Member::factory()->forUser($user)->forOrganization($organization)->role(Role::Employee)->create();
        if ($weeklyHours !== null) {
            $week = new MemberWorkWeek;
            $week->forceFill([
                'organization_id' => $organization->getKey(),
                'member_id' => $member->getKey(),
                'effective_from' => '2026-01-01',
                'weekly_seconds' => $weeklyHours * self::HOUR,
                'chargeability_target_percent' => 75,
            ]);
            $week->save();
        }

        return $member;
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

    private function assignProjectManager(Project $project, Member $member): void
    {
        $assignment = new ProjectManager(['project_id' => $project->getKey(), 'member_id' => $member->getKey()]);
        $assignment->organization_id = $project->organization_id;
        $assignment->save();
    }

    private function assignAccountManager(Client $client, Member $member): void
    {
        $assignment = new ClientAccountManager(['client_id' => $client->getKey(), 'member_id' => $member->getKey()]);
        $assignment->organization_id = $client->organization_id;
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
    private function getPerson(Organization $organization, string $memberId, array $query = []): TestResponse
    {
        return $this->getJson(route('profitability.people.allocations', [
            'organization' => $organization->getKey(),
            'memberId' => $memberId,
        ] + $query, false));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function putBody(Organization $organization, string $memberId, array $body): TestResponse
    {
        return $this->putJson(route('profitability.people.allocations.update', [
            'organization' => $organization->getKey(),
            'memberId' => $memberId,
        ], false), $body);
    }

    /**
     * @param  list<array{project_id: string, month: string, planned_seconds: int}>  $cells
     * @param  list<string>  $removed
     */
    private function putPerson(Organization $organization, Member $member, array $cells, array $removed = []): TestResponse
    {
        return $this->putBody($organization, $member->getKey(), ['cells' => $cells, 'removed_project_ids' => $removed]);
    }

    /**
     * @return array{project_id: string, month: string, planned_seconds: int}
     */
    private function cell(Project $project, string $month, int|float $hours): array
    {
        return ['project_id' => $project->getKey(), 'month' => $month, 'planned_seconds' => (int) round($hours * self::HOUR)];
    }

    /**
     * @return list<string>
     */
    private function errorsOf(TestResponse $response, string $key): array
    {
        $errors = $response->json('errors');
        $this->assertIsArray($errors);
        $this->assertArrayHasKey($key, $errors);
        $this->assertIsArray($errors[$key]);

        return array_values(array_map(static fn (mixed $message): string => (string) $message, $errors[$key]));
    }

    /**
     * @return list<string>
     */
    private function idsOf(mixed $projects): array
    {
        $this->assertIsArray($projects);

        return array_values(array_map(static fn (array $project): string => (string) $project['project_id'], $projects));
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

    public function test_owner_reads_every_project_row_month_totals_and_assignable_projects(): void
    {
        // Arrange: hours on Alpha (March) and Beta (April, with a client); Delta and Zeta active without
        // hours; Aardvark Old archived without hours (sorted first by name, but listed after the active ones)
        $data = $this->createUserWithRole(Role::Owner);
        $organization = $data->organization;
        $client = Client::factory()->forOrganization($organization)->create(['name' => 'Client Beta']);
        $alpha = Project::factory()->forOrganization($organization)->create(['name' => 'alpha']);
        $beta = Project::factory()->forOrganization($organization)->forClient($client)->create(['name' => 'Beta']);
        $zeta = Project::factory()->forOrganization($organization)->create(['name' => 'Zeta']);
        $delta = Project::factory()->forOrganization($organization)->create(['name' => 'Delta']);
        $archived = Project::factory()->forOrganization($organization)->archived()->create(['name' => 'Aardvark Old']);
        $person = $this->employee($organization);
        $this->allocation($alpha, $person, '2027-03-01', 20);
        $this->allocation($beta, $person, '2027-04-01', 10);
        $this->actAs($data->user);

        // Act
        $read = $this->getPerson($organization, $person->getKey());

        // Assert
        $read->assertOk();
        $read->assertJsonPath('data.member_id', $person->getKey());
        $read->assertJsonPath('data.name', 'Ana Employee');
        $this->assertSame([$alpha->getKey(), $beta->getKey()], $this->idsOf($read->json('data.projects')));
        $read->assertJsonPath('data.projects.0.name', 'alpha');
        $read->assertJsonPath('data.projects.0.color', $alpha->color);
        $read->assertJsonPath('data.projects.0.client_name', null);
        $read->assertJsonPath('data.projects.0.is_archived', false);
        $read->assertJsonPath('data.projects.0.can_edit', true);
        $read->assertJsonPath('data.projects.0.months', ['2027-03-01' => 20 * self::HOUR]);
        $read->assertJsonPath('data.projects.1.client_name', 'Client Beta');
        $read->assertJsonPath('data.projects.1.can_edit', true);
        $read->assertJsonPath('data.projects.1.months', ['2027-04-01' => 10 * self::HOUR]);

        $this->assertSame(self::WINDOW, array_keys((array) $read->json('data.months')));
        $read->assertJsonPath('data.months.2027-03-01', ['available_seconds' => self::MARCH_40H, 'no_minimum' => false, 'assigned_seconds' => 20 * self::HOUR]);
        $read->assertJsonPath('data.months.2027-04-01', ['available_seconds' => self::APRIL_40H, 'no_minimum' => false, 'assigned_seconds' => 10 * self::HOUR]);
        $read->assertJsonPath('data.months.2027-05-01.assigned_seconds', 0);

        $read->assertJsonPath('data.other_months', []);
        $this->assertStringContainsString('"other_months":{}', (string) $read->getContent());

        // Active projects first by name, then archived ones (D-15)
        $this->assertSame([$delta->getKey(), $zeta->getKey(), $archived->getKey()], $this->idsOf($read->json('data.assignable_projects')));
        $read->assertJsonPath('data.assignable_projects.0.is_archived', false);
        $read->assertJsonPath('data.assignable_projects.2.is_archived', true);
        $read->assertJsonPath('data.assignable_projects.2.name', 'Aardvark Old');
        $this->assertSame(['project_id', 'name', 'color', 'client_name', 'is_archived'], array_keys((array) $read->json('data.assignable_projects.0')));

        $read->assertJsonPath('meta.from', '2027-03');
        $read->assertJsonPath('meta.months', self::WINDOW);
        $read->assertJsonPath('meta.current_month', '2027-03-01');
        $read->assertJsonPath('meta.today', '2027-03-10');
    }

    public function test_owner_saves_a_cell_on_an_archived_project_and_reads_it_back_as_an_editable_row(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $archived = Project::factory()->forOrganization($data->organization)->archived()->create(['name' => 'Old Retainer']);
        $person = $this->employee($data->organization);
        $this->actAs($data->user);

        // Act
        $save = $this->putPerson($data->organization, $person, [$this->cell($archived, '2027-04-01', 10)]);
        $read = $this->getPerson($data->organization, $person->getKey());

        // Assert
        $save->assertNoContent();
        $this->assertSame(10 * self::HOUR, $this->seconds($archived, $person, '2027-04-01'));
        $read->assertOk();
        $this->assertSame([$archived->getKey()], $this->idsOf($read->json('data.projects')));
        $read->assertJsonPath('data.projects.0.is_archived', true);
        $read->assertJsonPath('data.projects.0.can_edit', true);
        $read->assertJsonPath('data.projects.0.months', ['2027-04-01' => 10 * self::HOUR]);
        $this->assertNotContains($archived->getKey(), $this->idsOf($read->json('data.assignable_projects')));
    }

    public function test_project_manager_sees_unmanaged_projects_only_as_other_projects(): void
    {
        // Arrange: the PM manages PA and PD; the person has hours on PA and on the unmanaged Quokka Rebrand
        $data = $this->createUserWithRole(Role::Employee);
        $organization = $data->organization;
        $projectA = Project::factory()->forOrganization($organization)->create(['name' => 'PA']);
        $projectB = Project::factory()->forOrganization($organization)->create(['name' => 'Quokka Rebrand']);
        $projectD = Project::factory()->forOrganization($organization)->create(['name' => 'PD']);
        Project::factory()->forOrganization($organization)->create(['name' => 'Unmanaged Empty']);
        $this->assignProjectManager($projectA, $data->member);
        $this->assignProjectManager($projectD, $data->member);
        $person = $this->employee($organization);
        $this->allocation($projectA, $person, '2027-03-01', 20);
        $this->allocation($projectB, $person, '2027-03-01', 10);
        $this->allocation($projectB, $person, '2027-04-01', 5);
        $this->actAs($data->user);

        // Act
        $read = $this->getPerson($organization, $person->getKey());

        // Assert
        $read->assertOk();
        $this->assertSame([$projectA->getKey()], $this->idsOf($read->json('data.projects')));
        $read->assertJsonPath('data.projects.0.can_edit', true);
        $read->assertJsonPath('data.other_months', ['2027-03-01' => 10 * self::HOUR, '2027-04-01' => 5 * self::HOUR]);
        // The bare person total still counts every project (D-09)
        $read->assertJsonPath('data.months.2027-03-01.assigned_seconds', 30 * self::HOUR);
        // Only managed projects that are not rows yet can be added
        $this->assertSame([$projectD->getKey()], $this->idsOf($read->json('data.assignable_projects')));
        $content = (string) $read->getContent();
        $this->assertStringNotContainsString('Quokka Rebrand', $content);
        $this->assertStringNotContainsString($projectB->getKey(), $content);
        $this->assertStringNotContainsString('Unmanaged Empty', $content);
    }

    public function test_project_manager_who_is_account_manager_sees_a_client_project_read_only(): void
    {
        // Arrange: PM of PA and account manager of client C, whose project PC the person works on
        $data = $this->createUserWithRole(Role::Employee);
        $organization = $data->organization;
        $client = Client::factory()->forOrganization($organization)->create(['name' => 'Client C']);
        $projectA = Project::factory()->forOrganization($organization)->create(['name' => 'PA']);
        $projectC = Project::factory()->forOrganization($organization)->forClient($client)->create(['name' => 'PC']);
        $this->assignProjectManager($projectA, $data->member);
        $this->assignAccountManager($client, $data->member);
        $person = $this->employee($organization);
        $this->allocation($projectA, $person, '2027-03-01', 20);
        $this->allocation($projectC, $person, '2027-03-01', 15);
        $this->actAs($data->user);

        // Act
        $read = $this->getPerson($organization, $person->getKey());

        // Assert
        $read->assertOk();
        $this->assertSame([$projectA->getKey(), $projectC->getKey()], $this->idsOf($read->json('data.projects')));
        $read->assertJsonPath('data.projects.0.can_edit', true);
        $read->assertJsonPath('data.projects.1.name', 'PC');
        $read->assertJsonPath('data.projects.1.client_name', 'Client C');
        $read->assertJsonPath('data.projects.1.can_edit', false);
        $read->assertJsonPath('data.other_months', []);
        $read->assertJsonPath('data.assignable_projects', []);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function outsideScopes(): array
    {
        return [
            'account manager managing no project' => ['account_manager'],
            'core manager' => ['manager'],
            'employee' => ['employee'],
        ];
    }

    #[DataProvider('outsideScopes')]
    public function test_other_scopes_get_404_even_with_an_invalid_body(string $scope): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $organization = $data->organization;
        $client = Client::factory()->forOrganization($organization)->create();
        $project = Project::factory()->forOrganization($organization)->forClient($client)->create();
        $person = $this->employee($organization);
        $user = User::factory()->create();
        $member = Member::factory()->forUser($user)->forOrganization($organization)
            ->role($scope === 'manager' ? Role::Manager : Role::Employee)->create();
        if ($scope === 'account_manager') {
            $this->assignAccountManager($client, $member);
        }
        $this->actAs($user);

        // Act
        $read = $this->getPerson($organization, $person->getKey());
        $invalid = $this->putBody($organization, $person->getKey(), ['cells' => 'not a list', 'removed_project_ids' => ['not-a-uuid']]);
        $valid = $this->putPerson($organization, $person, [$this->cell($project, '2027-03-01', 10)]);

        // Assert
        $read->assertNotFound();
        $this->assertNull($read->json('data'));
        $invalid->assertNotFound();
        $this->assertNull($invalid->json('errors'));
        $valid->assertNotFound();
        $this->assertSame(0, ProjectAllocation::query()->count());
        foreach ([$read, $invalid, $valid] as $response) {
            $this->assertStringNotContainsString('Ana Employee', (string) $response->getContent());
        }
    }

    public function test_placeholder_foreign_and_unknown_members_get_404_even_with_an_invalid_body(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $placeholder = $this->placeholder($data->organization, 'Former Person');
        $foreign = $this->createUserWithRole(Role::Owner);
        $outsider = $this->employee($foreign->organization, 'Olga Outsider');
        $this->actAs($data->user);

        foreach ([$placeholder->getKey(), $outsider->getKey(), (string) Str::uuid()] as $memberId) {
            // Act
            $read = $this->getPerson($data->organization, $memberId);
            $invalid = $this->putBody($data->organization, $memberId, ['cells' => 'not a list']);
            $valid = $this->putBody($data->organization, $memberId, ['cells' => [$this->cell($project, '2027-03-01', 1)]]);

            // Assert
            $read->assertNotFound();
            $invalid->assertNotFound();
            $this->assertNull($invalid->json('errors'));
            $valid->assertNotFound();
            foreach ([$read, $invalid, $valid] as $response) {
                $content = (string) $response->getContent();
                $this->assertStringNotContainsString('Former Person', $content);
                $this->assertStringNotContainsString('Olga Outsider', $content);
            }
        }
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    public function test_project_manager_put_naming_a_project_they_may_not_edit_is_404_before_validation(): void
    {
        // Arrange: PA managed; PB unmanaged; a project of another organization; an unknown uuid
        $data = $this->createUserWithRole(Role::Employee);
        $organization = $data->organization;
        $projectA = Project::factory()->forOrganization($organization)->create();
        $projectB = Project::factory()->forOrganization($organization)->create();
        $this->assignProjectManager($projectA, $data->member);
        $foreign = $this->createUserWithRole(Role::Owner);
        $foreignProject = Project::factory()->forOrganization($foreign->organization)->create();
        $person = $this->employee($organization);
        $this->actAs($data->user);

        foreach ([$projectB->getKey(), $foreignProject->getKey(), (string) Str::uuid()] as $projectId) {
            // Act: a valid PA cell next to the forbidden one, and an invalid body naming it
            $mixed = $this->putBody($organization, $person->getKey(), ['cells' => [
                $this->cell($projectA, '2027-03-01', 10),
                ['project_id' => $projectId, 'month' => '2027-03-01', 'planned_seconds' => 3600],
            ]]);
            $invalid = $this->putBody($organization, $person->getKey(), ['cells' => [
                ['project_id' => $projectId, 'month' => 'garbage', 'planned_seconds' => -5],
            ]]);
            $removal = $this->putBody($organization, $person->getKey(), ['cells' => [], 'removed_project_ids' => [$projectId]]);

            // Assert
            $mixed->assertNotFound();
            $invalid->assertNotFound();
            $this->assertNull($invalid->json('errors'));
            $removal->assertNotFound();
        }
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    public function test_project_manager_saves_a_cell_on_a_managed_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $projectA = Project::factory()->forOrganization($data->organization)->create();
        $this->assignProjectManager($projectA, $data->member);
        $person = $this->employee($data->organization);
        $this->actAs($data->user);

        // Act
        $save = $this->putPerson($data->organization, $person, [$this->cell($projectA, '2027-04-01', 20)]);

        // Assert
        $save->assertNoContent();
        $this->assertDatabaseHas('project_allocations', [
            'organization_id' => $data->organization->getKey(),
            'project_id' => $projectA->getKey(),
            'member_id' => $person->getKey(),
            'month' => '2027-04-01',
            'planned_seconds' => 20 * self::HOUR,
        ]);
    }

    public function test_project_id_that_is_not_a_uuid_answers_422(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $person = $this->employee($data->organization);
        $this->actAs($data->user);

        // Act
        $response = $this->putBody($data->organization, $person->getKey(), ['cells' => [
            ['project_id' => 'not-a-uuid', 'month' => '2027-03-01', 'planned_seconds' => 3600],
        ]]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['cells.0.project_id']);
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    public function test_raise_above_free_hours_is_rejected_with_the_free_hours_message(): void
    {
        // Arrange: 184 h available in March, 100 h already on another project
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $other = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->employee($data->organization);
        $this->allocation($other, $person, '2027-03-01', 100);
        $this->actAs($data->user);

        // Act
        $response = $this->putPerson($data->organization, $person, [$this->cell($project, '2027-03-01', 90)]);

        // Assert
        $response->assertStatus(422);
        $this->assertSame(
            ['Ana Employee has only 84 h free in Mar 2027. Assign 84 h or less.'],
            $this->errorsOf($response, 'cells.0.planned_seconds'),
        );
        $this->assertNull($this->seconds($project, $person, '2027-03-01'));

        // Exactly the free seconds fit
        $this->putPerson($data->organization, $person, [$this->cell($project, '2027-03-01', 84)])->assertNoContent();
        $this->assertSame(84 * self::HOUR, $this->seconds($project, $person, '2027-03-01'));
    }

    public function test_hours_move_between_projects_of_a_full_month_in_one_save(): void
    {
        // Arrange: March is full (100 h + 84 h = 184 h)
        $data = $this->createUserWithRole(Role::Owner);
        $projectA = Project::factory()->forOrganization($data->organization)->create();
        $projectB = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->employee($data->organization);
        $this->allocation($projectA, $person, '2027-03-01', 100);
        $this->allocation($projectB, $person, '2027-03-01', 84);
        $this->actAs($data->user);

        // Act: lower A by 10 h and raise B by 10 h, B first in the body
        $response = $this->putPerson($data->organization, $person, [
            $this->cell($projectB, '2027-03-01', 94),
            $this->cell($projectA, '2027-03-01', 90),
        ]);

        // Assert (DC-2)
        $response->assertNoContent();
        $this->assertSame(90 * self::HOUR, $this->seconds($projectA, $person, '2027-03-01'));
        $this->assertSame(94 * self::HOUR, $this->seconds($projectB, $person, '2027-03-01'));
    }

    public function test_raising_one_project_alone_in_a_full_month_is_rejected(): void
    {
        // Arrange: March is full (100 h + 84 h = 184 h)
        $data = $this->createUserWithRole(Role::Owner);
        $projectA = Project::factory()->forOrganization($data->organization)->create();
        $projectB = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->employee($data->organization);
        $this->allocation($projectA, $person, '2027-03-01', 100);
        $this->allocation($projectB, $person, '2027-03-01', 84);
        $this->actAs($data->user);

        // Act
        $response = $this->putPerson($data->organization, $person, [$this->cell($projectB, '2027-03-01', 94)]);

        // Assert: the ceiling is B's share of the month (184 h - 100 h on A)
        $response->assertStatus(422);
        $this->assertSame(
            ['Ana Employee has only 84 h free in Mar 2027. Assign 84 h or less.'],
            $this->errorsOf($response, 'cells.0.planned_seconds'),
        );
        $this->assertSame(84 * self::HOUR, $this->seconds($projectB, $person, '2027-03-01'));
    }

    public function test_lowering_an_over_allocated_month_is_allowed(): void
    {
        // Arrange: 250 h in March, far above the 184 h available
        $data = $this->createUserWithRole(Role::Owner);
        $projectA = Project::factory()->forOrganization($data->organization)->create();
        $projectB = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->employee($data->organization);
        $this->allocation($projectA, $person, '2027-03-01', 150);
        $this->allocation($projectB, $person, '2027-03-01', 100);
        $this->actAs($data->user);

        // Act: lower A and keep B
        $response = $this->putPerson($data->organization, $person, [
            $this->cell($projectA, '2027-03-01', 140),
            $this->cell($projectB, '2027-03-01', 100),
        ]);

        // Assert (D-04)
        $response->assertNoContent();
        $this->assertSame(140 * self::HOUR, $this->seconds($projectA, $person, '2027-03-01'));
        $this->assertSame(100 * self::HOUR, $this->seconds($projectB, $person, '2027-03-01'));
    }

    public function test_changed_past_cell_is_rejected_and_unchanged_past_cell_is_a_no_op(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->employee($data->organization);
        $this->allocation($project, $person, '2027-02-01', 10);
        $this->actAs($data->user);

        // Act
        $changed = $this->putPerson($data->organization, $person, [$this->cell($project, '2027-02-01', 8)]);
        $unchanged = $this->putPerson($data->organization, $person, [$this->cell($project, '2027-02-01', 10)]);

        // Assert (D-14)
        $changed->assertStatus(422);
        $this->assertSame([self::PAST_NOTE], $this->errorsOf($changed, 'cells.0.month'));
        $unchanged->assertNoContent();
        $this->assertSame(10 * self::HOUR, $this->seconds($project, $person, '2027-02-01'));
    }

    public function test_removed_project_rows_from_the_current_month_on_are_deleted_and_past_rows_kept(): void
    {
        // Arrange: the person on PA before, in and after the window, on PB this month; someone else on PA
        $data = $this->createUserWithRole(Role::Owner);
        $projectA = Project::factory()->forOrganization($data->organization)->create();
        $projectB = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->employee($data->organization);
        $colleague = $this->employee($data->organization, 'Bea Colleague');
        $this->allocation($projectA, $person, '2027-02-01', 20);
        $this->allocation($projectA, $person, '2027-03-01', 30);
        $this->allocation($projectA, $person, '2027-12-01', 40);
        $this->allocation($projectB, $person, '2027-03-01', 50);
        $this->allocation($projectA, $colleague, '2027-03-01', 10);
        $this->actAs($data->user);

        // Act
        $response = $this->putPerson($data->organization, $person, [], [$projectA->getKey()]);

        // Assert
        $response->assertNoContent();
        $this->assertSame(20 * self::HOUR, $this->seconds($projectA, $person, '2027-02-01'));
        $this->assertNull($this->seconds($projectA, $person, '2027-03-01'));
        $this->assertNull($this->seconds($projectA, $person, '2027-12-01'));
        $this->assertSame(50 * self::HOUR, $this->seconds($projectB, $person, '2027-03-01'));
        $this->assertSame(10 * self::HOUR, $this->seconds($projectA, $colleague, '2027-03-01'));
    }

    public function test_one_failing_cell_rolls_back_the_whole_save(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $projectA = Project::factory()->forOrganization($data->organization)->create();
        $projectB = Project::factory()->forOrganization($data->organization)->create();
        $projectC = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->employee($data->organization);
        $this->allocation($projectC, $person, '2027-03-01', 12);
        $this->actAs($data->user);

        // Act: March fits, April asks for 200 h of 176 h, and C is removed
        $response = $this->putPerson($data->organization, $person, [
            $this->cell($projectA, '2027-03-01', 20),
            $this->cell($projectB, '2027-04-01', 200),
        ], [$projectC->getKey()]);

        // Assert: only the failing cell is reported, and nothing was written or removed
        $response->assertStatus(422);
        $errors = $response->json('errors');
        $this->assertIsArray($errors);
        $this->assertSame(['cells.1.planned_seconds'], array_keys($errors));
        $this->assertNull($this->seconds($projectA, $person, '2027-03-01'));
        $this->assertNull($this->seconds($projectB, $person, '2027-04-01'));
        $this->assertSame(12 * self::HOUR, $this->seconds($projectC, $person, '2027-03-01'));
    }

    public function test_lock_is_taken_before_any_allocation_is_read(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->employee($data->organization);
        $this->actAs($data->user);
        $this->enableQueryLog();

        // Act
        $response = $this->putPerson($data->organization, $person, [$this->cell($project, '2027-03-01', 40)]);

        // Assert: the same key as the project card's save (D-16), before the first project_allocations query
        $response->assertNoContent();
        $firstLock = null;
        $firstRead = null;
        $lockKey = null;
        foreach ($this->getQueryLog() as $index => $entry) {
            $sql = (string) $entry['query'];
            if ($firstLock === null && str_contains($sql, 'pg_advisory_xact_lock')) {
                $firstLock = $index;
                $lockKey = $entry['bindings'][0] ?? null;
            }
            if ($firstRead === null && str_contains($sql, 'project_allocations')) {
                $firstRead = $index;
            }
        }
        $this->assertNotNull($firstLock, 'No advisory lock was taken');
        $this->assertNotNull($firstRead, 'No allocation was read');
        $this->assertLessThan($firstRead, $firstLock);
        $this->assertSame('allocation:'.$person->getKey(), $lockKey);
    }

    public function test_project_both_edited_and_removed_answers_422(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->employee($data->organization);
        $this->actAs($data->user);

        // Act
        $response = $this->putPerson($data->organization, $person, [$this->cell($project, '2027-04-01', 10)], [$project->getKey()]);

        // Assert (DC-6)
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['removed_project_ids']);
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    public function test_the_same_project_and_month_twice_answers_422(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->employee($data->organization);
        $this->actAs($data->user);

        // Act
        $response = $this->putPerson($data->organization, $person, [
            $this->cell($project, '2027-04-01', 10),
            $this->cell($project, '2027-04-01', 12),
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['cells']);
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    public function test_rows_are_projects_with_hours_in_the_window_or_from_the_current_month_on(): void
    {
        // Arrange: hours only in December (after the window) on Later, only in January (past, before the
        // window) on Earlier
        $data = $this->createUserWithRole(Role::Owner);
        $later = Project::factory()->forOrganization($data->organization)->create(['name' => 'Later']);
        $earlier = Project::factory()->forOrganization($data->organization)->create(['name' => 'Earlier']);
        $person = $this->employee($data->organization);
        $this->allocation($later, $person, '2027-12-01', 12);
        $this->allocation($earlier, $person, '2027-01-01', 6);
        $this->actAs($data->user);

        // Act
        $read = $this->getPerson($data->organization, $person->getKey());

        // Assert (DC-3): Later is a row without window months; Earlier can be added again
        $read->assertOk();
        $this->assertSame([$later->getKey()], $this->idsOf($read->json('data.projects')));
        $read->assertJsonPath('data.projects.0.months', []);
        $this->assertStringContainsString('"months":{}', (string) $read->getContent());
        $this->assertSame([$earlier->getKey()], $this->idsOf($read->json('data.assignable_projects')));
    }

    public function test_from_parameter_falls_back_to_the_current_month(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $person = $this->employee($data->organization);
        $this->actAs($data->user);

        // Act / Assert: missing, malformed and out-of-range values read the current Madrid month
        foreach ([[], ['from' => 'garbage'], ['from' => '1999-12'], ['from' => '2101-01'], ['from' => '2027-13'], ['from' => '2027-5']] as $query) {
            $read = $this->getPerson($data->organization, $person->getKey(), $query);
            $read->assertOk();
            $read->assertJsonPath('meta.from', '2027-03');
            $read->assertJsonPath('meta.months', self::WINDOW);
        }

        $may = $this->getPerson($data->organization, $person->getKey(), ['from' => '2027-05']);
        $may->assertOk();
        $may->assertJsonPath('meta.from', '2027-05');
        $may->assertJsonPath('meta.months', ['2027-05-01', '2027-06-01', '2027-07-01', '2027-08-01', '2027-09-01', '2027-10-01']);
        $may->assertJsonPath('meta.current_month', '2027-03-01');
        $this->assertSame($may->json('meta.months'), array_keys((array) $may->json('data.months')));
    }

    public function test_payload_has_no_money_key(): void
    {
        // Arrange: a billable project with contract terms carrying an amount, and hours on it
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->billable()->create();
        $contract = new ProjectContract;
        $contract->forceFill([
            'organization_id' => $project->organization_id,
            'project_id' => $project->getKey(),
            'service' => 'SEO retainer',
            'schedule' => 'monthly',
            'starts_on' => '2027-03-01',
            'ends_on' => null,
            'amount_cents' => 300000,
            'budget_seconds' => 40 * self::HOUR,
        ]);
        $contract->save();
        Project::factory()->forOrganization($data->organization)->billable()->create();
        $person = $this->employee($data->organization);
        $this->allocation($project, $person, '2027-03-01', 40);
        $this->actAs($data->user);

        // Act
        $read = $this->getPerson($data->organization, $person->getKey());

        // Assert
        $read->assertOk();
        $json = $read->json();
        $this->assertIsArray($json);
        $this->assertNoKeyMatches($json, '/(amount|cost|margin|revenue|cents)/i');
    }

    public function test_project_manager_plans_hours_without_a_ceiling_for_a_person_without_minimum(): void
    {
        // Arrange: no minimum for one person all along, for the other from Monday 15 March
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->assignProjectManager($project, $data->member);
        $freelancer = $this->employee($data->organization, 'Fran Freelancer', null);
        $this->noMinimum($freelancer);
        $mixed = $this->employee($data->organization, 'Mia Mixed');
        $this->noMinimum($mixed, '2027-03-15');
        $unset = $this->employee($data->organization, 'Uma Unset', null);
        $this->actAs($data->user);

        // Act
        $save = $this->putPerson($data->organization, $freelancer, [$this->cell($project, '2027-03-01', 60)]);
        $saveMixed = $this->putPerson($data->organization, $mixed, [$this->cell($project, '2027-03-01', 200)]);
        $refused = $this->putPerson($data->organization, $unset, [$this->cell($project, '2027-03-01', 60)]);
        $readFreelancer = $this->getPerson($data->organization, $freelancer->getKey());
        $readMixed = $this->getPerson($data->organization, $mixed->getKey());
        $readUnset = $this->getPerson($data->organization, $unset->getKey());

        // Assert
        $save->assertNoContent();
        $saveMixed->assertNoContent();
        $refused->assertStatus(422);
        $this->assertSame(60 * self::HOUR, $this->seconds($project, $freelancer, '2027-03-01'));
        $this->assertSame(200 * self::HOUR, $this->seconds($project, $mixed, '2027-03-01'));
        $this->assertNull($this->seconds($project, $unset, '2027-03-01'));
        $readFreelancer->assertJsonPath('data.months.2027-03-01', ['available_seconds' => null, 'no_minimum' => true, 'assigned_seconds' => 60 * self::HOUR]);
        $readMixed->assertJsonPath('data.months.2027-03-01', ['available_seconds' => 80 * self::HOUR, 'no_minimum' => true, 'assigned_seconds' => 200 * self::HOUR]);
        $readUnset->assertJsonPath('data.months.2027-03-01', ['available_seconds' => null, 'no_minimum' => false, 'assigned_seconds' => 0]);
    }
}
