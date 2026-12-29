<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Enums\TimeEntryType;
use App\Microsoft365\Models\OutlookMeetingLink;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use App\Profitability\Closing\ClosedMonthGuard;
use App\Profitability\Closing\ClosingCalendar;
use App\Profitability\Closing\ClosingCopy;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Closing\MissingHours;
use App\Profitability\Closing\MonthState;
use App\Profitability\Closing\MoveHoursService;
use App\Profitability\Closing\MyMonthsService;
use App\Profitability\Closing\ProjectMoveRecorder;
use App\Profitability\Closing\SplitPermit;
use App\Profitability\Closing\SplitPlan;
use App\Profitability\Exceptions\ClosedMonthException;
use App\Profitability\Http\Controllers\MonthClosingController;
use App\Profitability\Http\Controllers\MoveHoursController;
use App\Profitability\Http\Requests\MoveHoursRequest;
use App\Profitability\Models\AbsenceProject;
use App\Profitability\Models\ClosingLength;
use App\Profitability\Models\ClosingSetting;
use App\Profitability\Models\MemberMonthClosure;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\Models\TimeEntryProjectMove;
use App\Profitability\ProfitabilityServiceProvider;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\LoggedHoursQuery;
use App\Profitability\TimeEntries\EnforceBillableOnBillableProject;
use App\Service\BillingContract;
use App\Service\DeletionService;
use App\Service\MemberService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Feature\Profitability\Support\InteractsWithClosing;
use Tests\TestCaseWithDatabase;

/**
 * "Move hours" (P-03, P-04, O-02, O-04): a person moves their own closed time, whole entries or part of
 * one, to another project; their total never changes and every change of project is recorded. Entries are
 * always created before anybody signs in, because the lock ignores writes without a user.
 *
 * January 2027 is in review from 8 February to 2 March, and Madrid is one hour ahead of UTC.
 */
