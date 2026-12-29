<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Enums\TimeEntryType;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Profitability\Absence\AbsenceLoader;
use App\Profitability\Absence\AbsenceResolver;
use App\Profitability\Closing\ClosedMonthGuard;
use App\Profitability\Closing\ClosingCalendar;
use App\Profitability\Closing\ClosingCopy;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Closing\MissingHours;
use App\Profitability\Closing\MonthState;
use App\Profitability\Closing\MyMonthsService;
use App\Profitability\Exceptions\ClosedMonthException;
use App\Profitability\Http\Controllers\MonthClosingController;
use App\Profitability\Models\AbsenceProject;
use App\Profitability\Models\ClosingLength;
use App\Profitability\Models\ClosingSetting;
use App\Profitability\Models\MemberDayOff;
use App\Profitability\Models\MemberMonthClosure;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\ProfitabilityServiceProvider;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\AvailableHoursCalculator;
use App\Profitability\Reporting\ConsumptionQuery;
use App\Profitability\Reporting\LoggedHoursQuery;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Feature\Profitability\Support\InteractsWithClosing;
use Tests\TestCaseWithDatabase;

/**
 * A person's own months (D-03, D-06, P-05, O-02, O-05, O-10): the list and the detail with their missing
 * hours, closing early, reopening, the deadline and the refusals. Entries are always created before
 * anybody signs in, because the lock ignores writes without a user.
 *
 * January 2027 has 21 weekdays (168 h at 40 h a week), February 20 (160 h), March 23 (184 h).
 */
