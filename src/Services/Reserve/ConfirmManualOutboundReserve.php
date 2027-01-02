<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LBHurtado\EmiCore\Contracts\AccountTransferDebitVerifier;
use LBHurtado\EmiCore\Contracts\StructuredAccountTransferDebitVerifier;
use LBHurtado\EmiCore\Data\Providers\AccountTransferEvidenceData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\EmiCore\Enums\AccountTransferDebitVerification;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Enums\TreasuryOperatorCapability;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\Payment\ProviderVerificationBudget;
use LBHurtado\XChange\Services\Treasury\TreasuryOperatorAuthority;
use RuntimeException;

final readonly class ConfirmManualOutboundReserve
{
    private const RETRY_DELAYS = [10, 30, 60, 120];

    public function __construct(
        private DurableReserveTransfer $transfers,
        private ReserveTransferTreasuryPosting $posting,
        private IssueReserveBackedPayCode $issuance,
        private ReserveTransferJournal $journal,
        private ProviderVerificationBudget $budget,
        private DirectEscrowActivationPolicy $policy,
    ) {}

    public function confirm(string $reference, string $transactionId, string $operatorId): Voucher
    {
        if (! in_array($operatorId, config('x-change.reserve_transfer.manual_return_operator_ids', []), true)
            || ! ctype_digit($transactionId) || strlen($transactionId) > 32) {
            throw new RuntimeException('An authorized Treasury operator and a NetBank transaction ID are required.');
        }

        return $this->recover($reference, $transactionId, $operatorId);
    }

    public function confirmFromCockpit(ReserveTransfer $transfer, Model $operator, string $transactionId, int $amountMinor, string $destination): ?Voucher
    {
        $authority = app(TreasuryOperatorAuthority::class);
        $authority->assertAllows($operator, TreasuryOperatorCapability::ViewReconciliation);
        $authority->assertAllows($operator, TreasuryOperatorCapability::ConfirmOutboundEscrow);
        $this->assertRecoverable($transfer, $transactionId);
        $this->transfers->assertFrozen($transfer);
        $request = AccountTransferRequestData::from($transfer->request_ciphertext);
        if ($request->amountMinor !== $amountMinor
            || preg_replace('/\D+/', '', $request->destinationAccountNumber) !== preg_replace('/\D+/', '', $destination)) {
            throw new RuntimeException('The Collect credit amount and destination must match the frozen issuance.');
        }

        $operatorReference = 'cockpit:'.$operator->getMorphClass().':'.$operator->getKey();
        if (! ($this->provider() instanceof StructuredAccountTransferDebitVerifier) || $transfer->status !== 'pending') {
            return $this->recover($transfer->reference, $transactionId, $operatorReference);
        }

        return Cache::lock($this->lockKey($transfer), 120)->block(5, function () use ($transfer, $operator, $transactionId, $operatorReference): ?Voucher {
            $transfer = DB::transaction(function () use ($transfer, $operator, $transactionId, $operatorReference): ReserveTransfer {
                $locked = ReserveTransfer::query()->lockForUpdate()->findOrFail($transfer->getKey());
                $this->assertRecoverable($locked, $transactionId);
                $this->transfers->assertFrozen($locked);

                if ($locked->status === 'pending' && $locked->collect_confirmation === null) {
                    $locked->forceFill(['collect_confirmation' => [
                        'transaction_id' => $transactionId,
                        'request_fingerprint' => $locked->request_fingerprint,
                        'operator' => $operatorReference,
                        'operator_type' => $operator->getMorphClass(),
                        'operator_id' => (string) $operator->getKey(),
                        'confirmed_at' => now()->toIso8601String(),
                        'expires_at' => now()->addMinutes(5)->timestamp,
                        'retry_at' => now()->timestamp,
                        'attempts' => 0,
                        'state' => 'awaiting_debit',
                    ]])->save();
                    $this->journal->recordCollectAttestation($locked, $operatorReference);
                } elseif ($locked->status === 'pending' && $this->policy->mayReviewSavedCredit($locked)) {
                    $locked->forceFill(['collect_confirmation' => [
                        ...$locked->collect_confirmation,
                        'state' => 'awaiting_debit',
                        'expires_at' => now()->addMinutes(5)->timestamp,
                        'retry_at' => now()->timestamp,
                        'attempts' => 0,
                        'activation_policy' => 'lenient',
                    ]])->save();
                }

                return $locked;
            });

            return $transfer->status === 'pending'
                ? $this->verifyConfirmation($transfer)
                : $this->recover($transfer->reference, $transactionId, $operatorReference);
        });
    }

    public function resumeCollectConfirmation(ReserveTransfer $transfer): void
    {
        if (config('x-change.reserve_transfer.live_submission_enabled', false)
            || config('x-change.reserve_transfer.returns_enabled', false)) {
            return;
        }

        Cache::lock($this->lockKey($transfer), 120)->get(function () use ($transfer): void {
            $current = $transfer->fresh();
            if ($current?->status === 'pending' && $current->collect_confirmation !== null) {
                $this->verifyConfirmation($current);
            }
        });
    }

    private function lockKey(ReserveTransfer $transfer): string
    {
        return 'x-change:collect-confirmation:'.$transfer->getKey();
    }

    private function verifyConfirmation(ReserveTransfer $transfer): ?Voucher
    {
        $confirmation = $transfer->collect_confirmation;
        if ($confirmation['state'] !== 'awaiting_debit' || $confirmation['retry_at'] > now()->timestamp) {
            return null;
        }

        $this->assertRecoverable($transfer, $confirmation['transaction_id']);
        $this->transfers->assertFrozen($transfer);
        $authority = app(TreasuryOperatorAuthority::class);
        $operatorClass = Relation::getMorphedModel($confirmation['operator_type']) ?? $confirmation['operator_type'];
        $operator = is_subclass_of($operatorClass, Model::class) ? $operatorClass::query()->find($confirmation['operator_id']) : null;
        if (! $operator instanceof Model || ! $authority->allows($operator, TreasuryOperatorCapability::ViewReconciliation)
            || ! $authority->allows($operator, TreasuryOperatorCapability::ConfirmOutboundEscrow)
            || ! hash_equals($transfer->request_fingerprint, $confirmation['request_fingerprint'])) {
            $this->recordConfirmation($transfer, $confirmation, 'review_required', 'authorization_or_binding_changed');

            return null;
        }

        $mode = $this->policy->mode();
        $attempt = $confirmation['attempts'];
        if ($confirmation['expires_at'] <= now()->timestamp || $attempt >= count(self::RETRY_DELAYS)) {
            $this->recordConfirmation($transfer, $confirmation, 'review_required', 'retry_limit_reached');

            return null;
        }

        $provider = $this->provider();
        if (! $provider instanceof StructuredAccountTransferDebitVerifier || $provider->providerCode() !== 'netbank') {
            $this->recordConfirmation($transfer, $confirmation, 'review_required', 'structured_verifier_unavailable');

            return null;
        }

        $allocation = $this->budget->acquire('netbank', units: 2);
        if (! $allocation['allowed']) {
            $confirmation['retry_at'] = min($confirmation['expires_at'], now()->timestamp + $allocation['retry_after']);
            $this->recordConfirmation($transfer, $confirmation, 'awaiting_debit', 'provider_budget_deferred');

            return null;
        }

        $confirmation['attempts']++;
        $confirmation['activation_policy'] = $mode;
        $confirmation['retry_at'] = now()->timestamp + self::RETRY_DELAYS[$attempt];
        $this->recordConfirmation($transfer, $confirmation, 'awaiting_debit', 'checking');
        $request = AccountTransferRequestData::from($transfer->request_ciphertext);
        $result = $provider->inspectAccountTransferDebit($request, $confirmation['transaction_id']);

        $accepted = $this->policy->acceptsDebit($mode, $result);
        if (($transfer->collect_confirmation['outcome'] ?? null) !== $result->value || $accepted) {
            $this->journal->recordActivationGate($transfer, $mode, $result->value, $accepted, $confirmation['attempts']);
        }

        if ($accepted) {
            return $this->recover($transfer->reference, $confirmation['transaction_id'], $confirmation['operator'], $result);
        }

        $state = $result->retryable() && $confirmation['attempts'] < count(self::RETRY_DELAYS)
            ? 'awaiting_debit' : 'review_required';
        $this->recordConfirmation($transfer, $confirmation, $state, $result->value);

        return null;
    }

    /** @param array<string, mixed> $confirmation */
    private function recordConfirmation(ReserveTransfer $transfer, array $confirmation, string $state, string $outcome): void
    {
        ReserveTransfer::query()->whereKey($transfer->getKey())->where('status', 'pending')->update([
            'collect_confirmation' => json_encode([...$confirmation, 'state' => $state, 'outcome' => $outcome], JSON_THROW_ON_ERROR),
        ]);
    }

    private function provider(): mixed
    {
        $providerClass = config('x-change.reserve_transfer.provider_class') ?: config('emi.account_transfer_providers.netbank');

        return is_string($providerClass) && (class_exists($providerClass) || app()->bound($providerClass)) ? app($providerClass) : null;
    }

    private function recover(string $reference, string $transactionId, string $operatorId, ?AccountTransferDebitVerification $verification = null): Voucher
    {
        $transfer = ReserveTransfer::query()->where('reference', $reference)
            ->where('provider', 'netbank')->where('transfer_kind', 'issuance')->sole();
        $this->assertRecoverable($transfer, $transactionId);

        if ($transfer->status === 'pending') {
            $transfer = $this->confirmSettlement($transfer, $transactionId, $operatorId, $verification);
        }

        $posted = $this->posting->post($transfer);
        $owner = $posted->owner;
        if (! $owner instanceof Model) {
            throw new RuntimeException('The original issuance owner is unavailable.');
        }

        return $this->issuance->issue($posted, $owner);
    }

    private function confirmSettlement(ReserveTransfer $transfer, string $transactionId, string $operatorId, ?AccountTransferDebitVerification $verification): ReserveTransfer
    {
        $this->transfers->assertFrozen($transfer);
        $request = AccountTransferRequestData::from($transfer->request_ciphertext);
        $provider = $this->provider();
        $pendingCredit = $verification === AccountTransferDebitVerification::SettlementPending
            && $this->policy->mode() === 'lenient'
            && $transfer->collect_confirmation !== null;
        if (! $pendingCredit && $verification !== AccountTransferDebitVerification::Verified
            && (! $provider instanceof AccountTransferDebitVerifier || $provider->providerCode() !== 'netbank'
                || ! $provider->verifySettledDebit($request, $transactionId))) {
            throw new RuntimeException('The settled NetBank transfer and its source debit must match the frozen issuance.');
        }

        return DB::transaction(function () use ($transfer, $transactionId, $operatorId, $request, $pendingCredit): ReserveTransfer {
            $locked = ReserveTransfer::query()->lockForUpdate()->findOrFail($transfer->getKey());
            $this->assertRecoverable($locked, $transactionId);
            if ($locked->status !== 'pending') {
                return $locked;
            }

            $this->transfers->assertFrozen($locked);
            if ($pendingCredit && (($locked->collect_confirmation['transaction_id'] ?? null) !== $transactionId
                || ($locked->collect_confirmation['request_fingerprint'] ?? null) !== $locked->request_fingerprint
                || ($locked->collect_confirmation['state'] ?? null) !== 'awaiting_debit')) {
                throw new RuntimeException('The Collect credit is no longer bound to this issuance.');
            }
            $this->transfers->assertHold($locked);
            app(ReserveIssuanceSnapshot::class)->assertFeeHold($locked);
            $evidence = new AccountTransferEvidenceData(
                $request->reference, $request->sourceAccountNumber, $request->destinationAccountNumber,
                $request->sourceCustomerId, $request->amountMinor, 'PHP', 'DIRECT', 0,
            );
            $locked->forceFill([
                'status' => 'provider_settled',
                'provider_settled_at' => $pendingCredit ? null : now(),
                'bank_evidence_ciphertext' => $pendingCredit
                    ? [...$evidence->toArray(), 'settlement_basis' => 'audited_collect_posted_credit', 'provider_status' => 'pending']
                    : $evidence->toArray(),
                'collect_confirmation' => $locked->collect_confirmation === null ? null : [
                    ...$locked->collect_confirmation, 'state' => 'verified', 'outcome' => 'verified',
                ],
            ])->save();
            $this->journal->recordManualOutboundConfirmation($locked, $operatorId);

            return $locked;
        }, attempts: 3);
    }

    private function assertRecoverable(ReserveTransfer $transfer, string $transactionId): void
    {
        if ($transfer->provider !== 'netbank' || $transfer->transfer_kind !== 'issuance'
            || ! ctype_digit($transactionId) || strlen($transactionId) > 32
            || ! $transfer->manual_return || $transfer->funding_order_id !== null
            || $transfer->provider_transaction_id !== $transactionId || $transfer->currency !== 'PHP'
            || ! in_array((string) $transfer->bank_account_link_id, config('x-change.reserve_transfer.manual_return_account_links', []), true)
            || config('x-change.reserve_transfer.live_submission_enabled', false)
            || config('x-change.reserve_transfer.returns_enabled', false)
            || ! in_array($transfer->status, ['pending', 'provider_settled', 'treasury_posted', 'issued'], true)) {
            throw new RuntimeException('The existing pilot transfer is unavailable for manual outbound confirmation.');
        }
    }
}
