<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use DomainException;
use Illuminate\Support\Facades\DB;
use LBHurtado\Voucher\Enums\VoucherState;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionPayoutRecoveryData;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionOperationType;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;
use LBHurtado\XChange\Models\DisbursementReconciliation;
use LBHurtado\XChange\Services\DisbursementRejectionTrustService;

final readonly class CloseRejectedPayoutForCutover
{
    public function __construct(
        private TreasuryPositionOperationContract $positions,
        private DisbursementRejectionTrustService $rejection,
    ) {}

    /** @param array{id: int, code: string, amount_minor: int, transaction: string, hold: string, evidence: string} $approved */
    public function run(array $approved, string $connection, string $destination, string $digest): string
    {
        if (DB::transactionLevel() === 0) {
            throw new DomainException('A rejected payout closure requires the opening cutover transaction.');
        }

        $payout = DisbursementReconciliation::query()->lockForUpdate()->findOrFail($approved['id']);
        $voucher = Voucher::query()->lockForUpdate()->findOrFail($payout->voucher_id);
        $hold = TreasuryPositionOperation::query()->with('destinationPosition')
            ->where('operation_reference', $approved['hold'])->lockForUpdate()->sole();
        if ($voucher->code === 'GQCC' || $voucher->code !== $approved['code']
            || $payout->provider !== 'netbank' || $payout->claim_type !== 'withdraw'
            || $payout->internal_status !== 'recovery_opened' || ! $this->rejection->isTrusted($payout)
            || $payout->provider_transaction_id !== $approved['transaction'] || $payout->currency !== 'PHP'
            || data_get($voucher->metadata, 'treasury.pay_code_reservation.status') !== 'recovery_pending'
            || data_get($voucher->metadata, 'treasury.pay_code_reservation.recovery_operation_reference') !== $approved['hold']
            || (int) data_get($voucher->metadata, 'treasury.pay_code_reservation.rejection_reconciliation_id') !== (int) $payout->id
            || $hold->operation_type !== TreasuryPositionOperationType::PayoutRecoveryHold || $hold->status !== 'committed'
            || $hold->amount_minor !== $approved['amount_minor'] || $hold->currency !== 'PHP'
            || $hold->destinationPosition?->connection_reference !== $connection
            || $hold->external_reference !== 'netbank:'.$approved['transaction']) {
            throw new DomainException('The rejected payout and recovery hold do not match the approved cutover record.');
        }

        $reference = 'opening-rejected-payout:'.hash('sha256', $hold->operation_reference);
        $this->positions->releasePayoutRecovery(new TreasuryPositionPayoutRecoveryData(
            operationReference: $reference,
            sourcePositionReference: $hold->destinationPosition->position_reference,
            destinationPositionReference: $destination,
            amountMinor: $hold->amount_minor,
            currency: 'PHP',
            idempotencyKey: $reference,
            externalReference: 'netbank:'.$approved['transaction'],
            metadata: ['opening_approval' => $digest, 'disposition_evidence' => $approved['evidence']],
        ));
        $meta = $payout->meta ?? [];
        $meta['opening_cutover'] = ['approval' => $digest, 'operation' => $reference, 'evidence' => $approved['evidence']];
        $payout->forceFill(['internal_status' => 'recovery_closed', 'meta' => $meta, 'next_retry_at' => null])->save();
        $metadata = $voucher->metadata;
        data_set($metadata, 'treasury.pay_code_reservation.status', 'released');
        data_set($metadata, 'disbursement.requires_recovery', false);
        data_set($metadata, 'disbursement.opening_cutover', $meta['opening_cutover']);
        $voucher->forceFill([
            'metadata' => $metadata,
            'state' => VoucherState::CANCELLED,
            'closed_at' => $voucher->closed_at ?? now(),
        ])->saveQuietly();

        return $reference;
    }
}
