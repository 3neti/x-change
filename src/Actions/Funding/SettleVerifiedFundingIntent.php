<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\Funding;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LBHurtado\EmiCore\Models\ProviderFundingObservation;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryInventoryOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryData;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryRecognitionData;
use LBHurtado\XChange\Actions\Payment\RecordSettledPayment;
use LBHurtado\XChange\Contracts\FundingAccountCreditContract;
use LBHurtado\XChange\Contracts\TreasuryPositionLedgerResolverContract;
use LBHurtado\XChange\Contracts\VerifiedTreasuryFundingAllocationContract;
use LBHurtado\XChange\Data\Funding\FundingIntentTransitionData;
use LBHurtado\XChange\Enums\FundingIntentPurpose;
use LBHurtado\XChange\Enums\FundingIntentStatus;
use LBHurtado\XChange\Enums\PayCodeIssuanceFundingOrderStatus;
use LBHurtado\XChange\Exceptions\FundingEvidenceAlreadyClaimed;
use LBHurtado\XChange\Exceptions\FundingSettlementDenied;
use LBHurtado\XChange\Jobs\Funding\ResumeOnDemandPayCodeIssuanceJob;
use LBHurtado\XChange\Models\FundingIntent;
use LBHurtado\XChange\Models\FundingSettlement;
use LBHurtado\XChange\Services\Banking\AssignedFundingTreasuryConnection;
use LBHurtado\XChange\Services\Checkout\CheckoutLifecycle;
use LBHurtado\XChange\Services\Funding\AssignedAccountFundingPolicy;
use LBHurtado\XChange\Services\Funding\FreshFundingBoundary;
use LBHurtado\XChange\Services\Funding\SharedFundingTreasuryConnection;
use LBHurtado\XChange\Services\Treasury\TreasuryInventoryRegistrationService;

class SettleVerifiedFundingIntent
{
    public function __construct(
        private readonly TreasuryInventoryOperationContract $treasury,
        private readonly TreasuryInventoryRegistrationService $inventoryRegistration,
        private readonly VerifiedTreasuryFundingAllocationContract $allocations,
        private readonly TreasuryPositionLedgerResolverContract $positionLedgers,
        private readonly FundingAccountCreditContract $accounts,
        private readonly TransitionFundingIntent $transition,
        private readonly ApplyFundingRecoveryToAccount $applyRecovery,
        private readonly PlaceSettledOnDemandIssuanceHold $onDemandIssuanceHold,
        private readonly RecordLateOnDemandIssuancePayment $lateOnDemandPayment,
        private readonly ClaimFundingEvidence $claimEvidence,
        private readonly AssessIssuanceFundingAttribution $attribution,
        private readonly LockIssuanceFundingAttribution $attributionLock,
        private readonly CheckoutLifecycle $checkouts,
        private readonly RecordSettledPayment $settledPayments,
    ) {}

