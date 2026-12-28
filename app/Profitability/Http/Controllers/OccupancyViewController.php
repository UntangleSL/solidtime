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
use Illuminate\Validation\Rule;

/**
 * The Occupancy view of the Profitability page (PEOP-05, D-09): per person and month, `?months=` months
 * (1, 3, 6 or 12; default 3, owner request 2026-12-03) from `?from=YYYY-MM`, the available, assigned
 * and logged hours, plus the KPIs of the first month. Also the missing hours of ended months, each month's
 * closing state and the team figures (WORK-04, WORK-07).
 *
 * Owner, Admin and every project manager (the AccessScope occupancy gate); account managers who manage
 * no project, core Managers, employees, placeholders and outsiders get the same plain 404 as an unknown
 * organization (no oracle). Hours only, never a project name (UI-D18).
 *
 * A malformed `from`, or one outside 2000-2100, falls back to the current month in the profitability
 * timezone; "today" and the current month always come from that timezone (Pattern 4). Any other
 * `months` value is a 422 (the whitelist bounds the window, T-261203-jh7-01); the access check runs
 * first, so an outsider still gets the plain 404.
 */
class OccupancyViewController extends Controller
{
    public const int DEFAULT_WINDOW_MONTHS = 3;

    /** @var list<int> */
    public const array WINDOW_LENGTHS = [1, 3, 6, 12];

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

        $validated = $request->validate([
            'months' => ['sometimes', 'integer', Rule::in(self::WINDOW_LENGTHS)],
        ]);
        $windowMonths = isset($validated['months']) ? (int) $validated['months'] : self::DEFAULT_WINDOW_MONTHS;

        $now = now()->toImmutable();
        $today = $now->setTimezone($this->consumption->timezone())->startOfDay();
        $currentMonth = $today->startOfMonth();
        $from = $this->parseFrom($request->query('from')) ?? $currentMonth;

        // The first month always exists (its KPIs head the view); the rest follow up to the length
        $months = [$from->format('Y-m-d')];
        for ($i = 1; $i < $windowMonths; $i++) {
            $months[] = $from->addMonthsNoOverflow($i)->format('Y-m-d');
        }

        $result = $this->occupancy->forWindow($organization, $months, $now);

        return new JsonResponse([
            'data' => $result['people'],
            'meta' => [
                'from' => $from->format('Y-m'),
                'months' => $months,
                'window_months' => $windowMonths,
                'current_month' => $currentMonth->format('Y-m-d'),
                'today' => $today->format('Y-m-d'),
                'kpi' => $result['kpi'],
                'month_states' => $result['month_states'],
                'team' => $result['team'],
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
