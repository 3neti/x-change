<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Claim;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Actions\Claim\ResolveClaimExperience;
use LBHurtado\XChange\Contracts\ClaimApprovalWorkflowStoreContract;
use LBHurtado\XChange\Contracts\VoucherFlowCapabilityResolverContract;
use LBHurtado\XChange\Data\Claim\ClaimWorkflowInterpretationData;
use LBHurtado\XChange\Data\Claims\ClaimApprovalInitiationResultData;
use LBHurtado\XChange\Models\DisbursementReconciliation;
use LBHurtado\XChange\Models\VoucherClaim;
use LBHurtado\XChange\Services\Claim\ClaimWorkflowReadModelProjector;
use LBHurtado\XChange\Services\Claim\OnboardingSuccessActionResolver;
use LBHurtado\XChange\Services\Claim\VoucherRiderFallbackPolicy;
use LBHurtado\XChange\Services\Execution\CollectionPaymentCompletionExecutionDriver;
use LBHurtado\XChange\Services\Execution\DurableTreasuryPayout;
use LBHurtado\XChange\Services\Leads\CampaignDisplaySessions;
use LBHurtado\XChange\Services\Settlement\DemonstrationPolicySummary;
use LBHurtado\XChange\Services\SettlementRepaymentPolicy;
use LBHurtado\XChange\Services\VoucherCollectionProgressService;
use LBHurtado\XChange\Services\XRay\VoucherXRayProjectionBuilder;
use LBHurtado\XChange\Support\Claim\ClaimApprovalResumePayloadSession;
use LBHurtado\XChange\Support\Claim\ClaimDestinationReceipt;
use LBHurtado\XChange\Support\Claim\ClaimExperiencePayload;
use LBHurtado\XChange\Support\Claim\ClaimRiderHandoff;
use LBHurtado\XChange\Support\Claim\CompiledClaimResultSession;
use LBHurtado\XChange\Support\Claim\CompiledClaimSuccessPayload;
use LBHurtado\XChange\Support\Claim\CompletionClaimReceipt;
use LBHurtado\XChange\Support\Rider\XChangeRiderOutcomeResolver;
use LBHurtado\XChange\Support\Rider\XChangeRiderSubjectFactory;
use LBHurtado\XRider\Contracts\RiderExperienceResolverContract;
use Symfony\Component\HttpFoundation\Response;

