<?php

declare(strict_types=1);

namespace App\Profitability\Allocation;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\Reporting\AvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves allocation cells in one all-or-nothing transaction (D-01, D-04, D-15, D-16), from two entry points:
 * - save(): the changed cells of a project's "Team assignments" card (several people, one project);
 * - saveForMember(): the changed cells of one person's panel in the Occupancy tab (one person, several
 *   projects; owner request 2026-12-03).
 * The server is the only authority; both panels mirror the rule to warn early.
 *
 * Race safety (D-16): the first statements of the transaction take a transaction-level advisory lock per
 * affected member (cells and removals), in ascending member id order so two saves touching overlapping
 * people can never deadlock. Both entry points use the same key (LOCK_PREFIX plus the member id), so a
 * card save and a person-panel save for the same person serialize too. Only after every lock is held are the members, this project's rows, the
 * person's allocations on other projects and their availability read; a concurrent save for the same
 * person waits for the commit and then reads what it wrote (READ COMMITTED). The locks go with the
 * transaction.
 *
 * Per cell (AllocationRules::decide): keeping or lowering is always allowed; a new or raised value must fit
 * the person's free hours of the month (available minus allocated elsewhere). In saveForMember "elsewhere"
 * is the person's month total after the whole save minus the cell's new value (DC-2): stored rows of every
 * project, edited cells at their new value and removed projects at 0 from the current month on, so hours
 * can move between two projects of a full month in one save. A member without a working
 * week, and a placeholder, count as 0 available (D-12). A month with days without minimum hours has no
 * ceiling (O-02, O-03), except for a placeholder. Every failing cell is collected and one
 * ValidationException rolls the whole save back. planned_seconds 0 deletes the row (sparse table).
 *
 * History is read-only (D-14): a changed cell in a month before the current month (decided in the module's
 * timezone, Europe/Madrid) is rejected on `cells.{i}.month`; an unchanged past cell is a no-op. Removing a
 * person clears their rows on this project from the current month on (any month, also outside the card's
 * window, placeholders included) and keeps past months; removing a project from a person's panel clears
 * that person's rows on it the same way. Archived projects are allocated like active ones (D-15).
 *
 * Writes only project_allocations; organization_id always comes from the route organization.
 */
