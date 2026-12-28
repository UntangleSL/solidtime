<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Microsoft365\Models\OutlookMeeting;
use App\Microsoft365\Models\OutlookMeetingLink;
use App\Microsoft365\OutOfSync\Observation;
use App\Microsoft365\OutOfSync\OutOfSyncApplier;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Profitability\Closing\ClosedMonthGuard;
use App\Profitability\Closing\ClosingCalendar;
use App\Profitability\Closing\ClosingCopy;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Exceptions\ClosedMonthException;
use App\Profitability\Models\ClosingSetting;
use App\Profitability\Models\MemberMonthClosure;
use App\Profitability\ProfitabilityServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Feature\Microsoft365\Support\InteractsWithGraphFixtures;
use Tests\Feature\Microsoft365\Support\InteractsWithMicrosoft365;
use Tests\Feature\Profitability\Support\InteractsWithClosing;
use Tests\TestCaseWithDatabase;

/**
 * Closed months and the Outlook meetings: converting a meeting, "Adjust to Outlook" and the automatic
 * adjustment all write through core, so the one lock stops them too. Entries are created before anybody
 * signs in, because the guard ignores writes without a user.
 */
#[CoversClass(ClosedMonthGuard::class)]
#[CoversClass(ClosedMonthException::class)]
#[UsesClass(ClosingCalendar::class)]
#[UsesClass(ClosingSettings::class)]
#[UsesClass(ClosingCopy::class)]
#[UsesClass(ClosingSetting::class)]
#[UsesClass(MemberMonthClosure::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class ClosedMonthMeetingsTest extends TestCaseWithDatabase
{
    use InteractsWithClosing;
    use InteractsWithGraphFixtures;
    use InteractsWithMicrosoft365;

    private const string FORMAT = 'Y-m-d H:i:s';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * An employee of an organization with closing on, with a connected account and not signed in yet.
     *
     * @return object{user: User, organization: Organization, member: Member, owner: User, ownerMember: Member}
     */
    private function employee(string $now): object
    {
        Carbon::setTestNow($now);
        $this->configureMicrosoft365();
        $data = $this->createUserWithRole(Role::Employee);
        $data->user->save();
        $this->connectedAccount($data->user);
        $this->closingSettings($data->organization);

        return $data;
    }

    private function meeting(User $user, string $graphId, string $start, string $end): OutlookMeeting
    {
        return OutlookMeeting::query()->create([
            'user_id' => $user->getKey(),
            'graph_id' => $graphId,
            'event_type' => 'singleInstance',
            'subject' => 'Subject '.$graphId,
            'starts_at' => $start,
            'ends_at' => $end,
            'is_organizer' => false,
            'is_online_meeting' => true,
            'last_seen_at' => Carbon::now(),
        ]);
    }

    /**
     * A time entry converted from a meeting: the entry and the meeting's link, both at the same slot.
     *
     * @param  array<string, mixed>  $link  overrides of the link columns
     */
    private function linkedEntry(Member $member, string $graphId, string $start, string $end, array $link = []): TimeEntry
    {
        $entry = TimeEntry::factory()->forMember($member)->create([
            'start' => Carbon::parse($start, 'UTC'),
            'end' => Carbon::parse($end, 'UTC'),
            'description' => 'Linked '.$graphId,
            'billable' => false,
        ]);
        OutlookMeetingLink::query()->create(array_merge([
            'user_id' => $member->user_id,
            'graph_id' => $graphId,
            'time_entry_id' => $entry->getKey(),
            'meeting_starts_at' => $start,
            'meeting_ends_at' => $end,
        ], $link));

        return $entry;
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    private function timesOf(TimeEntry $entry): array
    {
        $fresh = TimeEntry::query()->findOrFail($entry->getKey());

        return [$fresh->start->utc()->format(self::FORMAT), $fresh->end?->utc()->format(self::FORMAT)];
    }

    private function linkOf(TimeEntry $entry): OutlookMeetingLink
    {
        return OutlookMeetingLink::query()->where('time_entry_id', '=', $entry->getKey())->sole();
    }

    public function test_a_meeting_of_a_closed_month_is_reported_and_creates_nothing(): void
    {
        // Arrange: on 10 February January is in review and February is open
        $data = $this->employee('2027-02-10 10:00:00');
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $january = $this->meeting($data->user, 'january', '2027-01-20 09:00:00', '2027-01-20 10:00:00');
        $february = $this->meeting($data->user, 'february', '2027-02-05 09:00:00', '2027-02-05 10:00:00');
        $this->actingAs($data->user);

        // Act
        $response = $this->postJson(route('microsoft.meetings.convert', ['organization' => $data->organization->getKey()], false), [
            'meeting_ids' => [$january->id, $february->id],
            'project_id' => $project->getKey(),
            'billable' => false,
        ]);

        // Assert: only the open month's meeting became an entry
        $response->assertOk();
        $response->assertJsonPath('results.0.meeting_id', $january->id);
        $response->assertJsonPath('results.0.status', 'failed');
        $response->assertJsonPath('results.0.time_entry_id', null);
        $response->assertJsonPath('results.0.error.key', 'time_entry_month_closed');
        $response->assertJsonPath('results.0.error.message', 'Jan 2027 is closed. You can only move its hours to another project, from your Dashboard.');
        $response->assertJsonPath('results.1.status', 'created');
        $this->assertSame(['Subject february'], TimeEntry::query()->pluck('description')->all());
        $this->assertSame(['february'], OutlookMeetingLink::query()->pluck('graph_id')->all());
    }

    public function test_adjust_to_outlook_is_refused_in_a_closed_month_and_keeps_the_flag(): void
    {
        // Arrange: a flagged move of a January entry, seen on 10 February
        $data = $this->employee('2027-02-10 10:00:00');
        $entry = $this->linkedEntry($data->member, 'moved', '2027-01-26 10:00:00', '2027-01-26 11:00:00', [
            'flag_reason' => 'moved',
            'flagged_at' => '2027-01-25 08:00:00',
            'outlook_starts_at' => '2027-01-26 12:00:00',
            'outlook_ends_at' => '2027-01-26 13:00:00',
            'outlook_all_day' => false,
        ]);
        $this->actingAs($data->user);

        // Act
        $response = $this->postJson(route('microsoft.meetings.out-of-sync.adjust', ['entry' => $entry->getKey()], false));

        // Assert
        $response->assertStatus(400);
        $response->assertJsonPath('key', 'time_entry_month_closed');
        $response->assertJsonPath('message', 'Jan 2027 is closed. You can only move its hours to another project, from your Dashboard.');
        $this->assertSame(['2027-01-26 10:00:00', '2027-01-26 11:00:00'], $this->timesOf($entry));
        $link = $this->linkOf($entry);
        $this->assertSame('moved', $link->flag_reason);
        $this->assertSame('2027-01-26 12:00:00', $link->outlook_starts_at?->format(self::FORMAT));
        $this->assertSame('2027-01-26 10:00:00', $link->meeting_starts_at?->format(self::FORMAT));
    }

    public function test_the_automatic_adjustment_flags_a_closed_month_and_leaves_the_entry(): void
    {
        // Arrange: January closed early on the 20th; nobody is signed in, as in the daily job. The
        // February meeting is the control: the same move in an open month is applied.
        $data = $this->employee('2027-01-20 08:00:00');
        $closed = $this->linkedEntry($data->member, 'january', '2027-01-26 10:00:00', '2027-01-26 11:00:00');
        $open = $this->linkedEntry($data->member, 'february', '2027-02-02 10:00:00', '2027-02-02 11:00:00');
        $this->closeMonth($data->member, '2027-01-01');
        $now = CarbonImmutable::now('UTC');

        // Act
        $result = app(OutOfSyncApplier::class)->apply($data->user, [
            'january' => Observation::present('2027-01-26 12:00:00', '2027-01-26 13:00:00', false, $now),
            'february' => Observation::present('2027-02-02 12:00:00', '2027-02-02 13:00:00', false, $now),
        ], $now);

        // Assert
        $this->assertSame(1, $result->flagged);
        $this->assertSame(1, $result->adjusted);
        $this->assertSame(['2027-01-26 10:00:00', '2027-01-26 11:00:00'], $this->timesOf($closed));
        $this->assertSame(['2027-02-02 12:00:00', '2027-02-02 13:00:00'], $this->timesOf($open));
        $link = $this->linkOf($closed);
        $this->assertSame('moved', $link->flag_reason);
        $this->assertSame('2027-01-26 12:00:00', $link->outlook_starts_at?->format(self::FORMAT));
        $this->assertNull($link->auto_adjusted_at);
    }
}
