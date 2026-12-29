<?php

declare(strict_types=1);

namespace App\Profitability\Console;

use App\Models\Organization;
use App\Profitability\Hr\HrConfig;
use App\Profitability\Hr\HrException;
use App\Profitability\Hr\HrSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The hourly read of the HR app (N-08). Does nothing until Owner or Admin applied the first preview.
 * Output and log hold counts and fixed reasons only, never a name or an address.
 */
class SyncHrCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'profitability:sync-hr';

    /**
     * @var string
     */
    protected $description = 'Read people, hours, holidays and absences from the HR app';

    public function handle(HrConfig $config, HrSyncService $service): int
    {
        if (! $config->isConfigured()) {
            $this->line('configured: no');

            return self::SUCCESS;
        }
        $organization = Organization::query()->whereKey($config->organizationId())->first();
        if ($organization === null || $service->state($organization)?->enabled_at === null) {
            $this->line('enabled: no');

            return self::SUCCESS;
        }

        try {
            $done = $service->sync($organization)->toArray();
        } catch (HrException $exception) {
            Log::warning('HR sync failed', ['reason' => $exception->reason]);
            $this->line('failed: '.$exception->reason);

            return self::FAILURE;
        }
        $this->line('new: '.count($done['new']).', linked: '.($done['linked'] + count($done['matched'])).', skipped: '.count($done['skipped']));

        return self::SUCCESS;
    }
}
