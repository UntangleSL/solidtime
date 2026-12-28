<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Profitability\Access\AccessScope;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Closing\ClosingCalendar;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Closing\MonthState;
use App\Profitability\Closing\ProjectMonthReviewService;
use App\Profitability\Http\Controllers\ProjectMonthReviewController;
use App\Profitability\Models\AbsenceProject;
use App\Profitability\Models\ClosingLength;
use App\Profitability\Models\ClosingSetting;
use App\Profitability\Models\MemberMonthClosure;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\Models\ProjectManager;
use App\Profitability\ProfitabilityServiceProvider;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\LoggedHoursQuery;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Feature\Profitability\Support\InteractsWithClosing;
use Tests\TestCaseWithDatabase;

/**
 * The "Month review" of a project (WORK-05, UI-D35, UI-D36): who is listed with which figures, which month
 * is shown and how firm it is. Fixtures are written without a signed-in user, so the lock does not judge
 * them.
 */
#[CoversClass(ProjectMonthReviewController::class)]
#[CoversClass(ProjectMonthReviewService::class)]
#[CoversClass(LoggedHoursQuery::class)]
#[UsesClass(ClosingCalendar::class)]
#[UsesClass(ClosingSettings::class)]
#[UsesClass(MonthState::class)]
#[UsesClass(AvailabilityService::class)]
#[UsesClass(ProfitabilityAccess::class)]
#[UsesClass(AccessScope::class)]
#[UsesClass(AbsenceProject::class)]
#[UsesClass(ClosingSetting::class)]
#[UsesClass(ClosingLength::class)]
#[UsesClass(MemberMonthClosure::class)]
#[UsesClass(MemberWorkWeek::class)]
#[UsesClass(ProjectAllocation::class)]
#[UsesClass(ProjectManager::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class ProjectMonthReviewTest extends TestCaseWithDatabase
{
    use InteractsWithClosing;

    private const int HOUR = 3600;

    protected function setUp(): void
    {
        parent::setUp();
        // 2027-03-10 11:00 in Europe/Madrid: January is final, February is in review, March is open
        Carbon::setTestNow('2027-03-10 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * A project with its project manager, who is an Employee of the organization.
     *
     * @return object{organization: Organization, owner: User, pm: object{user: User, member: Member}, project: Project}
     */
    private function fixture(): object
    {
        $data = $this->createUserWithRole(Role::Owner);
        $pm = $this->memberOf($data->organization, Role::Employee, 'Percival Planwright');
        $project = $this->project($data->organization, 'Project A');
        $this->manage($project, $pm->member);

        return (object) [
            'organization' => $data->organization,
            'owner' => $data->user,
            'pm' => $pm,
            'project' => $project,
        ];
    }

    private function project(Organization $organization, string $name): Project
    {
        return Project::factory()->forOrganization($organization)->create(['name' => $name]);
    }

    private function manage(Project $project, Member $member): void
    {
        $assignment = new ProjectManager(['project_id' => $project->getKey(), 'member_id' => $member->getKey()]);
        $assignment->organization_id = $project->organization_id;
        $assignment->save();
    }

    private function review(Organization $organization, User $user, Project $project, ?string $month = null): TestResponse
    {
        $this->actingAs($user, 'web');
        $parameters = ['organization' => $organization->getKey(), 'project' => $project->getKey()];
        if ($month !== null) {
            $parameters['month'] = $month;
        }

        return $this->getJson(route('profitability.projects.month_review', $parameters, false));
    }

    /**
     * The expected row of one person.
     *
     * @param  object{user: User, member: Member}  $person
     * @return array<string, mixed>
     */
    private function row(
        object $person,
        ?int $assigned,
        int $logged,
        bool $placeholder = false,
        bool $closed = false,
        ?int $available = null,
        ?int $elapsed = null,
    ): array {
        return [
            'member_id' => $person->member->getKey(),
            'name' => $person->user->name,
            'is_placeholder' => $placeholder,
            'assigned_seconds' => $assigned,
            'logged_seconds' => $logged,
            'closed' => $closed,
            'available_seconds' => $available,
            'elapsed_seconds' => $elapsed,
        ];
    }

    public function test_an_ended_month_lists_everyone_assigned_or_logged_by_name(): void
    {
        // Arrange: February 2027
        $data = $this->fixture();
        $this->closingSettings($data->organization);
        $ana = $this->memberOf($data->organization, Role::Employee, 'Ana Alvarez');
        $ben = $this->memberOf($data->organization, Role::Employee, 'ben brook');
        $cara = $this->memberOf($data->organization, Role::Employee, 'Cara Cole');
        $former = $this->memberOf($data->organization, Role::Placeholder, 'Dan Former');
        $elsewhere = $this->memberOf($data->organization, Role::Employee, 'Elsa Elsewhere');
        $other = $this->project($data->organization, 'Project B');
        $this->workWeek($ana->member, '2027-01-01', 40);
        $this->allocate($ana->member, $data->project, '2027-02-01', 20);
        $this->allocate($cara->member, $data->project, '2027-02-01', 10);
        $this->allocate($elsewhere->member, $other, '2027-02-01', 30);
        $this->allocate($elsewhere->member, $data->project, '2027-03-01', 5);
        // 00:30 on 1 February in Madrid: February
        $this->workEntry($ana->member, $data->project, '2027-01-31 23:30:00', 8 * self::HOUR);
        $this->workEntry($ana->member, $data->project, '2027-02-10 08:00:00', 4 * self::HOUR);
        // 00:30 on 1 March in Madrid: not February
        $this->workEntry($ana->member, $data->project, '2027-02-28 23:30:00', self::HOUR);
        $this->workEntry($ana->member, $other, '2027-02-11 08:00:00', self::HOUR);
        $this->workEntry($ben->member, $data->project, '2027-02-12 08:00:00', 5 * self::HOUR);
        $this->workEntry($former->member, $data->project, '2027-02-15 08:00:00', 2 * self::HOUR);
        $this->workEntry($elsewhere->member, $other, '2027-02-16 08:00:00', 3 * self::HOUR);

        // Act
        $response = $this->review($data->organization, $data->pm->user, $data->project, '2027-02');

        // Assert
        $response->assertOk();
        $this->assertSame([
            'month' => '2027-02-01',
            'state' => 'review',
            'closes_on' => '2027-03-07',
            'review_ends_on' => '2027-03-30',
            'final_from' => '2027-03-31',
            'people' => [
                $this->row($ana, 20 * self::HOUR, 12 * self::HOUR),
                $this->row($ben, null, 5 * self::HOUR),
                $this->row($cara, 10 * self::HOUR, 0),
                $this->row($former, null, 2 * self::HOUR, placeholder: true),
            ],
            'moves' => [],
        ], $response->json('data'));
        $this->assertSame([
            'default_month' => '2027-02-01',
            'current_month' => '2027-03-01',
            'today' => '2027-03-10',
        ], $response->json('meta'));
    }

    public function test_the_current_month_carries_the_working_time_of_each_person(): void
    {
        // Arrange: March 2027 has 23 weekdays, 7 of them before the 10th
        $data = $this->fixture();
        $this->closingSettings($data->organization);
        $ana = $this->memberOf($data->organization, Role::Employee, 'Ana Alvarez');
        $ben = $this->memberOf($data->organization, Role::Employee, 'Ben Brook');
        $this->workWeek($ana->member, '2027-01-01', 40);
        $this->allocate($ana->member, $data->project, '2027-03-01', 40);
        $this->workEntry($ben->member, $data->project, '2027-03-02 08:00:00', 2 * self::HOUR);

        // Act
        $response = $this->review($data->organization, $data->pm->user, $data->project, '2027-03');

        // Assert: without a working week there is no working time to compare with
        $response->assertOk();
        $response->assertJsonPath('data.state', 'open');
        $response->assertJsonPath('data.closes_on', '2027-04-07');
        $response->assertJsonPath('data.review_ends_on', '2027-04-30');
        $response->assertJsonPath('data.final_from', '2027-05-01');
        $this->assertSame([
            $this->row($ana, 40 * self::HOUR, 0, available: 184 * self::HOUR, elapsed: 56 * self::HOUR),
            $this->row($ben, null, 2 * self::HOUR),
        ], $response->json('data.people'));
    }

    public function test_closed_shows_only_while_the_month_is_provisional(): void
    {
        // Arrange: Ana closed February and March early, Ben neither
        $data = $this->fixture();
        $this->closingSettings($data->organization);
        $ana = $this->memberOf($data->organization, Role::Employee, 'Ana Alvarez');
        $ben = $this->memberOf($data->organization, Role::Employee, 'Ben Brook');
        foreach (['2027-02-01', '2027-03-01'] as $month) {
            $this->allocate($ana->member, $data->project, $month, 8);
            $this->allocate($ben->member, $data->project, $month, 8);
            $this->closeMonth($ana->member, $month);
        }

        // Act
        $provisional = $this->review($data->organization, $data->pm->user, $data->project, '2027-03');
        $inReview = $this->review($data->organization, $data->pm->user, $data->project, '2027-02');

        // Assert
        $this->assertSame([true, false], $provisional->json('data.people.*.closed'));
        $this->assertSame([false, false], $inReview->json('data.people.*.closed'));
    }

    public function test_the_default_month_is_the_previous_one_until_it_is_final(): void
    {
        // Arrange
        $data = $this->fixture();
        $this->closingSettings($data->organization);

        // Act
        $response = $this->review($data->organization, $data->pm->user, $data->project);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.month', '2027-02-01');
        $response->assertJsonPath('data.state', 'review');
        $response->assertJsonPath('meta.default_month', '2027-02-01');
    }

    public function test_the_default_month_is_the_current_one_once_the_previous_is_final(): void
    {
        // Arrange: February closed on 1 March without a review
        $data = $this->fixture();
        $this->closingSettings($data->organization, '2027-01-01', 1, 0);

        // Act
        $response = $this->review($data->organization, $data->pm->user, $data->project);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.month', '2027-03-01');
        $response->assertJsonPath('data.state', 'open');
        $response->assertJsonPath('meta.default_month', '2027-03-01');
    }

    public function test_without_closing_settings_the_default_month_is_the_current_one_without_dates(): void
    {
        // Arrange
        $data = $this->fixture();

        // Act
        $response = $this->review($data->organization, $data->pm->user, $data->project);

        // Assert
        $response->assertOk();
        $this->assertSame([
            'month' => '2027-03-01',
            'state' => null,
            'closes_on' => null,
            'review_ends_on' => null,
            'final_from' => null,
            'people' => [],
            'moves' => [],
        ], $response->json('data'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableMonths(): array
    {
        return [
            'a future month' => ['2027-04'],
            'no month number' => ['2027-13'],
            'words' => ['march'],
            'a date' => ['2027-01-01'],
            'out of range' => ['1999-12'],
        ];
    }

    #[DataProvider('unusableMonths')]
    public function test_a_month_that_cannot_be_shown_gives_the_default_one(string $month): void
    {
        // Arrange
        $data = $this->fixture();
        $this->closingSettings($data->organization);

        // Act
        $response = $this->review($data->organization, $data->pm->user, $data->project, $month);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.month', '2027-02-01');
    }

    public function test_a_final_month_and_a_month_before_the_locks_say_so(): void
    {
        // Arrange
        $data = $this->fixture();
        $this->closingSettings($data->organization);

        // Act
        $final = $this->review($data->organization, $data->pm->user, $data->project, '2027-01');
        $unlocked = $this->review($data->organization, $data->pm->user, $data->project, '2026-12');

        // Assert
        $final->assertJsonPath('data.state', 'final');
        $final->assertJsonPath('data.final_from', '2027-03-03');
        $unlocked->assertJsonPath('data.month', '2026-12-01');
        $unlocked->assertJsonPath('data.state', null);
        $unlocked->assertJsonPath('data.closes_on', null);
    }

    public function test_time_on_an_absence_project_counts_nothing(): void
    {
        // Arrange
        $data = $this->fixture();
        $absence = $this->absenceProject($data->organization);
        $this->manage($absence, $data->pm->member);
        $ana = $this->memberOf($data->organization, Role::Employee, 'Ana Alvarez');
        $this->workEntry($ana->member, $absence, '2027-03-02 08:00:00', 8 * self::HOUR);

        // Act
        $response = $this->review($data->organization, $data->pm->user, $absence, '2027-03');

        // Assert
        $response->assertOk();
        $this->assertSame([], $response->json('data.people'));
    }

    public function test_a_project_the_caller_does_not_manage_is_not_found(): void
    {
        // Arrange: the project manager of A asks for B and for a project of another organization
        $data = $this->fixture();
        $other = $this->project($data->organization, 'Project B');
        $foreign = $this->project($this->createUserWithRole(Role::Owner)->organization, 'Project of others');

        // Act + Assert
        $this->review($data->organization, $data->pm->user, $other)->assertNotFound();
        $this->review($data->organization, $data->pm->user, $foreign)->assertNotFound();
        $this->review($data->organization, $data->owner, $foreign)->assertNotFound();
        $this->review($data->organization, $data->owner, $other)->assertOk();
    }

    public function test_query_count_does_not_grow_with_people(): void
    {
        // Arrange: the current month, so closures and working time are read too
        $data = $this->fixture();
        $this->closingSettings($data->organization);
        $addPeople = function (int $count) use ($data): void {
            for ($i = 0; $i < $count; $i++) {
                $person = $this->memberOf($data->organization, Role::Employee);
                $this->workWeek($person->member, '2027-01-01', 40);
                $this->allocate($person->member, $data->project, '2027-03-01', 20);
                $this->workEntry($person->member, $data->project, '2027-03-02 08:00:00', self::HOUR);
                $this->closeMonth($person->member, '2027-03-01');
            }
        };
        $addPeople(2);
        // Warm-up, so both measured requests start from the same state
        $this->review($data->organization, $data->pm->user, $data->project, '2027-03')->assertOk();

        // Act: two people, then eleven
        $this->enableQueryLog();
        $this->review($data->organization, $data->pm->user, $data->project, '2027-03')->assertOk();
        $withTwo = count($this->getQueryLog());
        $addPeople(9);
        $this->enableQueryLog();
        $response = $this->review($data->organization, $data->pm->user, $data->project, '2027-03');
        $withEleven = count($this->getQueryLog());

        // Assert
        $response->assertOk();
        $this->assertCount(11, $response->json('data.people'));
        $this->assertSame($withTwo, $withEleven);
    }
}
