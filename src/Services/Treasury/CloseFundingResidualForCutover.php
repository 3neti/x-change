<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use DomainException;
use Illuminate\Support\Facades\DB;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryHoldOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryHoldReleaseData;
use LBHurtado\Wallet\Treasury\Models\TreasuryAllocation;
use LBHurtado\XChange\Enums\PayCodeIssuanceFundingOrderStatus;
use LBHurtado\XChange\Models\PayCodeIssuanceFundingOrder;

final readonly class CloseFundingResidualForCutover
{
    public function __construct(private TreasuryHoldOperationContract $holds) {}

    /** @param array{operation_id: int, order: string, amount_minor: int, evidence: string} $approved */
    public function run(array $approved, string $connection, string $digest): string
    {
        if (DB::transactionLevel() === 0) {
            throw new DomainException('A funding residual closure requires the opening cutover transaction.');
        }

        $order = PayCodeIssuanceFundingOrder::query()->where('reference', $approved['order'])->lockForUpdate()->sole();
        $holdReference = 'issuance-amount-lease-residual:'.mb_strtolower($order->reference);
        $externalReference = 'issuance-funding-order:'.$order->reference;
        $hold = TreasuryAllocation::query()->with(['backingPositionOperation', 'reservePosition', 'releasePosition'])
            ->where('allocation_reference', $holdReference)->lockForUpdate()->sole();
        $operation = $hold->backingPositionOperation;
        if (! in_array($order->status, [
            PayCodeIssuanceFundingOrderStatus::Issued,
            PayCodeIssuanceFundingOrderStatus::Cancelled,
            PayCodeIssuanceFundingOrderStatus::Expired,
        ], true)
            || $order->connection_reference !== $connection || $order->currency !== 'PHP'
            || $order->reconciliation_adjustment_minor !== $approved['amount_minor']
            || $hold->status !== 'active' || $hold->balance_minor !== $approved['amount_minor']
            || $hold->external_reference !== $externalReference || $hold->currency !== 'PHP'
            || $hold->reservePosition?->provider !== 'netbank'
            || $hold->reservePosition?->connection_reference !== $connection
            || $hold->releasePosition?->connection_reference !== $connection
            || (int) $operation?->id !== $approved['operation_id'] || $operation?->status !== 'committed'
            || $operation->external_reference !== $externalReference
            || $operation->operation_reference !== 'issuance-amount-lease-residual-place:'.$order->reference.':reservation'
            || data_get($operation->metadata, 'treasury_hold_reference') !== $holdReference) {
            throw new DomainException('The funding residual does not match the approved terminal order and backing hold.');
        }

        $reference = 'opening-funding-residual:'.hash('sha256', $holdReference);
        $released = $this->holds->release(new TreasuryHoldReleaseData(
            operationReference: $reference,
            holdReference: $holdReference,
            currency: 'PHP',
            idempotencyKey: $reference,
            externalReference: $externalReference,
            metadata: ['opening_approval' => $digest, 'disposition_evidence' => $approved['evidence']],
        ));
        if ($released->amountMinor !== $approved['amount_minor'] || $released->balanceAfterMinor !== 0) {
            throw new DomainException('The funding-residual release did not close the exact approved balance.');
        }

        return $reference;
    }
}
