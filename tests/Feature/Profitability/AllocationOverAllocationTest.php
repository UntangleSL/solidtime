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
use App\Profitability\Models\MemberDayOff;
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
 * The server rules of an allocation save (PEOP-02, D-04, D-12, D-14, D-16): a new or raised value must fit
 * the person's free hours of the month, keeping or lowering is always allowed, past months are read-only,
 * removing a person clears them from the current month on, and the save is all-or-nothing behind one
 * advisory lock per person taken in ascending order before anything is read.
 *
 * Today is 2027-03-10 in Europe/Madrid. March 2027 has 23 weekdays, so a 40 h week gives 184 h.
 *
 * Residual gap: PHPUnit under RefreshDatabase cannot open a second committed connection, so true
 * concurrency is proven by the lock order, the sequential case and the manual two-tab UAT (09-18).
 */
#[CoversClass(AllocationService::class)]
#[CoversClass(ProjectAllocationsController::class)]
#[CoversClass(AllocationRequest::class)]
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
#[UsesClass(MemberDayOff::class)]
#[UsesClass(MemberWorkWeek::class)]
#[UsesClass(ProjectAllocation::class)]
#[UsesClass(ProjectManager::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class AllocationOverAllocationTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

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

    private function person(Organization $organization, string $name = 'Ana Employee', ?int $weeklyHours = 40): Member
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

    private function placeholder(Organization $organization, string $name = 'Former Person'): Member
    {
        $user = User::factory()->placeholder()->create(['name' => $name]);

        return Member::factory()->forUser($user)->forOrganization($organization)->role(Role::Placeholder)->create();
    }

    private function dayOff(Member $member, string $startsOn, string $endsOn): void
    {
        $dayOff = new MemberDayOff;
        $dayOff->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
        ]);
        $dayOff->save();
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
     * @param  list<array{member_id: string, month: string, planned_seconds: int}>  $cells
     * @param  list<string>  $removed
     */
    private function saveCells(Organization $organization, Project $project, array $cells, array $removed = []): TestResponse
    {
        return $this->putJson(route('profitability.projects.allocations.update', [
            'organization' => $organization->getKey(),
            'project' => $project->getKey(),
        ], false), ['cells' => $cells, 'removed_member_ids' => $removed]);
    }

    /**
     * @return array{member_id: string, month: string, planned_seconds: int}
     */
    private function cell(Member $member, string $month, int|float $hours): array
    {
        return ['member_id' => $member->getKey(), 'month' => $month, 'planned_seconds' => (int) round($hours * self::HOUR)];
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

    public function test_raise_above_free_hours_is_rejected_with_the_free_hours_message(): void
    {
        // Arrange: 184 h available in March, 100 h already on another project
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $other = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->person($data->organization);
        $this->allocation($other, $person, '2027-03-01', 100);
        $this->actAs($data->user);

        // Act
        $response = $this->saveCells($data->organization, $project, [$this->cell($person, '2027-03-01', 90)]);

        // Assert
        $response->assertStatus(422);
        $this->assertSame(
            ['Ana Employee has only 84 h free in Mar 2027. Assign 84 h or less.'],
            $this->errorsOf($response, 'cells.0.planned_seconds'),
        );
        $this->assertNull($this->seconds($project, $person, '2027-03-01'));

        // Exactly the free hours fit
        $this->saveCells($data->organization, $project, [$this->cell($person, '2027-03-01', 84)])->assertNoContent();
        $this->assertSame(84 * self::HOUR, $this->seconds($project, $person, '2027-03-01'));
    }

    public function test_no_free_hours_message_when_nothing_is_free(): void
    {
        // Arrange: the whole of March is on another project
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $other = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->person($data->organization);
        $this->allocation($other, $person, '2027-03-01', 184);
        $this->actAs($data->user);

        // Act
        $response = $this->saveCells($data->organization, $project, [$this->cell($person, '2027-03-01', 1)]);

        // Assert
        $response->assertStatus(422);
        $this->assertSame(['Ana Employee has no free hours in Mar 2027.'], $this->errorsOf($response, 'cells.0.planned_seconds'));
        $this->assertNull($this->seconds($project, $person, '2027-03-01'));
    }

    public function test_message_ceiling_is_floored_to_half_hours(): void
    {
        // Arrange: a 38 h week gives 7.6 h a day, 174.8 h in March (629280 s)
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->person($data->organization, 'Ana Employee', 38);
        $this->actAs($data->user);

        // Act
        $response = $this->saveCells($data->organization, $project, [$this->cell($person, '2027-03-01', 175)]);

        // Assert: the message names a value that can be typed in half hours
        $response->assertStatus(422);
        $this->assertSame(
            ['Ana Employee has only 174.5 h free in Mar 2027. Assign 174.5 h or less.'],
            $this->errorsOf($response, 'cells.0.planned_seconds'),
        );
        // The check itself compares exact seconds: the exact free time fits
        $this->saveCells($data->organization, $project, [['member_id' => $person->getKey(), 'month' => '2027-03-01', 'planned_seconds' => 629280]])
            ->assertNoContent();
        $this->assertSame(629280, $this->seconds($project, $person, '2027-03-01'));
    }

    public function test_lowering_or_keeping_an_over_allocated_month_is_allowed(): void
    {
        // Arrange: 184 h allocated, then a day off makes March 176 h available (over by 8 h)
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->person($data->organization);
        $this->actAs($data->user);
        $this->saveCells($data->organization, $project, [$this->cell($person, '2027-03-01', 184)])->assertNoContent();
        $this->dayOff($person, '2027-03-15', '2027-03-15');

        // Act
        $keep = $this->saveCells($data->organization, $project, [$this->cell($person, '2027-03-01', 184)]);
        $lower = $this->saveCells($data->organization, $project, [$this->cell($person, '2027-03-01', 180)]);
        $raise = $this->saveCells($data->organization, $project, [$this->cell($person, '2027-03-01', 182)]);

        // Assert
        $keep->assertNoContent();
        $lower->assertNoContent();
        $raise->assertStatus(422);
        $this->assertSame(
            ['Ana Employee has only 176 h free in Mar 2027. Assign 176 h or less.'],
            $this->errorsOf($raise, 'cells.0.planned_seconds'),
        );
        $this->assertSame(180 * self::HOUR, $this->seconds($project, $person, '2027-03-01'));
    }

    public function test_existing_allocations_are_kept_when_availability_drops(): void
    {
        // Arrange: 160 h in March, then a week of days off brings March down to 144 h available
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->person($data->organization);
        $this->allocation($project, $person, '2027-03-01', 160);
        $this->dayOff($person, '2027-03-15', '2027-03-19');
        $this->actAs($data->user);

        // Act: another month of the same person is saved
        $response = $this->saveCells($data->organization, $project, [$this->cell($person, '2027-04-01', 40)]);
        $read = $this->getJson(route('profitability.projects.allocations', [
            'organization' => $data->organization->getKey(),
            'project' => $project->getKey(),
        ], false));

        // Assert: nothing removes or trims the over-allocated month
        $response->assertNoContent();
        $this->assertSame(160 * self::HOUR, $this->seconds($project, $person, '2027-03-01'));
        $this->assertSame(40 * self::HOUR, $this->seconds($project, $person, '2027-04-01'));
        $read->assertOk();
        $read->assertJsonPath('data.people.0.months.2027-03-01', 160 * self::HOUR);
        $candidate = collect($read->json('data.candidates'))->firstWhere('member_id', $person->getKey());
        $this->assertIsArray($candidate);
        $this->assertSame(144 * self::HOUR, $candidate['months']['2027-03-01']['available_seconds']);
    }

    public function test_person_without_working_week_cannot_be_raised(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->person($data->organization, 'Bea Noweek', null);
        $this->actAs($data->user);

        // Act
        $response = $this->saveCells($data->organization, $project, [$this->cell($person, '2027-03-01', 1)]);

        // Assert
        $response->assertStatus(422);
        $this->assertSame(['Bea Noweek has no free hours in Mar 2027.'], $this->errorsOf($response, 'cells.0.planned_seconds'));
        $this->assertNull($this->seconds($project, $person, '2027-03-01'));
    }

    public function test_placeholder_can_be_lowered_but_not_raised(): void
    {
        // Arrange: a placeholder with a working week still counts as 0 available
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $placeholder = $this->placeholder($data->organization);
        $week = new MemberWorkWeek;
        $week->forceFill([
            'organization_id' => $data->organization->getKey(),
            'member_id' => $placeholder->getKey(),
            'effective_from' => '2026-01-01',
            'weekly_seconds' => 40 * self::HOUR,
            'chargeability_target_percent' => 75,
        ]);
        $week->save();
        $this->allocation($project, $placeholder, '2027-03-01', 10);
        $this->actAs($data->user);

        // Act
        $lower = $this->saveCells($data->organization, $project, [$this->cell($placeholder, '2027-03-01', 5)]);
        $raise = $this->saveCells($data->organization, $project, [$this->cell($placeholder, '2027-03-01', 6)]);

        // Assert
        $lower->assertNoContent();
        $raise->assertStatus(422);
        $this->assertSame(['Former Person has no free hours in Mar 2027.'], $this->errorsOf($raise, 'cells.0.planned_seconds'));
        $this->assertSame(5 * self::HOUR, $this->seconds($project, $placeholder, '2027-03-01'));
    }

    public function test_past_month_change_is_rejected(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->person($data->organization);
        $this->allocation($project, $person, '2027-02-01', 10);
        $this->actAs($data->user);

        // Act
        $changed = $this->saveCells($data->organization, $project, [$this->cell($person, '2027-02-01', 8)]);
        $unchanged = $this->saveCells($data->organization, $project, [$this->cell($person, '2027-02-01', 10)]);

        // Assert
        $changed->assertStatus(422);
        $this->assertSame(['Past months are read-only.'], $this->errorsOf($changed, 'cells.0.month'));
        $unchanged->assertNoContent();
        $this->assertSame(10 * self::HOUR, $this->seconds($project, $person, '2027-02-01'));

        // 22:30 UTC on 31 March is 00:30 on 1 April in Madrid: March is already past
        Carbon::setTestNow('2027-03-31 22:30:00');
        $march = $this->saveCells($data->organization, $project, [$this->cell($person, '2027-03-01', 10)]);
        $april = $this->saveCells($data->organization, $project, [$this->cell($person, '2027-04-01', 10)]);

        $march->assertStatus(422);
        $this->assertSame(['Past months are read-only.'], $this->errorsOf($march, 'cells.0.month'));
        $this->assertNull($this->seconds($project, $person, '2027-03-01'));
        $april->assertNoContent();
        $this->assertSame(10 * self::HOUR, $this->seconds($project, $person, '2027-04-01'));
    }

    public function test_removed_member_rows_from_the_current_month_on_are_deleted_and_past_rows_kept(): void
    {
        // Arrange: rows before, in and after the card's window, a row on another project and a placeholder
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $other = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->person($data->organization);
        $placeholder = $this->placeholder($data->organization);
        $this->allocation($project, $person, '2027-02-01', 20);
        $this->allocation($project, $person, '2027-03-01', 30);
        $this->allocation($project, $person, '2027-12-01', 40);
        $this->allocation($other, $person, '2027-03-01', 50);
        $this->allocation($project, $placeholder, '2027-01-01', 5);
        $this->allocation($project, $placeholder, '2027-04-01', 6);
        $this->actAs($data->user);

        // Act
        $response = $this->saveCells($data->organization, $project, [], [$placeholder->getKey(), $person->getKey()]);

        // Assert
        $response->assertNoContent();
        $this->assertSame(20 * self::HOUR, $this->seconds($project, $person, '2027-02-01'));
        $this->assertNull($this->seconds($project, $person, '2027-03-01'));
        $this->assertNull($this->seconds($project, $person, '2027-12-01'));
        $this->assertSame(50 * self::HOUR, $this->seconds($other, $person, '2027-03-01'));
        $this->assertSame(5 * self::HOUR, $this->seconds($project, $placeholder, '2027-01-01'));
        $this->assertNull($this->seconds($project, $placeholder, '2027-04-01'));
    }

    public function test_second_project_manager_is_rejected_after_the_first_filled_the_month(): void
    {
        // Arrange: two projects, each with its own project manager, and one person with 184 h in March
        $first = $this->createUserWithRole(Role::Employee);
        $organization = $first->organization;
        $secondUser = User::factory()->create();
        $secondManager = Member::factory()->forUser($secondUser)->forOrganization($organization)->role(Role::Employee)->create();
        $projectA = Project::factory()->forOrganization($organization)->create();
        $projectB = Project::factory()->forOrganization($organization)->create();
        $this->assignProjectManager($projectA, $first->member);
        $this->assignProjectManager($projectB, $secondManager);
        $person = $this->person($organization);

        // Act: the first manager fills 150 h, then the second asks for 40 h
        $this->actAs($first->user);
        $firstSave = $this->saveCells($organization, $projectA, [$this->cell($person, '2027-03-01', 150)]);
        $this->actingAs($secondUser);
        $secondSave = $this->saveCells($organization, $projectB, [$this->cell($person, '2027-03-01', 40)]);
        $secondRetry = $this->saveCells($organization, $projectB, [$this->cell($person, '2027-03-01', 34)]);

        // Assert
        $firstSave->assertNoContent();
        $secondSave->assertStatus(422);
        $this->assertSame(
            ['Ana Employee has only 34 h free in Mar 2027. Assign 34 h or less.'],
            $this->errorsOf($secondSave, 'cells.0.planned_seconds'),
        );
        $secondRetry->assertNoContent();
        $this->assertSame(150 * self::HOUR, $this->seconds($projectA, $person, '2027-03-01'));
        $this->assertSame(34 * self::HOUR, $this->seconds($projectB, $person, '2027-03-01'));
    }

    public function test_one_failing_cell_rolls_back_the_whole_save(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $fits = $this->person($data->organization, 'Ana Employee');
        $noWeek = $this->person($data->organization, 'Bea Noweek', null);
        $removed = $this->person($data->organization, 'Carl Removed');
        $this->allocation($project, $fits, '2027-04-01', 30);
        $this->allocation($project, $removed, '2027-03-01', 12);
        $this->actAs($data->user);

        // Act
        $response = $this->saveCells($data->organization, $project, [
            $this->cell($fits, '2027-03-01', 20),
            $this->cell($fits, '2027-04-01', 10),
            $this->cell($noWeek, '2027-03-01', 5),
        ], [$removed->getKey()]);

        // Assert: only the failing cell is reported, and nothing was written or removed
        $response->assertStatus(422);
        $errors = $response->json('errors');
        $this->assertIsArray($errors);
        $this->assertSame(['cells.2.planned_seconds'], array_keys($errors));
        $this->assertNull($this->seconds($project, $fits, '2027-03-01'));
        $this->assertSame(30 * self::HOUR, $this->seconds($project, $fits, '2027-04-01'));
        $this->assertNull($this->seconds($project, $noWeek, '2027-03-01'));
        $this->assertSame(12 * self::HOUR, $this->seconds($project, $removed, '2027-03-01'));
    }

    public function test_lock_is_taken_before_any_allocation_is_read(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $person = $this->person($data->organization);
        $this->actAs($data->user);
        $this->enableQueryLog();

        // Act
        $response = $this->saveCells($data->organization, $project, [$this->cell($person, '2027-03-01', 40)]);

        // Assert
        $response->assertNoContent();
        $firstLock = null;
        $firstRead = null;
        foreach ($this->getQueryLog() as $index => $entry) {
            $sql = (string) $entry['query'];
            if ($firstLock === null && str_contains($sql, 'pg_advisory_xact_lock')) {
                $firstLock = $index;
            }
            if ($firstRead === null && str_contains($sql, 'project_allocations')) {
                $firstRead = $index;
            }
        }
        $this->assertNotNull($firstLock, 'No advisory lock was taken');
        $this->assertNotNull($firstRead, 'No allocation was read');
        $this->assertLessThan($firstRead, $firstLock);
    }

    public function test_locks_are_taken_in_ascending_member_order(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $one = $this->person($data->organization, 'Ana Employee');
        $two = $this->person($data->organization, 'Bea Employee');
        $ids = [$one->getKey(), $two->getKey()];
        sort($ids, SORT_STRING);
        [$low, $high] = $ids;
        $this->actAs($data->user);
        $this->enableQueryLog();

        // Act: the body names the higher id first
        $response = $this->saveCells($data->organization, $project, [
            ['member_id' => $high, 'month' => '2027-03-01', 'planned_seconds' => 10 * self::HOUR],
            ['member_id' => $low, 'month' => '2027-03-01', 'planned_seconds' => 10 * self::HOUR],
        ]);

        // Assert
        $response->assertNoContent();
        $locks = [];
        foreach ($this->getQueryLog() as $entry) {
            if (str_contains((string) $entry['query'], 'pg_advisory_xact_lock')) {
                $locks[] = $entry['bindings'][0] ?? null;
            }
        }
        $this->assertSame(['allocation:'.$low, 'allocation:'.$high], $locks);
    }
}
