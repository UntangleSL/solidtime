<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

use App\Enums\Role;
use App\Models\Organization;
use App\Models\TimeEntry;
use App\Models\User;
use App\Profitability\Exceptions\ClosedMonthException;
use App\Profitability\Reporting\LoggedHoursQuery;
use App\Service\PermissionStore;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;

/**
 * The one lock on closed time (D-03, P-02, P-04). Registered as TimeEntry `saving` and `deleting`
 * listeners from ProfitabilityServiceProvider, so it covers every write path that ends in a model save
 * or delete, below every controller: the web app, the public API, the desktop and mobile apps and the
 * Outlook conversions.
 *
 * Who is locked (O-08), decided by the signed-in user and never by permission strings (the core Manager
 * holds the same time-entry permissions as Owner and Admin):
 *  - no signed-in user (commands run on the server, system jobs): not locked, decided without a query;
 *  - a member with role Owner or Admin of the entry's organization: exempt;
 *  - everybody else, including a signed-in user without a membership: locked.
 *
 * Only Closed, Review and Final months are locked. A month without a state (no settings row, or before
 * the first locked month) and an Open month are not touched. The month of an entry is that of its start.
 *
 * What a locked month refuses:
 *  - creating and deleting an entry;
 *  - every change of an existing entry, judged on the attributes that really differ from the stored row,
 *    never on the request (the web app resends every field). A change counts when the month it leaves
 *    or the month it enters is locked.
 *
 * What it still allows:
 *  - stopping a running timer, in every state (O-05). With their own stop people may also set the
 *    description, tags, billable flag, a work project and its task, but not an absence project; with the
 *    stop of somebody else's timer nothing but the end changes (P-04);
 *  - in Closed and Review, the member moving the own entry to another project, with the task and the
 *    billable flag that follow it (O-04, P-03): never to no project, never to or from an absence project,
 *    which would change the person's total;
 *  - in Closed and Review, the two writes that split one of the member's own entries (P-06), as far as
 *    SplitPermit allows them: the new start and end of the old entry, and the new entry, which has to pass
 *    the conditions of a project move. Nothing else is relaxed and Final stays closed.
 *
 * Bulk query updates fire no model events and are not judged: core only uses them to reassign members,
 * clients and billable rates, never hours, dates or projects (O-08).
 */
class ClosedMonthGuard
{
    /**
     * Attributes that core derives or stamps on its own: a change of these is no change of the time.
     */
    private const array DERIVED = ['billable_rate', 'client_id', 'updated_at', 'still_active_email_sent_at'];

    /**
     * What has to stay as stored for writing an end to count as stopping the timer.
     */
    private const array FIXED_WHEN_STOPPING = ['start', 'member_id', 'user_id', 'organization_id', 'type'];

    /**
     * What can still change in closed time and in review (billable only together with the project).
     */
    private const array PROJECT_FIELDS = ['project_id', 'task_id', 'billable'];

    public function __construct(
        private readonly ClosingSettings $settings,
        private readonly PermissionStore $permissionStore,
        private readonly LoggedHoursQuery $loggedHours,
        private readonly SplitPermit $splitPermit,
    ) {}

    /**
     * True only for a member of the organization whose role is Owner or Admin.
     */
    public function isExempt(Organization $organization, User $user): bool
    {
        $member = $this->permissionStore->getMember($organization, $user);

        return $member !== null && in_array($member->role, [Role::Owner->value, Role::Admin->value], true);
    }

