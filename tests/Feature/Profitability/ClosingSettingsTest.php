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
use App\Profitability\Closing\ClosingCopy;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Http\Controllers\ClosingSettingsController;
use App\Profitability\Http\Requests\ClosingSettingsRequest;
use App\Profitability\Models\ClientAccountManager;
use App\Profitability\Models\ClosingLength;
use App\Profitability\Models\ClosingSetting;
use App\Profitability\Models\ProjectManager;
use App\Profitability\ProfitabilityServiceProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Feature\Profitability\Support\InteractsWithClosing;
use Tests\TestCaseWithDatabase;

/**
 * The "Month closing" settings (P-07, P-09, O-07, UI-D41, UI-D42): who reads and saves them, what is
 * accepted, and that a month which is final stays final whatever is saved afterwards. Entries are only
 * written through the API here, so the lock judges them.
 */
#[CoversClass(ClosingSettingsController::class)]
#[CoversClass(ClosingSettingsRequest::class)]
#[CoversClass(ClosingSettings::class)]
#[CoversClass(ClosingCalendar::class)]
#[UsesClass(ClosedMonthGuard::class)]
#[UsesClass(ClosingCopy::class)]
#[UsesClass(ClosingSetting::class)]
#[UsesClass(ClosingLength::class)]
#[UsesClass(ProfitabilityAccess::class)]
#[UsesClass(AccessScope::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class ClosingSettingsTest extends TestCaseWithDatabase
{
    use InteractsWithClosing;

    private const string FINAL_MESSAGE = 'Jan 2027 is final. Ask an Owner or Admin to change it.';

    private const string FIXED_MESSAGE = 'Jan 2027 is already final, so this can\'t change.';

    private const string CLOSE_DAYS_MESSAGE = 'Enter a whole number from 1 to 28.';

    private const string REVIEW_DAYS_MESSAGE = 'Enter a whole number from 0 to 90.';

    private const string FIRST_MONTH_MESSAGE = 'Choose a month that is not final yet.';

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
     * createUserWithRole associates the current organization of a non-owner without saving it.
     */
    private function actAs(User $user): void
    {
        $user->save();
        $this->actingAs($user);
    }

    private function getClosing(Organization $organization): TestResponse
    {
        return $this->getJson(route('profitability.settings.closing', [
            'organization' => $organization->getKey(),
        ], false));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function putBody(Organization $organization, array $body): TestResponse
    {
        return $this->putJson(route('profitability.settings.closing.update', [
            'organization' => $organization->getKey(),
        ], false), $body);
    }

    private function putClosing(Organization $organization, int $closeDays, int $reviewDays, string $firstMonth): TestResponse
    {
        return $this->putBody($organization, [
            'close_days' => $closeDays,
            'review_days' => $reviewDays,
            'first_month' => $firstMonth,
        ]);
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

    /**
     * The stored lengths rows, oldest first.
     *
     * @return list<array{id: string, from_month: string, close_days: int, review_days: int}>
     */
    private function lengthRows(Organization $organization): array
    {
        return array_values(ClosingLength::query()
            ->where('organization_id', '=', $organization->getKey())
            ->orderBy('from_month')
            ->get()
            ->map(static fn (ClosingLength $row): array => [
                'id' => (string) $row->getKey(),
                'from_month' => $row->from_month->format('Y-m-d'),
                'close_days' => $row->close_days,
                'review_days' => $row->review_days,
            ])
            ->all());
    }

    private function firstMonth(Organization $organization): ?string
    {
        return ClosingSetting::query()
            ->where('organization_id', '=', $organization->getKey())
            ->first()?->first_locked_month->format('Y-m-d');
    }

    /**
     * @return array<string, array{0: Role}>
     */
    public static function fullRoles(): array
    {
        return [
            'owner' => [Role::Owner],
            'admin' => [Role::Admin],
        ];
    }

    #[DataProvider('fullRoles')]
    public function test_owner_and_admin_read_the_dates_of_every_month_in_play(Role $role): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $this->closingSettings($data->organization);
        $this->actAs($data->user);

        // Act
        $response = $this->getClosing($data->organization);

        // Assert: January is final, so it fixes the first month and is not listed
        $response->assertOk();
        $response->assertJsonPath('data.close_days', 7);
        $response->assertJsonPath('data.review_days', 23);
        $response->assertJsonPath('data.first_month', '2027-01-01');
        $response->assertJsonPath('data.first_month_fixed', true);
        $response->assertJsonCount(14, 'data.selectable_months');
        $response->assertJsonPath('data.selectable_months.0', '2027-02-01');
        $response->assertJsonPath('data.selectable_months.13', '2028-03-01');
        $response->assertJsonPath('data.months', [
            ['month' => '2027-02-01', 'state' => 'review', 'closes_on' => '2027-03-07', 'review_ends_on' => '2027-03-30'],
            ['month' => '2027-03-01', 'state' => 'open', 'closes_on' => '2027-04-07', 'review_ends_on' => '2027-04-30'],
        ]);
        $response->assertJsonPath('meta', ['current_month' => '2027-03-01', 'today' => '2027-03-10']);
    }

    public function test_without_settings_the_defaults_show_and_the_first_save_locks(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);

        // Act: February takes an entry while nothing locks
        Passport::actingAs($data->user);
        $before = $this->storeEntry($data->organization, $data->member, '2027-02-15T09:00:00Z', '2027-02-15T10:00:00Z');
        // Passport made api the default guard: the settings routes are web routes
        $this->actingAs($data->owner, 'web');
        $empty = $this->getClosing($data->organization);
        $save = $this->putClosing($data->organization, 7, 23, '2027-02');
        $saved = $this->getClosing($data->organization);
        Passport::actingAs($data->user);
        $after = $this->storeEntry($data->organization, $data->member, '2027-02-16T09:00:00Z', '2027-02-16T10:00:00Z');

        // Assert
        $before->assertStatus(201);
        $empty->assertOk();
        $empty->assertJsonPath('data.close_days', 7);
        $empty->assertJsonPath('data.review_days', 23);
        $empty->assertJsonPath('data.first_month', null);
        $empty->assertJsonPath('data.first_month_fixed', false);
        $empty->assertJsonPath('data.selectable_months.0', '2027-02-01');
        $empty->assertJsonPath('data.months', []);
        $save->assertNoContent();
        $saved->assertJsonPath('data.first_month', '2027-02-01');
        $saved->assertJsonCount(2, 'data.months');
        $after->assertStatus(400);
        $after->assertJsonPath('key', 'time_entry_month_closed');
        $this->assertSame('2027-02-01', $this->firstMonth($data->organization));
    }

    public function test_longer_lengths_leave_final_months_and_their_rows_alone(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization, '2027-01-01', 7, 23);
        $january = $this->lengthRows($data->organization)[0];
        $this->actingAs($data->owner);

        // Act: saved twice, then the employee writes into January
        $this->putClosing($data->organization, 7, 60, '2027-01')->assertNoContent();
        $save = $this->putClosing($data->organization, 7, 90, '2027-01');
        $read = $this->getClosing($data->organization);
        Passport::actingAs($data->user);
        $store = $this->storeEntry($data->organization, $data->member, '2027-01-15T09:00:00Z', '2027-01-15T10:00:00Z');

        // Assert: January keeps its own row; February on has the new one, and only one
        $save->assertNoContent();
        $rows = $this->lengthRows($data->organization);
        $this->assertCount(2, $rows);
        $this->assertSame($january, $rows[0]);
        $this->assertSame(['2027-02-01', 7, 90], [$rows[1]['from_month'], $rows[1]['close_days'], $rows[1]['review_days']]);
        $read->assertJsonPath('data.review_days', 90);
        $read->assertJsonPath('data.months.0', [
            'month' => '2027-02-01', 'state' => 'review', 'closes_on' => '2027-03-07', 'review_ends_on' => '2027-06-05',
        ]);
        $store->assertStatus(400);
        $store->assertJsonPath('message', self::FINAL_MESSAGE);
    }

    public function test_shorter_lengths_make_a_month_final_and_it_stays_final(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->closingSettings($data->organization);
        $this->actAs($data->user);

        // Act: no review at all, then the longest periods the next day
        $shorter = $this->putClosing($data->organization, 1, 0, '2027-01');
        $afterShorter = $this->getClosing($data->organization);
        Carbon::setTestNow('2027-03-11 10:00:00');
        $longer = $this->putClosing($data->organization, 28, 90, '2027-01');
        $afterLonger = $this->getClosing($data->organization);

        // Assert: February is gone for good; March takes the new dates
        $shorter->assertNoContent();
        $afterShorter->assertJsonPath('data.months', [
            ['month' => '2027-03-01', 'state' => 'open', 'closes_on' => '2027-04-01', 'review_ends_on' => '2027-04-01'],
        ]);
        $longer->assertNoContent();
        $afterLonger->assertJsonPath('data.months', [
            ['month' => '2027-03-01', 'state' => 'open', 'closes_on' => '2027-04-28', 'review_ends_on' => '2027-07-27'],
        ]);
        $this->assertSame(
            [['2027-02-01', 1, 0], ['2027-03-01', 28, 90]],
            array_map(static fn (array $row): array => [$row['from_month'], $row['close_days'], $row['review_days']], $this->lengthRows($data->organization)),
        );
    }

    public function test_the_first_month_is_fixed_once_it_is_final(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->closingSettings($data->organization);
        $this->actAs($data->user);

        // Act
        $moved = $this->putClosing($data->organization, 7, 23, '2027-02');
        $same = $this->putClosing($data->organization, 7, 23, '2027-01');

        // Assert
        $moved->assertStatus(422);
        $moved->assertJsonPath('errors.first_month', [self::FIXED_MESSAGE]);
        $same->assertNoContent();
        $this->assertSame('2027-01-01', $this->firstMonth($data->organization));
    }

    public function test_the_first_month_moves_among_months_not_final_up_to_twelve_months_ahead(): void
    {
        // Arrange: nothing is final yet
        $data = $this->createUserWithRole(Role::Owner);
        $this->closingSettings($data->organization, '2027-03-01');
        $this->actAs($data->user);

        // Act
        $later = $this->putClosing($data->organization, 7, 23, '2027-04');
        $earlier = $this->putClosing($data->organization, 7, 23, '2027-02');
        $final = $this->putClosing($data->organization, 7, 23, '2027-01');
        $twelveAhead = $this->putClosing($data->organization, 7, 23, '2028-03');
        $thirteenAhead = $this->putClosing($data->organization, 7, 23, '2028-04');

        // Assert
        $later->assertNoContent();
        $earlier->assertNoContent();
        $final->assertStatus(422);
        $final->assertJsonPath('errors.first_month', [self::FIRST_MONTH_MESSAGE]);
        $twelveAhead->assertNoContent();
        $thirteenAhead->assertStatus(422);
        $thirteenAhead->assertJsonPath('errors.first_month', [self::FIRST_MONTH_MESSAGE]);
        $this->assertSame('2028-03-01', $this->firstMonth($data->organization));
    }

    /**
     * @return array<string, array{0: string, 1: mixed, 2: string}>
     */
    public static function invalidValues(): array
    {
        return [
            'no close day' => ['close_days', 0, self::CLOSE_DAYS_MESSAGE],
            '29 close days' => ['close_days', 29, self::CLOSE_DAYS_MESSAGE],
            'half a close day' => ['close_days', 7.5, self::CLOSE_DAYS_MESSAGE],
            'close days as text' => ['close_days', 'x', self::CLOSE_DAYS_MESSAGE],
            'no close days' => ['close_days', null, self::CLOSE_DAYS_MESSAGE],
            'negative review' => ['review_days', -1, self::REVIEW_DAYS_MESSAGE],
            '91 review days' => ['review_days', 91, self::REVIEW_DAYS_MESSAGE],
            'a month that does not exist' => ['first_month', '2027-13', self::FIRST_MONTH_MESSAGE],
            'a date for a month' => ['first_month', '2027-03-01', self::FIRST_MONTH_MESSAGE],
            'no first month' => ['first_month', null, self::FIRST_MONTH_MESSAGE],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_an_invalid_value_is_refused_under_its_field(string $field, mixed $value, string $message): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->actAs($data->user);

        // Act
        $response = $this->putBody($data->organization, array_merge(
            ['close_days' => 7, 'review_days' => 23, 'first_month' => '2027-03'],
            [$field => $value],
        ));

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors([$field]);
        $response->assertJsonPath('errors.'.$field.'.0', $message);
        $this->assertNull($this->firstMonth($data->organization));
        $this->assertSame([], $this->lengthRows($data->organization));
    }

    public function test_every_other_scope_gets_404_before_the_body_is_read(): void
    {
        // Arrange: an employee, a core Manager, a project manager, an account manager and an outsider
        $data = $this->createUserWithRole(Role::Owner);
        $organization = $data->organization;
        $this->closingSettings($organization);
        $client = Client::factory()->forOrganization($organization)->create();
        $project = Project::factory()->forOrganization($organization)->forClient($client)->create();
        $employee = $this->memberOf($organization, Role::Employee);
        $manager = $this->memberOf($organization, Role::Manager);
        $projectManager = $this->memberOf($organization, Role::Employee);
        $assignment = new ProjectManager(['project_id' => $project->getKey(), 'member_id' => $projectManager->member->getKey()]);
        $assignment->organization_id = $organization->getKey();
        $assignment->save();
        $accountManager = $this->memberOf($organization, Role::Employee);
        $account = new ClientAccountManager(['client_id' => $client->getKey(), 'member_id' => $accountManager->member->getKey()]);
        $account->organization_id = $organization->getKey();
        $account->save();
        $foreign = $this->createUserWithRole(Role::Owner);

        foreach ([$employee->user, $manager->user, $projectManager->user, $accountManager->user, $foreign->user] as $user) {
            // Act
            $this->actingAs($user);
            $read = $this->getClosing($organization);
            $valid = $this->putClosing($organization, 14, 14, '2027-01');
            $invalid = $this->putBody($organization, ['close_days' => 'x']);

            // Assert
            $read->assertNotFound();
            $valid->assertNotFound();
            $invalid->assertNotFound();
        }
        $this->assertSame([], $this->lengthRows($organization));
    }

    public function test_a_save_locks_the_organization_before_it_reads_or_writes_the_settings(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->closingSettings($data->organization);
        $this->actAs($data->user);
        DB::flushQueryLog();
        DB::enableQueryLog();

        // Act
        $response = $this->putClosing($data->organization, 7, 23, '2027-01');

        // Assert: the advisory lock comes first, so a second save reads what the first one wrote
        $response->assertNoContent();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $closing = array_values(array_filter(
            $queries,
            static fn (string $query): bool => str_contains($query, 'pg_advisory_xact_lock') || str_contains($query, 'profitability_closing_'),
        ));
        $this->assertNotEmpty($closing);
        $this->assertStringContainsString('pg_advisory_xact_lock', $closing[0]);
    }
}
