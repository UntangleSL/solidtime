<?php

declare(strict_types=1);

use App\Profitability\Http\Controllers\MoveHoursController;
use Illuminate\Support\Facades\Route;

// "Move hours" of the caller's own months (P-03, P-06): the entries with the allowed projects, and the
// move. The paths carry no person: the entries are always the caller's own (a placeholder or an outsider
// gets a plain 404). Web group only (session + CSRF), never under api/. {month} is YYYY-MM. The write is
// blocked for blocked organizations. Both paths continue workPlanning.urls.my_months.
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])
    ->prefix('profitability/organizations/{organization}')
    ->group(function (): void {
        $month = '\d{4}-(0[1-9]|1[0-2])';

        Route::get('/me/months/{month}/entries', [MoveHoursController::class, 'entries'])
            ->whereUuid('organization')
            ->where('month', $month)
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.me.months.entries');
        Route::post('/me/months/{month}/move', [MoveHoursController::class, 'move'])
            ->whereUuid('organization')
            ->where('month', $month)
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.me.months.move');
    });
