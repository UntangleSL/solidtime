<?php

declare(strict_types=1);

use App\Profitability\Http\Controllers\OccupancyViewController;
use Illuminate\Support\Facades\Route;

// The Occupancy view of the Profitability page (PEOP-05, D-09): available, assigned and logged hours per
// person and month, for Owner, Admin and every project manager (everyone else 404). Hours only. Web group
// only (session + CSRF), never under api/. Its own route file so it never collides with the other views;
// the provider loads every file of this directory.
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])
    ->prefix('profitability')
    ->group(function (): void {
        Route::get('/organizations/{organization}/views/occupancy', [OccupancyViewController::class, 'index'])
            ->whereUuid('organization')
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.views.occupancy');
    });
