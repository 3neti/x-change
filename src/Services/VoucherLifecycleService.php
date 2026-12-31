<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services;

use Brick\Money\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LBHurtado\Contact\Models\Contact;
use LBHurtado\Voucher\Data\VoucherOperationalSummaryData;
use LBHurtado\Voucher\Enums\VoucherState;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Actions\Treasury\ReleasePayCodeTerminalReserve;
use LBHurtado\XChange\Contracts\Claim\ClaimApprovalStatusResolver;
use LBHurtado\XChange\Contracts\VoucherAccessContract;
use LBHurtado\XChange\Contracts\VoucherFlowCapabilityResolverContract;
use LBHurtado\XChange\Contracts\VoucherLifecycleServiceContract;
use LBHurtado\XChange\Contracts\VoucherOperationalStatusResolverContract;
use LBHurtado\XChange\Data\PayCode\PayCodeOperationalStatusData;
use LBHurtado\XChange\Models\DisbursementReconciliation;
use LBHurtado\XChange\Models\PayoutDestinationRevision;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Models\VoucherClaim;
use LBHurtado\XChange\Models\VoucherClaimEvidence;
use LBHurtado\XChange\Models\VoucherSliceExecution;
use LBHurtado\XChange\Services\Claim\ClaimEvidenceRequirements;
use LBHurtado\XChange\Services\Claim\ContactKycEvidenceResolver;
use LBHurtado\XChange\Services\Slices\VoucherSlicePlanProjection;
use RuntimeException;
use Throwable;

class VoucherLifecycleService implements VoucherLifecycleServiceContract
{
    public function __construct(
        protected VoucherAccessContract $vouchers,
        protected ?ClaimApprovalStatusResolver $approvalStatus = null,
        protected ?NamedVoucherSliceService $namedSlices = null,
        protected ?ReleasePayCodeTerminalReserve $terminalReleases = null,
        protected ?VoucherOperationalStatusResolverContract $operationalStatuses = null,
        protected ?VoucherFlowCapabilityResolverContract $flowCapabilities = null,
        protected ?VoucherCollectionProgressService $collectionProgress = null,
        protected ?VoucherConsumerStatusResolver $consumerStatuses = null,
        protected ?ContactKycEvidenceResolver $contactKycEvidence = null,
    ) {}

