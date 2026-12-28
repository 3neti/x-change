<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use DomainException;
use Illuminate\Support\Facades\DB;
use LBHurtado\Wallet\Treasury\Enums\TreasuryAllocationOperationType;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionOperationType;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose;
use LBHurtado\Wallet\Treasury\Models\TreasuryAllocation;
use LBHurtado\XChange\Enums\FundingIntentStatus;
use LBHurtado\XChange\Enums\IssuanceBatchStatus;
use LBHurtado\XChange\Enums\PayCodeIssuanceFundingOrderStatus;
use LBHurtado\XChange\Models\Checkout;
use LBHurtado\XChange\Models\IssuanceBatch;
use LBHurtado\XChange\Models\PayCodeIssuanceFundingOrder;

final class CloseDepletedBatchOrderForCutover
{
    /** @param array{id: int, batch_id: int, draw_id: int, posting_id: int, amount_minor: int, evidence: string} $approved */
    public function run(array $approved, string $connection, string $digest, string $operator): int
    {
        if (DB::transactionLevel() === 0) {
            throw new DomainException('Closing a depleted order requires the opening cutover transaction.');
        }

        $order = PayCodeIssuanceFundingOrder::query()->with('fundingIntent.settlement')->lockForUpdate()->findOrFail($approved['id']);
        $batch = IssuanceBatch::query()->where('funding_order_id', $order->id)->lockForUpdate()->sole();
        $items = $batch->items()->lockForUpdate()->get();
        $checkout = Checkout::query()->where('funding_order_id', $order->id)->lockForUpdate()->sole();
        $settlement = $order->fundingIntent?->settlement;
        $lastEvent = $order->events()->reorder('sequence', 'desc')->first();

        if ($order->status !== PayCodeIssuanceFundingOrderStatus::IssuanceAttention
            || $order->provider !== 'netbank' || $order->connection_reference !== $connection
            || $order->currency !== 'PHP' || $order->funded_at === null || $order->voucher_id !== null
            || data_get($order->metadata, 'source') !== 'public.auto-generate.batch'
            || data_get($order->metadata, 'issuance_retry.pending') === true
            || data_get($order->metadata, 'provider_reversal') !== null
            || $lastEvent?->event_type !== 'batch_issuance_failure_reclassified'
            || ! $order->events()->where('event_type', 'issuance_batch_issued')->exists()
            || $order->fundingIntent?->status !== FundingIntentStatus::Settled
            || $settlement?->account_reference !== $order->account_reference
            || $settlement?->currency !== 'PHP' || $settlement?->net_amount_minor !== $approved['amount_minor']
            || $order->required_amount_minor !== $approved['amount_minor']
            || (int) $batch->id !== $approved['batch_id'] || $batch->status !== IssuanceBatchStatus::PartiallyIssued
            || $items->isEmpty() || $items->contains(fn ($item): bool => $item->status !== 'failed' || $item->voucher_id !== null)
            || $checkout->status !== 'attention' || $checkout->refundCase()->exists()) {
            throw new DomainException('The failed batch, funding order, and checkout do not match the approved closure.');
        }

        $hold = TreasuryAllocation::query()->with(['reservePosition', 'releasePosition'])
            ->where('allocation_reference', $order->treasury_hold_reference)->lockForUpdate()->sole();
        $draw = $hold->operations()->with('positionOperation')->whereKey($approved['draw_id'])->lockForUpdate()->sole();
        $posting = $draw->positionOperation;
        $external = 'issuance-funding-order:'.$order->reference;

        if ($hold->status !== 'depleted' || $hold->balance_minor !== 0 || $hold->currency !== 'PHP'
            || $hold->initial_amount_minor !== $approved['amount_minor'] || $hold->external_reference !== $external
            || $hold->reservePosition?->connection_reference !== $connection
            || $hold->releasePosition?->connection_reference !== $connection
            || $hold->releasePosition?->purpose !== TreasuryPositionPurpose::ClientFunds
            || $draw->operation_type !== TreasuryAllocationOperationType::Draw || $draw->status !== 'committed'
            || $draw->amount_minor !== $approved['amount_minor'] || $draw->balance_after_minor !== 0
            || $draw->reversals()->exists() || $draw->currency !== 'PHP' || $draw->external_reference !== $external
            || (int) $posting?->id !== $approved['posting_id'] || $posting?->status !== 'committed'
            || $posting->operation_type !== TreasuryPositionOperationType::AllocationDraw
            || $posting->amount_minor !== $approved['amount_minor'] || $posting->currency !== 'PHP'
            || $posting->source_position_id !== $hold->reserve_position_id
            || $posting->destination_position_id !== $hold->release_position_id
            || $posting->external_reference !== $external) {
            throw new DomainException('The depleted hold has no exact, unreversed Client Funds posting for this order.');
        }

        $evidence = [
            'approval' => $digest,
            'evidence' => $approved['evidence'],
            'existing_posting_id' => $approved['posting_id'],
            'existing_credit_minor' => $approved['amount_minor'],
            'new_credit_minor' => 0,
        ];
        $metadata = $order->metadata ?? [];
        $metadata['opening_cutover'] = $evidence;
        $order->forceFill([
            'status' => PayCodeIssuanceFundingOrderStatus::Cancelled,
            'cancelled_at' => now(),
            'version' => $order->version + 1,
            'metadata' => $metadata,
        ])->saveQuietly();
        $order->events()->create([
            'sequence' => $order->version,
            'event_type' => 'opening_cutover_depleted_batch_closed',
            'from_status' => PayCodeIssuanceFundingOrderStatus::IssuanceAttention,
            'to_status' => PayCodeIssuanceFundingOrderStatus::Cancelled,
            'actor_type' => 'operator',
            'actor_id' => $operator,
            'metadata' => $evidence,
            'occurred_at' => now(),
        ]);
        $batch->forceFill(['status' => IssuanceBatchStatus::Cancelled])->save();
        $checkout->forceFill(['status' => 'cancelled'])->save();

        return (int) $order->id;
    }
}
