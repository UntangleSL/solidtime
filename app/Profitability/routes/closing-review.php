<?php

declare(strict_types=1);

use App\Profitability\Http\Controllers\ProjectMonthReviewController;
use Illuminate\Support\Facades\Route;

// "Month review" of the project page (WORK-05, P-04): per person assigned and logged of one month, and how
// firm the figures are. The project's managers, Owner and Admin only; everyone else gets a plain 404.
// Read only: hours are never changed or questioned from here. Web group only (session), never under api/.
// The month travels as ?month=YYYY-MM.
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])
    ->prefix('profitability')
    ->group(function (): void {
        Route::get('/organizations/{organization}/projects/{project}/month-review', [ProjectMonthReviewController::class, 'show'])
            ->whereUuid(['organization', 'project'])
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.projects.month_review');
    });
