<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Payment;

use LBHurtado\EmiCore\Models\ProviderFundingObservation;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryInventoryOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryData;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryRecognitionData;
use LBHurtado\XChange\Contracts\VerifiedTreasuryFundingAllocationContract;
use LBHurtado\XChange\Contracts\VoucherCollectionPostingContract;
use LBHurtado\XChange\Data\Payment\ConfirmedVoucherCollectionData;
use LBHurtado\XChange\Data\Payment\VoucherCollectionPostingData;
use LBHurtado\XChange\Data\Treasury\TreasuryProviderConnectionData;
use LBHurtado\XChange\Enums\FundingRequestStatus;
use LBHurtado\XChange\Models\FundingRequest;
use LBHurtado\XChange\Services\Funding\StandingFundingRecognitionPolicy;
use LBHurtado\XChange\Services\Treasury\TreasuryInventoryRegistrationService;
use LBHurtado\XChange\Services\Treasury\TreasuryProviderConnectionCatalog;
use RuntimeException;

final readonly class ProviderFundingCollectionPosting implements VoucherCollectionPostingContract
{
    public function __construct(
        private TreasuryInventoryOperationContract $treasury,
        private TreasuryInventoryRegistrationService $inventoryRegistration,
        private VerifiedTreasuryFundingAllocationContract $allocations,
        private StandingFundingRecognitionPolicy $recognitionPolicy,
        private TreasuryProviderConnectionCatalog $connections,
    ) {}

    public function driver(): string
    {
        return 'x_change_provider_funding';
    }

    public function post(
        Voucher $voucher,
        ConfirmedVoucherCollectionData $collection,
    ): VoucherCollectionPostingData {
        $request = FundingRequest::query()
            ->with('transferAmountReservation')
            ->where('voucher_id', $voucher->getKey())
            ->lockForUpdate()
            ->sole();

        if ($request->status !== FundingRequestStatus::PayCodeIssued) {
            throw new RuntimeException(
                'Provider-funded Account Funding is not ready for collection.',
            );
        }

        $observationId = data_get(
            $collection->metadata,
            'provider_funding_observation_id',
        );
        $observation = ProviderFundingObservation::query()
            ->whereKey($observationId)
            ->lockForUpdate()
            ->first();

        if (! $observation instanceof ProviderFundingObservation) {
            throw new RuntimeException(
                'Authoritative provider funding evidence is unavailable.',
            );
        }

        $provider = mb_strtolower(trim((string) $collection->provider));
        $currency = mb_strtoupper(trim($collection->currency));
        $expectedAmountMinor = $request->transferAmountReservation
            ?->expected_amount_minor ?? $request->requested_value_minor;
        $matches = $provider !== ''
            && $provider === $observation->provider_code
            && hash_equals(
                (string) $observation->provider_transaction_id,
                (string) $collection->providerTransactionId,
            )
            && $this->recognitionPolicy->accepts($observation)
            && $observation->net_amount_minor === $collection->amountMinor
            && $observation->net_amount_minor === $expectedAmountMinor
            && $observation->currency === $currency
            && $request->currency === $currency
            && data_get($observation->metadata, 'destination_verified') === true
            && data_get($observation->metadata, 'connection_reference')
                === $request->connection_reference;

        if (! $matches) {
            throw new RuntimeException(
                'Provider evidence does not exactly match this Account Funding request.',
            );
        }

        $connection = $this->connection(
            provider: $provider,
            currency: $currency,
            reference: $request->connection_reference,
        );
        $evidenceScope = hash('sha256', implode('|', [
            $provider,
            $observation->provider_transaction_id,
        ]));
        $operationReference = 'funding-recognition:'.$evidenceScope;

        $this->inventoryRegistration->ensure(new TreasuryInventoryData(
            inventoryReference: $connection->inventoryReference,
            resourceType: $connection->settlementResourceType,
            currency: $currency,
            capacityMinor: 0,
            status: 'requested',
            idempotencyKey: 'register:'.$connection->inventoryReference,
            externalReference: $connection->settlementResourceReference,
            metadata: ['provider' => $provider],
        ));

        $recognition = $this->treasury->recognize(
            new TreasuryInventoryRecognitionData(
                operationReference: $operationReference,
                inventoryReference: $connection->inventoryReference,
                settlementResourceReference: $connection->settlementResourceReference,
                amountMinor: $collection->amountMinor,
                currency: $currency,
                status: 'requested',
                idempotencyKey: 'funding-recognition-key:'.$evidenceScope,
                effectiveAt: $observation->occurredAtInstant()?->toRfc3339String(),
                externalReference: $provider.':'.$observation->provider_transaction_id,
                metadata: [
                    'provider_transaction_id' => $observation->provider_transaction_id,
                    'funding_request_reference' => $request->reference,
                    'requested_amount_minor' => $request->requested_value_minor,
                    'matching_adjustment_minor' => $request
                        ->transferAmountReservation?->matching_adjustment_minor,
                    'recognized_amount_minor' => $collection->amountMinor,
                    'verification_source' => $observation->verification_source,
                ],
            ),
        );
        $allocation = $this->allocations->allocate(
            accountReference: $request->account_reference,
            provider: $provider,
            amountMinor: $collection->amountMinor,
            currency: $currency,
            evidenceReference: $provider.':'.$observation->provider_transaction_id,
            metadata: [
                'source' => 'verified_provider_funding_request',
                'provider' => $provider,
                'provider_transaction_id' => $observation->provider_transaction_id,
                'funding_request_reference' => $request->reference,
                'requested_amount_minor' => $request->requested_value_minor,
                'matching_adjustment_minor' => $request
                    ->transferAmountReservation?->matching_adjustment_minor,
                'credited_amount_minor' => $collection->amountMinor,
                'funding_treasury_connection_reference' => $connection->reference,
            ],
        );

        return new VoucherCollectionPostingData(
            treasuryOperationReference: $recognition->operationReference,
            walletTransactionId: $allocation->destinationTransactionId,
            metadata: [
                'funding_request_reference' => $request->reference,
                'provider_calls' => true,
                'provider_inventory_changed' => true,
                'treasury_position_allocation_reference' => $allocation->allocationOperationReference,
                'treasury_position_transfer_uuid' => $allocation->transferUuid,
            ],
        );
    }

    private function connection(
        string $provider,
        string $currency,
        string $reference,
    ): TreasuryProviderConnectionData
    {
        $connections = $this->connections->active([trim($reference)]);

        if (count($connections) !== 1
            || $connections[0]->provider !== $provider
            || $connections[0]->currency !== $currency) {
            throw new RuntimeException(
                'The frozen funding Treasury connection is unavailable.',
            );
        }

        return $connections[0];
    }
}
