<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Client;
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
use App\Profitability\Exceptions\ClosedMonthException;
use App\Profitability\Http\Middleware\AtomicBulkTimeEntries;
use App\Profitability\Models\AbsenceProject;
use App\Profitability\Models\ClosingLength;
use App\Profitability\Models\ClosingSetting;
use App\Profitability\Models\MemberMonthClosure;
use App\Profitability\ProfitabilityServiceProvider;
use App\Profitability\Reporting\LoggedHoursQuery;
use App\Profitability\TimeEntries\EnforceBillableOnBillableProject;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Feature\Profitability\Support\InteractsWithClosing;
use Tests\TestCaseWithDatabase;

/**
 * Closed time cannot be changed (D-03, P-02, P-04, P-08, P-09, O-08): who is locked, from when, and what
 * the refusal says, for every write path of the time entry API. Entries are always created before anybody
 * signs in, because the guard ignores writes without a user.
 */
#[CoversClass(ClosedMonthGuard::class)]
#[CoversClass(ClosingCalendar::class)]
#[CoversClass(ClosingSettings::class)]
#[CoversClass(ClosedMonthException::class)]
#[CoversClass(AtomicBulkTimeEntries::class)]
#[UsesClass(LoggedHoursQuery::class)]
#[UsesClass(EnforceBillableOnBillableProject::class)]
#[UsesClass(AbsenceProject::class)]
#[UsesClass(ClosingCopy::class)]
#[UsesClass(ClosingSetting::class)]
#[UsesClass(ClosingLength::class)]
#[UsesClass(MemberMonthClosure::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class ClosedMonthLockTest extends TestCaseWithDatabase
{
    use InteractsWithClosing;

    private const int HOUR = 3600;

    /** 10 February 2027: January is in its project review. */
    private const string IN_REVIEW = '2027-02-10 10:00:00';

    private const string MIGRATION = 'app/Profitability/database/migrations/2026_12_29_000001_create_profitability_closing_tables.php';

    private const string REVIEW_MESSAGE = 'Jan 2027 is closed. You can only move its hours to another project, from your Dashboard.';

    private const string CLOSED_MESSAGE = 'You closed Jan 2027. Reopen it on your Dashboard to change its time.';

    private const string FINAL_MESSAGE = 'Jan 2027 is final. Ask an Owner or Admin to change it.';

    private const string OTHER_PERSON_MESSAGE = 'Jan 2027 is closed for this person. Ask them to move the hours, or ask an Owner or Admin.';

    private const string BULK_MESSAGE = 'Nothing was changed: some of this time is in Jan 2027, which is closed. Leave it out and try again.';

    private const string NEEDS_PROJECT_MESSAGE = 'Jan 2027 is closed, so its hours need a project. Choose another project instead.';

    private const string ABSENCE_MESSAGE = 'In a closed month, hours can\'t move to or from an absence project. Ask an Owner or Admin.';

    /** state => [now, day of the entry, whether the person closed the month] */
    private const array STATES = [
        'open' => ['2027-02-03 10:00:00', '2027-01-15', false],
        'closed by the person' => ['2027-02-03 10:00:00', '2027-01-15', true],
        'review' => ['2027-02-10 10:00:00', '2027-01-15', false],
        'final' => ['2027-03-03 10:00:00', '2027-01-15', false],
        'before the first month' => ['2027-03-03 10:00:00', '2026-12-15', false],
    ];

    /** The states in which an Employee or core Manager is locked, with the message about the own time */
    private const array LOCKED_STATES = [
        'closed by the person' => self::CLOSED_MESSAGE,
        'review' => self::REVIEW_MESSAGE,
        'final' => self::FINAL_MESSAGE,
    ];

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

    private function storeEntry(Organization $organization, Member $member, string $start, string $end): TestResponse
    {
        return $this->postJson(route('api.v1.time-entries.store', [$organization->getKey()]), [
            'member_id' => $member->getKey(),
            'billable' => false,
            'start' => $start,
            'end' => $end,
            'description' => '',
        ]);
    }

    private function destroyEntry(Organization $organization, TimeEntry $entry): TestResponse
    {
        return $this->deleteJson(route('api.v1.time-entries.destroy', [$organization->getKey(), $entry->getKey()]));
    }

    private function assertRefused(TestResponse $response, string $message): void
    {
        $response->assertStatus(400);
        $response->assertJsonPath('error', true);
        $response->assertJsonPath('key', 'time_entry_month_closed');
        $response->assertJsonPath('message', $message);
    }

    /**
     * @return array<string, array{0: Role}>
     */
    public static function lockedRoles(): array
    {
        return [
            'employee' => [Role::Employee],
            'core manager' => [Role::Manager],
        ];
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

    #[DataProvider('lockedRoles')]
    public function test_a_locked_role_can_not_add_an_entry_to_a_month_in_review(Role $role): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $this->closingSettings($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->storeEntry($data->organization, $data->member, '2027-01-15T09:00:00Z', '2027-01-15T10:00:00Z');

        // Assert
        $this->assertRefused($response, self::REVIEW_MESSAGE);
        $this->assertDatabaseCount(TimeEntry::class, 0);
    }

    #[DataProvider('lockedRoles')]
    public function test_a_locked_role_can_not_delete_an_entry_of_a_month_in_review(Role $role): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $this->closingSettings($data->organization);
        $entry = $this->workEntry($data->member, null, '2027-01-15 09:00:00', self::HOUR);
        Passport::actingAs($data->user);

        // Act
        $response = $this->destroyEntry($data->organization, $entry);

        // Assert
        $this->assertRefused($response, self::REVIEW_MESSAGE);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $entry->getKey()]);
    }

    #[DataProvider('exemptRoles')]
    public function test_owner_and_admin_add_and_delete_entries_of_a_month_in_review(Role $role): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $this->closingSettings($data->organization);
        $entry = $this->workEntry($data->member, null, '2027-01-15 09:00:00', self::HOUR);
        Passport::actingAs($data->user);

        // Act
        $store = $this->storeEntry($data->organization, $data->member, '2027-01-15T11:00:00Z', '2027-01-15T12:00:00Z');
        $destroy = $this->destroyEntry($data->organization, $entry);

        // Assert
        $store->assertStatus(201);
        $destroy->assertStatus(204);
        $this->assertDatabaseMissing(TimeEntry::class, ['id' => $entry->getKey()]);
        $this->assertDatabaseCount(TimeEntry::class, 1);
    }

    public function test_without_a_settings_row_nothing_is_locked(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $entry = $this->workEntry($data->member, null, '2027-01-15 09:00:00', self::HOUR);
        Passport::actingAs($data->user);

        // Act
        $store = $this->storeEntry($data->organization, $data->member, '2027-01-15T11:00:00Z', '2027-01-15T12:00:00Z');
        $destroy = $this->destroyEntry($data->organization, $entry);

        // Assert
        $store->assertStatus(201);
        $destroy->assertStatus(204);
        $this->assertDatabaseCount(TimeEntry::class, 1);
    }

    public function test_a_month_before_the_first_locked_month_stays_editable(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $entry = $this->workEntry($data->member, null, '2026-12-15 09:00:00', self::HOUR);
        Passport::actingAs($data->user);

        // Act
        $store = $this->storeEntry($data->organization, $data->member, '2026-12-15T11:00:00Z', '2026-12-15T12:00:00Z');
        $destroy = $this->destroyEntry($data->organization, $entry);

        // Assert
        $store->assertStatus(201);
        $destroy->assertStatus(204);
    }

    public function test_the_month_of_an_entry_is_that_of_its_start_in_madrid(): void
    {
        // Arrange: 23:30 UTC on 31 January is already February in Madrid, which is open
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        Passport::actingAs($data->user);

        // Act
        $february = $this->storeEntry($data->organization, $data->member, '2027-01-31T23:30:00Z', '2027-02-01T00:30:00Z');
        $january = $this->storeEntry($data->organization, $data->member, '2027-01-31T22:00:00Z', '2027-01-31T22:30:00Z');

        // Assert
        $february->assertStatus(201);
        $this->assertRefused($january, self::REVIEW_MESSAGE);
        $this->assertDatabaseCount(TimeEntry::class, 1);
    }

    public function test_a_month_closed_by_the_person_is_locked_and_says_how_to_reopen_it(): void
    {
        // Arrange: 3 February, inside the days to close January
        Carbon::setTestNow('2027-02-03 10:00:00');
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $entry = $this->workEntry($data->member, null, '2027-01-15 09:00:00', self::HOUR);
        $this->closeMonth($data->member, '2027-01-01');
        Passport::actingAs($data->user);

        // Act
        $store = $this->storeEntry($data->organization, $data->member, '2027-01-15T11:00:00Z', '2027-01-15T12:00:00Z');
        $destroy = $this->destroyEntry($data->organization, $entry);

        // Assert
        $message = self::CLOSED_MESSAGE;
        $this->assertRefused($store, $message);
        $this->assertRefused($destroy, $message);
        $this->assertDatabaseCount(TimeEntry::class, 1);
    }

    public function test_a_final_month_sends_the_person_to_an_owner_or_admin(): void
    {
        // Arrange
        Carbon::setTestNow('2027-03-03 10:00:00');
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $entry = $this->workEntry($data->member, null, '2027-01-15 09:00:00', self::HOUR);
        Passport::actingAs($data->user);

        // Act
        $response = $this->destroyEntry($data->organization, $entry);

        // Assert
        $this->assertRefused($response, self::FINAL_MESSAGE);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $entry->getKey()]);
    }

    public function test_a_core_manager_can_not_delete_the_closed_time_of_another_person(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $this->closingSettings($data->organization);
        $colleague = $this->memberOf($data->organization, Role::Employee);
        $entry = $this->workEntry($colleague->member, null, '2027-01-15 09:00:00', self::HOUR);
        Passport::actingAs($data->user);

        // Act
        $response = $this->destroyEntry($data->organization, $entry);

        // Assert
        $this->assertRefused($response, self::OTHER_PERSON_MESSAGE);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $entry->getKey()]);
    }

    public function test_a_signed_in_user_without_a_membership_is_locked_and_no_user_is_not(): void
    {
        // Arrange: a Filament super admin is signed in but is not a member (O-08)
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $entry = $this->workEntry($data->member, null, '2027-01-15 09:00:00', self::HOUR);
        $this->actingAs(User::factory()->create());

        // Act
        $refused = null;
        try {
            $entry->delete();
        } catch (ClosedMonthException $exception) {
            $refused = $exception;
        }

        // Assert
        $this->assertNotNull($refused);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $entry->getKey()]);

        // Act: a command an operator runs on the server has no user
        Auth::forgetGuards();
        $entry->delete();

        // Assert
        $this->assertDatabaseMissing(TimeEntry::class, ['id' => $entry->getKey()]);
    }

    /**
     * Both sides of the local midnight that ends the 7th day, in winter (UTC+1) and summer time (UTC+2).
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function localMidnights(): array
    {
        return [
            'January in winter time' => ['2027-01-15', '2027-02-07 22:59:59', '2027-02-07 23:00:00', 'Jan 2027'],
            'March in summer time' => ['2027-03-15', '2027-04-07 21:59:59', '2027-04-07 22:00:00', 'Mar 2027'],
        ];
    }

    #[DataProvider('localMidnights')]
    public function test_a_month_closes_at_the_end_of_the_day_in_madrid(
        string $day,
        string $lastOpenMoment,
        string $firstClosedMoment,
        string $month,
    ): void {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        Passport::actingAs($data->user);

        // Act
        Carbon::setTestNow($lastOpenMoment);
        $open = $this->storeEntry($data->organization, $data->member, $day.'T09:00:00Z', $day.'T10:00:00Z');
        Carbon::setTestNow($firstClosedMoment);
        $closed = $this->storeEntry($data->organization, $data->member, $day.'T11:00:00Z', $day.'T12:00:00Z');

        // Assert
        $open->assertStatus(201);
        $this->assertRefused($closed, $month.' is closed. You can only move its hours to another project, from your Dashboard.');
        $this->assertDatabaseCount(TimeEntry::class, 1);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function releaseDates(): array
    {
        return [
            'released before 2027: January 2027' => ['2026-12-28 10:00:00', '2027-01-01'],
            'released later: the month of the release' => ['2027-03-10 10:00:00', '2027-03-01'],
        ];
    }

    #[DataProvider('releaseDates')]
    public function test_the_migration_seeds_the_first_locked_month_of_existing_organizations(
        string $releasedAt,
        string $expected,
    ): void {
        // Arrange: an organization that exists when the migration runs
        $data = $this->createUserWithRole(Role::Owner);
        Carbon::setTestNow($releasedAt);
        $migration = require base_path(self::MIGRATION);

        // Act
        $migration->down();
        $migration->up();

        // Assert
        $setting = ClosingSetting::query()->where('organization_id', '=', $data->organization->getKey())->sole();
        $this->assertSame($expected, $setting->first_locked_month->format('Y-m-d'));
        $this->assertDatabaseCount(ClosingSetting::class, Organization::query()->count());
    }

    /**
     * Puts the clock and the settings in one state of STATES, for the month of $member.
     *
     * @return string the day of that month on which the entries of the test start
     */
    private function arrangeState(string $state, Organization $organization, Member $member): string
    {
        [$now, $day, $closedByPerson] = self::STATES[$state];
        Carbon::setTestNow($now);
        $this->closingSettings($organization);
        if ($closedByPerson) {
            $this->closeMonth($member, '2027-01-01');
        }

        return $day;
    }

    private function publicProject(Organization $organization): Project
    {
        return Project::factory()->forOrganization($organization)->isPublic()->create();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function updateEntry(Organization $organization, TimeEntry $entry, array $payload): TestResponse
    {
        return $this->putJson(route('api.v1.time-entries.update', [$organization->getKey(), $entry->getKey()]), $payload);
    }

    /**
     * @param  list<TimeEntry>  $entries
     * @param  array<string, mixed>  $changes
     */
    private function updateEntries(Organization $organization, array $entries, array $changes): TestResponse
    {
        return $this->patchJson(route('api.v1.time-entries.update-multiple', [$organization->getKey()]), [
            'ids' => array_map(fn (TimeEntry $entry): string => $entry->getKey(), $entries),
            'changes' => $changes,
        ]);
    }

    /**
     * @param  list<TimeEntry>  $entries
     */
    private function destroyEntries(Organization $organization, array $entries): TestResponse
    {
        return $this->deleteJson(route('api.v1.time-entries.destroy-multiple', [$organization->getKey()]), [
            'ids' => array_map(fn (TimeEntry $entry): string => $entry->getKey(), $entries),
        ]);
    }

    /**
     * The stored row as it is, for "nothing changed" checks.
     *
     * @return array<string, mixed>
     */
    private function row(TimeEntry $entry): array
    {
        return TimeEntry::query()->findOrFail($entry->getKey())->getAttributes();
    }

    /**
     * @return array<string, array{0: Role, 1: string, 2: string}>
     */
    public static function writeMatrix(): array
    {
        $cases = [];
        foreach ([Role::Owner, Role::Admin, Role::Manager, Role::Employee] as $role) {
            foreach (array_keys(self::STATES) as $state) {
                foreach (['store', 'description', 'times', 'destroy', 'bulk update', 'bulk delete'] as $operation) {
                    $cases[$role->value.', '.$state.', '.$operation] = [$role, $state, $operation];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('writeMatrix')]
    public function test_who_can_write_time_in_each_state(Role $role, string $state, string $operation): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $day = $this->arrangeState($state, $data->organization, $data->member);
        $entry = $this->workEntry($data->member, null, $day.' 09:00:00', self::HOUR);
        $before = $this->row($entry);
        Passport::actingAs($data->user);

        // Act
        $response = match ($operation) {
            'store' => $this->storeEntry($data->organization, $data->member, $day.'T11:00:00Z', $day.'T12:00:00Z'),
            'description' => $this->updateEntry($data->organization, $entry, ['description' => 'Changed']),
            'times' => $this->updateEntry($data->organization, $entry, ['start' => $day.'T09:00:00Z', 'end' => $day.'T10:30:00Z']),
            'destroy' => $this->destroyEntry($data->organization, $entry),
            'bulk update' => $this->updateEntries($data->organization, [$entry], ['description' => 'Changed']),
            default => $this->destroyEntries($data->organization, [$entry]),
        };

        // Assert: a refusal leaves the row as it was and adds nothing
        if (! in_array($role, [Role::Owner, Role::Admin], true) && isset(self::LOCKED_STATES[$state])) {
            $this->assertRefused($response, str_starts_with($operation, 'bulk') ? self::BULK_MESSAGE : self::LOCKED_STATES[$state]);
            $this->assertDatabaseCount(TimeEntry::class, 1);
            $this->assertSame($before, $this->row($entry));

            return;
        }

        $response->assertStatus(match ($operation) {
            'store' => 201,
            'destroy' => 204,
            default => 200,
        });
        if (str_starts_with($operation, 'bulk')) {
            $response->assertJsonPath('success', [$entry->getKey()]);
        }
        if ($operation === 'store') {
            $this->assertDatabaseCount(TimeEntry::class, 2);
        } elseif ($operation === 'destroy' || $operation === 'bulk delete') {
            $this->assertDatabaseMissing(TimeEntry::class, ['id' => $entry->getKey()]);
        } elseif ($operation === 'times') {
            $this->assertSame($day.' 10:30:00', TimeEntry::query()->findOrFail($entry->getKey())->end?->format('Y-m-d H:i:s'));
        } else {
            $this->assertDatabaseHas(TimeEntry::class, ['id' => $entry->getKey(), 'description' => 'Changed']);
        }
    }

    /**
     * @return array<string, array{0: Role, 1: string}>
     */
    public static function projectChangeMatrix(): array
    {
        $cases = [];
        foreach ([Role::Owner, Role::Admin, Role::Manager, Role::Employee] as $role) {
            foreach (array_keys(self::STATES) as $state) {
                $cases[$role->value.', '.$state] = [$role, $state];
            }
        }

        return $cases;
    }

    #[DataProvider('projectChangeMatrix')]
    public function test_the_own_hours_can_change_project_until_the_month_is_final(Role $role, string $state): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $day = $this->arrangeState($state, $data->organization, $data->member);
        $source = $this->publicProject($data->organization);
        $target = $this->publicProject($data->organization);
        $entry = $this->workEntry($data->member, $source, $day.' 09:00:00', self::HOUR);
        $before = $this->row($entry);
        Passport::actingAs($data->user);

        // Act
        $response = $this->updateEntry($data->organization, $entry, ['project_id' => $target->getKey()]);

        // Assert
        if (! in_array($role, [Role::Owner, Role::Admin], true) && $state === 'final') {
            $this->assertRefused($response, self::FINAL_MESSAGE);
            $this->assertSame($before, $this->row($entry));

            return;
        }
        $response->assertStatus(200);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $entry->getKey(), 'project_id' => $target->getKey()]);
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function colleagueProjectChanges(): array
    {
        return [
            'open' => ['open', null],
            'closed by the person' => ['closed by the person', self::OTHER_PERSON_MESSAGE],
            'review' => ['review', self::OTHER_PERSON_MESSAGE],
            'final' => ['final', self::FINAL_MESSAGE],
        ];
    }

    #[DataProvider('colleagueProjectChanges')]
    public function test_a_core_manager_can_not_move_the_closed_time_of_another_person(string $state, ?string $refusal): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $colleague = $this->memberOf($data->organization, Role::Employee);
        $day = $this->arrangeState($state, $data->organization, $colleague->member);
        $source = $this->publicProject($data->organization);
        $target = $this->publicProject($data->organization);
        $entry = $this->workEntry($colleague->member, $source, $day.' 09:00:00', self::HOUR);
        $before = $this->row($entry);
        Passport::actingAs($data->user);

        // Act
        $response = $this->updateEntry($data->organization, $entry, ['project_id' => $target->getKey()]);

        // Assert
        if ($refusal === null) {
            $response->assertStatus(200);
            $this->assertDatabaseHas(TimeEntry::class, ['id' => $entry->getKey(), 'project_id' => $target->getKey()]);

            return;
        }
        $this->assertRefused($response, $refusal);
        $this->assertSame($before, $this->row($entry));
    }

    /**
     * February is open on 10 February, January is in review.
     *
     * @return array<string, array{0: Role, 1: string, 2: string}>
     */
    public static function movesBetweenMonths(): array
    {
        return [
            'employee, into the review month' => [Role::Employee, '2027-02-05', '2027-01-15'],
            'employee, out of the review month' => [Role::Employee, '2027-01-15', '2027-02-05'],
            'core manager, into the review month' => [Role::Manager, '2027-02-05', '2027-01-15'],
            'core manager, out of the review month' => [Role::Manager, '2027-01-15', '2027-02-05'],
        ];
    }

    #[DataProvider('movesBetweenMonths')]
    public function test_an_entry_can_not_move_into_or_out_of_a_locked_month(Role $role, string $from, string $to): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $this->closingSettings($data->organization);
        $entry = $this->workEntry($data->member, null, $from.' 09:00:00', self::HOUR);
        $before = $this->row($entry);
        Passport::actingAs($data->user);

        // Act
        $response = $this->updateEntry($data->organization, $entry, ['start' => $to.'T09:00:00Z', 'end' => $to.'T10:00:00Z']);

        // Assert: the message names the locked month, whichever side it is on
        $this->assertRefused($response, self::REVIEW_MESSAGE);
        $this->assertSame($before, $this->row($entry));
    }

    public function test_an_entry_can_not_be_given_to_a_person_who_closed_that_month(): void
    {
        // Arrange: January is open for the manager and closed by the colleague
        $data = $this->createUserWithRole(Role::Manager);
        $colleague = $this->memberOf($data->organization, Role::Employee);
        $this->arrangeState('closed by the person', $data->organization, $colleague->member);
        $entry = $this->workEntry($data->member, null, '2027-01-15 09:00:00', self::HOUR);
        $before = $this->row($entry);
        Passport::actingAs($data->user);

        // Act
        $response = $this->updateEntry($data->organization, $entry, ['member_id' => $colleague->member->getKey()]);

        // Assert
        $this->assertRefused($response, self::OTHER_PERSON_MESSAGE);
        $this->assertSame($before, $this->row($entry));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function changesBeyondTheProject(): array
    {
        return [
            'the description along with the project' => [['project_id' => 'target', 'description' => 'Changed']],
            'the tags' => [['tags' => ['tag']]],
            'the billable flag alone' => [['billable' => true]],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload  'target' and 'tag' stand for the ids created here
     */
    #[DataProvider('changesBeyondTheProject')]
    public function test_in_review_only_the_project_and_what_follows_it_can_change(array $payload): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $source = $this->publicProject($data->organization);
        $target = $this->publicProject($data->organization);
        $tag = Tag::factory()->forOrganization($data->organization)->create();
        $entry = $this->workEntry($data->member, $source, '2027-01-15 09:00:00', self::HOUR);
        $before = $this->row($entry);
        Passport::actingAs($data->user);
        if (isset($payload['project_id'])) {
            $payload['project_id'] = $target->getKey();
        }
        if (isset($payload['tags'])) {
            $payload['tags'] = [$tag->getKey()];
        }

        // Act
        $response = $this->updateEntry($data->organization, $entry, $payload);

        // Assert
        $this->assertRefused($response, self::REVIEW_MESSAGE);
        $this->assertSame($before, $this->row($entry));
    }

    public function test_in_review_the_billable_flag_can_change_together_with_the_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $source = $this->publicProject($data->organization);
        $target = $this->publicProject($data->organization);
        $entry = $this->workEntry($data->member, $source, '2027-01-15 09:00:00', self::HOUR);
        Passport::actingAs($data->user);

        // Act
        $response = $this->updateEntry($data->organization, $entry, ['project_id' => $target->getKey(), 'billable' => true]);

        // Assert
        $response->assertStatus(200);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $entry->getKey(), 'project_id' => $target->getKey(), 'billable' => true]);
    }

    public function test_in_review_an_entry_can_move_to_a_billable_project_and_become_billable(): void
    {
        // Arrange: the billable listener runs first and sets the flag, which follows the project
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $target = Project::factory()->forOrganization($data->organization)->isPublic()->billable()->create();
        $entry = $this->workEntry($data->member, null, '2027-01-15 09:00:00', self::HOUR);
        Passport::actingAs($data->user);

        // Act: time without a project can get one during the review (O-02)
        $response = $this->updateEntry($data->organization, $entry, ['project_id' => $target->getKey()]);

        // Assert
        $response->assertStatus(200);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $entry->getKey(), 'project_id' => $target->getKey(), 'billable' => true]);
    }

    public function test_in_review_the_task_can_change_and_follows_the_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $source = $this->publicProject($data->organization);
        $target = $this->publicProject($data->organization);
        $first = Task::factory()->forProject($source)->forOrganization($data->organization)->create();
        $second = Task::factory()->forProject($source)->forOrganization($data->organization)->create();
        $entry = $this->workEntry($data->member, $source, '2027-01-15 09:00:00', self::HOUR, ['task_id' => $first->getKey()]);
        Passport::actingAs($data->user);

        // Act
        $task = $this->updateEntry($data->organization, $entry, ['project_id' => $source->getKey(), 'task_id' => $second->getKey()]);
        $afterTask = $this->row($entry);
        $project = $this->updateEntry($data->organization, $entry, ['project_id' => $target->getKey()]);

        // Assert: the task of the old project is dropped with it
        $task->assertStatus(200);
        $this->assertSame($second->getKey(), $afterTask['task_id']);
        $project->assertStatus(200);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $entry->getKey(), 'project_id' => $target->getKey(), 'task_id' => null]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function closedAndReview(): array
    {
        return [
            'closed by the person' => ['closed by the person'],
            'review' => ['review'],
        ];
    }

    #[DataProvider('closedAndReview')]
    public function test_closed_hours_can_not_be_left_without_a_project(string $state): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $day = $this->arrangeState($state, $data->organization, $data->member);
        $source = $this->publicProject($data->organization);
        $entry = $this->workEntry($data->member, $source, $day.' 09:00:00', self::HOUR);
        $before = $this->row($entry);
        Passport::actingAs($data->user);

        // Act
        $response = $this->updateEntry($data->organization, $entry, ['project_id' => null]);

        // Assert
        $this->assertRefused($response, self::NEEDS_PROJECT_MESSAGE);
        $this->assertSame($before, $this->row($entry));
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function absenceDirections(): array
    {
        return [
            'to an absence project' => [true],
            'from an absence project' => [false],
        ];
    }

    #[DataProvider('absenceDirections')]
    public function test_closed_hours_can_not_move_to_or_from_an_absence_project(bool $toAbsence): void
    {
        // Arrange: public, so an employee may choose it
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $work = $this->publicProject($data->organization);
        $absence = $this->absenceProject($data->organization);
        $absence->is_public = true;
        $absence->save();
        [$source, $target] = $toAbsence ? [$work, $absence] : [$absence, $work];
        $entry = $this->workEntry($data->member, $source, '2027-01-15 09:00:00', self::HOUR);
        $before = $this->row($entry);
        Passport::actingAs($data->user);

        // Act
        $response = $this->updateEntry($data->organization, $entry, ['project_id' => $target->getKey()]);

        // Assert
        $this->assertRefused($response, self::ABSENCE_MESSAGE);
        $this->assertSame($before, $this->row($entry));
    }

    /**
     * @return array<string, array{0: list<string>|null, 1: list<string>|null}>
     */
    public static function noTags(): array
    {
        return [
            'stored as null, sent as an empty list' => [null, []],
            'stored as an empty list, sent as null' => [[], null],
        ];
    }

    /**
     * @param  list<string>|null  $stored
     * @param  list<string>|null  $sent
     */
    #[DataProvider('noTags')]
    public function test_an_untagged_entry_can_change_project_in_review(?array $stored, ?array $sent): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $source = $this->publicProject($data->organization);
        $target = $this->publicProject($data->organization);
        $entry = $this->workEntry($data->member, $source, '2027-01-15 09:00:00', self::HOUR, ['tags' => $stored]);
        Passport::actingAs($data->user);

        // Act: every field again, as the web app sends them
        $response = $this->updateEntry($data->organization, $entry, [
            'member_id' => $data->member->getKey(),
            'billable' => false,
            'start' => '2027-01-15T09:00:00Z',
            'end' => '2027-01-15T10:00:00Z',
            'description' => '',
            'project_id' => $target->getKey(),
            'task_id' => null,
            'tags' => $sent,
        ]);

        // Assert
        $response->assertStatus(200);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $entry->getKey(), 'project_id' => $target->getKey()]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function reviewAndFinal(): array
    {
        return [
            'review' => ['review'],
            'final' => ['final'],
        ];
    }

    #[DataProvider('reviewAndFinal')]
    public function test_saving_an_entry_without_a_change_is_not_refused(string $state): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $day = $this->arrangeState($state, $data->organization, $data->member);
        $project = $this->publicProject($data->organization);
        $entry = $this->workEntry($data->member, $project, $day.' 09:00:00', self::HOUR);
        $before = $this->row($entry);
        Passport::actingAs($data->user);

        // Act
        $response = $this->updateEntry($data->organization, $entry, [
            'member_id' => $data->member->getKey(),
            'billable' => false,
            'start' => $day.'T09:00:00Z',
            'end' => $day.'T10:00:00Z',
            'description' => '',
            'project_id' => $project->getKey(),
            'task_id' => null,
            'tags' => [],
        ]);

        // Assert
        $response->assertStatus(200);
        $this->assertSame($before, $this->row($entry));
    }

    /**
     * @return array<string, array{0: Role, 1: string}>
     */
    public static function lockedRolesAndBulkRoutes(): array
    {
        return [
            'employee, bulk update' => [Role::Employee, 'update'],
            'employee, bulk delete' => [Role::Employee, 'delete'],
            'core manager, bulk update' => [Role::Manager, 'update'],
            'core manager, bulk delete' => [Role::Manager, 'delete'],
        ];
    }

    #[DataProvider('lockedRolesAndBulkRoutes')]
    public function test_a_bulk_request_with_one_locked_entry_changes_nothing(Role $role, string $route): void
    {
        // Arrange: the open entry comes first, so it is written before the locked one is refused
        $data = $this->createUserWithRole($role);
        $this->closingSettings($data->organization);
        $open = $this->workEntry($data->member, null, '2027-02-05 09:00:00', self::HOUR);
        $locked = $this->workEntry($data->member, null, '2027-01-15 09:00:00', self::HOUR);
        $openBefore = $this->row($open);
        $lockedBefore = $this->row($locked);
        Passport::actingAs($data->user);

        // Act
        $response = $route === 'update'
            ? $this->updateEntries($data->organization, [$open, $locked], ['description' => 'Changed'])
            : $this->destroyEntries($data->organization, [$open, $locked]);

        // Assert
        $this->assertRefused($response, self::BULK_MESSAGE);
        $this->assertDatabaseCount(TimeEntry::class, 2);
        $this->assertSame($openBefore, $this->row($open));
        $this->assertSame($lockedBefore, $this->row($locked));
    }

    #[DataProvider('lockedRoles')]
    public function test_a_bulk_project_change_of_own_review_entries_succeeds(Role $role): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $this->closingSettings($data->organization);
        $source = $this->publicProject($data->organization);
        $target = $this->publicProject($data->organization);
        $first = $this->workEntry($data->member, $source, '2027-01-15 09:00:00', self::HOUR);
        $second = $this->workEntry($data->member, $source, '2027-01-16 09:00:00', self::HOUR);
        Passport::actingAs($data->user);

        // Act
        $response = $this->updateEntries($data->organization, [$first, $second], ['project_id' => $target->getKey()]);

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('success', [$first->getKey(), $second->getKey()]);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $first->getKey(), 'project_id' => $target->getKey()]);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $second->getKey(), 'project_id' => $target->getKey()]);
    }

    public function test_a_bulk_project_change_that_includes_the_review_time_of_another_person_changes_nothing(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $this->closingSettings($data->organization);
        $colleague = $this->memberOf($data->organization, Role::Employee);
        $source = $this->publicProject($data->organization);
        $target = $this->publicProject($data->organization);
        $own = $this->workEntry($data->member, $source, '2027-01-15 09:00:00', self::HOUR);
        $foreign = $this->workEntry($colleague->member, $source, '2027-01-15 09:00:00', self::HOUR);
        $ownBefore = $this->row($own);
        $foreignBefore = $this->row($foreign);
        Passport::actingAs($data->user);

        // Act
        $response = $this->updateEntries($data->organization, [$own, $foreign], ['project_id' => $target->getKey()]);

        // Assert
        $this->assertRefused($response, self::BULK_MESSAGE);
        $this->assertSame($ownBefore, $this->row($own));
        $this->assertSame($foreignBefore, $this->row($foreign));
    }

    /**
     * @return array<string, array{0: Role, 1: string}>
     */
    public static function timerStops(): array
    {
        return [
            'employee, review' => [Role::Employee, '2027-02-10 10:00:00'],
            'employee, final' => [Role::Employee, '2027-03-03 10:00:00'],
            'core manager, review' => [Role::Manager, '2027-02-10 10:00:00'],
            'core manager, final' => [Role::Manager, '2027-03-03 10:00:00'],
        ];
    }

    /**
     * A timer started on 31 January and still running.
     */
    private function januaryTimer(Member $member): TimeEntry
    {
        return $this->workEntry($member, null, '2027-01-31 20:00:00', self::HOUR, ['end' => null]);
    }

    #[DataProvider('timerStops')]
    public function test_a_running_timer_can_always_be_stopped(Role $role, string $now): void
    {
        // Arrange
        Carbon::setTestNow($now);
        $data = $this->createUserWithRole($role);
        $this->closingSettings($data->organization);
        $entry = $this->januaryTimer($data->member);
        Passport::actingAs($data->user);

        // Act: what the stop button of the web app sends
        $response = $this->updateEntry($data->organization, $entry, [
            'user_id' => $data->user->getKey(),
            'start' => '2027-01-31T20:00:00Z',
            'end' => '2027-01-31T21:00:00Z',
        ]);

        // Assert
        $response->assertStatus(200);
        $this->assertSame('2027-01-31 21:00:00', TimeEntry::query()->findOrFail($entry->getKey())->end?->format('Y-m-d H:i:s'));
    }

    public function test_the_description_the_project_and_the_rest_can_travel_with_the_own_stop_of_a_timer(): void
    {
        // Arrange
        Carbon::setTestNow('2027-03-03 10:00:00');
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $target = $this->publicProject($data->organization);
        $task = Task::factory()->forOrganization($data->organization)->forProject($target)->create();
        $tag = Tag::factory()->forOrganization($data->organization)->create();
        $entry = $this->januaryTimer($data->member);
        Passport::actingAs($data->user);

        // Act
        $response = $this->updateEntry($data->organization, $entry, [
            'start' => '2027-01-31T20:00:00Z',
            'end' => '2027-01-31T21:00:00Z',
            'description' => 'Done',
            'project_id' => $target->getKey(),
            'task_id' => $task->getKey(),
            'tags' => [$tag->getKey()],
            'billable' => true,
        ]);

        // Assert
        $response->assertStatus(200);
        $this->assertDatabaseHas(TimeEntry::class, [
            'id' => $entry->getKey(),
            'description' => 'Done',
            'project_id' => $target->getKey(),
            'task_id' => $task->getKey(),
            'billable' => true,
        ]);
        $this->assertSame([$tag->getKey()], TimeEntry::query()->findOrFail($entry->getKey())->tags);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function lockedNows(): array
    {
        return [
            'review' => [self::IN_REVIEW],
            'final' => ['2027-03-03 10:00:00'],
        ];
    }

    #[DataProvider('lockedNows')]
    public function test_a_core_manager_can_stop_the_timer_of_another_person(string $now): void
    {
        // Arrange: a billable timer with a project, a task and a tag, whose rate and client are now others
        Carbon::setTestNow($now);
        $data = $this->createUserWithRole(Role::Manager);
        $this->closingSettings($data->organization);
        $colleague = $this->memberOf($data->organization, Role::Employee);
        $client = Client::factory()->forOrganization($data->organization)->create();
        $project = Project::factory()->forOrganization($data->organization)->forClient($client)->isPublic()
            ->create(['is_billable' => true, 'billable_rate' => 9000]);
        $task = Task::factory()->forOrganization($data->organization)->forProject($project)->create();
        $tag = Tag::factory()->forOrganization($data->organization)->create();
        $entry = $this->workEntry($colleague->member, $project, '2027-01-31 20:00:00', self::HOUR, [
            'end' => null,
            'description' => 'Workshop',
            'billable' => true,
            'billable_rate' => 5000,
            'client_id' => null,
            'task_id' => $task->getKey(),
            'tags' => [$tag->getKey()],
        ]);
        Passport::actingAs($data->user);

        // Act: the edit dialog of the web app sends every field again
        $response = $this->updateEntry($data->organization, $entry, [
            'id' => $entry->getKey(),
            'member_id' => $colleague->member->getKey(),
            'user_id' => $colleague->user->getKey(),
            'organization_id' => $data->organization->getKey(),
            'start' => '2027-01-31T20:00:00Z',
            'end' => '2027-01-31T21:00:00Z',
            'duration' => null,
            'description' => 'Workshop',
            'project_id' => $project->getKey(),
            'task_id' => $task->getKey(),
            'tags' => [$tag->getKey()],
            'billable' => true,
            'type' => 'work',
        ]);

        // Assert
        $response->assertStatus(200);
        $stored = TimeEntry::query()->findOrFail($entry->getKey());
        $this->assertSame('2027-01-31 21:00:00', $stored->end?->format('Y-m-d H:i:s'));
        $this->assertSame($project->getKey(), $stored->project_id);
        $this->assertSame($client->getKey(), $stored->client_id);
        $this->assertSame($colleague->member->getKey(), $stored->member_id);
    }

    #[DataProvider('lockedNows')]
    public function test_nothing_else_changes_with_the_stop_of_another_persons_timer(string $now): void
    {
        // Arrange
        Carbon::setTestNow($now);
        $data = $this->createUserWithRole(Role::Manager);
        $this->closingSettings($data->organization);
        $colleague = $this->memberOf($data->organization, Role::Employee);
        $target = $this->publicProject($data->organization);
        $tag = Tag::factory()->forOrganization($data->organization)->create();
        $entry = $this->januaryTimer($colleague->member);
        $before = $this->row($entry);
        Passport::actingAs($data->user);

        foreach ([
            ['project_id' => $target->getKey()],
            ['description' => 'Changed'],
            ['tags' => [$tag->getKey()]],
            ['billable' => true],
        ] as $change) {
            // Act
            $response = $this->updateEntry($data->organization, $entry, ['end' => '2027-01-31T21:00:00Z', ...$change]);

            // Assert
            $this->assertRefused($response, $now === self::IN_REVIEW ? self::OTHER_PERSON_MESSAGE : self::FINAL_MESSAGE);
            $this->assertSame($before, $this->row($entry));
        }
    }

    public function test_in_an_open_month_a_core_manager_stops_and_edits_the_timer_of_another_person(): void
    {
        // Arrange
        Carbon::setTestNow('2027-02-03 10:00:00');
        $data = $this->createUserWithRole(Role::Manager);
        $this->closingSettings($data->organization);
        $colleague = $this->memberOf($data->organization, Role::Employee);
        $absence = $this->absenceProject($data->organization);
        $entry = $this->januaryTimer($colleague->member);
        Passport::actingAs($data->user);

        // Act
        $response = $this->updateEntry($data->organization, $entry, [
            'end' => '2027-01-31T21:00:00Z',
            'description' => 'Changed',
            'project_id' => $absence->getKey(),
        ]);

        // Assert
        $response->assertStatus(200);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $entry->getKey(), 'description' => 'Changed', 'project_id' => $absence->getKey()]);
    }

    public function test_an_absence_project_can_not_travel_with_the_stop_of_a_timer(): void
    {
        // Arrange: public, so an employee may choose it
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $absence = $this->absenceProject($data->organization);
        $absence->is_public = true;
        $absence->save();
        $timer = $this->januaryTimer($data->member);
        $before = $this->row($timer);
        Passport::actingAs($data->user);

        // Act
        $response = $this->updateEntry($data->organization, $timer, [
            'end' => '2027-01-31T21:00:00Z',
            'project_id' => $absence->getKey(),
        ]);

        // Assert
        $this->assertRefused($response, self::ABSENCE_MESSAGE);
        $this->assertSame($before, $this->row($timer));
    }

    public function test_a_timer_that_already_runs_on_an_absence_project_can_be_stopped(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $absence = $this->absenceProject($data->organization);
        $absence->is_public = true;
        $absence->save();
        $timer = $this->workEntry($data->member, $absence, '2027-01-31 20:00:00', self::HOUR, ['end' => null]);
        Passport::actingAs($data->user);

        // Act: the project is sent again, and the description changes
        $response = $this->updateEntry($data->organization, $timer, [
            'end' => '2027-01-31T21:00:00Z',
            'project_id' => $absence->getKey(),
            'description' => 'Done',
        ]);

        // Assert
        $response->assertStatus(200);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $timer->getKey(), 'description' => 'Done', 'project_id' => $absence->getKey()]);
        $this->assertNotNull(TimeEntry::query()->findOrFail($timer->getKey())->end);
    }

    public function test_stopping_a_timer_does_not_allow_moving_its_start(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $entry = $this->januaryTimer($data->member);
        $before = $this->row($entry);
        Passport::actingAs($data->user);

        // Act
        $response = $this->updateEntry($data->organization, $entry, [
            'start' => '2027-01-31T19:00:00Z',
            'end' => '2027-01-31T21:00:00Z',
        ]);

        // Assert
        $this->assertRefused($response, self::REVIEW_MESSAGE);
        $this->assertSame($before, $this->row($entry));
    }

    public function test_a_timer_can_not_be_started_in_a_month_closed_early(): void
    {
        // Arrange
        Carbon::setTestNow('2027-01-20 10:00:00');
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $this->closeMonth($data->member, '2027-01-01');
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.time-entries.store', [$data->organization->getKey()]), [
            'member_id' => $data->member->getKey(),
            'billable' => false,
            'start' => '2027-01-20T09:00:00Z',
            'end' => null,
            'description' => '',
        ]);

        // Assert
        $this->assertRefused($response, self::CLOSED_MESSAGE);
        $this->assertDatabaseCount(TimeEntry::class, 0);
    }
}
