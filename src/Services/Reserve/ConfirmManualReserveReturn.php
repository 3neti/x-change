<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use Illuminate\Support\Facades\DB;
use LBHurtado\EmiCore\Data\Providers\AccountTransferEvidenceData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\PaymentGateway\Funding\NetbankFundingApiClient;
use LBHurtado\XChange\Models\ReserveTransfer;
use RuntimeException;

final readonly class ConfirmManualReserveReturn
{
    public function __construct(
        private NetbankFundingApiClient $netbank,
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
        $details = $this->netbank->accountTransferStatus($transactionId);
        $debits = $this->netbank->accountTransactionsByReference($request->sourceAccountNumber, $request->reference);
        if (! $this->matches($details, $request, $transactionId)
            || count($debits) !== 1 || ($debits[0]['type'] ?? null) !== 'Debit'
            || ! $this->matches($debits[0], $request, $transactionId)) {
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

    /** @param array<string, mixed> $entry */
    private function matches(array $entry, AccountTransferRequestData $request, string $id): bool
    {
        $fees = $entry['fees'] ?? null;

        return ($entry['transaction_id'] ?? null) === $id
            && ($entry['reference_id'] ?? null) === $request->reference
            && ($entry['status'] ?? null) === 'Settled'
            && ($entry['settlement_rail'] ?? null) === 'DIRECT'
            && $request->currency === 'PHP'
            && data_get($entry, 'amount.cur') === 'PHP'
            && data_get($entry, 'amount.num') === (string) $request->amountMinor
            && preg_replace('/\D+/', '', (string) data_get($entry, 'source_account.account_number')) === preg_replace('/\D+/', '', $request->sourceAccountNumber)
            && preg_replace('/\D+/', '', (string) data_get($entry, 'destination_account.account_number')) === preg_replace('/\D+/', '', $request->destinationAccountNumber)
            && ($entry['customer_id'] ?? null) === $request->sourceCustomerId
            && ($fees === [] || (is_array($fees) && count($fees) === 1
                && data_get($fees, '0.amount.cur') === 'PHP'
                && in_array(data_get($fees, '0.amount.num'), ['0', (string) $request->amountMinor], true)));
    }
}
