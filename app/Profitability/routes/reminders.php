<?php

declare(strict_types=1);

use App\Profitability\Http\Controllers\RemindersController;
use App\Profitability\Http\Controllers\ReminderSettingsController;
use Illuminate\Support\Facades\Route;

// Reminders (Phase 11): the caller's own list and email choice, and the email switch of Owner and Admin.
// Web group only (session + CSRF), never under api/. The /me paths carry no person. The settings answer a
// plain 404 to every other scope. The test sends an email, so it is throttled harder.
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])->group(function (): void {
    // The page holds no data: the list comes from /me/reminders, which checks the member
    Route::inertia('/notifications', 'Reminders')->name('profitability.reminders');

    Route::prefix('profitability')->group(function (): void {
        Route::get('/me/reminder-emails', [RemindersController::class, 'emails'])
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.me.reminder_emails');
        Route::put('/me/reminder-emails', [RemindersController::class, 'updateEmails'])
            ->middleware('throttle:60,1,profitability-write:')
            ->name('profitability.me.reminder_emails.update');

        Route::get('/organizations/{organization}/me/reminders', [RemindersController::class, 'index'])
            ->whereUuid('organization')
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.me.reminders');

        Route::get('/organizations/{organization}/settings/reminders', [ReminderSettingsController::class, 'show'])
            ->whereUuid('organization')
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.settings.reminders');
        Route::put('/organizations/{organization}/settings/reminders', [ReminderSettingsController::class, 'update'])
            ->whereUuid('organization')
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.settings.reminders.update');
        Route::post('/organizations/{organization}/settings/reminders/test', [ReminderSettingsController::class, 'test'])
            ->whereUuid('organization')
            ->middleware(['check-organization-blocked', 'throttle:5,1,profitability-mail:'])
            ->name('profitability.settings.reminders.test');
    });
});