    public function handle(FundingIntent $intent, bool $reviewedClosedOrder = false, ?string $releasedIssuanceHold = null): FundingSettlement
    {
        return DB::transaction(function () use ($intent, $reviewedClosedOrder, $releasedIssuanceHold): FundingSettlement {
            if ($intent->purpose === FundingIntentPurpose::OnDemandIssuance) {
                $this->attributionLock->handle($intent->provider_code, $intent->currency);
            }
            $locked = FundingIntent::query()->lockForUpdate()->findOrFail($intent->getKey());

            if ($locked->provider_code !== $intent->provider_code || $locked->currency !== $intent->currency || $locked->purpose !== ($intent->purpose ?? FundingIntentPurpose::AccountFunding)) {
                throw FundingSettlementDenied::because('the funding attribution scope changed');
            }
            $existing = FundingSettlement::query()
                ->where('funding_intent_id', $locked->getKey())
                ->first();

            if ($existing instanceof FundingSettlement) {
                return $existing;
            }

            app(FreshFundingBoundary::class)->assertEligible($locked);

            if ($locked->status !== FundingIntentStatus::Verified) {
                throw FundingSettlementDenied::because('the Funding Intent is not verified');
            }

            $observation = $this->verifiedObservation($locked);

            $destinationSnapshot = $locked->destination_snapshot_ciphertext;
            $dedicatedConnection = null;
            $issuanceConnection = null;
            if ($locked->provider_code === 'netbank' && data_get($destinationSnapshot, 'mode') === 'shared') {
                $snapshotNumber = preg_replace('/\D+/', '', (string) data_get($destinationSnapshot, 'bankAccountNumber', ''));
                $sharedNumber = preg_replace('/\D+/', '', (string) config('payment-gateway.netbank.funding.corporate_account_number'));
                if ($snapshotNumber === '' || $sharedNumber === '' || ! hash_equals($sharedNumber, $snapshotNumber)) {
                    throw FundingSettlementDenied::because('the shared funding order does not match the current shared bank account');
                }
            }
            if ($locked->provider_code === 'netbank' && data_get($destinationSnapshot, 'mode') === 'dedicated') {
                $holder = data_get($this->accounts->resolve($locked->account_reference), 'holder');
                if (! $holder instanceof Model || ! is_array($destinationSnapshot)) {
                    throw FundingSettlementDenied::because('the dedicated funding account owner is unavailable');
                }
                $dedicatedConnection = app(AssignedFundingTreasuryConnection::class)->resolve(
                    $holder, $locked->provider_code, $locked->currency, $destinationSnapshot,
                );
            }

            if ($locked->purpose === FundingIntentPurpose::OnDemandIssuance) {
                $order = $locked->issuanceFundingOrder()->lockForUpdate()->first();
                if ($order === null) {
                    throw FundingSettlementDenied::because('the issuance funding order is missing and requires review');
                }
                $issuanceConnection = $dedicatedConnection;
                if ($issuanceConnection === null && $locked->provider_code === 'netbank' && data_get($destinationSnapshot, 'mode') === 'shared') {
                    $issuanceConnection = app(SharedFundingTreasuryConnection::class)->resolve(
                        $locked->provider_code, $locked->currency, $destinationSnapshot,
                    );
                }
                if ($issuanceConnection !== null && $order->connection_reference !== $issuanceConnection->reference) {
                    throw FundingSettlementDenied::because('the funding order Treasury connection does not match the selected bank account');
                }
                if ($dedicatedConnection !== null
                    && (data_get($destinationSnapshot, 'metadata.require_exact_vca') !== true
                        || data_get($observation->metadata, 'exact_vca_verified') !== true)) {
                    throw FundingSettlementDenied::because('the exact dedicated funding VCA has not been verified');
                }
                if (! $reviewedClosedOrder && $order !== null && in_array($order->status, [PayCodeIssuanceFundingOrderStatus::Expired, PayCodeIssuanceFundingOrderStatus::Cancelled], true)) {
                    throw FundingSettlementDenied::because('the closed funding order requires payment review');
                }
                if ($order !== null && ! $this->attribution->isUnambiguous($order, $observation)) {
                    throw FundingSettlementDenied::because('the provider payment cannot be uniquely attributed to the funding order');
                }
            }

            try {
                $this->claimEvidence->handle($locked, $observation);
            } catch (FundingEvidenceAlreadyClaimed) {
                throw FundingSettlementDenied::because(
                    'the provider transaction is already claimed by another Funding Intent',
                );
            }

            $treasury = $dedicatedConnection === null
                ? $this->treasuryConfiguration($locked->provider_code)
                : [
                    'inventory_reference' => $dedicatedConnection->inventoryReference,
                    'settlement_resource_reference' => $dedicatedConnection->settlementResourceReference,
                    'resource_type' => $dedicatedConnection->settlementResourceType,
                ];
            $evidenceScope = hash('sha256', implode('|', [
                $locked->provider_code,
                $observation->provider_transaction_id,
            ]));
            $operationReference = 'funding-recognition:'.$evidenceScope;
            $idempotencyKey = 'funding-recognition-key:'.$evidenceScope;
            $externalReference = $locked->provider_code.':'.$observation->provider_transaction_id;

            $this->inventoryRegistration->ensure(new TreasuryInventoryData(
                inventoryReference: $treasury['inventory_reference'],
                resourceType: $treasury['resource_type'],
                currency: $locked->currency,
                capacityMinor: 0,
                status: 'requested',
                idempotencyKey: 'register:'.$treasury['inventory_reference'],
                externalReference: $treasury['settlement_resource_reference'],
                metadata: [
                    'provider' => $locked->provider_code,
                ],
            ));

            $recognition = $this->treasury->recognize(new TreasuryInventoryRecognitionData(
                operationReference: $operationReference,
                inventoryReference: $treasury['inventory_reference'],
                settlementResourceReference: $treasury['settlement_resource_reference'],
                amountMinor: $observation->net_amount_minor,
                currency: $observation->currency,
                status: 'requested',
                idempotencyKey: $idempotencyKey,
                effectiveAt: $observation->occurred_at?->toRfc3339String(),
                externalReference: $externalReference,
                metadata: [
                    'provider_transaction_id' => $observation->provider_transaction_id,
                    'gross_amount_minor' => $observation->gross_amount_minor,
                    'fee_amount_minor' => $observation->fee_amount_minor,
                ],
            ));

            $allocation = $this->allocations->allocate(
                accountReference: $locked->account_reference,
                provider: $locked->provider_code,
                amountMinor: $observation->net_amount_minor,
                currency: $observation->currency,
                evidenceReference: $externalReference,
                metadata: [
                    'source' => 'verified_provider_funding',
                    'provider' => $locked->provider_code,
                    'provider_transaction_id' => $observation->provider_transaction_id,
                    'funding_intent_purpose' => $locked->purpose->value,
                    ...(($dedicatedConnection ?? $issuanceConnection) === null ? [] : ['funding_destination_snapshot' => $destinationSnapshot]),
                ],
            );

            $settlement = FundingSettlement::query()->create([
                'funding_intent_id' => $locked->getKey(),
                'provider_funding_observation_id' => $observation->getKey(),
                'provider_code' => $locked->provider_code,
                'account_reference' => $locked->account_reference,
                'gross_amount_minor' => $observation->gross_amount_minor,
                'fee_amount_minor' => $observation->fee_amount_minor,
                'net_amount_minor' => $observation->net_amount_minor,
                'currency' => $observation->currency,
                'treasury_inventory_reference' => $treasury['inventory_reference'],
                'treasury_operation_reference' => $recognition->operationReference,
                'wallet_transaction_id' => $allocation->destinationTransactionId,
                'wallet_transaction_uuid' => $allocation->destinationTransactionUuid,
                'settled_at' => now(),
                'metadata' => [
                    'settlement_resource_reference' => $treasury['settlement_resource_reference'],
                    'provider_verification_source' => $observation->verification_source,
                    ...($dedicatedConnection !== null && $locked->purpose === FundingIntentPurpose::AccountFunding ? [
                        'attribution_policy' => 'assigned_account_client_funds',
                        'requested_amount_matches' => $observation->gross_amount_minor === $locked->expected_amount_minor,
                        'payer_identity_matched' => data_get($observation->metadata, 'payer_identity_matched'),
                    ] : []),
                    'treasury_source_position_reference' => $allocation->sourcePositionReference,
                    'treasury_destination_position_reference' => $allocation->destinationPositionReference,
                    'treasury_position_recognition_reference' => $allocation->recognitionOperationReference,
                    'treasury_position_allocation_reference' => $allocation->allocationOperationReference,
                    'treasury_position_transfer_uuid' => $allocation->transferUuid,
                    'treasury_position_based' => $allocation->positionBased,
                ],
            ]);
            $account = $allocation->positionBased
                ? $this->positionLedgers->resolve(
                    $allocation->destinationPositionReference,
                )
                : $this->accounts->resolve($locked->account_reference);
            $recoveryAppliedAmountMinor = $locked->purpose !== FundingIntentPurpose::AccountFunding
                ? 0
                : $this->applyRecovery->handle(
                    accountReference: $locked->account_reference,
                    account: $account,
                    settlement: $settlement,
                );

            $fundingOrder = null;

            if ($locked->purpose === FundingIntentPurpose::OnDemandIssuance) {
                $fundingOrder = $this->lateOnDemandPayment->handle($locked, $observation)
                    ?? $this->onDemandIssuanceHold->handle($locked, $observation->net_amount_minor, $releasedIssuanceHold);
                if ($fundingOrder !== null && data_get($fundingOrder->metadata, 'source') === 'public.auto-generate') {
                    $this->checkouts->markSettled($fundingOrder, $observation);
                }
            }

            $this->transition->handle($locked, new FundingIntentTransitionData(
                status: FundingIntentStatus::Settled,
                eventType: 'account_funding_settled',
                actorType: 'funding_settlement_runtime',
                actorId: $locked->provider_code,
                expectedVersion: $locked->version,
                evidenceReference: 'funding-settlement:'.$settlement->getKey(),
                providerObservationId: $observation->getKey(),
                providerTransactionId: $observation->provider_transaction_id,
                metadata: [
                    'net_amount_minor' => $observation->net_amount_minor,
                    'recovery_applied_amount_minor' => $recoveryAppliedAmountMinor,
                    'treasury_operation_reference' => $recognition->operationReference,
                    'wallet_transaction_uuid' => $allocation->destinationTransactionUuid,
                ],
            ));

            if ($fundingOrder !== null && $fundingOrder->status->value === 'funded') {
                DB::afterCommit(static function () use ($fundingOrder): void {
                    ResumeOnDemandPayCodeIssuanceJob::dispatch($fundingOrder->getKey());
                });
            }

            $flow = $locked->purpose === FundingIntentPurpose::OnDemandIssuance
                ? (data_get($fundingOrder?->metadata, 'source') === 'public.auto-generate'
                    ? 'public_auto_generate' : 'authenticated_issuance')
                : ($locked->purpose === FundingIntentPurpose::ReviewedExcess ? 'reviewed_excess' : 'top_up');
            $this->settledPayments->handle(
                'funding_settlement',
                (int) $settlement->getKey(),
                (int) $observation->getKey(),
                $flow,
                (int) $observation->gross_amount_minor,
            );

            return $settlement;
        }, attempts: 5);
    }

