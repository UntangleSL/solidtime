<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

use App\Enums\TimeEntryType;
use App\Jobs\RecalculateSpentTimeForProject;
use App\Jobs\RecalculateSpentTimeForTask;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use App\Profitability\Models\MemberMonthClosure;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\ConsumptionQuery;
use App\Profitability\Reporting\LoggedHoursQuery;
use App\Service\BillingContract;
use App\Service\PermissionStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * "Move hours" (P-03, P-04, O-02, O-04): what one person's month holds, which projects it can go to, and
 * moving it there. Called by MoveHoursController for the caller's own member only; callers pass a member
 * already resolved inside the organization.
 *
 * A move changes the project of finished work time and what follows it (task, client, billable and rate).
 * Moving part of one entry splits it into two consecutive entries that cover exactly the old time (P-06,
 * SplitPlan), so the person's total does not change either way. It is all or nothing, and allowed for every
 * role until the month is final; after that Owner and Admin use the normal editor. Time on absence projects
 * is neither listed, moved nor a target, because moving it would change the total. Entries are matched by
 * organization, member and month together, so an unknown, a foreign and a changed id answer the same.
 *
 * Months are strings YYYY-MM-01. Hours only, no money is read into an answer.
 *
 * @phpstan-type EntryRow array{id: string, date: string, description: string, project: array{id: string, name: string, color: string}|null, seconds: int}
 * @phpstan-type TargetRow array{id: string, name: string, color: string, tasks: list<array{id: string, name: string}>}
 */
class MoveHoursService
{
    /** The least that can be split off an entry: a quarter of an hour. */
    public const int MIN_PART_SECONDS = 900;

    public function __construct(
        private readonly ClosingSettings $settings,
        private readonly ConsumptionQuery $consumption,
        private readonly LoggedHoursQuery $logged,
        private readonly AvailabilityService $availability,
        private readonly PermissionStore $permissionStore,
        private readonly BillingContract $billingContract,
        private readonly SplitPermit $splitPermit,
        private readonly ProjectMoveRecorder $recorder,
    ) {}

    /**
     * The person's finished work entries of the month, oldest first, and the projects they can move them to.
     *
     * @return array{data: array{month: string, state: string, review_ends_on: string, recorded_seconds: int, available_seconds: int|null, logged_seconds: int, entries: list<EntryRow>, targets: list<TargetRow>}, meta: array{today: string}}
     *
     * @throws ModelNotFoundException<MemberMonthClosure> for a month without a lock or in the future
     */
    public function entries(Organization $organization, Member $member, User $user, string $month): array
    {
        $calendar = $this->startedCalendar($organization, $month);
        $today = $this->settings->today();
        $memberId = $member->getKey();
        $state = $calendar->state($month, $today, $this->settings->isClosedByPerson($memberId, $month));
        assert($state !== null);

        $absenceProjectIds = $this->logged->absenceProjectIds($organization);
        $entries = $this->entryRows($organization, $member, $month, $absenceProjectIds);
        $logged = $this->logged->byMemberMonth(
            $organization->getKey(),
            self::date($month),
            self::date($month)->endOfMonth(),
            now()->toImmutable(),
            $absenceProjectIds,
        )[$memberId][$month] ?? 0;

        return [
            'data' => [
                'month' => $month,
                'state' => $state->value,
                'review_ends_on' => $calendar->reviewEndsOn($month),
                'recorded_seconds' => array_sum(array_column($entries, 'seconds')),
                'available_seconds' => $this->availability->monthsFor($organization, [$memberId], [$month])[$memberId][$month] ?? null,
                'logged_seconds' => $logged,
                'entries' => $entries,
                'targets' => $this->targets($organization, $user, $absenceProjectIds),
            ],
            'meta' => ['today' => $today],
        ];
    }

    /**
     * Only a month that has started and that locks apply to exists here.
     *
     * @throws ModelNotFoundException<MemberMonthClosure>
     */
    public function assertStarted(Organization $organization, string $month): void
    {
        $this->startedCalendar($organization, $month);
    }

