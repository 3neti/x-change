<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Tests\Support;

use Bavix\Wallet\Models\Wallet;
use Illuminate\Database\Eloquent\Model;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryAllocationOperationContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryHoldOperationContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryAllocationActivationData;
use LBHurtado\Wallet\Treasury\Data\TreasuryHoldPlacementData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionPayoutRecoveryData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionReservationData;
use LBHurtado\Wallet\Treasury\Models\TreasuryAllocation;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\XChange\Models\DisbursementReconciliation;
use LBHurtado\XChange\Models\PayCodeIssuanceFundingOrder;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Models\StoredValueHolderBinding;
use LBHurtado\XChange\Services\Reserve\DurableReserveTransfer;

final readonly class ProductionCutoverObligations
{
    public function __construct(private TreasuryPositionOperationContract $positions) {}

    public function heldReturn(Model $owner, ReserveTransfer $original, Voucher $voucher, TreasuryPosition $client, TreasuryPosition $reserve, int $amount): array
    {
        $code = $voucher->code;
        $transfers = app(DurableReserveTransfer::class);
        $origin = $transfers->prepare(new AccountTransferRequestData(
            'netbank', 'fixture-origin-'.$code, 'fixture-origin-key-'.$code,
            '113-001-00006-8', '1234', '113-001-00001-9', $amount, 'PHP', 'Fixture dedicated', 'Fixture shared', 'NETBANK',
        ), 'netbank-primary', 'netbank-reserve');
        $origin->forceFill([
            'status' => 'issued', 'voucher_id' => $voucher->id, 'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(), 'bank_account_link_id' => $original->bank_account_link_id,
        ])->save();
        $return = $transfers->prepare(new AccountTransferRequestData(
            'netbank', 'fixture-return-'.$code, 'fixture-return-key-'.$code,
            '113-001-00001-9', '1234', '113-001-00006-8', $amount, 'PHP', 'Fixture shared', 'Fixture dedicated', 'NETBANK',
        ), 'netbank-reserve', 'netbank-primary');
        $hold = 'reserve-transfer-hold:'.hash('sha256', $return->reference);
        $this->reserve($client, $reserve, $amount, $hold, 'reserve-transfer:'.$return->reference);
        $return->forceFill([
            'transfer_kind' => 'return', 'manual_return' => true, 'origin_reserve_transfer_id' => $origin->id,
            'terminal_reason' => 'expired', 'owner_type' => $owner->getMorphClass(), 'owner_id' => (string) $owner->getKey(),
            'bank_account_link_id' => $origin->bank_account_link_id, 'status' => 'held', 'hold_operation_reference' => $hold,
        ])->save();
        $metadata = $voucher->metadata;
        data_set($metadata, 'treasury.terminal_release', [
            'status' => 'released', 'terminal_reason' => 'expired', 'amount_minor' => $amount, 'currency' => 'PHP',
        ]);
        $voucher->forceFill(['metadata' => $metadata, 'expires_at' => now()->subMinute()])->saveQuietly();

        return ['id' => $return->id, 'code' => $code, 'amount_minor' => $amount, 'hold' => $hold, 'evidence' => 'fixture-held-return'];
    }

    public function storedValue(Model $owner, Voucher $voucher, TreasuryPosition $client, TreasuryPosition $reserve): array
    {
        $reference = 'fixture-stored-backing';
        $this->reserve($client, $reserve, 16500, $reference, 'pay-code:'.$voucher->id);
        app(TreasuryAllocationOperationContract::class)->activate(new TreasuryAllocationActivationData(
            'fixture-stored-activation', 'fixture-stored-allocation', $reference,
            16500, 16500, 'PHP', false, 'fixture-stored-activation', 'stored-value-voucher:'.$voucher->id,
        ));
        $binding = StoredValueHolderBinding::query()->create([
            'voucher_id' => $voucher->id, 'allocation_reference' => 'fixture-stored-allocation',
            'reservation_operation_reference' => $reference, 'activation_operation_reference' => 'fixture-stored-activation',
            'holder_type' => $owner->getMorphClass(), 'holder_id' => (string) $owner->getKey(),
            'holder_principal_reference' => $client->principal_reference, 'holder_authority_reference' => 'fixture-holder-authority',
            'currency' => 'PHP', 'activated_at' => now(),
        ]);
        $metadata = $voucher->metadata;
        data_set($metadata, 'treasury.pay_code_reservation.operation_reference', $reference);
        $voucher->forceFill(['metadata' => $metadata])->saveQuietly();
        $allocation = TreasuryAllocation::query()->where('allocation_reference', $binding->allocation_reference)->sole();

        return ['id' => $allocation->id, 'code' => $voucher->code, 'amount_minor' => 16500, 'principal' => $client->principal_reference, 'evidence' => 'fixture-stored-value'];
    }

    public function rejectedPayout(Voucher $voucher, TreasuryPosition $client, TreasuryPosition $reserve, TreasuryPosition $payable, int $amount): array
    {
        $transaction = 'fixture-rejected-'.$voucher->code;
        $payout = DisbursementReconciliation::query()->create([
            'voucher_id' => $voucher->id, 'voucher_code' => $voucher->code, 'claim_type' => 'withdraw',
            'provider' => 'netbank', 'provider_transaction_id' => $transaction, 'provider_reference' => $transaction,
            'status' => 'failed', 'internal_status' => 'recovery_opened', 'currency' => 'PHP',
        ]);
        $this->reserve($client, $reserve, $amount, 'fixture-payout-reserve-'.$voucher->code, 'pay-code:'.$voucher->id);
        $hold = 'fixture-payout-hold-'.$voucher->code;
        $this->positions->holdPayoutRecovery(new TreasuryPositionPayoutRecoveryData(
            $hold, $reserve->position_reference, $payable->position_reference, $amount, 'PHP', $hold, 'netbank:'.$transaction,
        ));
        $metadata = $voucher->metadata;
        data_set($metadata, 'treasury.pay_code_reservation.status', 'recovery_pending');
        data_set($metadata, 'treasury.pay_code_reservation.recovery_operation_reference', $hold);
        data_set($metadata, 'treasury.pay_code_reservation.rejection_reconciliation_id', $payout->id);
        $voucher->forceFill(['metadata' => $metadata])->saveQuietly();

        return [
            'id' => $payout->id, 'code' => $voucher->code, 'amount_minor' => $amount,
            'transaction' => $transaction, 'hold' => $hold, 'evidence' => 'fixture-rejection',
        ];
    }

    public function residual(Model $owner, TreasuryPosition $client, TreasuryPosition $reserve, int $amount, int $index): array
    {
        $order = PayCodeIssuanceFundingOrder::query()->create([
            'account_reference' => 'fixture-account', 'issuer_type' => $owner::class, 'issuer_id' => (string) $owner->getKey(),
            'provider' => 'netbank', 'connection_reference' => 'netbank-reserve', 'funding_basis' => 'full_amount',
            'instructions_ciphertext' => [], 'instructions_fingerprint' => str_repeat('a', 64),
            'pricing_snapshot_ciphertext' => [], 'pricing_fingerprint' => str_repeat('b', 64),
            'required_amount_minor' => 1000, 'reserved_client_funds_minor' => 0, 'on_demand_amount_minor' => 1000,
            'expected_payment_minor' => 1000 + $amount, 'reconciliation_adjustment_minor' => $amount,
            'status' => 'issued', 'currency' => 'PHP', 'version' => 1, 'expires_at' => now()->subDay(),
            'idempotency_key_hash' => hash('sha256', 'fixture-cutover-order-'.$index),
            'idempotency_fingerprint' => hash('sha256', 'fixture-cutover-order-payload-'.$index),
        ]);
        $reference = 'issuance-amount-lease-residual-place:'.$order->reference;
        $holdReference = 'issuance-amount-lease-residual:'.mb_strtolower($order->reference);
        app(TreasuryHoldOperationContract::class)->place(new TreasuryHoldPlacementData(
            $reference, $holdReference, $client->position_reference, $reserve->position_reference,
            $amount, 'PHP', $reference, 'issuance-funding-order:'.$order->reference,
        ));
        $allocation = TreasuryAllocation::query()->where('allocation_reference', $holdReference)->sole();

        return ['operation_id' => $allocation->backing_position_operation_id, 'order' => $order->reference, 'amount_minor' => $amount, 'evidence' => 'fixture-residual'];
    }

    public function seed(TreasuryPosition $position, int $amount): void
    {
        Wallet::query()->findOrFail($position->internal_ledger_id)->deposit($amount);
    }

    private function reserve(TreasuryPosition $client, TreasuryPosition $reserve, int $amount, string $reference, string $external): void
    {
        $this->seed($client, $amount);
        $this->positions->reserve(new TreasuryPositionReservationData(
            $reference, $client->position_reference, $reserve->position_reference, $amount, 'PHP', $reference, $external,
        ));
    }
}
