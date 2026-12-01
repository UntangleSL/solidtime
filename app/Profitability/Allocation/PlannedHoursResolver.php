<?php

declare(strict_types=1);

namespace App\Profitability\Allocation;

use App\Models\Project;
use App\Profitability\Enums\ContractSchedule;
use App\Profitability\Models\ContractPeriod;
use App\Profitability\Models\ContractPeriodMonth;
use App\Profitability\Models\ProjectContract;
use App\Profitability\Periods\PeriodBounds;
use App\Profitability\Periods\PeriodCalendar;
use App\Profitability\Periods\PlanDistributor;
use Carbon\CarbonImmutable;

/**
 * The planned hours of a project per month (D-02): the target the people allocated to it are compared with.
 *
 * - A month inside a stored contract period gets the sum of its stored plan months (contract_period_months).
 * - A month after the last stored period of a renewing contract whose project is not archived gets a
 *   read-only projection of the next periods from the contract terms (D-14, A9), computed exactly like
 *   PeriodMaterializer would create them: stub prorated, even split over the months, resume_on honoured,
 *   nothing past the end date. The materializer creates only up to one period after today, so without the
 *   projection most months of a six-month window would wrongly read "No plan this month".
 * - Any other month (no contract, before the first period, archived project, past the end date) is null.
 *
 * Read-only: it never creates periods or plan months. The caller materializes first (PeriodMaterializer::
 * ensureThrough), as ProjectSummaryController does.
 */
class PlannedHoursResolver
{
    /** Upper bound of projected periods in one call (a window decades ahead cannot loop without bound). */
    public const int MAX_PROJECTED_PERIODS = 120;

    public function __construct(
        private readonly PeriodCalendar $calendar,
        private readonly PlanDistributor $distributor,
    ) {}

    /**
     * @param  list<string>  $months  requested months as Y-m-01
     * @return array<string, int|null> planned seconds keyed by the requested Y-m-01 months
     */
    public function forProject(Project $project, array $months): array
    {
        /** @var array<string, int|null> $planned */
        $planned = [];
        foreach ($months as $month) {
            $planned[self::monthKey($month)] = null;
        }
        if ($planned === []) {
            return [];
        }

        /** @var ProjectContract|null $contract */
        $contract = ProjectContract::query()
            ->where('organization_id', '=', $project->organization_id)
            ->where('project_id', '=', $project->getKey())
            ->first();
        if ($contract === null) {
            return $planned;
        }

        /** @var ContractPeriod|null $last */
        $last = ContractPeriod::query()
            ->where('contract_id', '=', $contract->getKey())
            ->orderByDesc('starts_on')
            ->first();
        if ($last === null) {
            return $planned;
        }

        $stored = ContractPeriodMonth::query()
            ->whereIn('period_id', ContractPeriod::query()->select('id')->where('contract_id', '=', $contract->getKey()))
            ->whereIn('month', array_keys($planned))
            ->get(['month', 'planned_seconds']);
        foreach ($stored as $row) {
            $key = $row->month->format('Y-m-01');
            $planned[$key] = ($planned[$key] ?? 0) + $row->planned_seconds;
        }

        if ($project->archived_at !== null || ! $contract->schedule->isRenewing()) {
            return $planned;
        }

        $lastStoredDate = $last->ends_on->format('Y-m-d');
        $later = array_filter(
            array_keys($planned),
            static fn (string $month): bool => $month > $lastStoredDate,
        );
        if ($later === []) {
            return $planned;
        }

        $projected = $this->projectMonths(
            $contract->schedule,
            new PeriodBounds($last->starts_on, $last->ends_on, false),
            $contract->ends_on,
            $contract->resume_on,
            $contract->budget_seconds,
            max($later),
        );
        foreach ($later as $month) {
            if ($planned[$month] === null && isset($projected[$month])) {
                $planned[$month] = $projected[$month];
            }
        }

        return $planned;
    }

    /**
     * The plan of the periods after $last, as PeriodMaterializer would create them, up to the period that
     * contains $lastMonth. Pure: no database, no clock.
     *
     * @param  PeriodBounds  $last  the last stored period
     * @param  string  $lastMonth  the last month that is needed (Y-m-01)
     * @return array<string, int> planned seconds keyed by Y-m-01, in month order
     */
    public function projectMonths(
        ContractSchedule $schedule,
        PeriodBounds $last,
        ?CarbonImmutable $endsOn,
        ?CarbonImmutable $resumeOn,
        int $budgetSeconds,
        string $lastMonth,
    ): array {
        $limit = self::monthKey($lastMonth);
        $planned = [];
        $bounds = $last;
        for ($i = 0; $i < self::MAX_PROJECTED_PERIODS; $i++) {
            $bounds = $this->calendar->next($schedule, $bounds, $endsOn, $resumeOn);
            if ($bounds === null || $bounds->startsOn->format('Y-m-01') > $limit) {
                break;
            }

            $periodSeconds = $bounds->isStub
                ? $this->calendar->prorateSeconds($budgetSeconds, $schedule, $bounds->startsOn)
                : $budgetSeconds;
            $months = $this->calendar->months($bounds);
            $split = $this->distributor->evenSplit($periodSeconds, count($months));
            foreach ($months as $index => $month) {
                $planned[$month->format('Y-m-01')] = $split[$index];
            }
        }

        return $planned;
    }

    /**
     * The first day of the month of a Y-m-d (or Y-m) string, as Y-m-01.
     */
    private static function monthKey(string $month): string
    {
        return substr($month, 0, 7).'-01';
    }
}
