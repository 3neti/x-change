<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Actions\Cockpit\RememberRiderLibraryUsage;
use LBHurtado\XChange\Actions\Funding\PrepareOnDemandPayCodeIssuance;
use LBHurtado\XChange\Actions\IssuanceBatch\CreateIssuanceBatch;
use LBHurtado\XChange\Actions\IssuanceBatch\PrepareIssuanceBatchFunding;
use LBHurtado\XChange\Actions\PayCode\EstimatePayCodeCost;
use LBHurtado\XChange\Actions\PayCode\GeneratePayCode;
use LBHurtado\XChange\Contracts\ClaimShareCardUrlResolverContract;
use LBHurtado\XChange\Contracts\CockpitIssuanceDraftCompilerContract;
use LBHurtado\XChange\Contracts\CockpitIssuanceDraftValidatorContract;
use LBHurtado\XChange\Contracts\CockpitQuickGenerateDraftFactoryContract;
use LBHurtado\XChange\Contracts\ProviderRuntimeSettingsResolverContract;
use LBHurtado\XChange\Data\Cockpit\CockpitIssuanceDraftValidationResultData;
use LBHurtado\XChange\Data\Cockpit\CockpitOperatorIssuanceActivityItemData;
use LBHurtado\XChange\Data\PayCode\GeneratePayCodeResultData;
use LBHurtado\XChange\Data\PricingEstimateData;
use LBHurtado\XChange\Enums\OnDemandIssuanceFundingBasis;
use LBHurtado\XChange\Exceptions\OnDemandFundingInstructionsUnavailable;
use LBHurtado\XChange\Http\Requests\GeneratePayCodeRequest;
use LBHurtado\XChange\Jobs\Reserve\AdvanceReserveIssuanceJob;
use LBHurtado\XChange\Models\FundingDestinationPreference;
use LBHurtado\XChange\Models\IssuanceBatch;
use LBHurtado\XChange\Services\BuildBalanceOverview;
use LBHurtado\XChange\Services\Checkout\CheckoutLifecycle;
use LBHurtado\XChange\Services\Checkout\PublicCheckoutDraftAccess;
use LBHurtado\XChange\Services\Cockpit\CockpitOperatorIssuanceActivityHandoffPipeline;
use LBHurtado\XChange\Services\Cockpit\CockpitPosSaleReferenceService;
use LBHurtado\XChange\Services\Cockpit\CompileCockpitQuickGenerateClaimPolicy;
use LBHurtado\XChange\Services\Cockpit\OnDemandIssuanceFundingOrderPresenter;
use LBHurtado\XChange\Services\Cockpit\QuickGenerateLastInstructionsStore;
use LBHurtado\XChange\Services\Cockpit\SettlementAttestationDraftProjection;
use LBHurtado\XChange\Services\Configuration\ApplicationJourneyInstructionGuard;
use LBHurtado\XChange\Services\Funding\OnDemandIssuanceFundingPolicy;
use LBHurtado\XChange\Services\Funding\OnDemandIssuanceFundingRequirement;
use LBHurtado\XChange\Services\IdempotencyService;
use LBHurtado\XChange\Services\PublicIssuance\PublicIssuanceInstructionPolicy;
use LBHurtado\XChange\Services\PublicIssuance\PublicIssuanceOrderAccess;
use LBHurtado\XChange\Services\PublicIssuance\PublicIssuanceTurnstileVerifier;
use LBHurtado\XChange\Services\QrArtifactFactory;
use LBHurtado\XChange\Services\Reserve\ImmediateReserveSubmission;
use LBHurtado\XChange\Services\Reserve\PrepareReserveBackedIssuance;
use LBHurtado\XChange\Services\Reserve\ReserveIssuanceStatusPresenter;
use LBHurtado\XChange\Services\Settlement\IssuerInvoiceDrafts;
use Throwable;

class CockpitQuickGenerateMutationRouteShellController extends Controller
{
    public function __construct(
        private readonly QrArtifactFactory $qrArtifacts,
        private readonly ClaimShareCardUrlResolverContract $shareCardUrls,
        private readonly CockpitPosSaleReferenceService $posSaleReferences,
    ) {}