    /**
     * Moves the listed entries of the person to the project, all of them or none.
     *
     * @param  list<string>  $entryIds  distinct ids
     * @param  int|null  $seconds  how much of the one listed entry moves; null or its duration moves it whole
     *
     * @throws ModelNotFoundException<MemberMonthClosure> for a month without a lock or in the future
     * @throws ValidationException on `month`, `entry_ids`, `project_id`, `task_id` or `seconds`
     */
    public function move(
        Organization $organization,
        Member $member,
        User $user,
        string $month,
        array $entryIds,
        string $projectId,
        ?string $taskId,
        ?int $seconds,
    ): void {
        [$projectIds, $taskIds] = DB::transaction(function () use ($organization, $member, $user, $month, $entryIds, $projectId, $taskId, $seconds): array {
            $this->assertNotFinal($organization, $month);

            $absenceProjectIds = $this->logged->absenceProjectIds($organization);
            // Locked in id order: a second request for the same entry waits and then reads the new row
            $entries = $this->movableEntries($organization, $member, $month, $absenceProjectIds)
                ->whereIn('id', $entryIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            if ($entries->count() !== count($entryIds)) {
                throw self::invalid('entry_ids', 'profitability.my_assignments.move.errors.changed');
            }

            $target = $this->targetProjects($organization, $user, $absenceProjectIds)->whereKey($projectId)->first();
            if ($target === null) {
                throw self::invalid('project_id', 'validation.exists', ['attribute' => 'project id']);
            }
            if ($entries->contains(static fn (TimeEntry $entry): bool => $entry->project_id === $target->getKey())) {
                throw self::invalid('project_id', 'profitability.my_assignments.move.same_project', ['project' => $target->name]);
            }
            $task = $this->targetTask($organization, $target, $taskId);
            $canSetBillable = $this->billingContract->canUseBillableRates($organization);

            $projectIds = [$target->getKey()];
            $taskIds = [$task?->getKey()];
            foreach ($entries as $entry) {
                $projectIds[] = $entry->project_id;
                $taskIds[] = $entry->task_id;

                if ($seconds === null || $seconds === self::duration($entry)) {
                    $this->assign($entry, $target, $task, $canSetBillable);
                    $entry->save();
                } else {
                    $this->movePart($entry, $seconds, $target, $task, $canSetBillable);
                }
            }

            return [array_filter($projectIds), array_filter($taskIds)];
        });

        $this->recalculateSpentTime($projectIds, $taskIds);
    }

    /**
     * Splits the locked entry: it keeps its project (and its Outlook link) with the rest of the time, and a
     * new entry with the same description, tags, type and person takes `seconds` to the target. The pieces
     * cover exactly the old time, so core's overlap check is not run.
     *
     * @throws ValidationException on `seconds`
     */
    private function movePart(TimeEntry $entry, int $seconds, Project $target, ?Task $task, bool $canSetBillable): void
    {
        $duration = self::duration($entry);
        $end = $entry->end;
        if ($end === null || $seconds < self::MIN_PART_SECONDS || $seconds > $duration) {
            throw self::invalid('seconds', 'profitability.my_assignments.move.errors.part_range', [
                'h' => ClosingCopy::hours($duration),
            ]);
        }
        $plan = SplitPlan::for($entry->start->toImmutable(), $end->toImmutable(), $seconds, $this->consumption->timezone()->getName());
        if ($plan === null) {
            throw self::invalid('seconds', 'profitability.my_assignments.move.errors.month_boundary');
        }

        $piece = new TimeEntry;
        $piece->organization_id = $entry->organization_id;
        $piece->user_id = $entry->user_id;
        $piece->member_id = $entry->member_id;
        $piece->description = $entry->description;
        $piece->tags = $entry->tags;
        $piece->type = $entry->type;
        $piece->is_imported = $entry->is_imported;
        $piece->start = Carbon::instance($plan->movedStart);
        $piece->end = Carbon::instance($plan->movedEnd);
        // A new entry: without billable rates it can not be billable, as in core's create
        $piece->billable = false;
        $this->assign($piece, $target, $task, $canSetBillable);

        // Without the permit the guard refuses both writes; it never outlives them
        $this->splitPermit->allow($entry, $plan->keptStart, $plan->keptEnd);
        $this->splitPermit->allow($piece, $plan->movedStart, $plan->movedEnd);
        try {
            $entry->start = Carbon::instance($plan->keptStart);
            $entry->end = Carbon::instance($plan->keptEnd);
            $entry->save();
            $piece->save();
        } finally {
            $this->splitPermit->forget($entry);
            $this->splitPermit->forget($piece);
        }

        // Neither write changes a project, so the updated listener sees nothing: the record is written here
        $this->recorder->record($piece, $entry->project_id);
    }

    /**
     * The project, task and client of an entry, with billable and its rate following the project. An
     * organization without billable rates can keep or remove the flag, never set it (core's rule).
     */
    private function assign(TimeEntry $entry, Project $target, ?Task $task, bool $canSetBillable): void
    {
        $entry->project_id = $target->getKey();
        $entry->task_id = $task?->getKey();
        $entry->client_id = $target->client_id;
        $entry->billable = (bool) $target->is_billable && ($canSetBillable || $entry->billable);
        $entry->setComputedAttributeValue('billable_rate');
    }

    /**
     * @param  array<int, string>  $projectIds  old and new projects of the moved entries
     * @param  array<int, string>  $taskIds  old and new tasks of the moved entries
     */
    private function recalculateSpentTime(array $projectIds, array $taskIds): void
    {
        foreach (Project::query()->whereKey(array_values(array_unique($projectIds)))->get() as $project) {
            RecalculateSpentTimeForProject::dispatch($project);
        }
        foreach (Task::query()->whereKey(array_values(array_unique($taskIds)))->get() as $task) {
            RecalculateSpentTimeForTask::dispatch($task);
        }
    }

    /**
     * @throws ValidationException when the review of the month has ended
     */
    private function assertNotFinal(Organization $organization, string $month): void
    {
        $calendar = $this->startedCalendar($organization, $month);
        if ($calendar->state($month, $this->settings->today()) !== MonthState::Final) {
            return;
        }

        throw self::invalid('month', 'profitability.my_assignments.move.errors.review_ended', [
            'month' => ClosingCopy::month($month),
            'date' => ClosingCopy::date($calendar->reviewEndsOn($month)),
        ]);
    }

    /**
     * @throws ModelNotFoundException<MemberMonthClosure>
     */
    private function startedCalendar(Organization $organization, string $month): ClosingCalendar
    {
        $calendar = $this->settings->calendarFor($organization->getKey());
        $currentMonth = substr($this->settings->today(), 0, 7).'-01';
        if (! $calendar->appliesTo($month) || $month > $currentMonth) {
            throw (new ModelNotFoundException)->setModel(MemberMonthClosure::class);
        }

        return $calendar;
    }

    /**
     * The person's finished work entries that start in the month (local time) and are not on an absence
     * project; time without a project belongs here (O-02).
     *
     * @param  list<string>  $absenceProjectIds
     * @return Builder<TimeEntry>
     */
    private function movableEntries(Organization $organization, Member $member, string $month, array $absenceProjectIds): Builder
    {
        $from = CarbonImmutable::parse($month, $this->consumption->timezone())->startOfDay();

        return TimeEntry::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $member->getKey())
            ->where('start', '>=', $from->utc()->format('Y-m-d H:i:s'))
            ->where('start', '<', $from->addMonthNoOverflow()->utc()->format('Y-m-d H:i:s'))
            ->where('type', '=', TimeEntryType::Work->value)
            ->whereNotNull('end')
            ->where(static function (Builder $query) use ($absenceProjectIds): void {
                $query->whereNull('project_id')->orWhereNotIn('project_id', $absenceProjectIds);
            });
    }

