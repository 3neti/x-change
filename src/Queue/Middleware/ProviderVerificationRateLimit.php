<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Queue\Middleware;

use Illuminate\Queue\Middleware\RateLimited;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Jobs\Funding\ReconcileBankTransferFundingRequestJob;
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

            return $job->release($result['retry_after']);
        }

        return $next($job);
    }
}
