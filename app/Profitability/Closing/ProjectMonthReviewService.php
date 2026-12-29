<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Profitability\Access\AccessScope;
use App\Profitability\Models\MemberMonthClosure;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\Models\TimeEntryProjectMove;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\ConsumptionQuery;
use App\Profitability\Reporting\LoggedHoursQuery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/**
 * One month of one project for its manager (WORK-05, P-03, O-03, UI-D35, UI-D36): how firm the figures are,
 * per person the assigned and logged hours, and which hours moved after the close. Callers pass a project
 * already resolved inside the organization and inside the caller's scope.
 *
 * The people list holds only who was assigned to the project or logged on it that month; a move names its
 * person even when none of their time stayed here. Of the other project of a move only the name leaves the
 * server, and only when the caller may view that project. The number of queries does not grow with the
 * number of people. Hours only, no money is read.
 *
 * Months and days are strings YYYY-MM-DD in the module's timezone, a month being its first day.
 *
 * @phpstan-type PersonRow array{member_id: string, name: string, is_placeholder: bool, assigned_seconds: int|null, logged_seconds: int, closed: bool, available_seconds: int|null, no_minimum: bool, elapsed_seconds: int|null}
 * @phpstan-type MoveRow array{member_id: string, name: string, direction: 'in'|'out', project_name: string|null, hidden: bool, seconds: int, date: string}
 */
class ProjectMonthReviewService
{
    public function __construct(
        private readonly ClosingSettings $settings,
        private readonly AvailabilityService $availability,
        private readonly LoggedHoursQuery $logged,
        private readonly ConsumptionQuery $consumption,
    ) {}

    /**
     * @param  string|null  $month  YYYY-MM-01; null or a future month answers the default one
     * @return array{data: array{month: string, state: string|null, closes_on: string|null, review_ends_on: string|null, final_from: string|null, people: list<PersonRow>, moves: list<MoveRow>}, meta: array{default_month: string, current_month: string, today: string}}
     */
    public function forMonth(Organization $organization, Project $project, ?string $month, AccessScope $scope): array
    {
        $calendar = $this->settings->calendarFor($organization->getKey());
        $today = $this->settings->today();
        $currentMonth = self::currentMonth($today);
        $defaultMonth = $this->defaultMonth($calendar, $today);
        if ($month === null || $month > $currentMonth) {
            $month = $defaultMonth;
        }
        // The organization's state of the month: what one person closed is told per person
        $state = $calendar->state($month, $today);

        return [
            'data' => [
                'month' => $month,
                'state' => $state?->value,
                'closes_on' => $state === null ? null : $calendar->closesOn($month),
                'review_ends_on' => $state === null ? null : $calendar->reviewEndsOn($month),
                'final_from' => $state === null ? null : self::date($calendar->reviewEndsOn($month))->addDay()->format('Y-m-d'),
                'people' => $this->people($organization, $project, $month, $state, $today),
                'moves' => $this->moves($organization, $project, $month, $scope),
            ],
            'meta' => [
                'default_month' => $defaultMonth,
                'current_month' => $currentMonth,
                'today' => $today,
            ],
        ];
    }

    /**
     * The previous month while it still has a deadline ahead, then the current one (UI-D35). A month
     * without a lock has no deadline.
     */
    public function defaultMonth(ClosingCalendar $calendar, string $today): string
    {
        $currentMonth = self::currentMonth($today);
        $previousMonth = self::date($currentMonth)->subMonthNoOverflow()->format('Y-m-d');
        $state = $calendar->state($previousMonth, $today);

        return $state === null || $state === MonthState::Final ? $currentMonth : $previousMonth;
    }

    /**
     * Everyone assigned to the project or with time on it that month, by name.
     *
     * @return list<PersonRow>
     */
    private function people(
        Organization $organization,
        Project $project,
        string $month,
        ?MonthState $state,
        string $today,
    ): array {
        /** @var array<string, int> $assigned */
        $assigned = [];
        ProjectAllocation::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('project_id', '=', $project->getKey())
            ->where('month', '=', $month)
            ->get(['member_id', 'planned_seconds'])
            ->each(function (ProjectAllocation $row) use (&$assigned): void {
                $assigned[$row->member_id] = $row->planned_seconds;
            });
        $logged = $this->logged->byMemberForProject(
            $organization->getKey(),
            $project->getKey(),
            self::date($month),
            self::date($month)->endOfMonth(),
            now()->toImmutable(),
            $this->logged->absenceProjectIds($organization),
        );

        $members = $this->members($organization, array_values(array_unique([...array_keys($assigned), ...array_keys($logged)])));
        /** @var list<string> $memberIds */
        $memberIds = array_values($members->map(static fn (Member $member): string => $member->getKey())->all());

        // A closure only shows while the month can still change for people
        $closed = $state === MonthState::Open
            ? MemberMonthClosure::query()
                ->where('organization_id', '=', $organization->getKey())
                ->where('month', '=', $month)
                ->whereIn('member_id', $memberIds)
                ->get(['member_id'])
                ->map(static fn (MemberMonthClosure $closure): string => $closure->member_id)
                ->all()
            : [];
        // Pace only makes sense while the month runs
        $isCurrentMonth = $month === self::currentMonth($today);
        $progress = $isCurrentMonth
            ? $this->availability->monthProgress($organization, $memberIds, self::date($today))
            : [];
        // The progress of the current month already carries the flag
        $noMinimum = $isCurrentMonth ? [] : $this->availability->noMinimumMonths($organization, $memberIds, [$month]);

        $people = [];
        foreach ($members as $member) {
            $memberId = $member->getKey();
            $people[] = [
                'member_id' => $memberId,
                'name' => $member->user->name,
                'is_placeholder' => $member->role === Role::Placeholder->value,
                'assigned_seconds' => $assigned[$memberId] ?? null,
                'logged_seconds' => $logged[$memberId] ?? 0,
                'closed' => in_array($memberId, $closed, true),
                'available_seconds' => $progress[$memberId]['available_seconds'] ?? null,
                'no_minimum' => $progress[$memberId]['no_minimum'] ?? $noMinimum[$memberId][$month] ?? false,
                'elapsed_seconds' => $progress[$memberId]['elapsed_seconds'] ?? null,
            ];
        }
        usort($people, static fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['member_id']]
            <=> [mb_strtolower($b['name']), $b['member_id']]);

