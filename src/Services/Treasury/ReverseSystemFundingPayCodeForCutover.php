<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use DomainException;
use Illuminate\Support\Facades\DB;
use LBHurtado\Voucher\Enums\VoucherState;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryOpeningCutoverContract;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;
use LBHurtado\XChange\Models\DisbursementReconciliation;
use LBHurtado\XChange\Models\StoredValueHolderBinding;
use LBHurtado\XChange\Models\VoucherClaim;
use LBHurtado\XChange\Models\VoucherSliceExecution;
use LBHurtado\XChange\Services\VoucherLifecycleService;

final readonly class ReverseSystemFundingPayCodeForCutover
{
    public function __construct(
        private TreasuryOpeningCutoverContract $wallet,
        private VoucherLifecycleService $lifecycle,
    ) {}

    /** @return array{voucher_id: int, code: string, release: string} */
    public function run(array $entry, string $connection, string $approval): array
    {
        if (DB::transactionLevel() === 0) {
            throw new DomainException('System funding reversal requires the cutover transaction.');
        }

        $voucher = Voucher::query()->lockForUpdate()->findOrFail($entry['voucher_id']);
        $reservation = TreasuryPositionOperation::query()->with(['sourcePosition', 'destinationPosition'])
            ->where('operation_reference', $entry['reservation'])->lockForUpdate()->firstOrFail();
        $id = $voucher->id;
        if ($voucher->code !== $entry['code'] || $voucher->state !== VoucherState::ACTIVE || $voucher->redeemed_at !== null
            || data_get($voucher->metadata, 'treasury.terminal_release') !== null
            || data_get($voucher->metadata, 'treasury.pay_code_reservation.operation_reference') !== $entry['reservation']
            || $reservation->external_reference !== 'pay-code:'.$id || $reservation->amount_minor !== $entry['amount_minor']
            || $reservation->currency !== 'PHP'
            || $reservation->sourcePosition?->connection_reference !== $connection
            || $reservation->destinationPosition?->connection_reference !== $connection
            || VoucherClaim::query()->where('voucher_id', $id)->exists()
            || DisbursementReconciliation::query()->where('voucher_id', $id)->exists()
            || VoucherSliceExecution::query()->where('voucher_id', $id)->exists()
            || StoredValueHolderBinding::query()->where('voucher_id', $id)->exists()) {
            throw new DomainException('A reviewed system Pay Code or its frozen reserve has changed.');
        }

        $release = $this->wallet->reverseAccountFundingReservation($entry['reservation'], $approval);
        $metadata = $voucher->metadata;
        data_set($metadata, 'treasury.pay_code_reservation.status', 'released');
        data_set($metadata, 'treasury.terminal_release', [
            'schema' => 'x-change.pay-code-terminal-release.v1',
            'status' => 'released',
            'terminal_reason' => 'cancelled',
            'operation_reference' => $release->operationReference,
            'amount_minor' => $release->amountMinor,
            'currency' => $release->currency,
            'released_at' => now()->toIso8601String(),
            'opening_approval' => $approval,
        ]);
        $voucher->forceFill(['metadata' => $metadata])->saveQuietly();
        $this->lifecycle->cancel($voucher->code, ['reason' => 'Approved production Treasury cutover']);

        return ['voucher_id' => $id, 'code' => $voucher->code, 'release' => $release->operationReference];
    }
}
