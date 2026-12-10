<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Queue\Middleware;

use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Log;

class InstrumentedMachineProviderRateLimit extends RateLimited
{
    public function handle($job, $next)
    {
        $executed = false;
        $result = parent::handle($job, function ($pending) use ($next, &$executed) {
            $executed = true;

            return $next($pending);
        });

        if (! $executed) {
            Log::info('Machine payment verification deferred by provider rate limit.', [
                'payment_attempt_id' => $job->paymentAttemptId,
                'trigger' => $job->trigger->value,
            ]);
        }

        return $result;
    }
}