        return $people;
    }

    /**
     * Hours of the month that changed project after their person's close, into or out of this project
     * (P-03): one line per person, direction, other project and local day of the change, latest first.
     * The other project's name only when the caller may view it, never its id (O-03). A deleted project
     * counts as one the caller may not view, not as time without a project. The unseen projects of one
     * person, direction and day share one line, so the lines do not tell them apart.
     *
     * @return list<MoveRow>
     */
    private function moves(Organization $organization, Project $project, string $month, AccessScope $scope): array
    {
        $projectId = $project->getKey();
        $moves = TimeEntryProjectMove::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('month', '=', $month)
            ->where(static fn (Builder $query): Builder => $query
                ->where('from_project_id', '=', $projectId)
                ->orWhere('to_project_id', '=', $projectId))
            ->get(['member_id', 'from_project_id', 'to_project_id', 'seconds', 'created_at']);
        if ($moves->isEmpty()) {
            return [];
        }

        $names = $this->visibleProjectNames($organization, $scope, array_values(array_filter(array_unique(
            [...$moves->pluck('from_project_id')->all(), ...$moves->pluck('to_project_id')->all()],
        ))));
        $members = $this->members($organization, array_values(array_unique(
            $moves->map(static fn (TimeEntryProjectMove $move): string => $move->member_id)->all(),
        )))->keyBy(static fn (Member $member): string => $member->getKey());
        $timezone = $this->consumption->timezone();

        /** @var array<string, MoveRow> $lines */
        $lines = [];
        foreach ($moves as $move) {
            $member = $members->get($move->member_id);
            if ($member === null || $move->created_at === null) {
                continue;
            }
            $direction = $move->to_project_id === $projectId ? 'in' : 'out';
            $otherId = $direction === 'in' ? $move->from_project_id : $move->to_project_id;
            $name = $otherId === null ? null : ($names[$otherId] ?? null);
            $hidden = $otherId !== null && $name === null;
            $date = $move->created_at->toImmutable()->setTimezone($timezone)->format('Y-m-d');

            $key = implode('|', [$move->member_id, $direction, $date, $hidden ? 'hidden' : ($otherId ?? 'none')]);
            $lines[$key] ??= [
                'member_id' => $move->member_id,
                'name' => $member->user->name,
                'direction' => $direction,
                'project_name' => $name,
                'hidden' => $hidden,
                'seconds' => 0,
                'date' => $date,
            ];
            $lines[$key]['seconds'] += $move->seconds;
        }

        $lines = array_values($lines);
        usort($lines, static fn (array $a, array $b): int => [$b['date'], mb_strtolower($a['name']), $a['member_id'], $a['direction'], $a['hidden'], (string) $a['project_name']]
            <=> [$a['date'], mb_strtolower($b['name']), $b['member_id'], $b['direction'], $b['hidden'], (string) $b['project_name']]);

        return $lines;
    }

    /**
     * The names of those projects the caller may view, by id. The others are simply absent.
     *
     * @param  list<string>  $projectIds
     * @return array<string, string>
     */
    private function visibleProjectNames(Organization $organization, AccessScope $scope, array $projectIds): array
    {
        $names = [];
        $projects = Project::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereIn('id', $projectIds)
            ->get();
        foreach ($projects as $project) {
            if ($scope->canViewProject($project)) {
                $names[$project->getKey()] = $project->name;
            }
        }

        return $names;
    }

    /**
     * Members of the organization with their user, in two queries whatever their number.
     *
     * @param  list<string>  $memberIds
     * @return Collection<int, Member>
     */
    private function members(Organization $organization, array $memberIds): Collection
    {
        return Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereIn('id', $memberIds)
            ->with('user')
            ->get();
    }

    private static function currentMonth(string $today): string
    {
        return substr($today, 0, 7).'-01';
    }

    /**
     * A Y-m-d string as midnight UTC: months and days here are plain calendar dates.
     */
    private static function date(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC')
            ?: throw new InvalidArgumentException('Invalid date.');
    }
}
