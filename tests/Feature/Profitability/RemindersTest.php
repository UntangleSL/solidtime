<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Microsoft365\Models\OutlookMeeting;
use App\Models\Client;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Profitability\Http\Controllers\RemindersController;
use App\Profitability\Models\ClientAccountManager;
use App\Profitability\Models\ContractPeriodMonth;
use App\Profitability\Models\HrSync;
use App\Profitability\Models\ProjectContract;
use App\Profitability\Models\ProjectManager;
use App\Profitability\Periods\PeriodMaterializer;
use App\Profitability\Reminders\PersonalReminders;
use App\Profitability\Reminders\ProjectReminders;
use App\Profitability\Reminders\Reminder;
use App\Profitability\Reminders\ReminderCopy;
use App\Profitability\Reminders\ReminderService;
use App\Profitability\Reminders\SetupReminders;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Feature\Microsoft365\Support\InteractsWithGraphFixtures;
use Tests\Feature\Microsoft365\Support\InteractsWithMicrosoft365;
use Tests\Feature\Profitability\Support\InteractsWithClosing;
use Tests\TestCaseWithDatabase;

/**
 * What each person finds in Notifications (R-01 to R-04). The day is Wednesday 10 March 2027 unless a test
 * moves it: last week is 1 to 7 March, and February closed on 7 March.
 */
#[CoversClass(RemindersController::class)]
#[CoversClass(ReminderService::class)]
#[CoversClass(PersonalReminders::class)]
#[CoversClass(ProjectReminders::class)]
#[CoversClass(SetupReminders::class)]
#[CoversClass(ReminderCopy::class)]
#[CoversClass(Reminder::class)]
class RemindersTest extends TestCaseWithDatabase
{
    use InteractsWithClosing;
    use InteractsWithGraphFixtures;
    use InteractsWithMicrosoft365;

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
     * An organization with month closing on, and an employee of 40 h a week.
     *
     * @return object{organization: Organization, owner: User, ownerMember: Member, user: User, member: Member, project: Project}
     */
    private function team(): object
    {
        $data = $this->createUserWithRole(Role::Owner);
        $this->closingSettings($data->organization);
        $employee = $this->memberOf($data->organization, Role::Employee);
        $this->workWeek($employee->member, '2027-01-01', 40);

        return (object) [
            'organization' => $data->organization,
            'owner' => $data->user,
            'ownerMember' => $data->member,
            'user' => $employee->user,
            'member' => $employee->member,
            'project' => Project::factory()->forOrganization($data->organization)->create(['name' => 'Internal', 'is_billable' => false]),
        ];
    }

    /**
     * @return list<array{kind: string, title: string, detail: string, action: string, url: string}>
     */
    private function remindersOf(User $user, Organization $organization): array
    {
        $this->actingAs($user, 'web');

        return $this->getJson(route('profitability.me.reminders', ['organization' => $organization->getKey()], false))
            ->assertOk()
            ->json('data');
    }

    /**
     * @param  list<array{kind: string, title: string, detail: string, action: string, url: string}>  $items
     * @return list<string>
     */
    private function kinds(array $items): array
    {
        return array_column($items, 'kind');
    }

    private function meeting(User $user, string $startsAt, bool $dismissed = false): OutlookMeeting
    {
        $start = Carbon::parse($startsAt, 'UTC');
        $meeting = new OutlookMeeting;
        $meeting->forceFill([
            'user_id' => $user->getKey(),
            'graph_id' => 'graph-'.$startsAt.($dismissed ? '-d' : ''),
            'event_type' => 'singleInstance',
            'subject' => 'Confidential merger',
            'starts_at' => $start,
            'ends_at' => $start->copy()->addHour(),
            'is_organizer' => false,
            'is_online_meeting' => false,
            'last_seen_at' => Carbon::now(),
            'dismissed_at' => $dismissed ? Carbon::now() : null,
        ])->save();

        return $meeting;
    }

