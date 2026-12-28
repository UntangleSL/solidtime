<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

use App\Enums\TimeEntryType;
use App\Models\Member;
use App\Models\TimeEntry;
use App\Models\User;
use App\Profitability\Models\TimeEntryProjectMove;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Writes the record of hours that changed project after the person's month closed (P-03), so the managers
 * of both projects see it. Registered as the TimeEntry `updated` listener from ProfitabilityServiceProvider,
 * so "Move hours", the normal editor and the bulk update are all covered, whoever makes the change, Owner
 * and Admin included.
 *
 * Only work time that was already finished is recorded, so not a timer stopped with another project, and
 * only when the month of its start has a lock and is not Open for the entry's member. Who moved it is the
 * signed-in user, null without one. It only writes a row and never refuses anything: the lock is
 * ClosedMonthGuard's job.
 */
class ProjectMoveRecorder
{
    public function __construct(
        private readonly ClosingSettings $settings,
    ) {}

    public function updated(TimeEntry $entry): void
    {
        if (! $entry->wasChanged('project_id')) {
            return;
        }

        $previous = $entry->getPrevious();
        // A timer stopped with another project: these hours were never on the old one
        if ($entry->wasChanged('end') && ($previous['end'] ?? null) === null) {
            return;
        }

        $fromProjectId = $previous['project_id'] ?? null;
        $this->record($entry, is_string($fromProjectId) ? $fromProjectId : null);
    }

    /**
     * Records that the whole of this entry, as stored now, came from that project.
     */
    public function record(TimeEntry $entry, ?string $fromProjectId): void
    {
        if ($entry->end === null || $entry->type !== TimeEntryType::Work) {
            return;
        }

        $month = $this->settings->monthOf($entry->start);
        $state = $this->settings->stateFor($entry->organization_id, $entry->member_id, $month);
        if ($state === null || $state === MonthState::Open) {
            return;
        }

        $user = Auth::user();
        $move = new TimeEntryProjectMove([
            'member_id' => $entry->member_id,
            'month' => $month,
            'time_entry_id' => $entry->getKey(),
            'from_project_id' => $fromProjectId,
            'to_project_id' => $entry->project_id,
            'seconds' => max(0, $entry->end->getTimestamp() - $entry->start->getTimestamp()),
            'moved_by_user_id' => $user instanceof User ? $user->getKey() : null,
        ]);
        $move->forceFill(['organization_id' => $entry->organization_id])->save();
    }

    /**
     * Hands the records of a member about to be deleted to whoever has their entries now. Core merges a
     * member into another by reassigning the entries in bulk and then deleting the member, and the delete
     * cascades to the records, so this is the last moment to keep them.
     *
     * Any other deletion removes the entries first, so its records stay and go with the member. So does the
     * record of an entry that no longer exists: nothing says whose it would be.
     */
    public function memberDeleting(Member $member): void
    {
        DB::update(
            'update time_entry_project_moves as moves set member_id = entries.member_id'
            .' from time_entries as entries'
            .' where entries.id = moves.time_entry_id'
            .' and entries.organization_id = moves.organization_id'
            .' and moves.member_id = ?'
            .' and entries.member_id <> moves.member_id',
            [$member->getKey()],
        );
    }
}
