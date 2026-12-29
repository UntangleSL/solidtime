<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Microsoft365\Auth\MicrosoftUserProvisioner;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Profitability\Console\SyncHrCommand;
use App\Profitability\Hr\HrClient;
use App\Profitability\Hr\HrConfig;
use App\Profitability\Hr\HrException;
use App\Profitability\Hr\HrOwnership;
use App\Profitability\Hr\HrPersonData;
use App\Profitability\Hr\HrPlan;
use App\Profitability\Hr\HrPlanner;
use App\Profitability\Hr\HrPreview;
use App\Profitability\Hr\HrRules;
use App\Profitability\Hr\HrSnapshot;
use App\Profitability\Hr\HrSyncService;
use App\Profitability\Http\Controllers\DaysOffController;
use App\Profitability\Http\Controllers\HolidayCalendarsController;
use App\Profitability\Http\Controllers\HrSyncController;
use App\Profitability\Http\Controllers\PeopleSettingsController;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\HrPerson;
use App\Profitability\Models\HrSync;
use App\Profitability\Models\MemberDayOff;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\Models\MemberWorkWeek;
use App\Service\MemberService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Feature\Microsoft365\Support\InteractsWithMicrosoft365;
use Tests\TestCaseWithDatabase;

/**
 * The HR app connection (N-01 to N-08): what a sync leaves in solidtime, what a failure leaves, who may
 * run it, and that its data is read-only here.
 */
#[CoversClass(HrSyncService::class)]
#[CoversClass(HrSyncController::class)]
#[CoversClass(HrOwnership::class)]
#[CoversClass(HrPreview::class)]
#[CoversClass(HrPerson::class)]
#[CoversClass(HrSync::class)]
#[CoversClass(SyncHrCommand::class)]
#[UsesClass(HrClient::class)]
#[UsesClass(HrConfig::class)]
#[UsesClass(HrException::class)]
#[UsesClass(HrPersonData::class)]
#[UsesClass(HrPlan::class)]
#[UsesClass(HrPlanner::class)]
#[UsesClass(HrRules::class)]
#[UsesClass(HrSnapshot::class)]
#[UsesClass(MicrosoftUserProvisioner::class)]
#[UsesClass(DaysOffController::class)]
#[UsesClass(HolidayCalendarsController::class)]
#[UsesClass(PeopleSettingsController::class)]
class HrSyncTest extends TestCaseWithDatabase
{
    use InteractsWithMicrosoft365;

    /** @var array<string, list<array<string, mixed>>> what the faked HR app answers */
    private array $hr = [];

