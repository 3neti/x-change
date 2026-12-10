<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Queue\Middleware;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class InstrumentedMachineProviderRateLimit extends ProviderVerificationRateLimit
{
    public function handle($job, $next)
    {
        $executed = false;
        $result = parent::handle($job, function ($pending) use ($next, &$executed) {
            $executed = true;

            return $next($pending);
        });

        if (! $executed) {
            Cache::put('x-change:machine-payment-verifier:last-provider-deferral', now()->toIso8601String(), 3600);
            Cache::put('x-change:machine-payment-verifier:last-provider-deferral-reason', $this->deferredReason ?? 'provider_limit', 3600);
            Cache::add('x-change:machine-payment-verifier:provider-deferrals', 0, 3600);
            Cache::increment('x-change:machine-payment-verifier:provider-deferrals');
            Log::info('Machine payment verification deferred by provider rate limit.', [
                'payment_attempt_id' => $job->paymentAttemptId,
                'trigger' => $job->trigger->value,
            ]);
        }

        return $result;
    }
}