    /**
     * @param  list<string>  $absenceProjectIds
     * @return list<EntryRow>
     */
    private function entryRows(Organization $organization, Member $member, string $month, array $absenceProjectIds): array
    {
        $entries = $this->movableEntries($organization, $member, $month, $absenceProjectIds)
            ->orderBy('start')
            ->orderBy('id')
            ->get(['id', 'description', 'start', 'end', 'project_id']);

        // The names of the person's own time, also of a project they can no longer log on
        $projects = Project::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereKey($entries->pluck('project_id')->filter()->unique()->values()->all())
            ->get(['id', 'name', 'color'])
            ->keyBy('id');
        $timezone = $this->consumption->timezone();

        $rows = [];
        foreach ($entries as $entry) {
            $project = $entry->project_id === null ? null : $projects->get($entry->project_id);
            $rows[] = [
                'id' => $entry->id,
                'date' => $entry->start->toImmutable()->setTimezone($timezone)->format('Y-m-d'),
                'description' => $entry->description,
                'project' => $project === null ? null : ['id' => $project->id, 'name' => $project->name, 'color' => $project->color],
                'seconds' => self::duration($entry),
            ];
        }

        return $rows;
    }

    /**
     * The projects the person can move time to: those the core editor would accept from them
     * (TimeEntryUpdateRequest), without archived and absence projects.
     *
     * @param  list<string>  $absenceProjectIds
     * @return Builder<Project>
     */
    private function targetProjects(Organization $organization, User $user, array $absenceProjectIds): Builder
    {
        $query = Project::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereNull('archived_at')
            ->whereNotIn('id', $absenceProjectIds);

        if (! $this->permissionStore->userHas($organization, $user, 'time-entries:update:all')
            && ! $this->permissionStore->userHas($organization, $user, 'projects:view:all')) {
            $query->visibleByEmployee($user);
        }

        return $query;
    }