#[CoversClass(MoveHoursController::class)]
#[CoversClass(MoveHoursService::class)]
#[CoversClass(MoveHoursRequest::class)]
#[CoversClass(ProjectMoveRecorder::class)]
#[CoversClass(SplitPermit::class)]
#[CoversClass(SplitPlan::class)]
#[CoversClass(ClosedMonthGuard::class)]
#[UsesClass(ClosingCalendar::class)]
#[UsesClass(ClosingSettings::class)]
#[UsesClass(ClosingCopy::class)]
#[UsesClass(MonthState::class)]
#[UsesClass(MonthClosingController::class)]
#[UsesClass(MyMonthsService::class)]
#[UsesClass(MissingHours::class)]
#[UsesClass(ClosedMonthException::class)]
#[UsesClass(AvailabilityService::class)]
#[UsesClass(LoggedHoursQuery::class)]
#[UsesClass(EnforceBillableOnBillableProject::class)]
#[UsesClass(AbsenceProject::class)]
#[UsesClass(ClosingSetting::class)]
#[UsesClass(ClosingLength::class)]
#[UsesClass(MemberMonthClosure::class)]
#[UsesClass(MemberWorkWeek::class)]
#[UsesClass(TimeEntryProjectMove::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class MoveHoursTest extends TestCaseWithDatabase
{
    use InteractsWithClosing;

    private const int HOUR = 3600;

    /** 10 February 2027: January is in its project review. */
    private const string IN_REVIEW = '2027-02-10 10:00:00';

    private const string CHANGED_MESSAGE = 'These entries changed meanwhile. Check the list and try again.';

    private const string REVIEW_ENDED_MESSAGE = 'The review of Jan 2027 ended on 2 Mar 2027. Ask an Owner or Admin to change it.';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::IN_REVIEW);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * A caller of that role in an organization with locks from January 2027 and two public projects.
     *
     * @return object{user: User, organization: Organization, member: Member, owner: User, ownerMember: Member, x: Project, y: Project}
     */
    private function fixture(Role $role = Role::Employee): object
    {
        $data = $this->createUserWithRole($role);
        $this->closingSettings($data->organization);

        return (object) [
            'user' => $data->user,
            'organization' => $data->organization,
            'member' => $data->member,
            'owner' => $data->owner,
            'ownerMember' => $data->ownerMember,
            'x' => $this->publicProject($data->organization, 'Project X'),
            'y' => $this->publicProject($data->organization, 'Project Y'),
        ];
    }

    private function publicProject(Organization $organization, string $name): Project
    {
        return Project::factory()->forOrganization($organization)->isPublic()->create(['name' => $name]);
    }

    /**
     * The web session of the /me routes. createUserWithRole associates the current organization of a
     * non-owner without saving it.
     */
    private function actAs(User $user): void
    {
        $user->save();
        $this->actingAs($user, 'web');
    }

    private function listEntries(Organization $organization, string $month = '2027-01'): TestResponse
    {
        return $this->getJson(route('profitability.me.months.entries', [
            'organization' => $organization->getKey(),
            'month' => $month,
        ], false));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function move(Organization $organization, array $body, string $month = '2027-01'): TestResponse
    {
        return $this->postJson(route('profitability.me.months.move', [
            'organization' => $organization->getKey(),
            'month' => $month,
        ], false), $body);
    }

    /**
     * The normal editor: the core update route, signed in as that user.
     *
     * @param  array<string, mixed>  $changes
     */
    private function edit(Organization $organization, User $user, TimeEntry $entry, array $changes): TestResponse
    {
        $user->save();
        Passport::actingAs($user);

        return $this->putJson(route('api.v1.time-entries.update', [$organization->getKey(), $entry->getKey()]), $changes);
    }

    private function fresh(TimeEntry $entry): TimeEntry
    {
        return TimeEntry::query()->findOrFail($entry->getKey());
    }

    private function secondsOn(Member $member, ?Project $project): int
    {
        return (int) TimeEntry::query()
            ->where('member_id', '=', $member->getKey())
            ->where('project_id', '=', $project?->getKey())
            ->whereNotNull('end')
            ->get()
            ->sum(static fn (TimeEntry $entry): int => (int) $entry->getDuration()?->totalSeconds);
    }

    public function test_the_entries_of_a_month_come_with_the_projects_they_can_go_to(): void
    {
        // Arrange
        $data = $this->fixture();
        $this->workWeek($data->member, '2027-01-01', 40);
        $private = Project::factory()->forOrganization($data->organization)->addMember($data->member)->create(['name' => 'Private of mine']);
        Project::factory()->forOrganization($data->organization)->create(['name' => 'Private of others']);
        Project::factory()->forOrganization($data->organization)->isPublic()->archived()->create(['name' => 'Archived']);
        $absence = $this->absenceProject($data->organization);
        $absence->is_public = true;
        $absence->save();
        $task = Task::factory()->forProject($data->y)->forOrganization($data->organization)->create(['name' => 'Workshop']);
        Task::factory()->forProject($data->y)->forOrganization($data->organization)->isDone()->create(['name' => 'Done']);

        $later = $this->workEntry($data->member, null, '2027-01-12 08:00:00', 6 * self::HOUR);
        $first = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR, ['description' => 'Kickoff']);
        // None of these can be moved: absence, a break, a running timer, another month, another person
        $this->workEntry($data->member, $absence, '2027-01-13 08:00:00', 8 * self::HOUR);
        $this->workEntry($data->member, null, '2027-01-14 12:00:00', self::HOUR, ['type' => TimeEntryType::Break]);
        $this->workEntry($data->member, null, '2027-01-15 08:00:00', self::HOUR, ['end' => null]);
        $this->workEntry($data->member, $data->x, '2027-02-01 08:00:00', self::HOUR);
        $this->workEntry($data->ownerMember, $data->x, '2027-01-11 08:00:00', self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->listEntries($data->organization);

        // Assert
        $response->assertOk()
            ->assertJsonPath('data.month', '2027-01-01')
            ->assertJsonPath('data.state', 'review')
            ->assertJsonPath('data.review_ends_on', '2027-03-02')
            ->assertJsonPath('data.recorded_seconds', 14 * self::HOUR)
            ->assertJsonPath('data.available_seconds', 168 * self::HOUR)
            ->assertJsonPath('data.logged_seconds', 8 * self::HOUR)
            ->assertJsonPath('meta.today', '2027-02-10');
        $this->assertSame([
            [
                'id' => $first->getKey(),
                'date' => '2027-01-11',
                'description' => 'Kickoff',
                'project' => ['id' => $data->x->getKey(), 'name' => 'Project X', 'color' => $data->x->color],
                'seconds' => 8 * self::HOUR,
            ],
            ['id' => $later->getKey(), 'date' => '2027-01-12', 'description' => '', 'project' => null, 'seconds' => 6 * self::HOUR],
        ], $response->json('data.entries'));
        $this->assertSame([
            ['id' => $private->getKey(), 'name' => 'Private of mine', 'color' => $private->color, 'tasks' => []],
            ['id' => $data->x->getKey(), 'name' => 'Project X', 'color' => $data->x->color, 'tasks' => []],
            ['id' => $data->y->getKey(), 'name' => 'Project Y', 'color' => $data->y->color, 'tasks' => [
                ['id' => $task->getKey(), 'name' => 'Workshop'],
            ]],
        ], $response->json('data.targets'));
    }

    public function test_two_entries_move_to_another_project_and_the_total_stays(): void
    {
        // Arrange
        $data = $this->fixture();
        $first = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $second = $this->workEntry($data->member, $data->x, '2027-01-12 08:00:00', 12 * self::HOUR);
        $this->workEntry($data->member, $data->x, '2027-01-13 08:00:00', 4 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->move($data->organization, [
            'entry_ids' => [$first->getKey(), $second->getKey()],
            'project_id' => $data->y->getKey(),
        ]);

        // Assert
        $response->assertNoContent();
        $this->assertSame(4 * self::HOUR, $this->secondsOn($data->member, $data->x));
        $this->assertSame(20 * self::HOUR, $this->secondsOn($data->member, $data->y));
        $this->assertSame(4 * self::HOUR, Project::query()->findOrFail($data->x->getKey())->spent_time);
        $this->assertSame(20 * self::HOUR, Project::query()->findOrFail($data->y->getKey())->spent_time);
        $this->assertDatabaseCount(TimeEntry::class, 3);
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 2);
        foreach ([[$first, 8], [$second, 12]] as [$entry, $hours]) {
            $this->assertDatabaseHas(TimeEntryProjectMove::class, [
                'organization_id' => $data->organization->getKey(),
                'member_id' => $data->member->getKey(),
                'month' => '2027-01-01',
                'time_entry_id' => $entry->getKey(),
                'from_project_id' => $data->x->getKey(),
                'to_project_id' => $data->y->getKey(),
                'seconds' => $hours * self::HOUR,
                'moved_by_user_id' => $data->user->getKey(),
            ]);
        }
    }

    public function test_a_month_of_very_many_entries_moves_in_one_request(): void
    {
        // Arrange: 501 entries of a quarter of an hour, copied from the first one
        $data = $this->fixture();
        $start = Carbon::parse('2027-01-04 08:00:00', 'UTC');
        $row = $this->fresh($this->workEntry($data->member, $data->x, $start->format('Y-m-d H:i:s'), 900))->getAttributes();
        $rows = [];
        for ($i = 1; $i <= 500; $i++) {
            $rows[] = [
                ...$row,
                'id' => (string) Str::uuid(),
                'start' => $start->copy()->addMinutes(30 * $i)->format('Y-m-d H:i:s'),
                'end' => $start->copy()->addMinutes(30 * $i + 15)->format('Y-m-d H:i:s'),
            ];
        }
        TimeEntry::query()->insert($rows);
        $this->actAs($data->user);

        // Act
        $response = $this->move($data->organization, [
            'entry_ids' => [$row['id'], ...array_column($rows, 'id')],
            'project_id' => $data->y->getKey(),
        ]);

        // Assert
        $response->assertNoContent();
        $this->assertSame(0, $this->secondsOn($data->member, $data->x));
        $this->assertSame(501 * 900, $this->secondsOn($data->member, $data->y));
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 501);
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: int}> now, closed by the person, move rows
     */
    public static function changeableStates(): array
    {
        return [
            'open' => ['2027-02-03 10:00:00', false, 0],
            'closed by the person' => ['2027-02-03 10:00:00', true, 1],
            'review' => [self::IN_REVIEW, false, 1],
        ];
    }

    #[DataProvider('changeableStates')]
    public function test_hours_move_until_the_review_ends(string $now, bool $closed, int $moves): void
    {
        // Arrange
        Carbon::setTestNow($now);
        $data = $this->fixture();
        if ($closed) {
            $this->closeMonth($data->member, '2027-01-01');
        }
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->move($data->organization, ['entry_ids' => [$entry->getKey()], 'project_id' => $data->y->getKey()]);

        // Assert
        $response->assertNoContent();
        $this->assertSame($data->y->getKey(), $this->fresh($entry)->project_id);
        $this->assertDatabaseCount(TimeEntryProjectMove::class, $moves);
    }

    public function test_after_the_review_nothing_can_be_moved(): void
    {
        // Arrange
        Carbon::setTestNow('2027-03-03 10:00:00');
        $data = $this->fixture();
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->move($data->organization, ['entry_ids' => [$entry->getKey()], 'project_id' => $data->y->getKey()]);

        // Assert
        $response->assertStatus(422)->assertJsonPath('errors.month', [self::REVIEW_ENDED_MESSAGE]);
        $this->assertSame($data->x->getKey(), $this->fresh($entry)->project_id);
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 0);
        $this->listEntries($data->organization)->assertOk()->assertJsonPath('data.state', 'final');
    }

    public function test_a_month_without_a_lock_or_in_the_future_is_not_found(): void
    {
        // Arrange
        $data = $this->fixture();
        $this->actAs($data->user);

        // Act + Assert: decided before the body, which is empty here and would answer 422
        foreach (['2026-12', '2027-03'] as $month) {
            $this->listEntries($data->organization, $month)->assertNotFound();
            $this->move($data->organization, [], $month)->assertNotFound();
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unmovableEntries(): array
    {
        return [
            'an unknown id' => ['unknown'],
            'another person\'s entry' => ['another person'],
            'a running timer' => ['running'],
            'an entry of another month' => ['other month'],
            'time on an absence project' => ['absence'],
            'a break' => ['break'],
        ];
    }

    #[DataProvider('unmovableEntries')]
    public function test_an_entry_that_cannot_be_moved_refuses_the_whole_request(string $case): void
    {
        // Arrange
        $data = $this->fixture();
        $good = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $badId = match ($case) {
            'unknown' => '00000000-0000-4000-8000-000000000000',
            'another person' => $this->workEntry($data->ownerMember, $data->x, '2027-01-12 08:00:00', self::HOUR)->getKey(),
            'running' => $this->workEntry($data->member, $data->x, '2027-01-12 08:00:00', self::HOUR, ['end' => null])->getKey(),
            'other month' => $this->workEntry($data->member, $data->x, '2027-02-01 08:00:00', self::HOUR)->getKey(),
            'absence' => $this->workEntry($data->member, $this->absenceProject($data->organization), '2027-01-12 08:00:00', self::HOUR)->getKey(),
            'break' => $this->workEntry($data->member, null, '2027-01-12 08:00:00', self::HOUR, ['type' => TimeEntryType::Break])->getKey(),
            default => $this->fail('Unknown case '.$case),
        };
        $this->actAs($data->user);

        // Act
        $response = $this->move($data->organization, [
            'entry_ids' => [$good->getKey(), $badId],
            'project_id' => $data->y->getKey(),
        ]);

        // Assert
        $response->assertStatus(422)->assertJsonPath('errors.entry_ids', [self::CHANGED_MESSAGE]);
        $this->assertSame($data->x->getKey(), $this->fresh($good)->project_id);
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 0);
    }

    public function test_an_entry_already_on_the_target_refuses_the_whole_request(): void
    {
        // Arrange
        $data = $this->fixture();
        $onX = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $onY = $this->workEntry($data->member, $data->y, '2027-01-12 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->move($data->organization, [
            'entry_ids' => [$onX->getKey(), $onY->getKey()],
            'project_id' => $data->y->getKey(),
        ]);

        // Assert
        $response->assertStatus(422)->assertJsonPath('errors.project_id', [
            'Some of these hours are already on Project Y. Choose another project or clear them.',
        ]);
        $this->assertSame($data->x->getKey(), $this->fresh($onX)->project_id);
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 0);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unusableTargets(): array
    {
        return [
            'an absence project' => ['absence'],
            'an archived project' => ['archived'],
            'a project of another organization' => ['foreign'],
            'a private project of others' => ['private'],
        ];
    }

    #[DataProvider('unusableTargets')]
    public function test_a_project_the_person_cannot_use_is_refused(string $case): void
    {
        // Arrange
        $data = $this->fixture();
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $factory = Project::factory()->forOrganization($data->organization);
        switch ($case) {
            case 'absence':
                $target = $this->absenceProject($data->organization);
                $target->is_public = true;
                $target->save();
                break;
            case 'archived':
                $target = $factory->isPublic()->archived()->create();
                break;
            case 'foreign':
                $target = Project::factory()->isPublic()->create();
                break;
            default:
                $target = $factory->isPrivate()->create();
        }
        $this->actAs($data->user);

        // Act
        $response = $this->move($data->organization, ['entry_ids' => [$entry->getKey()], 'project_id' => $target->getKey()]);

        // Assert
        $response->assertStatus(422)->assertJsonPath('errors.project_id', ['The selected project id is invalid.']);
        $this->assertSame($data->x->getKey(), $this->fresh($entry)->project_id);
    }

    public function test_a_task_must_belong_to_the_target_project(): void
    {
        // Arrange
        $data = $this->fixture();
        $private = Project::factory()->forOrganization($data->organization)->addMember($data->member)->create();
        $taskOfX = Task::factory()->forProject($data->x)->forOrganization($data->organization)->create();
        $taskOfPrivate = Task::factory()->forProject($private)->forOrganization($data->organization)->create();
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR, ['task_id' => $taskOfX->getKey()]);
        $this->actAs($data->user);

        // Act + Assert
        $this->move($data->organization, [
            'entry_ids' => [$entry->getKey()],
            'project_id' => $data->y->getKey(),
            'task_id' => $taskOfX->getKey(),
        ])->assertStatus(422)->assertJsonPath('errors.task_id', ['The selected task id is invalid.']);
        $this->assertSame($data->x->getKey(), $this->fresh($entry)->project_id);

        $this->move($data->organization, [
            'entry_ids' => [$entry->getKey()],
            'project_id' => $private->getKey(),
            'task_id' => $taskOfPrivate->getKey(),
        ])->assertNoContent();
        $this->assertSame($private->getKey(), $this->fresh($entry)->project_id);
        $this->assertSame($taskOfPrivate->getKey(), $this->fresh($entry)->task_id);
    }

    public function test_time_without_a_project_can_get_one(): void
    {
        // Arrange
        $data = $this->fixture();
        $entry = $this->workEntry($data->member, null, '2027-01-11 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->move($data->organization, ['entry_ids' => [$entry->getKey()], 'project_id' => $data->y->getKey()]);

        // Assert
        $response->assertNoContent();
        $this->assertSame($data->y->getKey(), $this->fresh($entry)->project_id);
        $this->assertDatabaseHas(TimeEntryProjectMove::class, [
            'time_entry_id' => $entry->getKey(),
            'from_project_id' => null,
            'to_project_id' => $data->y->getKey(),
        ]);
    }

    public function test_billable_and_the_rate_follow_the_target_project(): void
    {
        // Arrange
        $data = $this->fixture();
        $client = Project::factory()->forOrganization($data->organization)->isPublic()->billable(10000)->create();
        $internal = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', self::HOUR);
        $billed = $this->workEntry($data->member, $client, '2027-01-12 08:00:00', self::HOUR, ['billable' => true, 'billable_rate' => 10000]);
        $this->actAs($data->user);

        // Act + Assert
        $this->move($data->organization, ['entry_ids' => [$internal->getKey()], 'project_id' => $client->getKey()])->assertNoContent();
        $this->assertTrue($this->fresh($internal)->billable);
        $this->assertSame(10000, $this->fresh($internal)->billable_rate);

        $this->move($data->organization, ['entry_ids' => [$billed->getKey()], 'project_id' => $data->y->getKey()])->assertNoContent();
        $this->assertFalse($this->fresh($billed)->billable);
        $this->assertNull($this->fresh($billed)->billable_rate);
    }

    public function test_without_billable_rates_a_move_never_sets_billable(): void
    {
        // Arrange: set before any request, the controller is kept between the requests of a test. Only this
        // answer is replaced: a web route also asks the contract for what the page shares (the goal limit)
        $this->partialMock(BillingContract::class, function (MockInterface $mock): void {
            $mock->shouldReceive('canUseBillableRates')->andReturn(false);
        });
        $data = $this->fixture();
        $client = Project::factory()->forOrganization($data->organization)->isPublic()->billable(10000)->create();
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->move($data->organization, ['entry_ids' => [$entry->getKey()], 'project_id' => $client->getKey()]);

        // Assert
        $response->assertNoContent();
        $this->assertFalse($this->fresh($entry)->billable);
        $this->assertNull($this->fresh($entry)->billable_rate);
    }

    public function test_a_project_change_in_the_normal_editor_is_recorded(): void
    {
        // Arrange
        $data = $this->fixture();
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);

        // Act: the person, then the Owner
        $this->edit($data->organization, $data->user, $entry, ['project_id' => $data->y->getKey()])->assertOk();
        $this->edit($data->organization, $data->owner, $entry, ['project_id' => $data->x->getKey()])->assertOk();

        // Assert
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 2);
        $this->assertDatabaseHas(TimeEntryProjectMove::class, [
            'from_project_id' => $data->x->getKey(),
            'to_project_id' => $data->y->getKey(),
            'seconds' => 8 * self::HOUR,
            'moved_by_user_id' => $data->user->getKey(),
        ]);
        $this->assertDatabaseHas(TimeEntryProjectMove::class, [
            'member_id' => $data->member->getKey(),
            'from_project_id' => $data->y->getKey(),
            'to_project_id' => $data->x->getKey(),
            'moved_by_user_id' => $data->owner->getKey(),
        ]);
    }

    public function test_stopping_a_timer_with_another_project_is_not_a_move(): void
    {
        // Arrange: a timer of January, still running on X during the review
        $data = $this->fixture();
        $timer = $this->workEntry($data->member, $data->x, '2027-01-29 08:00:00', self::HOUR, ['end' => null]);

        // Act + Assert: the stop is no move
        $this->edit($data->organization, $data->user, $timer, [
            'end' => '2027-01-29T16:00:00Z',
            'project_id' => $data->y->getKey(),
        ])->assertOk();
        $this->assertSame($data->y->getKey(), $this->fresh($timer)->project_id);
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 0);

        // Act + Assert: from then on they are finished hours, also when their end changes too
        $this->edit($data->organization, $data->owner, $timer, [
            'end' => '2027-01-29T15:00:00Z',
            'project_id' => $data->x->getKey(),
        ])->assertOk();
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 1);
        $this->assertDatabaseHas(TimeEntryProjectMove::class, [
            'from_project_id' => $data->y->getKey(),
            'to_project_id' => $data->x->getKey(),
            'seconds' => 7 * self::HOUR,
        ]);
    }

    /**
     * The person moves one entry in review, leaves (core makes the member a placeholder) and that member is
     * merged: by an Owner into a colleague, or by core when the person joins again with the same email.
     *
     * @return array<string, array{0: bool}>
     */
    public static function waysToMerge(): array
    {
        return [
            'by an Owner' => [false],
            'when the person joins again' => [true],
        ];
    }

    #[DataProvider('waysToMerge')]
    public function test_the_record_of_a_move_follows_the_entry_when_the_member_is_merged(bool $joinsAgain): void
    {
        // Arrange
        $data = $this->fixture();
        $colleague = $this->memberOf($data->organization, Role::Employee);
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);
        $this->move($data->organization, ['entry_ids' => [$entry->getKey()], 'project_id' => $data->y->getKey()])->assertNoContent();
        Passport::actingAs($data->owner);
        $this->postJson(route('api.v1.members.make-placeholder', [$data->organization->getKey(), $data->member->getKey()]))->assertNoContent();

        // Act
        if ($joinsAgain) {
            $target = app(MemberService::class)->addMember(User::query()->findOrFail($data->user->getKey()), $data->organization, Role::Employee);
        } else {
            $target = $colleague->member;
            $this->postJson(route('api.v1.members.merge-into', [$data->organization->getKey(), $data->member->getKey()]), [
                'member_id' => $target->getKey(),
            ])->assertNoContent();
        }

        // Assert
        $this->assertDatabaseMissing(Member::class, ['id' => $data->member->getKey()]);
        $this->assertSame($target->getKey(), $this->fresh($entry)->member_id);
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 1);
        $this->assertDatabaseHas(TimeEntryProjectMove::class, [
            'organization_id' => $data->organization->getKey(),
            'member_id' => $target->getKey(),
            'month' => '2027-01-01',
            'time_entry_id' => $entry->getKey(),
            'from_project_id' => $data->x->getKey(),
            'to_project_id' => $data->y->getKey(),
            'seconds' => 8 * self::HOUR,
        ]);
    }

    /**
     * @return array<string, array{0: bool, 1: int}> the organization or only the member, records that stay
     */
    public static function deletions(): array
    {
        return [
            'the member with their time' => [false, 1],
            'the organization' => [true, 0],
        ];
    }

    #[DataProvider('deletions')]
    public function test_a_deletion_takes_the_records_of_the_person_and_no_others(bool $organization, int $left): void
    {
        // Arrange: the person and a colleague each moved one entry
        $data = $this->fixture();
        $colleague = $this->memberOf($data->organization, Role::Employee);
        // Both entries exist before the first request: a signed-in person can not add time to a month in review
        $entries = array_map(
            fn (object $person): TimeEntry => $this->workEntry($person->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR),
            [$data, $colleague],
        );
        foreach ([$data, $colleague] as $index => $person) {
            $entry = $entries[$index];
            $this->edit($data->organization, $person->user, $entry, ['project_id' => $data->y->getKey()])->assertOk();
        }
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 2);

        // Act
        if ($organization) {
            app(DeletionService::class)->deleteOrganization($data->organization);
        } else {
            Passport::actingAs($data->owner);
            $this->deleteJson(route('api.v1.members.destroy', [
                'organization' => $data->organization->getKey(),
                'member' => $data->member->getKey(),
                'delete_related' => 'true',
            ]))->assertNoContent();
        }

        // Assert
        $this->assertDatabaseMissing(Member::class, ['id' => $data->member->getKey()]);
        $this->assertDatabaseCount(TimeEntryProjectMove::class, $left);
        $this->assertSame($left, TimeEntryProjectMove::query()->where('member_id', '=', $colleague->member->getKey())->count());
    }

    public function test_a_project_change_in_an_open_month_is_not_recorded(): void
    {
        // Arrange
        Carbon::setTestNow('2027-02-03 10:00:00');
        $data = $this->fixture();
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);

        // Act
        $response = $this->edit($data->organization, $data->user, $entry, ['project_id' => $data->y->getKey()]);

        // Assert
        $response->assertOk();
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 0);
    }

    /**
     * @return array<string, array{0: bool, 1: bool}> with tags, imported
     */
    public static function splitEntries(): array
    {
        return [
            'without tags' => [false, false],
            'tagged and imported' => [true, true],
        ];
    }

    #[DataProvider('splitEntries')]
    public function test_moving_part_of_an_entry_leaves_two_consecutive_entries(bool $tagged, bool $imported): void
    {
        // Arrange
        $data = $this->fixture();
        $client = Project::factory()->forOrganization($data->organization)->isPublic()->billable(10000)->create();
        $tags = $tagged ? [Tag::factory()->forOrganization($data->organization)->create()->getKey()] : null;
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR, [
            'description' => 'Workshop',
            'tags' => $tags,
            'is_imported' => $imported,
        ]);
        OutlookMeetingLink::query()->create([
            'user_id' => $data->member->user_id,
            'graph_id' => 'workshop',
            'time_entry_id' => $entry->getKey(),
            'meeting_starts_at' => '2027-01-11 08:00:00',
            'meeting_ends_at' => '2027-01-11 16:00:00',
        ]);
        $this->actAs($data->user);

        // Act
        $response = $this->move($data->organization, [
            'entry_ids' => [$entry->getKey()],
            'project_id' => $client->getKey(),
            'seconds' => 2 * self::HOUR,
        ]);

        // Assert: the old entry keeps its project and its meeting, shortened at the end
        $response->assertNoContent();
        $this->assertDatabaseCount(TimeEntry::class, 2);
        $kept = $this->fresh($entry);
        $moved = TimeEntry::query()->where('project_id', '=', $client->getKey())->sole();
        $this->assertSame($data->x->getKey(), $kept->project_id);
        $this->assertSame(
            ['2027-01-11 08:00:00', '2027-01-11 14:00:00', '2027-01-11 14:00:00', '2027-01-11 16:00:00'],
            array_map(static fn (?Carbon $time): ?string => $time?->utc()->format('Y-m-d H:i:s'), [$kept->start, $kept->end, $moved->start, $moved->end]),
        );
        $this->assertSame($entry->getKey(), OutlookMeetingLink::query()->sole()->time_entry_id);
        foreach ([$kept, $moved] as $piece) {
            $this->assertSame('Workshop', $piece->description);
            $this->assertSame($tags, $piece->tags);
            $this->assertSame(TimeEntryType::Work, $piece->type);
            $this->assertSame($data->member->getKey(), $piece->member_id);
            $this->assertSame($data->user->getKey(), $piece->user_id);
            $this->assertSame($data->organization->getKey(), $piece->organization_id);
            $this->assertSame($imported, $piece->is_imported);
        }
        $this->assertTrue($moved->billable);
        $this->assertSame(10000, $moved->billable_rate);
        $this->assertFalse($kept->billable);
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 1);
        $this->assertDatabaseHas(TimeEntryProjectMove::class, [
            'time_entry_id' => $moved->getKey(),
            'from_project_id' => $data->x->getKey(),
            'to_project_id' => $client->getKey(),
            'seconds' => 2 * self::HOUR,
            'moved_by_user_id' => $data->user->getKey(),
        ]);
    }

    public function test_the_head_moves_when_the_tail_would_start_in_the_next_month(): void
    {
        // Arrange: 20:00 on 31 January to 04:00 on 1 February in Madrid
        $data = $this->fixture();
        $entry = $this->workEntry($data->member, $data->x, '2027-01-31 19:00:00', 8 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->move($data->organization, [
            'entry_ids' => [$entry->getKey()],
            'project_id' => $data->y->getKey(),
            'seconds' => 2 * self::HOUR,
        ]);

        // Assert
        $response->assertNoContent();
        $kept = $this->fresh($entry);
        $moved = TimeEntry::query()->where('project_id', '=', $data->y->getKey())->sole();
        $this->assertSame('2027-01-31 21:00:00', $kept->start->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2027-02-01 03:00:00', $kept->end?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-31 19:00:00', $moved->start->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-31 21:00:00', $moved->end?->utc()->format('Y-m-d H:i:s'));
    }

    public function test_a_split_that_would_reach_the_next_month_is_refused(): void
    {
        // Arrange: 23:00 on 31 January to 04:00 on 1 February in Madrid
        $data = $this->fixture();
        $entry = $this->workEntry($data->member, $data->x, '2027-01-31 22:00:00', 5 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->move($data->organization, [
            'entry_ids' => [$entry->getKey()],
            'project_id' => $data->y->getKey(),
            'seconds' => 2 * self::HOUR,
        ]);

        // Assert
        $response->assertStatus(422)->assertJsonPath('errors.seconds', ['This entry crosses the end of the month. Move it whole.']);
        $this->assertDatabaseCount(TimeEntry::class, 1);
        $this->assertSame($data->x->getKey(), $this->fresh($entry)->project_id);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function outOfRange(): array
    {
        return [
            'less than a quarter of an hour' => [899],
            'more than the entry' => [8 * self::HOUR + 1],
        ];
    }

    #[DataProvider('outOfRange')]
    public function test_a_part_outside_the_entry_is_refused(int $seconds): void
    {
        // Arrange
        $data = $this->fixture();
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->move($data->organization, [
            'entry_ids' => [$entry->getKey()],
            'project_id' => $data->y->getKey(),
            'seconds' => $seconds,
        ]);

        // Assert
        $response->assertStatus(422)->assertJsonPath('errors.seconds', ['Enter between 0.25 h and 8 h.']);
        $this->assertDatabaseCount(TimeEntry::class, 1);
        $this->assertSame($data->x->getKey(), $this->fresh($entry)->project_id);
    }

    public function test_the_whole_duration_moves_the_entry_and_several_entries_take_no_part(): void
    {
        // Arrange
        $data = $this->fixture();
        $first = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $second = $this->workEntry($data->member, $data->x, '2027-01-12 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);

        // Act + Assert
        $this->move($data->organization, [
            'entry_ids' => [$first->getKey(), $second->getKey()],
            'project_id' => $data->y->getKey(),
            'seconds' => self::HOUR,
        ])->assertStatus(422)->assertJsonValidationErrors(['seconds']);
        $this->move($data->organization, [
            'entry_ids' => [$first->getKey()],
            'project_id' => $data->y->getKey(),
            'seconds' => 8 * self::HOUR,
        ])->assertNoContent();
        $this->assertDatabaseCount(TimeEntry::class, 2);
        $this->assertSame($data->y->getKey(), $this->fresh($first)->project_id);
    }

    public function test_a_second_part_is_judged_on_what_is_left(): void
    {
        // Arrange
        $data = $this->fixture();
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);
        $body = ['entry_ids' => [$entry->getKey()], 'project_id' => $data->y->getKey(), 'seconds' => 5 * self::HOUR];

        // Act + Assert
        $this->move($data->organization, $body)->assertNoContent();
        $this->move($data->organization, $body)
            ->assertStatus(422)
            ->assertJsonPath('errors.seconds', ['Enter between 0.25 h and 3 h.']);
        $this->assertSame(3 * self::HOUR, $this->secondsOn($data->member, $data->x));
        $this->assertSame(5 * self::HOUR, $this->secondsOn($data->member, $data->y));
    }

    public function test_after_a_split_the_person_still_cannot_resize_the_entry(): void
    {
        // Arrange
        $data = $this->fixture();
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);
        $this->move($data->organization, [
            'entry_ids' => [$entry->getKey()],
            'project_id' => $data->y->getKey(),
            'seconds' => 2 * self::HOUR,
        ])->assertNoContent();

        // Act
        $response = $this->edit($data->organization, $data->user, $entry, [
            'start' => '2027-01-11T08:00:00Z',
            'end' => '2027-01-11T13:00:00Z',
        ]);

        // Assert
        $response->assertStatus(400)->assertJsonPath('key', 'time_entry_month_closed');
        $this->assertSame('2027-01-11 14:00:00', $this->fresh($entry)->end?->utc()->format('Y-m-d H:i:s'));
    }

    public function test_a_split_permit_covers_one_object_with_exactly_those_times(): void
    {
        // Arrange
        $data = $this->fixture();
        $id = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR)->getKey();
        $this->actAs($data->user);
        $permit = app(SplitPermit::class);
        $entry = TimeEntry::query()->findOrFail($id);
        $start = $entry->start->copy();
        $end = $start->copy()->addHours(6);
        $permit->allow($entry, $start, $end);
        $refused = function (TimeEntry $changed): bool {
            try {
                $changed->save();
            } catch (ClosedMonthException) {
                return true;
            }

            return false;
        };

        // Act + Assert: another object of the same row, other times and another attribute stay refused
        $other = TimeEntry::query()->findOrFail($id);
        $other->end = $end->copy();
        $this->assertTrue($refused($other));
        $entry->end = $end->copy()->subHour();
        $this->assertTrue($refused($entry));
        $entry->end = $end->copy();
        $entry->description = 'Something else';
        $this->assertTrue($refused($entry));

        // Exactly what was allowed is written, and nothing once the permit is forgotten
        $entry->description = '';
        $this->assertFalse($refused($entry));
        $permit->forget($entry);
        $entry->end = $end->copy()->subHour();
        $this->assertTrue($refused($entry));
    }

    public function test_a_manager_cannot_move_the_hours_of_another_person(): void
    {
        // Arrange: the core Manager holds the same time entry permissions as Owner and Admin
        $data = $this->fixture();
        $manager = $this->memberOf($data->organization, Role::Manager);
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $this->actAs($manager->user);

        // Act + Assert: not here
        $this->move($data->organization, ['entry_ids' => [$entry->getKey()], 'project_id' => $data->y->getKey()])
            ->assertStatus(422)
            ->assertJsonPath('errors.entry_ids', [self::CHANGED_MESSAGE]);
        $this->assertSame($data->x->getKey(), $this->fresh($entry)->project_id);

        // Act + Assert: and not in the normal editor
        $this->edit($data->organization, $manager->user, $entry, ['project_id' => $data->y->getKey()])
            ->assertStatus(400)
            ->assertJsonPath('key', 'time_entry_month_closed')
            ->assertJsonPath('message', 'Jan 2027 is closed for this person. Ask them to move the hours, or ask an Owner or Admin.');
        $this->assertSame($data->x->getKey(), $this->fresh($entry)->project_id);
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 0);
    }

    /**
     * @return array<string, array{0: Role}>
     */
    public static function exemptRoles(): array
    {
        return [
            'owner' => [Role::Owner],
            'admin' => [Role::Admin],
        ];
    }

    #[DataProvider('exemptRoles')]
    public function test_owner_and_admin_move_like_anybody_and_use_the_editor_after_the_review(Role $role): void
    {
        // Arrange
        $data = $this->fixture($role);
        $first = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $second = $this->workEntry($data->member, $data->x, '2027-01-12 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);

        // Act + Assert: in review
        $this->move($data->organization, ['entry_ids' => [$first->getKey()], 'project_id' => $data->y->getKey()])
            ->assertNoContent();
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 1);

        // Act + Assert: in final, not here but in the normal editor, which records it
        Carbon::setTestNow('2027-03-03 10:00:00');
        $this->move($data->organization, ['entry_ids' => [$second->getKey()], 'project_id' => $data->y->getKey()])
            ->assertStatus(422)
            ->assertJsonPath('errors.month', [self::REVIEW_ENDED_MESSAGE]);
        $this->assertSame($data->x->getKey(), $this->fresh($second)->project_id);
        $this->edit($data->organization, $data->user, $second, ['project_id' => $data->y->getKey()])->assertOk();
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 2);
        $this->assertDatabaseHas(TimeEntryProjectMove::class, [
            'time_entry_id' => $second->getKey(),
            'from_project_id' => $data->x->getKey(),
            'to_project_id' => $data->y->getKey(),
            'moved_by_user_id' => $data->user->getKey(),
        ]);
    }

    public function test_the_same_move_sent_twice_is_recorded_once(): void
    {
        // Arrange
        $data = $this->fixture();
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);
        $body = ['entry_ids' => [$entry->getKey()], 'project_id' => $data->y->getKey()];

        // Act + Assert
        $this->move($data->organization, $body)->assertNoContent();
        $this->move($data->organization, $body)->assertStatus(422)->assertJsonValidationErrors(['project_id']);
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 1);
    }

    public function test_moving_back_restores_the_figures_and_keeps_both_records(): void
    {
        // Arrange
        $data = $this->fixture();
        $entry = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);
        $before = $this->snapshot($data->member);

        // Act
        $this->move($data->organization, ['entry_ids' => [$entry->getKey()], 'project_id' => $data->y->getKey()])
            ->assertNoContent();
        $this->move($data->organization, ['entry_ids' => [$entry->getKey()], 'project_id' => $data->x->getKey()])
            ->assertNoContent();

        // Assert
        $this->assertSame($before, $this->snapshot($data->member));
        $this->assertDatabaseCount(TimeEntryProjectMove::class, 2);
        $this->assertDatabaseHas(TimeEntryProjectMove::class, [
            'from_project_id' => $data->y->getKey(),
            'to_project_id' => $data->x->getKey(),
            'seconds' => 8 * self::HOUR,
        ]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function kindsOfMove(): array
    {
        return [
            'several whole entries' => ['whole'],
            'the end of an entry' => ['tail'],
            'the start of an entry at the end of the month' => ['head'],
            'part of an entry without a project' => ['no project'],
        ];
    }

    #[DataProvider('kindsOfMove')]
    public function test_no_move_changes_the_total_or_the_covered_time(string $kind): void
    {
        // Arrange: four hours on X that stay, plus what moves
        $data = $this->fixture();
        $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 4 * self::HOUR);
        $x = $data->x->getKey();
        $y = $data->y->getKey();
        [$entries, $seconds, $expected] = match ($kind) {
            'whole' => [
                [
                    $this->workEntry($data->member, $data->x, '2027-01-12 08:00:00', 8 * self::HOUR),
                    $this->workEntry($data->member, $data->x, '2027-01-13 08:00:00', 3 * self::HOUR),
                ],
                null,
                [$x => 4 * self::HOUR, $y => 11 * self::HOUR],
            ],
            'tail' => [
                [$this->workEntry($data->member, $data->x, '2027-01-12 08:00:00', 8 * self::HOUR)],
                2 * self::HOUR,
                [$x => 10 * self::HOUR, $y => 2 * self::HOUR],
            ],
            'head' => [
                [$this->workEntry($data->member, $data->x, '2027-01-31 19:00:00', 8 * self::HOUR)],
                2 * self::HOUR,
                [$x => 10 * self::HOUR, $y => 2 * self::HOUR],
            ],
            'no project' => [
                [$this->workEntry($data->member, null, '2027-01-12 08:00:00', 6 * self::HOUR)],
                5400,
                [$x => 4 * self::HOUR, $y => 5400, 'none' => 6 * self::HOUR - 5400],
            ],
            default => $this->fail('Unknown kind '.$kind),
        };
        ksort($expected);
        $this->actAs($data->user);
        $before = $this->snapshot($data->member);

        // Act
        $this->move($data->organization, [
            'entry_ids' => array_map(static fn (TimeEntry $entry): string => $entry->id, $entries),
            'project_id' => $y,
            ...($seconds === null ? [] : ['seconds' => $seconds]),
        ])->assertNoContent();

        // Assert
        $after = $this->snapshot($data->member);
        $this->assertSame($before['total'], $after['total']);
        $this->assertSame($before['first_start'], $after['first_start']);
        $this->assertSame($before['last_end'], $after['last_end']);
        $this->assertSame($expected, $after['projects']);
    }

    public function test_missing_hours_fall_only_when_time_without_a_project_gets_one(): void
    {
        // Arrange: January 2027 has 168 h at 40 h a week
        $data = $this->fixture();
        $this->workWeek($data->member, '2027-01-01', 40);
        $onX = $this->workEntry($data->member, $data->x, '2027-01-11 08:00:00', 8 * self::HOUR);
        $loose = $this->workEntry($data->member, null, '2027-01-12 08:00:00', 6 * self::HOUR);
        $this->actAs($data->user);
        $missing = fn (): mixed => $this->getJson(route('profitability.me.months.show', [
            'organization' => $data->organization->getKey(),
            'month' => '2027-01',
        ], false))->assertOk()->json('data.missing_seconds');
        $this->assertSame(160 * self::HOUR, $missing());

        // Act + Assert: between two projects nothing changes
        $this->move($data->organization, ['entry_ids' => [$onX->getKey()], 'project_id' => $data->y->getKey()])
            ->assertNoContent();
        $this->assertSame(160 * self::HOUR, $missing());

        // Act + Assert: part of the loose time, then the rest of it
        $this->move($data->organization, [
            'entry_ids' => [$loose->getKey()],
            'project_id' => $data->y->getKey(),
            'seconds' => 2 * self::HOUR,
        ])->assertNoContent();
        $this->assertSame(158 * self::HOUR, $missing());
        $this->move($data->organization, ['entry_ids' => [$loose->getKey()], 'project_id' => $data->y->getKey()])
            ->assertNoContent();
        $this->assertSame(154 * self::HOUR, $missing());
    }

    /**
     * What a move must not change, and the seconds per project, of the person's January.
     *
     * @return array{total: int, first_start: int, last_end: int, projects: array<string, int>}
     */
    private function snapshot(Member $member): array
    {
        $entries = TimeEntry::query()
            ->where('member_id', '=', $member->getKey())
            ->where('start', '>=', '2026-12-31 23:00:00')
            ->where('start', '<', '2027-01-31 23:00:00')
            ->whereNotNull('end')
            ->get();

        $projects = [];
        foreach ($entries as $entry) {
            $key = $entry->project_id ?? 'none';
            $projects[$key] = ($projects[$key] ?? 0) + (int) $entry->getDuration()?->totalSeconds;
        }
        ksort($projects);

        return [
            'total' => array_sum($projects),
            'first_start' => (int) $entries->min(static fn (TimeEntry $entry): int => $entry->start->getTimestamp()),
            'last_end' => (int) $entries->max(static fn (TimeEntry $entry): int => (int) $entry->end?->getTimestamp()),
            'projects' => $projects,
        ];
    }
}