    /**
     * @throws ClosedMonthException
     */
    public function saving(TimeEntry $entry): void
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }

        if (! $entry->exists) {
            $lock = $this->firstLock($user, [$this->newPlace($entry)]);
            if ($lock === null) {
                return;
            }
            // The only creation a locked month accepts is the second piece of a split, outside Final
            if ($lock['state'] === MonthState::Final || ! $this->splitPermit->covers($entry)) {
                throw $this->refusal($lock);
            }
            $this->assertOwnMoveBetweenWorkProjects($entry, $lock);

            return;
        }

        $changed = $this->changedAttributes($entry);
        if ($changed === []) {
            return;
        }
        if ($this->isStop($entry, $changed)) {
            $this->assertNothingElseWithStop($entry, $changed, $user);

            return;
        }

        $lock = $this->firstLock($user, [$this->storedPlace($entry), $this->newPlace($entry)]);
        if ($lock === null) {
            return;
        }
        if ($lock['state'] !== MonthState::Final && $this->isPermittedSplit($entry, $changed)) {
            $this->assertOwnWorkTime($entry, $lock);

            return;
        }
        if ($lock['state'] === MonthState::Final || ! $this->isProjectChange($changed)) {
            throw $this->refusal($lock);
        }

        $this->assertOwnMoveBetweenWorkProjects($entry, $lock);
    }

    /**
     * @throws ClosedMonthException
     */
    public function deleting(TimeEntry $entry): void
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }

        // The stored row is what gets deleted: a change that only exists in memory does not move the lock
        $lock = $this->firstLock($user, [$this->storedPlace($entry)]);
        if ($lock !== null) {
            throw $this->refusal($lock);
        }
    }

    /**
     * Where the stored row counts: whose month it is part of.
     *
     * @return array{organization_id: string, member_id: string, start: CarbonInterface}
     */
    private function storedPlace(TimeEntry $entry): array
    {
        $start = $entry->getOriginal('start');

        return [
            'organization_id' => (string) $entry->getOriginal('organization_id'),
            'member_id' => (string) $entry->getOriginal('member_id'),
            'start' => $start instanceof CarbonInterface ? $start : $entry->start,
        ];
    }

    /**
     * Where the entry counts once it is written.
     *
     * @return array{organization_id: string, member_id: string, start: CarbonInterface}
     */
    private function newPlace(TimeEntry $entry): array
    {
        return [
            'organization_id' => $entry->organization_id,
            'member_id' => $entry->member_id,
            'start' => $entry->start,
        ];
    }

    /**
     * The first of these places whose month is locked for this user; null when none is.
     *
     * @param  list<array{organization_id: string, member_id: string, start: CarbonInterface}>  $places
     * @return array{organization: Organization, month: string, state: MonthState, own: bool}|null
     */
    private function firstLock(User $user, array $places): ?array
    {
        $checked = [];
        foreach ($places as $place) {
            $month = $this->settings->monthOf($place['start']);
            $key = $place['organization_id'].'|'.$place['member_id'].'|'.$month;
            if (isset($checked[$key])) {
                continue;
            }
            $checked[$key] = true;

            // Queried, not read from the relation: entries loaded in bulk forbid lazy loading
            $organization = Organization::query()->whereKey($place['organization_id'])->first();
            if ($organization === null || $this->isExempt($organization, $user)) {
                continue;
            }
            $state = $this->settings->stateFor($place['organization_id'], $place['member_id'], $month);
            if ($state === null || $state === MonthState::Open) {
                continue;
            }

            return [
                'organization' => $organization,
                'month' => $month,
                'state' => $state,
                'own' => $this->permissionStore->getMember($organization, $user)?->getKey() === $place['member_id'],
            ];
        }

        return null;
    }

    /**
     * @param  array{organization: Organization, month: string, state: MonthState, own: bool}  $lock
     */
    private function refusal(array $lock): ClosedMonthException
    {
        $reason = match (true) {
            $lock['state'] === MonthState::Final => 'final',
            ! $lock['own'] => 'other_person',
            $lock['state'] === MonthState::Closed => 'closed',
            default => 'review',
        };

        return new ClosedMonthException($reason, $lock['month']);
    }

    /**
     * The attributes that differ from the stored row and matter for the lock.
     *
     * @return list<string>
     */
    private function changedAttributes(TimeEntry $entry): array
    {
        $changed = array_values(array_diff(array_keys($entry->getDirty()), self::DERIVED));

        // No tags is stored as null or [], and the API answers [] for both: clients send that back
        if (in_array('tags', $changed, true)
            && ($entry->getOriginal('tags') ?? []) === []
            && ($entry->getAttribute('tags') ?? []) === []) {
            $changed = array_values(array_diff($changed, ['tags']));
        }

        return $changed;
    }

    /**
     * @param  list<string>  $changed
     */
    private function isStop(TimeEntry $entry, array $changed): bool
    {
        return $entry->getRawOriginal('end') === null
            && $entry->getAttribute('end') !== null
            && array_intersect($changed, self::FIXED_WHEN_STOPPING) === [];
    }

    /**
     * What may travel with the stop of a timer in closed time. The end alone always may.
     *
     * @param  list<string>  $changed
     *
     * @throws ClosedMonthException
     */
    private function assertNothingElseWithStop(TimeEntry $entry, array $changed, User $user): void
    {
        if ($changed === ['end']) {
            return;
        }
        // A stop changes neither the start nor the person, so there is one place to judge
        $lock = $this->firstLock($user, [$this->storedPlace($entry)]);
        if ($lock === null) {
            return;
        }
        if (! $lock['own']) {
            throw $this->refusal($lock);
        }
        if (in_array('project_id', $changed, true)
            && in_array($entry->project_id, $this->loggedHours->absenceProjectIds($lock['organization']), true)) {
            throw new ClosedMonthException('absence_project', $lock['month']);
        }
    }

    /**
     * @param  list<string>  $changed
     */
    private function isProjectChange(array $changed): bool
    {
        return array_diff($changed, self::PROJECT_FIELDS) === []
            && (! in_array('billable', $changed, true) || in_array('project_id', $changed, true));
    }

    /**
     * The old piece of a split: only its times change, to exactly the ones the permit names.
     *
     * @param  list<string>  $changed
     */
    private function isPermittedSplit(TimeEntry $entry, array $changed): bool
    {
        return array_diff($changed, ['start', 'end']) === [] && $this->splitPermit->covers($entry);
    }

    /**
     * The conditions of shortening an entry for a split: the member's own time, and not absence time. An
     * entry without a project can be split too.
     *
     * @param  array{organization: Organization, month: string, state: MonthState, own: bool}  $lock
     *
     * @throws ClosedMonthException
     */
    private function assertOwnWorkTime(TimeEntry $entry, array $lock): void
    {
        if (! $lock['own']) {
            throw $this->refusal($lock);
        }
        if (in_array($entry->project_id, $this->loggedHours->absenceProjectIds($lock['organization']), true)) {
            throw new ClosedMonthException('absence_project', $lock['month']);
        }
    }

    /**
     * The conditions of a project change in closed time and in review.
     *
     * @param  array{organization: Organization, month: string, state: MonthState, own: bool}  $lock
     *
     * @throws ClosedMonthException
     */
    private function assertOwnMoveBetweenWorkProjects(TimeEntry $entry, array $lock): void
    {
        if (! $lock['own']) {
            throw $this->refusal($lock);
        }
        if ($entry->project_id === null) {
            throw new ClosedMonthException('needs_project', $lock['month']);
        }

        $absenceProjectIds = $this->loggedHours->absenceProjectIds($lock['organization']);
        if (in_array($entry->project_id, $absenceProjectIds, true)
            || in_array($entry->getOriginal('project_id'), $absenceProjectIds, true)) {
            throw new ClosedMonthException('absence_project', $lock['month']);
        }
    }
}
