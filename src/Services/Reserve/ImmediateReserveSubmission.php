<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\XChange\Models\ReserveTransfer;

final class ImmediateReserveSubmission
{
    public const FAST_ESCROW_RETRY_WINDOW_SECONDS = 180;

    public function allows(ReserveTransfer $transfer): bool
    {
        return $transfer->status === 'held' && $this->matchesPilot($transfer);
    }

    public function allowsFastEscrowRetry(ReserveTransfer $transfer): bool
    {
        return $transfer->status === 'pending'
            && $transfer->submitted_at !== null
            && now()->lt($transfer->submitted_at->copy()->addSeconds(self::FAST_ESCROW_RETRY_WINDOW_SECONDS))
            && $this->matchesPilot($transfer);
    }

    public function allowsSettledDebit(ReserveTransfer $transfer): bool
    {
        return $transfer->voucher_id === null && $this->allowsLiquidityAdvance($transfer);
    }

    public function allowsLiquidityAdvance(ReserveTransfer $transfer): bool
    {
        return $transfer->status === 'pending'
            && $transfer->sandbox_allocation === null
            && $transfer->collect_confirmation === null
            && $this->matchesPilot($transfer);
    }

    public function allowsPairedLedgerVerification(ReserveTransfer $transfer): bool
    {
        return config('x-change.reserve_transfer.paired_ledger_verification_enabled', false)
            && $transfer->status === 'pending'
            && $transfer->sandbox_allocation === null
            && $this->matchesPilot($transfer);
    }

    private function matchesPilot(ReserveTransfer $transfer): bool
    {
        $pilot = config('x-change.reserve_transfer.immediate_submission', []);
        $accountLink = (string) $transfer->bank_account_link_id;
        $ownerModel = config('auth.providers.users.model');
        if (! ($pilot['enabled'] ?? false)
            || config('x-change.reserve_transfer.live_submission_enabled', false)
            || config('x-change.reserve_transfer.returns_enabled', false)
            || $transfer->transfer_kind !== 'issuance'
            || $transfer->provider !== 'netbank'
            || $transfer->currency !== 'PHP'
            || ! $transfer->manual_return
            || $transfer->funding_order_id !== null
            || ! in_array($accountLink, config('x-change.reserve_transfer.manual_return_account_links', []), true)
            || $accountLink !== ($pilot['account_link_id'] ?? null)
            || (string) $transfer->owner_id !== ($pilot['owner_id'] ?? null)
            || ! is_string($ownerModel)
            || ! ($transfer->owner instanceof $ownerModel)) {
            return false;
        }

        $request = AccountTransferRequestData::from($transfer->request_ciphertext);
        $source = preg_replace('/\D+/', '', $pilot['source_account'] ?? '');
        $destination = preg_replace('/\D+/', '', $pilot['destination_account'] ?? '');

        return $source !== '' && $destination !== ''
            && $source === preg_replace('/\D+/', '', $request->sourceAccountNumber)
            && $destination === preg_replace('/\D+/', '', $request->destinationAccountNumber);
    }
}