    /**
     * A billable project of a client under a monthly contract of 40 h from March 2027, planned evenly.
     */
    private function contracted(Organization $organization, ?string $endsOn = null, string $name = 'Alpha'): Project
    {
        $client = Client::factory()->forOrganization($organization)->create();
        $project = Project::factory()->forOrganization($organization)->forClient($client)->billable()->create(['name' => $name]);
        $contract = ProjectContract::query()->create([
            'organization_id' => $organization->getKey(),
            'project_id' => $project->getKey(),
            'service' => 'SEO retainer',
            'schedule' => 'monthly',
            'starts_on' => '2027-03-01',
            'ends_on' => $endsOn,
            'amount_cents' => 300000,
            'budget_seconds' => 40 * self::HOUR,
        ]);
        app(PeriodMaterializer::class)->ensureThrough($contract, CarbonImmutable::parse('2027-03-10', 'UTC'));

        return $project;
    }

    private function manage(Project $project, Member $member): void
    {
        $row = new ProjectManager(['project_id' => $project->getKey(), 'member_id' => $member->getKey()]);
        $row->organization_id = $project->organization_id;
        $row->save();
    }

    private function accountFor(Project $project, Member $member): void
    {
        $row = new ClientAccountManager(['client_id' => $project->client_id, 'member_id' => $member->getKey()]);
        $row->organization_id = $project->organization_id;
        $row->save();
    }

    public function test_missing_hours_of_last_week_and_they_leave_when_logged(): void
    {
        $team = $this->team();
        $this->workEntry($team->member, $team->project, '2027-03-01 08:00:00', 30 * self::HOUR);

        $items = $this->remindersOf($team->user, $team->organization);

        $this->assertSame([[
            'kind' => 'missing_hours',
            'title' => '10 h missing last week',
            'detail' => '1 Mar 2027 to 7 Mar 2027',
            'action' => 'Log hours',
            'url' => url('calendar').'?date=2027-03-01',
        ]], $items);

        $this->workEntry($team->member, $team->project, '2027-03-04 08:00:00', 10 * self::HOUR);
        $this->assertSame([], $this->remindersOf($team->user, $team->organization));
    }

    public function test_days_of_a_month_that_can_no_longer_change_are_left_out(): void
    {
        // Last week is 29 March to 4 April; March closed yesterday, so only 1 and 2 April count
        Carbon::setTestNow('2027-04-08 10:00:00');
        $team = $this->team();

        $items = $this->remindersOf($team->user, $team->organization);

        $this->assertSame(['missing_hours'], $this->kinds($items));
        $this->assertSame('16 h missing last week', $items[0]['title']);
        $this->assertSame('1 Apr 2027 to 4 Apr 2027', $items[0]['detail']);
    }

    public function test_an_ended_month_shows_until_the_person_closes_it(): void
    {
        Carbon::setTestNow('2027-03-05 10:00:00');
        $team = $this->team();
        $this->workEntry($team->member, $team->project, '2027-02-01 08:00:00', 120 * self::HOUR);
        $this->workEntry($team->member, $team->project, '2027-02-22 08:00:00', 40 * self::HOUR);

        $items = $this->remindersOf($team->user, $team->organization);
        $this->assertSame(['month'], $this->kinds($items));
        $this->assertSame('Feb 2027 closes on 7 Mar 2027', $items[0]['title']);
        $this->assertSame('Check your hours and close the month.', $items[0]['detail']);
        // Nobody expected hours of the Owner in February and they logged none
        $this->assertNotContains('month', $this->kinds($this->remindersOf($team->owner, $team->organization)));

        $this->closeMonth($team->member, '2027-02-01');
        $this->assertSame([], $this->remindersOf($team->user, $team->organization));
    }

