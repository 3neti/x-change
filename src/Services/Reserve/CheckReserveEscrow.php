<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use LBHurtado\EmiCore\Contracts\AccountTransferProvider;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\Payment\ProviderVerificationBudget;
use Throwable;

final readonly class CheckReserveEscrow
{
    public function __construct(
        private DurableReserveTransfer $transfers,
        private ProviderVerificationBudget $budget,
    ) {}

    public function check(ReserveTransfer $transfer, AccountTransferProvider $provider, bool $operator, ?int $queueDelayMs): ReserveTransfer
    {
        if ($transfer->transfer_kind !== 'issuance' || $transfer->status !== 'pending' || ! filled($transfer->provider_transaction_id)) {
            return $transfer;
        }

        return Cache::lock($this->key($transfer).':lock', 120)->get(function () use ($transfer, $provider, $operator, $queueDelayMs): ReserveTransfer {
            $current = $transfer->fresh();
            if ($current->status !== 'pending' || ! filled($current->provider_transaction_id)) {
                return $current;
            }

            $last = $this->latest($current);
            if (now()->timestamp < ($last['retry_at'] ?? 0)) {
                return $current;
            }

            // NetBank may read transaction details and both ledgers in a check.
            $allocation = $this->budget->acquire($current->provider, units: $current->provider === 'netbank' ? 3 : 1);
            if (! $allocation['allowed']) {
                $this->record($current, $operator, $queueDelayMs, 'deferred', retryAfter: $allocation['retry_after'], reason: $allocation['reason']);

                return $current;
            }

            $started = hrtime(true);
            try {
                $checked = $this->transfers->check($current, $provider);
            } catch (Throwable $exception) {
                $this->record($current, $operator, $queueDelayMs, 'check_failed', $this->elapsed($started));

                throw $exception;
            }

            $this->record($current, $operator, $queueDelayMs, match ($checked->status) {
                'provider_settled', 'treasury_posted', 'issued' => 'verified',
                'rejected' => 'rejected',
                'review_required' => 'needs_review',
                default => 'awaiting_evidence',
            }, $this->elapsed($started));

            return $checked;
        }) ?: $transfer->fresh();
    }

    /** @return array<string, mixed>|null */
    public function latest(ReserveTransfer $transfer): ?array
    {
        return Cache::get($this->key($transfer));
    }

    private function key(ReserveTransfer $transfer): string
    {
        return 'x-change:reserve-escrow-check:'.$transfer->getKey();
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }

    private function record(ReserveTransfer $transfer, bool $operator, ?int $queueDelayMs, string $outcome, ?int $durationMs = null, int $retryAfter = 10, ?string $reason = null): void
    {
        $now = now();
        $observation = [
            'outcome' => $outcome,
            'trigger' => $operator ? 'operator' : 'worker',
            'observed_at' => $now->toIso8601String(),
            'last_checked_at' => $durationMs === null ? ($this->latest($transfer)['last_checked_at'] ?? null) : $now->toIso8601String(),
            'queue_delay_ms' => $queueDelayMs,
            'check_duration_ms' => $durationMs,
            'retry_at' => $now->timestamp + $retryAfter,
            'reason' => $reason,
        ];
        Cache::put($this->key($transfer), $observation, now()->addDay());
        Log::info('Reserve escrow verification', ['reserve_reference' => $transfer->reference, 'provider' => $transfer->provider, ...$observation]);
    }
}
