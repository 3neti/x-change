<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\XChange\Models\ReserveTransfer;
use RuntimeException;

final readonly class AllocateSandboxEscrow
{
    private const PRINCIPAL_MINOR = 2500;

    private const STATUS = 'sandbox_allocated';

    public function __construct(
        private PrepareReserveBackedIssuance $prepare,
        private ImmediateReserveSubmission $pilot,
        private DurableReserveTransfer $transfers,
        private ReserveIssuanceSnapshot $snapshot,
        private ReserveTransferRelease $release,
    ) {}

    /** @param array<string, mixed> $instructions */
    public function hold(
        Model $owner,
        int $accountLinkId,
        string $sandbox,
        string $capability,
        int $acceptedFeeMinor,
        array $instructions,
    ): ReserveTransfer {
        $this->assertSwitchesOff();
        if (! config('x-change.reserve_transfer.enabled', false)) {
            throw new RuntimeException('Reserve-backed issuance is disabled.');
        }
        $capabilityHash = $this->capabilityHash($sandbox, $capability);

        return DB::transaction(function () use ($owner, $accountLinkId, $sandbox, $capabilityHash, $acceptedFeeMinor, $instructions): ReserveTransfer {
            $reserve = $this->prepare->prepareSelected(
                $owner, $accountLinkId, self::PRINCIPAL_MINOR, 'PHP',
                'sandbox-escrow:'.$capabilityHash, $instructions,
            );
            if ($reserve->fee_minor !== $acceptedFeeMinor) {
                throw new RuntimeException('The accepted sandbox issuance fee has changed.');
            }

            if ($reserve->sandbox_allocation !== null) {
                return $reserve;
            }

            $request = AccountTransferRequestData::from($reserve->request_ciphertext);
            if (! $this->pilot->allows($reserve)
                || preg_replace('/\D+/', '', $request->sourceAccountNumber) !== '113001000068'
                || preg_replace('/\D+/', '', $request->destinationAccountNumber) !== '113001000019') {
                throw new RuntimeException('The 0068 to 0019 sandbox allocation route is unavailable.');
            }

            $reserve->forceFill([
                'status' => self::STATUS,
                'sandbox_allocation' => [
                    'sandbox' => $sandbox,
                    'capability_hash' => $capabilityHash,
                    'request_fingerprint' => $reserve->request_fingerprint,
                    'issuance_fingerprint' => $reserve->issuance_snapshot_fingerprint,
                    'expires_at' => now()->addMinutes(10)->timestamp,
                    'claimed_at' => null,
                ],
            ])->save();

            return $reserve;
        }, attempts: 3);
    }

    /** @return array{reference: string, amount_minor: int, fee_minor: int, currency: string, claimed_at: int} */
    public function claim(string $reference, string $sandbox, string $capability): array
    {
        $this->assertSwitchesOff();
        $capabilityHash = $this->capabilityHash($sandbox, $capability);

        return DB::transaction(function () use ($reference, $sandbox, $capabilityHash): array {
            $reserve = ReserveTransfer::query()->where('reference', $reference)->lockForUpdate()->sole();
            $allocation = $reserve->sandbox_allocation;
            if ($reserve->status !== self::STATUS || $allocation === null
                || $allocation['sandbox'] !== $sandbox
                || ! hash_equals($allocation['capability_hash'], $capabilityHash)
                || ($allocation['claimed_at'] === null && $allocation['expires_at'] <= now()->timestamp)
                || ! hash_equals($allocation['request_fingerprint'], $reserve->request_fingerprint)
                || ! hash_equals($allocation['issuance_fingerprint'], $reserve->issuance_snapshot_fingerprint)) {
                throw new RuntimeException('The sandbox allocation is unavailable.');
            }

            $this->transfers->assertFrozen($reserve);
            $this->transfers->assertHold($reserve);
            $this->snapshot->assertFeeHold($reserve);
            if ($allocation['claimed_at'] === null) {
                $allocation['claimed_at'] = now()->timestamp;
                $reserve->forceFill(['sandbox_allocation' => $allocation])->save();
            }

            return [
                'reference' => $reserve->reference,
                'amount_minor' => $reserve->amount_minor,
                'fee_minor' => $reserve->fee_minor,
                'currency' => $reserve->currency,
                'claimed_at' => $allocation['claimed_at'],
            ];
        }, attempts: 3);
    }

    public function releaseExpiredUnclaimed(string $reference): ReserveTransfer
    {
        return DB::transaction(function () use ($reference): ReserveTransfer {
            $reserve = ReserveTransfer::query()->where('reference', $reference)->lockForUpdate()->sole();
            $allocation = $reserve->sandbox_allocation;
            if ($reserve->status === 'released' && $allocation !== null) {
                return $reserve;
            }

            if ($reserve->status !== self::STATUS || $allocation === null
                || $allocation['claimed_at'] !== null || $allocation['expires_at'] > now()->timestamp
                || $reserve->submitted_at !== null) {
                throw new RuntimeException('Only an expired and unclaimed sandbox hold may be released.');
            }

            $reserve->forceFill(['status' => 'held'])->save();

            return $this->release->release($reserve);
        }, attempts: 3);
    }

    private function capabilityHash(string $sandbox, string $capability): string
    {
        if (! preg_match('/\A[a-z0-9-]{1,80}\z/', $sandbox) || ! preg_match('/\A[a-f0-9]{64}\z/', $capability)) {
            throw new RuntimeException('A valid sandbox and allocation capability are required.');
        }

        return hash('sha256', $sandbox.':'.$capability);
    }

    private function assertSwitchesOff(): void
    {
        if (config('x-change.reserve_transfer.live_submission_enabled', false)
            || config('x-change.reserve_transfer.returns_enabled', false)) {
            throw new RuntimeException('Both payout-wide escrow switches must be off.');
        }
    }
}