    /**
     * The allowed projects by name, each with its tasks that are not done.
     *
     * @param  list<string>  $absenceProjectIds
     * @return list<TargetRow>
     */
    private function targets(Organization $organization, User $user, array $absenceProjectIds): array
    {
        $projects = $this->targetProjects($organization, $user, $absenceProjectIds)
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $tasks = [];
        $rows = Task::query()
            ->whereIn('project_id', $projects->modelKeys())
            ->whereNull('done_at')
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'project_id']);
        foreach ($rows as $task) {
            $tasks[$task->project_id][] = ['id' => $task->id, 'name' => $task->name];
        }

        $targets = [];
        foreach ($projects as $project) {
            $targets[] = [
                'id' => $project->id,
                'name' => $project->name,
                'color' => $project->color,
                'tasks' => $tasks[$project->id] ?? [],
            ];
        }

        return $targets;
    }

    /**
     * @throws ValidationException when the task is not one of the target project
     */
    private function targetTask(Organization $organization, Project $target, ?string $taskId): ?Task
    {
        if ($taskId === null) {
            return null;
        }

        $task = Task::query()
            ->whereBelongsTo($organization, 'organization')
            ->where('project_id', '=', $target->getKey())
            ->whereKey($taskId)
            ->first();
        if ($task === null) {
            throw self::invalid('task_id', 'validation.exists', ['attribute' => 'task id']);
        }

        return $task;
    }

    private static function duration(TimeEntry $entry): int
    {
        return $entry->end === null ? 0 : max(0, $entry->end->getTimestamp() - $entry->start->getTimestamp());
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function invalid(string $field, string $key, array $replace = []): ValidationException
    {
        return ValidationException::withMessages([$field => [ClosingCopy::text($key, $replace)]]);
    }

    /**
     * A Y-m-d string as midnight UTC: months here are plain calendar dates.
     */
    private static function date(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC')
            ?: throw new InvalidArgumentException('Invalid date.');
    }
}
