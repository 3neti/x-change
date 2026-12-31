<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Claim;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Actions\Claim\ResolveClaimExperience;
use LBHurtado\XChange\Actions\Claim\ValidateCompiledClaimVoucher;
use LBHurtado\XChange\Contracts\Claim\ClaimSurfaceResolverContract;
use LBHurtado\XChange\Contracts\ClaimShareCardUrlResolverContract;
use LBHurtado\XChange\Contracts\ClaimShareMetadataResolverContract;
use LBHurtado\XChange\Contracts\ClaimWorkflowResolverContract;
use LBHurtado\XChange\Contracts\VoucherFlowCapabilityResolverContract;
use LBHurtado\XChange\Data\Claim\ClaimSurfaceData;
use LBHurtado\XChange\Enums\ClaimAuthenticationMode;
use LBHurtado\XChange\Http\Responses\ClaimEntryResponseFactory;
use LBHurtado\XChange\Services\Payment\PaymentReceiptReadModel;
use LBHurtado\XChange\Services\Settlement\ParticipantDocumentSession;
use LBHurtado\XChange\Services\SettlementRepaymentPolicy;
use LBHurtado\XChange\Services\VoucherCollectionProgressService;
use LBHurtado\XChange\Support\Claim\ClaimAuthenticationIntent;

class ClaimPageController extends Controller
{
    public function __invoke(
        Request $request,
        string $code,
        ValidateCompiledClaimVoucher $validator,
        VoucherFlowCapabilityResolverContract $capabilities,
        VoucherCollectionProgressService $collectionProgress,
        ClaimWorkflowResolverContract $workflows,
        ClaimAuthenticationIntent $loginIntent,
        ClaimShareMetadataResolverContract $shareMetadata,
        ClaimShareCardUrlResolverContract $shareCardUrls,
        ClaimEntryResponseFactory $responses,
        ClaimSurfaceResolverContract $claimSurfaces,
        PaymentReceiptReadModel $receipts,
    ): Response|RedirectResponse {
        $code = strtoupper(trim($code));
        $voucher = Voucher::query()->where('code', $code)->first();

        if (! $voucher instanceof Voucher) {
            return $responses->error(
                message: 'Invalid Pay Code.',
                code: $code,
            );
        }

        if ($voucher->isLocked() && filled(data_get($voucher->metadata, 'treasury.pending_escrow_reference'))) {
            return $responses->error(message: $validator->handle($voucher), code: $code);
        }

        if (data_get($voucher->metadata, 'instructions.execution.schema') === 'voucher.execution.v2'
            && data_get($voucher->metadata, 'instructions.execution.settlement.driver') === 'philhealth-bst'
            && is_array(data_get($voucher->metadata, 'instructions.execution.events.review'))
            && data_get($voucher->metadata, 'settlement_envelope.attestation.claim_id')) {
            if ($request->user() !== null && Gate::forUser($request->user())->allows('x-change.settlement.verify-amount', $voucher)) {
                return redirect()->route('x-change.claim.settlement-review.show', ['code' => $code]);
            }

            return Inertia::render('x-change/claim/SettlementWaiting', [
                'code' => $code,
                'reviewed' => is_array(data_get($voucher->metadata, 'settlement_envelope.amount_review')),
                'paid' => $collectionProgress->compute($voucher)->is_fully_collected,
            ]);
        }

        $flowCapabilities = $capabilities->resolve($voucher);
        if (SettlementRepaymentPolicy::forVoucher($voucher)
            && SettlementRepaymentPolicy::disbursed($voucher)) {
            return redirect()->route('x-change.pay.show', ['code' => $voucher->code]);
        }

        if (! $flowCapabilities->can_disburse) {
            if ($flowCapabilities->can_collect) {
                $collection = $collectionProgress->compute($voucher);

                return $responses->paymentHandoff(
                    code: $code,
                    paymentUrl: route('x-change.pay.show', ['code' => $code]),
                    isFullyCollected: $collection->is_fully_collected,
                    receiptSummary: $collection->is_fully_collected
                        ? $receipts->summaryForVoucher($voucher, $collection->currency)
                        : null,
                );
            }

            return $responses->error(
                message: 'This Pay Code accepts payment and cannot be claimed.',
                code: $code,
            );
        }

        $workflow = $workflows->resolve($voucher);

        if (
            $this->requiresAuthentication($workflow->key, $workflow->authentication_mode)
            && $request->user() === null
        ) {
            $loginIntent->remember($request, $code, $workflow);

            return redirect()->route('x-change.claim.authorization-required', ['code' => $code]);
        }

        if ($workflow->authentication_mode === ClaimAuthenticationMode::AuthenticatedOfficer) {
            $authenticatedMobile = $request->user()?->getAttribute('mobile');

            if (! is_string($authenticatedMobile) || trim($authenticatedMobile) === '') {
                return $responses->error(
                    message: 'Your authenticated officer profile needs a verified mobile number before it can authorize a campaign.',
                    code: $code,
                );
            }
        }

        // Viewer-aware claim surface: this is the only place that decides
        // what this specific visitor is allowed to see. An issuer opening
        // their own already-claimed Pay Code always gets the issuer
        // console, bypassing the redeemer-oriented voucher validator
        // entirely (a claimed/terminal voucher is exactly what they came to
        // review). Every other viewer still goes through the existing
        // validator; the calm outcome panel (instead of the old hard error
        // page) is only used once we've confirmed via the same operational
        // status resolver that the voucher's state is genuinely terminal --
        // any other validator rejection keeps the pre-existing error page.
        $surface = $claimSurfaces->resolve($voucher, $request->user());

        if ($surface->visibility === 'issuer_console') {
            return $this->renderEntry($responses, $shareMetadata, $shareCardUrls, $voucher, $code, $surface);
        }

        $message = $validator->handle($voucher);

        if ($message !== null) {
            if ($surface->state->terminal) {
                return $this->renderEntry($responses, $shareMetadata, $shareCardUrls, $voucher, $code, $surface);
            }

            return $responses->error(
                message: $message,
                code: $code,
            );
        }

        app(ParticipantDocumentSession::class)->grant($request, $voucher, 'claimant');

        return $this->renderEntry($responses, $shareMetadata, $shareCardUrls, $voucher, $code, $surface, $this->claimDocuments($request, $voucher));
    }

