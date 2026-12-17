<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Funding;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use LBHurtado\XChange\Jobs\Funding\SyncStandingFundingAddressJob;
use LBHurtado\XChange\Models\StandingFundingSyncRun;
use Throwable;

final class StandingFundingSyncDispatch
{
    public function handle(SyncStandingFundingAddressJob $job): bool
    {
        try {
            Bus::dispatch($job);
        } catch (Throwable) {
            $this->record($job, 'queue_submission_uncertain_at');

            return false;
        }

        $this->record($job, 'queue_acknowledged_at');

        return true;
    }

    private function record(SyncStandingFundingAddressJob $job, string $column): void
    {
        try {
            StandingFundingSyncRun::query()->where('reference', $job->runReference)->update([$column => now()->utc()->format('Y-m-d H:i:s.u')]);
        } catch (Throwable) {
            Log::warning('standing_funding.queue_observation_not_saved', [
                'run_reference' => $job->runReference,
                'observation' => $column,
            ]);
        }
    }
}
