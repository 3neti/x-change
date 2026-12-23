<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\XChange\Exceptions\IdempotencyConflict;
use LBHurtado\XChange\Models\ReserveTransfer;

/** Atomically prepares the transfer and its principal, fee, and issuance commitments. */
final readonly class PrepareReserveBackedIssuance
{
    public function __construct(
        private DurableReserveTransfer $transfers,
        private ReserveTransferHold $holds,
        private ReserveIssuanceSnapshot $snapshots,
        private BuildReserveTransferRequest $requests,
    ) {}

    /** @param array<string, mixed> $instructions */
    public function prepareSelected(Model $owner, ?int $accountLinkId, int $amountMinor, string $currency, string $idempotencyKey, array $instructions): ReserveTransfer
    {
        $reference = $this->requests->referenceFor($owner, $idempotencyKey);
        $fingerprint = $this->submissionFingerprint($owner, $accountLinkId, $amountMinor, $currency, $instructions);

        return DB::transaction(function () use ($owner, $accountLinkId, $amountMinor, $currency, $idempotencyKey, $instructions, $reference, $fingerprint): ReserveTransfer {
            $existing = ReserveTransfer::query()->where('reference', $reference)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->owner_type !== $owner->getMorphClass() || (string) $existing->owner_id !== (string) $owner->getKey()
                    || ! is_string($existing->submission_fingerprint) || ! hash_equals($existing->submission_fingerprint, $fingerprint)) {
                    throw new \RuntimeException('The issuance key is already bound to different instructions.');
                }

                return $existing;
            }
            $built = $this->requests->build($owner, $accountLinkId, $amountMinor, $currency, $idempotencyKey);
            $transfer = $this->prepare($built['request'], $built['source_connection'], $built['reserve_connection'], $owner, $built['account_link_id'], $instructions);
            $transfer->forceFill(['submission_fingerprint' => $fingerprint])->save();

            return $transfer;
        }, attempts: 3);
    }

    public function recallDirect(Model $owner, string $key, array $instructions): ?ReserveTransfer
    {
        if (strlen($key) > 200) {
            return null;
        }
        $existing = ReserveTransfer::query()->whereMorphedTo('owner', $owner)
            ->where('reference', $this->requests->referenceFor($owner, $key))->first();
        if ($existing === null) {
            return null;
        }
        $fingerprint = $this->submissionFingerprint($owner, null, (int) round((float) data_get($instructions, 'cash.amount') * 100), (string) data_get($instructions, 'cash.currency', 'PHP'), $instructions);
        if (! is_string($existing->submission_fingerprint) || ! hash_equals($existing->submission_fingerprint, $fingerprint)) {
            throw new IdempotencyConflict('The issuance key is already bound to different instructions.');
        }

        return $existing;
    }

    private function submissionFingerprint(Model $owner, ?int $accountLinkId, int $amountMinor, string $currency, array $instructions): string
    {
        return hash('sha256', json_encode([$owner->getMorphClass(), (string) $owner->getKey(), $accountLinkId, $amountMinor, $currency, $instructions], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $instructions */
    public function prepare(AccountTransferRequestData $request, string $sourceConnection, string $reserveConnection, Model $owner, int $accountLinkId, array $instructions): ReserveTransfer
    {
        $pilotLinks = config('x-change.reserve_transfer.manual_return_account_links', []);
        if ($pilotLinks !== [] && (! in_array((string) $accountLinkId, $pilotLinks, true)
            || config('x-change.reserve_transfer.returns_enabled', false))) {
            throw new \RuntimeException('Reserve issuance is limited to the manual return pilot accounts while automatic returns are off.');
        }

        return DB::transaction(function () use ($request, $sourceConnection, $reserveConnection, $owner, $accountLinkId, $instructions, $pilotLinks): ReserveTransfer {
            $transfer = $this->transfers->prepare($request, $sourceConnection, $reserveConnection);
            if ($pilotLinks !== [] && $transfer->status === 'prepared') {
                $transfer->forceFill(['manual_return' => true])->save();
            }
            $transfer = $this->holds->hold($transfer, $owner, $accountLinkId);

            return $this->snapshots->bind($transfer, $owner, $instructions);
        }, attempts: 3);
    }
}
