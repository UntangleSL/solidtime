<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

use App\Enums\TimeEntryType;
use App\Models\TimeEntry;
use App\Models\User;
use App\Profitability\Models\TimeEntryProjectMove;
use Illuminate\Support\Facades\Auth;

/**
 * Writes the record of hours that changed project after the person's month closed (P-03), so the managers
 * of both projects see it. Registered as the TimeEntry `updated` listener from ProfitabilityServiceProvider,
 * so "Move hours", the normal editor and the bulk update are all covered, whoever makes the change, Owner
 * and Admin included.
 *
 * Only finished work time is recorded, and only when the month of its start has a lock and is not Open for
 * the entry's member. Who moved it is the signed-in user, null without one. It only writes a row and never
 * refuses anything: the lock is ClosedMonthGuard's job.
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

        $previous = $entry->getPrevious()['project_id'] ?? null;
        $this->record($entry, is_string($previous) ? $previous : null);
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
}
