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
    private const LEGACY_PRINCIPAL_MINOR = 2500;

    private const STATUS = 'sandbox_allocated';

    public const SUBMISSION_READY = 'sandbox_submission_ready';

    public const RETRY_READY = 'sandbox_retry_ready';

    public function __construct(
        private PrepareReserveBackedIssuance $prepare,
        private ImmediateReserveSubmission $pilot,
        private DurableReserveTransfer $transfers,
        private ReserveIssuanceSnapshot $snapshot,
        private ReserveTransferRelease $release,
        private ReserveTransferJournal $journal,
    ) {}

    /** @param array<string, mixed> $instructions */
    public function hold(
        Model $owner,
        int $accountLinkId,
        string $sandbox,
        string $capability,
        int $acceptedFeeMinor,
        array $instructions,
        ?string $operatorReference = null,
        int $acceptedPrincipalMinor = self::LEGACY_PRINCIPAL_MINOR,
        ?string $peerOrder = null,
    ): ReserveTransfer {
        $this->assertSwitchesOff();
        if ($acceptedPrincipalMinor <= 0) {
            throw new RuntimeException('The approved sandbox principal must be positive.');
        }
        $capabilityHash = $this->capabilityHash($sandbox, $capability);
        if ($operatorReference !== null && ! preg_match('/\A[a-zA-Z0-9:._-]{1,128}\z/', $operatorReference)) {
            throw new RuntimeException('The payout operator reference is invalid.');
        }

        return DB::transaction(function () use ($owner, $accountLinkId, $sandbox, $capabilityHash, $acceptedFeeMinor, $instructions, $operatorReference, $acceptedPrincipalMinor, $peerOrder): ReserveTransfer {
            $reserve = $this->prepare->prepareSelected(
                $owner, $accountLinkId, $acceptedPrincipalMinor, 'PHP',
                $peerOrder === null ? 'sandbox-escrow:'.$capabilityHash : 'sandbox-issue:'.hash('sha256', json_encode([$sandbox, $operatorReference, $peerOrder], JSON_THROW_ON_ERROR)), $instructions,
            );
            if ($reserve->fee_minor !== $acceptedFeeMinor) {
                throw new RuntimeException('The accepted sandbox issuance fee has changed.');
            }

            if ($reserve->sandbox_allocation !== null) {
                if (! hash_equals($reserve->sandbox_allocation['capability_hash'], $capabilityHash)) {
                    throw new RuntimeException('The allocation capability no longer matches the original order.');
                }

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
                    ...($peerOrder === null ? [] : ['peer_order' => $peerOrder]),
                    'capability_hash' => $capabilityHash,
                    'request_fingerprint' => $reserve->request_fingerprint,
                    'issuance_fingerprint' => $reserve->issuance_snapshot_fingerprint,
                    'expires_at' => now()->addMinutes(10)->timestamp,
                    'claimed_at' => null,
                    'account_link_id' => $reserve->bank_account_link_id,
                    'principal_minor' => $acceptedPrincipalMinor,
                    'fee_minor' => $reserve->fee_minor,
                    'operator_type' => $operatorReference === null ? $owner->getMorphClass() : ($peerOrder !== null ? 'sandbox_actor' : 'payout_operator'),
                    'operator_id' => $operatorReference ?? (string) $owner->getKey(),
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
            if ($allocation === null || $allocation['sandbox'] !== $sandbox
                || ! self::approvedPrincipalMatches($reserve)
                || ! hash_equals($allocation['capability_hash'], $capabilityHash)
                || ($allocation['claimed_at'] === null && ($reserve->status !== self::STATUS || $allocation['expires_at'] <= now()->timestamp))
                || ! hash_equals($allocation['request_fingerprint'], $reserve->request_fingerprint)
                || ! hash_equals($allocation['issuance_fingerprint'], $reserve->issuance_snapshot_fingerprint)) {
                throw new RuntimeException('The sandbox allocation is unavailable.');
            }

            if ($allocation['claimed_at'] === null) {
                $this->transfers->assertFrozen($reserve);
                $this->transfers->assertHold($reserve);
                $this->snapshot->assertFeeHold($reserve);
                $allocation['claimed_at'] = now()->timestamp;
                $reserve->forceFill(['sandbox_allocation' => $allocation])->save();
                $this->journal->recordSandboxHandoff($reserve, 'claimed', $sandbox, $allocation['claimed_at']);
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

    public function status(string $reference, string $sandbox, string $capability): ReserveTransfer
    {
        $reserve = ReserveTransfer::query()->where('reference', $reference)->sole();
        $allocation = $reserve->sandbox_allocation;
        if ($allocation === null || $allocation['sandbox'] !== $sandbox
            || ! hash_equals($allocation['capability_hash'], $this->capabilityHash($sandbox, $capability))
            || ($allocation['claimed_at'] ?? null) === null) {
            throw new RuntimeException('The sandbox allocation is unavailable.');
        }

        return $reserve;
    }

    public function authorizeSubmission(string $reference, string $sandbox, string $capability): ReserveTransfer
    {
        $this->assertSwitchesOff();
        $hash = $this->capabilityHash($sandbox, $capability);

        return DB::transaction(function () use ($reference, $sandbox, $hash): ReserveTransfer {
            $reserve = ReserveTransfer::query()->where('reference', $reference)->lockForUpdate()->sole();
            $allocation = $reserve->sandbox_allocation;
            if ($allocation === null || ($allocation['claimed_at'] ?? null) === null
                || $allocation['sandbox'] !== $sandbox || ! hash_equals($allocation['capability_hash'], $hash)) {
                throw new RuntimeException('The sandbox allocation is unavailable.');
            }
            if (isset($allocation['submission_authorized_at'])) {
                if ($reserve->status === 'uncertain' && ! isset($allocation['retry_authorized_at'])
                    && $reserve->submitted_at?->isAfter(now()->subMinutes(15))) {
                    $allocation['retry_authorized_at'] = now()->timestamp;
                    $reserve->forceFill(['status' => self::RETRY_READY, 'sandbox_allocation' => $allocation])->save();
                    $this->journal->recordSandboxHandoff($reserve, 'retry_authorized', $sandbox, $allocation['retry_authorized_at']);
                }

                return $reserve;
            }
            $pilotCandidate = clone $reserve;
            $pilotCandidate->status = 'held';
            if ($reserve->status !== self::STATUS || $allocation['expires_at'] <= now()->timestamp
                || ! $this->pilot->allows($pilotCandidate)
                || ! app()->bound('emi.account-transfer.two-ledger.netbank')
                || ($allocation['account_link_id'] ?? null) !== $reserve->bank_account_link_id
                || ($allocation['fee_minor'] ?? null) !== $reserve->fee_minor
                || ! self::approvedPrincipalMatches($reserve)
                || ! hash_equals($allocation['request_fingerprint'], $reserve->request_fingerprint)
                || ! hash_equals($allocation['issuance_fingerprint'], $reserve->issuance_snapshot_fingerprint)) {
                throw new RuntimeException('The sandbox allocation is unavailable.');
            }

            $this->transfers->assertFrozen($reserve);
            $this->transfers->assertHold($reserve);
            $this->snapshot->assertFeeHold($reserve);
            $request = AccountTransferRequestData::from($reserve->request_ciphertext);
            if (preg_replace('/\D+/', '', $request->sourceAccountNumber) !== '113001000068'
                || preg_replace('/\D+/', '', $request->destinationAccountNumber) !== '113001000019') {
                throw new RuntimeException('The sandbox escrow route has changed.');
            }

            $allocation['submission_authorized_at'] = now()->timestamp;
            $reserve->forceFill(['status' => self::SUBMISSION_READY, 'sandbox_allocation' => $allocation])->save();
            $this->journal->recordSandboxHandoff($reserve, 'submission_authorized', $sandbox, $allocation['submission_authorized_at']);

            return $reserve;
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

    public static function approvedPrincipalMatches(ReserveTransfer $reserve): bool
    {
        $allocation = $reserve->sandbox_allocation;

        // Allocations issued before principal_minor was recorded could only authorize PHP 25.
        return is_array($allocation) && $reserve->amount_minor > 0
            && (array_key_exists('principal_minor', $allocation) ? $allocation['principal_minor'] : self::LEGACY_PRINCIPAL_MINOR) === $reserve->amount_minor;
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
        if (! config('x-change.reserve_transfer.enabled', false)) {
            throw new RuntimeException('Reserve-backed issuance is disabled.');
        }
        if (config('x-change.reserve_transfer.live_submission_enabled', false)
            || config('x-change.reserve_transfer.returns_enabled', false)) {
            throw new RuntimeException('Both payout-wide escrow switches must be off.');
        }
    }
}
