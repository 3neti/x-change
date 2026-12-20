<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LBHurtado\EmiCore\Contracts\AccountTransferDebitVerifier;
use LBHurtado\EmiCore\Data\Providers\AccountTransferEvidenceData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Enums\TreasuryOperatorCapability;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\Treasury\TreasuryOperatorAuthority;
use RuntimeException;

final readonly class ConfirmManualOutboundReserve
{
    public function __construct(
        private DurableReserveTransfer $transfers,
        private ReserveTransferTreasuryPosting $posting,
        private IssueReserveBackedPayCode $issuance,
        private ReserveTransferJournal $journal,
    ) {}

    public function confirm(string $reference, string $transactionId, string $operatorId): Voucher
    {
        if (! in_array($operatorId, config('x-change.reserve_transfer.manual_return_operator_ids', []), true)
            || ! ctype_digit($transactionId) || strlen($transactionId) > 32) {
            throw new RuntimeException('An authorized Treasury operator and a NetBank transaction ID are required.');
        }

        return $this->recover($reference, $transactionId, $operatorId);
    }

    public function confirmFromCockpit(ReserveTransfer $transfer, Model $operator, string $transactionId, int $amountMinor, string $destination): Voucher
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

        return $this->recover($transfer->reference, $transactionId, 'cockpit:'.$operator->getMorphClass().':'.$operator->getKey());
    }

    private function recover(string $reference, string $transactionId, string $operatorId): Voucher
    {
        $transfer = ReserveTransfer::query()->where('reference', $reference)
            ->where('provider', 'netbank')->where('transfer_kind', 'issuance')->sole();
        $this->assertRecoverable($transfer, $transactionId);

        if ($transfer->status === 'pending') {
            $transfer = $this->confirmSettlement($transfer, $transactionId, $operatorId);
        }

        $posted = $this->posting->post($transfer);
        $owner = $posted->owner;
        if (! $owner instanceof Model) {
            throw new RuntimeException('The original issuance owner is unavailable.');
        }

        return $this->issuance->issue($posted, $owner);
    }

    private function confirmSettlement(ReserveTransfer $transfer, string $transactionId, string $operatorId): ReserveTransfer
    {
        $this->transfers->assertFrozen($transfer);
        $request = AccountTransferRequestData::from($transfer->request_ciphertext);
        $providerClass = config('x-change.reserve_transfer.provider_class') ?: config('emi.account_transfer_providers.netbank');
        $provider = is_string($providerClass) && (class_exists($providerClass) || app()->bound($providerClass)) ? app($providerClass) : null;
        if (! $provider instanceof AccountTransferDebitVerifier || $provider->providerCode() !== 'netbank'
            || ! $provider->verifySettledDebit($request, $transactionId)) {
            throw new RuntimeException('The settled NetBank transfer and its source debit must match the frozen issuance.');
        }

        return DB::transaction(function () use ($transfer, $transactionId, $operatorId, $request): ReserveTransfer {
            $locked = ReserveTransfer::query()->lockForUpdate()->findOrFail($transfer->getKey());
            $this->assertRecoverable($locked, $transactionId);
            if ($locked->status !== 'pending') {
                return $locked;
            }

            $this->transfers->assertFrozen($locked);
            $this->transfers->assertHold($locked);
            app(ReserveIssuanceSnapshot::class)->assertFeeHold($locked);
            $evidence = new AccountTransferEvidenceData(
                $request->reference, $request->sourceAccountNumber, $request->destinationAccountNumber,
                $request->sourceCustomerId, $request->amountMinor, 'PHP', 'DIRECT', 0,
            );
            $locked->forceFill([
                'status' => 'provider_settled',
                'provider_settled_at' => now(),
                'bank_evidence_ciphertext' => $evidence->toArray(),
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
