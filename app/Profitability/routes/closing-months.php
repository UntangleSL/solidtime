<?php

declare(strict_types=1);

use App\Profitability\Http\Controllers\MonthClosingController;
use Illuminate\Support\Facades\Route;

// The caller's own months (D-03, P-05): list, detail, close and reopen. The paths carry no person: the
// month is always one of the caller's own (a placeholder or an outsider gets a plain 404). Web group only
// (session + CSRF), never under api/. {month} is YYYY-MM. Writes are blocked for blocked organizations.
// The URL matches workPlanning.urls (ShareWorkPlanningInertiaData).
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])
    ->prefix('profitability/organizations/{organization}')
    ->group(function (): void {
        $month = '\d{4}-(0[1-9]|1[0-2])';

        Route::get('/me/months', [MonthClosingController::class, 'index'])
            ->whereUuid('organization')
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.me.months');
        Route::get('/me/months/{month}', [MonthClosingController::class, 'show'])
            ->whereUuid('organization')
            ->where('month', $month)
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.me.months.show');
        Route::post('/me/months/{month}/close', [MonthClosingController::class, 'close'])
            ->whereUuid('organization')
            ->where('month', $month)
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.me.months.close');
        Route::delete('/me/months/{month}/close', [MonthClosingController::class, 'reopen'])
            ->whereUuid('organization')
            ->where('month', $month)
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.me.months.reopen');
    });
