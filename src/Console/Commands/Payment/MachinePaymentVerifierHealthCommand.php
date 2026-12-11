<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Payment;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use LBHurtado\XChange\Enums\MachineSaleStatus;
use LBHurtado\XChange\Enums\PaymentAttemptStatus;
use LBHurtado\XChange\Models\PaymentAttempt;
use LBHurtado\XChange\Services\Payment\MachinePaymentWorkerReadiness;
use Throwable;

class MachinePaymentVerifierHealthCommand extends Command
{
    protected $signature = 'xchange:payments:machine-verifier-health {--json : Output machine-readable health}';

    protected $description = 'Show the dedicated machine-payment verifier heartbeat and queue size';

    public function handle(): int
    {
        $enabled = (bool) config('x-change.machine_sales.fast_verification.dedicated_enabled', false);
        $interval = max(5, min(60, (int) config('x-change.machine_sales.fast_verification.interval_seconds', 10)));
        $configuredHeartbeatAge = (int) config('x-change.machine_sales.fast_verification.heartbeat_warning_seconds', 0);
        $heartbeatLimit = $configuredHeartbeatAge > 0 ? max($interval, $configuredHeartbeatAge) : $interval * 3;
        $queue = (string) config('x-change.machine_sales.fast_verification.queue', 'x-change-machine-payments');
        $heartbeat = Cache::get('x-change:machine-payment-verifier:heartbeat');
        $age = is_string($heartbeat) ? (int) CarbonImmutable::parse($heartbeat)->diffInSeconds(now()) : null;
        $workerHeartbeat = Cache::get(MachinePaymentWorkerReadiness::heartbeatKey());
        $workerAge = is_string($workerHeartbeat) ? max(0, (int) CarbonImmutable::parse($workerHeartbeat)->diffInSeconds(now())) : null;
        $activeSeconds = max(10, min(900, (int) config('x-change.machine_sales.fast_verification.active_seconds', 180)));
        $oldest = PaymentAttempt::query()
            ->where('provider_code', 'netbank')
            ->where('instructions_created_at', '>=', now()->subSeconds($activeSeconds))
            ->where('expires_at', '>', now())
            ->whereIn('status', [PaymentAttemptStatus::AwaitingPayment, PaymentAttemptStatus::Verifying, PaymentAttemptStatus::Verified])
            ->whereExists(function ($query): void {
                $query->select(DB::raw('1'))->from('x_change_machine_sales')
                    ->whereColumn('x_change_machine_sales.payment_attempt_id', 'x_change_payment_attempts.id')
                    ->where('x_change_machine_sales.status', MachineSaleStatus::AwaitingPayment->value);
            })
            ->selectRaw('min(coalesce(last_checked_at, instructions_created_at)) as oldest_check_at')
            ->first()?->getAttribute('oldest_check_at');
        $oldestDue = is_string($oldest)
            ? max(0, (int) CarbonImmutable::parse($oldest, 'UTC')->diffInSeconds(now()) - $interval)
            : null;
        try {
            $queueSize = Queue::size($queue);
        } catch (Throwable) {
            $queueSize = null;
        }
        try {
            $connection = Queue::connection();
            $oldestQueuedAt = method_exists($connection, 'creationTimeOfOldestPendingJob')
                ? $connection->creationTimeOfOldestPendingJob($queue)
                : null;
            $queueAge = is_numeric($oldestQueuedAt) ? max(0, now()->getTimestamp() - (int) $oldestQueuedAt) : null;
        } catch (Throwable) {
            $queueAge = null;
        }
        $healthy = $enabled && $age !== null && $age >= 0 && $age <= $heartbeatLimit && $queueSize !== null;
        $workerHealthy = $enabled && app(MachinePaymentWorkerReadiness::class)->isReady();
        $data = [
            'enabled' => $enabled,
            'heartbeat_healthy' => $healthy,
            'last_heartbeat_at' => $heartbeat,
            'heartbeat_age_seconds' => $age,
            'heartbeat_warning_seconds' => $heartbeatLimit,
            'worker_heartbeat_at' => $workerHeartbeat,
            'worker_heartbeat_age_seconds' => $workerAge,
            'worker_heartbeat_healthy' => $workerHealthy,
            'queue' => $queue,
            'queue_size' => $queueSize,
            'oldest_pending_queue_age_seconds' => $queueAge,
            'oldest_due_seconds' => $oldestDue,
            'last_provider_deferral_at' => Cache::get('x-change:machine-payment-verifier:last-provider-deferral'),
            'last_provider_deferral_reason' => Cache::get('x-change:machine-payment-verifier:last-provider-deferral-reason'),
            'provider_deferrals_in_window' => (int) Cache::get('x-change:machine-payment-verifier:provider-deferrals', 0),
            'last_dispatch_requested_at' => Cache::get('x-change:machine-payment-verifier:last-dispatch-requested'),
            'last_provider_check_started_at' => Cache::get('x-change:machine-payment-verifier:last-provider-check-started'),
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($data, JSON_THROW_ON_ERROR));
        } else {
            $this->components->info($enabled ? ($healthy && $workerHealthy ? 'Machine verifier and worker heartbeats are current.' : 'Machine verifier or worker needs attention.') : 'Machine verifier is disabled.');
            $this->line('Queue: '.$queue.'; size: '.($queueSize ?? 'unavailable'));
            $this->line('Last check requested: '.($data['last_dispatch_requested_at'] ?? 'none'));
            $this->line('Last provider check started: '.($data['last_provider_check_started_at'] ?? 'none'));
            $this->line('Provider deferrals in current hour window: '.$data['provider_deferrals_in_window'].'; last reason: '.($data['last_provider_deferral_reason'] ?? 'none'));
        }

        return $enabled && (! $healthy || ! $workerHealthy) ? self::FAILURE : self::SUCCESS;
    }
}
