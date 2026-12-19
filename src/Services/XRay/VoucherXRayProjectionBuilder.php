<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\XRay;

use BackedEnum;
use Composer\InstalledVersions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Contracts\VoucherFlowCapabilityResolverContract;
use LBHurtado\XChange\Data\Claim\ClaimWorkflowDescriptorData;
use LBHurtado\XChange\Data\Claim\ClaimWorkflowInterpretationData;
use LBHurtado\XChange\Models\DeferredOnboardingFunding;
use LBHurtado\XChange\Models\StoredValueHolderBinding;
use LBHurtado\XChange\Services\Claim\ClaimWorkflowReadModelProjector;
use LBHurtado\XChange\Services\Claim\CoverageCompletionSuccessPresentation;
use LBHurtado\XChange\Services\OnboardingVoucherInstructionPolicy;
use LBHurtado\XChange\Services\SettlementRepaymentPolicy;
use LBHurtado\XChange\Services\Slices\VoucherSlicePlanProjection;
use LBHurtado\XChange\Services\Stamp\StampProviderIdentity;
use LBHurtado\XChange\Services\VoucherCollectionOutcomeProjection;
use LBHurtado\XChange\Services\VoucherCollectionProgressService;

class VoucherXRayProjectionBuilder
{
    public function __construct(
        private readonly VoucherSlicePlanProjection $slicePlans,
        private readonly VoucherFlowCapabilityResolverContract $capabilities,
        private readonly VoucherCollectionProgressService $progress,
        private readonly ClaimWorkflowReadModelProjector $claimWorkflows,
        private readonly CoverageCompletionSuccessPresentation $coverageCompletionSuccess,
        private readonly StampProviderIdentity $providerIdentity,
        private readonly ClaimValueUseProjection $valueUse,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(mixed $voucher, ?Voucher $sliceSource = null): array
    {
        $instructions = (array) data_get($voucher, 'instructions', []);
        $sliceVoucher = $voucher instanceof Voucher ? $voucher : $sliceSource;
        $workflowInterpretation = $sliceVoucher instanceof Voucher
            ? $this->claimWorkflows->project($sliceVoucher)
            : null;
        $requiresAttention = $workflowInterpretation?->requiresAttention() === true;

        if ($requiresAttention) {
            $status = 'needs_attention';
        } elseif ($sliceVoucher instanceof Voucher && $this->isCampaignPayoutRecovery($sliceVoucher)) {
            $status = 'claimable';
        } else {
            $status = $this->xrayStatus(
                (string) data_get($voucher, 'status', 'unknown'),
                $sliceVoucher instanceof Voucher && $this->capabilities->canCollect($sliceVoucher)
                    ? $sliceVoucher
                    : $voucher,
            );
        }
        if ($status === 'partially_claimable'
            && $sliceVoucher instanceof Voucher
            && data_get($sliceVoucher->metadata, 'instructions.execution.driver') === 'stored_value'
            && ! StoredValueHolderBinding::query()
                ->where('voucher_id', $sliceVoucher->getKey())
                ->where('status', 'active')
                ->exists()) {
            $status = 'claimable';
        }
        $slicePlan = $sliceVoucher instanceof Voucher
            ? $this->slicePlans->forVoucher($sliceVoucher)
            : [];
        $flowCapabilities = $sliceVoucher instanceof Voucher
            ? $this->capabilities->resolve($sliceVoucher)
            : null;
        $collectionProgress = $sliceVoucher instanceof Voucher && $flowCapabilities?->can_collect === true
            ? $this->collectionProgress($sliceVoucher)
            : null;

        $presentation = $this->presentation(
            $voucher,
            $instructions,
            $status,
            $sliceVoucher,
            $workflowInterpretation,
        );
        $claimable = in_array($status, ['claimable', 'partially_claimable'], true)
            && $flowCapabilities?->can_disburse === true;
        $issuerName = $sliceVoucher instanceof Voucher
            ? trim((string) $sliceVoucher->owner?->getAttribute('name'))
            : '';
        $reservedProvider = $sliceVoucher instanceof Voucher
            ? data_get($sliceVoucher->metadata, 'treasury.pay_code_reservation.provider')
            : null;
        $provider = is_string($reservedProvider)
            ? $this->providerIdentity->resolve($reservedProvider)
            : null;
        $issuedAt = $sliceVoucher?->created_at?->toIso8601String();

        return [
            'status' => $status,
            'amount' => $this->formatAmount(
                data_get($voucher, 'amount'),
                (string) data_get($voucher, 'currency', 'PHP'),
            ),
            'issuer' => $issuerName !== '' ? $issuerName : null,
            'funding_source' => $provider !== null ? 'Pay Code reserve' : null,
            'provider' => $provider['name'] ?? null,
            'issued_at' => $issuedAt,
            'expires_at' => $sliceVoucher?->expires_at?->toIso8601String(),
            'reference' => $sliceVoucher?->code,
            'service_info' => $this->serviceInfo(),
            'requirements' => $this->requirements($instructions),
            'presentation' => $presentation,
            'claim_workflow' => $this->claimWorkflowProjection($workflowInterpretation),
            'collection_progress' => $collectionProgress,
            'slice_plan' => $slicePlan,
            'value_use' => $sliceVoucher instanceof Voucher
                ? $this->valueUse->forVoucher($sliceVoucher, $slicePlan)
                : null,
            'remaining_slices' => $sliceVoucher instanceof Voucher
                ? data_get($slicePlan, 'rows', [])
                : $this->remainingSlices($instructions),
            'redirect_url' => $requiresAttention ? null : data_get($instructions, 'rider.url'),
            'stages' => $requiresAttention ? [] : $this->stages($voucher, $instructions),
            'next_actions' => $requiresAttention
                ? []
                : $this->nextActions($status, (string) data_get($voucher, 'code', ''), $sliceVoucher),
            'allow' => [
                'amount' => $claimable,
                'value_use' => $claimable,
                'issuer' => $claimable && $issuerName !== '',
                'funding_source' => $claimable && $provider !== null,
                'provider' => $claimable && $provider !== null,
                'issued_at' => $claimable && $issuedAt !== null,
                'expires_at' => $claimable && $sliceVoucher?->expires_at !== null,
                'reference' => $claimable,
                'service_info' => $claimable,
                'remaining_slices' => $slicePlan !== [],
                'rider_preclaim' => ! $requiresAttention,
                'redirect_url' => false,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function serviceInfo(): array
    {
        $versions = [];

        if ((bool) config('x-change.claim.experience_ui.show_package_versions', false)) {
            foreach (['3neti/x-change' => 'x_change_version', '3neti/form-flow' => 'form_flow_version', '3neti/x-ray' => 'x_ray_version'] as $package => $key) {
                if (InstalledVersions::isInstalled($package)) {
                    $versions[$key] = InstalledVersions::getPrettyVersion($package);
                }
            }
        }

        return array_filter([
            'host_name' => config('app.name'),
            'host_version' => $versions !== [] ? config('app.version') : null,
            ...$versions,
            'publisher' => config('x-change.claim.experience_ui.system_info.publisher', '3neti'),
            'authors' => config('x-change.claim.experience_ui.system_info.authors', []),
            'contributors' => config('x-change.claim.experience_ui.system_info.contributors', []),
        ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }

    protected function xrayStatus(string $status, mixed $voucher): string
    {
        if ($voucher instanceof Voucher && $this->capabilities->canCollect($voucher)
            && ! $this->awaitsSettlementDisbursement($voucher)) {
            $progress = $this->progress->compute($voucher);
            $outcome = app(VoucherCollectionOutcomeProjection::class)->project($voucher, $progress);

            if ($outcome['outcome'] === 'paid') {
                if (data_get($voucher->metadata, 'instructions.metadata.custom.collection_payment.settlement') === true
                    && $voucher->canRedeem()
                    && filled(data_get($voucher->metadata, 'instructions.cash.validation.mobile'))) {
                    return 'claimable';
                }

                return 'paid';
            }

            if ($outcome['availability'] === 'expired') {
                return 'expired';
            }

            if ($outcome['availability'] === 'cancelled') {
                return 'hidden';
            }

            return $this->awaitsPatientAttestation($voucher) ? 'claimable' : 'payable';
        }

        if ($status === 'redeemed' || (bool) data_get($voucher, 'fully_claimed', false) === true) {
            return 'redeemed';
        }

        if ($status === 'expired') {
            return 'expired';
        }

        if ($status === 'cancelled') {
            return 'hidden';
        }

        if ((bool) data_get($voucher, 'claimed', false) === true) {
            return 'partially_claimable';
        }

        return 'claimable';
    }

    /**
     * @param  array<string, mixed>  $instructions
     * @return array{title: string, primary_action_label: string, confirmation_title?: string, confirmation_label?: string, subtitle?: string, eyebrow?: string, subject_label?: string, intent: string, source: string, success?: array<string, mixed>}
     */
    protected function presentation(
        mixed $voucher,
        array $instructions,
        string $status,
        ?Voucher $sliceVoucher = null,
        ?ClaimWorkflowInterpretationData $workflowInterpretation = null,
    ): array {
        if ($workflowInterpretation?->requiresAttention() === true) {
            return $this->attentionPresentation($workflowInterpretation);
        }

        $workflow = $workflowInterpretation?->workflow;

        if ($sliceVoucher instanceof Voucher && $workflow?->key === 'campaign.coverage-completion.v1') {
            return [
                ...$this->workflowPresentation($workflow),
                'success' => $this->coverageCompletionSuccess->forVoucher($sliceVoucher),
            ];
        }

        $default = $this->defaultPresentation($voucher, $instructions, $status, $sliceVoucher, $workflow);
        $override = $this->presentationOverride($instructions);

        if (data_get($instructions, 'metadata.custom.cockpit.template_key') === 'loan'
            && in_array($status, ['payable', 'paid'], true)) {
            return $default;
        }

        if ($override === []) {
            return $default;
        }

        return array_filter([
            ...$default,
            ...$override,
            'source' => 'instructions',
        ], static fn (mixed $value): bool => $value !== null && (! is_string($value) || trim($value) !== ''));
    }

    /**
     * @param  array<string, mixed>  $instructions
     * @return array<string, string>
     */
    protected function presentationOverride(array $instructions): array
    {
        $metadata = (array) data_get($instructions, 'metadata', []);
        $presentation = data_get($metadata, 'presentation.claim')
            ?? data_get($metadata, 'claim_presentation')
            ?? data_get($metadata, 'custom.claim_presentation')
            ?? data_get($metadata, 'custom.presentation.claim')
            ?? [];

        if (! is_array($presentation)) {
            return [];
        }

        return collect($presentation)
            ->only(['title', 'primary_action_label', 'confirmation_title', 'confirmation_label', 'subtitle', 'eyebrow', 'subject_label', 'intent'])
            ->filter(static fn (mixed $value): bool => is_string($value) && trim($value) !== '')
            ->map(static fn (string $value): string => trim($value))
            ->all();
    }

    /**
     * @param  array<string, mixed>  $instructions
     * @return array{title: string, primary_action_label: string, confirmation_title?: string, confirmation_label?: string, eyebrow: string, subject_label: string, intent: string, source: string, success?: array<string, mixed>}
     */
    protected function defaultPresentation(
        mixed $voucher,
        array $instructions,
        string $status,
        ?Voucher $sliceVoucher = null,
        ?ClaimWorkflowDescriptorData $workflow = null,
    ): array {
        if ($workflow?->key === OnboardingVoucherInstructionPolicy::WorkflowKey
            || $this->isOnboardingVoucher($voucher, $instructions, $sliceVoucher)) {
            return [
                'title' => $workflow?->title ?? 'Accept Invitation',
                'primary_action_label' => 'Continue',
                'confirmation_title' => $workflow?->confirmation_title ?? 'Review your details',
                'confirmation_label' => $workflow?->confirmation_label ?? 'Create my account',
                'eyebrow' => 'Invitation code',
                'subject_label' => 'Invitation code',
                'intent' => 'commissioning_invitation',
                'source' => 'flow_default',
                'success' => $this->onboardingSuccessPresentation($voucher, $instructions),
            ];
        }

        if ($status === 'claimable' && $sliceVoucher instanceof Voucher && $this->awaitsPatientAttestation($sliceVoucher)) {
            return [
                'title' => 'Patient Attestation',
                'primary_action_label' => 'Start attestation',
                'eyebrow' => 'Settlement code',
                'subject_label' => 'Pay Code',
                'intent' => 'claim',
                'source' => 'flow_default',
            ];
        }

        if ($status === 'payable') {
            return [
                'title' => 'Pay with Pay Code',
                'primary_action_label' => 'Pay now',
                'eyebrow' => 'Payment code',
                'subject_label' => 'Pay Code',
                'intent' => 'payable_collection',
                'source' => 'flow_default',
            ];
        }

        if ($workflow !== null) {
            return $this->workflowPresentation($workflow);
        }

        return [
            'title' => 'Claim Pay Code',
            'primary_action_label' => 'Start Claim',
            'eyebrow' => 'Pay Code',
            'subject_label' => 'Pay Code',
            'intent' => 'claim',
            'source' => 'fallback',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function workflowPresentation(ClaimWorkflowDescriptorData $workflow): array
    {
        return array_filter([
            'title' => $workflow->title,
            'primary_action_label' => 'Continue',
            'confirmation_title' => $workflow->confirmation_title,
            'confirmation_label' => $workflow->confirmation_label,
            'eyebrow' => 'Pay Code',
            'subject_label' => 'Pay Code',
            'intent' => $workflow->key,
            'source' => 'workflow',
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * @return array<string, mixed>
     */
    private function attentionPresentation(ClaimWorkflowInterpretationData $interpretation): array
    {
        return [
            'title' => $interpretation->attention_label,
            'primary_action_label' => 'Contact issuer',
            'subtitle' => $interpretation->attention_message,
            'eyebrow' => 'Pay Code',
            'subject_label' => 'Pay Code',
            'intent' => 'claim.journey-attention',
            'source' => 'workflow',
            'attention' => [
                'key' => $interpretation->attention_key,
                'label' => $interpretation->attention_label,
                'message' => $interpretation->attention_message,
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function claimWorkflowProjection(?ClaimWorkflowInterpretationData $interpretation): ?array
    {
        if ($interpretation === null) {
            return null;
        }

        return array_filter([
            'state' => $interpretation->state->value,
            'key' => $interpretation->workflow?->key,
            'attention' => $interpretation->requiresAttention() ? [
                'key' => $interpretation->attention_key,
                'label' => $interpretation->attention_label,
                'message' => $interpretation->attention_message,
            ] : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $instructions
     * @return array<string, mixed>
     */
    protected function onboardingSuccessPresentation(mixed $voucher, array $instructions): array
    {
        $role = $this->onboardingRole($voucher, $instructions);
        $accountLabel = $role === null ? 'account' : $role.' account';
        $amount = $this->onboardingAmount($voucher, $instructions);
        $currency = (string) (data_get($instructions, 'cash.currency')
            ?? data_get($voucher, 'currency')
            ?? 'PHP');
        $formattedAmount = $this->formatAmount($amount, $currency);
        $deferredFunding = $voucher instanceof Voucher
            ? DeferredOnboardingFunding::query()
                ->where('voucher_id', $voucher->getKey())
                ->where('status', 'pending_agreement')
                ->first()
            : null;

        return array_filter([
            'schema' => 'x-change.onboarding-success-presentation.v1',
            'eyebrow' => 'Welcome',
            'title_template' => 'Welcome to {app_name}',
            'account_label' => $accountLabel,
            'account_message' => 'Your '.$accountLabel.' is ready.',
            'body' => $deferredFunding instanceof DeferredOnboardingFunding
                ? 'Your account is ready. Accept the Beta End User Agreement to activate the reserved Client Funds.'
                : $this->onboardingSuccessBody($role),
            'receipt_label' => 'Invitation accepted',
            'receipt_code' => (string) data_get($voucher, 'code', ''),
            'funds' => $formattedAmount === null ? null : [
                'label' => $deferredFunding instanceof DeferredOnboardingFunding
                    ? 'Reserved onboarding funds'
                    : 'Client Funds',
                'amount' => $formattedAmount,
                'text' => $deferredFunding instanceof DeferredOnboardingFunding
                    ? $formattedAmount.' reserved until agreement acceptance'
                    : $formattedAmount.' available for instructions',
            ],
            'primary_action_intent' => 'enter_workspace',
            'primary_action_role' => $role,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * @param  array<string, mixed>  $instructions
     */
    protected function onboardingRole(mixed $voucher, array $instructions): ?string
    {
        $role = data_get($instructions, 'metadata.custom.x_payout_commissioning.role')
            ?? data_get($voucher, 'metadata.instructions.metadata.custom.x_payout_commissioning.role');

        return match (strtolower((string) $role)) {
            'maker' => 'Maker',
            'checker' => 'Checker',
            default => null,
        };
    }

    protected function onboardingAmount(mixed $voucher, array $instructions): ?float
    {
        $amount = data_get($instructions, 'cash.amount')
            ?? data_get($voucher, 'cash.amount')
            ?? data_get($voucher, 'amount');

        if (! is_numeric($amount) || (float) $amount <= 0.0) {
            return null;
        }

        return (float) $amount;
    }

    protected function onboardingSuccessBody(?string $role): string
    {
        return match ($role) {
            'Maker' => 'You can now prepare Pay Codes and submit payout work for checker approval.',
            'Checker' => 'You can now review payout work and monitor completed instructions.',
            default => 'You can now use your account workspace and manage account funding activity.',
        };
    }

    /**
     * @param  array<string, mixed>  $instructions
     */
    protected function isOnboardingVoucher(mixed $voucher, array $instructions, ?Voucher $sliceVoucher = null): bool
    {
        $driver = data_get($instructions, 'execution.driver')
            ?? data_get($voucher, 'metadata.instructions.execution.driver')
            ?? ($sliceVoucher instanceof Voucher
                ? data_get($sliceVoucher->getAttribute('metadata'), 'instructions.execution.driver')
                : null);

        return (bool) data_get($instructions, 'onboarding', false) === true
            || $driver === OnboardingVoucherInstructionPolicy::ExecutionDriver;
    }

    private function isCampaignPayoutRecovery(Voucher $voucher): bool
    {
        $metadata = $voucher->getAttribute('metadata');

        return data_get($metadata, 'instructions.metadata.custom.campaign.claim_activation') === 'provider_rejection'
            && data_get($metadata, 'treasury.pay_code_reservation.status') === 'recovery_pending';
    }

    protected function formatAmount(mixed $amount, string $currency): ?string
    {
        if (! is_numeric($amount)) {
            return null;
        }

        return new \NumberFormatter('en_PH', \NumberFormatter::CURRENCY)
            ->formatCurrency((float) $amount, $currency) ?: null;
    }

    /**
     * @param  array<string, mixed>  $instructions
     * @return array<int, array<string, mixed>>
     */
    protected function requirements(array $instructions): array
    {
        $fields = Arr::wrap(data_get($instructions, 'inputs.fields', []));
        $requirements = collect($fields)
            ->map(fn (mixed $field): ?string => $this->fieldKey($field))
            ->filter(fn (?string $field): bool => is_string($field) && $field !== '')
            ->map(fn (string $field): array => [
                'key' => $field,
                'label' => $this->label($field),
                'required' => true,
                'description' => $this->description($field),
            ])
            ->values()
            ->all();

        $validation = (array) data_get($instructions, 'cash.validation', []);

        if (filled(data_get($validation, 'secret'))) {
            $requirements[] = [
                'key' => 'secret',
                'label' => 'Secret / PIN',
                'required' => true,
                'description' => 'A matching issuer-provided secret is required.',
            ];
        }

        if (filled(data_get($validation, 'mobile'))) {
            $requirements[] = [
                'key' => 'assigned_mobile',
                'label' => 'Assigned mobile number',
                'required' => true,
                'description' => 'Only the assigned mobile number can claim this Pay Code.',
            ];
        }

        return $requirements;
    }

    /**
     * @param  array<string, mixed>  $instructions
     * @return array<int, array<string, mixed>>
     */
    protected function remainingSlices(array $instructions): array
    {
        $slices = Arr::wrap(data_get($instructions, 'metadata.slices', data_get($instructions, 'cash.slices', [])));

        return collect($slices)
            ->filter(fn (mixed $slice): bool => is_array($slice))
            ->map(fn (array $slice, int $index): array => [
                'id' => (string) ($slice['id'] ?? 'slice_'.($index + 1)),
                'label' => (string) ($slice['description'] ?? 'Slice '.($index + 1)),
                'amount' => $this->formatAmount($slice['amount'] ?? null, (string) data_get($instructions, 'cash.currency', 'PHP')),
                'claim_on' => $slice['claim_on'] ?? null,
                'claim_by' => $slice['claim_by'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $instructions
     * @return array<int, array<string, mixed>>
     */
    protected function stages(mixed $voucher, array $instructions): array
    {
        $stages = data_get($voucher, 'rider.stages.stages');

        if (is_array($stages) && $stages !== []) {
            return $stages;
        }

        $message = data_get($instructions, 'rider.message');

        if (! is_string($message) || trim($message) === '') {
            return [];
        }

        return [[
            'type' => 'message',
            'payload' => [
                'message' => $message,
            ],
        ]];
    }

    /**
     * @return array<int, array<string, string>>
     */
    protected function nextActions(string $status, string $code, ?Voucher $voucher = null): array
    {
        if (
            $voucher instanceof Voucher
            && $this->capabilities->canCollect($voucher)
            && ! $this->awaitsSettlementDisbursement($voucher)
            && ! $this->awaitsPatientAttestation($voucher)
            && ! $this->progress->compute($voucher)->is_fully_collected
        ) {
            return [[
                'key' => 'pay',
                'label' => 'Pay now',
                'url' => Route::has('x-change.pay.show')
                    ? route('x-change.pay.show', ['code' => $code], false)
                    : '/x/pay/'.rawurlencode($code),
            ]];
        }

        if ($status !== 'claimable' && $status !== 'partially_claimable') {
            return [];
        }

        return [[
            'key' => 'claim',
            'label' => 'Start claim',
            'url' => '/x/claim?code='.rawurlencode($code),
        ]];
    }

    private function awaitsPatientAttestation(Voucher $voucher): bool
    {
        return data_get($voucher->metadata, 'instructions.execution.schema') === 'voucher.execution.v2'
            && data_get($voucher->metadata, 'instructions.execution.settlement.driver') === 'philhealth-bst'
            && is_array(data_get($voucher->metadata, 'instructions.execution.events.attest'))
            && is_array(data_get($voucher->metadata, 'instructions.execution.events.review'))
            && ! data_get($voucher->metadata, 'settlement_envelope.attestation.claim_id');
    }

    private function awaitsSettlementDisbursement(Voucher $voucher): bool
    {
        return SettlementRepaymentPolicy::forVoucher($voucher)
            && ! SettlementRepaymentPolicy::disbursed($voucher);
    }

    protected function fieldKey(mixed $field): ?string
    {
        if ($field instanceof BackedEnum) {
            return is_string($field->value) ? $field->value : null;
        }

        if (is_string($field)) {
            return trim($field);
        }

        return null;
    }

    protected function label(string $field): string
    {
        return str($field)->replace('_', ' ')->title()->toString();
    }

    protected function description(string $field): ?string
    {
        return match ($field) {
            'mobile' => 'Mobile number is required for claim verification.',
            'bank_account', 'bank_code', 'account_number' => 'Bank account details are required for payout.',
            'kyc' => 'Identity verification is required before claim completion.',
            'otp' => 'One-time password verification is required.',
            'location' => 'Location capture is required by the issuer.',
            'selfie' => 'Selfie capture is required by the issuer.',
            'signature' => 'Signature capture is required by the issuer.',
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function collectionProgress(Voucher $voucher): array
    {
        $progress = $this->progress->compute($voucher);

        return [
            'currency' => $progress->currency,
            'target_amount_minor' => $progress->target_amount_minor,
            'collected_total_minor' => $progress->collected_total_minor,
            'remaining_to_collect_minor' => $progress->remaining_to_collect_minor,
            'overpaid_amount_minor' => $progress->overpaid_amount_minor,
            'is_fully_collected' => $progress->is_fully_collected,
            'is_overpaid' => $progress->is_overpaid,
            'target_amount' => $progress->targetAmount(),
            'collected_total' => $progress->collectedTotal(),
            'remaining' => $progress->remaining(),
        ];
    }
}
