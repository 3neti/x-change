<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use LBHurtado\EmiCore\Contracts\AccountTransferDebitVerifier;
use LBHurtado\EmiCore\Contracts\AccountTransferProvider;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\Payment\ProviderVerificationBudget;
use Throwable;

final readonly class CheckReserveEscrow
{
    public function __construct(
        private DurableReserveTransfer $transfers,
        private ProviderVerificationBudget $budget,
        private ImmediateReserveSubmission $pilot,
        private SettledDebitEscrowPilot $settledDebit,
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

            $paired = $this->pilot->allowsPairedLedgerVerification($current);
            $binding = 'emi.account-transfer.paired-escrow.netbank';
            $checker = $paired && app()->bound($binding) ? app($binding) : null;
            if ($paired && (! $checker instanceof AccountTransferProvider || $checker->providerCode() !== $current->provider)) {
                $this->record($current, $operator, $queueDelayMs, 'awaiting_evidence', evidenceOutcome: 'paired_verifier_unavailable');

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
                [$checked, $evidenceOutcome] = $this->transfers->checkWithEvidenceOutcome($current, $checker ?? $provider);
                if ($paired && ! $operator && $checked->status === 'pending') {
                    $checked = match ($evidenceOutcome) {
                        'transfer_pending' => $this->settledDebit->tryCappedDirectAdvance($checked),
                        'credit_missing' => $this->settledDebit->tryCappedDirectAdvance($checked, $provider),
                        default => $checked,
                    };
                    if ($checked->status === 'treasury_posted') {
                        $evidenceOutcome = $checked->bank_evidence_ciphertext['settlement_basis'];
                    }
                }
                if (! $operator && $checked->status === 'pending' && $evidenceOutcome === 'transfer_pending'
                    && (int) config('x-change.reserve_transfer.pending_direct_advance_cap_minor', 0) === 0) {
                    $checked = $this->settledDebit->tryLenientPendingDirect($checked, $provider);
                    if ($checked->status === 'treasury_posted') {
                        $evidenceOutcome = 'lenient_pending_direct';
                    }
                }
                if (! $paired && in_array($evidenceOutcome, ['credit_missing', 'credit_lookup_failed'], true) && $checked->status === 'pending') {
                    $checked = $this->settledDebit->tryPost($checked, $provider);
                    if ($checked->status === 'treasury_posted') {
                        $evidenceOutcome = 'settled_debit_and_shared_liquidity';
                    }
                }
            } catch (Throwable $exception) {
                $this->record($current, $operator, $queueDelayMs, 'check_failed', $this->elapsed($started));

                throw $exception;
            }

            $waitingForCredit = in_array($evidenceOutcome, ['credit_missing', 'credit_pending'], true);
            $creditMisses = (int) ($last['credit_missing_checks'] ?? 0);
            if ($checked->status === 'pending' && $waitingForCredit) {
                $creditMisses++;
            }
            $retryAfter = $waitingForCredit
                ? match ($creditMisses) {
                    1 => 10,
                    2 => 20,
                    3 => 40,
                    default => 60,
                }
            : 10;
            if ($waitingForCredit && $retryAfter > 15 && $this->pilot->allowsFastEscrowRetry($current)) {
                $retryAfter = 15;
            }
            $this->record($current, $operator, $queueDelayMs, match ($checked->status) {
                'provider_settled', 'treasury_posted', 'issued' => in_array($evidenceOutcome, ['pending_direct_and_shared_liquidity', 'settled_direct_and_shared_liquidity', 'lenient_pending_direct'], true) ? 'advanced' : 'verified',
                'rejected' => 'rejected',
                'review_required' => 'needs_review',
                default => 'awaiting_evidence',
            }, $this->elapsed($started), retryAfter: $retryAfter, evidenceOutcome: $evidenceOutcome, creditMisses: $creditMisses);

            if ($paired && $checked->status === 'pending'
                && in_array($evidenceOutcome, ['credit_missing', 'credit_pending', 'credit_lookup_failed', 'credit_conflicting'], true)) {
                Cache::put($this->collectDebitKey($checked), true, now()->addDay());
            } else {
                $this->checkDebitForCollect($checked, $provider);
            }

            return $checked;
        }) ?: $transfer->fresh();
    }

    /** @return array<string, mixed>|null */
    public function latest(ReserveTransfer $transfer): ?array
    {
        return Cache::get($this->key($transfer));
    }

    public function debitVerifiedForCollect(ReserveTransfer $transfer): bool
    {
        return $transfer->status === 'pending' && Cache::get($this->collectDebitKey($transfer)) === true;
    }

    private function checkDebitForCollect(ReserveTransfer $transfer, AccountTransferProvider $provider): void
    {
        if ($transfer->status !== 'pending' || $transfer->provider !== 'netbank'
            || ! ctype_digit((string) $transfer->provider_transaction_id)
            || ! $transfer->manual_return || $transfer->funding_order_id !== null
            || $transfer->currency !== 'PHP'
            || ! in_array((string) $transfer->bank_account_link_id, config('x-change.reserve_transfer.manual_return_account_links', []), true)
            || config('x-change.reserve_transfer.live_submission_enabled', false)
            || config('x-change.reserve_transfer.returns_enabled', false)
            || ! ($provider instanceof AccountTransferDebitVerifier)) {
            return;
        }

        $key = $this->collectDebitKey($transfer);
        if (Cache::get($key) !== null || ! $this->budget->acquire('netbank', units: 2)['allowed']) {
            return;
        }

        $request = AccountTransferRequestData::from($transfer->request_ciphertext);
        $verified = rescue(fn () => $provider->verifySettledDebit($request, $transfer->provider_transaction_id), false);
        Cache::put($key, $verified, $verified ? now()->addDay() : now()->addMinute());
    }

    private function collectDebitKey(ReserveTransfer $transfer): string
    {
        return $this->key($transfer).':collect-debit:'.hash('sha256', $transfer->provider_transaction_id.':'.$transfer->request_fingerprint);
    }

    private function key(ReserveTransfer $transfer): string
    {
        return 'x-change:reserve-escrow-check:'.$transfer->getKey();
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }

    private function record(ReserveTransfer $transfer, bool $operator, ?int $queueDelayMs, string $outcome, ?int $durationMs = null, int $retryAfter = 10, ?string $reason = null, ?string $evidenceOutcome = null, ?int $creditMisses = null): void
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
            'evidence_outcome' => $evidenceOutcome,
            'credit_missing_checks' => $creditMisses ?? $this->latest($transfer)['credit_missing_checks'] ?? 0,
        ];
        Cache::put($this->key($transfer), $observation, now()->addDay());
        Log::info('Reserve escrow verification', ['reserve_reference' => $transfer->reference, 'provider' => $transfer->provider, 'provider_transaction_id' => $transfer->provider_transaction_id, ...$observation]);
    }
}
