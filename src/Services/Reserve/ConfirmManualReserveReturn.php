<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use Illuminate\Support\Facades\DB;
use LBHurtado\EmiCore\Contracts\AccountTransferDebitVerifier;
use LBHurtado\EmiCore\Data\Providers\AccountTransferEvidenceData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\XChange\Models\ReserveTransfer;
use RuntimeException;

final readonly class ConfirmManualReserveReturn
{
    public function __construct(
        private DurableReserveTransfer $transfers,
        private ReserveReturnTreasuryPosting $posting,
        private ReserveTransferJournal $journal,
    ) {}

    public function confirm(string $reference, string $transactionId, string $operatorId): ReserveTransfer
    {
        if (! in_array($operatorId, config('x-change.reserve_transfer.manual_return_operator_ids', []), true)
            || ! ctype_digit($transactionId) || strlen($transactionId) > 32) {
            throw new RuntimeException('An authorized Treasury operator and a NetBank transaction ID are required.');
        }

        $return = ReserveTransfer::query()->where('reference', $reference)
            ->where('provider', 'netbank')->where('transfer_kind', 'return')->where('manual_return', true)->sole();
        if ($return->status === 'returned' && $return->provider_transaction_id === $transactionId) {
            return $return;
        }
        $this->assertAwaitingConfirmation($return);
        $request = AccountTransferRequestData::from($return->request_ciphertext);
        $providerClass = config('x-change.reserve_transfer.provider_class') ?: config('emi.account_transfer_providers.netbank');
        $provider = is_string($providerClass) && (class_exists($providerClass) || app()->bound($providerClass)) ? app($providerClass) : null;
        if (! $provider instanceof AccountTransferDebitVerifier || $provider->providerCode() !== 'netbank'
            || ! $provider->verifySettledDebit($request, $transactionId)) {
            throw new RuntimeException('The settled NetBank transfer and its source debit must match the frozen return.');
        }

        return DB::transaction(function () use ($return, $transactionId, $operatorId, $request): ReserveTransfer {
            $locked = ReserveTransfer::query()->lockForUpdate()->findOrFail($return->getKey());
            if ($locked->status === 'returned' && $locked->provider_transaction_id === $transactionId) {
                return $locked;
            }
            $this->assertAwaitingConfirmation($locked);
            $this->transfers->assertFrozen($locked);
            $this->transfers->assertHold($locked);
            if (ReserveTransfer::query()->where('provider', 'netbank')->where('provider_transaction_id', $transactionId)->exists()) {
                throw new RuntimeException('The bank transaction is already claimed by a reserve transfer.');
            }
            $evidence = new AccountTransferEvidenceData(
                $request->reference, $request->sourceAccountNumber, $request->destinationAccountNumber,
                $request->sourceCustomerId, $request->amountMinor, 'PHP', 'DIRECT', 0,
            );
            $locked->forceFill([
                'status' => 'provider_settled',
                'provider_transaction_id' => $transactionId,
                'provider_settled_at' => now(),
                'bank_evidence_ciphertext' => $evidence->toArray(),
            ])->save();
            $this->journal->recordManualReturnConfirmation($locked, $operatorId);

            return $this->posting->post($locked);
        }, attempts: 3);
    }

    private function assertAwaitingConfirmation(ReserveTransfer $return): void
    {
        if ($return->status !== 'held' || $return->provider_transaction_id !== null
            || config('x-change.reserve_transfer.returns_enabled', false)) {
            throw new RuntimeException('The manual reserve return is not awaiting confirmation.');
        }
    }
}
