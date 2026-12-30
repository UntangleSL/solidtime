<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Profitability\Console\SendRemindersCommand;
use App\Profitability\Http\Controllers\RemindersController;
use App\Profitability\Http\Controllers\ReminderSettingsController;
use App\Profitability\Jobs\SendReminderEmail;
use App\Profitability\Mail\ReminderMail;
use App\Profitability\Models\ReminderPreference;
use App\Profitability\Models\ReminderSetting;
use App\Profitability\Reminders\Reminder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Tests\Feature\Profitability\Support\InteractsWithClosing;
use Tests\TestCaseWithDatabase;

/**
 * The two reminder emails (R-05 to R-08): when they go out, to whom, never twice, and the switches.
 * Monday is 8 March 2027; February closes on Sunday 7 March, so its notice goes out on Friday 5 March.
 */
#[CoversClass(SendRemindersCommand::class)]
#[CoversClass(SendReminderEmail::class)]
#[CoversClass(ReminderMail::class)]
#[CoversClass(ReminderSettingsController::class)]
#[CoversClass(RemindersController::class)]
#[CoversClass(ReminderSetting::class)]
#[CoversClass(ReminderPreference::class)]
class ReminderEmailsTest extends TestCaseWithDatabase
{
    use InteractsWithClosing;

    private const int HOUR = 3600;

    private const string MONDAY = '2027-03-08 08:00:00';

    private const string NOTICE_DAY = '2027-03-05 08:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::MONDAY);
        Mail::fake();
        Config::set('mail.default', 'smtp');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * An Owner with nothing pending and an employee who logged nothing since January.
     *
     * @return object{organization: Organization, owner: User, user: User, member: Member}
     */
    private function team(bool $enabled = true): object
    {
        $data = $this->createUserWithRole(Role::Owner);
        $this->closingSettings($data->organization);
        $this->workWeek($data->member, '2027-01-01', 40);
        $project = Project::factory()->forOrganization($data->organization)->create(['is_billable' => false]);
        $this->workEntry($data->member, $project, '2027-02-01 08:00:00', 160 * self::HOUR);
        $this->workEntry($data->member, $project, '2027-02-22 08:00:00', 40 * self::HOUR);
        $this->workEntry($data->member, $project, '2027-03-01 08:00:00', 40 * self::HOUR);
        $employee = $this->memberOf($data->organization, Role::Employee);
        $this->workWeek($employee->member, '2027-01-01', 40);
        if ($enabled) {
            (new ReminderSetting)->forceFill(['organization_id' => $data->organization->getKey(), 'emails_enabled_at' => Carbon::now()])->save();
        }

        return (object) [
            'organization' => $data->organization, 'owner' => $data->user,
            'user' => $employee->user, 'member' => $employee->member,
        ];
    }

    private function uri(string $name, Organization $organization): string
    {
        return route($name, ['organization' => $organization->getKey()], false);
    }

    public function test_monday_sends_one_summary_only_to_people_with_something_pending(): void
    {
        $team = $this->team();

        $this->artisan('profitability:send-reminders')->expectsOutput('queued: 2')->assertExitCode(0);

        Mail::assertSent(ReminderMail::class, 1);
        Mail::assertSent(ReminderMail::class, fn (ReminderMail $mail): bool => $mail->hasTo($team->user->email)
            && $mail->kind === ReminderMail::WEEKLY
            && array_map(fn (Reminder $item): string => $item->kind, $mail->items) === ['missing_hours']);

        // The later runs of the same morning find everybody handled, also who got no email
        $this->artisan('profitability:send-reminders')->expectsOutput('queued: 0')->assertExitCode(0);
        Mail::assertSent(ReminderMail::class, 1);
    }

