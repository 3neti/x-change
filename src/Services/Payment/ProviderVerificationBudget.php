<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Payment;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

final class ProviderVerificationBudget
{
    /** @return array{allowed: bool, retry_after: int, reason: string} */
    public function acquire(string $provider, bool $priority = false, int $units = 1): array
    {
        $units = max(1, $units);
        $provider = strtolower(trim($provider));
        $total = max(1, min((int) config('x-change.funding.verification_provider_rate_limit_per_minute', 30), (int) config('x-change.payment.attempts.verification_provider_rate_limit_per_minute', 30)));
        $reserved = $provider === 'netbank' && config('x-change.machine_sales.fast_verification.dedicated_enabled', false)
            ? max(0, min($total - 1, (int) config('x-change.machine_sales.fast_verification.reserved_provider_checks_per_minute', 10))) : 0;
        $globalKey = md5('x-change-provider-verification'.$provider);
        $backgroundKey = md5('x-change-provider-verification'.$provider.':background');
        $store = Cache::store(config('cache.limiter'));

        try {
            return $store->lock('x-change:provider-verification-budget:'.$provider, 5)->block(2, function () use ($globalKey, $backgroundKey, $total, $reserved, $priority, $units): array {
                if ($units > $total) {
                    return ['allowed' => false, 'retry_after' => 60, 'reason' => 'provider_limit'];
                }
                if (RateLimiter::tooManyAttempts($globalKey, $total) || ($units > 1 && RateLimiter::remaining($globalKey, $total) < $units)) {
                    return ['allowed' => false, 'retry_after' => max(1, RateLimiter::availableIn($globalKey) + 1), 'reason' => 'provider_limit'];
                }
                if (! $priority && $reserved > 0 && $units > $total - $reserved) {
                    return ['allowed' => false, 'retry_after' => 60, 'reason' => 'reserved_capacity'];
                }
                if (! $priority && $reserved > 0 && (RateLimiter::tooManyAttempts($backgroundKey, $total - $reserved)
                    || ($units > 1 && RateLimiter::remaining($backgroundKey, $total - $reserved) < $units))) {
                    return ['allowed' => false, 'retry_after' => max(1, RateLimiter::availableIn($backgroundKey) + 1), 'reason' => 'reserved_capacity'];
                }
                RateLimiter::increment($globalKey, 60, $units);
                if (! $priority && $reserved > 0) {
                    RateLimiter::increment($backgroundKey, max(1, RateLimiter::availableIn($globalKey)), $units);
                }

                return ['allowed' => true, 'retry_after' => 0, 'reason' => 'available'];
            });
        } catch (LockTimeoutException) {
            return ['allowed' => false, 'retry_after' => 2, 'reason' => 'budget_busy'];
        }
    }
}