    public function list(array $filters = []): array
    {
        $items = $this->vouchers->list($filters);

        return collect($items)
            ->map(fn (Voucher $voucher) => $this->toSummaryArray($voucher))
            ->values()
            ->all();
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<int, array<string,mixed>>
     */
    public function cockpitDashboardList(array $filters = []): array
    {
        $vouchers = collect($this->vouchers->list($filters))->values();

        if ($vouchers->isEmpty()) {
            return [];
        }

        $voucherIds = $vouchers
            ->map(fn (Voucher $voucher): int => (int) $voucher->getKey())
            ->all();

        $claims = VoucherClaim::query()
            ->withCount('evidence')
            ->whereIn('voucher_id', $voucherIds)
            ->orderByDesc('claim_number')
            ->orderByDesc('id')
            ->get()
            ->unique('voucher_id')
            ->keyBy('voucher_id');

        $reconciliations = DisbursementReconciliation::query()
            ->whereIn('voucher_id', $voucherIds)
            ->orderByDesc('id')
            ->get()
            ->unique('voucher_id')
            ->keyBy('voucher_id');

        return $vouchers
            ->map(fn (Voucher $voucher): array => $this->toDashboardSummaryArray(
                $voucher,
                $claims->get($voucher->getKey()),
                $reconciliations->get($voucher->getKey()),
            ))
            ->values()
            ->all();
    }

    public function show(string $voucher): mixed
    {
        $model = $this->vouchers->findOrFail($voucher);

        return $this->toDetailArray($model);
    }

    public function showByCode(string $code): mixed
    {
        $model = $this->vouchers->findByCodeOrFail(strtoupper(trim($code)));

        return $this->toDetailArray($model);
    }

    public function status(string $voucher): mixed
    {
        $model = $this->vouchers->findOrFail($voucher);

        return $this->toStatusArray($model);
    }

    public function cancel(string $voucher, array $payload = []): mixed
    {
        return $this->terminate(
            voucher: $voucher,
            terminalReason: 'cancelled',
            payload: $payload,
        );
    }

    public function expire(string $voucher, array $payload = []): mixed
    {
        return $this->terminate(
            voucher: $voucher,
            terminalReason: 'expired',
            payload: $payload,
        );
    }

    /**
     * @throws AuthorizationException
     */
    protected function authorizeCancellation(Voucher $voucher): void
    {
        $actor = Auth::user();

        if (! $actor instanceof Model) {
            return;
        }

        $owner = $voucher->owner;

        if (! $owner instanceof Model || ! $owner->is($actor)) {
            throw new AuthorizationException(
                'Only the Pay Code owner may cancel it.',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function terminate(
        string $voucher,
        string $terminalReason,
        array $payload,
    ): array {
        $model = $this->vouchers->findOrFail($voucher);

        return DB::transaction(function () use ($model, $payload, $terminalReason): array {
            $locked = Voucher::query()
                ->with('owner')
                ->lockForUpdate()
                ->findOrFail($model->getKey());

            $this->authorizeCancellation($locked);
            $this->assertUnclaimed($locked);
            $this->assertTerminalStateEligible($locked, $terminalReason);

            $release = $this->terminalReleaseAction()->handle(
                $locked,
                $terminalReason,
            );

            $beforeState = $locked->state?->value;
            $actor = Auth::user();
            $reason = $this->normalizedReason($payload['reason'] ?? null);
            $locked->state = $terminalReason === 'cancelled'
                ? VoucherState::CANCELLED
                : VoucherState::EXPIRED;
            $locked->closed_at ??= now();

            if ($terminalReason === 'expired') {
                $locked->expires_at = now();
            }

            $metadata = is_array($locked->metadata) ? $locked->metadata : [];
            $history = data_get($metadata, 'lifecycle.terminal_actions', []);
            $history = is_array($history) ? $history : [];

            if (! $release->replayed) {
                $history[] = [
                    'schema' => 'x-change.pay-code-terminal-action.v1',
                    'action' => $terminalReason,
                    'before_state' => $beforeState,
                    'after_state' => $locked->state->value,
                    'reason' => $reason,
                    'actor_type' => $actor instanceof Model ? $actor::class : null,
                    'actor_id' => Auth::id() === null ? null : (string) Auth::id(),
                    'occurred_at' => now()->toIso8601String(),
                    'treasury_release_reference' => $release->operationReference,
                ];
            }

            data_set($metadata, 'lifecycle.terminal_actions', $history);
            $locked->metadata = $metadata;
            $locked->save();

            $label = $terminalReason === 'cancelled' ? 'cancelled' : 'expired';

            $manualReturn = data_get($metadata, 'treasury.terminal_release.manual_return_reference');
            $manualReturnPosted = is_string($manualReturn) && ReserveTransfer::query()
                ->where('reference', $manualReturn)->where('status', 'returned')->exists();
            $returnQueued = (bool) config('x-change.reserve_transfer.returns_enabled', false)
                && is_string(data_get($metadata, 'treasury.pay_code_reservation.reserve_transfer_reference'));

            return [
                'voucher_id' => $locked->id,
                'code' => $locked->code,
                'status' => $label,
                $label => true,
                'reason' => $reason,
                'treasury_release' => $release->toArray(),
                'messages' => [match (true) {
                    $manualReturnPosted => "Pay Code {$label}. Escrow returned to the originating Client Funds.",
                    is_string($manualReturn) => "Pay Code {$label}. Escrow return {$manualReturn} is awaiting operator confirmation.",
                    $returnQueued => "Pay Code {$label}. Escrow return to the originating bank account is being processed.",
                    default => "Pay Code {$label}. Reserved principal returned to Client Funds.",
                }],
            ];
        }, attempts: 5);
    }

    protected function normalizedReason(mixed $reason): ?string
    {
        if (! is_scalar($reason)) {
            return null;
        }

        $normalized = trim((string) $reason);

        return $normalized === '' ? null : $normalized;
    }

    protected function assertTerminalStateEligible(
        Voucher $voucher,
        string $terminalReason,
    ): void {
        if (filled(data_get($voucher->metadata, 'treasury.pending_escrow_reference')) && $voucher->isLocked()) {
            throw new RuntimeException('This Pay Code is waiting for escrow and cannot be closed from this screen.');
        }

        $existingRelease = data_get($voucher->metadata, 'treasury.terminal_release');

        if (is_array($existingRelease)) {
            if (data_get($existingRelease, 'terminal_reason') !== $terminalReason) {
                throw new RuntimeException(
                    "Pay Code [{$voucher->code}] already has a different terminal action.",
                );
            }

            return;
        }

        if (! in_array($voucher->state, [VoucherState::ACTIVE, VoucherState::LOCKED], true)) {
            throw new RuntimeException(
                "Pay Code [{$voucher->code}] is not open for a terminal action.",
            );
        }

        if (
            data_get($voucher->metadata, 'disbursement.requires_recovery') === true
            || in_array(
                data_get($voucher->metadata, 'disbursement.status'),
                ['pending', 'processing', 'queued', 'accepted', 'submitted'],
                true,
            )
        ) {
            throw new RuntimeException(
                "Pay Code [{$voucher->code}] has protected payout or recovery activity.",
            );
        }
    }

    protected function assertUnclaimed(Voucher $voucher): void
    {
        $claimed = $voucher->redeemed_at !== null
            || VoucherClaim::query()
                ->where('voucher_id', $voucher->getKey())
                ->exists()
            || DisbursementReconciliation::query()
                ->where('voucher_id', $voucher->getKey())
                ->exists()
            || VoucherSliceExecution::query()
                ->where('voucher_id', $voucher->getKey())
                ->whereIn('status', ['reserved', 'executing', 'indeterminate', 'succeeded'])
                ->exists();

        if ($claimed) {
            throw new RuntimeException(
                "Claimed Pay Code [{$voucher->code}] cannot be cancelled or released.",
            );
        }
    }

    protected function terminalReleaseAction(): ReleasePayCodeTerminalReserve
    {
        return $this->terminalReleases
            ?? app(ReleasePayCodeTerminalReserve::class);
    }

    protected function toSummaryArray(Voucher $voucher): array
    {
        $approval = $this->approvalSummary($voucher);
        $status = $this->operationalStatus($voucher, $approval);
        $operational = $this->operationalSummary($voucher);
        $instructions = $this->instructionsArray($voucher);
        $externalReference = $this->externalReference($voucher, $instructions);
        $collectibleFacts = $this->collectibleFacts($voucher);

        return [
            'id' => $voucher->id,
            'voucher_id' => $voucher->id,
            'code' => $voucher->code,
            'amount' => $this->amount($voucher),
            'currency' => $this->currency($voucher),
            'status' => $status->key,
            'display_status' => $status->key,
            'voucher_status' => $this->voucherStatusLabel($voucher),
            'operational_status' => $status->toArray(),
            'issuer_id' => $this->issuerId($voucher),
            'capability' => [
                'key' => $operational->capability_key,
                'label' => $operational->capability_label,
                'voucher_type_label' => $operational->voucher_type_label,
            ],
            'instruction_badges' => $operational->instruction_badges,
            'purpose' => $this->nullableDisplayValue(
                $externalReference ?? data_get($instructions, 'rider.message'),
            ),
            'party' => $this->partySummary($voucher),
            'claim_summary' => $this->claimSummary($voucher, $status->key),
            'timing' => [
                'created_at' => $voucher->created_at?->toIso8601String(),
                'starts_at' => $voucher->starts_at?->toIso8601String(),
                'expires_at' => $voucher->expires_at?->toIso8601String(),
                'redeemed_at' => $voucher->redeemed_at?->toIso8601String(),
            ],
            'attention' => $this->payoutAttention($voucher),
            'approval' => $approval,
            'external_reference' => $externalReference,
            ...$collectibleFacts,
        ];
    }

    protected function toDashboardSummaryArray(
        Voucher $voucher,
        ?VoucherClaim $claim,
        ?DisbursementReconciliation $reconciliation,
    ): array {
        $instructions = data_get($voucher->metadata, 'instructions');

        if (! is_array($instructions)) {
            $instructions = [];
        }

        $status = $this->dashboardStatus($voucher, $claim, $reconciliation);
        $currency = $this->dashboardCurrency($voucher, $instructions);
        $claimedAt = $claim?->completed_at
            ?? $voucher->redeemed_at
            ?? $claim?->attempted_at
            ?? $claim?->created_at;

        return [
            'id' => $voucher->id,
            'voucher_id' => $voucher->id,
            'code' => $voucher->code,
            'amount' => $this->dashboardAmount($voucher, $instructions),
            'currency' => $currency,
            'status' => $status,
            'display_status' => $status,
            'issuer_id' => $voucher->owner_id === null ? null : (int) $voucher->owner_id,
            'purpose' => $this->nullableDisplayValue(
                $this->externalReference($voucher, $instructions)
                    ?? data_get($instructions, 'rider.message'),
            ),
            'party' => $this->dashboardParty($voucher, $claim, $status),
            'claim_summary' => $this->dashboardClaimSummary($voucher, $claim, $status, $currency, $claimedAt),
            'created_at' => $voucher->created_at?->toIso8601String(),
            'starts_at' => $voucher->starts_at?->toIso8601String(),
            'expires_at' => $voucher->expires_at?->toIso8601String(),
            'redeemed_at' => $voucher->redeemed_at?->toIso8601String(),
            'updated_at' => $voucher->updated_at?->toIso8601String(),
            'attention' => $this->dashboardAttention($voucher),
            'external_reference' => $this->externalReference($voucher, $instructions),
        ];
    }

    /** @param array<string, mixed> $instructions */
    protected function dashboardAmount(Voucher $voucher, array $instructions): float
    {
        $amount = data_get($voucher, 'cash.amount');

        if ($amount instanceof Money) {
            return $amount->getAmount()->toFloat();
        }

        if (is_numeric($amount)) {
            return (float) $amount;
        }

        $instructionAmount = data_get($instructions, 'cash.amount');

        return is_numeric($instructionAmount) ? (float) $instructionAmount : 0.0;
    }

    /** @param array<string, mixed> $instructions */
    protected function dashboardCurrency(Voucher $voucher, array $instructions): string
    {
        $currency = data_get($voucher, 'cash.currency');

        if (is_string($currency) && $currency !== '') {
            return $currency;
        }

        $amount = data_get($voucher, 'cash.amount');

        if ($amount instanceof Money) {
            return $amount->getCurrency()->getCurrencyCode();
        }

        $instructionCurrency = data_get($instructions, 'cash.currency');

        return is_string($instructionCurrency) && $instructionCurrency !== ''
            ? $instructionCurrency
            : 'PHP';
    }

    protected function dashboardStatus(
        Voucher $voucher,
        ?VoucherClaim $claim,
        ?DisbursementReconciliation $reconciliation,
    ): string {
        $claimStatus = $this->normalizeStatus($claim?->status);
        $payoutStatus = $this->normalizeStatus($reconciliation?->status);
        $internalStatus = $this->normalizeStatus($reconciliation?->internal_status);
        $voucherState = $this->normalizeStatus($voucher->state?->value) ?? 'active';
        $requiresRecovery = data_get($voucher->metadata, 'disbursement.requires_recovery') === true;

        if (
            $requiresRecovery
            || $claimStatus === 'payout_rejected'
            || in_array($payoutStatus, ['failed', 'rejected'], true)
            || $internalStatus === 'recovery_opened'
        ) {
            return 'payout_rejected';
        }

        if (
            in_array($payoutStatus, ['pending', 'processing', 'queued', 'accepted', 'submitted'], true)
            || in_array($internalStatus, ['pending', 'processing', 'submitted', 'provider_pending'], true)
            || in_array($claimStatus, ['pending', 'processing', 'queued'], true)
        ) {
            return 'payout_pending';
        }

        if (
            in_array($claimStatus, ['paid', 'succeeded', 'withdrawn'], true)
            || in_array($payoutStatus, ['succeeded', 'completed', 'paid'], true)
            || $internalStatus === 'finalized'
        ) {
            return 'paid';
        }

        if ($voucherState === 'cancelled') {
            return 'cancelled';
        }

        if ($claim instanceof VoucherClaim || $voucher->redeemed_at !== null) {
            return 'redeemed';
        }

        if ($voucher->isClosed() || $voucherState === 'closed') {
            return 'closed';
        }

        if ($voucherState === 'expired' || $voucher->isExpired()) {
            return 'expired';
        }

        if ($voucher->starts_at?->isFuture() === true) {
            return 'scheduled';
        }

        if ($voucherState === 'locked') {
            return 'locked';
        }

        return 'issued';
    }

    /**
     * @return array{state: string, label: string, primary: string, secondary: string|null, masked: bool}
     */
    protected function dashboardParty(Voucher $voucher, ?VoucherClaim $claim, string $status): array
    {
        $mobile = $this->maskedMobile($claim?->claimer_mobile);

        if ($mobile !== null) {
            return [
                'state' => 'claimed',
                'label' => 'Claimed by',
                'primary' => $mobile,
                'secondary' => null,
                'masked' => true,
            ];
        }

        if (in_array($status, ['cancelled', 'closed', 'expired'], true)) {
            $label = Str::headline($status);

            return [
                'state' => $status,
                'label' => 'Availability',
                'primary' => $label,
                'secondary' => null,
                'masked' => false,
            ];
        }

        return [
            'state' => 'open',
            'label' => 'Availability',
            'primary' => 'Open claim',
            'secondary' => null,
            'masked' => false,
        ];
    }

    protected function dashboardClaimSummary(
        Voucher $voucher,
        ?VoucherClaim $claim,
        string $status,
        string $currency,
        mixed $claimedAt,
    ): ?array {
        if (! $claim instanceof VoucherClaim && $claimedAt === null) {
            return null;
        }

        $mobile = $this->maskedMobile($claim?->claimer_mobile);

        return [
            'schema' => 'x-change.cockpit.pay-code-claim-summary.v1',
            'status' => in_array($status, ['paid', 'redeemed'], true) ? $status : 'partially_claimed',
            'claimed_at' => $claimedAt?->toIso8601String(),
            'claimed_by_label' => $mobile,
            'claimed_mobile_masked' => $mobile,
            'amount_minor' => $claim?->disbursed_amount_minor ?? $claim?->requested_amount_minor,
            'currency' => $currency,
            'location_label' => null,
            'evidence_count' => $claim instanceof VoucherClaim ? (int) $claim->evidence_count : 0,
            'latest_claim_reference' => $claim?->reference,
        ];
    }

    /**
     * @return array{key: string, label: string, message: string, tone: string}|null
     */
    protected function dashboardAttention(Voucher $voucher): ?array
    {
        if (data_get($voucher->metadata, 'disbursement.requires_recovery') !== true) {
            return null;
        }

        return [
            'key' => 'payout_rejected',
            'label' => 'Payout rejected',
            'message' => $this->nullableDisplayValue(
                data_get($voucher->metadata, 'disbursement.rejection_reason'),
            ) ?? 'The receiving institution rejected the payout destination.',
            'tone' => 'critical',
        ];
    }

    protected function normalizeStatus(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $normalized = strtolower(trim((string) $value));

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * @return array{key: string, label: string, message: string, tone: string}|null
     */
    protected function payoutAttention(Voucher $voucher): ?array
    {
        if (data_get($voucher->metadata, 'disbursement.requires_recovery') !== true) {
            return null;
        }

        $reason = $this->nullableDisplayValue(
            data_get($voucher->metadata, 'disbursement.rejection_reason'),
        ) ?? 'The receiving institution rejected the payout destination.';

        return [
            'key' => 'payout_rejected',
            'label' => 'Payout rejected',
            'message' => $reason,
            'tone' => 'critical',
        ];
    }

    protected function operationalSummary(Voucher $voucher): VoucherOperationalSummaryData
    {
        try {
            return VoucherOperationalSummaryData::fromInstructions(
                $voucher->instructions,
                $voucher->voucher_type,
            );
        } catch (Throwable) {
            return new VoucherOperationalSummaryData(
                capability_key: 'disbursement',
                capability_label: 'Disbursement',
                voucher_type_label: 'Redeemable',
                instruction_badges: [],
            );
        }
    }

    /**
     * @return array{state: string, label: string, primary: string, secondary: string|null, masked: bool}
     */
    protected function partySummary(Voucher $voucher): array
    {
        $redeemer = $this->redeemer($voucher);

        if ($redeemer instanceof Model) {
            $name = $this->nullableDisplayValue($redeemer->getAttribute('name'));
            $mobile = $this->maskedMobile($redeemer->getAttribute('mobile'));

            return [
                'state' => 'claimed',
                'label' => 'Claimed by',
                'primary' => $name ?? $mobile ?? 'Contact unavailable',
                'secondary' => $name !== null ? $mobile : null,
                'masked' => $mobile !== null,
            ];
        }

        try {
            $instructions = $voucher->instructions;
            $vendorAlias = $this->nullableDisplayValue($instructions->cash->validation->payable);
            $targetMobile = $this->maskedMobile($instructions->cash->validation->mobile);
        } catch (Throwable) {
            $vendorAlias = null;
            $targetMobile = null;
        }

        if ($vendorAlias !== null) {
            return [
                'state' => 'targeted',
                'label' => 'Vendor',
                'primary' => Str::limit($vendorAlias, 40, '…'),
                'secondary' => null,
                'masked' => false,
            ];
        }

        if ($targetMobile !== null) {
            return [
                'state' => 'targeted',
                'label' => 'For',
                'primary' => $targetMobile,
                'secondary' => null,
                'masked' => true,
            ];
        }

        if (
            in_array($voucher->state, [
                VoucherState::CANCELLED,
                VoucherState::CLOSED,
                VoucherState::EXPIRED,
            ], true)
            || $voucher->isExpired()
        ) {
            $status = match (true) {
                $voucher->state === VoucherState::CANCELLED => 'Cancelled',
                $voucher->state === VoucherState::EXPIRED || $voucher->isExpired() => 'Expired',
                default => 'Closed',
            };

            return [
                'state' => strtolower($status),
                'label' => 'Availability',
                'primary' => $status,
                'secondary' => null,
                'masked' => false,
            ];
        }

        return [
            'state' => 'open',
            'label' => 'Availability',
            'primary' => 'Open claim',
            'secondary' => null,
            'masked' => false,
        ];
    }

    protected function redeemer(Voucher $voucher): ?Model
    {
        if (! $voucher->relationLoaded('redeemers')) {
            return null;
        }

        $redemption = $voucher->redeemers->first();

        if (
            ! $redemption instanceof Model
            || ! $redemption->relationLoaded('redeemer')
        ) {
            return null;
        }

        $redeemer = $redemption->getRelation('redeemer');

        return $redeemer instanceof Model ? $redeemer : null;
    }

    protected function maskedMobile(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', (string) $value);

        if (! is_string($digits) || strlen($digits) < 4) {
            return null;
        }

        return '•••• '.substr($digits, -4);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function claimSummary(Voucher $voucher, string $status): ?array
    {
        $claim = VoucherClaim::query()
            ->withCount('evidence')
            ->where('voucher_id', $voucher->getKey())
            ->latest('claim_number')
            ->latest('id')
            ->first();

        $claimedAt = $claim?->completed_at
            ?? $voucher->redeemed_at
            ?? $claim?->attempted_at
            ?? $claim?->created_at;

        if (! $claim instanceof VoucherClaim && $claimedAt === null) {
            return null;
        }

        $party = $this->partySummary($voucher);
        $mobile = $this->maskedMobile($claim?->claimer_mobile);
        $claimedBy = $party['state'] === 'claimed'
            ? $party['primary']
            : $mobile;

        return [
            'schema' => 'x-change.cockpit.pay-code-claim-summary.v1',
            'status' => $this->claimSummaryStatus($voucher, $status, $claim),
            'claimed_at' => $claimedAt?->toIso8601String(),
            'claimed_by_label' => $claimedBy,
            'claimed_mobile_masked' => $mobile ?? ($party['masked'] ? $party['secondary'] ?? $party['primary'] : null),
            'amount_minor' => $claim?->disbursed_amount_minor ?? $claim?->requested_amount_minor,
            'currency' => $claim?->currency ?? $this->currency($voucher),
            'location_label' => $this->claimLocationSummary($voucher),
            'evidence_count' => $claim instanceof VoucherClaim ? (int) $claim->evidence_count : 0,
            'latest_claim_reference' => $claim?->reference,
        ];
    }

    protected function claimSummaryStatus(Voucher $voucher, string $status, ?VoucherClaim $claim): string
    {
        if ($claim instanceof VoucherClaim && in_array($claim->status, ['paid', 'succeeded', 'withdrawn'], true)) {
            return 'paid';
        }

        if ($claim instanceof VoucherClaim && $claim->status === 'failed') {
            return 'failed';
        }

        if (in_array($status, ['paid', 'completed'], true)) {
            return $status;
        }

        if ($claim instanceof VoucherClaim) {
            if ((bool) data_get($claim->meta, 'fully_claimed') === true) {
                return 'claimed';
            }

            if ($claim->remaining_balance_minor !== null) {
                return (int) $claim->remaining_balance_minor <= 0
                    ? 'claimed'
                    : 'partially_claimed';
            }
        }

        return $this->isFullyClaimed($voucher) ? 'claimed' : 'partially_claimed';
    }

    protected function claimLocationSummary(Voucher $voucher): ?string
    {
        $evidence = VoucherClaimEvidence::query()
            ->where('voucher_id', $voucher->getKey())
            ->where('requirement_key', 'location')
            ->latest('id')
            ->first();

        return $evidence instanceof VoucherClaimEvidence
            ? $this->nullableDisplayValue($evidence->summary)
            : null;
    }

    protected function nullableDisplayValue(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }

    protected function toDetailArray(Voucher $voucher): array
    {
        $approval = $this->approvalSummary($voucher);
        $status = $this->operationalStatus($voucher, $approval);
        $operational = $this->operationalSummary($voucher);
        $instructions = $this->instructionsArray($voucher);
        $collectibleFacts = $this->collectibleFacts($voucher);

        return [
            'id' => $voucher->id,
            'voucher_id' => $voucher->id,
            'code' => $voucher->code,
            'amount' => $this->amount($voucher),
            'currency' => $this->currency($voucher),
            'status' => $status->key,
            'display_status' => $status->key,
            'voucher_status' => $this->voucherStatusLabel($voucher),
            'operational_status' => $status->toArray(),
            'issuer_id' => $this->issuerId($voucher),
            'claimed' => $this->isClaimed($voucher),
            'fully_claimed' => $this->isFullyClaimed($voucher),
            'created_at' => $voucher->created_at?->toIso8601String(),
            'expires_at' => $voucher->expires_at?->toIso8601String(),
            'starts_at' => $voucher->starts_at?->toIso8601String(),
            'redeemed_at' => $voucher->redeemed_at?->toIso8601String(),
            'capability' => [
                'key' => $operational->capability_key,
                'label' => $operational->capability_label,
                'voucher_type_label' => $operational->voucher_type_label,
            ],
            'party' => $this->partySummary($voucher),
            'claim_summary' => $this->claimSummary($voucher, $status->key),
            'amounts' => $this->amountFacts($voucher),
            'instructions' => $instructions,
            'claims' => $this->claimsArray($voucher),
            'claim_evidence' => $this->claimEvidenceArray($voucher),
            'redemption' => $this->redemptionSummary($voucher),
            'attention' => $this->payoutAttention($voucher),
            'backing' => $this->backingSummary($voucher),
            'settlement_envelope' => $this->settlementEnvelopeSummary($voucher),
            'approval' => $approval,
            'external_reference' => $this->externalReference($voucher, $instructions),
            ...$collectibleFacts,
        ];
    }

    /**
     * @return array{consumer_status: string|null, collection: array<string, mixed>|null, collection_state: array<string, string>|null}
     */
    protected function collectibleFacts(Voucher $voucher): array
    {
        if (! $this->flowCapabilitiesResolver()->resolve($voucher)->can_collect) {
            return [
                'consumer_status' => null,
                'collection' => null,
                'collection_state' => null,
            ];
        }

        $progress = $this->collectionProgressService()->compute($voucher);

        return [
            'consumer_status' => $this->consumerStatusResolver()->resolveFromProgress($voucher, $progress),
            'collection' => $progress->toArray(),
            'collection_state' => app(VoucherCollectionOutcomeProjection::class)->project($voucher, $progress),
        ];
    }

    /** @param array<string, mixed>|null $instructions */
    protected function externalReference(Voucher $voucher, ?array $instructions = null): ?string
    {
        $rawExternalReference = data_get(
            $instructions ?? $this->instructionsArray($voucher),
            'metadata.custom.external_reference',
        );

        return is_string($rawExternalReference)
            ? $this->nullableDisplayValue($rawExternalReference)
            : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function amountFacts(Voucher $voucher): array
    {
        $instructions = $this->instructionsArray($voucher) ?? [];
        $currency = $this->currency($voucher);
        $faceAmountMinor = (int) round($this->amount($voucher) * 100);
        $targetAmount = data_get($voucher, 'target_amount')
            ?? data_get($instructions, 'target_amount');
        $targetAmountMinor = is_numeric($targetAmount)
            ? (int) round((float) $targetAmount * 100)
            : null;
        $reservedAmountMinor = data_get(
            $voucher->metadata,
            'treasury.pay_code_reservation.amount_minor',
        );
        $disbursedAmountMinor = VoucherClaim::query()
            ->where('voucher_id', $voucher->getKey())
            ->sum('disbursed_amount_minor');
        $latestRemaining = VoucherClaim::query()
            ->where('voucher_id', $voucher->getKey())
            ->latest('id')
            ->value('remaining_balance_minor');

        return collect([
            [
                'key' => 'face_value',
                'label' => 'Pay Code Value',
                'amount_minor' => $faceAmountMinor,
                'currency' => $currency,
                'authority' => 'voucher_instructions',
                'primary' => $reservedAmountMinor === null && $targetAmountMinor === null,
            ],
            is_numeric($targetAmountMinor) ? [
                'key' => 'target_value',
                'label' => 'Target Value',
                'amount_minor' => (int) $targetAmountMinor,
                'currency' => $currency,
                'authority' => 'settlement_target',
                'primary' => $reservedAmountMinor === null,
            ] : null,
            is_numeric($reservedAmountMinor) ? [
                'key' => 'reserved_principal',
                'label' => 'Reserved Principal',
                'amount_minor' => (int) $reservedAmountMinor,
                'currency' => (string) data_get(
                    $voucher->metadata,
                    'treasury.pay_code_reservation.currency',
                    $currency,
                ),
                'authority' => 'treasury_position',
                'primary' => true,
            ] : null,
            $disbursedAmountMinor > 0 ? [
                'key' => 'paid_amount',
                'label' => 'Paid Amount',
                'amount_minor' => (int) $disbursedAmountMinor,
                'currency' => $currency,
                'authority' => 'voucher_claims',
                'primary' => false,
            ] : null,
            is_numeric($latestRemaining) ? [
                'key' => 'remaining_value',
                'label' => 'Remaining Value',
                'amount_minor' => (int) $latestRemaining,
                'currency' => $currency,
                'authority' => 'latest_claim',
                'primary' => false,
            ] : null,
        ])->filter()->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function backingSummary(Voucher $voucher): array
    {
        $reservation = data_get($voucher->metadata, 'treasury.pay_code_reservation');

        if (is_array($reservation) && $reservation !== []) {
            return [
                'mode' => 'treasury_position',
                'label' => 'Treasury Backing',
                'status' => (string) ($reservation['status'] ?? 'reserved'),
                'amount_minor' => is_numeric($reservation['amount_minor'] ?? null)
                    ? (int) $reservation['amount_minor']
                    : null,
                'currency' => $reservation['currency'] ?? $this->currency($voucher),
                'provider' => $reservation['provider'] ?? null,
                'connection_reference' => $reservation['connection_reference'] ?? null,
                'operation_reference' => $reservation['operation_reference'] ?? null,
                'cash_entity_present' => $voucher->cash !== null,
                'provider_calls_on_read' => false,
            ];
        }

        if ($voucher->cash !== null) {
            return [
                'mode' => 'legacy_cash_entity',
                'label' => 'Legacy Backing',
                'status' => 'cash_entity',
                'amount_minor' => (int) round($this->amount($voucher) * 100),
                'currency' => $this->currency($voucher),
                'cash_entity_present' => true,
                'provider_calls_on_read' => false,
            ];
        }

        return [
            'mode' => 'unverified',
            'label' => 'Backing Unverified',
            'status' => 'not_available',
            'amount_minor' => null,
            'currency' => $this->currency($voucher),
            'cash_entity_present' => false,
            'provider_calls_on_read' => false,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function claimEvidenceArray(Voucher $voucher): array
    {
        $evidence = VoucherClaimEvidence::query()
            ->with('claim:id,claim_number')
            ->where('voucher_id', $voucher->getKey())
            ->oldest('id')
            ->get();

        if ($evidence->isNotEmpty()) {
            return $this->appendContactKycEvidence($voucher, $evidence->map(function (VoucherClaimEvidence $item) use ($voucher): array {
                $artifactStatus = $this->claimEvidenceArtifactStatus($item);
                $revealable = $artifactStatus === 'available';

                return [
                    'id' => (int) $item->getKey(),
                    'claim_id' => (int) $item->voucher_claim_id,
                    'claim_number' => $item->claim?->claim_number,
                    'key' => $item->requirement_key,
                    'label' => Str::headline($item->requirement_key),
                    'group' => $this->evidenceGroup($item->requirement_key),
                    'kind' => $item->kind->value,
                    'status' => $item->status->value,
                    'value' => $item->summary,
                    'captured_at' => $item->captured_at?->toIso8601String(),
                    'verified_at' => $item->verified_at?->toIso8601String(),
                    'artifact_status' => $artifactStatus,
                    'revealable' => $revealable,
                    'reveal_href' => $revealable
                        && Route::has('x-change.cockpit.pay-codes.evidence.show')
                            ? route('x-change.cockpit.pay-codes.evidence.show', [
                                'code' => $voucher->code,
                                'source' => 'claim',
                                'evidence' => $item->getKey(),
                            ])
                            : null,
                    'legacy' => false,
                    'source' => 'claim',
                ];
            })->values()->all());
        }

        return $this->appendContactKycEvidence($voucher, $voucher->inputs()
            ->oldest('id')
            ->get()
            ->map(function (Model $input) use ($voucher): array {
                $name = (string) $input->getAttribute('name');
                $value = $this->decodeEvidenceValue($input->getAttribute('value'));
                $kind = $this->evidenceKind($name, $value);
                $sensitive = in_array($name, [
                    'otp',
                    'secret',
                    'signature',
                    'selfie',
                    'kyc',
                    'kyc_id_front',
                    'kyc_id_back',
                ], true);

                $revealable = in_array($kind, ['image', 'document'], true)
                    || ($kind === 'location' && filled(data_get($value, 'map')));

                return [
                    'id' => (int) $input->getKey(),
                    'claim_id' => null,
                    'claim_number' => null,
                    'key' => $name,
                    'label' => Str::headline($name),
                    'group' => $this->evidenceGroup($name),
                    'kind' => $kind,
                    'status' => 'captured',
                    'value' => $sensitive
                        ? null
                        : $this->safeEvidenceValue($name, $value),
                    'revealable' => $revealable,
                    'reveal_href' => $revealable
                        && Route::has('x-change.cockpit.pay-codes.evidence.show')
                            ? route('x-change.cockpit.pay-codes.evidence.show', [
                                'code' => $voucher->code,
                                'source' => 'input',
                                'evidence' => $input->getKey(),
                            ])
                            : null,
                    'legacy' => true,
                    'source' => 'input',
                ];
            })
            ->values()
            ->all());
    }

    /**
     * @param  array<int, array<string, mixed>>  $evidence
     * @return array<int, array<string, mixed>>
     */
    protected function appendContactKycEvidence(Voucher $voucher, array $evidence): array
    {
        $contact = $voucher->contact;

        if (! $contact instanceof Contact || ! $contact->isKycApproved() || $this->contactKycEvidence === null) {
            return $evidence;
        }

        foreach ($this->contactKycEvidence->resolve($contact) as $artifact) {
            $evidence[] = [
                'id' => (int) $artifact->mediaId,
                'claim_id' => null,
                'claim_number' => null,
                'key' => $artifact->type === 'selfie' ? 'kyc_selfie' : 'kyc_government_id',
                'label' => $artifact->type === 'selfie' ? 'KYC Selfie' : 'Government ID',
                'group' => 'verification',
                'kind' => 'image',
                'status' => 'captured',
                'value' => $artifact->variant,
                'captured_at' => null,
                'verified_at' => null,
                'artifact_status' => 'available',
                'revealable' => true,
                'reveal_href' => Route::has('x-change.cockpit.pay-codes.evidence.show')
                    ? route('x-change.cockpit.pay-codes.evidence.show', [
                        'code' => $voucher->code,
                        'source' => 'kyc',
                        'evidence' => $artifact->mediaId,
                    ])
                    : null,
                'legacy' => false,
                'source' => 'kyc',
                'transaction_id' => $artifact->transactionId,
                'mime_type' => $artifact->mimeType,
                'size' => $artifact->size,
            ];
        }

        return $evidence;
    }

    protected function claimEvidenceArtifactStatus(VoucherClaimEvidence $evidence): string
    {
        if (! filled($evidence->artifact_path)) {
            return 'not_applicable';
        }

        if (! filled($evidence->artifact_disk)) {
            return 'missing';
        }

        try {
            return Storage::disk((string) $evidence->artifact_disk)
                ->exists((string) $evidence->artifact_path)
                    ? 'available'
                    : 'missing';
        } catch (Throwable) {
            return 'unavailable';
        }
    }

    protected function evidenceGroup(string $name): string
    {
        return match (true) {
            in_array($name, ['name', 'birth_date'], true) => 'identity',
            in_array($name, ['mobile', 'email', 'address'], true) => 'contact',
            $name === 'location' => 'location',
            in_array($name, ['selfie', 'signature', 'kyc_id_front', 'kyc_id_back'], true) => 'media',
            $name === 'kyc' || str_starts_with($name, 'kyc_') || str_starts_with($name, 'otp') => 'verification',
            default => 'other',
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function settlementEnvelopeSummary(Voucher $voucher): array
    {
        $envelope = $voucher->envelope()
            ->with(['checklistItems', 'attachments', 'signals'])
            ->first();

        if ($envelope === null) {
            return [
                'available' => false,
                'required' => false,
                'status' => 'not_attached',
            ];
        }

        return [
            'available' => true,
            'required' => true,
            'reference' => $envelope->reference_code,
            'driver' => $envelope->driver_id,
            'driver_version' => $envelope->driver_version,
            'status' => $envelope->status->value,
            'payload_version' => $envelope->payload_version,
            'settleable' => $envelope->isSettleable(),
            'checklist' => $envelope->getChecklistStatus(),
            'checklist_items' => $envelope->checklistItems->map(fn (Model $item): array => [
                'key' => (string) $item->getAttribute('key'),
                'label' => (string) $item->getAttribute('label'),
                'status' => $item->getAttribute('status') instanceof \BackedEnum
                    ? $item->getAttribute('status')->value : (string) $item->getAttribute('status'),
                'required' => (bool) $item->getAttribute('required'),
            ])->values()->all(),
            'gates' => collect($envelope->gates_cache ?? [])
                ->map(fn (mixed $value, mixed $key): array => [
                    'key' => (string) $key,
                    'label' => Str::headline((string) $key),
                    'satisfied' => $value === true,
                ])->values()->all(),
            'signals' => $envelope->signals->map(fn (Model $signal): array => [
                'key' => (string) $signal->getAttribute('key'),
                'label' => Str::headline((string) $signal->getAttribute('key')),
                'source' => $signal->getAttribute('source'),
                'present' => filled($signal->getAttribute('value')),
            ])->values()->all(),
            'attachments' => $envelope->attachments->map(fn (Model $attachment): array => [
                'id' => (int) $attachment->getKey(),
                'label' => (string) (data_get($attachment->getAttribute('metadata'), 'label') ?: $attachment->getAttribute('original_filename')),
                'document_type' => (string) $attachment->getAttribute('doc_type'),
                'mime_type' => (string) $attachment->getAttribute('mime_type'),
                'size' => (int) $attachment->getAttribute('size'),
                'review_status' => (string) $attachment->getAttribute('review_status'),
                'reveal_href' => Route::has('x-change.cockpit.pay-codes.evidence.show')
                    ? route('x-change.cockpit.pay-codes.evidence.show', [
                        'code' => $voucher->code,
                        'source' => 'envelope',
                        'evidence' => $attachment->getKey(),
                    ])
                    : null,
            ])->values()->all(),
            'timestamps' => [
                'created_at' => $envelope->created_at?->toIso8601String(),
                'locked_at' => $envelope->locked_at?->toIso8601String(),
                'settled_at' => $envelope->settled_at?->toIso8601String(),
                'cancelled_at' => $envelope->cancelled_at?->toIso8601String(),
            ],
            'payload_exposed' => false,
        ];
    }

    protected function evidenceKind(string $name, mixed $value): string
    {
        if (in_array($name, ['selfie', 'signature', 'kyc_id_front', 'kyc_id_back'], true)) {
            return 'image';
        }

        if ($name === 'location') {
            return 'location';
        }

        if ($name === 'kyc' || str_starts_with($name, 'kyc_')) {
            return 'verification';
        }

        return 'text';
    }

    protected function safeEvidenceValue(string $name, mixed $value): ?string
    {
        if ($name === 'location' && is_array($value)) {
            $address = data_get($value, 'formatted_address');

            if (is_scalar($address) && trim((string) $address) !== '') {
                return Str::limit(trim((string) $address), 240);
            }

            $latitude = data_get($value, 'latitude');
            $longitude = data_get($value, 'longitude');

            return is_numeric($latitude) && is_numeric($longitude)
                ? sprintf('%.6f, %.6f', (float) $latitude, (float) $longitude)
                : 'Location captured';
        }

        if (! is_scalar($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        if ($normalized === '') {
            return null;
        }

        if ($name === 'mobile') {
            return $this->maskedMobile($normalized);
        }

        if ($name === 'email') {
            [$local, $domain] = array_pad(explode('@', $normalized, 2), 2, null);

            return $domain === null
                ? 'Redacted'
                : Str::substr($local, 0, 1).'•••@'.$domain;
        }

        return Str::limit($normalized, 240);
    }

    protected function decodeEvidenceValue(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE && is_array($decoded)
            ? $decoded
            : $value;
    }

    protected function toStatusArray(Voucher $voucher): array
    {
        $claimed = $this->isClaimed($voucher);
        $fullyClaimed = $this->isFullyClaimed($voucher);
        $amount = $this->amount($voucher);
        $approval = $this->approvalSummary($voucher);
        $status = $this->operationalStatus($voucher, $approval, $claimed, $fullyClaimed);

        return [
            'voucher_id' => $voucher->id,
            'code' => $voucher->code,
            'status' => $status->key,
            'display_status' => $status->key,
            'voucher_status' => $this->voucherStatusLabel($voucher),
            'operational_status' => $status->toArray(),
            'claimed' => $claimed,
            'fully_claimed' => $fullyClaimed,
            'remaining_balance' => $fullyClaimed ? 0.0 : $amount,
            'currency' => $this->currency($voucher),
        ];
    }

    protected function amount(Voucher $voucher): float
    {
        $amount = data_get($voucher, 'cash.amount');

        if ($amount instanceof Money) {
            return $amount->getAmount()->toFloat();
        }

        if (is_numeric($amount)) {
            return (float) $amount;
        }

        $instructionAmount = data_get($this->instructionsArray($voucher), 'cash.amount');

        if (is_numeric($instructionAmount)) {
            return (float) $instructionAmount;
        }

        return 0.0;
    }

    protected function currency(Voucher $voucher): string
    {
        $currency = data_get($voucher, 'cash.currency');

        if (is_string($currency) && $currency !== '') {
            return $currency;
        }

        $amount = data_get($voucher, 'cash.amount');

        if ($amount instanceof Money) {
            return $amount->getCurrency()->getCurrencyCode();
        }

        $instructionCurrency = data_get($this->instructionsArray($voucher), 'cash.currency');

        if (is_string($instructionCurrency) && $instructionCurrency !== '') {
            return $instructionCurrency;
        }

        return 'PHP';
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function redemptionSummary(Voucher $voucher): ?array
    {
        $claim = VoucherClaim::query()
            ->where('voucher_id', $voucher->getKey())
            ->latest('id')
            ->first();
        $reconciliation = DisbursementReconciliation::query()
            ->where('voucher_id', $voucher->getKey())
            ->latest('id')
            ->first();

        if (! $claim instanceof VoucherClaim && ! $reconciliation instanceof DisbursementReconciliation) {
            return null;
        }

        $revision = PayoutDestinationRevision::query()
            ->where('voucher_id', $voucher->getKey())
            ->latest('version')
            ->first();
        $amountMinor = ($reconciliation?->amount !== null
                ? (int) round((float) $reconciliation->amount * 100)
                : null)
            ?? $claim?->requested_amount_minor
            ?? $claim?->disbursed_amount_minor
            ?? data_get($voucher->metadata, 'treasury.pay_code_reservation.amount_minor');
        $requiresRecovery = data_get($voucher->metadata, 'disbursement.requires_recovery') === true;

        return [
            'status' => $reconciliation?->status ?? $claim?->status ?? 'redeemed',
            'claim_status' => $claim?->status ?? 'redeemed',
            'payout_status' => $reconciliation?->status,
            'amount_minor' => is_numeric($amountMinor) ? (int) $amountMinor : null,
            'currency' => $reconciliation?->currency ?? $claim?->currency ?? $this->currency($voucher),
            'provider' => $reconciliation?->provider,
            'settlement_rail' => $reconciliation?->settlement_rail,
            'bank_code' => $reconciliation?->bank_code ?? $claim?->bank_code,
            'account_number_masked' => $reconciliation?->account_number_masked
                ?? $claim?->account_number_masked,
            'provider_transaction_id' => $reconciliation?->provider_transaction_id,
            'rejection_reason' => $reconciliation?->error_message,
            'requires_recovery' => $requiresRecovery,
            'can_correct_destination' => $requiresRecovery
                && data_get($voucher->metadata, 'treasury.pay_code_reservation.status') === 'recovery_pending'
                && $claim?->status === 'payout_rejected',
            'destination_revision' => $revision instanceof PayoutDestinationRevision ? [
                'reference' => $revision->reference,
                'version' => $revision->version,
                'bank_code' => $revision->bank_code,
                'account_number_masked' => $revision->account_number_masked,
                'validation_status' => $revision->validation_status,
                'validation_message' => data_get($revision->validation_metadata, 'message'),
                'recorded_at' => $revision->recorded_at?->toIso8601String(),
            ] : null,
            'completed_at' => $reconciliation?->completed_at?->toIso8601String()
                ?? $claim?->completed_at?->toIso8601String(),
        ];
    }

    protected function issuerId(Voucher $voucher): ?int
    {
        $ownerKey = $voucher->owner?->getKey();

        return $ownerKey !== null ? (int) $ownerKey : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function approvalSummary(Voucher $voucher): ?array
    {
        $approval = ($this->approvalStatus ?? app(ClaimApprovalStatusResolver::class))
            ->resolve($voucher);

        if ($approval === null || ! $approval->otp_required) {
            return null;
        }

        return [
            'required' => true,
            'type' => 'otp',
            'provider' => $approval->provider,
            'reference_id' => $approval->reference_id,
            'message' => $approval->message,
            'action_url' => $this->approvalUrl($voucher),
        ];
    }

    protected function approvalUrl(Voucher $voucher): string
    {
        if (Route::has('x-change.pay-codes.approval')) {
            return route('x-change.pay-codes.approval', [
                'code' => $voucher->code,
            ]);
        }

        return '/x/pay-codes/'.$voucher->code.'/approval';
    }

    protected function voucherStatusLabel(Voucher $voucher): string
    {
        if ($voucher->state === VoucherState::CANCELLED) {
            return 'cancelled';
        }

        if ($voucher->isClosed()) {
            return 'closed';
        }

        if ($voucher->state === VoucherState::EXPIRED || $voucher->isExpired()) {
            return 'expired';
        }

        if ($this->isFullyClaimed($voucher)) {
            return 'redeemed';
        }

        return strtolower((string) $voucher->state->value);
    }

    /**
     * @param  array<string, mixed>|null  $approval
     */
    protected function operationalStatus(
        Voucher $voucher,
        ?array $approval,
        ?bool $claimed = null,
        ?bool $fullyClaimed = null,
    ): PayCodeOperationalStatusData {
        return $this->operationalStatusResolver()->resolve(
            voucher: $voucher,
            claimed: $claimed ?? $this->isClaimed($voucher),
            fullyClaimed: $fullyClaimed ?? $this->isFullyClaimed($voucher),
            approvalRequired: ($approval['required'] ?? false) === true,
        );
    }

    protected function operationalStatusResolver(): VoucherOperationalStatusResolverContract
    {
        return $this->operationalStatuses
            ?? app(VoucherOperationalStatusResolverContract::class);
    }

    protected function flowCapabilitiesResolver(): VoucherFlowCapabilityResolverContract
    {
        return $this->flowCapabilities
            ?? app(VoucherFlowCapabilityResolverContract::class);
    }

    protected function collectionProgressService(): VoucherCollectionProgressService
    {
        return $this->collectionProgress
            ?? app(VoucherCollectionProgressService::class);
    }

    protected function consumerStatusResolver(): VoucherConsumerStatusResolver
    {
        return $this->consumerStatuses
            ?? app(VoucherConsumerStatusResolver::class);
    }

    protected function isClaimed(Voucher $voucher): bool
    {
        return $voucher->redeemed_at !== null
            || $voucher->claims()->exists();
    }

    protected function isFullyClaimed(Voucher $voucher): bool
    {
        $slicePlan = app(VoucherSlicePlanProjection::class)->forVoucher($voucher);

        if ($slicePlan !== []) {
            return (int) data_get($slicePlan, 'consumed_minor', 0)
                >= (int) data_get($slicePlan, 'total_minor', 1);
        }

        if ($voucher->redeemed_at !== null) {
            return true;
        }

        $latestClaim = $voucher->claims()
            ->reorder()
            ->orderByDesc('claim_number')
            ->first();

        if ($latestClaim === null) {
            return false;
        }

        if ((bool) data_get($latestClaim->meta, 'fully_claimed') === true) {
            return true;
        }

        return $latestClaim->remaining_balance_minor !== null
            && (int) $latestClaim->remaining_balance_minor <= 0;
    }

    protected function namedSlices(): NamedVoucherSliceService
    {
        return $this->namedSlices ??= app(NamedVoucherSliceService::class);
    }

    protected function instructionsArray(Voucher $voucher): ?array
    {
        try {
            $instructions = $voucher->instructions;

            return $instructions ? $instructions->toArray() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function claimsArray(Voucher $voucher): array
    {
        $requiredCount = count(app(ClaimEvidenceRequirements::class)->forVoucher($voucher));

        return $voucher->claims()
            ->withCount('evidence')
            ->oldest('claim_number')
            ->get()
            ->map(fn ($claim) => [
                'id' => (int) $claim->getKey(),
                'claim_number' => $claim->claim_number,
                'claim_type' => $claim->claim_type,
                'settlement_mode' => $claim->settlement_mode,
                'status' => $claim->status,
                'requested_amount_minor' => $claim->requested_amount_minor,
                'disbursed_amount_minor' => $claim->disbursed_amount_minor,
                'remaining_balance_minor' => $claim->remaining_balance_minor,
                'currency' => $claim->currency,
                'claimer_mobile_masked' => $this->maskedMobile($claim->claimer_mobile),
                'bank_code' => $claim->bank_code,
                'account_number_masked' => $claim->account_number_masked,
                'reference' => $claim->reference,
                'attempted_at' => $claim->attempted_at?->toIso8601String(),
                'completed_at' => $claim->completed_at?->toIso8601String(),
                'failure_message' => $claim->failure_message,
                'evidence' => [
                    'required_count' => $requiredCount,
                    'captured_count' => (int) $claim->evidence_count,
                    'complete' => $requiredCount === 0
                        || (int) $claim->evidence_count >= $requiredCount,
                    'manifest_version' => data_get($claim->meta, 'evidence.manifest_version'),
                ],
            ])
            ->values()
            ->all();
    }
}
