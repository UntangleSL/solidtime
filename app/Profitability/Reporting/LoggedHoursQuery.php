<?php

declare(strict_types=1);

namespace App\Profitability\Reporting;

use App\Enums\TimeEntryType;
use App\Models\Organization;
use App\Models\TimeEntry;
use App\Profitability\Models\AbsenceProject;
use App\Service\TimezoneService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;

/**
 * Logged hours of the Phase 9 views (Occupancy, My assignments): work time on projects, excluding the
 * marked absence projects (D-14, Assumption A7). Breaks, time without a project and time on Vacaciones or
 * Festivo never count; the calendar is the single source of absence (D-08).
 *
 * Same conventions as ConsumptionQuery and ChargeabilityQuery: an entry belongs to the local month (or
 * date) its start falls in, in the profitability timezone; a running entry counts up to now; every sum is
 * exact and rounded once. One read-only, set-based statement per call, never one per member or month.
 *
 * Seconds only: no cost or money column is read or joined here.
 */
class LoggedHoursQuery
{
    public function __construct(
        private readonly ConsumptionQuery $consumption,
        private readonly TimezoneService $timezoneService,
    ) {}

    /**
     * The ids of the organization's marked absence projects (only projects that belong to it).
     *
     * @return list<string>
     */
    public function absenceProjectIds(Organization $organization): array
    {
        /** @var list<string> $ids */
        $ids = AbsenceProject::query()
            ->where('organization_id', '=', $organization->getKey())
            ->whereHas('project', fn (Builder $project): Builder => $project->whereBelongsTo($organization, 'organization'))
            ->orderBy('project_id')
            ->pluck('project_id')
            ->values()
            ->all();

        return $ids;
    }

    /**
     * Logged seconds per member and local month (Y-m-01). Members and months without logged time are absent.
     *
     * @param  CarbonImmutable  $fromDate  first local date counted (inclusive)
     * @param  CarbonImmutable  $toDate  last local date counted (inclusive)
     * @param  list<string>  $absenceProjectIds
     * @return array<string, array<string, int>> member id => month (Y-m-01) => seconds
     */
    public function byMemberMonth(
        string $organizationId,
        CarbonImmutable $fromDate,
        CarbonImmutable $toDate,
        CarbonImmutable $now,
        array $absenceProjectIds,
    ): array {
        $local = $this->timezoneService->getLocalDateTimeSqlExpression('start', $this->consumption->timezone());

        $rows = $this->baseQuery($organizationId, $fromDate, $toDate, $absenceProjectIds)
            ->select('member_id')
            ->selectRaw('to_char(date_trunc(\'month\', '.$local['sql'].'), \'YYYY-MM-DD\') as month', $local['bindings'])
            ->selectRaw('round(sum('.$this->durationSql().')) as seconds', [$this->nowBinding($now)])
            ->groupByRaw('1, 2')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            /** @var object{member_id: string, month: string, seconds: int|float|string|null} $row */
            $result[(string) $row->member_id][$row->month] = max(0, (int) $row->seconds);
        }

        return $result;
    }

    /**
     * Logged seconds of one member per project over a local date range. Projects without logged time are
     * absent.
     *
     * @param  CarbonImmutable  $fromDate  first local date counted (inclusive)
     * @param  CarbonImmutable  $toDate  last local date counted (inclusive)
     * @param  list<string>  $absenceProjectIds
     * @return array<string, int> project id => seconds
     */
    public function byProjectForMember(
        string $organizationId,
        string $memberId,
        CarbonImmutable $fromDate,
        CarbonImmutable $toDate,
        CarbonImmutable $now,
        array $absenceProjectIds,
    ): array {
        $rows = $this->baseQuery($organizationId, $fromDate, $toDate, $absenceProjectIds)
            ->select('project_id')
            ->selectRaw('round(sum('.$this->durationSql().')) as seconds', [$this->nowBinding($now)])
            ->where('member_id', '=', $memberId)
            ->groupBy('project_id')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            /** @var object{project_id: string, seconds: int|float|string|null} $row */
            $result[(string) $row->project_id] = max(0, (int) $row->seconds);
        }

        return $result;
    }

    /**
     * Logged seconds of one project per member over a local date range. Members without logged time are
     * absent, and an absence project has none.
     *
     * @param  CarbonImmutable  $fromDate  first local date counted (inclusive)
     * @param  CarbonImmutable  $toDate  last local date counted (inclusive)
     * @param  list<string>  $absenceProjectIds
     * @return array<string, int> member id => seconds
     */
    public function byMemberForProject(
        string $organizationId,
        string $projectId,
        CarbonImmutable $fromDate,
        CarbonImmutable $toDate,
        CarbonImmutable $now,
        array $absenceProjectIds,
    ): array {
        $rows = $this->baseQuery($organizationId, $fromDate, $toDate, $absenceProjectIds)
            ->select('member_id')
            ->selectRaw('round(sum('.$this->durationSql().')) as seconds', [$this->nowBinding($now)])
            ->where('project_id', '=', $projectId)
            ->groupBy('member_id')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            /** @var object{member_id: string, seconds: int|float|string|null} $row */
            $result[(string) $row->member_id] = max(0, (int) $row->seconds);
        }

        return $result;
    }

    /**
     * Work entries of the organization on a project that is not an absence project, whose start falls
     * inside the local date range (UTC bounds, so the organization/start index serves the range scan).
     *
     * @param  list<string>  $absenceProjectIds
     */
    private function baseQuery(string $organizationId, CarbonImmutable $fromDate, CarbonImmutable $toDate, array $absenceProjectIds): QueryBuilder
    {
        $timezone = $this->consumption->timezone();
        $from = CarbonImmutable::parse($fromDate->format('Y-m-d'), $timezone)->startOfDay()->utc();
        $to = CarbonImmutable::parse($toDate->format('Y-m-d'), $timezone)->addDay()->startOfDay()->utc();

        // A Postgres array literal of validated uuids, bound as one parameter (never interpolated)
        $ids = array_values(array_filter($absenceProjectIds, fn (string $id): bool => Str::isUuid($id)));

        return TimeEntry::query()
            ->toBase()
            ->where('organization_id', '=', $organizationId)
            ->where('type', '=', TimeEntryType::Work->value)
            ->whereNotNull('project_id')
            ->whereRaw('not ("project_id" = any(CAST(? AS uuid[])))', ['{'.implode(',', $ids).'}'])
            ->where('start', '>=', $from->format('Y-m-d H:i:s'))
            ->where('start', '<', $to->format('Y-m-d H:i:s'));
    }

    /**
     * The duration of one entry in seconds; a running entry (no end) runs up to now.
     *
     * @return literal-string
     */
    private function durationSql(): string
    {
        return 'extract(epoch from (coalesce("end", CAST(? AS timestamp)) - "start"))';
    }

    private function nowBinding(CarbonImmutable $now): string
    {
        return $now->utc()->format('Y-m-d H:i:s');
    }
}