    public function __invoke(
        GeneratePayCodeRequest $request,
        GeneratePayCode $generatePayCode,
        IdempotencyService $idempotency,
        CockpitOperatorIssuanceActivityHandoffPipeline $operatorIssuanceActivityHandoffPipeline,
        CockpitQuickGenerateDraftFactoryContract $quickGenerateDraftFactory,
        CockpitIssuanceDraftValidatorContract $draftValidator,
        CockpitIssuanceDraftCompilerContract $draftCompiler,
        EstimatePayCodeCost $estimatePayCodeCost,
        BuildBalanceOverview $balanceOverview,
        OnDemandIssuanceFundingPolicy $onDemandFunding,
        OnDemandIssuanceFundingRequirement $onDemandFundingRequirement,
        PrepareOnDemandPayCodeIssuance $prepareOnDemandIssuance,
        CreateIssuanceBatch $createIssuanceBatch,
        PrepareIssuanceBatchFunding $prepareIssuanceBatchFunding,
        OnDemandIssuanceFundingOrderPresenter $onDemandFundingPresenter,
        CompileCockpitQuickGenerateClaimPolicy $claimPolicy,
        QuickGenerateLastInstructionsStore $lastInstructions,
        RememberRiderLibraryUsage $rememberRiderLibraryUsage,
        PublicIssuanceOrderAccess $publicOrderAccess,
        PublicIssuanceInstructionPolicy $publicIssuancePolicy,
        PublicIssuanceTurnstileVerifier $turnstile,
        CheckoutLifecycle $checkouts,
        PublicCheckoutDraftAccess $checkoutDrafts,
        ApplicationJourneyInstructionGuard $journeyInstructions,
    ): JsonResponse {
        $publicAutoGenerate = $request->attributes->get('x_change_public_auto_generate') === true;

        if ($publicAutoGenerate && ($activeOrder = $publicOrderAccess->active($request)) !== null) {
            return response()->json(
                $onDemandFundingPresenter->present(
                    $activeOrder['order'],
                    $activeOrder['token'],
                    true,
                ),
                202,
            );
        }
        if ($publicAutoGenerate) {
            $turnstile->verify($request);
        }
        $payload = $this->posSaleReferences->sanitizeBrowserPayload($request->validated());
        $payload = $this->normalizePayloadForIssuance($payload);
        $payload = $journeyInstructions->validateAndCompile($payload, $publicAutoGenerate);

        if ($publicAutoGenerate) {
            $publicIssuancePolicy->assertAllowed($payload, allowCommissionedStoredValue: true);
        }

        $validatedPayload = $payload;
        $key = $idempotency->extractKey($request);
        $correlationId = $request->header((string) config('x-change.api.correlation.header', 'X-Correlation-ID'));
        $issuerId = $this->actorIdentifier($request->user());

        $projection = app(SettlementAttestationDraftProjection::class);
        $draft = $quickGenerateDraftFactory->fromPayload(
            $projection->forDraft($payload),
            idempotencyKey: $key,
            correlationId: is_string($correlationId) ? $correlationId : null,
        );
        $this->ensureDraftIsValid($draftValidator->validate($draft));

        $payload = $projection->restore(array_replace_recursive($validatedPayload, $draftCompiler->compile($draft)), $validatedPayload);
        $payload = $claimPolicy->handle($payload);
        $payload['_meta'] = [
            'idempotency_key' => $key,
            'correlation_id' => is_string($correlationId) ? $correlationId : null,
            'source' => $publicAutoGenerate
                ? 'public.auto-generate'
                : 'cockpit.quick-generate',
        ];

        if ($issuerId !== null) {
            data_set($payload, 'metadata.issuer_id', (string) $issuerId);
        }

        $payload = $this->posSaleReferences->sanitizeBrowserPayload($payload);
        $idempotencyPayload = $payload;

        if (is_string($key)) {
            $recalled = $idempotency->recallOrValidate($key, $idempotencyPayload);

            if (is_array($recalled)) {
                data_set($recalled, 'idempotency.replayed', true);
                data_set($recalled, 'status', 'replayed');
                $this->rememberLastInstructions(
                    $request,
                    $validatedPayload,
                    $lastInstructions,
                );

                return response()->json($recalled, 200);
            }
        }

        $payload = $this->posSaleReferences->attachCanonicalReference($payload);

        $invoiceDraft = data_get($payload, 'issuer_invoice_draft');
        $invoiceDrafts = data_get($payload, 'issuer_invoice_drafts', []);
        $documents = data_get($payload, 'payment_details.documents', []);
        $philhealth = data_get($payload, 'execution.driver') === 'settlement_envelope'
            && data_get($payload, 'execution.settlement.driver') === 'philhealth-bst';
        if ($invoiceDrafts !== [] || $documents !== []) {
            if ($publicAutoGenerate || ! $request->user() instanceof Model || ! is_string($key) || trim($key) === ''
                || ! in_array(data_get($payload, 'voucher_type'), ['payable', 'settlement'], true)
                || data_get($payload, 'execution.schema') !== 'voucher.execution.v2'
                || (int) data_get($payload, 'count', 1) !== 1 || is_string($invoiceDraft)
                || ! is_array($invoiceDrafts) || ! is_array($documents) || count($invoiceDrafts) !== count($documents)) {
                throw ValidationException::withMessages(['issuer_invoice_drafts' => 'Documents require one authenticated v2 Collect or Settle order.']);
            }
            DB::transaction(function () use ($request, $invoiceDrafts, $documents, $key, $philhealth): void {
                $drafts = app(IssuerInvoiceDrafts::class);
                foreach ($invoiceDrafts as $index => $reference) {
                    if ($drafts->documentId($request->user(), $reference) !== data_get($documents, $index.'.id')) {
                        throw ValidationException::withMessages(['issuer_invoice_drafts' => 'A document does not match its upload.']);
                    }
                    $drafts->assertAllowed($request->user(), $reference, $philhealth);
                    $drafts->bind($request->user(), $reference, $key);
                }
            });
        }
        if (is_string($invoiceDraft)) {
            if ($publicAutoGenerate || ! $request->user() instanceof Model || ! is_string($key) || trim($key) === ''
                || ! in_array(data_get($payload, 'voucher_type'), ['payable', 'settlement'], true)
                || (int) data_get($payload, 'count', 1) !== 1) {
                throw ValidationException::withMessages(['issuer_invoice_draft' => 'An invoice requires a single authenticated Collect or Settle order.']);
            }
            app(IssuerInvoiceDrafts::class)->assertAllowed($request->user(), $invoiceDraft, $philhealth);
            app(IssuerInvoiceDrafts::class)->bind($request->user(), $invoiceDraft, $key);
        }

        if (! $publicAutoGenerate && ! (bool) config('x-change.reserve_transfer.enabled', false)
            && $request->user() instanceof Model
            && app(ProviderRuntimeSettingsResolverContract::class)->provider() === 'netbank'
            && ! in_array(data_get($payload, 'voucher_type'), ['payable', 'settlement'], true)
            && FundingDestinationPreference::query()->whereMorphedTo('owner', $request->user())
                ->where('provider_code', 'netbank')->where('mode', 'dedicated')->exists()) {
            throw ValidationException::withMessages(['submission' => ['Issuance from the selected account is not yet available.']]);
        }

        $pricingPreflight = $this->pricingPreflight($payload, $estimatePayCodeCost);
        $fundingPreflight = $this->fundingPreflight($request, $balanceOverview);

        if ($onDemandFunding->enabled() || $publicAutoGenerate) {
            $operator = $request->user();

            if (! $operator instanceof Model || ! is_string($key) || trim($key) === '') {
                throw ValidationException::withMessages([
                    'submission' => ['On-demand issuance requires an authenticated operator and idempotency key.'],
                ]);
            }

            $pricing = $estimatePayCodeCost->handle($payload);
            $requirement = $publicAutoGenerate
                ? $onDemandFundingRequirement->forBasis(
                    $operator,
                    $pricing,
                    OnDemandIssuanceFundingBasis::FullAmount,
                )
                : $onDemandFundingRequirement->for($operator, $pricing);

            if ($requirement->externalAmountMinor > 0) {
                if (! $publicAutoGenerate && (bool) config('x-change.reserve_transfer.enabled', false)
                    && app(ProviderRuntimeSettingsResolverContract::class)->provider() === 'netbank'
                    && in_array(data_get($payload, 'voucher_type'), [null, 'redeemable'], true)
                    && FundingDestinationPreference::query()->whereMorphedTo('owner', $operator)
                        ->where('provider_code', 'netbank')->where('mode', 'dedicated')->exists()) {
                    throw ValidationException::withMessages(['submission' => ['Add Client Funds to the selected account before issuing this Pay Code.']]);
                }
                $batch = null;
                try {
                    $order = $publicAutoGenerate
                        ? $prepareIssuanceBatchFunding->handle(
                            issuer: $operator,
                            batch: $batch = $createIssuanceBatch->handle(
                                issuer: $operator,
                                items: [[
                                    'source_row' => 1,
                                    'status' => 'valid',
                                    'amount_minor' => (int) round((float) data_get($payload, 'cash.amount', 0) * 100),
                                    'currency' => (string) data_get($payload, 'cash.currency', 'PHP'),
                                    'payload' => $payload,
                                ]],
                                source: 'public.auto-generate.single',
                                uploaderMobile: is_scalar(data_get($payload, 'mobile'))
                                    ? (string) data_get($payload, 'mobile')
                                    : null,
                            ),
                            idempotencyKey: $key,
                        )
                        : $prepareOnDemandIssuance->handle(
                            issuer: $operator,
                            instructions: $payload,
                            pricing: $pricing,
                            idempotencyKey: $key,
                            fundingBasis: null,
                        );
                } catch (OnDemandFundingInstructionsUnavailable $failure) {
                    $attentionOrder = \LBHurtado\XChange\Models\PayCodeIssuanceFundingOrder::query()
                        ->where('reference', $failure->orderReference)
                        ->firstOrFail();

                    if ($publicAutoGenerate) {
                        $token = $publicOrderAccess->bind($attentionOrder, $request);

                        return response()->json(
                            $onDemandFundingPresenter->present($attentionOrder, $token, true),
                            202,
                        );
                    }

                    return response()->json([
                        ...$onDemandFundingPresenter->present($attentionOrder),
                        'status' => 'issuance_attention',
                        'message' => $failure->getMessage(),
                        'failure' => $failure->safeDiagnostics(),
                    ], 202);
                }

                if ($publicAutoGenerate) {
                    $draft = $checkoutDrafts->active($request, $operator);
                    $checkouts->place($order, $draft['checkout'] ?? null);
                    $checkoutDrafts->clear($request);
                    $token = $publicOrderAccess->bind($order, $request);

                    if ($batch instanceof IssuanceBatch) {
                        $batch->forceFill([
                            'metadata' => [
                                ...(array) $batch->metadata,
                                'access_token_hash' => hash('sha256', $token),
                            ],
                        ])->save();
                    }

                    return response()->json(
                        $onDemandFundingPresenter->present($order, $token, true),
                        202,
                    );
                }

                return response()->json($onDemandFundingPresenter->present($order), 202);
            }
        }

        if (! $publicAutoGenerate && (bool) config('x-change.reserve_transfer.enabled', false)
            && $request->user() instanceof Model
            && app(ProviderRuntimeSettingsResolverContract::class)->provider() === 'netbank'
            && in_array(data_get($payload, 'voucher_type'), [null, 'redeemable'], true)) {
            $preference = FundingDestinationPreference::query()->whereMorphedTo('owner', $request->user())
                ->where('provider_code', 'netbank')->first();
            if ($preference !== null && $preference->mode === 'dedicated') {
                if ((int) data_get($payload, 'count', 1) !== 1) {
                    throw ValidationException::withMessages(['count' => ['Issue one Pay Code at a time from this account.']]);
                }
                if (! is_string($key) || trim($key) === '') {
                    throw ValidationException::withMessages(['submission' => ['A stable issuance key is required.']]);
                }
                $amount = data_get($payload, 'cash.amount');
                if (! is_numeric($amount) || (float) $amount <= 0 || abs((float) $amount * 100 - round((float) $amount * 100)) > 0.000001) {
                    throw ValidationException::withMessages(['cash.amount' => ['Enter a valid amount.']]);
                }
                $transfer = app(PrepareReserveBackedIssuance::class)->prepareSelected(
                    $request->user(), null, (int) round((float) $amount * 100),
                    (string) data_get($payload, 'cash.currency', 'PHP'), $key, $payload,
                );
                if (app(ImmediateReserveSubmission::class)->allows($transfer)) {
                    AdvanceReserveIssuanceJob::dispatch($transfer->getKey())->afterCommit();
                }
                $status = app(ReserveIssuanceStatusPresenter::class)->present($transfer, includeVoucher: true);

                return response()->json([
                    'schema' => 'x-change.cockpit.reserve-issuance.v1',
                    ...$status,
                    'status_url' => route('x-change.cockpit.quick-generate.reserve-issuances.show', ['reference' => $transfer->reference], false),
                ], 202)->header('Cache-Control', 'no-store');
            }
        }

        $result = $generatePayCode->handle($payload);
        $response = $this->responsePayload($request, $result, $key, false, $pricingPreflight, $fundingPreflight, $payload);
        $this->processOperatorIssuanceActivity($request, $response, $key, $operatorIssuanceActivityHandoffPipeline);

        if (is_string($key)) {
            $idempotency->remember($key, $idempotencyPayload, $response);
        }

        $this->rememberLastInstructions(
            $request,
            $validatedPayload,
            $lastInstructions,
        );
        $this->rememberRiderLibraryUsage(
            $request,
            $validatedPayload,
            $rememberRiderLibraryUsage,
        );

        return response()->json($response, 201);
    }

