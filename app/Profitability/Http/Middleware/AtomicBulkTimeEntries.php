<?php

declare(strict_types=1);

namespace App\Profitability\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Makes core's bulk update and bulk delete of time entries all or nothing. Pushed to the `api` group by
 * ProfitabilityServiceProvider and active only on those two routes.
 *
 * Why: core saves and deletes entry by entry without a transaction, and the web app ignores the list of
 * failed ids in the answer. A closed month refusing one entry of a selection (ClosedMonthGuard) would
 * otherwise leave the entries before it changed. So the request runs in one transaction, which is rolled
 * back when the answer is an error or when something is thrown.
 */
class AtomicBulkTimeEntries
{
    public const array ROUTES = [
        'api.v1.time-entries.update-multiple',
        'api.v1.time-entries.destroy-multiple',
    ];

    /**
     * @param  Closure(Request): Response  $next
     *
     * @throws Throwable
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs(...self::ROUTES)) {
            return $next($request);
        }

        DB::beginTransaction();
        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        // The routing pipeline has already turned an exception of the controller into an error response
        if ($response->getStatusCode() >= 400) {
            DB::rollBack();
        } else {
            DB::commit();
        }

        return $response;
    }
}
