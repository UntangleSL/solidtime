<?php

declare(strict_types=1);

namespace App\Profitability\Http\Controllers;

use App\Models\Organization;
use App\Models\User;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Reporting\ConsumptionQuery;
use App\Profitability\Reporting\OccupancyService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * The Occupancy view of the Profitability page (PEOP-05, D-09): per person and month, six months from
 * `?from=YYYY-MM`, the available, assigned and logged hours, plus the KPIs of the first month.
 *
 * Owner, Admin and every project manager (the AccessScope occupancy gate); account managers who manage
 * no project, core Managers, employees, placeholders and outsiders get the same plain 404 as an unknown
 * organization (no oracle). Hours only, never a project name (UI-D18).
 *
 * A malformed `from`, or one outside 2000-2100, falls back to the current month in the profitability
 * timezone; "today" and the current month always come from that timezone (Pattern 4).
 */
class OccupancyViewController extends Controller
{
    private const int WINDOW_MONTHS = 6;

    public function __construct(
        private readonly ProfitabilityAccess $access,
        private readonly OccupancyService $occupancy,
        private readonly ConsumptionQuery $consumption,
    ) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        $user = $request->user();
        assert($user instanceof User);
        if (! $this->access->forUser($organization, $user)->canViewOccupancy()) {
            throw (new ModelNotFoundException)->setModel(Organization::class);
        }

        $now = now()->toImmutable();
        $today = $now->setTimezone($this->consumption->timezone())->startOfDay();
        $currentMonth = $today->startOfMonth();
        $from = $this->parseFrom($request->query('from')) ?? $currentMonth;

        $months = [];
        for ($i = 0; $i < self::WINDOW_MONTHS; $i++) {
            $months[] = $from->addMonthsNoOverflow($i)->format('Y-m-d');
        }

        $result = $this->occupancy->forWindow($organization, $months, $now);

        return new JsonResponse([
            'data' => $result['people'],
            'meta' => [
                'from' => $from->format('Y-m'),
                'months' => $months,
                'current_month' => $currentMonth->format('Y-m-d'),
                'today' => $today->format('Y-m-d'),
                'kpi' => $result['kpi'],
            ],
        ]);
    }

    /**
     * The first day of the requested month, or null when `from` is not a YYYY-MM month in 2000-2100.
     */
    private function parseFrom(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})$/', $value, $match) !== 1) {
            return null;
        }
        $year = (int) $match[1];
        $month = (int) $match[2];
        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            return null;
        }

        return CarbonImmutable::create($year, $month, 1, 0, 0, 0, $this->consumption->timezone()) ?: null;
    }
}
