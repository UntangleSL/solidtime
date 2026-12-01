<?php

declare(strict_types=1);

use App\Profitability\Http\Controllers\HolidayCalendarsController;
use Illuminate\Support\Facades\Route;

// Holiday calendars of Owner and Admin (D-05, D-13, PEOP-03): calendars with their dated named holidays,
// and the one calendar each person follows. Owner and Admin only; everyone else gets a plain 404 (never
// 403), before any body is validated. Web group only (session + CSRF), never under api/. Every id is a
// uuid looked up inside the route organization (a holiday inside its calendar); a foreign or unknown id
// is a plain 404. Writes are blocked for blocked organizations.
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])
    ->prefix('profitability/organizations/{organization}/settings')
    ->group(function (): void {
        Route::get('/calendars', [HolidayCalendarsController::class, 'index'])
            ->whereUuid('organization')
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.settings.calendars');
        Route::post('/calendars', [HolidayCalendarsController::class, 'store'])
            ->whereUuid('organization')
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.settings.calendars.store');
        Route::get('/calendars/{calendar}', [HolidayCalendarsController::class, 'show'])
            ->whereUuid(['organization', 'calendar'])
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.settings.calendars.show');
        Route::put('/calendars/{calendar}', [HolidayCalendarsController::class, 'update'])
            ->whereUuid(['organization', 'calendar'])
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.settings.calendars.update');
        Route::delete('/calendars/{calendar}', [HolidayCalendarsController::class, 'destroy'])
            ->whereUuid(['organization', 'calendar'])
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.settings.calendars.destroy');

        Route::post('/calendars/{calendar}/holidays', [HolidayCalendarsController::class, 'storeHoliday'])
            ->whereUuid(['organization', 'calendar'])
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.settings.calendars.holidays.store');
        Route::delete('/calendars/{calendar}/holidays/{holiday}', [HolidayCalendarsController::class, 'destroyHoliday'])
            ->whereUuid(['organization', 'calendar', 'holiday'])
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.settings.calendars.holidays.destroy');

        Route::put('/people/{memberId}/calendar', [HolidayCalendarsController::class, 'assign'])
            ->whereUuid(['organization', 'memberId'])
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.settings.people.calendar');
    });
