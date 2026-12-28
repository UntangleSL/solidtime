<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability\Support;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Profitability\Models\AbsenceProject;
use App\Profitability\Models\ClosingLength;
use App\Profitability\Models\ClosingSetting;
use App\Profitability\Models\MemberMonthClosure;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\Models\ProjectAllocation;
use Illuminate\Support\Carbon;

/**
 * Fixtures for every closing feature test.
 *
 * Create them before authenticating: ClosedMonthGuard ignores writes without a signed-in user, so
 * entries of a locked month can only be set up that way.
 */
trait InteractsWithClosing
{
    /**
     * Turns the locks on from $firstMonth. A lengths row, from that month, only when a length is given.
     */
    protected function closingSettings(
        Organization $organization,
        string $firstMonth = '2027-01-01',
        ?int $closeDays = null,
        ?int $reviewDays = null,
    ): ClosingSetting {
        $setting = new ClosingSetting(['first_locked_month' => $firstMonth]);
        $setting->forceFill(['organization_id' => $organization->getKey()])->save();

        if ($closeDays !== null || $reviewDays !== null) {
            $lengths = new ClosingLength([
                'from_month' => $firstMonth,
                'close_days' => $closeDays ?? 7,
                'review_days' => $reviewDays ?? 23,
            ]);
            $lengths->forceFill(['organization_id' => $organization->getKey()])->save();
        }

        return $setting;
    }

    protected function closeMonth(Member $member, string $month): MemberMonthClosure
    {
        $closure = new MemberMonthClosure([
            'member_id' => $member->getKey(),
            'month' => $month,
            'closed_at' => Carbon::now(),
            'closed_by_user_id' => $member->user_id,
        ]);
        $closure->forceFill(['organization_id' => $member->organization_id])->save();

        return $closure;
    }

    /**
     * One more person of the organization, with it as current team.
     *
     * @return object{user: User, member: Member}
     */
    protected function memberOf(Organization $organization, Role $role, string $name = ''): object
    {
        $user = User::factory()->create($name === '' ? [] : ['name' => $name]);
        $member = Member::factory()->forUser($user)->forOrganization($organization)->role($role)->create();
        $user->currentOrganization()->associate($organization);
        $user->save();

        return (object) ['user' => $user, 'member' => $member];
    }

    /**
     * A finished, non-billable work entry without description or tags.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function workEntry(
        Member $member,
        ?Project $project,
        string $startUtc,
        int $seconds,
        array $overrides = [],
    ): TimeEntry {
        return TimeEntry::factory()
            ->forMember($member)
            ->forProject($project)
            ->startWithDuration(Carbon::parse($startUtc, 'UTC'), $seconds)
            ->create(array_merge(['description' => '', 'billable' => false], $overrides));
    }

    protected function absenceProject(Organization $organization): Project
    {
        $project = Project::factory()->forOrganization($organization)->create(['name' => 'Absence']);
        $marker = new AbsenceProject(['project_id' => $project->getKey()]);
        $marker->forceFill(['organization_id' => $organization->getKey()])->save();

        return $project;
    }

    protected function workWeek(Member $member, string $effectiveFrom, int $weeklyHours): MemberWorkWeek
    {
        $workWeek = new MemberWorkWeek([
            'member_id' => $member->getKey(),
            'effective_from' => $effectiveFrom,
            'weekly_seconds' => $weeklyHours * 3600,
            'chargeability_target_percent' => 80,
        ]);
        $workWeek->forceFill(['organization_id' => $member->organization_id])->save();

        return $workWeek;
    }

    protected function allocate(Member $member, Project $project, string $month, int $hours): ProjectAllocation
    {
        $allocation = new ProjectAllocation([
            'project_id' => $project->getKey(),
            'member_id' => $member->getKey(),
            'month' => $month,
            'planned_seconds' => $hours * 3600,
        ]);
        $allocation->forceFill(['organization_id' => $member->organization_id])->save();

        return $allocation;
    }
}
