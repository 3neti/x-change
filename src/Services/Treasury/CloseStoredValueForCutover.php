<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use DomainException;
use Illuminate\Support\Facades\DB;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryAllocationOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryAllocationReleaseRequestData;
use LBHurtado\Wallet\Treasury\Models\TreasuryAllocation;
use LBHurtado\XChange\Models\StoredValueHolderBinding;

final readonly class CloseStoredValueForCutover
{
    public function __construct(private TreasuryAllocationOperationContract $allocations) {}

    /** @param array{id: int, code: string, amount_minor: int, principal: string, evidence: string} $approved */
    public function run(array $approved, string $connection, string $digest): string
    {
        if (DB::transactionLevel() === 0) {
            throw new DomainException('A stored-value closure requires the opening cutover transaction.');
        }

        $allocation = TreasuryAllocation::query()->with(['reservePosition', 'releasePosition'])
            ->lockForUpdate()->findOrFail($approved['id']);
        $binding = StoredValueHolderBinding::query()->where('allocation_reference', $allocation->allocation_reference)
            ->lockForUpdate()->sole();
        $voucher = Voucher::query()->lockForUpdate()->findOrFail($binding->voucher_id);
        if ($voucher->code === 'GQCC' || $voucher->code !== $approved['code']
            || $allocation->status !== 'active' || $binding->status !== 'active' || $binding->released_at !== null
            || $allocation->balance_minor !== $approved['amount_minor']
            || $binding->holder_principal_reference !== $approved['principal']
            || $allocation->currency !== 'PHP' || $binding->currency !== 'PHP'
            || $allocation->reservePosition?->provider !== 'netbank'
            || $allocation->reservePosition?->connection_reference !== $connection
            || $allocation->releasePosition?->connection_reference !== $connection
            || data_get($voucher->metadata, 'treasury.pay_code_reservation.operation_reference') !== $binding->reservation_operation_reference
            || data_get($voucher->metadata, 'treasury.terminal_release') !== null) {
            throw new DomainException('The stored-value binding and backing do not match the approved cutover record.');
        }

        $reference = 'opening-stored-value:'.hash('sha256', $allocation->allocation_reference);
        $operation = $this->allocations->release(new TreasuryAllocationReleaseRequestData(
            operationReference: $reference,
            allocationReference: $allocation->allocation_reference,
            currency: 'PHP',
            idempotencyKey: $reference,
            externalReference: 'stored-value-voucher:'.$voucher->id,
            metadata: ['opening_approval' => $digest, 'disposition_evidence' => $approved['evidence']],
        ));
        if ($operation->amountMinor !== $approved['amount_minor'] || $operation->balanceAfterMinor !== 0) {
            throw new DomainException('The stored-value release did not close the exact approved balance.');
        }

        StoredValueHolderBinding::query()->whereKey($binding->getKey())->update([
            'status' => 'released',
            'released_at' => now(),
        ]);
        $metadata = $voucher->metadata;
        data_set($metadata, 'treasury.pay_code_reservation.status', 'released');
        data_set($metadata, 'treasury.terminal_release', [
            'schema' => 'x-change.pay-code-terminal-release.v1',
            'terminal_reason' => 'opening_cutover',
            'status' => 'released',
            'operation_reference' => $reference,
            'amount_minor' => $operation->amountMinor,
            'currency' => 'PHP',
            'released_at' => now()->toIso8601String(),
            'opening_approval' => $digest,
        ]);
        $voucher->forceFill(['metadata' => $metadata, 'closed_at' => $voucher->closed_at ?? now()])->saveQuietly();

        return $reference;
    }
}
