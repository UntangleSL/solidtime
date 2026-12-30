<?php

declare(strict_types=1);

namespace App\Profitability;

use App\Models\Member;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Closing\ClosedMonthGuard;
use App\Profitability\Closing\ProjectMoveRecorder;
use App\Profitability\Closing\SplitPermit;
use App\Profitability\Console\RenewPeriodsCommand;
use App\Profitability\Console\ReportNonBillableCommand;
use App\Profitability\Console\SendRemindersCommand;
use App\Profitability\Console\SyncHrCommand;
use App\Profitability\Http\Middleware\AtomicBulkTimeEntries;
use App\Profitability\Http\Middleware\ShareProfitabilityInertiaData;
use App\Profitability\Http\Middleware\ShareWorkPlanningInertiaData;
use App\Profitability\Periods\RecordRenewalPause;
use App\Profitability\Reporting\ConsumptionQuery;
use App\Profitability\TimeEntries\EnforceBillableOnBillableProject;
use App\Service\PermissionStore;
use App\Service\TimezoneService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * Entry point of the profitability fork code (contract terms, hour budgets, consumption, chargeability).
 * It is the only thing core knows about: one line in config/app.php. Routes and migrations are loaded
 * from this directory.
 *
 * Inertia data is deliberately not shared from boot(): Octane flushes shared props on every request.
 * boot() only pushes the web-group middlewares that share the `profitability` prop (scoped access) and the
 * `workPlanning` prop (every member's own assignments and days off) per request.
 */
class ProfitabilityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Plain binds (no shared instance): the resolver reads the request-scoped PermissionStore and
        // never memoises on itself, so nothing leaks between Octane requests.
        $this->app->bind(ProfitabilityAccess::class, fn (Application $app): ProfitabilityAccess => new ProfitabilityAccess(
            $app->make(PermissionStore::class),
        ));
        $this->app->bind(ConsumptionQuery::class, fn (Application $app): ConsumptionQuery => new ConsumptionQuery(
            $app->make(TimezoneService::class),
        ));
        // Phase 9.1 P-06: shared by MoveHoursService and the guard within one request, never beyond it.
        $this->app->scoped(SplitPermit::class);
    }

    public function boot(Router $router): void
    {
        // The profitability and workPlanning props are shared per request from these middlewares (see
        // their docblocks for why).
        $router->pushMiddlewareToGroup('web', ShareProfitabilityInertiaData::class);
        $router->pushMiddlewareToGroup('web', ShareWorkPlanningInertiaData::class);

        // Phase 9.1: core's bulk update and delete become all or nothing, so a closed month never leaves
        // half a selection changed (see the middleware's docblock).
        $router->pushMiddlewareToGroup('api', AtomicBulkTimeEntries::class);

        // D-05: one saving listener covers the API, the importers and the Outlook conversion, because all
        // of them end in TimeEntry::save(). Resolved per event so no state outlives an Octane request.
        TimeEntry::saving(static function (TimeEntry $entry): void {
            app(EnforceBillableOnBillableProject::class)->handle($entry);
        });

        // Phase 9.1 D-03: closed months lock, for every write path that ends in save() or delete(). The
        // saving listener is registered after the billable one, so it judges the entry as it will be
        // stored. Resolved per event, like above.
        TimeEntry::saving(static function (TimeEntry $entry): void {
            app(ClosedMonthGuard::class)->saving($entry);
        });
        TimeEntry::deleting(static function (TimeEntry $entry): void {
            app(ClosedMonthGuard::class)->deleting($entry);
        });

        // Phase 9.1 P-03: a project change of finished time in a month that is not open is recorded, from
        // "Move hours", the normal editor and the bulk update alike.
        TimeEntry::updated(static function (TimeEntry $entry): void {
            app(ProjectMoveRecorder::class)->updated($entry);
        });
        // Merging a member deletes it after its entries were reassigned: the records follow the entries.
        Member::deleting(static function (Member $member): void {
            app(ProjectMoveRecorder::class)->memberDeleting($member);
        });

        // D-18: archiving a project pauses its contract's renewal, un-archiving resumes it from the current
        // month. Core archives through a model save, so one listener covers it without touching core.
        Project::updated(static function (Project $project): void {
            app(RecordRenewalPause::class)->handle($project);
        });

        // Every route file of the module, in a stable order: later plans add their own file here
        // without editing this provider.
        $routeFiles = glob(__DIR__.'/routes/*.php');
        if ($routeFiles !== false) {
            sort($routeFiles);
            foreach ($routeFiles as $routeFile) {
                $this->loadRoutesFrom($routeFile);
            }
        }

        $this->loadMigrationsFrom(__DIR__.'/database/migrations');

        if ($this->app->runningInConsole()) {
            // Fork commands
            $this->commands([ReportNonBillableCommand::class, RenewPeriodsCommand::class, SendRemindersCommand::class, SyncHrCommand::class]);

            // D-04: the daily renewal safety net is scheduled from here, not from core's Console\Kernel, so
            // the fork stays out of core files. Schedule is a singleton the console kernel builds; the
            // callback also runs at once when it already exists. Reads materialize periods too, so a
            // missed run changes nothing (BUDG-02).
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('profitability:renew-periods')
                    ->dailyAt($this->configString('profitability.renew_daily_at', '04:30'))
                    ->timezone($this->configString('profitability.timezone', 'Europe/Madrid'))
                    ->withoutOverlapping();
                // N-08: nothing happens until the first preview is applied
                $schedule->command('profitability:sync-hr')->hourlyAt(10)->withoutOverlapping(30);
                // R-08: once a person was handled the later runs skip them; they only cover a restart
                $schedule->command('profitability:send-reminders')
                    ->hourly()
                    ->timezone($this->configString('profitability.timezone', 'Europe/Madrid'))
                    ->between('8:55', '12:05')
                    ->withoutOverlapping(30);
            });
        }
    }

    private function configString(string $key, string $default): string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
