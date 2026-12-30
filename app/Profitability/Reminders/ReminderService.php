<?php

declare(strict_types=1);

namespace App\Profitability\Reminders;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;

/**
 * Everything one person has pending in one organization (R-01): their own time first, then their projects,
 * then the configuration. The page, the count of the sidebar and the Monday email all read it here.
 */
class ReminderService
{
    public function __construct(
        private readonly PersonalReminders $personal,
        private readonly ProjectReminders $projects,
        private readonly SetupReminders $setup,
    ) {}

    /**
     * @return list<Reminder>
     */
    public function for(Organization $organization, Member $member): array
    {
        if ($member->role === Role::Placeholder->value) {
            return [];
        }

        return [
            ...$this->personal->for($organization, $member),
            ...$this->projects->for($organization, $member),
            ...$this->setup->for($organization, $member),
        ];
    }
}