class ClaimSuccessPageController
{
    public function __invoke(
        string $code,
        RiderExperienceResolverContract $riders,
        XChangeRiderSubjectFactory $subjects,
        XChangeRiderOutcomeResolver $outcomes,
        VoucherRiderFallbackPolicy $riderFallbacks,
        VoucherXRayProjectionBuilder $xray,
        OnboardingSuccessActionResolver $onboardingActions,
        ClaimWorkflowReadModelProjector $workflowReadModel,
        VoucherFlowCapabilityResolverContract $capabilities,
        VoucherCollectionProgressService $collectionProgress,
        Request $request,
        CampaignDisplaySessions $displays,
    ): InertiaResponse|Response {
        $voucher = Voucher::query()
            ->where('code', $code)
            ->firstOrFail();

        if (! $request->wantsJson() && config('x-change.payout_locality.submission_guard_enabled', false)) {
            $payload = app(ClaimApprovalResumePayloadSession::class)->get($voucher);
            $claimKey = data_get($payload, '_meta.idempotency_key');
            $approval = app(DurableTreasuryPayout::class)->approvalFor(
                $voucher, is_string($claimKey) ? $claimKey : null,
            );
            if (is_array($approval) && is_array($payload)) {
                $result = ClaimApprovalInitiationResultData::from([
                    'status' => 'approval_required', 'voucher_code' => (string) $voucher->code,
                    'requirements' => ['otp'], 'messages' => ['Payout OTP approval required.'],
                    'meta' => $approval['metadata'],
                ]);
                app(CompiledClaimResultSession::class)->put($result);
                app(ClaimApprovalWorkflowStoreContract::class)->put($voucher, [
                    'status' => 'pending', 'voucher_code' => (string) $voucher->code,
                    'payload' => $payload, 'approval' => $result->toArray(), 'created_at' => now()->toIso8601String(),
                ]);

                return redirect()->route('x-change.claim.approval', ['code' => $voucher->code]);
            }
        }

        $workflow = $workflowReadModel->project($voucher);

        if ($workflow->requiresAttention()) {
            return $this->attentionResponse($voucher, $workflow, $request);
        }

        $display = $displays->forPayer($voucher, $request);

        $claimExperience = ResolveClaimExperience::run($voucher)->toArray();
        $subject = $subjects->fromVoucher($voucher);
        $state = $outcomes->forVoucher($voucher);
        $instructions = $voucher->instructions?->toArray() ?? [];
        $successPresentation = $this->successPresentation($voucher, $xray);

        $unfulfilledSettlement = data_get($voucher->metadata, 'instructions.voucher_type') === 'settlement'
            && in_array(data_get($voucher->metadata, 'instructions.execution.driver', 'default'), ['default', null], true)
            && (float) data_get($voucher->metadata, 'instructions.cash.amount', 0) > 0
            && ! SettlementRepaymentPolicy::disbursed($voucher);
        if ($unfulfilledSettlement) {
            $result = app(CompiledClaimResultSession::class)->get();
            $status = data_get($result, 'voucher_code') === $voucher->code ? data_get($result, 'status') : null;
            $payout = DisbursementReconciliation::query()
                ->where('voucher_id', $voucher->getKey())->where('claim_type', '!=', 'value_flow')->latest('id')->first();
            if ($payout?->needs_review) {
                $status = 'blocked';
            } elseif (in_array($payout?->status, ['failed', 'rejected', 'cancelled'], true)) {
                $status = 'failed';
            }
            $successPresentation = [
                'state' => in_array($status, ['blocked', 'failed'], true) ? $status : 'pending',
                'suppress_legacy_rider' => true,
                'intent' => 'settlement.pending',
                'eyebrow' => 'Pay Code',
                'title' => match ($status) {
                    'blocked' => 'Settlement needs attention',
                    'failed' => 'Settlement could not be completed',
                    default => 'Settlement not completed',
                },
                'body' => 'The initial disbursement has not been accepted. Contact the issuer for assistance.',
                'source' => 'settlement_state',
            ];
        }

        $experience = ! ($successPresentation['suppress_legacy_rider'] ?? false) && $riderFallbacks->shouldResolve($instructions)
            ? $riders->resolve($subject, [
                'state' => $state->value,
                'rider' => data_get($instructions, 'rider', []),
                'meta' => [
                    'source' => 'x-change',
                    'route' => 'claim.success',
                ],
            ])
            : null;

        $props = [
            'paired_payment' => ! ($successPresentation['suppress_legacy_rider'] ?? false) && $display !== null && $capabilities->resolve($voucher)->can_collect
                && ! $collectionProgress->compute($voucher)->is_fully_collected,
            'voucher' => [
                'code' => (string) $voucher->code,
                'amount' => data_get($voucher, 'cash.amount'),
                'currency' => data_get($voucher, 'cash.currency'),
            ],
            'claimOutcome' => $unfulfilledSettlement ? 'accepted_pending' : $state->value,
            'claimWorkflowKey' => $workflow->workflow?->key,
            'sender_content_source' => $this->senderContentSource($instructions),
            'rider' => $experience?->toArray(),
            'redirectEndpoint' => null,
            'handoff_retry_url' => session()->get('claim_rider_handoff_failed')
                && app(ClaimRiderHandoff::class)->claim($voucher) !== null
                ? route('x-change.claim.redirect', ['code' => $voucher->code])
                : null,
            'claim_experience' => $claimExperience,
            'redirect' => [
                ...ClaimExperiencePayload::redirect($claimExperience),
                'show_countdown' => false,
            ],
            'compiled_claim_result' => app(CompiledClaimSuccessPayload::class)->pull(),
            'destination' => $this->destinationSnapshot($voucher),
            'success_presentation' => $successPresentation,
            'success_action' => $this->successAction(
                voucher: $voucher,
                successPresentation: $successPresentation,
                onboardingActions: $onboardingActions,
                capabilities: $capabilities,
                collectionProgress: $collectionProgress,
            ),
        ];

        if (request()->wantsJson()) {
            return response()->json($props)->withHeaders([
                'Cache-Control' => 'private, no-store',
                'Referrer-Policy' => 'no-referrer',
            ]);
        }

        if (($props['success_action']['intent'] ?? null) === 'demo_policy_summary'
            || filled(data_get($props, 'destination.account_number_full'))) {
            Inertia::encryptHistory();
        }
        $response = Inertia::render('x-change/claim/Success', $props)->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    private function attentionResponse(
        Voucher $voucher,
        ClaimWorkflowInterpretationData $workflow,
        Request $request,
    ): InertiaResponse|Response {
        $props = [
            'paired_payment' => false,
            'voucher' => [
                'code' => (string) $voucher->code,
                'amount' => data_get($voucher, 'cash.amount'),
                'currency' => data_get($voucher, 'cash.currency'),
            ],
            'claimOutcome' => null,
            'claimWorkflowKey' => null,
            'claim_workflow' => [
                'state' => $workflow->state->value,
                'key' => null,
                'attention' => [
                    'key' => $workflow->attention_key,
                    'label' => $workflow->attention_label,
                    'message' => $workflow->attention_message,
                ],
            ],
            'rider' => null,
            'redirectEndpoint' => null,
            'claim_experience' => null,
            'redirect' => [
                'show_countdown' => false,
                'owner' => null,
                'delay_seconds' => null,
            ],
            'compiled_claim_result' => null,
            'destination' => null,
            'success_presentation' => [
                'state' => $workflow->state->value,
                'suppress_legacy_rider' => true,
                'intent' => 'claim.journey-attention',
                'eyebrow' => 'Pay Code',
                'title' => $workflow->attention_label,
                'body' => $workflow->attention_message,
                'source' => 'workflow',
            ],
            'success_action' => null,
        ];
        $headers = [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ];

        if ($request->wantsJson()) {
            return response()->json($props)->withHeaders($headers);
        }

        $response = Inertia::render('x-change/claim/Success', $props)->toResponse($request);

        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>|null  $successPresentation
     * @return array<string, mixed>|null
     */
    private function successAction(
        Voucher $voucher,
        ?array $successPresentation,
        OnboardingSuccessActionResolver $onboardingActions,
        VoucherFlowCapabilityResolverContract $capabilities,
        VoucherCollectionProgressService $collectionProgress,
    ): ?array {
        if ($successPresentation['suppress_legacy_rider'] ?? false) {
            $outcome = ($successPresentation['state'] ?? null) === 'ready'
                ? app(CompletionClaimReceipt::class)->outcome($voucher) : null;
            $url = $outcome === null ? null : app(DemonstrationPolicySummary::class)->url($outcome);
            $summary = $outcome === null || $url === null
                ? null
                : app(DemonstrationPolicySummary::class)->present($outcome);

            return $url === null ? null : [
                'key' => 'x-change.claim-success.view-demo-policy',
                'label' => $summary['action_label'],
                'intent' => 'demo_policy_summary',
                'description' => $summary['action_description'],
                'enabled' => true,
                'target' => ['type' => 'url', 'url' => $url, 'method' => 'GET', 'redirectable' => false, 'external' => false],
                'source' => 'claim_result',
            ];
        }

        if ($successPresentation !== null) {
            $onboardingAction = $onboardingActions->resolve($successPresentation);

            if ($onboardingAction !== null) {
                return $onboardingAction;
            }
        }

        if (! $capabilities->resolve($voucher)->can_collect) {
            return null;
        }

        if ($collectionProgress->compute($voucher)->is_fully_collected) {
            return null;
        }

        return [
            'key' => 'x-change.claim-success.continue-to-payment',
            'label' => 'Continue to payment',
            'intent' => 'pay_code_payment',
            'description' => 'Open the payment page for this Pay Code.',
            'enabled' => true,
            'target' => [
                'type' => 'url',
                'url' => route('x-change.pay.show', ['code' => $voucher->code]),
                'method' => 'GET',
                'redirectable' => true,
                'external' => false,
            ],
            'source' => 'x-ray',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function destinationSnapshot(Voucher $voucher): ?array
    {
        $latestClaim = VoucherClaim::query()
            ->where('voucher_id', $voucher->getKey())
            ->latest('id')
            ->first();

        $destination = is_array($latestClaim?->meta) ? data_get($latestClaim->meta, 'destination') : null;

        if (is_array($destination) && $latestClaim) {
            $receipt = app(ClaimDestinationReceipt::class)->forClaim($voucher, $latestClaim);
            if ($receipt !== null) {
                $destination['account_number_full'] = $receipt['account'];
                $destination['claim_amount_minor'] = $receipt['amount_minor'];
                $destination['claim_currency'] = $receipt['currency'];
            }
        }

        return is_array($destination) && $destination !== [] ? $destination : null;
    }

    /** @param array<string, mixed> $instructions */
    private function senderContentSource(array $instructions): string
    {
        return filled(data_get($instructions, 'rider.message')) ? 'message' : 'none';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function successPresentation(Voucher $voucher, VoucherXRayProjectionBuilder $xray): ?array
    {
        if ($voucher->redeemed_at !== null
            && data_get($voucher->metadata, 'instructions.execution.driver') === CollectionPaymentCompletionExecutionDriver::Key) {
            $hasShirtPreferences = data_get($voucher->metadata, 'instructions.metadata.custom.collection_payment.shirt_claim') !== null;

            return [
                'state' => 'claimed',
                'suppress_legacy_rider' => true,
                'intent' => 'campaign.collection-payment-completion.v1',
                'title' => $hasShirtPreferences ? 'Details recorded' : 'Name recorded',
                'body' => $hasShirtPreferences
                    ? 'We saved the name and shirt preferences for this confirmed payment.'
                    : 'We saved the name for this confirmed payment.',
            ];
        }

        $projection = $xray->build($voucher);
        $success = data_get($projection, 'presentation.success');
        $intent = data_get($projection, 'presentation.intent');

        if (! is_array($success)) {
            $instructions = $voucher->instructions?->toArray();

            if (is_array($instructions) && $instructions !== []) {
                $projection = $xray->build($this->voucherSnapshot($voucher, $instructions), $voucher);
                $success = data_get($projection, 'presentation.success');
                $intent = data_get($projection, 'presentation.intent');
            }
        }

        if (! is_array($success)) {
            $metadata = $voucher->getAttribute('metadata');
            $instructions = data_get($metadata, 'instructions');

            if (is_array($instructions)) {
                $projection = $xray->build($this->voucherSnapshot($voucher, $instructions), $voucher);

                $success = data_get($projection, 'presentation.success');
                $intent = data_get($projection, 'presentation.intent');
            }
        }

        if (! is_array($success)) {
            return null;
        }

        $appName = trim((string) config('app.name', 'X-Change')) ?: 'X-Change';
        $titleTemplate = is_string($success['title_template'] ?? null)
            ? $success['title_template']
            : 'Welcome to {app_name}';

        return array_filter([
            ...$success,
            'intent' => is_string($intent) && $intent !== '' ? $intent : null,
            'app_name' => $appName,
            'title' => str_replace('{app_name}', $appName, $titleTemplate),
            'source' => 'x-ray',
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * @param  array<string, mixed>  $instructions
     */
    private function voucherSnapshot(Voucher $voucher, array $instructions): object
    {
        return (object) [
            'code' => (string) $voucher->code,
            'amount' => data_get($instructions, 'cash.amount', data_get($voucher, 'cash.amount')),
            'currency' => data_get($instructions, 'cash.currency', data_get($voucher, 'cash.currency', 'PHP')),
            'status' => data_get($voucher, 'status', 'issued'),
            'claimed' => (bool) data_get($voucher, 'claimed', false),
            'fully_claimed' => (bool) data_get($voucher, 'fully_claimed', false),
            'instructions' => $instructions,
            'metadata' => $voucher->getAttribute('metadata'),
        ];
    }
}