    private function verifiedObservation(FundingIntent $intent): ProviderFundingObservation
    {
        $observation = ProviderFundingObservation::query()
            ->whereKey($intent->matched_observation_id)
            ->lockForUpdate()
            ->first();

        $matches = $observation instanceof ProviderFundingObservation
            && $observation->provider_code === $intent->provider_code
            && $observation->provider_transaction_id === $intent->provider_transaction_id
            && $observation->provider_status === 'settled'
            && $observation->gross_amount_minor > 0
            && ($observation->gross_amount_minor === $intent->expected_amount_minor
                || app(AssignedAccountFundingPolicy::class)->creditsOwner($intent))
            && $observation->currency === $intent->currency
            && $observation->net_amount_minor > 0
            && $observation->settled_at !== null
            && data_get($observation->metadata, 'destination_verified') === true;

        if (! $matches) {
            throw FundingSettlementDenied::because('authoritative provider evidence no longer matches the intent');
        }

        return $observation;
    }

    /**
     * @return array{inventory_reference: string, settlement_resource_reference: string, resource_type: string}
     */
    private function treasuryConfiguration(string $provider): array
    {
        $configuration = config("x-change.funding.providers.{$provider}.treasury");

        if (! is_array($configuration)) {
            throw FundingSettlementDenied::because('the provider Treasury Inventory is not configured');
        }

        foreach (['inventory_reference', 'settlement_resource_reference', 'resource_type'] as $key) {
            if (! is_string($configuration[$key] ?? null) || trim($configuration[$key]) === '') {
                throw FundingSettlementDenied::because("the provider Treasury {$key} is not configured");
            }
        }

        return $configuration;
    }
}