#[CoversClass(MonthClosingController::class)]
#[CoversClass(MyMonthsService::class)]
#[CoversClass(MissingHours::class)]
#[UsesClass(ClosedMonthGuard::class)]
#[UsesClass(ClosingCalendar::class)]
#[UsesClass(ClosingSettings::class)]
#[UsesClass(ClosingCopy::class)]
#[UsesClass(MonthState::class)]
#[UsesClass(ClosedMonthException::class)]
#[UsesClass(AvailabilityService::class)]
#[UsesClass(AvailableHoursCalculator::class)]
#[UsesClass(AbsenceLoader::class)]
#[UsesClass(AbsenceResolver::class)]
#[UsesClass(ConsumptionQuery::class)]
#[UsesClass(LoggedHoursQuery::class)]
#[UsesClass(AbsenceProject::class)]
#[UsesClass(ClosingSetting::class)]
#[UsesClass(ClosingLength::class)]
#[UsesClass(MemberDayOff::class)]
#[UsesClass(MemberMonthClosure::class)]
#[UsesClass(MemberWorkWeek::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class MonthClosingTest extends TestCaseWithDatabase
{
    use InteractsWithClosing;

    private const int HOUR = 3600;

    /** The last day to close January 2027. */
    private const string LAST_DAY = '2027-02-07 10:00:00';

    private const string DEADLINE_MESSAGE = 'The time to close or reopen Jan 2027 ended on 7 Feb 2027.';

    private const string TIMER_MESSAGE = 'Your timer is running. Stop it to close the month.';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::LAST_DAY);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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

    private function monthsUri(Organization $organization, string $suffix = ''): string
    {
        return route('profitability.me.months', ['organization' => $organization->getKey()], false).$suffix;
    }

    private function listMonths(Organization $organization): TestResponse
    {
        return $this->getJson($this->monthsUri($organization));
    }

    private function showMonth(Organization $organization, string $month): TestResponse
    {
        return $this->getJson($this->monthsUri($organization, '/'.$month));
    }

    private function close(Organization $organization, string $month): TestResponse
    {
        return $this->postJson($this->monthsUri($organization, '/'.$month.'/close'));
    }

    private function reopen(Organization $organization, string $month): TestResponse
    {
        return $this->deleteJson($this->monthsUri($organization, '/'.$month.'/close'));
    }

    /**
     * One hour on 15 January through the time entry API, as the person.
     *
     * @param  object{user: User, organization: Organization, member: Member}  $data
     */
    private function storeJanuaryEntry(object $data): TestResponse
    {
        Passport::actingAs($data->user);

        return $this->postJson(route('api.v1.time-entries.store', [$data->organization->getKey()]), [
            'member_id' => $data->member->getKey(),
            'billable' => false,
            'start' => '2027-01-15T09:00:00Z',
            'end' => '2027-01-15T10:00:00Z',
            'description' => '',
        ]);
    }

    public function test_a_person_closes_january_on_the_last_day_and_reopens_it(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $this->actAs($data->user);

        // Act + Assert: closing locks January at once
        $this->close($data->organization, '2027-01')->assertNoContent();
        $this->assertDatabaseHas(MemberMonthClosure::class, [
            'organization_id' => $data->organization->getKey(),
            'member_id' => $data->member->getKey(),
            'month' => '2027-01-01',
            'closed_by_user_id' => $data->user->getKey(),
        ]);
        $this->showMonth($data->organization, '2027-01')->assertOk()->assertJsonPath('data.state', 'closed');
        $this->storeJanuaryEntry($data)
            ->assertStatus(400)
            ->assertJsonPath('key', 'time_entry_month_closed');
        $this->assertDatabaseCount(TimeEntry::class, 0);

        // Act + Assert: reopening unlocks it
        $this->actAs($data->user);
        $this->reopen($data->organization, '2027-01')->assertNoContent();
        $this->assertDatabaseCount(MemberMonthClosure::class, 0);
        $this->showMonth($data->organization, '2027-01')->assertOk()->assertJsonPath('data.state', 'open');
        $this->storeJanuaryEntry($data)->assertStatus(201);
    }

    public function test_after_the_deadline_closing_and_reopening_answer_with_the_date(): void
    {
        // Arrange: one person closed January in time, then 8 February arrives
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $this->closeMonth($data->member, '2027-01-01');
        Carbon::setTestNow('2027-02-08 10:00:00');
        $this->actAs($data->user);

        // Act
        $close = $this->close($data->organization, '2027-01');
        $reopen = $this->reopen($data->organization, '2027-01');

        // Assert
        $close->assertStatus(422)->assertJsonPath('errors.month', [self::DEADLINE_MESSAGE]);
        $reopen->assertStatus(422)->assertJsonPath('errors.month', [self::DEADLINE_MESSAGE]);
        $this->assertDatabaseCount(MemberMonthClosure::class, 1);
    }

    public function test_the_deadline_ends_at_midnight_in_madrid(): void
    {
        // Arrange: 22:59 UTC on 7 February is 23:59 in Madrid
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $this->actAs($data->user);
        Carbon::setTestNow('2027-02-07 22:59:00');

        // Act
        $before = $this->close($data->organization, '2027-01');
        Carbon::setTestNow('2027-02-07 23:00:00');
        $after = $this->reopen($data->organization, '2027-01');

        // Assert
        $before->assertNoContent();
        $after->assertStatus(422)->assertJsonPath('errors.month', [self::DEADLINE_MESSAGE]);
        $this->assertDatabaseCount(MemberMonthClosure::class, 1);
    }

    public function test_closing_twice_and_reopening_an_open_month_change_nothing(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $this->actAs($data->user);

        // Act + Assert: reopening a month that is open
        $this->reopen($data->organization, '2027-01')->assertNoContent();
        $this->assertDatabaseCount(MemberMonthClosure::class, 0);

        // Act: closing, then closing again an hour later
        $this->close($data->organization, '2027-01')->assertNoContent();
        $closedAt = MemberMonthClosure::query()->sole()->closed_at;
        Carbon::setTestNow('2027-02-07 11:00:00');
        $this->close($data->organization, '2027-01')->assertNoContent();

        // Assert
        $this->assertDatabaseCount(MemberMonthClosure::class, 1);
        $this->assertTrue($closedAt->equalTo(MemberMonthClosure::query()->sole()->closed_at));
    }

    public function test_a_running_timer_refuses_only_the_close_of_the_month_it_started_in(): void
    {
        // Arrange: 23:30 UTC on 31 January is already February in Madrid
        Carbon::setTestNow('2027-02-03 10:00:00');
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        TimeEntry::factory()->forMember($data->member)
            ->start(Carbon::parse('2027-01-31 23:30:00', 'UTC'))
            ->active()
            ->create(['description' => '', 'billable' => false]);
        $this->actAs($data->user);

        // Act
        $february = $this->close($data->organization, '2027-02');
        $januaryDetail = $this->showMonth($data->organization, '2027-01');
        $februaryDetail = $this->showMonth($data->organization, '2027-02');
        $january = $this->close($data->organization, '2027-01');

        // Assert
        $february->assertStatus(422)->assertJsonPath('errors.month', [self::TIMER_MESSAGE]);
        $januaryDetail->assertOk()->assertJsonPath('data.timer_running', false);
        $februaryDetail->assertOk()->assertJsonPath('data.timer_running', true);
        $january->assertNoContent();
        $this->assertDatabaseCount(MemberMonthClosure::class, 1);
        $this->assertDatabaseHas(MemberMonthClosure::class, ['month' => '2027-01-01']);
    }

    public function test_months_that_can_not_be_acted_on_answer_not_found(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $this->actAs($data->user);

        // Act + Assert: the future, before the first locked month, and no month at all
        foreach (['2027-03', '2026-12', '2027-13', '2027-1', 'january'] as $month) {
            $this->showMonth($data->organization, $month)->assertNotFound();
            $this->close($data->organization, $month)->assertNotFound();
            $this->reopen($data->organization, $month)->assertNotFound();
        }
        $this->assertDatabaseCount(MemberMonthClosure::class, 0);
    }

    public function test_an_organization_without_closing_settings_has_no_months(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->actAs($data->user);

        // Act
        $list = $this->listMonths($data->organization);

        // Assert
        $list->assertOk();
        $this->assertSame(['ended' => [], 'current' => null], $list->json('data'));
        $this->showMonth($data->organization, '2027-01')->assertNotFound();
        $this->close($data->organization, '2027-01')->assertNotFound();
        $this->reopen($data->organization, '2027-01')->assertNotFound();
        $this->assertDatabaseCount(MemberMonthClosure::class, 0);
    }

    public function test_an_owner_closes_a_month_and_can_still_change_it(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->closingSettings($data->organization);
        $this->actAs($data->user);

        // Act
        $list = $this->listMonths($data->organization);
        $close = $this->close($data->organization, '2027-01');
        $detail = $this->showMonth($data->organization, '2027-01');
        $store = $this->storeJanuaryEntry($data);

        // Assert
        $list->assertOk()->assertJsonPath('meta.locks_apply', false);
        $close->assertNoContent();
        $detail->assertOk()->assertJsonPath('data.state', 'closed')->assertJsonPath('meta.locks_apply', false);
        $store->assertStatus(201);
    }

    public function test_the_list_shows_unclosed_months_first_then_months_in_review_and_the_current_one(): void
    {
        // Arrange: 1 March. January is in review, February is still open, March is running
        Carbon::setTestNow('2027-03-01 10:00:00');
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $this->workWeek($data->member, '2027-01-01', 40);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->workEntry($data->member, $project, '2027-01-04 08:00:00', 8 * self::HOUR);
        // Somebody else's closure is not the caller's
        $colleague = $this->memberOf($data->organization, Role::Employee);
        $this->closeMonth($colleague->member, '2027-02-01');
        $this->actAs($data->user);

        // Act
        $response = $this->listMonths($data->organization);

        // Assert
        $response->assertOk();
        $this->assertSame([
            [
                'month' => '2027-02-01',
                'state' => 'open',
                'closes_on' => '2027-03-07',
                'review_ends_on' => '2027-03-30',
                'available_seconds' => 160 * self::HOUR,
                'no_minimum' => false,
                'logged_seconds' => 0,
                'missing_seconds' => 160 * self::HOUR,
            ],
            [
                'month' => '2027-01-01',
                'state' => 'review',
                'closes_on' => '2027-02-07',
                'review_ends_on' => '2027-03-02',
                'available_seconds' => 168 * self::HOUR,
                'no_minimum' => false,
                'logged_seconds' => 8 * self::HOUR,
                'missing_seconds' => 160 * self::HOUR,
            ],
        ], $response->json('data.ended'));
        $this->assertSame([
            'month' => '2027-03-01',
            'state' => 'open',
            'closes_on' => '2027-04-07',
            'review_ends_on' => '2027-04-30',
            'available_seconds' => 184 * self::HOUR,
            'no_minimum' => false,
            'logged_seconds' => 0,
            'missing_seconds' => 184 * self::HOUR,
        ], $response->json('data.current'));
        $this->assertSame(['current_month' => '2027-03-01', 'today' => '2027-03-01', 'locks_apply' => true], $response->json('meta'));
    }

    public function test_the_detail_lists_the_entries_without_a_project_and_counts_them_as_missing(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $this->workWeek($data->member, '2027-01-01', 40);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->workEntry($data->member, $project, '2027-01-04 08:00:00', 8 * self::HOUR);
        $late = $this->workEntry($data->member, null, '2027-01-06 09:00:00', 1800);
        $early = $this->workEntry($data->member, null, '2027-01-05 09:00:00', 2 * self::HOUR, ['description' => 'Inbox']);
        // Already 1 January in Madrid
        $first = $this->workEntry($data->member, null, '2026-12-31 23:30:00', 600);
        // Not listed: February in Madrid, a break, an absence project, somebody else
        $this->workEntry($data->member, null, '2027-01-31 23:30:00', self::HOUR);
        $this->workEntry($data->member, null, '2027-01-07 09:00:00', self::HOUR, ['type' => TimeEntryType::Break]);
        $this->workEntry($data->member, $this->absenceProject($data->organization), '2027-01-08 08:00:00', 8 * self::HOUR);
        $colleague = $this->memberOf($data->organization, Role::Employee);
        $this->workEntry($colleague->member, null, '2027-01-05 09:00:00', self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->showMonth($data->organization, '2027-01');

        // Assert
        $response->assertOk();
        $this->assertSame([
            'seconds' => 600 + 2 * self::HOUR + 1800,
            'entries' => [
                ['id' => $first->getKey(), 'date' => '2027-01-01', 'description' => '', 'seconds' => 600],
                ['id' => $early->getKey(), 'date' => '2027-01-05', 'description' => 'Inbox', 'seconds' => 2 * self::HOUR],
                ['id' => $late->getKey(), 'date' => '2027-01-06', 'description' => '', 'seconds' => 1800],
            ],
        ], $response->json('data.without_project'));
        $response->assertJsonPath('data.month', '2027-01-01')
            ->assertJsonPath('data.available_seconds', 168 * self::HOUR)
            ->assertJsonPath('data.logged_seconds', 8 * self::HOUR)
            ->assertJsonPath('data.missing_seconds', 160 * self::HOUR)
            ->assertJsonPath('data.working_days_left', 0)
            ->assertJsonPath('data.timer_running', false)
            ->assertJsonPath('meta.locks_apply', true);
    }

    public function test_without_a_working_week_available_and_missing_hours_are_unknown(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->workEntry($data->member, $project, '2027-01-04 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $detail = $this->showMonth($data->organization, '2027-01');
        $current = $this->showMonth($data->organization, '2027-02');

        // Assert
        $detail->assertOk()->assertJsonPath('data.logged_seconds', 8 * self::HOUR);
        $this->assertNull($detail->json('data.available_seconds'));
        $this->assertNull($detail->json('data.missing_seconds'));
        $detail->assertJsonPath('data.no_minimum', false);
        $current->assertOk()->assertJsonPath('data.working_days_left', 0);
    }

    public function test_a_working_week_that_starts_mid_month_counts_from_its_date(): void
    {
        // Arrange: the ten weekdays from 18 January
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $this->workWeek($data->member, '2027-01-18', 40);
        $this->actAs($data->user);

        // Act
        $response = $this->showMonth($data->organization, '2027-01');

        // Assert
        $response->assertOk()
            ->assertJsonPath('data.available_seconds', 80 * self::HOUR)
            ->assertJsonPath('data.missing_seconds', 80 * self::HOUR);
    }

    public function test_the_current_month_counts_the_working_days_after_today(): void
    {
        // Arrange: Sunday 7 February, with 15 weekdays to come, one of them a day off
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $this->workWeek($data->member, '2027-01-01', 40);
        $dayOff = new MemberDayOff;
        $dayOff->forceFill([
            'organization_id' => $data->organization->getKey(),
            'member_id' => $data->member->getKey(),
            'starts_on' => '2027-02-08',
            'ends_on' => '2027-02-08',
        ])->save();
        $this->actAs($data->user);

        // Act
        $response = $this->showMonth($data->organization, '2027-02');

        // Assert
        $response->assertOk()->assertJsonPath('data.working_days_left', 14);
    }

    public function test_closing_creates_no_time_entry(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $this->workWeek($data->member, '2027-01-01', 40);
        $this->workEntry($data->member, null, '2027-01-05 09:00:00', self::HOUR);
        $this->actAs($data->user);

        // Act
        $this->close($data->organization, '2027-01')->assertNoContent();

        // Assert
        $this->assertDatabaseCount(TimeEntry::class, 1);
    }

    public function test_a_month_without_minimum_hours_has_nothing_missing_and_closes_like_any_other(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $this->workWeek($data->member, '2027-01-01', 0)->update(['no_minimum' => true, 'chargeability_target_percent' => null]);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->workEntry($data->member, $project, '2027-01-04 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $list = $this->listMonths($data->organization);
        $detail = $this->showMonth($data->organization, '2027-01');

        // Assert: the same dates as everybody
        $list->assertOk();
        $this->assertSame([[
            'month' => '2027-01-01',
            'state' => 'open',
            'closes_on' => '2027-02-07',
            'review_ends_on' => '2027-03-02',
            'available_seconds' => null,
            'no_minimum' => true,
            'logged_seconds' => 8 * self::HOUR,
            'missing_seconds' => null,
        ]], $list->json('data.ended'));
        $this->assertTrue($list->json('data.current.no_minimum'));
        $detail->assertOk()->assertJsonPath('data.no_minimum', true);
        $this->assertNull($detail->json('data.missing_seconds'));

        // Act + Assert: after the deadline January is locked and time is refused
        Carbon::setTestNow('2027-02-08 10:00:00');
        $this->actAs($data->user);
        $this->showMonth($data->organization, '2027-01')->assertOk()->assertJsonPath('data.state', 'review');
        $this->storeJanuaryEntry($data)
            ->assertStatus(400)
            ->assertJsonPath('key', 'time_entry_month_closed');
        $this->assertDatabaseCount(TimeEntry::class, 1);
    }
}