    private ?int $status = null;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-10 10:00:00');
        Mail::fake();
        Notification::fake();
        $this->hr = [
            'people' => [],
            'hours' => [],
            'calendars' => [['id' => 'hr-madrid', 'name' => 'Madrid', 'holidays' => [
                ['date' => '2027-01-06', 'description' => 'Reyes'],
                ['date' => '2027-05-03', 'description' => 'Comunidad'],
            ]]],
            'absences' => [],
        ];
        Http::fake(function ($request) {
            $resource = basename((string) parse_url($request->url(), PHP_URL_PATH));
            // The last list fails, so a partial write would show
            if ($this->status !== null && $resource === 'absences') {
                return Http::response(['error' => 'x'], $this->status);
            }

            return Http::response([$resource => $this->hr[$resource]]);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return object{user: User, organization: Organization, member: Member, owner: User, ownerMember: Member}
     */
    private function connected(Role $role = Role::Owner): object
    {
        $data = $this->createUserWithRole($role);
        $data->user->save();
        $this->configureMicrosoft365($data->organization);
        Config::set('hr.url', 'https://hr.example.test');
        Config::set('hr.token', 'secret-key');

        return $data;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function person(string $id, string $email, array $values = []): void
    {
        $this->hr['people'][] = [
            'id' => $id, 'name' => 'Person '.$id, 'email' => $email, 'contractType' => 'employee', 'active' => true,
            'entryDate' => null, 'contractDate' => null, 'exitDate' => null, 'calendarId' => 'hr-madrid', ...$values,
        ];
    }

    private function hours(string $id, float $hours, string $from): void
    {
        $this->hr['hours'][] = ['personId' => $id, 'weeklyHours' => $hours, 'validFrom' => $from];
    }

    private function absence(string $id, string $start, string $end): void
    {
        $this->hr['absences'][] = ['id' => 'a'.count($this->hr['absences']), 'personId' => $id, 'startDate' => $start, 'endDate' => $end];
    }

    private function sync(Organization $organization): HrPreview
    {
        return app(HrSyncService::class)->sync($organization);
    }

    private function newMember(Organization $organization, string $email, Role $role = Role::Employee): Member
    {
        $user = User::factory()->create(['email' => $email]);
        $user->currentOrganization()->associate($organization);
        $user->save();

        return Member::factory()->forUser($user)->forOrganization($organization)->role($role)->create();
    }

    /**
     * @return list<array{string, int, bool, int|null, bool}>
     */
    private function weeks(Member $member): array
    {
        return MemberWorkWeek::query()->where('member_id', '=', $member->getKey())->orderBy('effective_from')->get()
            ->map(fn (MemberWorkWeek $week): array => [
                $week->effective_from->format('Y-m-d'), $week->weekly_seconds, $week->no_minimum, $week->chargeability_target_percent, $week->from_hr,
            ])->values()->all();
    }

    /**
     * @return list<string>
     */
    private function daysOff(Member $member): array
    {
        return MemberDayOff::query()->where('member_id', '=', $member->getKey())->orderBy('starts_on')->get()
            ->map(fn (MemberDayOff $row): string => $row->starts_on->format('Y-m-d').' '.$row->ends_on->format('Y-m-d').($row->from_hr ? ' hr' : ''))
            ->values()->all();
    }

    private function routeFor(string $name, Organization $organization, mixed ...$parameters): string
    {
        return route($name, ['organization' => $organization->getKey(), ...$parameters], false);
    }

    public function test_a_new_person_gets_hours_calendar_and_days_off_and_signs_in_as_that_user(): void
    {
        // Arrange
        $data = $this->connected();
        $this->person('p1', 'ada@example.test');
        $this->hours('p1', 37.5, '2027-01-01');
        $this->absence('p1', '2027-08-02', '2027-08-10');
        $this->absence('p1', '2027-08-05', '2027-08-14');

        // Act
        $this->sync($data->organization);

        // Assert
        $user = User::query()->where('email', '=', 'ada@example.test')->firstOrFail();
        $member = Member::query()->where('user_id', '=', $user->getKey())->firstOrFail();
        $this->assertSame(Role::Employee->value, $member->role);
        $this->assertNull($user->password);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame([['2027-01-01', 135000, false, null, true]], $this->weeks($member));
        $this->assertSame(['2027-08-02 2027-08-13 hr'], $this->daysOff($member));
        $calendar = HolidayCalendar::query()->where('hr_id', '=', 'hr-madrid')->firstOrFail();
        $this->assertSame($calendar->getKey(), MemberHolidayCalendar::query()->where('member_id', '=', $member->getKey())->firstOrFail()->calendar_id);
        $this->assertSame(2, CalendarHoliday::query()->where('calendar_id', '=', $calendar->getKey())->count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();

        // Act: the first sign-in with Microsoft
        $this->fakeMicrosoftGateway()->willReturn($this->microsoftIdentity());
        $this->get(route('microsoft.callback', ['code' => 'fake-code', 'state' => 'fake-state'], false));

        // Assert
        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, User::query()->where('email', '=', 'ada@example.test')->count());
    }

    public function test_a_second_sync_changes_nothing_and_later_changes_replace_the_old_data(): void
    {
        // Arrange
        $data = $this->connected();
        $member = $this->newMember($data->organization, 'ada@example.test', Role::Manager);
        $this->person('p1', 'ada@example.test');
        $this->hours('p1', 40, '2027-01-01');
        $this->absence('p1', '2027-08-02', '2027-08-06');
        $this->sync($data->organization);
        $ids = [MemberWorkWeek::query()->pluck('id')->all(), MemberDayOff::query()->pluck('id')->all(), CalendarHoliday::query()->orderBy('date')->pluck('id')->all()];

        // Act
        $this->sync($data->organization);

        // Assert
        $this->assertSame($ids, [MemberWorkWeek::query()->pluck('id')->all(), MemberDayOff::query()->pluck('id')->all(), CalendarHoliday::query()->orderBy('date')->pluck('id')->all()]);

        // Act: hours go down in April, the vacation is cancelled, a holiday moves
        $this->hours('p1', 30, '2027-04-01');
        $this->hr['absences'] = [];
        $this->hr['calendars'][0]['holidays'][1]['date'] = '2027-05-04';
        $this->sync($data->organization);

        // Assert
        $this->assertSame([['2027-01-01', 144000, false, null, true], ['2027-04-01', 108000, false, null, true]], $this->weeks($member));
        $this->assertSame([], $this->daysOff($member));
        $this->assertSame(['2027-01-06', '2027-05-04'], CalendarHoliday::query()->orderBy('date')->get()->map(fn (CalendarHoliday $row): string => $row->date->format('Y-m-d'))->all());
        $this->assertSame(Role::Manager->value, $member->refresh()->role);
        $this->assertSame(1, HrPerson::query()->count());
    }

    public function test_what_was_typed_here_before_is_taken_over_without_losing_targets_or_other_years(): void
    {
        // Arrange
        $data = $this->connected();
        $member = $this->newMember($data->organization, 'ada@example.test');
        foreach ([['2026-01-01', 72000, 60], ['2027-02-01', 72000, 80]] as [$from, $seconds, $target]) {
            (new MemberWorkWeek)->forceFill([
                'organization_id' => $data->organization->getKey(), 'member_id' => $member->getKey(),
                'effective_from' => $from, 'weekly_seconds' => $seconds, 'chargeability_target_percent' => $target,
            ])->save();
        }
        (new MemberDayOff)->forceFill([
            'organization_id' => $data->organization->getKey(), 'member_id' => $member->getKey(), 'starts_on' => '2027-04-12', 'ends_on' => '2027-04-12',
        ])->save();
        $calendar = (new HolidayCalendar)->forceFill(['organization_id' => $data->organization->getKey(), 'name' => 'madrid']);
        $calendar->save();
        foreach (['2026-12-25', '2027-02-02'] as $date) {
            (new CalendarHoliday)->forceFill([
                'organization_id' => $data->organization->getKey(), 'calendar_id' => $calendar->getKey(), 'date' => $date, 'name' => 'Typed',
            ])->save();
        }
        $this->person('p1', 'ada@example.test');
        $this->hours('p1', 40, '2027-01-01');

        // Act
        $this->sync($data->organization);

        // Assert
        $this->assertSame([
            ['2026-01-01', 72000, false, 60, false],
            ['2027-01-01', 144000, false, 60, true],
            ['2027-02-01', 144000, false, 80, true],
        ], $this->weeks($member));
        $this->assertSame(['2027-04-12 2027-04-12'], $this->daysOff($member));
        $this->assertSame(['hr-madrid'], HolidayCalendar::query()->pluck('hr_id')->all());
        $this->assertSame(['2026-12-25', '2027-01-06', '2027-05-03'], CalendarHoliday::query()->orderBy('date')->get()->map(fn (CalendarHoliday $row): string => $row->date->format('Y-m-d'))->all());
    }

    public function test_an_intern_has_no_minimum_and_a_deactivated_member_is_left_alone(): void
    {
        // Arrange
        $data = $this->connected();
        $intern = $this->newMember($data->organization, 'intern@example.test');
        $former = $this->newMember($data->organization, 'former@example.test');
        $this->person('p1', 'intern@example.test', ['contractType' => 'intern', 'entryDate' => '2026-09-01']);
        $this->hours('p1', 30, '2026-09-01');
        $this->person('p2', 'former@example.test');
        $this->hours('p2', 40, '2026-09-01');
        $this->sync($data->organization);
        app(MemberService::class)->makeMemberToPlaceholder($former, false);
        $this->hours('p2', 20, '2027-02-01');
        $members = Member::query()->count();

        // Act
        $done = $this->sync($data->organization)->toArray();

        // Assert
        $this->assertSame([['2026-09-01', 108000, true, null, true]], $this->weeks($intern));
        $this->assertSame([['2026-09-01', 144000, false, null, true]], $this->weeks($former));
        $this->assertSame([['name' => 'Person p2', 'reason' => 'former']], $done['skipped']);
        $this->assertSame($members, Member::query()->count());
        $this->assertSame(Role::Placeholder->value, $former->refresh()->role);
    }

    public function test_a_failure_changes_nothing_and_stores_the_reason(): void
    {
        // Arrange
        $data = $this->connected();
        $member = $this->newMember($data->organization, 'ada@example.test');
        $this->person('p1', 'ada@example.test');
        $this->hours('p1', 40, '2027-01-01');
        $this->absence('p1', '2027-08-02', '2027-08-06');
        $this->sync($data->organization);
        $this->hr['hours'] = [];
        $this->person('p2', 'new@example.test');
        $this->status = 500;

        // Act
        $this->artisan('profitability:sync-hr')->expectsOutput('failed: unavailable')->assertExitCode(1);

        // Assert
        $this->assertSame([['2027-01-01', 144000, false, null, true]], $this->weeks($member));
        $this->assertSame(['2027-08-02 2027-08-06 hr'], $this->daysOff($member));
        $this->assertFalse(User::query()->where('email', '=', 'new@example.test')->exists());
        $state = HrSync::query()->firstOrFail();
        $this->assertSame('unavailable', $state->last_failure_reason);
        $this->assertNotNull($state->enabled_at);
    }

    public function test_the_hourly_run_waits_for_the_first_apply(): void
    {
        // Arrange
        $data = $this->connected();
        $this->person('p1', 'ada@example.test');

        // Act and assert
        $this->artisan('profitability:sync-hr')->expectsOutput('enabled: no')->assertExitCode(0);
        Http::assertNothingSent();
        $this->sync($data->organization);
        $this->artisan('profitability:sync-hr')->expectsOutput('new: 0, linked: 1, skipped: 0')->assertExitCode(0);
        Config::set('hr.token', '');
        $this->artisan('profitability:sync-hr')->expectsOutput('configured: no')->assertExitCode(0);
    }

    public function test_the_owner_previews_applies_and_reads_the_state(): void
    {
        // Arrange
        $data = $this->connected();
        $this->newMember($data->organization, 'known@example.test');
        $this->person('p1', 'new@example.test');
        $this->person('p2', 'known@example.test');
        $this->person('p3', 'other@elsewhere.test');
        $this->hours('p2', 40, '2027-01-01');
        $this->actingAs($data->user);
        $users = User::query()->count();

        // Act
        $preview = $this->postJson($this->routeFor('profitability.settings.hr.preview', $data->organization));

        // Assert: it says what would happen and writes nothing
        $preview->assertOk();
        $preview->assertJsonPath('data.new', [['name' => 'Person p1', 'email' => 'new@example.test']]);
        $preview->assertJsonPath('data.matched.0.member_email', 'known@example.test');
        $preview->assertJsonPath('data.skipped', [['name' => 'Person p3', 'reason' => 'domain']]);
        $preview->assertJsonPath('data.without_hours', ['Person p1']);
        $this->assertSame($users, User::query()->count());
        $this->assertSame(0, HrSync::query()->count() + HrPerson::query()->count() + MemberWorkWeek::query()->count());

        // Act
        $this->postJson($this->routeFor('profitability.settings.hr.sync', $data->organization))->assertOk();
        $state = $this->getJson($this->routeFor('profitability.settings.hr', $data->organization));

        // Assert
        $state->assertExactJson(['data' => [
            'configured' => true, 'host' => 'hr.example.test', 'enabled' => true,
            'last_success_at' => '2027-03-10T10:00:00Z', 'last_failure' => null,
        ]]);
        $this->assertStringNotContainsString('secret-key', (string) $state->getContent());

        // Act and assert: a failure answers its reason
        $this->status = 401;
        $this->postJson($this->routeFor('profitability.settings.hr.sync', $data->organization))->assertStatus(503)->assertExactJson(['reason' => 'key']);
        $this->getJson($this->routeFor('profitability.settings.hr', $data->organization))->assertJsonPath('data.last_failure.reason', 'key');
    }

    public function test_only_the_connected_organization_is_served(): void
    {
        $this->connected();
        $other = $this->createUserWithRole(Role::Owner);
        $this->actingAs($other->user);

        $this->getJson($this->routeFor('profitability.settings.hr', $other->organization))->assertJsonPath('data.configured', false);
        $this->postJson($this->routeFor('profitability.settings.hr.sync', $other->organization))->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_days_off_hours_and_calendar_of_a_linked_person_are_read_only_here(): void
    {
        // Arrange
        $data = $this->connected();
        $member = $this->newMember($data->organization, 'ada@example.test');
        $this->person('p1', 'ada@example.test');
        $this->hours('p1', 40, '2027-01-01');
        $this->absence('p1', '2027-08-02', '2027-08-06');
        $this->sync($data->organization);
        $dayOff = MemberDayOff::query()->firstOrFail();
        $week = MemberWorkWeek::query()->firstOrFail();
        $calendar = HolidayCalendar::query()->firstOrFail();
        $holiday = CalendarHoliday::query()->firstOrFail();
        $organization = $data->organization;

        // Act and assert: the person
        $this->actingAs($member->user);
        $mine = $this->getJson($this->routeFor('profitability.me.days_off', $organization))->assertOk();
        $mine->assertJsonPath('data.hr_url', 'https://hr.example.test');
        $mine->assertJsonPath('data.days_off.0.from_hr', true);
        $this->postJson($this->routeFor('profitability.me.days_off.store', $organization), ['starts_on' => '2027-06-01', 'ends_on' => '2027-06-01'])->assertJsonValidationErrors('starts_on');
        $this->deleteJson($this->routeFor('profitability.me.days_off.destroy', $organization, dayOff: $dayOff->getKey()))->assertStatus(422);

        // Act and assert: Owner
        $this->actingAs($data->user);
        $this->deleteJson($this->routeFor('profitability.settings.people.days_off.destroy', $organization, memberId: $member->getKey(), dayOff: $dayOff->getKey()))->assertStatus(422);
        $this->putJson($this->routeFor('profitability.settings.calendars.update', $organization, calendar: $calendar->getKey()), ['name' => 'Other'])->assertStatus(422);
        $this->deleteJson($this->routeFor('profitability.settings.calendars.destroy', $organization, calendar: $calendar->getKey()))->assertStatus(422);
        $this->postJson($this->routeFor('profitability.settings.calendars.holidays.store', $organization, calendar: $calendar->getKey()), ['date' => '2027-07-01', 'name' => 'X'])->assertStatus(422);
        $this->deleteJson($this->routeFor('profitability.settings.calendars.holidays.destroy', $organization, calendar: $calendar->getKey(), holiday: $holiday->getKey()))->assertStatus(422);
        $this->putJson($this->routeFor('profitability.settings.people.calendar', $organization, memberId: $member->getKey()), ['calendar_id' => null])->assertStatus(422);
        $this->deleteJson($this->routeFor('profitability.settings.people.work_weeks.destroy', $organization, memberId: $member->getKey(), week: $week->getKey()))->assertStatus(422);
        $this->assertSame(['2027-08-02 2027-08-06 hr'], $this->daysOff($member));
        $this->assertSame(2, CalendarHoliday::query()->count());

        // Act: the target is ours, the hours sent are ignored
        $store = $this->routeFor('profitability.settings.people.work_weeks.store', $organization, memberId: $member->getKey());
        $this->postJson($store, ['effective_from' => '2027-04-01', 'weekly_seconds' => 3600, 'target_percent' => 75])->assertCreated();
        $this->postJson($store, ['effective_from' => '2027-01-01', 'weekly_seconds' => 3600, 'target_percent' => 70])->assertCreated();
        $this->postJson($store, ['effective_from' => '2026-01-01', 'weekly_seconds' => 3600, 'target_percent' => 70])->assertJsonValidationErrors('effective_from');
        $this->sync($organization);

        // Assert
        $this->assertSame([['2027-01-01', 144000, false, 70, true], ['2027-04-01', 144000, false, 75, true]], $this->weeks($member));
    }
}
