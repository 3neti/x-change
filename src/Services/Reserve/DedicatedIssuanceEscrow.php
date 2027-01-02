<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LBHurtado\XChange\Jobs\Reserve\AdvanceReserveIssuanceJob;
use LBHurtado\XChange\Models\PayCodeIssuanceFundingOrder;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\PayCodeIssuanceService;
use RuntimeException;

final readonly class DedicatedIssuanceEscrow implements IssuanceEscrowStrategy
{
    public function __construct(private PrepareReserveBackedIssuance $prepare) {}

    public function issue(Model $issuer, array $instructions, ?string $key, ?PayCodeIssuanceFundingOrder $order = null): ReserveTransfer
    {
        if (! config('x-change.reserve_transfer.enabled', false)) {
            if ($order !== null) {
                throw new RuntimeException('Reserve-backed issuance is unavailable; the verified payment remains held.');
            }
            throw ValidationException::withMessages(['submission' => 'Issuance from the selected account is not yet available.']);
        }
        if (! is_string($key) || trim($key) === '') {
            throw ValidationException::withMessages(['submission' => 'A stable issuance key is required.']);
        }
        if ((int) data_get($instructions, 'count', 1) !== 1 || data_get($order?->metadata, 'issuance_batch_reference') !== null || data_get($instructions, 'metadata.issuance_batch_reference') !== null) {
            throw ValidationException::withMessages(['count' => 'Issue one Pay Code at a time from this account.']);
        }
        $amount = data_get($instructions, 'cash.amount');
        if (! is_numeric($amount) || (float) $amount <= 0 || abs((float) $amount * 100 - round((float) $amount * 100)) > 0.000001) {
            throw ValidationException::withMessages(['cash.amount' => 'Enter a valid amount.']);
        }
        $accountLinkId = data_get($order?->metadata, 'funding_source.account_link_id');
        if ($order !== null && (! is_int($accountLinkId) || $accountLinkId <= 0)) {
            throw new RuntimeException('The frozen funding account is invalid.');
        }

        return DB::transaction(function () use ($issuer, $instructions, $key, $order, $accountLinkId, $amount): ReserveTransfer {
            $reserve = $this->prepare->prepareSelected(
                $issuer, $accountLinkId, (int) round((float) $amount * 100),
                (string) data_get($instructions, 'cash.currency', 'PHP'), $key, $instructions,
            );
            if ($order === null && $reserve->voucher_id === null && $issuer instanceof Authenticatable
                && config('x-change.reserve_transfer.instant_cockpit_issuance_enabled', false)
                && app(ImmediateReserveSubmission::class)->allows($reserve)
                && in_array(data_get($instructions, 'voucher_type'), [null, 'redeemable'], true)) {
                $voucher = app(PayCodeIssuanceService::class)->prepareLockedReserveVoucher(
                    $issuer, $reserve->issuance_snapshot_ciphertext['instructions'], $reserve->reference,
                );
                $reserve->forceFill(['voucher_id' => $voucher->getKey()])->save();
                app(ReserveTransferJournal::class)->recordLockedCode($reserve);
            }
            if ($order !== null) {
                if ($reserve->source_treasury_connection !== $order->connection_reference
                    || $reserve->amount_minor + $reserve->fee_minor !== $order->required_amount_minor
                    || ($reserve->funding_order_id !== null && $reserve->funding_order_id !== $order->getKey())) {
                    throw new RuntimeException('The reserve does not match the frozen paid order.');
                }
                $reserve->forceFill(['funding_order_id' => $order->getKey()])->save();
                $metadata = (array) $order->metadata;
                data_set($metadata, 'reserve_transfer_reference', $reserve->reference);
                $order->forceFill(['metadata' => $metadata])->saveQuietly();
                app(ReserveTransferJournal::class)->recordFundingOrderLink($reserve, $order);
                DB::afterCommit(static fn () => AdvanceReserveIssuanceJob::dispatch($reserve->getKey()));
            } elseif (app(ImmediateReserveSubmission::class)->allows($reserve)) {
                AdvanceReserveIssuanceJob::dispatch($reserve->getKey())->afterCommit();
            }

            return $reserve;
        });
    }
}
