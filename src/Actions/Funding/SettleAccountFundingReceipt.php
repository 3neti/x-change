<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\Funding;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LBHurtado\EmiCore\Enums\FundingAddressPurpose;
use LBHurtado\EmiCore\Models\ProviderFundingObservation;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryInventoryOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryData;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryRecognitionData;
use LBHurtado\XChange\Actions\Payment\RecordSettledPayment;
use LBHurtado\XChange\Contracts\AuditLoggerContract;
use LBHurtado\XChange\Contracts\FundingAccountCreditContract;
use LBHurtado\XChange\Contracts\VerifiedTreasuryFundingAllocationContract;
use LBHurtado\XChange\Enums\AccountFundingReceiptStatus;
use LBHurtado\XChange\Enums\FundingAddressStatus;
use LBHurtado\XChange\Events\FundingProjectionChanged;
use LBHurtado\XChange\Exceptions\FundingSettlementDenied;
use LBHurtado\XChange\Models\AccountFundingReceipt;
use LBHurtado\XChange\Models\CampaignPaymentRecognition;
use LBHurtado\XChange\Models\StandingFundingAddress;
use LBHurtado\XChange\Models\StandingFundingAddressBindingRevision;
use LBHurtado\XChange\Services\Banking\AssignedFundingTreasuryConnection;
use LBHurtado\XChange\Services\Funding\StandingFundingLedgerWatermark;
use LBHurtado\XChange\Services\Funding\StandingFundingRecognitionPolicy;
use LBHurtado\XChange\Services\Treasury\TreasuryInventoryRegistrationService;
use Throwable;

final class SettleAccountFundingReceipt
{
    public function __construct(
        private readonly TreasuryInventoryOperationContract $treasury,
        private readonly TreasuryInventoryRegistrationService $inventoryRegistration,
        private readonly VerifiedTreasuryFundingAllocationContract $allocations,
        private readonly AuditLoggerContract $audit,
        private readonly StandingFundingRecognitionPolicy $recognitionPolicy,
        private readonly RecordSettledPayment $settledPayments,
        private readonly StandingFundingLedgerWatermark $watermark,
    ) {}

