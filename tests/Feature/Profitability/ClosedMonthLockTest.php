<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\TimeEntry;
use App\Models\User;
use App\Profitability\Closing\ClosedMonthGuard;
use App\Profitability\Closing\ClosingCalendar;
use App\Profitability\Closing\ClosingCopy;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Exceptions\ClosedMonthException;
use App\Profitability\Models\ClosingLength;
use App\Profitability\Models\ClosingSetting;
use App\Profitability\Models\MemberMonthClosure;
use App\Profitability\ProfitabilityServiceProvider;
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
 * the refusal says. Entries are always created before anybody signs in, because the guard ignores
 * writes without a user.
 */
#[CoversClass(ClosedMonthGuard::class)]
#[CoversClass(ClosingCalendar::class)]
#[CoversClass(ClosingSettings::class)]
#[CoversClass(ClosedMonthException::class)]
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
        $message = 'You closed Jan 2027. Reopen it on your Dashboard to change its time.';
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
        $this->assertRefused($response, 'Jan 2027 is final. Ask an Owner or Admin to change it.');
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
        $this->assertRefused($response, 'Jan 2027 is closed for this person. Ask them to move the hours, or ask an Owner or Admin.');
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
}