    public function test_nothing_is_sent_until_the_organization_turns_the_emails_on(): void
    {
        $this->team(enabled: false);

        $this->artisan('profitability:send-reminders')->expectsOutput('queued: 0')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_a_dry_run_only_counts(): void
    {
        $this->team();

        $this->artisan('profitability:send-reminders --dry-run')->expectsOutput('queued: 2 (dry run)')->assertExitCode(0);

        Mail::assertNothingSent();
        $this->assertDatabaseCount('reminder_emails', 0);
    }

    public function test_the_closing_notice_goes_only_to_people_with_missing_hours(): void
    {
        Carbon::setTestNow(self::NOTICE_DAY);
        $team = $this->team();

        $this->artisan('profitability:send-reminders')->assertExitCode(0);

        Mail::assertSent(ReminderMail::class, 1);
        Mail::assertSent(ReminderMail::class, fn (ReminderMail $mail): bool => $mail->hasTo($team->user->email)
            && $mail->kind === ReminderMail::CLOSING
            && $mail->items[0]->title === 'Feb 2027 closes on 7 Mar 2027');
    }

    public function test_an_ordinary_day_sends_nothing(): void
    {
        Carbon::setTestNow('2027-03-10 08:00:00');
        $this->team();

        $this->artisan('profitability:send-reminders')->expectsOutput('queued: 0')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_each_person_turns_each_email_off_and_keeps_the_items(): void
    {
        $team = $this->team();
        $this->actingAs($team->user, 'web');
        $uri = route('profitability.me.reminder_emails', [], false);
        $this->getJson($uri)->assertExactJson(['data' => ['weekly' => true, 'closing' => true, 'enabled' => true]]);

        $this->putJson($uri, ['weekly' => false, 'closing' => true])
            ->assertExactJson(['data' => ['weekly' => false, 'closing' => true, 'enabled' => true]]);
        $this->putJson($uri, ['weekly' => false])->assertUnprocessable();

        $this->artisan('profitability:send-reminders')->expectsOutput('queued: 1');
        Mail::assertNothingSent();
        $this->assertCount(1, $this->getJson($this->uri('profitability.me.reminders', $team->organization))->json('data'));

        Carbon::setTestNow(self::NOTICE_DAY);
        $this->artisan('profitability:send-reminders');
        Mail::assertSent(ReminderMail::class, 1);
    }

    public function test_a_failed_send_can_be_retried_and_a_late_one_is_dropped(): void
    {
        $team = $this->team();
        $job = new SendReminderEmail($team->member->getKey(), ReminderMail::WEEKLY, '2027-03-08');
        $fake = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('no server'));

        try {
            app()->call([$job, 'handle']);
            $this->fail('The failure must reach the queue');
        } catch (RuntimeException $exception) {
            $this->assertSame('no server', $exception->getMessage());
        }
        $this->assertDatabaseCount('reminder_emails', 0);

        Mail::swap($fake);
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        Mail::assertSent(ReminderMail::class, 1);

        DB::table('reminder_emails')->delete();
        Carbon::setTestNow('2027-03-09 08:00:00');
        app()->call([$job, 'handle']);
        Mail::assertSent(ReminderMail::class, 1);
    }

    public function test_owner_turns_the_emails_on_and_off(): void
    {
        $team = $this->team(enabled: false);
        $this->actingAs($team->owner, 'web');
        $uri = $this->uri('profitability.settings.reminders', $team->organization);

        $this->getJson($uri)->assertExactJson(['data' => ['enabled_at' => null]]);
        $this->putJson($uri, ['enabled' => true])->assertExactJson(['data' => ['enabled_at' => '2027-03-08T08:00:00Z']]);
        $this->putJson($uri, ['enabled' => false])->assertExactJson(['data' => ['enabled_at' => null]]);
        $this->assertDatabaseCount('reminder_settings', 1);
    }

    public function test_the_test_email_goes_only_to_the_caller_also_with_nothing_pending(): void
    {
        $team = $this->team(enabled: false);
        $this->actingAs($team->owner, 'web');
        $uri = $this->uri('profitability.settings.reminders.test', $team->organization);

        $this->postJson($uri)->assertExactJson(['data' => ['email' => $team->owner->email]]);

        Mail::assertSent(ReminderMail::class, 1);
        Mail::assertSent(ReminderMail::class, fn (ReminderMail $mail): bool => $mail->hasTo($team->owner->email));

        // A mailer that delivers nothing is a failure, not a success
        Config::set('mail.default', 'log');
        $this->postJson($uri)->assertStatus(503)->assertExactJson(['reason' => 'mail']);
    }

    public function test_the_email_escapes_names_and_links_to_the_page_and_the_profile(): void
    {
        $item = new Reminder(Reminder::PROJECT_OVER, '<b>Alpha</b> is 5 h over', '40 h sold for this period', 'Open project', 'https://x.example.test');
        $mail = new ReminderMail(ReminderMail::WEEKLY, array_fill(0, 12, $item));

        $html = $mail->render();

        $this->assertSame('You have 12 things pending', $mail->subject);
        $this->assertStringContainsString('&lt;b&gt;Alpha&lt;/b&gt; is 5 h over', $html);
        $this->assertStringNotContainsString('<b>Alpha</b>', $html);
        $this->assertStringContainsString('And 2 more.', $html);
        $this->assertStringContainsString(url('notifications'), $html);
        $this->assertStringContainsString(route('profile.show'), $html);
        $this->assertStringContainsString('images/untangle-mail-logo.png', $html);
        $this->assertFileExists(public_path('images/untangle-mail-logo.png'));
        $this->assertStringNotContainsStringIgnoringCase('solidtime logo', $html);
    }
}