    public function handle(AccountFundingReceipt $receipt, ?CampaignPaymentRecognition $campaignPayment = null): AccountFundingReceipt
    {
        [$settled, $newlySettled] = DB::transaction(function () use ($receipt, $campaignPayment): array {
            $addressId = (int) $receipt->standing_funding_address_id;
            $address = StandingFundingAddress::query()->lockForUpdate()->findOrFail($addressId);
            $locked = AccountFundingReceipt::query()->lockForUpdate()->findOrFail($receipt->getKey());

            if ($locked->status === AccountFundingReceiptStatus::Settled) {
                return [$locked, false];
            }

            if ($locked->status !== AccountFundingReceiptStatus::Ready) {
                throw FundingSettlementDenied::because('the Account Funding Receipt is not ready');
            }

            $observation = ProviderFundingObservation::query()
                ->whereKey($locked->provider_funding_observation_id)
                ->lockForUpdate()
                ->first();

            $this->assertSettlementEvidence($address, $locked, $observation, $campaignPayment);
            $destination = $locked->standing_funding_address_binding_revision_id === null
                ? $address->destination_snapshot_ciphertext
                : StandingFundingAddressBindingRevision::query()
                    ->whereKey($locked->standing_funding_address_binding_revision_id)
                    ->where('standing_funding_address_id', $address->getKey())
                    ->first()?->destination_snapshot_ciphertext;
            $dedicatedConnection = null;
            if ($locked->provider_code === 'netbank' && data_get($destination, 'mode') === 'shared') {
                $snapshotNumber = preg_replace('/\D+/', '', (string) data_get($destination, 'bankAccountNumber', ''));
                $sharedNumber = preg_replace('/\D+/', '', (string) config('payment-gateway.netbank.funding.corporate_account_number'));
                if ($snapshotNumber === '' || $sharedNumber === '' || ! hash_equals($sharedNumber, $snapshotNumber)) {
                    throw FundingSettlementDenied::because('the shared funding address does not match the current shared bank account');
                }
            }
            if ($locked->provider_code === 'netbank' && data_get($destination, 'mode') === 'dedicated') {
                $holder = data_get(app(FundingAccountCreditContract::class)->resolve($locked->account_reference), 'holder');
                if (! $holder instanceof Model || ! is_array($destination)) {
                    throw FundingSettlementDenied::because('the dedicated funding account owner is unavailable');
                }
                $dedicatedConnection = app(AssignedFundingTreasuryConnection::class)->resolve(
                    $holder, $locked->provider_code, $locked->currency, $destination,
                );
            }
            $fundingDestinationMetadata = is_array($destination)
                ? ['funding_destination_snapshot' => $destination]
                : [];
            if ($campaignPayment !== null) {
                $fundingDestinationMetadata['campaign_payment_reference'] = $campaignPayment->reference;
            }
            $this->assertDailyLimit($address, $locked);
            $treasury = $dedicatedConnection === null ? $this->treasuryConfiguration($locked->provider_code) : [
                'inventory_reference' => $dedicatedConnection->inventoryReference,
                'settlement_resource_reference' => $dedicatedConnection->settlementResourceReference,
                'resource_type' => $dedicatedConnection->settlementResourceType,
            ];
            $evidenceScope = hash('sha256', implode('|', [
                $locked->provider_code,
                $observation->provider_transaction_id,
            ]));
            $operationReference = 'funding-recognition:'.$evidenceScope;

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
                amountMinor: $locked->net_amount_minor,
                currency: $locked->currency,
                status: 'requested',
                idempotencyKey: 'funding-recognition-key:'.$evidenceScope,
                effectiveAt: $observation->occurredAtInstant()?->toRfc3339String(),
                externalReference: $locked->provider_code.':'.$observation->provider_transaction_id,
                metadata: [
                    'provider_transaction_id' => $observation->provider_transaction_id,
                    ...$fundingDestinationMetadata,
                    'gross_amount_minor' => $locked->gross_amount_minor,
                    'fee_amount_minor' => $locked->fee_amount_minor,
                ],
            ));

            $allocation = $this->allocations->allocate(
                accountReference: $locked->account_reference,
                provider: $locked->provider_code,
                amountMinor: $locked->net_amount_minor,
                currency: $locked->currency,
                evidenceReference: $locked->provider_code.':'.$observation->provider_transaction_id,
                metadata: [
                    'source' => 'verified_provider_funding',
                    'provider' => $locked->provider_code,
                    'provider_transaction_id' => $observation->provider_transaction_id,
                    ...$fundingDestinationMetadata,
                ],
            );

            $locked->status = AccountFundingReceiptStatus::Settled;
            $locked->treasury_inventory_reference = $treasury['inventory_reference'];
            $locked->treasury_operation_reference = $recognition->operationReference;
            $locked->wallet_transaction_id = $allocation->destinationTransactionId;
            $locked->wallet_transaction_uuid = $allocation->destinationTransactionUuid;
            $locked->settled_at = now();
            $locked->metadata = array_merge($locked->metadata ?? [], [
                'provider_status_at_recognition' => $observation->provider_status,
                'provisional_recognition' => $this->recognitionPolicy->isProvisional($observation),
                'treasury_source_position_reference' => $allocation->sourcePositionReference,
                'treasury_destination_position_reference' => $allocation->destinationPositionReference,
                'treasury_position_recognition_reference' => $allocation->recognitionOperationReference,
                'treasury_position_allocation_reference' => $allocation->allocationOperationReference,
                'treasury_position_transfer_uuid' => $allocation->transferUuid,
            ]);
            $locked->saveQuietly();

            if ($campaignPayment === null) {
                $this->settledPayments->handle(
                    'account_funding_receipt',
                    (int) $locked->getKey(),
                    (int) $observation->getKey(),
                    'top_up',
                    (int) $observation->gross_amount_minor,
                );
            }

            return [$locked->refresh(), true];
        }, attempts: 5);

        $this->audit->log('funding.standing_address.account_credited', [
            'account_funding_receipt_reference' => $settled->reference,
            'standing_funding_address_id' => $settled->standing_funding_address_id,
            'provider' => $settled->provider_code,
            'campaign_payment_reference' => $campaignPayment?->reference,
            'net_amount_minor' => $settled->net_amount_minor,
            'currency' => $settled->currency,
            'provider_status_at_recognition' => data_get(
                $settled->metadata,
                'provider_status_at_recognition',
            ),
            'provisional_recognition' => data_get(
                $settled->metadata,
                'provisional_recognition',
                false,
            ),
        ]);

        if ($newlySettled
            && (bool) config('x-change.funding.broadcast_enabled', false)) {
            $address = StandingFundingAddress::query()->findOrFail(
                $settled->standing_funding_address_id,
            );
            $ownerType = $address->owner_type;
            $ownerId = (string) $address->owner_id;
            $receiptReference = $settled->reference;
            $occurredAt = $settled->settled_at?->toRfc3339String()
                ?? now()->toRfc3339String();

            DB::afterCommit(function () use (
                $ownerType,
                $ownerId,
                $receiptReference,
                $occurredAt,
            ): void {
                try {
                    FundingProjectionChanged::dispatch(
                        ownerType: $ownerType,
                        ownerId: $ownerId,
                        receiptReference: $receiptReference,
                        occurredAt: $occurredAt,
                    );
                } catch (Throwable $exception) {
                    $this->audit->log('funding.projection.broadcast_failed', [
                        'account_funding_receipt_reference' => $receiptReference,
                        'failure_type' => $exception::class,
                    ]);
                }
            });
        }

        return $settled;
    }

    private function assertSettlementEvidence(
        StandingFundingAddress $address,
        AccountFundingReceipt $receipt,
        ?ProviderFundingObservation $observation,
        ?CampaignPaymentRecognition $campaignPayment,
    ): void {
        $matchesSource = $campaignPayment === null
            ? $address->status === FundingAddressStatus::Active
                && $address->purpose === FundingAddressPurpose::AccountFunding
                && $this->receiptBindingMatches($address, $receipt)
                && $observation instanceof ProviderFundingObservation
                && $this->occurrenceMatchesActivationBoundary($address, $receipt, $observation)
            : $address->purpose === FundingAddressPurpose::Payment
                && $campaignPayment->binding?->standing_funding_address_id === $address->getKey()
                && $campaignPayment->canonical_provider_funding_observation_id === $observation?->getKey()
                && $campaignPayment->provider_status === 'settled'
                && $observation?->provider_status === 'settled'
                && $campaignPayment->provider_transaction_key === $receipt->provider_transaction_key
                && $campaignPayment->reference === data_get($receipt->metadata, 'campaign_payment_reference');

        $matches = $matchesSource
            && $receipt->purpose === FundingAddressPurpose::AccountFunding
            && $receipt->standing_funding_address_id === $address->getKey()
            && $receipt->provider_code === $address->provider_code
            && $observation instanceof ProviderFundingObservation
            && $observation->provider_code === $address->provider_code
            && $this->recognitionPolicy->accepts($observation)
            && $observation->currency === $address->currency
            && $observation->gross_amount_minor === $receipt->gross_amount_minor
            && $observation->fee_amount_minor === $receipt->fee_amount_minor
            && $observation->net_amount_minor === $receipt->net_amount_minor
            && $observation->net_amount_minor > 0
            && $observation->funding_address === 'sha256:'.$address->funding_address_hash
            && data_get($observation->metadata, 'destination_verified') === true;

        if (! $matches) {
            throw FundingSettlementDenied::because(
                'authoritative provider evidence does not match the Standing Funding Address',
            );
        }
    }

    private function occurrenceMatchesActivationBoundary(
        StandingFundingAddress $address,
        AccountFundingReceipt $receipt,
        ProviderFundingObservation $observation,
    ): bool {
        $occurredAt = $observation->occurredAtInstant();

        if ($occurredAt === null || $address->activated_at === null) {
            return false;
        }
        if ($occurredAt->greaterThanOrEqualTo($address->activated_at)) {
            return true;
        }

        return data_get($receipt->metadata, 'ledger_watermark_timestamp_anomaly_accepted') === true
            && $this->watermark->permitsTimestampAnomaly($address, $observation);
    }

    private function receiptBindingMatches(
        StandingFundingAddress $address,
        AccountFundingReceipt $receipt,
    ): bool {
        if ($receipt->standing_funding_address_binding_revision_id === null) {
            return $receipt->account_reference === $address->account_reference;
        }

        $revision = StandingFundingAddressBindingRevision::query()
            ->whereKey($receipt->standing_funding_address_binding_revision_id)
            ->where('standing_funding_address_id', $address->getKey())
            ->first();

        return $revision instanceof StandingFundingAddressBindingRevision
            && hash_equals(
                $revision->account_reference_hash,
                hash('sha256', $receipt->account_reference),
            );
    }

    private function assertDailyLimit(
        StandingFundingAddress $address,
        AccountFundingReceipt $receipt,
    ): void {
        if ($address->daily_limit_minor === null) {
            return;
        }

        $recognizedToday = AccountFundingReceipt::query()
            ->where('standing_funding_address_id', $address->getKey())
            ->where('status', AccountFundingReceiptStatus::Settled)
            ->where('settled_at', '>=', now()->startOfDay())
            ->whereKeyNot($receipt->getKey())
            ->sum('gross_amount_minor');

        if ($recognizedToday + $receipt->gross_amount_minor > $address->daily_limit_minor) {
            throw FundingSettlementDenied::because('the Standing Funding Address daily limit would be exceeded');
        }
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
