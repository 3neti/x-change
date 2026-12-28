<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use DomainException;
use Illuminate\Support\Facades\DB;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionReleaseData;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\Reserve\DurableReserveTransfer;
use LBHurtado\XChange\Services\Reserve\ReserveTransferJournal;
use LBHurtado\XChange\Services\VoucherLifecycleService;

final readonly class CloseHeldReturnForCutover
{
    public function __construct(
        private DurableReserveTransfer $transfers,
        private TreasuryPositionOperationContract $positions,
        private ReserveTransferJournal $journal,
        private VoucherLifecycleService $lifecycle,
    ) {}

    /** @param array{id: int, code: string, amount_minor: int, hold: string, evidence: string} $approved */
    public function run(array $approved, string $shared, string $dedicated, string $destination, string $digest): string
    {
        if (DB::transactionLevel() === 0) {
            throw new DomainException('A held return closure requires the opening cutover transaction.');
        }

        $return = ReserveTransfer::query()->lockForUpdate()->findOrFail($approved['id']);
        $origin = $return->originReserveTransfer()->firstOrFail();
        $voucher = Voucher::query()->lockForUpdate()->findOrFail($origin->voucher_id);
        $reason = $return->terminal_reason;

        if ($voucher->code === 'GQCC' || $voucher->code !== $approved['code']
            || $return->transfer_kind !== 'return' || $return->status !== 'held' || ! $return->manual_return
            || $return->provider !== 'netbank' || $return->currency !== 'PHP' || $return->fee_minor !== 0
            || $return->amount_minor !== $approved['amount_minor'] || $return->hold_operation_reference !== $approved['hold']
            || $return->source_treasury_connection !== $shared || $return->reserve_treasury_connection !== $dedicated
            || $return->submitted_at !== null || $return->provider_transaction_id !== null
            || $return->provider_settled_at !== null || $return->treasury_posted_at !== null
            || ! in_array($reason, ['expired', 'cancelled'], true)
            || data_get($voucher->metadata, 'treasury.terminal_release.terminal_reason') !== $reason) {
            throw new DomainException('The held return does not match its approved, unsubmitted cutover record.');
        }

        $this->transfers->assertFrozen($return);
        $this->transfers->assertHold($return);
        $hold = TreasuryPositionOperation::query()->with('destinationPosition')
            ->where('operation_reference', $approved['hold'])->sole();

        $reference = 'opening-held-return:'.hash('sha256', $return->reference);
        $this->positions->release(new TreasuryPositionReleaseData(
            operationReference: $reference,
            sourcePositionReference: $hold->destinationPosition->position_reference,
            destinationPositionReference: $destination,
            amountMinor: $return->amount_minor,
            currency: 'PHP',
            idempotencyKey: $reference,
            externalReference: 'reserve-transfer:'.$return->reference,
            metadata: ['opening_approval' => $digest, 'disposition_evidence' => $approved['evidence']],
        ));
        $return->forceFill(['status' => 'released'])->save();
        $this->journal->recordHoldRelease($return, 'fresh_start_cancelled_before_submission');
        if ($voucher->state?->value !== $reason || $voucher->closed_at === null) {
            $payload = ['reason' => 'Audited opening cutover return closure'];
            if ($reason === 'expired') {
                $this->lifecycle->expire($voucher->code, $payload);
            } else {
                $this->lifecycle->cancel($voucher->code, $payload);
            }
        }

        return $reference;
    }
}
