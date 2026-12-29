<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Profitability\Access\AccessScope;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Closing\ClosedMonthGuard;
use App\Profitability\Closing\ClosingCalendar;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Closing\MonthState;
use App\Profitability\Closing\MoveHoursService;
use App\Profitability\Closing\ProjectMonthReviewService;
use App\Profitability\Closing\ProjectMoveRecorder;
use App\Profitability\Closing\SplitPermit;
use App\Profitability\Http\Controllers\MoveHoursController;
use App\Profitability\Http\Controllers\ProjectMonthReviewController;
use App\Profitability\Http\Requests\MoveHoursRequest;
use App\Profitability\Models\AbsenceProject;
use App\Profitability\Models\ClientAccountManager;
use App\Profitability\Models\ClosingLength;
use App\Profitability\Models\ClosingSetting;
use App\Profitability\Models\MemberMonthClosure;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\Models\ProjectManager;
use App\Profitability\Models\TimeEntryProjectMove;
use App\Profitability\ProfitabilityServiceProvider;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\ConsumptionQuery;
use App\Profitability\Reporting\LoggedHoursQuery;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Feature\Profitability\Support\InteractsWithClosing;
use Tests\TestCaseWithDatabase;

/**
 * The "Month review" of a project (WORK-05, P-03, O-03, UI-D35, UI-D36): who is listed with which figures,
 * which month is shown, how firm it is and which hours moved after the close, without ever naming a project
 * the caller may not view. Fixtures are written without a signed-in user, so the lock does not judge them.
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
#[UsesClass(ClientAccountManager::class)]
#[UsesClass(TimeEntryProjectMove::class)]
#[UsesClass(ConsumptionQuery::class)]
#[UsesClass(ClosedMonthGuard::class)]
#[UsesClass(ProjectMoveRecorder::class)]
#[UsesClass(SplitPermit::class)]
#[UsesClass(MoveHoursService::class)]
#[UsesClass(MoveHoursController::class)]
#[UsesClass(MoveHoursRequest::class)]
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
     * A record of hours that changed project after the close, written at that moment (UTC).
     */
    private function moved(
        Member $member,
        ?Project $from,
        ?Project $to,
        int $seconds,
        string $month = '2027-02-01',
        string $atUtc = '2027-03-09 10:00:00',
    ): void {
        $move = new TimeEntryProjectMove([
            'member_id' => $member->getKey(),
            'month' => $month,
            'from_project_id' => $from?->getKey(),
            'to_project_id' => $to?->getKey(),
            'seconds' => $seconds,
        ]);
        $move->forceFill([
            'organization_id' => $member->organization_id,
            'created_at' => Carbon::parse($atUtc, 'UTC'),
        ])->save();
    }

    /**
     * The expected line of moved hours.
     *
     * @param  object{user: User, member: Member}  $person
     * @return array<string, mixed>
     */
    private function line(
        object $person,
        string $direction,
        ?string $projectName,
        int $seconds,
        string $date = '2027-03-09',
        bool $hidden = false,
    ): array {
        return [
            'member_id' => $person->member->getKey(),
            'name' => $person->user->name,
            'direction' => $direction,
            'project_name' => $projectName,
            'hidden' => $hidden,
            'seconds' => $seconds,
            'date' => $date,
        ];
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
        bool $noMinimum = false,
    ): array {
        return [
            'member_id' => $person->member->getKey(),
            'name' => $person->user->name,
            'is_placeholder' => $placeholder,
            'assigned_seconds' => $assigned,
            'logged_seconds' => $logged,
            'closed' => $closed,
            'available_seconds' => $available,
            'no_minimum' => $noMinimum,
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

    public function test_moves_of_one_person_and_day_add_up_latest_day_first(): void
    {
        // Arrange: two moves from X on 8 March, one on 9 March, and one back out to X
        $data = $this->fixture();
        $this->closingSettings($data->organization);
        $ana = $this->memberOf($data->organization, Role::Employee, 'Ana Alvarez');
        $x = $this->project($data->organization, 'Project X');
        $this->moved($ana->member, $x, $data->project, 8 * self::HOUR, atUtc: '2027-03-08 09:00:00');
        $this->moved($ana->member, $x, $data->project, 12 * self::HOUR, atUtc: '2027-03-08 17:00:00');
        $this->moved($ana->member, $x, $data->project, 2 * self::HOUR);
        $this->moved($ana->member, $data->project, $x, self::HOUR, atUtc: '2027-03-07 09:00:00');

        // Act
        $response = $this->review($data->organization, $data->owner, $data->project, '2027-02');

        // Assert: Ana has no time left on the project, so she is in the moves alone
        $response->assertOk();
        $this->assertSame([], $response->json('data.people'));
        $this->assertSame([
            $this->line($ana, 'in', 'Project X', 2 * self::HOUR),
            $this->line($ana, 'in', 'Project X', 20 * self::HOUR, '2027-03-08'),
            $this->line($ana, 'out', 'Project X', self::HOUR, '2027-03-07'),
        ], $response->json('data.moves'));
    }

    public function test_a_project_the_caller_may_not_view_is_neither_named_nor_told_apart(): void
    {
        // Arrange: hours of Ana came from B and from C on one day, and some went to B
        $data = $this->fixture();
        $this->closingSettings($data->organization);
        $ana = $this->memberOf($data->organization, Role::Employee, 'Ana Alvarez');
        $b = $this->project($data->organization, 'Quokka Rebrand');
        $c = $this->project($data->organization, 'Wombat Audit');
        $this->moved($ana->member, $b, $data->project, 3 * self::HOUR);
        $this->moved($ana->member, $c, $data->project, 4 * self::HOUR);
        $this->moved($ana->member, $data->project, $b, self::HOUR);

        // Act
        $response = $this->review($data->organization, $data->pm->user, $data->project, '2027-02');

        // Assert
        $response->assertOk();
        $this->assertSame([
            $this->line($ana, 'in', null, 7 * self::HOUR, hidden: true),
            $this->line($ana, 'out', null, self::HOUR, hidden: true),
        ], $response->json('data.moves'));
        $content = (string) $response->getContent();
        foreach (['Quokka', 'Wombat', $b->getKey(), $c->getKey()] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function callersWhoSeeTheOtherProject(): array
    {
        return [
            'the Owner' => ['owner'],
            'an Admin' => ['admin'],
            'the project manager of both' => ['manager_of_both'],
            'the account manager of its client' => ['account_manager_of_its_client'],
        ];
    }

    #[DataProvider('callersWhoSeeTheOtherProject')]
    public function test_a_caller_who_may_view_the_other_project_gets_its_name_and_never_its_id(string $caller): void
    {
        // Arrange
        $data = $this->fixture();
        $this->closingSettings($data->organization);
        $ana = $this->memberOf($data->organization, Role::Employee, 'Ana Alvarez');
        $client = Client::factory()->forOrganization($data->organization)->create();
        $b = Project::factory()->forOrganization($data->organization)->forClient($client)->create(['name' => 'Quokka Rebrand']);
        $this->moved($ana->member, $data->project, $b, 3 * self::HOUR);
        $user = $data->pm->user;
        if ($caller === 'owner') {
            $user = $data->owner;
        } elseif ($caller === 'admin') {
            $user = $this->memberOf($data->organization, Role::Admin)->user;
        } elseif ($caller === 'manager_of_both') {
            $this->manage($b, $data->pm->member);
        } else {
            $assignment = new ClientAccountManager(['client_id' => $client->getKey(), 'member_id' => $data->pm->member->getKey()]);
            $assignment->organization_id = $data->organization->getKey();
            $assignment->save();
        }

        // Act
        $response = $this->review($data->organization, $user, $data->project, '2027-02');

        // Assert
        $response->assertOk();
        $this->assertSame([$this->line($ana, 'out', 'Quokka Rebrand', 3 * self::HOUR)], $response->json('data.moves'));
        $this->assertStringNotContainsString($b->getKey(), (string) $response->getContent());
    }

    public function test_a_side_without_a_project_is_not_a_hidden_one(): void
    {
        // Arrange
        $data = $this->fixture();
        $this->closingSettings($data->organization);
        $ana = $this->memberOf($data->organization, Role::Employee, 'Ana Alvarez');
        $this->moved($ana->member, null, $data->project, 2 * self::HOUR);
        $this->moved($ana->member, $data->project, null, self::HOUR);

        // Act
        $response = $this->review($data->organization, $data->pm->user, $data->project, '2027-02');

        // Assert
        $this->assertSame([
            $this->line($ana, 'in', null, 2 * self::HOUR),
            $this->line($ana, 'out', null, self::HOUR),
        ], $response->json('data.moves'));
    }

    public function test_a_deleted_project_is_another_project_and_not_time_without_one(): void
    {
        // Arrange: all the time left X, so core lets the Owner delete it
        $data = $this->fixture();
        $this->closingSettings($data->organization);
        $ana = $this->memberOf($data->organization, Role::Employee, 'Ana Alvarez');
        $x = $this->project($data->organization, 'Project X');
        $this->moved($ana->member, $x, $data->project, 8 * self::HOUR);
        $this->moved($ana->member, null, $data->project, 2 * self::HOUR);
        $this->moved($ana->member, $data->project, $x, self::HOUR);
        Passport::actingAs($data->owner);
        $this->deleteJson(route('api.v1.projects.destroy', [$data->organization->getKey(), $x->getKey()]))->assertNoContent();

        // Act: even the Owner, who sees every project
        $response = $this->review($data->organization, $data->owner, $data->project, '2027-02');

        // Assert
        $response->assertOk();
        $this->assertDatabaseMissing(Project::class, ['id' => $x->getKey()]);
        $this->assertSame([
            $this->line($ana, 'in', null, 2 * self::HOUR),
            $this->line($ana, 'in', null, 8 * self::HOUR, hidden: true),
            $this->line($ana, 'out', null, self::HOUR, hidden: true),
        ], $response->json('data.moves'));
        $this->assertStringNotContainsString($x->getKey(), (string) $response->getContent());
    }

    /**
     * @return array<string, array{string, string, string}> today, the reviewed month, the moment of the move
     */
    public static function lateEvenings(): array
    {
        return [
            'winter' => ['2027-03-10 10:00:00', '2027-02', '2027-03-05 23:30:00'],
            'summer' => ['2027-07-20 10:00:00', '2027-06', '2027-07-05 23:30:00'],
        ];
    }

    #[DataProvider('lateEvenings')]
    public function test_a_move_late_in_the_evening_utc_counts_on_the_next_day_in_madrid(
        string $today,
        string $month,
        string $atUtc,
    ): void {
        // Arrange
        Carbon::setTestNow($today);
        $data = $this->fixture();
        $this->closingSettings($data->organization);
        $ana = $this->memberOf($data->organization, Role::Employee, 'Ana Alvarez');
        $this->moved($ana->member, null, $data->project, self::HOUR, $month.'-01', $atUtc);

        // Act
        $response = $this->review($data->organization, $data->pm->user, $data->project, $month);

        // Assert
        $response->assertJsonPath('data.moves.0.date', Carbon::parse($atUtc, 'UTC')->addDay()->format('Y-m-d'));
    }

    public function test_moves_of_other_months_projects_and_organizations_never_appear(): void
    {
        // Arrange
        $data = $this->fixture();
        $this->closingSettings($data->organization);
        $ana = $this->memberOf($data->organization, Role::Employee, 'Ana Alvarez');
        $b = $this->project($data->organization, 'Project B');
        $c = $this->project($data->organization, 'Project C');
        $foreign = $this->createUserWithRole(Role::Owner);
        $this->moved($ana->member, $b, $data->project, self::HOUR, '2027-01-01');
        $this->moved($ana->member, $b, $c, self::HOUR);
        $this->moved($foreign->member, null, $this->project($foreign->organization, 'Elsewhere'), self::HOUR);

        // Act
        $response = $this->review($data->organization, $data->owner, $data->project, '2027-02');

        // Assert
        $response->assertOk();
        $this->assertSame([], $response->json('data.moves'));
    }

    public function test_hours_moved_during_the_review_show_on_the_project_they_left(): void
    {
        // Arrange: February is in review and Ana moves an entry of the project to a public one
        $data = $this->fixture();
        $this->closingSettings($data->organization);
        $ana = $this->memberOf($data->organization, Role::Employee, 'Ana Alvarez');
        $target = Project::factory()->forOrganization($data->organization)->isPublic()->create(['name' => 'Internal']);
        $entry = $this->workEntry($ana->member, $data->project, '2027-02-10 08:00:00', 2 * self::HOUR);
        $this->actingAs($ana->user, 'web');
        $this->postJson(route('profitability.me.months.move', [
            'organization' => $data->organization->getKey(),
            'month' => '2027-02',
        ], false), ['entry_ids' => [$entry->getKey()], 'project_id' => $target->getKey()])->assertNoContent();

        // Act
        $response = $this->review($data->organization, $data->pm->user, $data->project, '2027-02');

        // Assert
        $this->assertSame([], $response->json('data.people'));
        $this->assertSame(
            [$this->line($ana, 'out', null, 2 * self::HOUR, '2027-03-10', hidden: true)],
            $response->json('data.moves'),
        );
    }

    public function test_query_count_does_not_grow_with_people(): void
    {
        // Arrange: the current month, so closures and working time are read too
        $data = $this->fixture();
        $this->closingSettings($data->organization);
        $other = $this->project($data->organization, 'Project B');
        $addPeople = function (int $count) use ($data, $other): void {
            for ($i = 0; $i < $count; $i++) {
                $person = $this->memberOf($data->organization, Role::Employee);
                $this->workWeek($person->member, '2027-01-01', 40);
                $this->allocate($person->member, $data->project, '2027-03-01', 20);
                $this->workEntry($person->member, $data->project, '2027-03-02 08:00:00', self::HOUR);
                $this->closeMonth($person->member, '2027-03-01');
                $this->moved($person->member, $data->project, $other, self::HOUR, '2027-03-01');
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
        $this->assertCount(11, $response->json('data.moves'));
        $this->assertSame($withTwo, $withEleven);
    }

    public function test_a_person_without_minimum_is_marked_in_the_current_and_in_past_months(): void
    {
        // Arrange: Ana has no minimum; Ben stops having one on Monday 15 March
        $data = $this->fixture();
        $this->closingSettings($data->organization);
        $ana = $this->memberOf($data->organization, Role::Employee, 'Ana Alvarez');
        $this->workWeek($ana->member, '2027-01-01', 0)->update(['no_minimum' => true]);
        $ben = $this->memberOf($data->organization, Role::Employee, 'Ben Brook');
        $this->workWeek($ben->member, '2027-01-01', 40);
        $this->workWeek($ben->member, '2027-03-15', 0)->update(['no_minimum' => true]);
        foreach (['2027-02-01', '2027-03-01'] as $month) {
            $this->allocate($ana->member, $data->project, $month, 60);
            $this->allocate($ben->member, $data->project, $month, 10);
        }
        $this->workEntry($ana->member, $data->project, '2027-02-02 08:00:00', 2 * self::HOUR);
        $this->workEntry($ana->member, $data->project, '2027-03-02 08:00:00', 3 * self::HOUR);

        // Act
        $past = $this->review($data->organization, $data->pm->user, $data->project, '2027-02');
        $current = $this->review($data->organization, $data->pm->user, $data->project, '2027-03');

        // Assert
        $past->assertOk();
        $this->assertSame([
            $this->row($ana, 60 * self::HOUR, 2 * self::HOUR, noMinimum: true),
            $this->row($ben, 10 * self::HOUR, 0),
        ], $past->json('data.people'));
        $current->assertOk();
        $this->assertSame([
            $this->row($ana, 60 * self::HOUR, 3 * self::HOUR, noMinimum: true),
            $this->row($ben, 10 * self::HOUR, 0, available: 80 * self::HOUR, elapsed: 56 * self::HOUR, noMinimum: true),
        ], $current->json('data.people'));
    }
}