    /**
     * @param  array<string, mixed>  $instructions
     */
    private function rememberLastInstructions(
        GeneratePayCodeRequest $request,
        array $instructions,
        QuickGenerateLastInstructionsStore $lastInstructions,
    ): void {
        $operator = $request->user();

        if ($operator === null) {
            return;
        }

        try {
            $lastInstructions->remember($operator, $instructions);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @param  array<string, mixed>  $instructions
     */
    private function rememberRiderLibraryUsage(
        GeneratePayCodeRequest $request,
        array $instructions,
        RememberRiderLibraryUsage $remember,
    ): void {
        $operator = $request->user();

        if (! $operator instanceof Model) {
            return;
        }

        try {
            $remember->handle($operator, $instructions);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function normalizePayloadForIssuance(array $payload): array
    {
        if (data_get($payload, 'cash.validation') === null) {
            data_set($payload, 'cash.validation', []);
        }

        if (data_get($payload, 'count') === null) {
            data_set($payload, 'count', 1);
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    protected function responsePayload(
        GeneratePayCodeRequest $request,
        GeneratePayCodeResultData $result,
        ?string $key,
        bool $replayed,
        array $pricingPreflight = [],
        array $fundingPreflight = [],
        array $payload = [],
    ): array {
        $campaignAttribution = $this->campaignAttribution($payload, $result);

        return [
            'schema' => 'x-change.cockpit.quick-generate-existing-issuance-handoff.v1',
            'status' => 'issued',
            'authorized' => $request->user() !== null,
            'mutation_enabled' => true,
            'runtime_enabled' => true,
            'route' => 'x-change.cockpit.quick-generate.store',
            'request_adapter' => 'GeneratePayCodeRequest-compatible-adapter',
            'issuance_owner' => 'GeneratePayCode',
            'validation' => [
                'status' => 'executed',
                'request' => 'GeneratePayCodeRequest',
                'executed' => true,
                'draft_validator' => 'CockpitIssuanceDraftValidatorContract',
            ],
            'draft' => [
                'status' => 'compiled',
                'factory' => 'CockpitQuickGenerateDraftFactoryContract',
                'compiler' => 'CockpitIssuanceDraftCompilerContract',
                'source' => 'cockpit.quick-generate',
            ],
            'handoff' => [
                'status' => 'executed',
                'target' => 'GeneratePayCode',
                'controller' => 'GeneratePayCodeController',
                'executed' => true,
                'controller_invoked' => false,
            ],
            'preflight' => [
                'pricing' => $pricingPreflight,
                'funding' => $fundingPreflight,
            ],
            'activity' => [
                'schema' => 'x-change.cockpit.operator-issuance-activity.v1',
                'status' => 'recording-attempted-after-issuance',
                'source' => 'cockpit.quick-generate',
                'presentation_only' => true,
                'metadata_alignment' => 'response-and-activity-share-operator-safe-runtime-facts',
            ],
            'idempotency' => [
                'status' => is_string($key) ? 'replay-safe' : 'key-not-provided',
                'key' => $key,
                'persisted' => is_string($key),
                'fingerprinted' => is_string($key),
                'replay_checked' => is_string($key),
                'replayed' => $replayed,
            ],
            'result' => $this->redactedResult($result, $payload),
            'campaign_attribution' => $campaignAttribution,
            'post_issuance_navigation' => $this->postIssuanceNavigation(
                $result,
                $campaignAttribution,
                $payload,
            ),
            'redactions' => [
                'payloads' => 'operator-safe-generated-facts-only',
                'request_payload' => 'excluded',
                'validated_payload' => 'excluded',
                'provider_payload' => 'excluded',
                'wallet' => 'excluded',
                'debit' => 'excluded',
                'allocations' => 'excluded',
                'cost' => 'sanitized-issue-cost-only',
                'raw_payload' => 'excluded',
            ],
            'next_step' => 'Draft next Cockpit mutation wave before adding more write behavior.',
        ];
    }

    protected function ensureDraftIsValid(CockpitIssuanceDraftValidationResultData $validation): void
    {
        if ($validation->valid) {
            return;
        }

        throw ValidationException::withMessages([
            'draft' => array_values($validation->errors),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function pricingPreflight(array $payload, EstimatePayCodeCost $estimatePayCodeCost): array
    {
        try {
            $estimate = $estimatePayCodeCost->handle($payload);

            return [
                'status' => 'estimated',
                'currency' => $estimate->currency,
                'base_fee' => $estimate->base_fee,
                'total' => $estimate->total,
                'components' => $estimate->components,
                'commercial_offering' => [
                    'reference' => $estimate->commercial_offering_reference,
                    'version' => $estimate->commercial_offering_version,
                    'snapshot_hash' => $estimate->commercial_offering_snapshot_hash,
                ],
                'blocking' => false,
                'source' => 'EstimatePayCodeCost',
            ];
        } catch (Throwable $throwable) {
            return [
                'status' => 'unavailable',
                'blocking' => false,
                'source' => 'EstimatePayCodeCost',
                'reason' => $throwable::class,
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function fundingPreflight(GeneratePayCodeRequest $request, BuildBalanceOverview $balanceOverview): array
    {
        try {
            $overview = $balanceOverview->handle($request->user(), syncIfStale: false);

            return [
                'status' => 'checked',
                'provider' => data_get($overview, 'provider'),
                'topology' => data_get($overview, 'topology'),
                'authority' => data_get($overview, 'authority'),
                'sync_status' => data_get($overview, 'sync_status'),
                'authoritative' => [
                    'key' => data_get($overview, 'authoritative.key'),
                    'authority' => data_get($overview, 'authoritative.authority'),
                    'source' => data_get($overview, 'authoritative.source'),
                    'balance' => data_get($overview, 'authoritative.balance'),
                    'currency' => data_get($overview, 'authoritative.currency'),
                    'is_stale' => data_get($overview, 'authoritative.is_stale'),
                ],
                'blocking' => false,
                'source' => 'BuildBalanceOverview',
            ];
        } catch (Throwable $throwable) {
            return [
                'status' => 'unavailable',
                'blocking' => false,
                'source' => 'BuildBalanceOverview',
                'reason' => $throwable::class,
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function redactedResult(
        GeneratePayCodeResultData $result,
        array $payload = [],
    ): array {
        $claimOutcome = $this->claimOutcome($payload);
        $voucher = Voucher::query()->find($result->voucher_id);
        $posReference = $voucher instanceof Voucher
            ? $this->posSaleReferences->forVoucher($voucher)
            : null;
        $directClaimQr = $this->qrArtifacts->payCode($result->code, $result->links->redeem);
        $claimEntryQr = $this->qrArtifacts->claimEntry($result->code);

        return [
            'code' => $result->code,
            'stamp_provider' => $result->stamp_provider,
            'stamp_presentation' => $result->stamp_presentation,
            'amount' => $result->amount,
            'currency' => $result->currency,
            'issue_cost' => $this->operatorSafeIssueCost($result->cost),
            'claim' => [
                'outcome' => $claimOutcome,
                'label' => $claimOutcome === 'account_funding'
                    ? 'Account funds'
                    : 'Cash payout',
                'provider_payout' => $claimOutcome !== 'account_funding',
                'account_funding' => $claimOutcome === 'account_funding',
            ],
            'pos_reference' => $posReference,
            'links' => [
                'redeem' => $result->links->redeem,
                'redeem_path' => $result->links->redeem_path,
                'claim_qr' => $directClaimQr->image_data_uri,
                'qr_artifacts' => [
                    'direct_claim' => $directClaimQr->toArray(),
                    'claim_entry' => $claimEntryQr->toArray(),
                ],
                'share_card' => $voucher instanceof Voucher
                    ? $this->shareCardUrls->resolve($voucher)
                    : null,
                'cockpit_detail' => Route::has('x-change.cockpit.pay-codes.show')
                    ? route('x-change.cockpit.pay-codes.show', ['code' => $result->code], false)
                    : null,
                'cockpit_distribution' => Route::has('x-change.cockpit.pay-codes.distribution')
                    ? route('x-change.cockpit.pay-codes.distribution', ['code' => $result->code], false)
                    : null,
                'collection_attempt' => Route::has('x-change.cockpit.pay-codes.collection-attempts.store')
                    ? route('x-change.cockpit.pay-codes.collection-attempts.store', ['code' => $result->code], false)
                    : null,
                'payment' => Route::has('x-change.pay.show')
                    ? route('x-change.pay.show', ['code' => $result->code], false)
                    : null,
            ],
        ];
    }

    /**
     * @return array{
     *     currency: string,
     *     base_fee: float,
     *     components: array<string, float>,
     *     charges: list<array{
     *         label: string,
     *         type: string|null,
     *         quantity: float|null,
     *         price: float,
     *         currency: string
     *     }>,
     *     total: float
     * }
     */
    protected function operatorSafeIssueCost(PricingEstimateData $cost): array
    {
        $components = collect($cost->components)
            ->filter(static fn (mixed $amount, mixed $key): bool => is_string($key) && is_numeric($amount))
            ->map(static fn (mixed $amount): float => (float) $amount)
            ->all();

        $charges = collect($cost->charges)
            ->filter(static fn (mixed $charge): bool => is_array($charge))
            ->map(function (array $charge) use ($cost): ?array {
                $label = $this->stringValue(data_get($charge, 'label'));
                $price = data_get($charge, 'price', data_get($charge, 'amount', data_get($charge, 'total')));

                if ($label === null || ! is_numeric($price)) {
                    return null;
                }

                $quantity = data_get($charge, 'quantity');

                return [
                    'label' => $label,
                    'type' => $this->stringValue(data_get($charge, 'type')),
                    'quantity' => is_numeric($quantity) ? (float) $quantity : null,
                    'price' => (float) $price,
                    'currency' => $this->stringValue(data_get($charge, 'currency')) ?? $cost->currency,
                ];
            })
            ->filter()
            ->values()
            ->all();

        return [
            'currency' => $cost->currency,
            'base_fee' => $cost->base_fee,
            'components' => $components,
            'charges' => $charges,
            'total' => $cost->total,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function campaignAttribution(array $payload, GeneratePayCodeResultData $result): array
    {
        $campaign = (array) data_get($payload, 'metadata.campaign', []);
        $planningKey = $this->stringValue(data_get($campaign, 'planning_key'));
        $executionId = $this->stringValue(data_get($campaign, 'execution_id'));
        $campaignId = $this->stringValue(data_get($campaign, 'campaign_id'));
        $audienceId = $this->stringValue(data_get($campaign, 'audience_id'));
        $recipientId = $this->stringValue(data_get($campaign, 'recipient_id'));

        if ($planningKey === null && $executionId === null && $campaignId === null) {
            return [
                'schema' => 'x-change.cockpit.quick-generate-campaign-attribution.v1',
                'status' => 'not_available',
                'available' => false,
                'read_only' => true,
                'mutates_campaign' => false,
                'redactions' => [
                    'payloads' => 'not-loaded',
                ],
            ];
        }

        return [
            'schema' => 'x-change.cockpit.quick-generate-campaign-attribution.v1',
            'status' => 'available',
            'available' => true,
            'read_only' => true,
            'mutates_campaign' => false,
            'planning_key' => $planningKey,
            'execution_id' => $executionId,
            'campaign_id' => $campaignId,
            'audience_id' => $audienceId,
            'recipient_id' => $recipientId,
            'source' => $this->stringValue(data_get($campaign, 'source')) ?? 'campaign_cockpit',
            'generated_code' => $result->code,
            'template_key' => $this->stringValue(data_get($payload, 'metadata.custom.cockpit.template_key')),
            'amount' => $this->stringValue(data_get($payload, 'cash.amount')),
            'currency' => $this->stringValue(data_get($payload, 'cash.currency')),
            'recipient_reference' => $this->stringValue(data_get($payload, 'feedback.mobile')),
            'purpose' => $this->stringValue(data_get($payload, 'rider.message')),
            'redactions' => [
                'payloads' => 'campaign-attribution-only',
                'excluded' => [
                    'campaign_payload',
                    'recipient_payload',
                    'provider_payload',
                    'wallet',
                    'balance',
                    'raw_payload',
                    'campaign_payload',
                    'recipient_payload',
                    'provider_payload',
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $campaignAttribution
     * @return array<string, mixed>
     */
    protected function postIssuanceNavigation(
        GeneratePayCodeResultData $result,
        array $campaignAttribution = [],
        array $payload = [],
    ): array {
        $detailHref = Route::has('x-change.cockpit.pay-codes.show')
            ? route('x-change.cockpit.pay-codes.show', ['code' => $result->code], false)
            : null;
        $distributionHref = Route::has('x-change.cockpit.pay-codes.distribution')
            ? route('x-change.cockpit.pay-codes.distribution', ['code' => $result->code], false)
            : null;
        $campaignExplorerHref = $this->campaignExplorerHref($campaignAttribution, $result);
        $campaignDashboardHref = $this->campaignDashboardHref($campaignAttribution);
        $fundingHref = $this->claimOutcome($payload) === 'account_funding'
            && Route::has('x-change.cockpit.funding.index')
                ? route('x-change.cockpit.funding.index', ['mode' => 'pay_code'], false)
                : null;

        return [
            'schema' => 'x-change.cockpit.quick-generate-post-issuance-navigation.v1',
            'status' => 'available',
            'auto_redirect' => false,
            'items' => [
                [
                    'key' => 'detail',
                    'label' => 'Open Cockpit detail',
                    'href' => $detailHref,
                    'status' => $detailHref === null ? 'unavailable' : 'available',
                    'enabled' => $detailHref !== null,
                    'read_only' => true,
                    'reason' => 'Read-only voucher detail route for the generated Pay Code.',
                ],
                [
                    'key' => 'distribution',
                    'label' => 'Open Distribution workspace',
                    'href' => $distributionHref,
                    'status' => $distributionHref === null ? 'unavailable' : 'available',
                    'enabled' => $distributionHref !== null,
                    'read_only' => true,
                    'reason' => 'Read-only distribution/share workspace route for the generated Pay Code.',
                ],
                [
                    'key' => 'campaign_explorer',
                    'label' => 'Return to Campaign Explorer',
                    'href' => $campaignExplorerHref,
                    'status' => $campaignExplorerHref === null ? 'unavailable' : 'available',
                    'enabled' => $campaignExplorerHref !== null,
                    'read_only' => true,
                    'reason' => 'Read-only campaign-aware Explorer context for the generated Pay Code.',
                    'metadata' => $this->campaignNavigationMetadata($campaignAttribution),
                ],
                [
                    'key' => 'campaign_dashboard',
                    'label' => 'Return to Campaign Dashboard',
                    'href' => $campaignDashboardHref,
                    'status' => $campaignDashboardHref === null ? 'unavailable' : 'available',
                    'enabled' => $campaignDashboardHref !== null,
                    'read_only' => true,
                    'reason' => 'Read-only campaign-aware Dashboard context for the originating campaign.',
                    'metadata' => $this->campaignNavigationMetadata($campaignAttribution),
                ],
                [
                    'key' => 'account_funding',
                    'label' => 'Open Account Funding',
                    'href' => $fundingHref,
                    'status' => $fundingHref === null ? 'unavailable' : 'available',
                    'enabled' => $fundingHref !== null,
                    'read_only' => false,
                    'reason' => 'Authenticated Account Funding workspace; the Pay Code is never placed in the URL.',
                ],
            ],
            'redactions' => [
                'payloads' => 'post-issuance-navigation-only',
                'excluded' => [
                    'request_payload',
                    'validated_payload',
                    'provider_payload',
                    'wallet',
                    'debit',
                    'allocations',
                    'cost',
                    'idempotency_key',
                    'raw_payload',
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $campaignAttribution
     * @return array<string, mixed>
     */
    protected function campaignNavigationMetadata(array $campaignAttribution): array
    {
        return array_filter([
            'planning_key' => $campaignAttribution['planning_key'] ?? null,
            'execution_id' => $campaignAttribution['execution_id'] ?? null,
            'campaign_id' => $campaignAttribution['campaign_id'] ?? null,
            'audience_id' => $campaignAttribution['audience_id'] ?? null,
            'recipient_id' => $campaignAttribution['recipient_id'] ?? null,
            'source' => $campaignAttribution['source'] ?? null,
            'read_only' => true,
            'mutates_campaign' => false,
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }

    protected function campaignExplorerHref(array $campaignAttribution, GeneratePayCodeResultData $result): ?string
    {
        if (($campaignAttribution['available'] ?? false) !== true || ! Route::has('x-change.cockpit.pay-codes.index')) {
            return null;
        }

        return route('x-change.cockpit.pay-codes.index', [
            'campaign_planning_key' => $campaignAttribution['planning_key'] ?? null,
            'campaign_execution_id' => $campaignAttribution['execution_id'] ?? null,
            'campaign_id' => $campaignAttribution['campaign_id'] ?? null,
            'campaign_audience_id' => $campaignAttribution['audience_id'] ?? null,
            'campaign_recipient_id' => $campaignAttribution['recipient_id'] ?? null,
            'campaign_source' => $campaignAttribution['source'] ?? 'campaign_cockpit',
            'activity_code' => $result->code,
            'activity_source' => 'cockpit.quick-generate',
            'search' => $result->code,
        ], false);
    }

    protected function campaignDashboardHref(array $campaignAttribution): ?string
    {
        if (($campaignAttribution['available'] ?? false) !== true || ! Route::has('x-change.cockpit.dashboard')) {
            return null;
        }

        return route('x-change.cockpit.dashboard', [
            'campaign_planning_key' => $campaignAttribution['planning_key'] ?? null,
            'campaign_execution_id' => $campaignAttribution['execution_id'] ?? null,
            'campaign_id' => $campaignAttribution['campaign_id'] ?? null,
            'campaign_audience_id' => $campaignAttribution['audience_id'] ?? null,
            'campaign_recipient_id' => $campaignAttribution['recipient_id'] ?? null,
        ], false);
    }

    protected function stringValue(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function claimOutcome(array $payload): string
    {
        return $this->stringValue(
            data_get($payload, 'claim.default_outcome'),
        ) ?? $this->stringValue(
            data_get($payload, 'claim.outcomes.0.key'),
        ) ?? 'provider_disbursement';
    }

    /**
     * @param  array<string, mixed>  $response
     */
    protected function processOperatorIssuanceActivity(
        GeneratePayCodeRequest $request,
        array $response,
        ?string $key,
        CockpitOperatorIssuanceActivityHandoffPipeline $operatorIssuanceActivityHandoffPipeline,
    ): void {
        $code = data_get($response, 'result.code');

        if (! is_string($code) || trim($code) === '') {
            return;
        }

        $correlationHeader = (string) config('x-change.api.correlation.header', 'X-Correlation-ID');
        $correlationId = $request->header($correlationHeader);
        $operatorId = $this->actorIdentifier($request->user());
        $detailHref = data_get($response, 'result.links.cockpit_detail');

        try {
            $operatorIssuanceActivityHandoffPipeline->process(new CockpitOperatorIssuanceActivityItemData(
                id: hash('sha256', implode('|', [
                    'cockpit.quick-generate',
                    $code,
                    (string) $key,
                    is_string($correlationId) ? $correlationId : '',
                    $operatorId !== null ? (string) $operatorId : '',
                ])),
                code: $code,
                amount: (string) data_get($response, 'result.amount'),
                currency: (string) data_get($response, 'result.currency'),
                status: (string) data_get($response, 'status', 'issued'),
                issued_at: now()->toIso8601String(),
                route: (string) data_get($response, 'route', 'x-change.cockpit.quick-generate.store'),
                correlation_id: is_string($correlationId) ? $correlationId : null,
                idempotency_key: $key,
                operator_id: $operatorId !== null ? (string) $operatorId : null,
                detail_href: is_string($detailHref) ? $detailHref : null,
                metadata: $this->operatorIssuanceActivityMetadata($response),
            ));
        } catch (Throwable) {
            //
        }
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    protected function operatorIssuanceActivityMetadata(array $response): array
    {
        $metadata = [
            'source' => 'x-change.cockpit',
            'presentation_only' => true,
            'recorder' => 'cockpit.operator-issuance-activity.v1',
            'draft_status' => data_get($response, 'draft.status'),
            'pricing_preflight_status' => data_get($response, 'preflight.pricing.status'),
            'funding_preflight_status' => data_get($response, 'preflight.funding.status'),
            'activity_schema' => data_get($response, 'activity.schema'),
        ];

        $campaignAttribution = $this->operatorSafeCampaignAttributionForActivity($response);

        if ($campaignAttribution !== []) {
            $metadata['campaign_attribution'] = $campaignAttribution;
        }

        return $metadata;
    }

    private function actorIdentifier(mixed $actor): ?string
    {
        if (! $actor instanceof Model) {
            return null;
        }

        $identifier = $actor->getKey();

        return $identifier === null ? null : (string) $identifier;
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    protected function operatorSafeCampaignAttributionForActivity(array $response): array
    {
        if (data_get($response, 'campaign_attribution.available') !== true) {
            return [];
        }

        return array_filter([
            'schema' => data_get($response, 'campaign_attribution.schema'),
            'status' => data_get($response, 'campaign_attribution.status'),
            'read_only' => true,
            'mutates_campaign' => false,
            'planning_key' => data_get($response, 'campaign_attribution.planning_key'),
            'execution_id' => data_get($response, 'campaign_attribution.execution_id'),
            'campaign_id' => data_get($response, 'campaign_attribution.campaign_id'),
            'audience_id' => data_get($response, 'campaign_attribution.audience_id'),
            'recipient_id' => data_get($response, 'campaign_attribution.recipient_id'),
            'source' => data_get($response, 'campaign_attribution.source'),
            'generated_code' => data_get($response, 'campaign_attribution.generated_code'),
            'template_key' => data_get($response, 'campaign_attribution.template_key'),
            'amount' => data_get($response, 'campaign_attribution.amount'),
            'currency' => data_get($response, 'campaign_attribution.currency'),
            'recipient_reference' => data_get($response, 'campaign_attribution.recipient_reference'),
            'purpose' => data_get($response, 'campaign_attribution.purpose'),
            'redactions' => [
                'payloads' => 'campaign-attribution-only',
            ],
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }
}
