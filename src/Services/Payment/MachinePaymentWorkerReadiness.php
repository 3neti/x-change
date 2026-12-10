<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Payment;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class MachinePaymentWorkerReadiness
{
    public static function heartbeatKey(): string
    {
        $connection = (string) config('queue.default');
        $queue = (string) config('x-change.machine_sales.fast_verification.queue', 'x-change-machine-payments');

        return 'x-change:machine-payment-verifier:worker-heartbeat:'.hash('sha256', $connection.'|'.$queue);
    }

    public function isReady(): bool
    {
        if (config('queue.default') === 'sync') {
            return false;
        }

        $heartbeat = Cache::get(self::heartbeatKey());
        if (! is_string($heartbeat)) {
            return false;
        }

        $interval = max(5, min(60, (int) config('x-change.machine_sales.fast_verification.interval_seconds', 10)));
        $configured = (int) config('x-change.machine_sales.fast_verification.heartbeat_warning_seconds', 0);
        $maximumAge = $configured > 0 ? max($interval, $configured) : $interval * 3;

        try {
            $age = CarbonImmutable::parse($heartbeat)->diffInSeconds(now());
        } catch (Throwable) {
            return false;
        }

        return $age >= 0 && $age <= $maximumAge;
    }

    public function isVerifierReady(): bool
    {
        if (! config('x-change.machine_sales.fast_verification.dedicated_enabled', false) || ! $this->isReady()) {
            return false;
        }
        $heartbeat = Cache::get('x-change:machine-payment-verifier:heartbeat');
        if (! is_string($heartbeat)) {
            return false;
        }
        $interval = max(5, min(60, (int) config('x-change.machine_sales.fast_verification.interval_seconds', 10)));
        $configured = (int) config('x-change.machine_sales.fast_verification.heartbeat_warning_seconds', 0);
        try {
            $age = CarbonImmutable::parse($heartbeat)->diffInSeconds(now());
        } catch (Throwable) {
            return false;
        }

        return $age >= 0 && $age <= ($configured > 0 ? max($interval, $configured) : $interval * 3);
    }
}
