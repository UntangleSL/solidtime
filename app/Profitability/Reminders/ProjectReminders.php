<?php

declare(strict_types=1);

namespace App\Profitability\Reminders;

use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Profitability\Access\AccessScope;
use App\Profitability\Closing\ClosingCopy;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Closing\MonthState;
use App\Profitability\Models\ClientAccountManager;
use App\Profitability\Models\ContractPeriod;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\Models\ProjectContract;
use App\Profitability\Models\ProjectManager;
use App\Profitability\Periods\PeriodCalendar;
use App\Profitability\Periods\PeriodMaterializer;
use App\Profitability\Reporting\ProjectBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What needs a look in the projects a person answers for (R-03), by assignment and never by role: an Owner
 * or Admin gets these only for their own projects and clients. Only projects under contract that are not
 * archived. Hours only: the balance is read with a scope without money.
 */
class ProjectReminders
{
    private const int TOLERANCE_SECONDS = 1800;

    private const int CONTRACT_NOTICE_DAYS = 30;

    private const int REVIEW_NOTICE_DAYS = 5;

    public function __construct(
        private readonly ClosingSettings $closing,
        private readonly PeriodMaterializer $materializer,
        private readonly ProjectBalanceService $balance,
    ) {}

    /**
     * @return list<Reminder>
     */
    public function for(Organization $organization, Member $member): array
    {
        $managed = array_fill_keys(ProjectManager::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $member->getKey())
            ->pluck('project_id')->all(), true);
        $clients = array_fill_keys(ClientAccountManager::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $member->getKey())
            ->pluck('client_id')->all(), true);
        if ($managed === [] && $clients === []) {
            return [];
        }

        $projects = Project::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereNull('archived_at')
            ->where(fn (Builder $query): Builder => $query
                ->whereIn('id', array_keys($managed))
                ->orWhereIn('client_id', array_keys($clients)))
            ->orderBy('name')
            ->orderBy('id')
            ->get();
        $contracts = ProjectContract::query()
            ->where('organization_id', '=', $organization->getKey())
            ->whereIn('project_id', $projects->modelKeys())
            ->get()
            ->keyBy('project_id');

        $today = ReminderDates::date($this->closing->today());
        $items = [];
        foreach ($projects as $project) {
            $contract = $contracts->get($project->getKey());
            if ($contract !== null) {
                $isManager = isset($managed[$project->getKey()]);
                $isAccount = isset($clients[(string) $project->client_id]);
                array_push($items, ...$this->project($organization, $project, $contract, $today, $isManager, $isAccount));
            }
        }
        if ($managed !== []) {
            array_push($items, ...$this->reviews($organization, $today->format('Y-m-d')));
        }

        return $items;
    }

    /**
     * @return list<Reminder>
     */
    private function project(Organization $organization, Project $project, ProjectContract $contract, CarbonImmutable $today, bool $isManager, bool $isAccount): array
    {
        $url = route('projects.show', ['project' => $project->getKey()]);
        $name = ['project' => $project->name];
        $items = [];

        $endsOn = $contract->ends_on?->format('Y-m-d');
        if ($isAccount && $endsOn !== null) {
            $days = ReminderDates::daysUntil($today->format('Y-m-d'), $endsOn);
            if ($days >= 0 && $days <= self::CONTRACT_NOTICE_DAYS) {
                $items[] = ReminderCopy::make(Reminder::CONTRACT_ENDS, $url, [...$name, 'date' => ClosingCopy::date($endsOn)]);
            }
        }

        $this->materializer->ensureThrough($contract, $today);
        $period = ContractPeriod::query()
            ->where('contract_id', '=', $contract->getKey())
            ->orderByDesc('starts_on')
            ->get()
            ->first(fn (ContractPeriod $item): bool => $item->stateOn($today) === PeriodCalendar::STATE_CURRENT);
        if ($period === null) {
            return $items;
        }
        $balance = $this->balance->periodBalance($project, $contract, $period, AccessScope::none(), $today, now()->toImmutable());

        $over = $balance['consumed_seconds'] - $balance['budget_seconds'];
        if ($balance['budget_seconds'] > 0 && $over >= self::TOLERANCE_SECONDS) {
            $items[] = ReminderCopy::make(Reminder::PROJECT_OVER, $url, [
                ...$name,
                'h' => ClosingCopy::hours($over),
                'sold' => ClosingCopy::hours($balance['budget_seconds']),
            ]);
        }
        if (! $isManager) {
            return $items;
        }

        $month = $today->format('Y-m-01');
        $row = null;
        foreach ($balance['months'] as $candidate) {
            if ($candidate['month'] === $month) {
                $row = $candidate;
            }
        }
        if ($row === null) {
            return $items;
        }
        $replace = [...$name, 'month' => ClosingCopy::month($month)];
        if ($row['planned_seconds'] === 0) {
            if ($row['consumed_seconds'] >= self::TOLERANCE_SECONDS) {
                $items[] = ReminderCopy::make(Reminder::UNPLANNED, $url, [...$replace, 'h' => ClosingCopy::hours($row['consumed_seconds'])]);
            }

            return $items;
        }
        $assigned = (int) ProjectAllocation::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('project_id', '=', $project->getKey())
            ->where('month', '=', $month)
            ->sum('planned_seconds');
        if (abs($assigned - $row['planned_seconds']) >= self::TOLERANCE_SECONDS) {
            $items[] = ReminderCopy::make(Reminder::PLAN_MISMATCH, $url, [
                ...$replace,
                'assigned' => ClosingCopy::hours($assigned),
                'planned' => ClosingCopy::hours($row['planned_seconds']),
            ]);
        }

        return $items;
    }

    /**
     * @return list<Reminder>
     */
    private function reviews(Organization $organization, string $today): array
    {
        $calendar = $this->closing->calendarFor($organization->getKey());
        $items = [];
        foreach ($calendar->endedMonthsInPlay(substr($today, 0, 7).'-01', $today) as $month) {
            $endsOn = $calendar->reviewEndsOn($month);
            if ($calendar->state($month, $today) === MonthState::Review
                && ReminderDates::daysUntil($today, $endsOn) <= self::REVIEW_NOTICE_DAYS) {
                $items[] = ReminderCopy::make(Reminder::REVIEW, url('profitability').'?view=projects', [
                    'month' => ClosingCopy::month($month),
                    'date' => ClosingCopy::date($endsOn),
                ]);
            }
        }

        return $items;
    }
}