    private function requiresAuthentication(
        string $workflowKey,
        ClaimAuthenticationMode $authenticationMode,
    ): bool {
        return $authenticationMode === ClaimAuthenticationMode::AuthenticatedOfficer
            || $workflowKey === 'account-funding.v1';
    }

    private function renderEntry(
        ClaimEntryResponseFactory $responses,
        ClaimShareMetadataResolverContract $shareMetadata,
        ClaimShareCardUrlResolverContract $shareCardUrls,
        Voucher $voucher,
        string $code,
        ClaimSurfaceData $surface,
        ?array $claimDocuments = null,
    ): Response {
        return $responses->render(
            initialCode: $code,
            claimExperience: in_array($surface->state->key, ['cancelled', 'expired'], true)
                ? null
                : ResolveClaimExperience::run($voucher)->toArray(),
            provisioningRequirement: null,
            shareMetadata: $shareMetadata->resolve(
                $voucher,
                route('x-change.claim.show', ['code' => $voucher->code]),
                $shareCardUrls->resolve($voucher),
            ),
            claimSurface: $surface,
            claimDocuments: $claimDocuments,
        );
    }

    private function claimDocuments(Request $request, Voucher $voucher): ?array
    {
        $sessions = app(ParticipantDocumentSession::class);
        $items = collect((array) data_get($voucher->metadata, 'instructions.execution.document_requirements', []))
            ->filter(fn ($item) => is_array($item) && ($item['contributor'] ?? null) === 'claimant'
                && is_string($item['type'] ?? null) && is_string($item['timing'] ?? null) && is_bool($item['requires_acceptance'] ?? null)
                && $sessions->allows($request, $voucher, 'claimant', $item['type']))
            ->map(fn ($item) => ['type' => $item['type'], 'timing' => $item['timing'], 'requires_acceptance' => $item['requires_acceptance']])
            ->values()->all();
        if ($items === []) {
            return null;
        }
        $fingerprint = $sessions->fingerprint($request, $voucher, 'claimant');
        $attachments = $voucher->envelope()->first()?->attachments()->orderByDesc('id')->get() ?? collect();
        foreach ($items as &$item) {
            $own = $attachments->first(fn ($document) => $document->doc_type === $item['type']
                && data_get($document->metadata, 'contributor_role') === 'claimant'
                && is_string($fingerprint) && data_get($document->metadata, 'participant_session_hash') === $fingerprint);
            $item['status'] = $own?->review_status;
        }
        unset($item);

        return ['requirements' => $items, 'upload_url' => route('x-change.claim.documents.store', ['code' => $voucher->code])];
    }
}
