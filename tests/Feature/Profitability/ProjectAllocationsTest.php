<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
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
use App\Profitability\Http\Controllers\ProjectAllocationsController;
use App\Profitability\Http\Requests\AllocationRequest;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\Models\ProjectManager;
use App\Profitability\ProfitabilityServiceProvider;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\AvailableHoursCalculator;
use App\Profitability\Reporting\ConsumptionQuery;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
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
#[UsesClass(ProfitabilityServiceProvider::class)]
class ProjectAllocationsTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    /** 23 weekdays x 8 h */
    private const int MARCH_40H = 662400;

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
}