    public function test_past_meetings_without_a_project_are_counted_and_never_named(): void
    {
        $team = $this->team();
        $this->configureMicrosoft365($team->organization);
        $this->workEntry($team->member, $team->project, '2027-03-01 08:00:00', 40 * self::HOUR);
        $this->meeting($team->user, '2027-03-02 09:00:00');
        $this->meeting($team->user, '2027-03-09 09:00:00');
        $this->meeting($team->user, '2027-03-03 09:00:00', dismissed: true);
        $this->meeting($team->user, '2027-02-26 09:00:00');
        $this->meeting($team->user, '2027-03-11 09:00:00');
        $this->meeting($team->owner, '2027-03-02 09:00:00');

        // Without a connected account the cached rows say nothing
        $this->assertSame([], $this->remindersOf($team->user, $team->organization));

        $this->connectedAccount($team->user);
        $items = $this->remindersOf($team->user, $team->organization);
        $this->assertSame(['meetings'], $this->kinds($items));
        $this->assertSame('2 meetings without a project', $items[0]['title']);
        $this->assertStringNotContainsString('merger', (string) json_encode($items));

        OutlookMeeting::query()->where('graph_id', '=', 'graph-2027-03-02 09:00:00')
            ->where('user_id', '=', $team->user->getKey())->update(['dismissed_at' => Carbon::now()]);
        $this->assertSame('1 meeting without a project', $this->remindersOf($team->user, $team->organization)[0]['title']);
    }

    public function test_people_without_minimum_hours_get_nothing_about_their_time(): void
    {
        Carbon::setTestNow('2027-03-05 10:00:00');
        $team = $this->team();
        DB::table('member_work_weeks')->where('member_id', '=', $team->member->getKey())->update(['no_minimum' => true]);
        $this->configureMicrosoft365($team->organization);
        $this->connectedAccount($team->user);
        $this->meeting($team->user, '2027-02-24 09:00:00');

        $this->assertSame([], $this->remindersOf($team->user, $team->organization));
    }

    public function test_a_project_over_its_hours_reaches_its_two_managers_once_and_nobody_else(): void
    {
        $team = $this->team();
        $this->workEntry($team->member, $team->project, '2027-03-01 08:00:00', 40 * self::HOUR);
        $project = $this->contracted($team->organization);
        $this->workEntry($team->member, $project, '2027-03-08 08:00:00', 45 * self::HOUR);
        $manager = $this->memberOf($team->organization, Role::Employee);
        $this->manage($project, $manager->member);
        $this->accountFor($project, $manager->member);
        $account = $this->memberOf($team->organization, Role::Employee);
        $this->accountFor($project, $account->member);
        $this->allocate($team->member, $project, '2027-03-01', 40);

        $both = $this->remindersOf($manager->user, $team->organization);
        $this->assertSame(['project_over'], $this->kinds($both));
        $this->assertSame('Alpha is 5 h over', $both[0]['title']);
        $this->assertSame('40 h sold for this period', $both[0]['detail']);
        $this->assertSame(route('projects.show', ['project' => $project->getKey()]), $both[0]['url']);
        $this->assertSame(['project_over'], $this->kinds($this->remindersOf($account->user, $team->organization)));
        $this->assertSame([], $this->remindersOf($team->user, $team->organization));
        // The role alone gives nothing: the Owner manages neither the project nor the client
        $this->assertNotContains('project_over', $this->kinds($this->remindersOf($team->owner, $team->organization)));
    }

    public function test_assigned_hours_that_do_not_match_the_plan_reach_only_the_project_manager(): void
    {
        $team = $this->team();
        $project = $this->contracted($team->organization);
        $manager = $this->memberOf($team->organization, Role::Employee);
        $this->manage($project, $manager->member);
        $account = $this->memberOf($team->organization, Role::Employee);
        $this->accountFor($project, $account->member);
        $this->allocate($team->member, $project, '2027-03-01', 25);

        $items = $this->remindersOf($manager->user, $team->organization);
        $this->assertSame(['plan_mismatch'], $this->kinds($items));
        $this->assertSame('25 h assigned of 40 h planned in Mar 2027', $items[0]['detail']);
        $this->assertSame([], $this->remindersOf($account->user, $team->organization));
    }

