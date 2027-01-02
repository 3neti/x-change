<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LBHurtado\EmiCore\Contracts\AccountTransferProvider;
use LBHurtado\EmiCore\Contracts\StructuredAccountTransferDebitVerifier;
use LBHurtado\EmiCore\Contracts\ZeroFeeAccountTransferDebitVerifier;
use LBHurtado\EmiCore\Data\Providers\AccountTransferEvidenceData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\EmiCore\Enums\AccountTransferDebitVerification;
use LBHurtado\EmiCore\Enums\AccountTransferStatus;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\Payment\ProviderVerificationBudget;
use LBHurtado\XChange\Services\Treasury\TreasuryBaselineBank;
use Throwable;

final readonly class SettledDebitEscrowPilot
{
    public function __construct(
        private ImmediateReserveSubmission $pilot,
        private DurableReserveTransfer $transfers,
        private ReserveTransferTreasuryPosting $posting,
        private TreasuryBaselineBank $bank,
        private ProviderVerificationBudget $budget,
        private ReserveTransferJournal $journal,
        private DirectEscrowActivationPolicy $policy,
    ) {}

    public function tryPost(ReserveTransfer $transfer, AccountTransferProvider $provider): ReserveTransfer
    {
        $cap = (int) config('x-change.reserve_transfer.settled_debit_cap_minor', 0);
        if ($cap < $transfer->amount_minor || $cap <= 0 || ! $this->pilot->allowsSettledDebit($transfer)
            || ! $provider instanceof ZeroFeeAccountTransferDebitVerifier
            || ! $this->budget->acquire($transfer->provider, units: 3)['allowed']) {
            return $transfer;
        }

        return $this->postWithSharedLiquidity($transfer, $cap, $provider);
    }

    public function tryLenientPendingDirect(ReserveTransfer $transfer, AccountTransferProvider $provider): ReserveTransfer
    {
        if ($transfer->provider !== 'netbank' || $transfer->voucher_id === null || $transfer->submitted_at === null
            || $transfer->collect_confirmation !== null || $transfer->sandbox_allocation !== null
            || $transfer->funding_order_id !== null || ! $provider instanceof StructuredAccountTransferDebitVerifier
            || $this->policy->mode() !== 'lenient'
            || ! $this->budget->acquire($transfer->provider, units: 2)['allowed']) {
            return $transfer;
        }

        $this->transfers->assertFrozen($transfer);
        $request = AccountTransferRequestData::from($transfer->request_ciphertext);
        $transaction = $transfer->provider_transaction_id;
        $resource = $transfer->treasury_binding_ciphertext['reserve_resource'] ?? null;
        if (! is_string($transaction) || ! is_string($resource)
            || $provider->inspectAccountTransferDebit($request, $transaction) !== AccountTransferDebitVerification::SettlementPending) {
            return $transfer;
        }

        return DB::transaction(function () use ($transfer, $transaction, $resource): ReserveTransfer {
            $locked = ReserveTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
            if ($locked->status !== 'pending' || $locked->voucher_id !== $transfer->voucher_id
                || $locked->collect_confirmation !== null || $locked->provider_transaction_id !== $transaction
                || $locked->request_fingerprint !== $transfer->request_fingerprint) {
                return $locked;
            }

            $resourceId = DB::table('treasury_settlement_resources')->where('resource_reference', $resource)
                ->where('currency', $locked->currency)->lockForUpdate()->value('id');
            if ($resourceId === null) {
                return $locked;
            }

            $locked->forceFill([
                'bank_evidence_ciphertext' => [
                    'provider_transaction_id' => $transaction,
                    'provider_status' => 'pending',
                    'request_fingerprint' => $locked->request_fingerprint,
                    'settlement_basis' => 'lenient_pending_direct',
                ],
                'early_escrow_resource_id' => $resourceId,
                'early_escrow_credit_state' => 'pending',
            ])->save();
            $this->journal->recordActivationGate($locked, 'lenient', AccountTransferDebitVerification::SettlementPending->value,
                true, 1, 'pending_background_reconciliation');

            return $this->posting->post($locked);
        }, attempts: 3);
    }

    public function tryCappedDirectAdvance(ReserveTransfer $transfer, ?AccountTransferProvider $settledDebitProvider = null): ReserveTransfer
    {
        $cap = (int) config('x-change.reserve_transfer.pending_direct_advance_cap_minor', 0);
        if ($cap <= 0 || $cap > 5000 || $cap < $transfer->amount_minor
            || ! $this->allowsCappedDirectAdvance($transfer)
            || ($settledDebitProvider !== null && ! $settledDebitProvider instanceof StructuredAccountTransferDebitVerifier)
            || ! $this->budget->acquire($transfer->provider, units: $settledDebitProvider === null ? 1 : 3)['allowed']) {
            return $transfer;
        }

        return $this->postWithSharedLiquidity($transfer, $cap, $settledDebitProvider, transactionScoped: true);
    }

    private function allowsCappedDirectAdvance(ReserveTransfer $transfer): bool
    {
        return $transfer->submitted_at !== null
            && $transfer->provider_transaction_id === (string) config('x-change.reserve_transfer.pending_direct_advance_transaction_id')
            && $this->pilot->allowsPairedLedgerVerification($transfer)
            && $this->pilot->allowsLiquidityAdvance($transfer);
    }

    private function postWithSharedLiquidity(ReserveTransfer $transfer, int $cap, ?StructuredAccountTransferDebitVerifier $provider, bool $transactionScoped = false): ReserveTransfer
    {
        $pendingAdvance = $provider === null;
        $this->transfers->assertFrozen($transfer);
        $request = AccountTransferRequestData::from($transfer->request_ciphertext);
        $resource = $transfer->treasury_binding_ciphertext['reserve_resource'] ?? null;
        $transaction = $transfer->provider_transaction_id;
        if (! is_string($resource) || ! is_string($transaction)) {
            return $transfer;
        }

        try {
            $debit = match (true) {
                $provider instanceof ZeroFeeAccountTransferDebitVerifier && ! $transactionScoped => $provider->inspectZeroFeeAccountTransferDebit($request, $transaction),
                $provider !== null && $transactionScoped => $provider->inspectAccountTransferDebit($request, $transaction),
                $pendingAdvance => AccountTransferDebitVerification::Verified,
                default => AccountTransferDebitVerification::ConflictingEvidence,
            };
            if ($debit !== AccountTransferDebitVerification::Verified
                || preg_replace('/\\D/', '', $this->bank->account($transfer->reserve_treasury_connection)) !== preg_replace('/\\D/', '', $request->destinationAccountNumber)) {
                return $transfer;
            }
            $balance = $this->bank->read($request->destinationAccountNumber);
            $available = $balance['available_balance_minor'] ?? null;
            $fetchedAt = is_string($balance['fetched_at'] ?? null) ? Carbon::parse($balance['fetched_at']) : null;
        } catch (Throwable $exception) {
            report($exception);

            return $transfer;
        }
        if (($balance['currency'] ?? null) !== $request->currency || ! is_int($available) || $fetchedAt === null) {
            return $transfer;
        }

        return DB::transaction(function () use ($transfer, $resource, $request, $transaction, $available, $fetchedAt, $cap, $pendingAdvance, $transactionScoped): ReserveTransfer {
            $locked = ReserveTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
            if ($locked->provider_transaction_id !== $transaction || $locked->request_fingerprint !== $transfer->request_fingerprint
                || ! ($transactionScoped ? $this->allowsCappedDirectAdvance($locked) : $this->pilot->allowsSettledDebit($locked))
                || $fetchedAt->lt(now()->subSeconds(30)) || $fetchedAt->gt(now()->addSeconds(5))) {
                return $locked;
            }
            $resourceId = DB::table('treasury_settlement_resources')->where('resource_reference', $resource)
                ->where('currency', $request->currency)->lockForUpdate()->value('id');
            if ($resourceId === null || ! $this->hasCapacity((int) $resourceId, $locked, $available, $cap)) {
                return $locked;
            }

            $basis = match (true) {
                $pendingAdvance => 'pending_direct_and_shared_liquidity',
                $transactionScoped => 'settled_direct_and_shared_liquidity',
                default => 'settled_debit_and_shared_liquidity',
            };
            $evidence = $transactionScoped
                ? ['provider_transaction_id' => $transaction, 'provider_status' => $pendingAdvance ? 'pending' : 'settled',
                    'request_fingerprint' => $locked->request_fingerprint]
                : (new AccountTransferEvidenceData($request->reference, $request->sourceAccountNumber,
                    $request->destinationAccountNumber, $request->sourceCustomerId, $request->amountMinor, $request->currency, 'DIRECT', 0))->toArray();
            $locked->forceFill([
                'status' => $transactionScoped ? 'pending' : 'provider_settled',
                'provider_settled_at' => $transactionScoped ? null : now(),
                'bank_evidence_ciphertext' => [...$evidence, 'settlement_basis' => $basis],
                'early_escrow_resource_id' => $resourceId,
                'early_escrow_credit_state' => 'pending',
            ])->save();
            if (! $transactionScoped) {
                $this->journal->recordBankSettlement($locked);
            }

            return $this->posting->post($locked);
        }, attempts: 3);
    }

    private function hasCapacity(int $resourceId, ReserveTransfer $transfer, int $available, int $cap): bool
    {
        $exposure = (int) ReserveTransfer::query()->where('early_escrow_resource_id', $resourceId)
            ->whereIn('early_escrow_credit_state', ['pending', 'review_required'])->sum('amount_minor');
        if ($exposure > $cap - $transfer->amount_minor) {
            return false;
        }

        $inventories = DB::table('treasury_inventories')->where('settlement_resource_id', $resourceId)
            ->where('currency', $transfer->currency)->orderBy('id')->lockForUpdate()->get(['balance_minor']);
        $walletTable = config('wallet.wallet.table', 'wallets');
        $positions = DB::table('treasury_positions as position')
            ->leftJoin($walletTable.' as ledger', 'position.internal_ledger_id', '=', 'ledger.id')
            ->where('position.settlement_resource_id', $resourceId)->where('position.currency', $transfer->currency)
            ->get(['ledger.balance']);
        if ($inventories->isEmpty() || $positions->isEmpty() || $positions->contains(fn ($position): bool => $position->balance === null)) {
            return false;
        }
        $protected = max($inventories->sum(fn ($inventory): int => max(0, (int) $inventory->balance_minor)),
            $positions->sum(fn ($position): int => max(0, (int) $position->balance)));

        // Treat the snapshot as potentially including every credit this pilot has yet to verify.
        $cashFloor = $available - $exposure - $transfer->amount_minor;

        return $cashFloor - $protected >= $transfer->amount_minor;
    }

    public function reconcile(ReserveTransfer $transfer): void
    {
        if ($transfer->status !== 'issued' || $transfer->early_escrow_credit_state !== 'pending'
            || ! app()->bound('emi.account-transfer.two-ledger.netbank')
            || ! $this->budget->acquire($transfer->provider, units: 3)['allowed']) {
            return;
        }
        $provider = app('emi.account-transfer.two-ledger.netbank');
        if (! $provider instanceof AccountTransferProvider || $provider->providerCode() !== $transfer->provider
            || ! is_string($transaction = $transfer->provider_transaction_id)) {
            return;
        }

        $this->transfers->assertFrozen($transfer);
        $request = AccountTransferRequestData::from($transfer->request_ciphertext);
        try {
            $result = $provider->checkStatus($transaction);
        } catch (Throwable $exception) {
            report($exception);

            return;
        }
        $outcome = $result->toArray()['evidenceOutcome'] ?? null;
        $matched = $outcome === 'both_ledgers_verified' && $result->status === AccountTransferStatus::Settled
            && $result->providerTransactionId === $transaction && $result->evidence instanceof AccountTransferEvidenceData
            && $this->transfers->evidenceMatches($request, $result->evidence);
        $review = $result->providerTransactionId !== $transaction || $result->status === AccountTransferStatus::Rejected
            || ($result->status === AccountTransferStatus::Settled && ! $matched)
            || in_array($outcome, ['debit_conflicting', 'credit_conflicting', 'rail_currency_or_fee_mismatch'], true);
        if (! $matched && ! $review) {
            return;
        }

        DB::transaction(function () use ($transfer, $transaction, $matched, $result): void {
            $locked = ReserveTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
            if ($locked->early_escrow_credit_state !== 'pending' || $locked->provider_transaction_id !== $transaction
                || $locked->request_fingerprint !== $transfer->request_fingerprint) {
                return;
            }
            $state = $matched ? 'reconciled' : 'review_required';
            $locked->forceFill([
                'early_escrow_credit_state' => $state,
                'provider_settled_at' => $matched ? ($locked->provider_settled_at ?? now()) : $locked->provider_settled_at,
                'bank_evidence_ciphertext' => [...$locked->bank_evidence_ciphertext, 'destination_reconciliation' => [
                    'state' => $state, 'observed_at' => now()->toIso8601String(), 'evidence' => $matched ? $result->evidence->toArray() : null,
                ]],
            ])->save();
        }, attempts: 3);
    }
}
