<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Queue\Middleware;

use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Log;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Jobs\Funding\ReconcileBankTransferFundingRequestJob;
use LBHurtado\XChange\Jobs\Funding\SyncStandingFundingAddressJob;
use LBHurtado\XChange\Services\Payment\ProviderVerificationBudget;

class ProviderVerificationRateLimit extends RateLimited
{
    protected ?string $deferredReason = null;

    public function handle($job, $next)
    {
        $this->deferredReason = null;
        if ($this->limiterName !== 'x-change-provider-verification') {
            return parent::handle($job, $next);
        }

        $priority = ($job->trigger ?? null) === PaymentVerificationTrigger::MachineFast;
        $provider = $job instanceof ReconcileBankTransferFundingRequestJob
            ? (string) config('x-change.funding.requests.bank_transfer.provider', 'netbank')
            : (string) ($job->providerCode ?? 'unknown');
        $result = app(ProviderVerificationBudget::class)->acquire($provider, $priority);
        if (! $result['allowed']) {
            $this->deferredReason = $result['reason'];
            if ($job instanceof SyncStandingFundingAddressJob && $job->runReference !== null) {
                Log::info('standing_funding.worker_deferred', [
                    'run_reference' => $job->runReference,
                    'attempt' => $job->attempts(),
                    'reason' => $result['reason'],
                    'retry_after_seconds' => $result['retry_after'],
                ]);
            }

            return $job->release($result['retry_after']);
        }

        return $next($job);
    }
}