    public function test_a_month_planned_at_zero_only_matters_once_hours_are_logged(): void
    {
        $team = $this->team();
        $project = $this->contracted($team->organization);
        ContractPeriodMonth::query()->update(['planned_seconds' => 0]);
        $manager = $this->memberOf($team->organization, Role::Employee);
        $this->manage($project, $manager->member);

        $this->assertSame([], $this->remindersOf($manager->user, $team->organization));

        $this->workEntry($team->member, $project, '2027-03-08 08:00:00', 3 * self::HOUR);
        $items = $this->remindersOf($manager->user, $team->organization);
        $this->assertSame(['unplanned'], $this->kinds($items));
        $this->assertSame('3 h already logged this month', $items[0]['detail']);
    }

    public function test_a_contract_that_ends_within_thirty_days_reaches_the_account_manager(): void
    {
        $team = $this->team();
        $soon = $this->contracted($team->organization, '2027-04-09', 'Soon');
        $later = $this->contracted($team->organization, '2027-04-10', 'Later');
        $account = $this->memberOf($team->organization, Role::Employee);
        $this->accountFor($soon, $account->member);
        $this->accountFor($later, $account->member);

        $items = $this->remindersOf($account->user, $team->organization);

        $this->assertSame(['contract_ends'], $this->kinds($items));
        $this->assertSame('The contract of Soon ends on 9 Apr 2027', $items[0]['title']);
    }

    public function test_the_end_of_a_review_reaches_project_managers_in_its_last_days(): void
    {
        $team = $this->team();
        $project = $this->contracted($team->organization);
        $manager = $this->memberOf($team->organization, Role::Employee);
        $this->manage($project, $manager->member);
        $this->allocate($team->member, $project, '2027-03-01', 40);

        // The review of February ends on 30 March
        Carbon::setTestNow('2027-03-24 10:00:00');
        $this->assertSame([], $this->remindersOf($manager->user, $team->organization));
        Carbon::setTestNow('2027-03-25 10:00:00');
        $items = $this->remindersOf($manager->user, $team->organization);
        $this->assertSame(['review'], $this->kinds($items));
        $this->assertSame('The review of Feb 2027 ends on 30 Mar 2027', $items[0]['title']);
    }

    public function test_owner_and_admin_see_what_is_missing_in_the_configuration(): void
    {
        $team = $this->team();
        $this->contracted($team->organization);
        $admin = $this->memberOf($team->organization, Role::Admin);

        $items = $this->remindersOf($admin->user, $team->organization);

        $this->assertSame(['people', 'managers'], $this->kinds($items));
        // The Owner and the Admin; the employee has a working week
        $this->assertSame('2 people without a working week', $items[0]['title']);
        $this->assertSame('1 project without a manager', $items[1]['title']);
        $this->assertSame($items, $this->remindersOf($team->owner, $team->organization));
    }

    public function test_the_hr_app_appears_after_three_hours_without_a_read(): void
    {
        $team = $this->team();
        $this->configureMicrosoft365($team->organization);
        Config::set('hr.url', 'https://hr.example.test');
        Config::set('hr.token', 'secret-key');
        $sync = new HrSync;
        $sync->forceFill([
            'organization_id' => $team->organization->getKey(),
            'enabled_at' => Carbon::now()->subDay(),
            'last_success_at' => Carbon::now()->subHours(2),
        ])->save();

        $this->assertNotContains('hr', $this->kinds($this->remindersOf($team->owner, $team->organization)));

        $sync->forceFill(['last_success_at' => Carbon::now()->subHours(4)])->save();
        $this->assertContains('hr', $this->kinds($this->remindersOf($team->owner, $team->organization)));
    }

    public function test_an_outsider_gets_a_plain_404_and_the_page_opens_for_a_member(): void
    {
        $team = $this->team();
        $other = $this->createUserWithRole(Role::Owner);

        $this->actingAs($other->user, 'web');
        $this->getJson(route('profitability.me.reminders', ['organization' => $team->organization->getKey()], false))->assertNotFound();

        $this->actingAs($team->user, 'web');
        $this->get('/notifications')->assertOk();
    }
}
