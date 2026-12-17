<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Queue\Middleware;

use Closure;
use Illuminate\Support\Facades\Log;
use LBHurtado\XChange\Jobs\Funding\SyncStandingFundingAddressJob;
use LBHurtado\XChange\Models\StandingFundingSyncRun;
use Throwable;

final class ObserveStandingFundingPickup
{
    public function handle(SyncStandingFundingAddressJob $job, Closure $next): mixed
    {
        if ($job->runReference !== null) {
            try {
                StandingFundingSyncRun::query()->where('reference', $job->runReference)
                    ->whereNull('worker_picked_up_at')
                    ->update(['worker_picked_up_at' => now()->utc()->format('Y-m-d H:i:s.u')]);
            } catch (Throwable) {
                Log::warning('standing_funding.worker_pickup_not_saved', ['run_reference' => $job->runReference]);
            }

            Log::info('standing_funding.worker_pickup', [
                'run_reference' => $job->runReference,
                'attempt' => $job->attempts(),
            ]);
        }

        return $next($job);
    }
}
