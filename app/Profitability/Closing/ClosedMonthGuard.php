<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

use App\Enums\Role;
use App\Models\Organization;
use App\Models\TimeEntry;
use App\Models\User;
use App\Profitability\Exceptions\ClosedMonthException;
use App\Service\PermissionStore;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;

/**
 * The one lock on closed time (D-03, P-02, P-04). Registered as TimeEntry `saving` and `deleting`
 * listeners from ProfitabilityServiceProvider, so it covers every write path that ends in a model save
 * or delete, below every controller: the web app, the public API, the desktop and mobile apps and the
 * Outlook conversions. It currently refuses creating and deleting entries of a locked month.
 *
 * Who is locked (O-08), decided by the signed-in user and never by permission strings (the core Manager
 * holds the same time-entry permissions as Owner and Admin):
 *  - no signed-in user (commands run on the server, system jobs): not locked, decided without a query;
 *  - a member with role Owner or Admin of the entry's organization: exempt;
 *  - everybody else, including a signed-in user without a membership: locked.
 *
 * Only Closed, Review and Final months are locked. A month without a state (no settings row, or before
 * the first locked month) and an Open month are not touched.
 */
class ClosedMonthGuard
{
    public function __construct(
        private readonly ClosingSettings $settings,
        private readonly PermissionStore $permissionStore,
    ) {}

    /**
     * True only for a member of the organization whose role is Owner or Admin.
     */
    public function isExempt(Organization $organization, User $user): bool
    {
        $member = $this->permissionStore->getMember($organization, $user);

        return $member !== null && in_array($member->role, [Role::Owner->value, Role::Admin->value], true);
    }

    public function saving(TimeEntry $entry): void
    {
        if ($entry->exists) {
            return;
        }

        $this->refuseIfLocked($entry->organization_id, $entry->member_id, $entry->start);
    }

    public function deleting(TimeEntry $entry): void
    {
        // The stored row is what gets deleted: a change that only exists in memory does not move the lock
        $start = $entry->getOriginal('start');

        $this->refuseIfLocked(
            (string) $entry->getOriginal('organization_id'),
            (string) $entry->getOriginal('member_id'),
            $start instanceof CarbonInterface ? $start : $entry->start,
        );
    }

    /**
     * @throws ClosedMonthException
     */
    private function refuseIfLocked(string $organizationId, string $memberId, CarbonInterface $start): void
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }
        // Queried, not read from the relation: entries loaded in bulk forbid lazy loading
        $organization = Organization::query()->whereKey($organizationId)->first();
        if ($organization === null || $this->isExempt($organization, $user)) {
            return;
        }

        $month = $this->settings->monthOf($start);
        $state = $this->settings->stateFor($organizationId, $memberId, $month);
        if ($state === null || $state === MonthState::Open) {
            return;
        }

        if ($state === MonthState::Final) {
            throw new ClosedMonthException('final', $month);
        }
        if ($this->permissionStore->getMember($organization, $user)?->getKey() !== $memberId) {
            throw new ClosedMonthException('other_person', $month);
        }

        throw new ClosedMonthException($state === MonthState::Closed ? 'closed' : 'review', $month);
    }
}
