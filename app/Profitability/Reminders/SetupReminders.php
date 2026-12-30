<?php

declare(strict_types=1);

namespace App\Profitability\Reminders;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Hr\HrSyncService;
use App\Profitability\Models\AbsenceProject;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\Models\ProjectManager;

/**
 * What is missing in the configuration, for Owner and Admin (R-04). Counts only, no names.
 */
class SetupReminders
{
    /** The HR app is read every hour: one failed read is not worth a reminder. */
    private const int HR_SILENCE_HOURS = 3;

    public function __construct(
        private readonly ClosingSettings $closing,
        private readonly HrSyncService $hr,
    ) {}

    /**
     * @return list<Reminder>
     */
    public function for(Organization $organization, Member $member): array
    {
        if ($member->role !== Role::Owner->value && $member->role !== Role::Admin->value) {
            return [];
        }
        $url = url('profitability').'?view=settings';
        $organizationId = $organization->getKey();

        $people = Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->where('role', '!=', Role::Placeholder->value)
            ->whereNotIn('id', MemberWorkWeek::query()
                ->select('member_id')
                ->where('organization_id', '=', $organizationId)
                ->where('effective_from', '<=', $this->closing->today()))
            ->count();
        $projects = Project::query()
            ->whereBelongsTo($organization, 'organization')
            ->where('is_billable', '=', true)
            ->whereNull('archived_at')
            ->whereNotIn('id', ProjectManager::query()->select('project_id')->where('organization_id', '=', $organizationId))
            ->whereNotIn('id', AbsenceProject::query()->select('project_id')->where('organization_id', '=', $organizationId))
            ->count();

        return array_values(array_filter([
            $people === 0 ? null : ReminderCopy::make(Reminder::PEOPLE, $url, [], $people),
            $projects === 0 ? null : ReminderCopy::make(Reminder::MANAGERS, $url, [], $projects),
            $this->hrIsSilent($organization) ? ReminderCopy::make(Reminder::HR, $url) : null,
        ]));
    }

    private function hrIsSilent(Organization $organization): bool
    {
        if (! $this->hr->serves($organization)) {
            return false;
        }
        $state = $this->hr->state($organization);
        if ($state === null || $state->enabled_at === null) {
            return false;
        }

        return ($state->last_success_at ?? $state->enabled_at) < now()->subHours(self::HR_SILENCE_HOURS);
    }
}
