<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LBHurtado\EmiCore\Contracts\AccountTransferProvider;
use LBHurtado\XChange\Models\ReserveTransfer;
use RuntimeException;

/** Advances only states for which the bank and treasury evidence are already durable. */
final readonly class AdvanceReserveBackedIssuance
{
    public function __construct(
        private DurableReserveTransfer $transfers,
        private ReserveTransferTreasuryPosting $posting,
        private IssueReserveBackedPayCode $issuance,
        private ReserveTransferRelease $release,
        private CheckReserveEscrow $escrow,
    ) {}

    public function recoverInterrupted(ReserveTransfer $transfer, Model $owner): ReserveTransfer
    {
        $current = $transfer->fresh();
        if ($current->owner_type !== $owner->getMorphClass() || (string) $current->owner_id !== (string) $owner->getKey()) {
            throw new RuntimeException('The reserve transfer is unavailable for this account.');
        }

        return $this->transfers->markInterruptedUncertain($current);
    }

    public function advance(ReserveTransfer $transfer, Model $owner, AccountTransferProvider $provider, ?int $queueDelayMs = null): ReserveTransfer
    {
        $current = $transfer->fresh();
        if ($current->owner_type !== $owner->getMorphClass() || (string) $current->owner_id !== (string) $owner->getKey()
            || $current->provider !== $provider->providerCode()) {
            throw new RuntimeException('The reserve transfer is unavailable for this account.');
        }
        if ($current->status === AllocateSandboxEscrow::RETRY_READY) {
            return $this->transfers->retryUncertain($current, $provider);
        }
        if (in_array($current->status, ['held', AllocateSandboxEscrow::SUBMISSION_READY], true)) {
            return $this->transfers->submit($current, $provider);
        }

        return $this->advanceSubmitted($current, $owner, $provider, queueDelayMs: $queueDelayMs);
    }

    public function checkSubmitted(ReserveTransfer $transfer, Model $owner): ReserveTransfer
    {
        abort_unless(config('x-change.reserve_transfer.enabled', false), 404);
        abort_unless(filled($transfer->provider_transaction_id)
            && in_array($transfer->status, ['pending', 'provider_settled', 'treasury_posted', 'issued'], true), 409);

        if ($transfer->status !== 'issued') {
            $providerClass = $transfer->sandbox_allocation !== null
                ? 'emi.account-transfer.two-ledger.netbank'
                : (config('x-change.reserve_transfer.provider_class') ?: config('emi.account_transfer_providers.'.$transfer->provider));
            $provider = is_string($providerClass) && (class_exists($providerClass) || app()->bound($providerClass)) ? app($providerClass) : null;
            abort_unless($provider instanceof AccountTransferProvider && $provider->providerCode() === $transfer->provider, 503);
            $transfer = $this->advanceSubmitted($transfer, $owner, $provider, operator: true);
        }

        return $transfer;
    }

    public function advanceSubmitted(ReserveTransfer $transfer, Model $owner, AccountTransferProvider $provider, bool $operator = false, ?int $queueDelayMs = null): ReserveTransfer
    {
        $current = $transfer->fresh();
        if ($current->transfer_kind !== 'issuance' || $current->owner_type !== $owner->getMorphClass()
            || (string) $current->owner_id !== (string) $owner->getKey() || $current->provider !== $provider->providerCode()) {
            throw new RuntimeException('The reserve transfer is unavailable for this account.');
        }
        if ($current->status === 'pending') {
            $current = $this->escrow->check($current, $provider, $operator, $queueDelayMs);
        }
        if ($current->status === 'rejected') {
            if ($current->funding_order_id !== null) {
                return DB::transaction(function () use ($current): ReserveTransfer {
                    $locked = ReserveTransfer::query()->lockForUpdate()->findOrFail($current->getKey());
                    app(ReserveFundingOrderLink::class)->markRejected($locked);

                    return $locked;
                });
            }

            return $this->release->release($current);
        }
        if ($current->status === 'provider_settled') {
            $current = $this->posting->post($current);
        }
        if ($current->status === 'treasury_posted') {
            $this->issuance->issue($current, $owner);

            return $current->refresh();
        }

        return $current;
    }
}
