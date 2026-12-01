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
 * Saves the changed cells of a project's "Team assignments" card in one all-or-nothing transaction
 * (D-01, D-04, D-15, D-16). The server is the only authority; the card mirrors the rule to warn early.
 *
 * Race safety (D-16): the first statements of the transaction take a transaction-level advisory lock per
 * affected member (cells and removals), in ascending member id order so two saves touching overlapping
 * people can never deadlock. Only after every lock is held are the members, this project's rows, the
 * person's allocations on other projects and their availability read; a concurrent save for the same
 * person waits for the commit and then reads what it wrote (READ COMMITTED). The locks go with the
 * transaction.
 *
 * Per cell (AllocationRules::decide): keeping or lowering is always allowed; a new or raised value must fit
 * the person's free hours of the month (available minus allocated elsewhere). A member without a working
 * week, and a placeholder, count as 0 available (D-12). Every failing cell is collected and one
 * ValidationException rolls the whole save back. planned_seconds 0 deletes the row (sparse table).
 *
 * History is read-only (D-14): a changed cell in a month before the current month (decided in the module's
 * timezone, Europe/Madrid) is rejected on `cells.{i}.month`; an unchanged past cell is a no-op. Removing a
 * person clears their rows on this project from the current month on (any month, also outside the card's
 * window, placeholders included) and keeps past months.
 *
 * Writes only project_allocations; organization_id always comes from the route organization.
 */
class AllocationService
{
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
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['allocation:'.$memberId]);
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
            $available = $workingIds === [] || $months === []
                ? []
                : $this->availability->monthsFor($organization, $workingIds, $months);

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