class AllocationService
{
    /** The advisory lock key of a person's allocations is this prefix plus the member id (D-16). */
    private const string LOCK_PREFIX = 'allocation:';

    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly AllocationTotalsQuery $totals,
    ) {}

    /**
     * @param  list<array{member_id: string, month: string, planned_seconds: int}>  $cells
     * @param  list<string>  $removedMemberIds
     * @param  CarbonImmutable  $today  today in the module's timezone (ConsumptionQuery::timezone())
     *
     * @throws ValidationException
     */
    public function save(Organization $organization, Project $project, array $cells, array $removedMemberIds, CarbonImmutable $today): void
    {
        $memberIds = [];
        foreach ($cells as $cell) {
            $memberIds[$cell['member_id']] = true;
        }
        foreach ($removedMemberIds as $memberId) {
            $memberIds[$memberId] = true;
        }
        $memberIds = array_keys($memberIds);
        sort($memberIds, SORT_STRING);
        if ($memberIds === []) {
            return;
        }

        $currentMonth = $today->startOfMonth()->format('Y-m-d');

        DB::transaction(function () use ($organization, $project, $cells, $removedMemberIds, $memberIds, $currentMonth): void {
            // D-16: every lock first, ascending, before anything about these people is read
            foreach ($memberIds as $memberId) {
                self::lock($memberId);
            }

            /** @var Collection<string, Member> $members */
            $members = Member::query()
                ->whereBelongsTo($organization, 'organization')
                ->whereIn('id', $memberIds)
                ->with('user')
                ->get()
                ->keyBy(fn (Member $member): string => $member->getKey());

            $months = array_values(array_unique(array_map(static fn (array $cell): string => $cell['month'], $cells)));
            $knownIds = array_values($members->keys()->all());
            $workingIds = array_values($members
                ->filter(fn (Member $member): bool => $member->role !== Role::Placeholder->value)
                ->keys()
                ->all());

            /** @var array<string, array<string, ProjectAllocation>> $existing */
            $existing = [];
            if ($knownIds !== [] && $months !== []) {
                ProjectAllocation::query()
                    ->where('organization_id', '=', $organization->getKey())
                    ->where('project_id', '=', $project->getKey())
                    ->whereIn('member_id', $knownIds)
                    ->whereIn('month', $months)
                    ->get()
                    ->each(function (ProjectAllocation $row) use (&$existing): void {
                        $existing[$row->member_id][$row->month->format('Y-m-d')] = $row;
                    });
            }
            $elsewhere = $knownIds === [] || $months === []
                ? []
                : $this->totals->assignedByMemberMonth($organization->getKey(), $months, $knownIds, $project->getKey());
            $workWeeks = $workingIds === [] || $months === [] ? [] : $this->availability->workWeeks($organization, $workingIds);
            $available = $workingIds === [] || $months === []
                ? []
                : $this->availability->monthsFor($organization, $workingIds, $months, $workWeeks);
            // Placeholders are not asked for: a former member never takes hours
            $noMinimum = $this->availability->noMinimumMonths($organization, $workingIds, $months, $workWeeks);

            /** @var array<string, list<string>> $errors */
            $errors = [];
            /** @var list<array{member_id: string, month: string, planned_seconds: int, row: ProjectAllocation|null}> $writes */
            $writes = [];
            foreach ($cells as $index => $cell) {
                $member = $members->get($cell['member_id']);
                if ($member === null) {
                    $errors['cells.'.$index.'.member_id'] = [self::label('validation.exists', ['attribute' => 'member id'])];

                    continue;
                }

                $row = $existing[$cell['member_id']][$cell['month']] ?? null;
                $existingSeconds = $row === null ? 0 : $row->planned_seconds;
                if ($cell['planned_seconds'] === $existingSeconds) {
                    continue;
                }
                if ($cell['month'] < $currentMonth) {
                    $errors['cells.'.$index.'.month'] = [self::label('profitability.assignments.past_note')];

                    continue;
                }

                $availableSeconds = $member->role === Role::Placeholder->value
                    ? 0
                    : ($available[$cell['member_id']][$cell['month']] ?? null);
                $decision = AllocationRules::decide(
                    $existingSeconds,
                    $cell['planned_seconds'],
                    $availableSeconds,
                    $elsewhere[$cell['member_id']][$cell['month']] ?? 0,
                    $noMinimum[$cell['member_id']][$cell['month']] ?? false,
                );
                if (! $decision['allowed']) {
                    $errors['cells.'.$index.'.planned_seconds'] = [self::overMessage($member, $cell['month'], $decision['ceiling_seconds'])];

                    continue;
                }

                $writes[] = $cell + ['row' => $row];
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            foreach ($writes as $write) {
                $this->write($organization, $project, $write);
            }

            if ($removedMemberIds !== []) {
                ProjectAllocation::query()
                    ->where('organization_id', '=', $organization->getKey())
                    ->where('project_id', '=', $project->getKey())
                    ->whereIn('member_id', $removedMemberIds)
                    ->where('month', '>=', $currentMonth)
                    ->delete();
            }
        });
    }

    /**
     * One person's changed cells on several projects and the projects removed from them, in one locked,
     * all-or-nothing save (the Occupancy person panel). The caller has already checked that every project
     * named here belongs to the organization and may be edited by the caller; an unknown project still
     * answers `cells.{i}.project_id` (defense in depth).
     *
     * @param  list<array{project_id: string, month: string, planned_seconds: int}>  $cells
     * @param  list<string>  $removedProjectIds
     * @param  CarbonImmutable  $today  today in the module's timezone (ConsumptionQuery::timezone())
     *
     * @throws ValidationException
     */
    public function saveForMember(Organization $organization, Member $member, array $cells, array $removedProjectIds, CarbonImmutable $today): void
    {
        if ($cells === [] && $removedProjectIds === []) {
            return;
        }

        $currentMonth = $today->startOfMonth()->format('Y-m-d');
        $memberId = $member->getKey();

        DB::transaction(function () use ($organization, $member, $memberId, $cells, $removedProjectIds, $currentMonth): void {
            // D-16: the same lock as save(), before anything about this person is read
            self::lock($memberId);

            $projectIds = [];
            foreach ($cells as $cell) {
                $projectIds[$cell['project_id']] = true;
            }
            foreach ($removedProjectIds as $projectId) {
                $projectIds[$projectId] = true;
            }
            /** @var Collection<string, Project> $projects */
            $projects = Project::query()
                ->whereBelongsTo($organization, 'organization')
                ->whereIn('id', array_keys($projectIds))
                ->get()
                ->keyBy(fn (Project $project): string => $project->getKey());

            $months = array_values(array_unique(array_map(static fn (array $cell): string => $cell['month'], $cells)));

            /** @var array<string, array<string, ProjectAllocation>> $stored month => project id => row */
            $stored = [];
            if ($months !== []) {
                ProjectAllocation::query()
                    ->where('organization_id', '=', $organization->getKey())
                    ->where('member_id', '=', $memberId)
                    ->whereIn('month', $months)
                    ->get()
                    ->each(function (ProjectAllocation $row) use (&$stored): void {
                        $stored[$row->month->format('Y-m-d')][$row->project_id] = $row;
                    });
            }
            $isPlaceholder = $member->role === Role::Placeholder->value;
            $workWeeks = $isPlaceholder || $months === [] ? [] : $this->availability->workWeeks($organization, [$memberId]);
            $available = $isPlaceholder || $months === []
                ? []
                : $this->availability->monthsFor($organization, [$memberId], $months, $workWeeks);
            $noMinimum = $isPlaceholder ? [] : $this->availability->noMinimumMonths($organization, [$memberId], $months, $workWeeks);

            // DC-2: the person's seconds per month and project once the whole save is applied
            $removed = array_fill_keys($removedProjectIds, true);
            /** @var array<string, array<string, int>> $after */
            $after = [];
            foreach ($stored as $month => $rows) {
                foreach ($rows as $projectId => $row) {
                    $after[$month][$projectId] = isset($removed[$projectId]) && $month >= $currentMonth ? 0 : $row->planned_seconds;
                }
            }
            foreach ($cells as $cell) {
                $after[$cell['month']][$cell['project_id']] = $cell['planned_seconds'];
            }

            /** @var array<string, list<string>> $errors */
            $errors = [];
            /** @var list<array{project: Project, write: array{member_id: string, month: string, planned_seconds: int, row: ProjectAllocation|null}}> $writes */
            $writes = [];
            foreach ($cells as $index => $cell) {
                $project = $projects->get($cell['project_id']);
                if ($project === null) {
                    $errors['cells.'.$index.'.project_id'] = [self::label('validation.exists', ['attribute' => 'project id'])];

                    continue;
                }

                $row = $stored[$cell['month']][$cell['project_id']] ?? null;
                $existingSeconds = $row === null ? 0 : $row->planned_seconds;
                if ($cell['planned_seconds'] === $existingSeconds) {
                    continue;
                }
                if ($cell['month'] < $currentMonth) {
                    $errors['cells.'.$index.'.month'] = [self::label('profitability.assignments.past_note')];

                    continue;
                }

                $availableSeconds = $isPlaceholder ? 0 : ($available[$memberId][$cell['month']] ?? null);
                $totalAfter = array_sum($after[$cell['month']] ?? []);
                $decision = AllocationRules::decide(
                    $existingSeconds,
                    $cell['planned_seconds'],
                    $availableSeconds,
                    $totalAfter - $cell['planned_seconds'],
                    $noMinimum[$memberId][$cell['month']] ?? false,
                );
                if (! $decision['allowed']) {
                    $errors['cells.'.$index.'.planned_seconds'] = [self::overMessage($member, $cell['month'], $decision['ceiling_seconds'])];

                    continue;
                }

                $writes[] = [
                    'project' => $project,
                    'write' => [
                        'member_id' => $memberId,
                        'month' => $cell['month'],
                        'planned_seconds' => $cell['planned_seconds'],
                        'row' => $row,
                    ],
                ];
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            foreach ($writes as $write) {
                $this->write($organization, $write['project'], $write['write']);
            }

            if ($removedProjectIds !== []) {
                ProjectAllocation::query()
                    ->where('organization_id', '=', $organization->getKey())
                    ->where('member_id', '=', $memberId)
                    ->whereIn('project_id', $removedProjectIds)
                    ->where('month', '>=', $currentMonth)
                    ->delete();
            }
        });
    }

    /**
     * The transaction-level advisory lock on one person's allocations (D-16), shared by both entry points.
     */
    private static function lock(string $memberId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', [self::LOCK_PREFIX.$memberId]);
    }

    /**
     * @param  array{member_id: string, month: string, planned_seconds: int, row: ProjectAllocation|null}  $write
     */
    private function write(Organization $organization, Project $project, array $write): void
    {
        $row = $write['row'];
        if ($write['planned_seconds'] === 0) {
            $row?->delete();

            return;
        }
        if ($row !== null) {
            $row->planned_seconds = $write['planned_seconds'];
            $row->save();

            return;
        }

        $row = new ProjectAllocation([
            'project_id' => $project->getKey(),
            'member_id' => $write['member_id'],
            'month' => $write['month'],
            'planned_seconds' => $write['planned_seconds'],
        ]);
        $row->id = $row->newUniqueId();
        $row->organization_id = $organization->getKey();
        $row->save();
    }

    /**
     * ":name has only :free free in :month. Assign :free or less." with the free hours floored to the
     * 30-minute input step, or ":name has no free hours in :month." when nothing is free (D-04, D-12).
     */
    private static function overMessage(Member $member, string $month, int $ceilingSeconds): string
    {
        $replace = [
            'name' => $member->user->name,
            'month' => self::monthLabel($month),
        ];
        if ($ceilingSeconds <= 0) {
            return self::label('profitability.assignments.no_free_error', $replace);
        }

        return self::label('profitability.assignments.over_error', $replace + ['free' => self::hours($ceilingSeconds)]);
    }

    /**
     * The month as "Mar 2027" in the app locale.
     */
    private static function monthLabel(string $month): string
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $month, 'UTC');
        if ($date === null) {
            return $month;
        }

        $localized = $date->locale(app()->getLocale());

        return $localized instanceof CarbonImmutable ? $localized->translatedFormat('M Y') : $date->format('M Y');
    }

    /**
     * Hours as the copy shows them: "12.5 h", "110 h" (PlanController::hours()).
     */
    private static function hours(int $seconds): string
    {
        $formatted = number_format($seconds / 3600, 2, '.', '');

        return rtrim(rtrim($formatted, '0'), '.').' h';
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function label(string $key, array $replace = []): string
    {
        $value = __($key, $replace);

        return is_string($value) ? $value : $key;
    }
}
