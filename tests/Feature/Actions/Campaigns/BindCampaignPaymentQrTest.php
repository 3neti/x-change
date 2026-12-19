<?php

declare(strict_types=1);

use Bavix\Wallet\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\Fluent\AssertableJson;
use Illuminate\Validation\ValidationException;
use LBHurtado\Contact\Models\Contact;
use LBHurtado\EmiCore\Actions\Funding\RecordProviderFundingObservation;
use LBHurtado\EmiCore\Contracts\FundingProviderAdapter;
use LBHurtado\EmiCore\Contracts\StandingFundingAddressProvider;
use LBHurtado\EmiCore\Data\Funding\ProviderFundingObservationData;
use LBHurtado\EmiCore\Data\Funding\ProviderPayerIdentityData;
use LBHurtado\EmiCore\Enums\FundingAddressPurpose;
use LBHurtado\EmiCore\Models\ProviderFundingObservation;
use LBHurtado\EngageSpark\Classes\ServiceMode;
use LBHurtado\EngageSpark\EngageSpark;
use LBHurtado\FormFlowManager\Data\FormFlowStepData;
use LBHurtado\FormFlowManager\Handlers\FormHandler;
use LBHurtado\FormFlowManager\Services\FormFlowService;
use LBHurtado\FormHandlerOtp\OtpHandler;
use LBHurtado\SettlementEnvelope\Models\Envelope;
use LBHurtado\SettlementEnvelope\Models\EnvelopeAuditLog;
use LBHurtado\SettlementEnvelope\Models\EnvelopePayloadVersion;
use LBHurtado\SettlementEnvelope\Services\DriverService;
use LBHurtado\SettlementEnvelope\Services\EnvelopeService;
use LBHurtado\Voucher\Data\ExecutionContextData;
use LBHurtado\Voucher\Data\ExecutionResultData;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Voucher\Services\DefaultExecutionDriver;
use LBHurtado\Wallet\Treasury\Models\TreasuryInventoryOperation;
use LBHurtado\XChange\Actions\Campaigns\BindCampaignPaymentQr;
use LBHurtado\XChange\Actions\Campaigns\SendDemonstrationPolicySummarySms;
use LBHurtado\XChange\Actions\Claim\SubmitCompiledFormClaim;
use LBHurtado\XChange\Actions\Funding\SyncStandingFundingAddress;
use LBHurtado\XChange\Actions\Leads\CreateLeadCampaign;
use LBHurtado\XChange\Actions\Payment\InspectCampaignPaymentEvidence;
use LBHurtado\XChange\Actions\Payment\QuarantineCampaignPaymentEvidence;
use LBHurtado\XChange\Actions\Payment\RecognizeQualifyingCampaignPayment;
use LBHurtado\XChange\Actions\Payment\RunSettledPaymentPipeline;
use LBHurtado\XChange\Actions\Redemption\PrepareVoucherClaimEvidence;
use LBHurtado\XChange\Actions\Redemption\SubmitPayCodeClaim;
use LBHurtado\XChange\Actions\Settlement\ApproveCampaignPolicyCompletion;
use LBHurtado\XChange\Actions\Settlement\BindProvisionalCoverage;
use LBHurtado\XChange\Actions\Settlement\CheckCampaignPolicyCompletionTransportReadiness;
use LBHurtado\XChange\Actions\Settlement\CompleteAutomaticDemonstrationPolicy;
use LBHurtado\XChange\Actions\Settlement\IssueCompletionPayCode;
use LBHurtado\XChange\Actions\Settlement\OrchestrateProvisionalCoverage;
use LBHurtado\XChange\Actions\Settlement\PrepareCampaignPolicyCompletion;
use LBHurtado\XChange\Actions\Settlement\ProjectCompletionClaimEvidence;
use LBHurtado\XChange\Actions\Settlement\RecordCampaignPolicyCompletionOutcome;
use LBHurtado\XChange\Actions\Settlement\RequestCampaignPolicyCompletion;
use LBHurtado\XChange\Contracts\Claim\ClaimSurfaceResolverContract;
use LBHurtado\XChange\Contracts\ClaimWorkflowResolverContract;
use LBHurtado\XChange\Contracts\PayCodeIssuanceContract;
use LBHurtado\XChange\Data\PreparedCompiledClaimData;
use LBHurtado\XChange\Data\Redemption\SubmitPayCodeClaimResultData;
use LBHurtado\XChange\Data\Settlement\CampaignCoverageDecisionData;
use LBHurtado\XChange\Data\Settlement\CompletionPayCodeInstructionsData;
use LBHurtado\XChange\Data\Settlement\PolicyCompletionOutcomeData;
use LBHurtado\XChange\Data\Settlement\ProvisionalCoverageTermsData;
use LBHurtado\XChange\Enums\CampaignEntryMode;
use LBHurtado\XChange\Enums\CampaignPaymentAmountMode;
use LBHurtado\XChange\Enums\CampaignPaymentMonitoringMode;
use LBHurtado\XChange\Enums\FundingAddressStatus;
use LBHurtado\XChange\Enums\FundingRecognitionMode;
use LBHurtado\XChange\Enums\PolicyCompletionOutcomeStatus;
use LBHurtado\XChange\Enums\PolicyCompletionRequestStatus;
use LBHurtado\XChange\Events\CampaignPaymentRecognized;
use LBHurtado\XChange\Events\CompletionClaimEvidenceProjected;
use LBHurtado\XChange\Events\CompletionPayCodeIssued;
use LBHurtado\XChange\Events\PolicyCompletionAuthorized;
use LBHurtado\XChange\Events\PolicyCompletionOutcomeRecorded;
use LBHurtado\XChange\Events\PolicyCompletionRequested;
use LBHurtado\XChange\Events\ProvisionalCoverageBound;
use LBHurtado\XChange\Exceptions\CampaignCoverageDriverUnavailable;
use LBHurtado\XChange\Exceptions\CampaignPolicyCompletionDriverUnavailable;
use LBHurtado\XChange\Http\Middleware\ShareXChangeBranding;
use LBHurtado\XChange\Jobs\Campaigns\AdvanceCampaignPaymentLifecycleJob;
use LBHurtado\XChange\Jobs\Campaigns\CompleteAutomaticDemonstrationPolicyJob;
use LBHurtado\XChange\Jobs\Campaigns\CreditCollectionCampaignProceedsJob;
use LBHurtado\XChange\Jobs\Campaigns\SendDemonstrationPolicySummaryJob;
use LBHurtado\XChange\Jobs\Feedback\DeliverQueuedFeedbackSmsJob;
use LBHurtado\XChange\Models\AccountFundingReceipt;
use LBHurtado\XChange\Models\CampaignPaymentEvidenceQuarantine;
use LBHurtado\XChange\Models\CampaignPaymentQrBinding;
use LBHurtado\XChange\Models\CampaignPaymentRecognition;
use LBHurtado\XChange\Models\CampaignWorkflowPublication;
use LBHurtado\XChange\Models\CompletionClaimEvidenceProjection;
use LBHurtado\XChange\Models\CompletionPayCodeIssuance;
use LBHurtado\XChange\Models\DisbursementReconciliation;
use LBHurtado\XChange\Models\FundingSettlement;
use LBHurtado\XChange\Models\LeadCampaign;
use LBHurtado\XChange\Models\PayCodeTemplate;
use LBHurtado\XChange\Models\PolicyCompletionOutcome;
use LBHurtado\XChange\Models\PolicyCompletionRequest;
use LBHurtado\XChange\Models\ProvisionalCoverage;
use LBHurtado\XChange\Models\SettledPaymentProcess;
use LBHurtado\XChange\Models\StandingFundingAddress;
use LBHurtado\XChange\Models\StandingFundingQrArtifact;
use LBHurtado\XChange\Services\Campaigns\CollectionShirtClaim;
use LBHurtado\XChange\Services\Claim\ClaimExperienceCompiler;
use LBHurtado\XChange\Services\Claim\CoverageCompletionSuccessPresentation;
use LBHurtado\XChange\Services\Claim\VoucherClaimFlowCompiler;
use LBHurtado\XChange\Services\Cockpit\CampaignPaymentEvidenceAttentionReadModel;
use LBHurtado\XChange\Services\Cockpit\CampaignPaymentProgressReadModel;
use LBHurtado\XChange\Services\Cockpit\CampaignPolicyLifecycleReadModel;
use LBHurtado\XChange\Services\Cockpit\CampaignPolicyLifecycleStageResolver;
use LBHurtado\XChange\Services\Commercial\ProvisionCommercialBaselines;
use LBHurtado\XChange\Services\DefaultRedemptionFlowPreparationService;
use LBHurtado\XChange\Services\Execution\CampaignCoverageCompletionExecutionDriver;
use LBHurtado\XChange\Services\Execution\ValueFlowPayoutService;
use LBHurtado\XChange\Services\Funding\StandingFundingAddressProviderRegistry;
use LBHurtado\XChange\Services\Settlement\AuiPersonalAccidentCampaignCoverageDriver;
use LBHurtado\XChange\Services\Settlement\AuiPersonalAccidentPolicyCompletionDriver;
use LBHurtado\XChange\Services\Settlement\CampaignCoverageDriverRegistry;
use LBHurtado\XChange\Services\Settlement\CampaignPolicyCompletionDriverRegistry;
use LBHurtado\XChange\Services\Settlement\CampaignWorkflowPublicationSnapshot;
use LBHurtado\XChange\Services\Settlement\DemonstrationPolicySummary;
use LBHurtado\XChange\Services\Settlement\DispatchAuiDemonstrationPolicyViaPipedream;
use LBHurtado\XChange\Services\Settlement\GenerateAuiDemonstrationPolicyResponse;
use LBHurtado\XChange\Services\Settlement\MedicardDemoBenefitCampaignCoverageDriver;
use LBHurtado\XChange\Services\Settlement\MedicardDemoBenefitPolicyCompletionDriver;
use LBHurtado\XChange\Services\Treasury\TreasuryAccountBalanceReadModel;
use LBHurtado\XChange\Services\VoucherCollectionProgressService;
use LBHurtado\XChange\Services\XRay\VoucherXRayProjectionBuilder;
use LBHurtado\XChange\Support\Claim\CompletionClaimReceipt;
use LBHurtado\XChange\Support\Claim\FormFlowClaimPayloadNormalizer;
use LBHurtado\XChange\Tests\Fakes\FakeCampaignCoverageDriver;
use LBHurtado\XChange\Tests\Fakes\User;
use LBHurtado\XFeedback\Contracts\FeedbackChannelDriverContract;
use LBHurtado\XFeedback\Contracts\FeedbackChannelRegistryContract;
use LBHurtado\XFeedback\Contracts\FeedbackDeliveryAttemptRecorderContract;
use LBHurtado\XFeedback\Models\FeedbackDeliveryRecord;
use Symfony\Component\Yaml\Yaml;

beforeEach(function (): void {
    config()->set('settlement-envelope.driver_host_overrides', [
        AuiPersonalAccidentPolicyCompletionDriver::DRIVER_ID.'@'.AuiPersonalAccidentPolicyCompletionDriver::DRIVER_VERSION,
    ]);
});

it('grants a bounded policy link only to the browser that successfully submitted completion details', function (): void {
    config()->set('settlement-envelope.driver_host_overrides', ['aui.personal-accident.provisional-cover@1.0.0']);
    config()->set('x-change.settlement.policy_completion.demonstration_summary.enabled', true);
    configureCampaignCoverageTestDriver();
    [$recognition, $binding] = recognizedCampaignPayment(12_200);
    $bound = app(BindProvisionalCoverage::class)->handle($recognition, auiCampaignCoverageTerms($recognition));
    $maker = $binding->standingFundingAddress->owner;
    $issued = app(IssueCompletionPayCode::class)->handle($bound->coverage, $maker, new CompletionPayCodeInstructionsData(['name', 'mobile']));
    $voucher = $issued->voucher;
    $receipts = app(CompletionClaimReceipt::class);
    $pendingId = $receipts->pendingIssuanceId($voucher);
    expect($pendingId)->not->toBeNull();
    session()->put(CompletionClaimReceipt::KEY,
        collect(range(10000, 10011))->mapWithKeys(fn ($id): array => [$id => ['expires_at' => now()->addMinutes(5)->timestamp]])->all());
    $flow = Mockery::mock(FormFlowService::class);
    $flow->shouldReceive('getFlowState')->once()->with('receipt-flow')->andReturn([
        'flow_id' => 'receipt-flow', 'instructions' => ['metadata' => ['voucher_code' => $voucher->code]],
        'collected_data' => [],
    ]);
    $flow->shouldReceive('clearFlow')->once()->with('receipt-flow');
    app()->instance(FormFlowService::class, $flow);
    $normalizer = Mockery::mock(FormFlowClaimPayloadNormalizer::class);
    $normalizer->shouldReceive('normalize')->once()->andReturn([
        'mobile' => '09173011987', 'inputs' => ['name' => 'Private Applicant', 'mobile' => '09173011987'],
    ]);
    app()->instance(FormFlowClaimPayloadNormalizer::class, $normalizer);
    $this->withoutMiddleware(ShareXChangeBranding::class)
        ->post(route('x-change.claim.submit', ['code' => $voucher->code]), ['flow_id' => 'receipt-flow'])
        ->assertRedirect(route('x-change.claim.success', ['code' => $voucher->code]));
    expect(session()->get(CompletionClaimReceipt::KEY))->toHaveCount(10)
        ->and($receipts->pendingIssuanceId($voucher))->toBeNull()
        ->and($receipts->outcome($voucher))->toBeNull();
    $this->getJson(route('x-change.claim.success', ['code' => $voucher->code]))->assertOk()->assertJsonPath('success_action', null);

    $projection = CompletionClaimEvidenceProjection::query()->sole();
    $checker = actingAsTestUser(0);
    config()->set('x-change.settlement.policy_completion.maker_ids', [(string) $maker->getKey()]);
    config()->set('x-change.settlement.policy_completion.checker_ids', [(string) $checker->getKey()]);
    config()->set('x-change.settlement.policy_completion.outcome_recorder_ids', [(string) $checker->getKey()]);
    $request = app(RequestCampaignPolicyCompletion::class)->handle($projection, $maker, 'receipt-maker');
    app(ApproveCampaignPolicyCompletion::class)->handle($request, $checker, 'receipt-checker');
    $response = app(GenerateAuiDemonstrationPolicyResponse::class)->handle(app(PrepareCampaignPolicyCompletion::class)->handle($projection));
    $outcome = app(RecordCampaignPolicyCompletionOutcome::class)->handle($request, $checker, $response->outcome());
    auth()->logout();
    $successUrl = route('x-change.claim.success', ['code' => $voucher->code]);
    $this->getJson($successUrl)->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertJsonPath('success_action.intent', 'demo_policy_summary')
        ->assertJsonPath('success_action.target.redirectable', false)
        ->assertJsonPath('success_action.target.url', app(DemonstrationPolicySummary::class)->url($outcome));
    $publicProjection = app(VoucherXRayProjectionBuilder::class)->build($voucher);
    expect($publicProjection)->not->toHaveKey('success_action')
        ->and(json_encode($publicProjection))->not->toContain('signature=');
    $saved = session()->get(CompletionClaimReceipt::KEY);
    config()->set('x-change.settlement.policy_completion.demonstration_summary.enabled', false);
    $this->getJson($successUrl)->assertOk()->assertJsonPath('success_action', null);
    config()->set('x-change.settlement.policy_completion.demonstration_summary.enabled', true);
    $other = issueVoucher(validVoucherInstructions());
    expect($receipts->outcome($other))->toBeNull();
    $mismatched = $saved;
    $mismatched[(string) $voucher->getKey()]['claim_id'] = 999999;
    session()->put(CompletionClaimReceipt::KEY, $mismatched);
    $this->getJson($successUrl)->assertOk()->assertJsonPath('success_action', null);
    session()->forget(CompletionClaimReceipt::KEY);
    $this->getJson($successUrl)->assertOk()->assertJsonPath('success_action', null);
    expect(session()->has(CompletionClaimReceipt::KEY))->toBeFalse();
    $receipts->remember($voucher, new SubmitPayCodeClaimResultData(
        voucher_code: $voucher->code, claim_type: 'redeem', claimed: true, status: 'redeemed',
    ), $pendingId, 'different-submission');
    expect(session()->has(CompletionClaimReceipt::KEY))->toBeFalse();
    $receipts->remember($voucher, new SubmitPayCodeClaimResultData(
        voucher_code: $voucher->code, claim_type: 'redeem', claimed: true, status: 'redeemed',
    ), $receipts->pendingIssuanceId($voucher), 'different-submission');
    expect(session()->has(CompletionClaimReceipt::KEY))->toBeFalse();
    session()->put(CompletionClaimReceipt::KEY, $saved);
    $this->travel(31)->minutes();
    $this->getJson($successUrl)->assertOk()->assertJsonPath('success_action', null);
    $this->travel(169)->hours();
    expect(app(DemonstrationPolicySummary::class)->url($outcome))->toBeNull();
    $this->getJson($successUrl)->assertOk()->assertJsonPath('success_action', null);
    Http::assertNothingSent();
});

it('projects post-payment completion from linked persisted evidence without changing records', function (): void {
    config()->set('settlement-envelope.driver_host_overrides', ['aui.personal-accident.provisional-cover@1.0.0']);
    [$projection] = auiPolicyCompletionProjection();
    $voucher = $projection->issuance->voucher;
    $metadata = $voucher->metadata;
    data_set($metadata, 'instructions.rider.message', 'Continue to payment to pay the premium.');
    data_set($metadata, 'instructions.rider.url', 'https://example.test/pay-again');
    data_set($metadata, 'instructions.metadata.presentation.claim.intent', 'payable_collection');
    $voucher->metadata = $metadata;
    $before = campaignPaymentFinancialCounts();

    $xray = app(VoucherXRayProjectionBuilder::class)->build($voucher);
    $experience = app(ClaimExperienceCompiler::class)->compile($voucher)->toArray();

    expect(data_get($xray, 'presentation.intent'))->toBe('campaign.coverage-completion.v1')
        ->and(data_get($xray, 'presentation.success.state'))->toBe('processing')
        ->and(data_get($xray, 'presentation.success.suppress_legacy_rider'))->toBeTrue()
        ->and(data_get($xray, 'presentation.success.body'))->toContain('payment has been received')
        ->and(collect($experience['phases'])->pluck('key')->all())->not->toContain('success_rider', 'redirect')
        ->and($experience['options']['show_redirect_countdown'])->toBeFalse()
        ->and(campaignPaymentFinancialCounts())->toBe($before);
    Http::assertNothingSent();
});

it('projects details required before a paid completion voucher has claim evidence', function (): void {
    config()->set('settlement-envelope.driver_host_overrides', ['aui.personal-accident.provisional-cover@1.0.0']);
    configureCampaignCoverageTestDriver();
    [$recognition, $binding] = recognizedCampaignPayment();
    $bound = app(BindProvisionalCoverage::class)->handle($recognition, campaignCoverageTerms($recognition));
    $issued = app(IssueCompletionPayCode::class)->handle($bound->coverage, $binding->standingFundingAddress->owner, new CompletionPayCodeInstructionsData(['name']));

    $presentation = app(CoverageCompletionSuccessPresentation::class)->forVoucher($issued->voucher);
    expect($presentation['state'])->toBe('details_required')
        ->and($presentation['body'])->toContain('payment has been received')
        ->and(CompletionClaimEvidenceProjection::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('does not report payment received for malformed completion linkage', function (): void {
    config()->set('settlement-envelope.driver_host_overrides', ['aui.personal-accident.provisional-cover@1.0.0']);
    [$projection] = auiPolicyCompletionProjection();
    $voucher = $projection->issuance->voucher;
    $metadata = $voucher->metadata;
    data_set($metadata, 'instructions.execution.metadata.completion.coverage_reference', 'unrelated-coverage');
    $voucher->metadata = $metadata;

    $presentation = app(CoverageCompletionSuccessPresentation::class)->forVoucher($voucher);
    expect($presentation['state'])->toBe('payment_unverified')
        ->and($presentation['body'])->not->toContain('payment has been received')
        ->and($presentation['suppress_legacy_rider'])->toBeTrue();
    Http::assertNothingSent();
});

it('projects recorded policy completion outcomes without exposing private results', function (PolicyCompletionOutcomeStatus $status, string $expected): void {
    config()->set('settlement-envelope.driver_host_overrides', ['aui.personal-accident.provisional-cover@1.0.0']);
    $outcome = auiDemoSummaryOutcome(result: new PolicyCompletionOutcomeData($status, $status->value, privateResult: ['token' => 'private-policy-secret']));
    $voucher = $outcome->request->projection->issuance->voucher;
    $presentation = app(CoverageCompletionSuccessPresentation::class)->forVoucher($voucher);

    expect($presentation['state'])->toBe($expected)
        ->and(json_encode($presentation))->not->toContain('private-policy-secret', 'Continue to payment')
        ->and($presentation)->not->toHaveKey('primary_action_intent');
    Http::assertNothingSent();
})->with([
    [PolicyCompletionOutcomeStatus::Succeeded, 'ready'],
    [PolicyCompletionOutcomeStatus::Failed, 'needs_attention'],
    [PolicyCompletionOutcomeStatus::Indeterminate, 'needs_attention'],
]);

it('immutably binds one reusable payment QR to one campaign revision', function (): void {
    $owner = campaignPaymentQrOwner();
    $campaign = campaignPaymentQrCampaign($owner, CampaignEntryMode::ReusablePaymentQr);
    [$address, $artifact] = campaignPaymentQrAddress($owner);
    $availableFrom = CarbonImmutable::parse('2026-09-23T00:00:00Z');
    $availableUntil = CarbonImmutable::parse('2026-10-23T00:00:00Z');

    $binding = app(BindCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: 12_200,
        availableFrom: $availableFrom,
        availableUntil: $availableUntil,
        permittedPaymentRules: [
            'maximum_payments' => 500,
            'allowed_rails' => ['INSTAPAY'],
        ],
    );
    expect($binding->monitoringControl()->sole()->mode)->toBe(CampaignPaymentMonitoringMode::Live);
    $binding->monitoringControl()->update(['mode' => CampaignPaymentMonitoringMode::Paused]);

    $replayed = app(BindCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: 12_200,
        availableFrom: $availableFrom,
        availableUntil: $availableUntil,
        permittedPaymentRules: [
            'allowed_rails' => ['INSTAPAY'],
            'maximum_payments' => 500,
        ],
    );

    expect($binding->entry_mode)->toBe(CampaignEntryMode::ReusablePaymentQr)
        ->and($binding->amount_mode)->toBe(CampaignPaymentAmountMode::Fixed)
        ->and($binding->fixed_amount_minor)->toBe(12_200)
        ->and($binding->campaign_revision_id)->toBe($campaign->active_template_version_id)
        ->and($binding->campaign->is($campaign))->toBeTrue()
        ->and($binding->standingFundingAddress->is($address))->toBeTrue()
        ->and($binding->qrArtifact->is($artifact))->toBeTrue()
        ->and($replayed->is($binding))->toBeTrue()
        ->and($replayed->monitoringControl()->sole()->mode)->toBe(CampaignPaymentMonitoringMode::Paused)
        ->and(CampaignPaymentQrBinding::query()->count())->toBe(1);

    expect(fn () => $binding->forceFill(['fixed_amount_minor' => 1])->save())
        ->toThrow(LogicException::class, 'immutable');
    expect(fn () => $binding->delete())
        ->toThrow(LogicException::class, 'cannot be deleted');
});

it('rejects ordinary endpoint campaigns and conflicting revision bindings', function (): void {
    $owner = campaignPaymentQrOwner();
    $ordinary = campaignPaymentQrCampaign($owner, CampaignEntryMode::PayCodeOnOpen);
    [$address, $artifact] = campaignPaymentQrAddress($owner);

    expect(fn () => app(BindCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $ordinary,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Open,
    ))->toThrow(ValidationException::class, 'reusable-payment-QR');

    $campaign = campaignPaymentQrCampaign($owner, CampaignEntryMode::ReusablePaymentQr);
    $action = app(BindCampaignPaymentQr::class);
    $action->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Open,
        permittedPaymentRules: ['allowed_rails' => ['INSTAPAY']],
    );

    expect(fn () => $action->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Open,
        permittedPaymentRules: ['allowed_rails' => ['PESONET']],
    ))->toThrow(ValidationException::class, 'already bound');
});

it('rejects unsupported payment rule keys before binding persistence', function (string $rule): void {
    $owner = campaignPaymentQrOwner();
    $campaign = campaignPaymentQrCampaign($owner, CampaignEntryMode::ReusablePaymentQr);
    [$address, $artifact] = campaignPaymentQrAddress($owner);

    expect(fn () => app(BindCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Open,
        permittedPaymentRules: [$rule => ['INSTAPAY']],
    ))->toThrow(ValidationException::class, 'Unsupported campaign payment rule');

    expect(CampaignPaymentQrBinding::query()->count())->toBe(0);
})->with([
    'legacy rails alias' => 'rails',
    'unimplemented institutions' => 'allowed_institutions',
    'unimplemented payer applications' => 'payer_applications',
]);

it('requires an active payment-purpose static QR and coherent amount availability', function (): void {
    $owner = campaignPaymentQrOwner();
    $campaign = campaignPaymentQrCampaign($owner, CampaignEntryMode::ReusablePaymentQr);
    [$address, $artifact] = campaignPaymentQrAddress($owner, FundingAddressPurpose::AccountFunding);

    expect(fn () => app(BindCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: 0,
        availableFrom: CarbonImmutable::parse('2026-09-24T00:00:00Z'),
        availableUntil: CarbonImmutable::parse('2026-09-23T00:00:00Z'),
    ))->toThrow(ValidationException::class, 'payment-purpose QR');
});

it('quarantines adverse and incompatible campaign payment evidence without financial effects', function (): void {
    $owner = campaignPaymentQrOwner();
    $campaign = campaignPaymentQrCampaign($owner, CampaignEntryMode::ReusablePaymentQr);
    [$address, $artifact] = campaignPaymentQrAddress($owner);
    $binding = app(BindCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Open,
    );
    $before = campaignPaymentFinancialCounts();

    $returned = campaignPaymentObservation($address, 'transaction-returned', 'returned');
    $first = app(InspectCampaignPaymentEvidence::class)->handle($binding, $returned);
    $replayed = app(InspectCampaignPaymentEvidence::class)->handle($binding, $returned);
    $settled = campaignPaymentObservation($address, 'transaction-conflict', 'settled');
    campaignPaymentObservation($address, 'transaction-conflict', 'returned');
    $incompatible = app(InspectCampaignPaymentEvidence::class)->handle($binding, $settled);

    expect($first)->not->toBeNull()
        ->and($first?->reason_code)->toBe('adverse_status')
        ->and($first?->reason_detail)->toBe('returned')
        ->and($replayed?->is($first))->toBeTrue()
        ->and($incompatible?->reason_code)->toBe('incompatible_evidence')
        ->and($incompatible?->reason_detail)->toBe('status_transition:settled:returned')
        ->and(CampaignPaymentEvidenceQuarantine::query()->count())->toBe(2)
        ->and(campaignPaymentFinancialCounts())->toBe($before);

    expect(fn () => $first?->forceFill(['reason_code' => 'changed'])->save())
        ->toThrow(LogicException::class, 'immutable');
    expect(fn () => $first?->delete())
        ->toThrow(LogicException::class, 'cannot be deleted');
});

it('keeps compatible evidence clear and exposes only aggregate campaign attention', function (): void {
    $owner = campaignPaymentQrOwner();
    $campaign = campaignPaymentQrCampaign($owner, CampaignEntryMode::ReusablePaymentQr);
    [$address, $artifact] = campaignPaymentQrAddress($owner);
    $binding = app(BindCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Open,
    );

    $settled = campaignPaymentObservation($address, 'transaction-settled', 'settled');
    $unknown = campaignPaymentObservation($address, 'transaction-unknown', 'mystery');

    expect(app(InspectCampaignPaymentEvidence::class)->handle($binding, $settled))->toBeNull();
    app(InspectCampaignPaymentEvidence::class)->handle($binding, $unknown);

    $attention = app(CampaignPaymentEvidenceAttentionReadModel::class)
        ->forCampaigns(LeadCampaign::query()->whereKey($campaign->getKey())->get());
    $row = $attention[$campaign->getKey()];

    expect($row)->toMatchArray([
        'count' => 1,
        'status' => 'needs_attention',
        'label' => 'Needs attention',
        'latest_reason' => 'unknown_status',
    ])
        ->and(json_encode($row))->not->toContain('transaction-unknown')
        ->and(json_encode($row))->not->toContain('provider_transaction');
});

it('recognizes one qualifying fixed campaign payment exactly once and emits a redacted DTO event', function (): void {
    $owner = campaignPaymentQrOwner();
    $campaign = campaignPaymentQrCampaign($owner, CampaignEntryMode::ReusablePaymentQr);
    [$address, $artifact] = campaignPaymentQrAddress($owner);
    $binding = app(BindCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: 12_200,
        permittedPaymentRules: [
            'allowed_rails' => ['INSTAPAY'],
            'maximum_payments' => 5,
        ],
    );
    $observation = campaignPaymentObservation($address, 'transaction-recognized', 'settled');
    $before = campaignPaymentFinancialCounts();
    Event::fake([CampaignPaymentRecognized::class]);

    $first = app(RecognizeQualifyingCampaignPayment::class)->handle($binding, $observation);
    $replayed = app(RecognizeQualifyingCampaignPayment::class)->handle($binding, $observation);

    expect($first->recognized())->toBeTrue()
        ->and($replayed->recognition?->is($first->recognition))->toBeTrue()
        ->and(CampaignPaymentRecognition::query()->count())->toBe(1)
        ->and(CampaignPaymentEvidenceQuarantine::query()->count())->toBe(0)
        ->and(campaignPaymentFinancialCounts())->toBe($before);

    Event::assertDispatchedTimes(CampaignPaymentRecognized::class, 1);
    Event::assertDispatched(CampaignPaymentRecognized::class, function (
        CampaignPaymentRecognized $event,
    ): bool {
        $payload = json_encode($event->broadcastWith(), JSON_THROW_ON_ERROR);

        return $event->recognition->grossAmountMinor === 12_200
            && ! str_contains($payload, 'transaction-recognized')
            && ! str_contains($payload, 'provider_transaction')
            && ! str_contains($payload, 'payer');
    });

    expect(fn () => $first->recognition?->forceFill(['gross_amount_minor' => 1])->save())
        ->toThrow(LogicException::class, 'immutable');
    expect(fn () => $first->recognition?->delete())
        ->toThrow(LogicException::class, 'cannot be deleted');
});

it('cuts over one existing QR without changing rules for recognized or in-flight payments', function (): void {
    $owner = campaignPaymentQrOwner();
    $campaign = campaignPaymentQrCampaign($owner, CampaignEntryMode::ReusablePaymentQr);
    [$address, $artifact] = campaignPaymentQrAddress($owner);
    $rules = ['shirt_claim' => CollectionShirtClaim::choices('White, Blue', 'M, XL', 'Blue', 'XL')];
    $binding = app(BindCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: 12_200,
        permittedPaymentRules: $rules,
    );
    $rules = $binding->fresh()->permitted_payment_rules;
    $recognize = app(RecognizeQualifyingCampaignPayment::class);
    Event::fake([CampaignPaymentRecognized::class]);
    $this->travel(2)->minutes();
    $priorTime = now()->toImmutable()->subMinute();
    $prior = campaignPaymentObservation($address, 'before-cutover', 'settled');
    $earlier = $recognize->handle($binding, $prior)->recognition;
    $pending = campaignPaymentObservation($address, 'in-flight-cutover', 'pending', occurredAt: $priorTime);
    expect($recognize->handle($binding, $pending)->recognized())->toBeFalse();

    $command = 'xchange:campaigns:enable-settlement-pay-codes';
    $arguments = ['binding' => $binding->reference, 'amount-minor' => '12200'];
    $this->artisan($command, $arguments)->assertExitCode(2);
    $this->artisan($command, [...$arguments, 'amount-minor' => '50000', '--confirm' => true])->assertExitCode(1);
    $this->artisan($command, [...$arguments, '--confirm' => true])->assertExitCode(0);
    $cutover = DB::table('x_change_campaign_settlement_cutovers')->where('binding_id', $binding->id)->value('effective_at');
    $this->travel(2)->minutes();
    $this->artisan($command, [...$arguments, '--confirm' => true])->assertExitCode(0);

    $late = campaignPaymentObservation($address, 'in-flight-cutover', 'settled', occurredAt: $priorTime);
    $lateUnseen = campaignPaymentObservation($address, 'unseen-before-cutover', 'settled', occurredAt: $priorTime);
    $after = campaignPaymentObservation($address, 'after-cutover', 'settled');
    $future = $recognize->handle($binding, $after)->recognition;

    expect($earlier->paymentRules())->toBe($rules)
        ->and($recognize->handle($binding, $prior)->recognition?->is($earlier))->toBeTrue()
        ->and($recognize->handle($binding, $late)->recognition?->paymentRules())->toBe($rules)
        ->and($recognize->handle($binding, $lateUnseen)->recognition?->paymentRules())->toBe($rules)
        ->and($future?->paymentRules())->toBe([...$rules, 'settlement_pay_code' => ['destination' => null]])
        ->and($recognize->handle($binding, $after)->recognition?->is($future))->toBeTrue()
        ->and($binding->fresh()->permitted_payment_rules)->toBe($rules)
        ->and($binding->fresh()->qrArtifact->is($artifact))->toBeTrue()
        ->and($binding->fresh()->standingFundingAddress->is($address))->toBeTrue()
        ->and(DB::table('x_change_campaign_settlement_cutovers')->sole()->effective_at)->toBe($cutover);

    Event::assertDispatchedTimes(CampaignPaymentRecognized::class, 4);
});

it('waits for settlement and quarantines terminal payments that fail binding rules', function (): void {
    $owner = campaignPaymentQrOwner();
    $campaign = campaignPaymentQrCampaign($owner, CampaignEntryMode::ReusablePaymentQr);
    [$address, $artifact] = campaignPaymentQrAddress($owner);
    $binding = app(BindCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: 10_000,
        permittedPaymentRules: ['allowed_rails' => ['INSTAPAY']],
    );
    $pending = campaignPaymentObservation($address, 'transaction-rule-failure', 'pending');

    $waiting = app(RecognizeQualifyingCampaignPayment::class)->handle($binding, $pending);
    $this->travel(2)->seconds();
    $settled = campaignPaymentObservation($address, 'transaction-rule-failure', 'settled', occurredAt: $pending->occurredAtInstant());
    $rejected = app(RecognizeQualifyingCampaignPayment::class)->handle($binding, $settled);

    expect($waiting->recognized())->toBeFalse()
        ->and($waiting->quarantined())->toBeFalse()
        ->and($rejected->quarantined())->toBeTrue()
        ->and($rejected->quarantine?->reason_code)->toBe('qualification_rejected')
        ->and($rejected->quarantine?->reason_detail)->toBe('fixed_amount_mismatch')
        ->and(CampaignPaymentRecognition::query()->count())->toBe(0);
});

it('enforces the maximum qualifying payments rule under the binding lock', function (): void {
    $owner = campaignPaymentQrOwner();
    $campaign = campaignPaymentQrCampaign($owner, CampaignEntryMode::ReusablePaymentQr);
    [$address, $artifact] = campaignPaymentQrAddress($owner);
    $binding = app(BindCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Open,
        permittedPaymentRules: ['maximum_payments' => 1],
    );

    $first = app(RecognizeQualifyingCampaignPayment::class)->handle(
        $binding,
        campaignPaymentObservation($address, 'transaction-limit-1', 'settled'),
    );
    $second = app(RecognizeQualifyingCampaignPayment::class)->handle(
        $binding,
        campaignPaymentObservation($address, 'transaction-limit-2', 'settled'),
    );

    expect($first->recognized())->toBeTrue()
        ->and($second->quarantined())->toBeTrue()
        ->and($second->quarantine?->reason_detail)->toBe('maximum_payments_reached')
        ->and(CampaignPaymentRecognition::query()->count())->toBe(1);
});

it('atomically binds recognized payment to immutable provisional coverage and envelope', function (): void {
    configureCampaignCoverageTestDriver();
    [$recognition] = recognizedCampaignPayment();
    $before = campaignPaymentFinancialCounts();
    $terms = campaignCoverageTerms($recognition);
    Event::fake([ProvisionalCoverageBound::class]);

    $first = app(BindProvisionalCoverage::class)->handle($recognition, $terms);
    $replayed = app(BindProvisionalCoverage::class)->handle($recognition, $terms);

    expect($first->created)->toBeTrue()
        ->and($replayed->created)->toBeFalse()
        ->and($replayed->coverage->is($first->coverage))->toBeTrue()
        ->and($replayed->envelope->is($first->envelope))->toBeTrue()
        ->and(ProvisionalCoverage::query()->count())->toBe(1)
        ->and(Envelope::query()->count())->toBe(1)
        ->and(EnvelopePayloadVersion::query()->count())->toBe(1)
        ->and($first->envelope->payload_version)->toBe(1)
        ->and($first->envelope->reference_type)->toBe($recognition::class)
        ->and((int) $first->envelope->reference_id)->toBe($recognition->getKey())
        ->and(data_get($first->envelope->payload, 'coverage.coverage_reference'))
        ->toBe($first->coverage->reference)
        ->and(campaignPaymentFinancialCounts())->toBe($before);

    Event::assertDispatchedTimes(ProvisionalCoverageBound::class, 1);
    Event::assertDispatched(ProvisionalCoverageBound::class, function (
        ProvisionalCoverageBound $event,
    ): bool {
        $payload = json_encode($event->broadcastWith(), JSON_THROW_ON_ERROR);

        return ! str_contains($payload, 'transaction-coverage')
            && ! str_contains($payload, 'provider_transaction')
            && ! str_contains($payload, 'authority_reference')
            && ! str_contains($payload, 'payer');
    });

    expect(fn () => $first->coverage->forceFill(['coverage_type' => 'changed'])->save())
        ->toThrow(LogicException::class, 'immutable');
    expect(fn () => $first->coverage->delete())
        ->toThrow(LogicException::class, 'cannot be deleted');
});

it('rejects conflicting coverage replay without changing the original facts', function (): void {
    configureCampaignCoverageTestDriver();
    [$recognition] = recognizedCampaignPayment();
    $action = app(BindProvisionalCoverage::class);
    $first = $action->handle($recognition, campaignCoverageTerms($recognition));
    $conflict = campaignCoverageTerms($recognition, ['plan' => 'different']);

    expect(fn () => $action->handle($recognition, $conflict))
        ->toThrow(InvalidArgumentException::class, 'does not match')
        ->and(ProvisionalCoverage::query()->count())->toBe(1)
        ->and(Envelope::query()->count())->toBe(1)
        ->and(EnvelopePayloadVersion::query()->count())->toBe(1)
        ->and(ProvisionalCoverage::query()->sole()->is($first->coverage))->toBeTrue();
});

it('rolls back the envelope when provisional coverage persistence fails', function (): void {
    configureCampaignCoverageTestDriver();
    [$recognition] = recognizedCampaignPayment();
    Event::listen('eloquent.creating: '.ProvisionalCoverage::class, function (): never {
        throw new RuntimeException('forced coverage persistence failure');
    });

    expect(fn () => app(BindProvisionalCoverage::class)->handle(
        $recognition,
        campaignCoverageTerms($recognition),
    ))->toThrow(RuntimeException::class, 'forced coverage persistence failure')
        ->and(ProvisionalCoverage::query()->count())->toBe(0)
        ->and(Envelope::query()->count())->toBe(0)
        ->and(EnvelopePayloadVersion::query()->count())->toBe(0);
});

it('uses an explicitly selected driver to orchestrate coverage and converges on replay', function (): void {
    configureCampaignCoverageTestDriver();
    [$recognition] = recognizedCampaignPayment();
    $before = campaignPaymentFinancialCounts();
    $driver = new FakeCampaignCoverageDriver(
        id: 'campaign-provisional-coverage',
        version: '1.0.0',
        decision: CampaignCoverageDecisionData::eligible(
            campaignCoverageTerms($recognition),
            'recognized_payment_qualified',
        ),
    );
    $orchestrate = campaignCoverageOrchestrator($driver);

    $first = $orchestrate->handle(
        $recognition,
        'campaign-provisional-coverage',
        '1.0.0',
    );
    $replayed = $orchestrate->handle(
        $recognition,
        'campaign-provisional-coverage',
        '1.0.0',
    );

    expect($first->decision->eligible)->toBeTrue()
        ->and($first->decision->reasonCode)->toBe('recognized_payment_qualified')
        ->and($first->bound())->toBeTrue()
        ->and($first->binding?->created)->toBeTrue()
        ->and($replayed->binding?->created)->toBeFalse()
        ->and($replayed->binding?->coverage->is($first->binding?->coverage))->toBeTrue()
        ->and($driver->calls)->toBe(2)
        ->and(ProvisionalCoverage::query()->count())->toBe(1)
        ->and(Envelope::query()->count())->toBe(1)
        ->and(campaignPaymentFinancialCounts())->toBe($before);
});

it('separates the AUI premium from the insured amount and starts 24-hour coverage at settlement', function (): void {
    [$recognition] = recognizedCampaignPayment(5_000);
    $campaign = $recognition->campaignRecord();
    $campaign->forceFill([
        'settings' => [
            'entry_mode' => CampaignEntryMode::ReusablePaymentQr->value,
            'scenario_run' => [
                'reference' => 'RUN-AUI-PRODUCT-TERMS',
                'scenario' => 'aui_on_demand_insurance_payment',
                'envelope_driver_id' => AuiPersonalAccidentCampaignCoverageDriver::DRIVER_ID,
                'envelope_driver_version' => AuiPersonalAccidentCampaignCoverageDriver::DRIVER_VERSION,
                'product' => [
                    'name' => 'Cubao to Lucena Personal Accident Plan',
                    'premium_minor' => 5_000,
                    'insured_amount_minor' => 500_000,
                    'currency' => 'PHP',
                    'coverage_duration_hours' => 24,
                ],
            ],
        ],
    ])->save();

    $decision = app(AuiPersonalAccidentCampaignCoverageDriver::class)->decide($recognition);

    expect($decision->eligible)->toBeTrue()
        ->and($decision->terms?->coverageAmountMinor)->toBe(500_000)
        ->and($decision->terms?->effectiveAt?->equalTo($recognition->settled_at))->toBeTrue()
        ->and($decision->terms?->expiresAt?->equalTo($recognition->settled_at?->addHours(24)))->toBeTrue()
        ->and($decision->terms?->terms)->toMatchArray([
            'plan' => 'Cubao to Lucena Personal Accident Plan',
            'premium_minor' => 5_000,
            'coverage_duration_hours' => 24,
        ]);
});

it('rejects an AUI payment that does not match the configured premium', function (): void {
    [$recognition] = recognizedCampaignPayment(4_999);
    $campaign = $recognition->campaignRecord();
    $campaign->forceFill([
        'settings' => [
            'entry_mode' => CampaignEntryMode::ReusablePaymentQr->value,
            'scenario_run' => [
                'reference' => 'RUN-AUI-PREMIUM-MISMATCH',
                'scenario' => 'aui_on_demand_insurance_payment',
                'envelope_driver_id' => AuiPersonalAccidentCampaignCoverageDriver::DRIVER_ID,
                'envelope_driver_version' => AuiPersonalAccidentCampaignCoverageDriver::DRIVER_VERSION,
                'product' => [
                    'name' => 'Cubao to Lucena Personal Accident Plan',
                    'premium_minor' => 5_000,
                    'insured_amount_minor' => 500_000,
                    'currency' => 'PHP',
                    'coverage_duration_hours' => 24,
                ],
            ],
        ],
    ])->save();

    $decision = app(AuiPersonalAccidentCampaignCoverageDriver::class)->decide($recognition);

    expect($decision->eligible)->toBeFalse()
        ->and($decision->reasonCode)->toBe('campaign_or_payment_not_qualified');
});

it('stops an ineligible driver decision before persistence', function (): void {
    configureCampaignCoverageTestDriver();
    [$recognition] = recognizedCampaignPayment();
    $driver = new FakeCampaignCoverageDriver(
        id: 'campaign-provisional-coverage',
        version: '1.0.0',
        decision: CampaignCoverageDecisionData::ineligible('outside_driver_rules'),
    );

    $result = campaignCoverageOrchestrator($driver)->handle(
        $recognition,
        'campaign-provisional-coverage',
        '1.0.0',
    );

    expect($result->decision->eligible)->toBeFalse()
        ->and($result->decision->reasonCode)->toBe('outside_driver_rules')
        ->and($result->bound())->toBeFalse()
        ->and($driver->calls)->toBe(1)
        ->and(ProvisionalCoverage::query()->count())->toBe(0)
        ->and(Envelope::query()->count())->toBe(0);
});

it('fails closed for unavailable or identity-mismatched campaign coverage drivers', function (): void {
    configureCampaignCoverageTestDriver();
    [$recognition] = recognizedCampaignPayment();
    $driver = new FakeCampaignCoverageDriver(
        id: 'campaign-provisional-coverage',
        version: '1.0.0',
        decision: CampaignCoverageDecisionData::eligible(
            new ProvisionalCoverageTermsData(
                driverId: 'different-driver',
                driverVersion: '1.0.0',
                coverageType: 'provisional-service-coverage',
                currency: 'PHP',
                effectiveAt: $recognition->settled_at,
                authorization: [
                    'authority' => 'campaign-driver',
                    'authority_reference' => 'test-authorization',
                ],
            ),
        ),
    );
    $orchestrate = campaignCoverageOrchestrator($driver);

    expect(fn () => $orchestrate->handle(
        $recognition,
        'campaign-provisional-coverage',
        '2.0.0',
    ))->toThrow(CampaignCoverageDriverUnavailable::class)
        ->and(fn () => $orchestrate->handle(
            $recognition,
            'campaign-provisional-coverage',
            '1.0.0',
        ))->toThrow(InvalidArgumentException::class, 'different driver identity')
        ->and(ProvisionalCoverage::query()->count())->toBe(0)
        ->and(Envelope::query()->count())->toBe(0);
});

it('leaves no coverage facts when a campaign coverage driver fails', function (): void {
    configureCampaignCoverageTestDriver();
    [$recognition] = recognizedCampaignPayment();
    $driver = new FakeCampaignCoverageDriver(
        id: 'campaign-provisional-coverage',
        version: '1.0.0',
        failure: new RuntimeException('driver evaluation failed'),
    );

    expect(fn () => campaignCoverageOrchestrator($driver)->handle(
        $recognition,
        'campaign-provisional-coverage',
        '1.0.0',
    ))->toThrow(RuntimeException::class, 'driver evaluation failed')
        ->and(ProvisionalCoverage::query()->count())->toBe(0)
        ->and(Envelope::query()->count())->toBe(0);
});

it('issues exactly one zero-denominated completion Pay Code without moving money', function (): void {
    configureCampaignCoverageTestDriver();
    [$recognition, $binding] = recognizedCampaignPayment();
    $bound = app(BindProvisionalCoverage::class)->handle(
        $recognition,
        campaignCoverageTerms($recognition),
    );
    $owner = $binding->standingFundingAddress->owner;
    $instructions = new CompletionPayCodeInstructionsData(
        applicantFields: ['name', 'mobile'],
        message: 'Complete the remaining application details.',
    );
    $before = campaignPaymentFinancialCounts();
    $walletValueBefore = (int) Transaction::query()->sum('amount');
    Event::fake([CompletionPayCodeIssued::class]);

    $first = app(IssueCompletionPayCode::class)->handle($bound->coverage, $owner, $instructions);
    $replayed = app(IssueCompletionPayCode::class)->handle($bound->coverage, $owner, $instructions);

    expect($first->created)->toBeTrue()
        ->and($replayed->created)->toBeFalse()
        ->and($replayed->voucher->is($first->voucher))->toBeTrue()
        ->and(CompletionPayCodeIssuance::query()->count())->toBe(1)
        ->and(Voucher::query()->whereKey($first->voucher->getKey())->count())->toBe(1)
        ->and((float) data_get($first->voucher->instructions, 'cash.amount'))->toBe(0.0)
        ->and(data_get($first->voucher->metadata, 'instructions.execution.driver'))
        ->toBe('campaign_coverage_completion')
        ->and(data_get($first->voucher->metadata, 'instructions.execution.metadata.post_redemption.mode'))
        ->toBe('execution_only')
        ->and(data_get($first->voucher->metadata, 'instructions.claim.default_outcome'))
        ->toBe('envelope_completion')
        ->and(AccountFundingReceipt::query()->count())->toBe($before['account_funding_receipts'])
        ->and(FundingSettlement::query()->count())->toBe($before['funding_settlements'])
        ->and(TreasuryInventoryOperation::query()->count())->toBe($before['treasury_operations'])
        ->and((int) Transaction::query()->sum('amount'))->toBe($walletValueBefore);

    Event::assertDispatchedTimes(CompletionPayCodeIssued::class, 1);
    Event::assertDispatched(CompletionPayCodeIssued::class, function (CompletionPayCodeIssued $event): bool {
        $payload = json_encode($event->payload, JSON_THROW_ON_ERROR);

        return ! str_contains($payload, 'provider_transaction')
            && ! str_contains($payload, 'authority_reference')
            && ! str_contains($payload, 'payer');
    });

    expect(fn () => $first->issuance->forceFill(['driver_version' => 'changed'])->save())
        ->toThrow(LogicException::class, 'immutable');
});

it('rejects completion issuance conflicts and issuer mismatches', function (): void {
    configureCampaignCoverageTestDriver();
    [$recognition, $binding] = recognizedCampaignPayment();
    $bound = app(BindProvisionalCoverage::class)->handle($recognition, campaignCoverageTerms($recognition));
    $owner = $binding->standingFundingAddress->owner;
    $action = app(IssueCompletionPayCode::class);
    $action->handle($bound->coverage, $owner, new CompletionPayCodeInstructionsData(['name']));

    expect(fn () => $action->handle(
        $bound->coverage,
        $owner,
        new CompletionPayCodeInstructionsData(['name', 'mobile']),
    ))->toThrow(InvalidArgumentException::class, 'does not match')
        ->and(fn () => $action->handle(
            $bound->coverage,
            actingAsTestUser(),
            new CompletionPayCodeInstructionsData(['name']),
        ))->toThrow(InvalidArgumentException::class, 'must own')
        ->and(CompletionPayCodeIssuance::query()->count())->toBe(1);
});

it('compiles payment completion with a locked payer mobile and no payout fields', function (): void {
    Queue::fake();
    config()->set('form-flow.handlers.otp', OtpHandler::class);
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $voucher = $recognition->provisionalCoverage->completionPayCodeIssuance->voucher;
    $workflow = app(ClaimWorkflowResolverContract::class)->resolve($voucher);
    app()->instance(LBHurtado\FormFlowManager\Services\DriverService::class, new class extends LBHurtado\FormFlowManager\Services\DriverService
    {
        public function __construct()
        {
            $this->config = Yaml::parseFile(__DIR__.'/../../../../config/form-flow-drivers/voucher-redemption.yaml');
        }
    });
    $flow = app(VoucherClaimFlowCompiler::class)->compile($voucher)->instructions->toArray();
    $walletStep = collect($flow['steps'])->first(fn ($step) => data_get($step, 'config.step_name') === 'wallet_info');
    $fields = collect($walletStep['config']['fields'])->keyBy('name');
    expect($workflow->key)->toBe('campaign.coverage-completion.v1')
        ->and($workflow->requires_destination)->toBeFalse()
        ->and($workflow->requires_amount)->toBeFalse()
        ->and($workflow->review['bound_mobile'])->toBe('639173011987')
        ->and(data_get($voucher->metadata, 'instructions.cash.validation.mobile'))->toBe('639173011987')
        ->and($fields->keys()->all())->not->toContain('bank_code', 'account_number', 'settlement_rail', 'amount')
        ->and($fields['mobile']['default'])->toBe('639173011987')
        ->and($fields['mobile']['readonly'])->toBeTrue()
        ->and($fields['mobile']['persist'])->toBeFalse()
        ->and($fields['mobile'])->not->toHaveKey('group')
        ->and($walletStep['config']['title'])->toBe('Complete Your Details')
        ->and($walletStep['config']['claim_workflow']['title'])->toBe('Payment received')
        ->and($walletStep['config']['claim_workflow']['confirmation_label'])->toBe('Continue')
        ->and($flow['metadata']['claim_workflow']['confirmation_label'])->toBe('Submit Details')
        ->and($workflow->confirmation_title)->toBe('Review your details')
        ->and($fields['mobile']['validation'])->toContain('in:639173011987,+639173011987,09173011987')
        ->and(collect($flow['steps'])->pluck('handler')->all())->not->toContain('otp')
        ->and($voucher->expires_at->equalTo($voucher->created_at->addHours(12)))->toBeTrue();

    $step = FormFlowStepData::from($walletStep);
    $handler = app(FormHandler::class);
    foreach (['639173011987', '+639173011987', '09173011987'] as $mobile) {
        expect($handler->validateStep($step, ['mobile' => $mobile]))->toBeTrue();
    }
    expect(fn () => $handler->validateStep($step, ['mobile' => '639175180722']))
        ->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('completes wallet campaign details without OTP evidence and without a second claim', function (string $institution, string $mobile): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => $institution,
        'payer_account_ciphertext' => $mobile,
    ]);
    $job = new AdvanceCampaignPaymentLifecycleJob($recognition->reference);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);
    $issuance = $recognition->provisionalCoverage->completionPayCodeIssuance;
    $voucher = $issuance->voucher;
    $before = campaignPaymentFinancialCounts();
    $inputs = [
        'mobile' => $mobile, 'name' => 'Demo Applicant',
        'email' => 'demo@example.test', 'address' => 'Test address', 'birth_date' => '1990-01-01',
    ];
    $preparedClaim = new PreparedCompiledClaimData($voucher->code, $voucher->getKey(), $inputs);
    $result = app(SubmitCompiledFormClaim::class)->handle($voucher, $preparedClaim);
    $claim = $voucher->claims()->sole();
    $projection = CompletionClaimEvidenceProjection::query()->sole();
    $prepared = app(PrepareCampaignPolicyCompletion::class)->handle($projection);

    expect($result->claimed)->toBeTrue()
        ->and($issuance->requirements_snapshot['requires_otp'])->toBeFalse()
        ->and($voucher->refresh()->redeemed_at)->not->toBeNull()
        ->and($voucher->instructions->inputs->fields)->not->toContain('otp')
        ->and($claim->evidence()->where('requirement_key', 'otp')->exists())->toBeFalse()
        ->and(array_keys($prepared->privateApplicantEvidence()))->toBe(['address', 'birth_date', 'email', 'mobile', 'name'])
        ->and(CompletionPayCodeIssuance::query()->count())->toBe(1)
        ->and(campaignPaymentFinancialCounts())->toBe($before);

    $replay = app(CampaignCoverageCompletionExecutionDriver::class)->execute(ExecutionContextData::fromRedemption(
        $voucher, Contact::query()->where('mobile', '09173011987')->firstOrFail(), $voucher->code,
    ));
    expect($replay->successful)->toBeFalse()
        ->and($voucher->claims()->count())->toBe(1)
        ->and(CompletionClaimEvidenceProjection::query()->count())->toBe(1);
    Http::assertNothingSent();
})->with([
    'GCash' => ['GXCHPHM2XXX', '09173011987'],
    'Maya' => ['PAPHPHM1XXX', '639173011987'],
]);

it('retains OTP for unknown or malformed campaign payer accounts', function (array $payer): void {
    Queue::fake();
    config()->set('form-flow.handlers.otp', OtpHandler::class);
    [$recognition] = auiRecognizedPaymentForContinuation($payer);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $issuance = $recognition->provisionalCoverage->completionPayCodeIssuance;
    expect($issuance->requirements_snapshot['requires_otp'])->toBeTrue();
    app()->instance(LBHurtado\FormFlowManager\Services\DriverService::class, new class extends LBHurtado\FormFlowManager\Services\DriverService
    {
        public function __construct()
        {
            $this->config = Yaml::parseFile(__DIR__.'/../../../../config/form-flow-drivers/voucher-redemption.yaml');
        }
    });
    $flow = app(VoucherClaimFlowCompiler::class)->compile($issuance->voucher)->instructions->toArray();
    expect(collect($flow['steps'])->pluck('handler')->all())->toContain('otp');
    Http::assertNothingSent();
})->with([
    'no payer' => [[]],
    'other bank' => [['payer_institution_ciphertext' => 'BNORPHMMXXX', 'payer_account_ciphertext' => '09173011987']],
    'malformed wallet mobile' => [['payer_institution_ciphertext' => 'GCASH', 'payer_account_ciphertext' => '123']],
]);

it('preserves an existing OTP completion issuance on lifecycle retry', function (): void {
    Queue::fake();
    [$recognition, $binding] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'GCASH', 'payer_account_ciphertext' => '09173011987',
    ]);
    $bound = app(OrchestrateProvisionalCoverage::class)->handle(
        $recognition, AuiPersonalAccidentCampaignCoverageDriver::DRIVER_ID, AuiPersonalAccidentCampaignCoverageDriver::DRIVER_VERSION,
    )->binding;
    $issued = app(IssueCompletionPayCode::class)->handle(
        $bound->coverage, $binding->standingFundingAddress->owner,
        new CompletionPayCodeInstructionsData(
            ['name', 'mobile', 'email', 'address', 'birth_date'], requiresOtp: true,
            prefix: 'POLI', message: 'Complete your personal details to prepare your policy.',
        ),
    );
    $originalExpiry = $issued->voucher->expires_at->toIso8601String();
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    expect(CompletionPayCodeIssuance::query()->count())->toBe(1)
        ->and($issued->issuance->refresh()->requirements_snapshot['requires_otp'])->toBeTrue()
        ->and($issued->voucher->refresh()->expires_at->toIso8601String())->toBe($originalExpiry);
    Http::assertNothingSent();
});

it('suggests the wallet sender name and saves the claimant confirmed name to the existing contact', function (string $institution): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_name_ciphertext' => 'Payment Sender',
        'payer_institution_ciphertext' => $institution,
        'payer_account_ciphertext' => '09173011987',
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $voucher = $recognition->provisionalCoverage->completionPayCodeIssuance->voucher;
    app()->instance(LBHurtado\FormFlowManager\Services\DriverService::class, new class extends LBHurtado\FormFlowManager\Services\DriverService
    {
        public function __construct()
        {
            $this->config = Yaml::parseFile(__DIR__.'/../../../../config/form-flow-drivers/voucher-redemption.yaml');
        }
    });

    $compiled = app(VoucherClaimFlowCompiler::class)->compile($voucher);
    $flow = $compiled->instructions->toArray();
    $formPhase = collect($compiled->experience->toArray()['phases'])->firstWhere('key', 'form_flow');
    $preparedFlow = app(DefaultRedemptionFlowPreparationService::class)->prepare($voucher);
    $bioStep = collect($flow['steps'])->first(fn (array $step): bool => data_get($step, 'config.step_name') === 'bio_fields');
    $nameField = collect(data_get($bioStep, 'config.fields', []))->firstWhere('name', 'full_name');

    expect($formPhase['source'])->toBe('campaign-payment-completion.yaml')
        ->and($preparedFlow->profile->driver_name)->toBe('campaign-payment-completion')
        ->and($preparedFlow->flow->driver_name)->toBe('campaign-payment-completion')
        ->and($nameField['default'])->toBe('Payment Sender')
        ->and($nameField['readonly'] ?? false)->toBeFalse();

    $collected = app(FormFlowClaimPayloadNormalizer::class)->normalize([
        'wallet_info' => ['mobile' => '09173011987'],
        'bio_fields' => [
            'full_name' => 'Confirmed Beneficiary',
            'email' => 'demo@example.test',
            'address' => 'Test address',
            'birth_date' => '1990-01-01',
        ],
    ]);
    expect($collected['inputs']['name'])->toBe('Confirmed Beneficiary');

    $result = app(SubmitCompiledFormClaim::class)->handle($voucher, new PreparedCompiledClaimData(
        $voucher->code,
        $voucher->getKey(),
        $collected['inputs'],
    ));

    expect($result->claimed)->toBeTrue()
        ->and($voucher->fresh()->contact->name)->toBe('Confirmed Beneficiary')
        ->and($voucher->fresh()->contact->email)->toBe('demo@example.test')
        ->and($voucher->fresh()->contact->address)->toBe('Test address')
        ->and($voucher->fresh()->contact->birth_date)->toBe('1990-01-01')
        ->and($recognition->canonicalObservation->payer_name_ciphertext)->toBe('Payment Sender');
    Http::assertNothingSent();
})->with([
    'GCash' => 'GXCHPHM2XXX',
    'Maya' => 'PAPHPHM1XXX',
]);

it('keeps the ordinary name default without trusted wallet sender evidence', function (array $payer): void {
    Queue::fake();
    config()->set('form-flow.handlers.otp', OtpHandler::class);
    [$recognition] = auiRecognizedPaymentForContinuation($payer);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $voucher = $recognition->provisionalCoverage->completionPayCodeIssuance->voucher;
    $flow = app(VoucherClaimFlowCompiler::class)->compile($voucher)->instructions->toArray();
    $bioStep = collect($flow['steps'])->first(fn (array $step): bool => data_get($step, 'config.step_name') === 'bio_fields');
    $nameField = collect(data_get($bioStep, 'config.fields', []))->firstWhere('name', 'full_name');

    expect($nameField['default'])->toBe('$kyc_name')
        ->and($nameField)->not->toHaveKey('help_text');
    Http::assertNothingSent();
})->with([
    'other institution' => [[
        'payer_name_ciphertext' => 'Untrusted Sender',
        'payer_institution_ciphertext' => 'BNORPHMMXXX',
        'payer_account_ciphertext' => '09173011987',
    ]],
    'malformed mobile' => [[
        'payer_name_ciphertext' => 'Untrusted Sender',
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '123',
    ]],
    'blank sender name' => [[
        'payer_name_ciphertext' => '',
        'payer_institution_ciphertext' => 'PAPHPHM1XXX',
        'payer_account_ciphertext' => '09173011987',
    ]],
    'control character in name' => [[
        'payer_name_ciphertext' => "Untrusted\nSender",
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ]],
]);

it('does not expose saved contact details without a trusted payer mobile', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_name_ciphertext' => 'Other Sender',
        'payer_institution_ciphertext' => 'BNORPHMMXXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $contact = Contact::fromPhoneNumber(phone('09173011987', 'PH'));
    $contact->address = 'Private address';
    $contact->birth_date = '1990-01-01';
    $contact->save();

    $voucher = $recognition->provisionalCoverage->completionPayCodeIssuance->voucher;
    $flow = app(VoucherClaimFlowCompiler::class)->compile($voucher)->instructions->toArray();
    $bioStep = collect($flow['steps'])->first(fn (array $step): bool => data_get($step, 'config.step_name') === 'bio_fields');
    $fields = collect(data_get($bioStep, 'config.fields', []))->keyBy('name');

    expect($fields['address']['default'])->toBe('$kyc_addr')
        ->and($fields['birth_date']['default'])->toBe('$kyc_birth');
});

it('prefills contact details for a verified signed in claimant only when mobiles match', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'BNORPHMMXXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $voucher = $recognition->provisionalCoverage->completionPayCodeIssuance->voucher;
    $contact = Contact::fromPhoneNumber(phone('09173011987', 'PH'));
    $contact->address = 'Saved address';
    $contact->save();
    $user = User::query()->create([
        'name' => 'Verified claimant',
        'email' => 'verified@example.test',
        'password' => 'password',
    ]);
    $user->forceFill(['mobile' => '09173011987', 'mobile_verified_at' => now()])->save();
    $this->actingAs($user);

    $matched = app(VoucherClaimFlowCompiler::class)->compile($voucher, '09173011987')->instructions->toArray();
    $mismatched = app(VoucherClaimFlowCompiler::class)->compile($voucher, '09179999999')->instructions->toArray();
    $field = static function (array $flow): array {
        $bioStep = collect($flow['steps'])->first(fn (array $step): bool => data_get($step, 'config.step_name') === 'bio_fields');

        return collect(data_get($bioStep, 'config.fields', []))->firstWhere('name', 'address');
    };

    expect($field($matched)['default'])->toBe('Saved address')
        ->and($field($mismatched)['default'])->toBe('$kyc_addr');
});

it('does not use the payment sender name when KYC supplies the name', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_name_ciphertext' => 'Payment Sender',
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $voucher = $recognition->provisionalCoverage->completionPayCodeIssuance->voucher;
    $metadata = $voucher->metadata;
    data_set($metadata, 'instructions.inputs.fields', ['name', 'mobile', 'address', 'kyc']);
    $voucher->forceFill(['metadata' => $metadata])->save();
    $contact = Contact::fromPhoneNumber(phone('09173011987', 'PH'));
    $contact->name = 'Saved Contact Name';
    $contact->address = 'Saved address';
    $contact->save();
    app()->instance(LBHurtado\FormFlowManager\Services\DriverService::class, new class extends LBHurtado\FormFlowManager\Services\DriverService
    {
        public function __construct()
        {
            $this->config = Yaml::parseFile(__DIR__.'/../../../../config/form-flow-drivers/voucher-redemption.yaml');
        }
    });

    $flow = app(VoucherClaimFlowCompiler::class)->compile($voucher)->instructions->toArray();
    $bioStep = collect($flow['steps'])->first(fn (array $step): bool => data_get($step, 'config.step_name') === 'bio_fields');
    $nameField = collect(data_get($bioStep, 'config.fields', []))->firstWhere('name', 'full_name');
    $addressField = collect(data_get($bioStep, 'config.fields', []))->firstWhere('name', 'address');

    expect($nameField['default'])->toBe('$kyc_name')
        ->and($addressField['default'])->toBe('$kyc_addr');
    Http::assertNothingSent();
});

it('prefills a returning wallet payer from the contact profile bound to the payment mobile', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_name_ciphertext' => 'Wallet Sender',
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $voucher = $recognition->provisionalCoverage->completionPayCodeIssuance->voucher;
    $contact = Contact::fromPhoneNumber(phone('09173011987', 'PH'));
    $contact->name = 'Returning Beneficiary';
    $contact->email = 'returning@example.test';
    $contact->birth_date = '1990-01-01';
    $contact->address = 'Saved address';
    $contact->save();

    $flow = app(VoucherClaimFlowCompiler::class)->compile($voucher)->instructions->toArray();
    $bioStep = collect($flow['steps'])->first(fn (array $step): bool => data_get($step, 'config.step_name') === 'bio_fields');
    $fields = collect(data_get($bioStep, 'config.fields', []))->keyBy('name');

    expect($fields['full_name']['default'])->toBe('Returning Beneficiary')
        ->and($fields['email']['default'])->toBe('returning@example.test')
        ->and($fields['birth_date']['default'])->toBe('1990-01-01')
        ->and($fields['address']['default'])->toBe('Saved address');
});

it('preserves an existing contact name after a campaign completion claim', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_name_ciphertext' => 'Payment Sender',
        'payer_institution_ciphertext' => 'PAPHPHM1XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $voucher = $recognition->provisionalCoverage->completionPayCodeIssuance->voucher;
    $contact = Contact::fromPhoneNumber(phone('09173011987', 'PH'));
    $contact->name = 'Existing Contact Name';
    $contact->save();

    $result = app(SubmitCompiledFormClaim::class)->handle($voucher, new PreparedCompiledClaimData(
        $voucher->code,
        $voucher->getKey(),
        [
            'mobile' => '09173011987',
            'name' => 'New Claim Name',
            'email' => 'demo@example.test',
            'address' => 'Test address',
            'birth_date' => '1990-01-01',
        ],
    ));

    expect($result->claimed)->toBeTrue()
        ->and($voucher->fresh()->contact->is($contact))->toBeTrue()
        ->and($contact->fresh()->name)->toBe('Existing Contact Name')
        ->and($contact->fresh()->address)->toBe('Test address')
        ->and($contact->fresh()->birth_date)->toBe('1990-01-01');
    Http::assertNothingSent();
});

it('does not save a suggested contact name when completion redemption fails', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_name_ciphertext' => 'Payment Sender',
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $voucher = $recognition->provisionalCoverage->completionPayCodeIssuance->voucher;
    $contact = Contact::fromPhoneNumber(phone('09173011987', 'PH'));
    $default = Mockery::mock(DefaultExecutionDriver::class);
    $default->shouldReceive('execute')->once()->andReturn(ExecutionResultData::failed('default', 'redemption_rejected'));
    $result = (new CampaignCoverageCompletionExecutionDriver($default))->execute(
        ExecutionContextData::fromRedemption($voucher, $contact, $voucher->code, [
            'inputs' => [
                'name' => 'Confirmed Beneficiary',
                'email' => 'confirmed@example.test',
                'address' => 'Makati City',
                'birth_date' => '1990-01-01',
            ],
        ]),
    );

    expect($result->successful)->toBeFalse()
        ->and($contact->fresh()->name)->toBe('')
        ->and($voucher->fresh()->redeemed_at)->toBeNull();
    Http::assertNothingSent();
});

it('rejects an OTP-free completion after its existing voucher deadline', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'GCASH', 'payer_account_ciphertext' => '09173011987',
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $voucher = $recognition->provisionalCoverage->completionPayCodeIssuance->voucher;
    $this->travelTo($voucher->expires_at->addSecond());
    try {
        expect(fn () => app(SubmitCompiledFormClaim::class)->handle($voucher, new PreparedCompiledClaimData(
            $voucher->code, $voucher->getKey(), [
                'mobile' => '09173011987', 'name' => 'Demo Applicant', 'email' => 'demo@example.test',
                'address' => 'Test address', 'birth_date' => '1990-01-01',
            ],
        )))->toThrow(RuntimeException::class, 'Failed to redeem voucher.');
        expect($voucher->refresh()->redeemed_at)->toBeNull()
            ->and(CompletionClaimEvidenceProjection::query()->count())->toBe(0);
    } finally {
        $this->travelBack();
    }
    Http::assertNothingSent();
});

it('rejects a different payer mobile in the completion execution driver', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'PAPHPHM1XXX',
        'payer_account_ciphertext' => '639173011987',
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $voucher = $recognition->provisionalCoverage->completionPayCodeIssuance->voucher;
    $default = Mockery::mock(DefaultExecutionDriver::class);
    $default->shouldNotReceive('execute');
    $driver = new CampaignCoverageCompletionExecutionDriver($default);
    $contact = (new Contact)->forceFill(['mobile' => '09175180722']);
    $result = $driver->execute(ExecutionContextData::fromRedemption($voucher, $contact, $voucher->code));
    expect($result->successful)->toBeFalse()
        ->and($result->failure)->toBe('completion_mobile_mismatch')
        ->and($voucher->refresh()->redeemed_at)->toBeNull();
    Http::assertNothingSent();
});

it('rejects completion redemption before the voucher driver when required claim evidence is absent', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $voucher = $recognition->provisionalCoverage->completionPayCodeIssuance->voucher;
    $default = Mockery::mock(DefaultExecutionDriver::class);
    $default->shouldNotReceive('execute');
    $contact = (new Contact)->forceFill(['mobile' => '09173011987']);

    $result = (new CampaignCoverageCompletionExecutionDriver($default))->execute(
        ExecutionContextData::fromRedemption($voucher, $contact, $voucher->code),
    );

    expect($result->successful)->toBeFalse()
        ->and($result->failure)->toBe('claim_validation_failed');
    Http::assertNothingSent();
});

it('accepts the bound payer mobile without payout details or financial movement', function (string $mobile): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $voucher = $recognition->provisionalCoverage->completionPayCodeIssuance->voucher;
    $default = Mockery::mock(DefaultExecutionDriver::class);
    $default->shouldReceive('execute')->once()->andReturn(ExecutionResultData::succeeded('default'));
    $driver = new CampaignCoverageCompletionExecutionDriver($default);
    $contact = (new Contact)->forceFill(['mobile' => $mobile]);
    $before = campaignPaymentFinancialCounts();
    $result = $driver->execute(ExecutionContextData::fromRedemption($voucher, $contact, $voucher->code, [
        'inputs' => [
            'name' => 'Confirmed Beneficiary',
            'email' => 'confirmed@example.test',
            'address' => 'Makati City',
            'birth_date' => '1990-01-01',
        ],
    ]));
    expect($result->successful)->toBeTrue()
        ->and(campaignPaymentFinancialCounts())->toBe($before);
    Http::assertNothingSent();
})->with(['09173011987', '639173011987', '+639173011987']);

it('claims a completion Pay Code through its non-financial execution driver', function (): void {
    configureCampaignCoverageTestDriver();
    [$recognition, $binding] = recognizedCampaignPayment();
    $bound = app(BindProvisionalCoverage::class)->handle($recognition, campaignCoverageTerms($recognition));
    $issued = app(IssueCompletionPayCode::class)->handle(
        $bound->coverage,
        $binding->standingFundingAddress->owner,
        new CompletionPayCodeInstructionsData(['name', 'mobile']),
    );
    $before = campaignPaymentFinancialCounts();
    $walletValueBefore = (int) Transaction::query()->sum('amount');
    Event::fake([CompletionClaimEvidenceProjected::class]);

    $result = app(SubmitPayCodeClaim::class)->handle($issued->voucher, [
        'mobile' => '09173011987',
        'inputs' => ['name' => 'Completion Applicant', 'mobile' => '09173011987'],
    ]);
    $claim = $issued->voucher->claims()->sole();
    $projectionReplay = app(ProjectCompletionClaimEvidence::class)->handle($claim);
    $envelope = $bound->envelope->refresh();
    $publicPayload = json_encode($envelope->payload, JSON_THROW_ON_ERROR);

    expect($result->claimed)->toBeTrue()
        ->and($result->status)->toBe('redeemed')
        ->and($issued->voucher->refresh()->redeemed_at)->not->toBeNull()
        ->and(CompletionClaimEvidenceProjection::query()->count())->toBe(1)
        ->and($projectionReplay?->created)->toBeFalse()
        ->and($envelope->payload_version)->toBe(2)
        ->and(EnvelopePayloadVersion::query()->where('envelope_id', $envelope->getKey())->count())->toBe(2)
        ->and(data_get($envelope->payload, 'applicant.evidence.schema'))
        ->toBe('x-change.completion-claim-evidence-manifest.v1')
        ->and(data_get($envelope->payload, 'applicant.evidence.items.*.key'))
        ->toBe(['mobile', 'name'])
        ->and($publicPayload)->not->toContain('Completion Applicant')
        ->and($publicPayload)->not->toContain('09173011987')
        ->and($publicPayload)->not->toContain('artifact_path')
        ->and(AccountFundingReceipt::query()->count())->toBe($before['account_funding_receipts'])
        ->and(FundingSettlement::query()->count())->toBe($before['funding_settlements'])
        ->and(TreasuryInventoryOperation::query()->count())->toBe($before['treasury_operations'])
        ->and((int) Transaction::query()->sum('amount'))->toBe($walletValueBefore);

    Event::assertDispatchedTimes(CompletionClaimEvidenceProjected::class, 1);
    Event::assertDispatched(CompletionClaimEvidenceProjected::class, function (CompletionClaimEvidenceProjected $event): bool {
        $payload = json_encode($event->payload, JSON_THROW_ON_ERROR);

        return ! str_contains($payload, 'Completion Applicant')
            && ! str_contains($payload, '09173011987')
            && ! str_contains($payload, 'voucher_claim_id');
    });

    $claim->evidence()->where('requirement_key', 'name')->sole()->forceFill(['status' => 'verified'])->save();
    expect(fn () => app(ProjectCompletionClaimEvidence::class)->handle($claim->fresh('evidence')))
        ->toThrow(InvalidArgumentException::class, 'does not match')
        ->and($envelope->refresh()->payload_version)->toBe(2);
});

it('projects only declared completion evidence from the compiled browser claim and replays safely', function (array $payer, string $mobile, ?string $boundMobile): void {
    configureCampaignCoverageTestDriver();
    [$recognition, $binding] = recognizedCampaignPayment(payer: $payer);
    $bound = app(BindProvisionalCoverage::class)->handle($recognition, auiCampaignCoverageTerms($recognition));
    $issued = app(IssueCompletionPayCode::class)->handle(
        $bound->coverage,
        $binding->standingFundingAddress->owner,
        new CompletionPayCodeInstructionsData(['name', 'mobile', 'email', 'address', 'birth_date'], requiresOtp: true),
    );
    $inputs = [
        'name' => 'Browser Applicant', 'mobile' => $mobile,
        'email' => 'applicant@example.test', 'address' => 'Test address', 'birth_date' => '1990-01-01',
        'otp' => [
            'verified' => true,
            'verified_at' => now()->toIso8601String(),
            'verification_reference' => 'simulation:campaign-completion',
            'verification_purpose' => 'form_flow.otp',
        ], 'otp_verified' => true,
        '_step_name' => 'confirmation',
        'completed_at' => now()->toIso8601String(), 'full_name' => 'Browser Applicant',
        'kyc' => [], 'splash_viewed' => true, 'viewed_at' => now()->toIso8601String(),
    ];
    $before = campaignPaymentFinancialCounts();
    Http::fake();
    Event::fake([CompletionClaimEvidenceProjected::class]);

    $result = app(SubmitCompiledFormClaim::class)->handle($issued->voucher, new PreparedCompiledClaimData(
        $issued->voucher->code, $issued->voucher->getKey(), $inputs,
    ));
    $claim = $issued->voucher->claims()->sole();
    $projection = CompletionClaimEvidenceProjection::query()->sole();
    $expected = ['address', 'birth_date', 'email', 'mobile', 'name', 'otp'];
    $prepared = app(PrepareCampaignPolicyCompletion::class)->handle($projection);

    expect($result->claimed)->toBeTrue()
        ->and($issued->voucher->refresh()->redeemed_at)->not->toBeNull()
        ->and(data_get($issued->voucher->metadata, 'instructions.cash.validation.mobile'))->toBe($boundMobile)
        ->and($claim->evidence()->count())->toBeGreaterThan(6)
        ->and($claim->evidence()->where('requirement_key', 'splash_viewed')->exists())->toBeTrue()
        ->and(data_get($bound->envelope->refresh()->payload, 'applicant.evidence.items.*.key'))->toBe($expected)
        ->and($projection->source_snapshot['evidence_record_ids'])->toHaveCount(6)
        ->and(array_keys($prepared->privateApplicantEvidence()))->toBe($expected)
        ->and(campaignPaymentFinancialCounts())->toBe($before);
    Event::assertDispatched(CompletionClaimEvidenceProjected::class, fn ($event): bool => $event->payload['evidence_count'] === 6);

    $claim->evidence()->where('requirement_key', 'splash_viewed')->sole()->forceFill(['payload' => ['value' => false]])->save();
    expect(app(ProjectCompletionClaimEvidence::class)->handle($claim)?->created)->toBeFalse()
        ->and(CompletionClaimEvidenceProjection::query()->count())->toBe(1)
        ->and($bound->envelope->refresh()->payload_version)->toBe(2);
    Event::assertDispatchedTimes(CompletionClaimEvidenceProjected::class, 1);
    Http::assertNothingSent();
})->with([
    'unbound completion remains supported' => [[], '09173011987', null],
    'GCash national mobile' => [[
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ], '09173011987', '639173011987'],
    'Maya international mobile' => [[
        'payer_institution_ciphertext' => 'PAPHPHM1XXX',
        'payer_account_ciphertext' => '639173011987',
    ], '+639173011987', '639173011987'],
]);

it('recovers a completed claim without re-executing it but rejects missing declared evidence', function (): void {
    configureCampaignCoverageTestDriver();
    [$recognition, $binding] = recognizedCampaignPayment();
    $bound = app(BindProvisionalCoverage::class)->handle($recognition, campaignCoverageTerms($recognition));
    $issued = app(IssueCompletionPayCode::class)->handle(
        $bound->coverage, $binding->standingFundingAddress->owner,
        new CompletionPayCodeInstructionsData(['name']),
    );
    $claim = app(PrepareVoucherClaimEvidence::class)->handle($issued->voucher, ['inputs' => ['name' => 'Applicant', 'splash_viewed' => true]]);
    $meta = (array) $claim->meta;
    data_set($meta, 'evidence.execution_status', 'finalized');
    $claim->forceFill(['status' => 'redeemed', 'completed_at' => now(), 'meta' => $meta])->save();
    $evidence = $claim->evidence()->where('requirement_key', 'name')->sole();
    $evidence->forceFill(['requirement_key' => 'unexpected'])->save();
    expect(fn () => app(ProjectCompletionClaimEvidence::class)->handle($claim))
        ->toThrow(InvalidArgumentException::class, 'incomplete')
        ->and(CompletionClaimEvidenceProjection::query()->count())->toBe(0);
    $evidence->forceFill(['requirement_key' => 'name'])->save();
    $before = campaignPaymentFinancialCounts();
    expect(app(ProjectCompletionClaimEvidence::class)->handle($claim)?->created)->toBeTrue()
        ->and(app(ProjectCompletionClaimEvidence::class)->handle($claim)?->created)->toBeFalse()
        ->and(campaignPaymentFinancialCounts())->toBe($before);
});

it('rolls back the envelope version when completion evidence projection persistence fails', function (): void {
    configureCampaignCoverageTestDriver();
    [$recognition, $binding] = recognizedCampaignPayment();
    $bound = app(BindProvisionalCoverage::class)->handle($recognition, campaignCoverageTerms($recognition));
    $issued = app(IssueCompletionPayCode::class)->handle(
        $bound->coverage,
        $binding->standingFundingAddress->owner,
        new CompletionPayCodeInstructionsData(['name']),
    );
    $claim = app(PrepareVoucherClaimEvidence::class)->handle($issued->voucher, [
        'inputs' => ['name' => 'Private Applicant'],
    ]);
    $meta = (array) $claim?->meta;
    data_set($meta, 'evidence.execution_status', 'finalized');
    $claim?->forceFill(['status' => 'redeemed', 'completed_at' => now(), 'meta' => $meta])->save();
    $auditCount = EnvelopeAuditLog::query()->where('envelope_id', $bound->envelope->getKey())->count();
    Event::listen('eloquent.creating: '.CompletionClaimEvidenceProjection::class, function (): never {
        throw new RuntimeException('forced evidence projection failure');
    });

    expect(fn () => app(ProjectCompletionClaimEvidence::class)->handle($claim->fresh('evidence')))
        ->toThrow(RuntimeException::class, 'forced evidence projection failure')
        ->and(CompletionClaimEvidenceProjection::query()->count())->toBe(0)
        ->and($bound->envelope->refresh()->payload_version)->toBe(1)
        ->and(EnvelopePayloadVersion::query()->where('envelope_id', $bound->envelope->getKey())->count())->toBe(1)
        ->and(EnvelopeAuditLog::query()->where('envelope_id', $bound->envelope->getKey())->count())->toBe($auditCount);
});

it('prepares the reserved AUI policy handoff without external or durable side effects', function (): void {
    configureCampaignCoverageTestDriver();
    [$recognition, $binding] = recognizedCampaignPayment();
    $bound = app(BindProvisionalCoverage::class)->handle(
        $recognition,
        auiCampaignCoverageTerms($recognition),
    );
    $issued = app(IssueCompletionPayCode::class)->handle(
        $bound->coverage,
        $binding->standingFundingAddress->owner,
        new CompletionPayCodeInstructionsData(['name', 'mobile']),
    );
    app(SubmitPayCodeClaim::class)->handle($issued->voucher, [
        'mobile' => '09173011987',
        'inputs' => ['name' => 'Private AUI Applicant', 'mobile' => '09173011987'],
    ]);
    $projection = CompletionClaimEvidenceProjection::query()->sole();
    $before = campaignPaymentFinancialCounts();
    $envelopeVersionCount = EnvelopePayloadVersion::query()->count();
    Http::fake();
    Event::fake([
        CampaignPaymentRecognized::class,
        ProvisionalCoverageBound::class,
        CompletionPayCodeIssued::class,
        CompletionClaimEvidenceProjected::class,
    ]);

    $prepared = app(PrepareCampaignPolicyCompletion::class)->handle($projection);
    $replayed = app(PrepareCampaignPolicyCompletion::class)->handle($projection->fresh());
    $safePayload = json_encode($prepared->safeContext(), JSON_THROW_ON_ERROR);

    expect($prepared->driverId)->toBe(AuiPersonalAccidentPolicyCompletionDriver::DRIVER_ID)
        ->and($prepared->driverVersion)->toBe(AuiPersonalAccidentPolicyCompletionDriver::DRIVER_VERSION)
        ->and($prepared->idempotencyKey)->toBe('aui-policy-completion:'.$projection->reference)
        ->and($prepared->fingerprint)->toBe($replayed->fingerprint)
        ->and($prepared->privateApplicantEvidence())->toBe([
            'mobile' => '09173011987',
            'name' => 'Private AUI Applicant',
        ])
        ->and($safePayload)->not->toContain('Private AUI Applicant')
        ->and($safePayload)->not->toContain('09173011987')
        ->and($safePayload)->not->toContain('artifact_path')
        ->and(EnvelopePayloadVersion::query()->count())->toBe($envelopeVersionCount)
        ->and(AccountFundingReceipt::query()->count())->toBe($before['account_funding_receipts'])
        ->and(FundingSettlement::query()->count())->toBe($before['funding_settlements'])
        ->and(TreasuryInventoryOperation::query()->count())->toBe($before['treasury_operations']);

    Http::assertNothingSent();
    Event::assertNothingDispatched();
});

it('fails closed for unavailable, duplicate, and mismatched policy completion drivers', function (): void {
    $driver = app(AuiPersonalAccidentPolicyCompletionDriver::class);

    expect(fn () => (new CampaignPolicyCompletionDriverRegistry([]))->for(
        $driver->driverId(),
        $driver->driverVersion(),
    ))->toThrow(CampaignPolicyCompletionDriverUnavailable::class)
        ->and(fn () => new CampaignPolicyCompletionDriverRegistry([$driver, $driver]))
        ->toThrow(LogicException::class, 'Multiple campaign policy completion drivers');

    configureCampaignCoverageTestDriver();
    [$recognition, $binding] = recognizedCampaignPayment();
    $bound = app(BindProvisionalCoverage::class)->handle(
        $recognition,
        campaignCoverageTerms($recognition),
    );
    $issued = app(IssueCompletionPayCode::class)->handle(
        $bound->coverage,
        $binding->standingFundingAddress->owner,
        new CompletionPayCodeInstructionsData(['name']),
    );
    app(SubmitPayCodeClaim::class)->handle($issued->voucher, [
        'mobile' => '09173011987',
        'inputs' => ['name' => 'Not an AUI claim'],
    ]);

    expect(fn () => $driver->prepare(CompletionClaimEvidenceProjection::query()->sole()))
        ->toThrow(InvalidArgumentException::class, 'exact driver identity');
});

it('governs durable policy completion requests and terminal outcomes without transport', function (): void {
    [$projection, $maker] = auiPolicyCompletionProjection();
    $checker = actingAsTestUser(0);
    $recorder = actingAsTestUser(0);
    $unauthorized = actingAsTestUser(0);
    $requestAction = app(RequestCampaignPolicyCompletion::class);

    expect(fn () => $requestAction->handle($projection, $maker, 'maker-authorization-1'))
        ->toThrow(AuthorizationException::class, 'maker authority');

    config()->set('x-change.settlement.policy_completion.maker_ids', [(string) $maker->getKey()]);
    config()->set('x-change.settlement.policy_completion.checker_ids', [(string) $checker->getKey()]);
    config()->set('x-change.settlement.policy_completion.outcome_recorder_ids', [(string) $recorder->getKey()]);
    $before = campaignPaymentFinancialCounts();
    $envelopeVersionCount = EnvelopePayloadVersion::query()->count();
    Http::fake();
    Event::fake([
        PolicyCompletionRequested::class,
        PolicyCompletionAuthorized::class,
        PolicyCompletionOutcomeRecorded::class,
    ]);

    $request = $requestAction->handle($projection, $maker, 'maker-authorization-1');
    $replayedRequest = $requestAction->handle($projection, $maker, 'maker-authorization-1');
    $encryptedPayload = DB::table('x_change_policy_completion_requests')
        ->where('id', $request->getKey())
        ->value('private_payload');

    expect($request->status)->toBe(PolicyCompletionRequestStatus::AwaitingApproval)
        ->and($replayedRequest->is($request))->toBeTrue()
        ->and((string) $encryptedPayload)->not->toContain('Private AUI Applicant')
        ->and((string) $encryptedPayload)->not->toContain('09173011987')
        ->and(fn () => $requestAction->handle($projection, $maker, 'changed-authorization'))
        ->toThrow(DomainException::class, 'does not match')
        ->and(fn () => app(ApproveCampaignPolicyCompletion::class)->handle(
            $request,
            $unauthorized,
            'checker-approval-1',
        ))->toThrow(AuthorizationException::class, 'checker authority')
        ->and(fn () => app(RecordCampaignPolicyCompletionOutcome::class)->handle(
            $request,
            $recorder,
            new PolicyCompletionOutcomeData(PolicyCompletionOutcomeStatus::Succeeded, 'accepted'),
        ))->toThrow(DomainException::class, 'authorized');

    expect(fn () => app(RecordCampaignPolicyCompletionOutcome::class)->handle(
        $request,
        $recorder,
        new PolicyCompletionOutcomeData(
            PolicyCompletionOutcomeStatus::Failed,
            'declined',
            safeResult: ['applicant_name' => 'Must not be public'],
        ),
    ))->toThrow(DomainException::class, 'is not allowed');

    config()->set('x-change.settlement.policy_completion.checker_ids', [
        (string) $checker->getKey(),
        (string) $maker->getKey(),
    ]);
    expect(fn () => app(ApproveCampaignPolicyCompletion::class)->handle(
        $request,
        $maker,
        'self-approval',
    ))->toThrow(DomainException::class, 'independent');

    $approved = app(ApproveCampaignPolicyCompletion::class)->handle(
        $request,
        $checker,
        'checker-approval-1',
    );
    $approvalReplay = app(ApproveCampaignPolicyCompletion::class)->handle(
        $request,
        $checker,
        'checker-approval-1',
    );
    $outcomeData = new PolicyCompletionOutcomeData(
        status: PolicyCompletionOutcomeStatus::Succeeded,
        resultCode: 'accepted',
        providerReference: 'provider-result-1',
        safeResult: ['document_ready' => true],
        privateResult: ['private_receipt' => 'sensitive-result'],
    );
    $outcome = app(RecordCampaignPolicyCompletionOutcome::class)->handle(
        $approved,
        $recorder,
        $outcomeData,
    );
    $outcomeReplay = app(RecordCampaignPolicyCompletionOutcome::class)->handle(
        $approved,
        $recorder,
        $outcomeData,
    );
    $encryptedResult = DB::table('x_change_policy_completion_outcomes')
        ->where('id', $outcome->getKey())
        ->value('private_result');

    expect($approved->status)->toBe(PolicyCompletionRequestStatus::Authorized)
        ->and($approvalReplay->status)->toBe(PolicyCompletionRequestStatus::Authorized)
        ->and($outcome->status)->toBe(PolicyCompletionOutcomeStatus::Succeeded)
        ->and($outcomeReplay->is($outcome))->toBeTrue()
        ->and($request->refresh()->status)->toBe(PolicyCompletionRequestStatus::Succeeded)
        ->and((string) $encryptedResult)->not->toContain('sensitive-result')
        ->and(fn () => app(RecordCampaignPolicyCompletionOutcome::class)->handle(
            $request,
            $recorder,
            new PolicyCompletionOutcomeData(PolicyCompletionOutcomeStatus::Failed, 'declined'),
        ))->toThrow(DomainException::class, 'does not match')
        ->and(PolicyCompletionRequest::query()->count())->toBe(1)
        ->and(PolicyCompletionOutcome::query()->count())->toBe(1)
        ->and(EnvelopePayloadVersion::query()->count())->toBe($envelopeVersionCount)
        ->and(AccountFundingReceipt::query()->count())->toBe($before['account_funding_receipts'])
        ->and(FundingSettlement::query()->count())->toBe($before['funding_settlements'])
        ->and(TreasuryInventoryOperation::query()->count())->toBe($before['treasury_operations']);

    Event::assertDispatchedTimes(PolicyCompletionRequested::class, 1);
    Event::assertDispatchedTimes(PolicyCompletionAuthorized::class, 1);
    Event::assertDispatchedTimes(PolicyCompletionOutcomeRecorded::class, 1);
    Event::assertDispatched(PolicyCompletionRequested::class, function (PolicyCompletionRequested $event): bool {
        $payload = json_encode($event->payload, JSON_THROW_ON_ERROR);

        return ! str_contains($payload, 'Private AUI Applicant')
            && ! str_contains($payload, '09173011987');
    });
    Event::assertDispatched(PolicyCompletionOutcomeRecorded::class, function (PolicyCompletionOutcomeRecorded $event): bool {
        return ! str_contains(
            json_encode($event->payload, JSON_THROW_ON_ERROR),
            'sensitive-result',
        );
    });
    Http::assertNothingSent();
});

it('projects exactly two paid Cockpit leads after two equal payments and webhook and polling replays', function (bool $timestampSkew, bool $conflictingPair = false): void {
    $owner = campaignPaymentQrOwner();
    $campaign = campaignPaymentQrCampaign($owner, CampaignEntryMode::ReusablePaymentQr);
    [$address, $artifact] = campaignPaymentQrAddress($owner);
    $binding = app(BindCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: 12_200,
    );
    $adapter = Mockery::mock(FundingProviderAdapter::class, StandingFundingAddressProvider::class);
    $adapter->shouldReceive('providerCode')->andReturn('netbank');
    $settlementAt = now()->toImmutable()->addSeconds(2);
    $fixture = fn (string $id, bool $alternate = false) => new ProviderFundingObservationData(
        provider: 'netbank',
        providerTransactionId: $id,
        grossAmountMinor: 12_200,
        feeAmountMinor: 0,
        netAmountMinor: 12_200,
        currency: 'PHP',
        providerStatus: 'settled',
        verificationSource: 'netbank-vca-transaction-history',
        payloadHash: hash('sha256', $id.($alternate ? '-alternate' : '')),
        fundingAddress: 'sha256:'.$address->funding_address_hash,
        occurredAt: $alternate ? $settlementAt : ($timestampSkew ? $settlementAt->subSeconds(86_400) : $settlementAt->subSecond()),
        settledAt: $alternate ? $settlementAt->subSeconds(86_400)->addSeconds(12) : $settlementAt,
        metadata: ['destination_verified' => true, 'settlement_rail' => 'INSTAPAY'],
    );
    $first = $fixture('campaign-two-payment-first');
    $second = $fixture('campaign-two-payment-second');
    if ($timestampSkew) {
        foreach ([$first, $second] as $data) {
            $observation = app(RecordProviderFundingObservation::class)->handle($data);
            app(QuarantineCampaignPaymentEvidence::class)->handle(
                binding: $binding,
                trigger: $observation,
                providerTransactionKey: hash('sha256', implode("\0", ['netbank', $observation->provider_transaction_id])),
                reasonCode: 'qualification_rejected',
                reasonDetail: 'binding_or_settlement_mismatch',
                evidenceObservationIds: [$observation->id],
            );
        }
    }
    if ($conflictingPair) {
        foreach ([$first, $second] as $data) {
            app(RecordProviderFundingObservation::class)->handle($fixture($data->providerTransactionId, true));
        }
    }
    $adapter->shouldReceive('observeStandingFundingAddress')->once()->with(Mockery::on(fn ($request) => $request->verificationSource === 'schedule'))->ordered()->andReturn([$first, $second]);
    $adapter->shouldReceive('observeStandingFundingAddress')->once()->with(Mockery::on(fn ($request) => $request->verificationSource === 'webhook'))->ordered()->andReturn([$first]);
    $adapter->shouldReceive('observeStandingFundingAddress')->once()->with(Mockery::on(fn ($request) => $request->verificationSource === 'schedule'))->ordered()->andReturn([$first]);
    $this->app->instance(StandingFundingAddressProviderRegistry::class, new StandingFundingAddressProviderRegistry([$adapter]));
    Event::fake([CampaignPaymentRecognized::class]);
    $sync = app(SyncStandingFundingAddress::class);

    $sync->handle($address, 'schedule');
    $sync->handle($address, 'webhook');
    $sync->handle($address, 'schedule');

    expect(CampaignPaymentRecognition::query()->where('campaign_payment_qr_binding_id', $binding->id)->count())->toBe(2);
    Event::assertDispatchedTimes(CampaignPaymentRecognized::class, 2);
    $this->actingAs($owner)->withHeader('X-Inertia', 'true')
        ->get(route('x-change.cockpit.campaigns.index'))
        ->assertOk()->assertJson(fn (AssertableJson $json) => $json
        ->where('props.endpoint_campaigns', function ($campaigns) use ($campaign): bool {
            $row = collect($campaigns)->firstWhere('reference', $campaign->reference);

            return $row['payment_progress']['payments_received'] === 2
                    && $row['payment_progress']['paid_leads'] === 2
                && $row['progress']['started'] === 0
                && $row['progress']['completed'] === 0;
        })->etc());
})->with(['ordinary timestamps' => false, 'quarantined one-day timestamp skew' => true, 'conflicting live timestamp pairs' => [true, true]]);

it('automatically credits two equal payments from one mobile and sends one claim SMS per paid row', function (bool $shirtClaims, bool $shareOnly = false, bool $settlement = false, bool $external = false, bool $cutover = false): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    config()->set('x-change.payment.auto_close_collectible_vouchers', true);
    config()->set('x-change.provider_runtime.default_provider', 'netbank');
    config()->set('omnipay.gateways.netbank.options.rails.INSTAPAY', ['enabled' => true, 'min_amount' => 100, 'max_amount' => 5_000_000]);
    config()->set('x-change.payment_feedback.sms.enabled', true);
    config()->set('x-change.payment_feedback.sms.flows.campaign_qr_ph', true);

    if ($shirtClaims) {
        config()->set('x-change.campaigns.shirt_claim.enabled', true);
        foreach (CollectionShirtClaim::TARIFFS as $key => $price) {
            $catalog = config('x-commerce.catalogs.pay_code');
            $catalog['items'][$key] = ['label' => $key, 'unit_price_minor' => $price, 'category' => 'input_fields'];
            config()->set('x-commerce.catalogs.pay_code', $catalog);
        }
        config()->set('x-change.commercial.legal_trace.legal_entity_reference', 'legal-entity:x-change:test');
        config()->set('x-change.commercial.legal_trace.profile_version', 'test-v1');
        app(ProvisionCommercialBaselines::class)->provision('commissioning-manifest:shirt-test');
    }

    $owner = campaignPaymentQrOwner();
    $template = campaignPaymentQrCampaign($owner, CampaignEntryMode::PayCodeOnOpen)->payCodeTemplate;
    $this->actingAs($owner)->post(route('x-change.cockpit.campaigns.endpoints.store'), [
        'title' => 'T-shirt collection',
        'usage_key' => array_key_first(config('x-change.campaigns.usage_profiles')),
        'pay_code_template_id' => $template->id,
        'collection_amount' => '10.00',
        ...($settlement && ! $cutover ? ['settlement_pay_code' => true] : []),
        ...($external ? ['settlement_destination' => 'instapay.gcash.mobile:09179999999'] : []),
        ...($shareOnly ? ['claim_delivery' => 'share_only'] : []),
        ...($shirtClaims ? [
            'shirt_colors' => 'Red, Blue',
            'shirt_sizes' => 'M, XL',
            'shirt_default_color' => 'Blue',
            'shirt_default_size' => 'XL',
        ] : []),
    ])->assertRedirect()->assertSessionHasNoErrors();
    $campaign = LeadCampaign::query()->where('title', 'T-shirt collection')->sole();
    expect($campaign->settings['collection_amount_minor'])->toBe(1000)
        ->and($campaign->settings['claim_delivery'])->toBe($shareOnly ? 'share_only' : 'automatic_sms');
    [$address, $artifact] = campaignPaymentQrAddress($owner);
    $address->forceFill(['destination_snapshot_ciphertext' => [
        'provider' => 'netbank',
        'mode' => 'shared',
        'bankAccountNumber' => '113001000019',
    ]])->saveQuietly();
    $binding = app(BindCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: 1000,
        permittedPaymentRules: [
            ...($shirtClaims ? ['shirt_claim' => $campaign->settings['shirt_claim']] : []),
            ...($shareOnly ? ['claim_delivery' => $campaign->settings['claim_delivery']] : []),
            ...($settlement && ! $cutover ? ['settlement_pay_code' => $campaign->settings['settlement_pay_code']] : []),
        ],
    );
    if ($cutover) {
        $this->artisan('xchange:campaigns:enable-settlement-pay-codes', [
            'binding' => $binding->reference,
            'amount-minor' => '1000',
            '--confirm' => true,
        ])->assertExitCode(0);
        $this->travel(2)->minutes();
    }
    $fixture = fn (string $id) => new ProviderFundingObservationData(
        provider: 'netbank',
        providerTransactionId: $id,
        grossAmountMinor: 1000,
        feeAmountMinor: 0,
        netAmountMinor: 1000,
        currency: 'PHP',
        providerStatus: 'settled',
        verificationSource: 'netbank-vca-transaction-history',
        payloadHash: hash('sha256', $id),
        fundingAddress: 'sha256:'.$address->funding_address_hash,
        occurredAt: now()->toImmutable()->addSecond(),
        settledAt: now()->toImmutable()->addSeconds(2),
        metadata: ['destination_verified' => true],
        payerIdentity: new ProviderPayerIdentityData(accountNumber: '09173011987', institutionCode: 'GXCHPHM2XXX'),
    );
    $observations = [$fixture('shirt-payment-one'), $fixture('shirt-payment-two')];
    $adapter = Mockery::mock(FundingProviderAdapter::class, StandingFundingAddressProvider::class);
    $adapter->shouldReceive('providerCode')->andReturn('netbank');
    $adapter->shouldReceive('observeStandingFundingAddress')->times(3)->andReturn($observations);
    app()->instance(StandingFundingAddressProviderRegistry::class, new StandingFundingAddressProviderRegistry([$adapter]));
    $sync = app(SyncStandingFundingAddress::class);
    $sync->handle($address, 'schedule');
    $sync->handle($address, 'webhook');

    $payments = CampaignPaymentRecognition::query()->whereBelongsTo($binding, 'binding')->orderBy('id')->get();
    expect($payments)->toHaveCount(2);
    $firstPayment = $payments->first();
    $paidRows = $payments->map->getRawOriginal()->all();
    $assignUrl = fn ($payment) => route('x-change.cockpit.campaigns.endpoints.payments.assign', [
        'campaign' => $campaign->reference,
        'payment' => $payment->reference,
    ]);
    $this->actingAs(campaignPaymentQrOwner())->patch($assignUrl($firstPayment), [
        'participant_name' => 'Other account',
    ])->assertNotFound();
    $claimJobs = Queue::pushed(AdvanceCampaignPaymentLifecycleJob::class);
    $creditJobs = Queue::pushed(CreditCollectionCampaignProceedsJob::class);
    expect($claimJobs)->toHaveCount(2)->and($creditJobs)->toHaveCount($settlement ? 0 : 2);
    foreach ([...$claimJobs, ...$creditJobs, ...$claimJobs, ...$creditJobs] as $job) {
        app()->call([$job, 'handle']);
    }
    expect(AccountFundingReceipt::query()->whereNotNull('wallet_transaction_id')->count())->toBe(2)
        ->and(AccountFundingReceipt::query()->sum('net_amount_minor'))->toBe(2000)
        ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe($external ? 0 : 2000)
        ->and($payments->map(fn ($payment) => $payment->fresh()->getRawOriginal())->all())->toBe($paidRows);
    if ($external) {
        $payouts = DisbursementReconciliation::query()->where('claim_type', 'value_flow')->get();
        expect($payouts)->toHaveCount(2);
        $service = app(ValueFlowPayoutService::class);
        $provider = fakePayoutProvider();
        foreach ($payouts as $index => $payout) {
            $txn = 'campaign-payout-'.$payout->id;
            if ($index === 0) {
                $provider->willReturnPendingResult(transactionId: $txn, provider: 'netbank');
            } else {
                $provider->willReturnSuccessfulResult(transactionId: $txn, provider: 'netbank');
            }
            $service->submit($payout->id);
            $service->submit($payout->id);
            expect($payout->fresh()->internal_status)->toBe($index === 0 ? 'reserved' : 'finalized');
        }
        expect($provider->disburseCallCount)->toBe(2);
    }
    $messages = Queue::pushed(DeliverQueuedFeedbackSmsJob::class);
    expect($messages)->toHaveCount($shareOnly ? 0 : 2);
    $prompt = $shirtClaims ? 'Enter the name and shirt details for this payment: ' : 'Enter the name for this payment: ';
    $links = $shareOnly
        ? $payments->map(function ($payment): string {
            $voucherId = DB::table('x_change_collection_payment_pay_codes')->where('recognition_id', $payment->id)->value('voucher_id');

            return route('x-change.claim.show', ['code' => Voucher::query()->findOrFail($voucherId)->code]);
        })
        : $messages->map(fn ($sms): string => str($sms->message)->after($prompt)->trim()->toString());
    $this->actingAs($owner)->withHeader('X-Inertia', 'true')->get(route('x-change.cockpit.campaigns.index'))
        ->assertOk()->assertJson(fn (AssertableJson $json) => $json
        ->where('props.endpoint_campaigns', fn ($campaigns): bool => array_column(
            collect($campaigns)->firstWhere('reference', $campaign->reference)['collection_payments'],
            'claim_url',
        ) === $links->all())->etc());
    expect($links[0])->not->toBe($links[1]);
    $before = campaignPaymentFinancialCounts();
    foreach (['Cousin One', 'Cousin Two'] as $index => $name) {
        expect(parse_url($links[$index], PHP_URL_PATH))->toStartWith('/x/claim/');
        $voucher = Voucher::query()->where('code', basename($links[$index]))->sole();
        expect((float) $voucher->instructions->cash->amount)->toBe(0.0);
        if ($settlement) {
            $this->get(route('x-change.claim.show', ['code' => $voucher->code]))->assertOk();
            $this->postJson('/api/x/v1/pay-codes/x-ray', ['code' => $voucher->code, 'channel' => 'claim'])
                ->assertOk()->assertJsonPath('data.xray.status', 'claimable');
            $surface = app(ClaimSurfaceResolverContract::class)->resolve($voucher, null);
            expect($surface->state->can_claim)->toBeTrue()
                ->and($surface->state->terminal)->toBeFalse();
            expect($voucher->voucher_type->value)->toBe('settlement')
                ->and(app(VoucherCollectionProgressService::class)->compute($voucher)->is_fully_collected)->toBeTrue()
                ->and($voucher->canRedeem())->toBeTrue();
        }
        $form = app(VoucherClaimFlowCompiler::class)->compile($voucher)->instructions->toArray();
        expect($form['metadata']['claim_workflow']['title'])->toBe('₱10.00 payment received')
            ->and($form['metadata']['claim_workflow']['confirmation_label'])->toBe($shirtClaims ? 'Save shirt details' : 'Save name');
        if ($settlement) {
            expect(collect($form['steps'])->pluck('handler')->all())->not->toContain('otp');
        }
        $forms = collect($form['steps'])->where('handler', 'form')->keyBy('config.step_name');
        if ($settlement) {
            $mobile = collect($forms['wallet_info']['config']['fields'])->firstWhere('name', 'mobile');
            expect($mobile['readonly'])->toBeTrue()
                ->and($mobile['default'])->toBe('639173011987')
                ->and($mobile['validation'])->toContain('in:639173011987,+639173011987,09173011987');
        }
        foreach (['wallet_info', 'bio_fields'] as $stepName) {
            expect(data_get($forms[$stepName], 'config.claim_workflow.confirmation_label'))->toBe('Continue');
        }
        $bio = collect($form['steps'])->first(fn ($step) => data_get($step, 'config.step_name') === 'bio_fields');
        expect(collect($bio['config']['fields'])->firstWhere('name', 'full_name')['label'])->toBe('Who is this payment for?');
        $choices = [];
        if ($shirtClaims) {
            $fields = collect($bio['config']['fields'])->keyBy('name');
            expect($fields['color'])->toMatchArray(['default' => 'Blue', 'options' => ['Red', 'Blue'], 'required' => true])
                ->and($fields['size'])->toMatchArray(['default' => 'XL', 'options' => ['M', 'XL'], 'required' => true])
                ->and($fields['remarks'])->toMatchArray(['required' => false]);
            $step = FormFlowStepData::from($bio);
            $handler = app(FormHandler::class);
            expect(fn () => $handler->validateStep($step, ['full_name' => $name, 'color' => 'Green', 'size' => 'XL']))
                ->toThrow(ValidationException::class);
            expect(fn () => $handler->validateStep($step, ['full_name' => $name, 'color' => 'Blue']))
                ->toThrow(ValidationException::class);
            $choices = $index === 0
                ? ['color' => 'Blue', 'size' => 'XL', 'remarks' => 'Please fold']
                : ['color' => 'Red', 'size' => 'M'];
        }
        $collected = app(FormFlowClaimPayloadNormalizer::class)->normalize([
            'wallet_info' => ['mobile' => '09173011987'],
            'bio_fields' => ['full_name' => $name, ...$choices],
        ]);
        $preparedClaim = new PreparedCompiledClaimData($voucher->code, $voucher->getKey(), $collected['inputs']);
        expect(app(SubmitCompiledFormClaim::class)->handle($voucher, $preparedClaim)->claimed)->toBeTrue();
        expect($voucher->refresh()->redeemed_at)->not->toBeNull();
        if ($settlement) {
            expect(data_get($voucher->envelope()->sole()->payload, 'survey.answers'))->toMatchArray(['name' => $name, ...$choices]);
            $this->postJson('/api/x/v1/pay-codes/x-ray', ['code' => $voucher->code, 'channel' => 'claim'])
                ->assertOk()->assertJsonPath('data.xray.status', 'paid');
        }
        if ($external && $index === 0) {
            expect(DisbursementReconciliation::query()->where('voucher_id', $voucher->id)->sole()->status)->toBe('pending');
        }
    }
    expect(campaignPaymentFinancialCounts())->toBe($before);
    if ($shirtClaims) {
        $answers = DB::table('x_change_campaign_payment_assignments')->orderBy('recognition_id')->pluck('shirt_answers')
            ->map(fn (string $ciphertext): array => decrypt($ciphertext))->all();
        expect($answers)->toBe([
            ['color' => 'Blue', 'size' => 'XL', 'remarks' => 'Please fold'],
            ['color' => 'Red', 'size' => 'M', 'remarks' => ''],
        ]);
    }
    $sync->handle($address, 'schedule');
    Queue::assertPushed(CreditCollectionCampaignProceedsJob::class, $settlement ? 0 : 2);
    Queue::assertPushed(DeliverQueuedFeedbackSmsJob::class, $shareOnly ? 0 : 2);
    $this->actingAs($owner);
    $this->withHeader('X-Inertia', 'true')->get(route('x-change.cockpit.campaigns.index'))
        ->assertOk()->assertJson(fn (AssertableJson $json) => $json
        ->where('props.endpoint_campaigns', function ($campaigns) use ($campaign, $shirtClaims): bool {
            $row = collect($campaigns)->firstWhere('reference', $campaign->reference);

            return array_column($row['collection_payments'], 'participant_name') === ['Cousin One', 'Cousin Two']
                && array_column($row['collection_payments'], 'amount_minor') === [1000, 1000]
                && array_column($row['collection_payments'], 'claim_url') === [null, null]
                && (! $shirtClaims || array_column(array_column($row['collection_payments'], 'shirt_answers'), 'size') === ['XL', 'M']);
        })->etc());
})->with(['name only' => false, 'shirt choices' => true, 'share only' => [true, true], 'settlement auto SMS' => [true, false, true], 'settlement share only' => [true, true, true], 'settlement GCash' => [true, false, true, true], 'settlement cutover' => [true, false, true, false, true]]);

it('keeps an in-flight legacy collection link usable during a replay', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation();
    $campaign = $recognition->campaignRecord();
    $campaign->update(['settings' => [...$campaign->settings, 'collection_amount_minor' => 5000]]);
    FeedbackDeliveryRecord::query()->create([
        'delivery_id' => (string) Str::uuid(),
        'idempotency_key' => 'legacy-collection-test',
        'recipient' => ['type' => 'campaign_payer'],
        'channel' => 'sms',
        'intent_key' => 'campaign.collection.claim',
        'correlation_id' => 'collection-payment-claim:'.$recognition->reference,
        'status' => 'sent',
    ]);
    $url = URL::temporarySignedRoute(
        'x-change.collection-payment-claim.show',
        now()->addDay(),
        ['payment' => $recognition->reference],
    );

    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);

    $this->get($url)->assertOk()->assertSee('Who is this payment for?');
    $this->post($url, ['participant_name' => 'Legacy Cousin'])->assertRedirect($url);
    expect(DB::table('x_change_collection_payment_pay_codes')->where('recognition_id', $recognition->getKey())->exists())->toBeFalse();
    Queue::assertNotPushed(DeliverQueuedFeedbackSmsJob::class);
});

it('counts payment first activity independently of endpoint starts without replay inflation or writes', function (): void {
    $outcome = auiDemoSummaryOutcome();
    $coverage = $outcome->request->projection->issuance->coverage;
    $binding = $coverage->binding;
    $campaign = $coverage->campaign;
    $owner = $campaign->owner;
    $observation = campaignPaymentObservation($binding->standingFundingAddress, 'activity-pending', 'settled');
    $recognizer = app(RecognizeQualifyingCampaignPayment::class);
    $pending = $recognizer->handle($binding, $observation)->recognition;
    $recognizer->handle($binding, $observation);
    $unclaimed = app(BindProvisionalCoverage::class)->handle($pending, auiCampaignCoverageTerms($pending));
    app(IssueCompletionPayCode::class)->handle($unclaimed->coverage, $owner, new CompletionPayCodeInstructionsData(['name', 'mobile']));
    $recognizer->handle($binding, campaignPaymentObservation($binding->standingFundingAddress, 'activity-no-coverage', 'settled'));
    $empty = campaignPaymentQrCampaign($owner, CampaignEntryMode::ReusablePaymentQr);
    $ordinary = campaignPaymentQrCampaign($owner, CampaignEntryMode::PayCodeOnOpen);
    $before = campaignPaymentFinancialCounts();
    Http::fake();
    Event::fake();
    $reader = app(CampaignPaymentProgressReadModel::class);
    $rows = $reader->forCampaigns(LeadCampaign::query()->whereKey([$campaign->id, $empty->id, $ordinary->id])->get());

    expect($rows[$campaign->id])->toMatchArray([
        'product_key' => 'aui_demo_policy',
        'summary_label' => 'demo policies ready',
        'payments_received' => 3,
        'received_amounts' => [['currency' => 'PHP', 'amount_minor' => 36_600]],
        'details_submitted' => 1,
        'demo_summaries_ready' => 1,
        'awaiting_claim' => 1,
        'awaiting_invitation' => 1,
    ])->and($rows[$empty->id]['payments_received'])->toBe(0)
        ->and($rows)->not->toHaveKey($ordinary->id)
        ->and($campaign->fresh()->usage_count)->toBe(0)
        ->and($reader->forCampaigns(new Collection))->toBe([])
        ->and(campaignPaymentFinancialCounts())->toBe($before);

    $this->actingAs($owner)->withHeader('X-Inertia', 'true')
        ->get(route('x-change.cockpit.campaigns.index'))
        ->assertOk()->assertJson(fn (AssertableJson $json) => $json
        ->where('props.endpoint_campaigns', fn ($campaigns) => collect($campaigns)->firstWhere('reference', $campaign->reference)['payment_progress']['payments_received'] === 3)
        ->etc());
    Http::assertNothingSent();
    Event::assertNotDispatched(CampaignPaymentRecognized::class);
});

it('labels Medicard campaign progress without exposing applicant or provider payloads', function (): void {
    $outcome = auiDemoSummaryOutcome();
    $coverage = $outcome->request->projection->issuance->coverage;
    $campaign = $coverage->campaign;
    $settings = (array) $campaign->settings;
    data_set($settings, 'scenario_run.envelope_driver_id', 'medicard.demo-benefit');
    data_set($settings, 'scenario_run.envelope_driver_version', '1.0.0');
    $campaign->forceFill(['settings' => $settings])->save();
    DB::table($outcome->getTable())->where('id', $outcome->getKey())->update([
        'result_code' => 'benefit_ready_demo',
        'provider_reference' => 'MEDICARD-DEMO-READMODEL',
        'safe_result' => json_encode([
            'decision' => 'ready_demo',
            'document_ready' => false,
            'provider_status' => 'ready_demo',
            'reason_code' => 'demonstration_only',
            'retryable' => false,
        ], JSON_THROW_ON_ERROR),
    ]);

    $row = app(CampaignPaymentProgressReadModel::class)
        ->forCampaigns(LeadCampaign::query()->whereKey($campaign->id)->get())[$campaign->id];

    expect($row)->toMatchArray([
        'product_key' => 'medicard_demo_benefit',
        'summary_label' => 'demo benefits ready',
        'demo_summaries_ready' => 1,
    ])->and(json_encode($row))->not->toContain('Private AUI Applicant', '09173011987');
});

it('does not count non demo or unsuccessful outcomes as ready demo summaries', function (PolicyCompletionOutcomeStatus $status, string $code): void {
    $outcome = auiDemoSummaryOutcome(result: new PolicyCompletionOutcomeData($status, $code));
    $campaign = $outcome->request->projection->issuance->coverage->campaign;
    $rows = app(CampaignPaymentProgressReadModel::class)
        ->forCampaigns(LeadCampaign::query()->whereKey($campaign->id)->get());
    expect($rows[$campaign->id]['payments_received'])->toBe(1)
        ->and($rows[$campaign->id]['details_submitted'])->toBe(1)
        ->and($rows[$campaign->id]['demo_summaries_ready'])->toBe(0)
        ->and($rows[$campaign->id]['awaiting_claim'])->toBe(0);
})->with([
    [PolicyCompletionOutcomeStatus::Succeeded, 'accepted'],
    [PolicyCompletionOutcomeStatus::Failed, 'declined'],
    [PolicyCompletionOutcomeStatus::Indeterminate, 'unknown'],
    [PolicyCompletionOutcomeStatus::Failed, 'policy_issued_demo'],
    [PolicyCompletionOutcomeStatus::Indeterminate, 'policy_issued_demo'],
]);

it('filters policy activity by an owned campaign and rejects foreign unknown or malformed filters', function (): void {
    [$projection, $owner] = auiPolicyCompletionProjection();
    $campaign = $projection->issuance->coverage->campaign;
    $empty = campaignPaymentQrCampaign($owner, CampaignEntryMode::ReusablePaymentQr);
    Http::fake();
    $url = fn ($reference) => route('x-change.cockpit.campaigns.policy-lifecycle.index', ['campaign' => $reference]);
    $this->actingAs($owner)->withHeader('X-Inertia', 'true')->get($url($campaign->reference))
        ->assertOk()->assertJsonCount(1, 'props.lifecycles')
        ->assertJsonPath('props.campaign_filter.reference', $campaign->reference);
    $this->get($url($empty->reference))->assertOk()->assertJsonCount(0, 'props.lifecycles');
    $this->get($url('unknown'))->assertNotFound();
    $this->get($url(['invalid']))->assertNotFound();
    $other = actingAsTestUser(0);
    $this->actingAs($other)->get($url($campaign->reference))->assertNotFound();
    expect(app(CampaignPolicyLifecycleReadModel::class)->forOwner($other, campaignReference: $campaign->reference))->toBe([]);
    Http::assertNothingSent();
});

it('projects an owner scoped and redacted campaign policy lifecycle without side effects', function (): void {
    [$projection, $owner] = auiPolicyCompletionProjection();
    $otherOwner = actingAsTestUser(0);
    $before = campaignPaymentFinancialCounts();
    $modelCounts = [
        'requests' => PolicyCompletionRequest::query()->count(),
        'outcomes' => PolicyCompletionOutcome::query()->count(),
        'payload_versions' => EnvelopePayloadVersion::query()->count(),
    ];
    Http::fake();
    Event::fake([
        CampaignPaymentRecognized::class,
        ProvisionalCoverageBound::class,
        CompletionPayCodeIssued::class,
        CompletionClaimEvidenceProjected::class,
        PolicyCompletionRequested::class,
        PolicyCompletionAuthorized::class,
        PolicyCompletionOutcomeRecorded::class,
    ]);

    $rows = app(CampaignPolicyLifecycleReadModel::class)->forOwner($owner);
    $otherRows = app(CampaignPolicyLifecycleReadModel::class)->forOwner($otherOwner);
    $row = $rows[0]->toSafeArray();
    $serialized = json_encode($row, JSON_THROW_ON_ERROR);

    expect($rows)->toHaveCount(1)
        ->and($otherRows)->toBe([])
        ->and($row['schema'])->toBe('x-change.campaign-policy-lifecycle.v1')
        ->and($row['stage'])->toBe('claim_evidence_ready')
        ->and($row['attention_required'])->toBeFalse()
        ->and($row['completion']['projection_reference'])->toBe($projection->reference)
        ->and($row['completion']['claim_number'])->toBe($projection->claim->claim_number)
        ->and($row['policy'])->toBeNull()
        ->and($serialized)->not->toContain('Private AUI Applicant')
        ->and($serialized)->not->toContain('09173011987')
        ->and($serialized)->not->toContain('provider_transaction_key')
        ->and($serialized)->not->toContain('authorization_reference')
        ->and($serialized)->not->toContain('source_snapshot')
        ->and(PolicyCompletionRequest::query()->count())->toBe($modelCounts['requests'])
        ->and(PolicyCompletionOutcome::query()->count())->toBe($modelCounts['outcomes'])
        ->and(EnvelopePayloadVersion::query()->count())->toBe($modelCounts['payload_versions'])
        ->and(AccountFundingReceipt::query()->count())->toBe($before['account_funding_receipts'])
        ->and(FundingSettlement::query()->count())->toBe($before['funding_settlements'])
        ->and(TreasuryInventoryOperation::query()->count())->toBe($before['treasury_operations']);

    Http::assertNothingSent();
    Event::assertNothingDispatched();
});

it('serves the authenticated owner policy lifecycle as a read only cockpit page', function (): void {
    [$projection, $owner] = auiPolicyCompletionProjection();
    $before = campaignPaymentFinancialCounts();
    Http::preventStrayRequests();

    $response = $this->actingAs($owner)
        ->withHeader('X-Inertia', 'true')
        ->get(route('x-change.cockpit.campaigns.policy-lifecycle.index'));

    $response->assertOk()
        ->assertJsonPath('component', 'x-change/cockpit/CampaignPolicyLifecycle')
        ->assertJsonCount(1, 'props.lifecycles')
        ->assertJsonPath('props.lifecycles.0.schema', 'x-change.campaign-policy-lifecycle.v1')
        ->assertJsonPath('props.lifecycles.0.stage', 'claim_evidence_ready')
        ->assertJsonPath('props.lifecycles.0.completion.projection_reference', $projection->reference)
        ->assertJsonMissingPath('props.lifecycles.0.payment.provider_transaction_key')
        ->assertJsonMissingPath('props.lifecycles.0.policy.authorization_reference');

    $serialized = $response->getContent();
    expect($serialized)->not->toContain('Private AUI Applicant')
        ->and($serialized)->not->toContain('09173011987')
        ->and(AccountFundingReceipt::query()->count())->toBe($before['account_funding_receipts'])
        ->and(FundingSettlement::query()->count())->toBe($before['funding_settlements'])
        ->and(TreasuryInventoryOperation::query()->count())->toBe($before['treasury_operations']);

    Http::assertNothingSent();
});

it('keeps completion Pay Code navigation owner scoped', function (): void {
    [$projection, $owner] = auiPolicyCompletionProjection();
    $payCode = $projection->issuance->voucher->code;

    $this->actingAs($owner)
        ->withHeader('X-Inertia', 'true')
        ->get(route('x-change.cockpit.pay-codes.show', ['code' => $payCode]))
        ->assertOk()
        ->assertJsonPath('component', 'x-change/cockpit/VoucherDetail');

    $otherOwner = actingAsTestUser(0);

    $this->actingAs($otherOwner)
        ->get(route('x-change.cockpit.pay-codes.show', ['code' => $payCode]))
        ->assertNotFound();
});

it('keeps the campaign policy lifecycle behind cockpit authentication', function (): void {
    $route = app('router')->getRoutes()
        ->getByName('x-change.cockpit.campaigns.policy-lifecycle.index');

    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->toContain('auth');
});

it('resolves every campaign policy lifecycle stage with explicit attention semantics', function (
    bool $issuance,
    bool $projection,
    ?PolicyCompletionRequestStatus $request,
    ?PolicyCompletionOutcomeStatus $outcome,
    string $expectedStage,
    bool $attentionRequired,
): void {
    expect(app(CampaignPolicyLifecycleStageResolver::class)->resolve(
        $issuance,
        $projection,
        $request,
        $outcome,
    ))->toBe([
        'stage' => $expectedStage,
        'attention_required' => $attentionRequired,
    ]);
})->with([
    'coverage' => [false, false, null, null, 'provisional_coverage_active', false],
    'awaiting claim' => [true, false, null, null, 'awaiting_completion_claim', false],
    'evidence ready' => [true, true, null, null, 'claim_evidence_ready', false],
    'awaiting approval' => [true, true, PolicyCompletionRequestStatus::AwaitingApproval, null, 'policy_awaiting_approval', false],
    'authorized' => [true, true, PolicyCompletionRequestStatus::Authorized, null, 'policy_authorized', false],
    'succeeded' => [true, true, PolicyCompletionRequestStatus::Succeeded, PolicyCompletionOutcomeStatus::Succeeded, 'policy_succeeded', false],
    'failed' => [true, true, PolicyCompletionRequestStatus::Failed, PolicyCompletionOutcomeStatus::Failed, 'policy_failed', true],
    'indeterminate' => [true, true, PolicyCompletionRequestStatus::Indeterminate, PolicyCompletionOutcomeStatus::Indeterminate, 'policy_indeterminate', true],
]);

it('rolls back terminal policy state when outcome persistence fails', function (): void {
    [$projection, $maker] = auiPolicyCompletionProjection();
    $checker = actingAsTestUser(0);
    $recorder = actingAsTestUser(0);
    config()->set('x-change.settlement.policy_completion.maker_ids', [(string) $maker->getKey()]);
    config()->set('x-change.settlement.policy_completion.checker_ids', [(string) $checker->getKey()]);
    config()->set('x-change.settlement.policy_completion.outcome_recorder_ids', [(string) $recorder->getKey()]);
    $request = app(RequestCampaignPolicyCompletion::class)->handle(
        $projection,
        $maker,
        'maker-authorization-rollback',
    );
    $approved = app(ApproveCampaignPolicyCompletion::class)->handle(
        $request,
        $checker,
        'checker-approval-rollback',
    );
    Event::listen('eloquent.creating: '.PolicyCompletionOutcome::class, function (): never {
        throw new RuntimeException('forced policy outcome failure');
    });

    expect(fn () => app(RecordCampaignPolicyCompletionOutcome::class)->handle(
        $approved,
        $recorder,
        new PolicyCompletionOutcomeData(PolicyCompletionOutcomeStatus::Succeeded, 'accepted'),
    ))->toThrow(RuntimeException::class, 'forced policy outcome failure')
        ->and($request->refresh()->status)->toBe(PolicyCompletionRequestStatus::Authorized)
        ->and(PolicyCompletionOutcome::query()->count())->toBe(0);
});

it('keeps policy completion transport disabled until an exact accepted disposition is ready', function (): void {
    [$projection, $maker] = auiPolicyCompletionProjection();
    $checker = actingAsTestUser(0);
    config()->set('x-change.settlement.policy_completion.maker_ids', [(string) $maker->getKey()]);
    config()->set('x-change.settlement.policy_completion.checker_ids', [(string) $checker->getKey()]);
    $request = app(RequestCampaignPolicyCompletion::class)->handle(
        $projection,
        $maker,
        'maker-transport-readiness',
    );
    $check = app(CheckCampaignPolicyCompletionTransportReadiness::class);
    $before = campaignPaymentFinancialCounts();
    $envelopeVersionCount = EnvelopePayloadVersion::query()->count();
    Http::fake();

    $notAuthorized = $check->handle($request);
    expect($notAuthorized->ready)->toBeFalse()
        ->and($notAuthorized->status)->toBe('not_authorized');

    $approved = app(ApproveCampaignPolicyCompletion::class)->handle(
        $request,
        $checker,
        'checker-transport-readiness',
    );
    $notConfigured = $check->handle($approved);

    expect($notConfigured->ready)->toBeFalse()
        ->and($notConfigured->status)->toBe('not_configured')
        ->and($notConfigured->missingFields)->toContain('credential_reference')
        ->and($notConfigured->dispositionFingerprint)->toBeNull();

    config()->set('x-change.settlement.policy_completion.transports', [
        AuiPersonalAccidentPolicyCompletionDriver::DRIVER_ID.'@'.AuiPersonalAccidentPolicyCompletionDriver::DRIVER_VERSION => [
            'enabled' => true,
            'contract_id' => 'aui-policy-completion',
            'contract_version' => '2026-09-23',
        ],
    ]);
    $incomplete = $check->handle($approved);

    expect($incomplete->ready)->toBeFalse()
        ->and($incomplete->status)->toBe('invalid')
        ->and($incomplete->missingFields)->toBe([]);

    config()->set('x-change.settlement.policy_completion.transports', [
        AuiPersonalAccidentPolicyCompletionDriver::DRIVER_ID.'@'.AuiPersonalAccidentPolicyCompletionDriver::DRIVER_VERSION => policyCompletionTransportDisposition(),
    ]);
    $credentialsUnavailable = $check->handle($approved);

    expect($credentialsUnavailable->ready)->toBeFalse()
        ->and($credentialsUnavailable->status)->toBe('credentials_unavailable');

    config()->set('services.aui.policy_completion_token', 'secret-policy-api-token');
    $ready = $check->handle($approved);
    $replayed = $check->handle($approved);
    config()->set('x-change.settlement.policy_completion.transports', [
        AuiPersonalAccidentPolicyCompletionDriver::DRIVER_ID.'@'.AuiPersonalAccidentPolicyCompletionDriver::DRIVER_VERSION => array_reverse(
            policyCompletionTransportDisposition(),
            true,
        ),
    ]);
    $reordered = $check->handle($approved);
    $safePayload = json_encode($ready->toSafeArray(), JSON_THROW_ON_ERROR);

    expect($ready->ready)->toBeTrue()
        ->and($ready->status)->toBe('ready')
        ->and($ready->dispositionFingerprint)->toMatch('/^[a-f0-9]{64}$/')
        ->and($replayed->dispositionFingerprint)->toBe($ready->dispositionFingerprint)
        ->and($reordered->dispositionFingerprint)->toBe($ready->dispositionFingerprint)
        ->and($safePayload)->not->toContain('secret-policy-api-token')
        ->and($safePayload)->not->toContain('services.aui.policy_completion_token')
        ->and($request->refresh()->status)->toBe(PolicyCompletionRequestStatus::Authorized)
        ->and(PolicyCompletionOutcome::query()->count())->toBe(0)
        ->and(EnvelopePayloadVersion::query()->count())->toBe($envelopeVersionCount)
        ->and(AccountFundingReceipt::query()->count())->toBe($before['account_funding_receipts'])
        ->and(FundingSettlement::query()->count())->toBe($before['funding_settlements'])
        ->and(TreasuryInventoryOperation::query()->count())->toBe($before['treasury_operations']);

    Http::assertNothingSent();
});

it('requires a transport disposition for the exact completion driver version', function (): void {
    [$projection, $maker] = auiPolicyCompletionProjection();
    $checker = actingAsTestUser(0);
    config()->set('x-change.settlement.policy_completion.maker_ids', [(string) $maker->getKey()]);
    config()->set('x-change.settlement.policy_completion.checker_ids', [(string) $checker->getKey()]);
    config()->set('x-change.settlement.policy_completion.transports', [
        AuiPersonalAccidentPolicyCompletionDriver::DRIVER_ID.'@9.9.9' => policyCompletionTransportDisposition(),
    ]);
    $request = app(RequestCampaignPolicyCompletion::class)->handle(
        $projection,
        $maker,
        'maker-exact-transport',
    );
    $approved = app(ApproveCampaignPolicyCompletion::class)->handle(
        $request,
        $checker,
        'checker-exact-transport',
    );
    Http::fake();

    $readiness = app(CheckCampaignPolicyCompletionTransportReadiness::class)->handle($approved);

    expect($readiness->ready)->toBeFalse()
        ->and($readiness->status)->toBe('not_configured');

    $manifestWithSecret = [
        ...policyCompletionTransportDisposition(),
        'credential_value' => 'must-never-be-accepted',
    ];
    config()->set('x-change.settlement.policy_completion.transports', [
        AuiPersonalAccidentPolicyCompletionDriver::DRIVER_ID.'@'.AuiPersonalAccidentPolicyCompletionDriver::DRIVER_VERSION => $manifestWithSecret,
    ]);
    $invalid = app(CheckCampaignPolicyCompletionTransportReadiness::class)->handle($approved);

    expect($invalid->ready)->toBeFalse()
        ->and($invalid->status)->toBe('invalid')
        ->and(json_encode($invalid->toSafeArray(), JSON_THROW_ON_ERROR))
        ->not->toContain('must-never-be-accepted');

    config()->set('x-change.settlement.policy_completion.transports', [
        AuiPersonalAccidentPolicyCompletionDriver::DRIVER_ID.'@'.AuiPersonalAccidentPolicyCompletionDriver::DRIVER_VERSION => [
            ...policyCompletionTransportDisposition(),
            'accepted' => false,
        ],
    ]);
    expect(app(CheckCampaignPolicyCompletionTransportReadiness::class)->handle($approved)->status)
        ->toBe('invalid');

    config()->set('x-change.settlement.policy_completion.transports', [
        AuiPersonalAccidentPolicyCompletionDriver::DRIVER_ID.'@'.AuiPersonalAccidentPolicyCompletionDriver::DRIVER_VERSION => [
            ...policyCompletionTransportDisposition(),
            'driver_version' => '9.9.9',
        ],
    ]);
    expect(app(CheckCampaignPolicyCompletionTransportReadiness::class)->handle($approved)->status)
        ->toBe('invalid');

    config()->set('x-change.settlement.policy_completion.transports', [
        AuiPersonalAccidentPolicyCompletionDriver::DRIVER_ID.'@'.AuiPersonalAccidentPolicyCompletionDriver::DRIVER_VERSION => [
            ...policyCompletionTransportDisposition(),
            'submission_endpoint' => 'http://policy-provider.example.test/v1/completions',
        ],
    ]);
    expect(app(CheckCampaignPolicyCompletionTransportReadiness::class)->handle($approved)->status)
        ->toBe('invalid');
    Http::assertNothingSent();
});

it('rolls back the completion voucher when immutable link persistence fails', function (): void {
    configureCampaignCoverageTestDriver();
    [$recognition, $binding] = recognizedCampaignPayment();
    $bound = app(BindProvisionalCoverage::class)->handle($recognition, campaignCoverageTerms($recognition));
    $voucherCount = Voucher::query()->count();
    Event::listen('eloquent.creating: '.CompletionPayCodeIssuance::class, function (): never {
        throw new RuntimeException('forced completion link failure');
    });

    expect(fn () => app(IssueCompletionPayCode::class)->handle(
        $bound->coverage,
        $binding->standingFundingAddress->owner,
        new CompletionPayCodeInstructionsData(['name']),
    ))->toThrow(RuntimeException::class, 'forced completion link failure')
        ->and(CompletionPayCodeIssuance::query()->count())->toBe(0)
        ->and(Voucher::query()->count())->toBe($voucherCount);
});

it('queues the registered campaign payment continuation only after recognition commits', function (): void {
    Queue::fake();

    DB::beginTransaction();
    [$recognition] = recognizedCampaignPayment(5_000);
    Queue::assertNothingPushed();
    DB::commit();

    Queue::assertPushed(AdvanceCampaignPaymentLifecycleJob::class, fn ($job): bool => $job->recognitionReference === $recognition->reference && $job->queue === 'x-change-funding');
    Queue::assertPushed(AdvanceCampaignPaymentLifecycleJob::class, 1);
});

it('does not enqueue campaign lifecycle work for a rolled back recognition', function (): void {
    Queue::fake();
    DB::beginTransaction();
    recognizedCampaignPayment(5_000);
    DB::rollBack();

    Queue::assertNothingPushed();
    expect(CampaignPaymentRecognition::query()->count())->toBe(0);
});

it('advances a recognized campaign payment once across duplicate job deliveries', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation();
    $before = campaignPaymentFinancialCounts();
    $job = new AdvanceCampaignPaymentLifecycleJob($recognition->reference);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    $coverage = ProvisionalCoverage::query()->sole();
    $issuance = CompletionPayCodeIssuance::query()->with('voucher')->sole();
    expect(Envelope::query()->count())->toBe(1)
        ->and($coverage->coverage_amount_minor)->toBe(500_000)
        ->and($coverage->effective_at->equalTo($recognition->settled_at))->toBeTrue()
        ->and($coverage->expires_at->equalTo($recognition->settled_at->addHours(24)))->toBeTrue()
        ->and($issuance->voucher->code)->toStartWith('POLI')
        ->and(data_get($issuance->requirements_snapshot, 'requires_otp'))->toBeTrue()
        ->and(campaignPaymentFinancialCounts())->toMatchArray([
            'account_funding_receipts' => $before['account_funding_receipts'],
            'funding_settlements' => $before['funding_settlements'],
            'treasury_operations' => $before['treasury_operations'],
            'vouchers' => $before['vouchers'] + 1,
        ]);
    Http::assertNothingSent();
});

it('resumes completion issuance after a failure following durable coverage creation', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation();
    $realIssuer = app(PayCodeIssuanceContract::class);
    $issuer = Mockery::mock(PayCodeIssuanceContract::class);
    $issuer->shouldReceive('issue')->once()->andThrow(new RuntimeException('temporary issuance failure'));
    app()->instance(PayCodeIssuanceContract::class, $issuer);
    $job = new AdvanceCampaignPaymentLifecycleJob($recognition->reference);

    expect(fn () => app()->call([$job, 'handle']))
        ->toThrow(RuntimeException::class, 'temporary issuance failure');
    expect(ProvisionalCoverage::query()->count())->toBe(1)
        ->and(CompletionPayCodeIssuance::query()->count())->toBe(0);

    app()->instance(PayCodeIssuanceContract::class, $realIssuer);
    app()->call([$job, 'handle']);
    expect(ProvisionalCoverage::query()->count())->toBe(1)
        ->and(CompletionPayCodeIssuance::query()->count())->toBe(1)
        ->and(Envelope::query()->count())->toBe(1);
});

it('leaves campaigns without a qualified coverage driver unchanged', function (): void {
    Queue::fake();
    [$recognition] = recognizedCampaignPayment(5_000);
    $before = campaignPaymentFinancialCounts();
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);

    expect(ProvisionalCoverage::query()->count())->toBe(0)
        ->and(CompletionPayCodeIssuance::query()->count())->toBe(0)
        ->and(campaignPaymentFinancialCounts())->toBe($before);
});

it('inspects an exact recognized payment and dispatches recovery only when requested', function (): void {
    Queue::fake();
    [$recognition] = recognizedCampaignPayment(5_000);
    Queue::fake();

    $this->artisan('x-change:campaigns:resume-payment', ['recognition' => $recognition->reference])
        ->assertSuccessful();
    Queue::assertNothingPushed();
    $this->artisan('x-change:campaigns:resume-payment', ['recognition' => $recognition->reference, '--dispatch' => true])
        ->assertSuccessful();
    Queue::assertPushed(AdvanceCampaignPaymentLifecycleJob::class, fn ($job): bool => $job->recognitionReference === $recognition->reference);
    $this->artisan('x-change:campaigns:resume-payment', ['recognition' => 'missing', '--dispatch' => true])
        ->assertFailed();
    Queue::assertPushed(AdvanceCampaignPaymentLifecycleJob::class, 1);
});

it('reports campaign SMS timing without replaying payment or exposing payer evidence', function (): void {
    Queue::fake();
    config()->set('x-change.payment_feedback.sms.enabled', true);
    config()->set('x-change.payment_feedback.sms.flows.campaign_qr_ph', true);
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    $settled = CarbonImmutable::parse('2026-09-24T08:48:26Z');
    DB::table($recognition->getTable())->where('id', $recognition->id)->update([
        'settled_at' => $settled, 'recognized_at' => $settled->addSeconds(96),
    ]);
    $issuance = $recognition->provisionalCoverage->completionPayCodeIssuance;
    DB::table($issuance->getTable())->where('id', $issuance->id)->update(['issued_at' => $settled->addSeconds(97)]);
    $delivery = FeedbackDeliveryRecord::query()->sole();
    $delivery->update([
        'status' => 'sent', 'provider_status' => 'ACCEPTED',
        'created_at' => $settled->addSeconds(97), 'last_attempted_at' => $settled->addSeconds(98),
    ]);
    Queue::fake();
    $before = campaignPaymentFinancialCounts();
    expect(Artisan::call('x-change:campaigns:resume-payment', ['recognition' => $recognition->reference]))->toBe(0);
    $output = Artisan::output();
    $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    expect($report['latency_seconds'])->toBe([
        'settlement_to_recognition' => 96, 'recognition_to_issuance' => 1,
        'sms_queue_to_submission' => 1, 'settlement_to_sms_submission' => 98,
    ])->and($report['timeline']['sms_delivered_at'])->toBeNull()
        ->and($output)->not->toContain('09173011987', 'payer_account');
    expect(campaignPaymentFinancialCounts())->toBe($before);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('does not report queued SMS attempts as successful submissions', function (): void {
    Queue::fake();
    config()->set('x-change.payment_feedback.sms.enabled', true);
    config()->set('x-change.payment_feedback.sms.flows.campaign_qr_ph', true);
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    FeedbackDeliveryRecord::query()->sole()->update(['last_attempted_at' => now()]);
    expect(Artisan::call('x-change:campaigns:resume-payment', ['recognition' => $recognition->reference]))->toBe(0);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['timeline']['sms_submitted_at'])->toBeNull()
        ->and($report['latency_seconds']['settlement_to_sms_submission'])->toBeNull();
});

it('reports missing and reversed payment timing as unknown', function (): void {
    Queue::fake();
    [$recognition] = recognizedCampaignPayment(5_000);
    Queue::fake();
    DB::table($recognition->getTable())->where('id', $recognition->id)->update([
        'settled_at' => now()->addMinute(), 'recognized_at' => now(),
    ]);
    expect(Artisan::call('x-change:campaigns:resume-payment', ['recognition' => $recognition->reference]))->toBe(0);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['latency_seconds'])->each->toBeNull();
    Queue::assertNothingPushed();
});

it('queues one durable completion SMS for wallet source accounts across lifecycle replays', function (string $institution, string $account): void {
    Queue::fake();
    config()->set('x-change.payment_feedback.sms.enabled', true);
    config()->set('x-change.payment_feedback.sms.flows.campaign_qr_ph', true);
    config()->set('x-feedback.transports.sms.driver', 'engagespark');
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => $institution,
        'payer_account_ciphertext' => $account,
    ]);
    $job = new AdvanceCampaignPaymentLifecycleJob($recognition->reference);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    $record = FeedbackDeliveryRecord::query()->sole();
    expect($record->status)->toBe('queued')
        ->and($record->attempt_count)->toBe(1)
        ->and($recognition->canonicalObservation->payer_identity_provider_verified)->toBeFalse();
    $delivery = app(FeedbackDeliveryAttemptRecorderContract::class)
        ->forCorrelation('campaign-payment-completion:'.$recognition->reference)[0];
    expect($delivery->recipient->phone)->toBe('639173011987');
    Queue::assertPushed(DeliverQueuedFeedbackSmsJob::class,
        fn ($sms): bool => $sms->deliveryId === $record->delivery_id
            && str_contains($sms->message, '/x/claim/POLI')
            && str_contains($sms->message, 'demonstration only'));
    Http::assertNothingSent();
})->with([
    ['GXCHPHM2XXX', '09173011987'],
    ['PAPHPHM1XXX', '639173011987'],
    ['PAPHPHM1XXX', '+639173011987'],
]);

it('sends the campaign completion link through the feedback worker once after provider acceptance', function (): void {
    Queue::fake();
    config()->set('x-change.payment_feedback.sms.enabled', true);
    config()->set('x-change.payment_feedback.sms.flows.campaign_qr_ph', true);
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    $job = new AdvanceCampaignPaymentLifecycleJob($recognition->reference);
    app()->call([$job, 'handle']);
    $sms = Queue::pushed(DeliverQueuedFeedbackSmsJob::class)->first();
    $provider = Mockery::mock(EngageSpark::class);
    $provider->shouldReceive('getOrgId')->once()->andReturn('test-org');
    $provider->shouldReceive('send')->once()
        ->with(Mockery::on(fn (array $payload): bool => $payload['to'] === '639173011987'
            && str_contains($payload['message'], '/x/claim/POLI')),
            ServiceMode::SMS)
        ->andReturn(['message_id' => 'test-campaign-sms', 'status' => 'ACCEPTED']);
    app()->instance(EngageSpark::class, $provider);
    app()->call([$sms, 'handle']);
    app()->call([$sms, 'handle']);
    app()->call([$job, 'handle']);

    expect(FeedbackDeliveryRecord::query()->sole()->status)->toBe('sent');
    Queue::assertPushed(DeliverQueuedFeedbackSmsJob::class, 1);
});

it('associates a wallet payer contact through the settled payment pipeline', function (): void {
    Queue::fake();
    config()->set('x-change.payment_feedback.sms.enabled', true);
    config()->set('x-change.payment_feedback.sms.flows.campaign_qr_ph', true);
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
        'payer_name_ciphertext' => 'Sample Payer',
    ]);
    $process = SettledPaymentProcess::query()
        ->where('payment_type', 'campaign_payment_recognition')
        ->where('payment_id', $recognition->getKey())->sole();

    app(RunSettledPaymentPipeline::class)->handle($process->getKey());

    expect($process->fresh()->contact_id)->not->toBeNull()
        ->and($process->fresh()->sms_status)->toBe('awaiting_completion_link')
        ->and(Contact::query()->findOrFail($process->fresh()->contact_id)->mobile)
        ->toBe('09173011987');
});

it('keeps campaign payment SMS off by default after the completion link is ready', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);

    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);

    expect(FeedbackDeliveryRecord::query()->count())->toBe(0);
    Queue::assertNotPushed(DeliverQueuedFeedbackSmsJob::class);
});

it('queues a top-up payment SMS only for a wallet source account', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'PAPHPHM1XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    $process = SettledPaymentProcess::query()->create([
        'payment_type' => 'funding_settlement',
        'payment_id' => 98123,
        'observation_id' => $recognition->canonical_provider_funding_observation_id,
        'flow' => 'top_up',
        'gross_amount_minor' => 5000,
        'sms_enabled_snapshot' => true,
    ]);

    app(RunSettledPaymentPipeline::class)->handle($process->getKey());

    expect($process->fresh()->contact_id)->not->toBeNull()
        ->and(FeedbackDeliveryRecord::query()->where('intent_key', 'payment.settled')->count())->toBe(1);
    Queue::assertPushed(DeliverQueuedFeedbackSmsJob::class,
        fn ($sms): bool => str_contains($sms->message, 'Top-up payment of ₱50.00 received.'));
});

it('queues an authenticated issuance receipt to the wallet payer without a Pay Code', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    $process = SettledPaymentProcess::query()->create([
        'payment_type' => 'funding_settlement',
        'payment_id' => 98124,
        'observation_id' => $recognition->canonical_provider_funding_observation_id,
        'flow' => 'authenticated_issuance',
        'gross_amount_minor' => 5201,
        'sms_enabled_snapshot' => true,
    ]);

    app(RunSettledPaymentPipeline::class)->handle($process->getKey());
    app(RunSettledPaymentPipeline::class)->handle($process->getKey());

    expect($process->fresh()->contact_id)->not->toBeNull()
        ->and(FeedbackDeliveryRecord::query()->where('intent_key', 'payment.settled')->count())->toBe(1);
    Queue::assertPushed(DeliverQueuedFeedbackSmsJob::class,
        fn ($sms): bool => $sms->message === 'We received your ₱52.01 payment for Pay Code issuance. Thank you.');
});

it('skips authenticated issuance SMS when the linked Contact differs from the wallet payer', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'PAPHPHM1XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    $otherContact = Contact::fromPhoneNumber(phone('09175180722', 'PH'));
    $process = SettledPaymentProcess::query()->create([
        'payment_type' => 'funding_settlement',
        'payment_id' => 98125,
        'observation_id' => $recognition->canonical_provider_funding_observation_id,
        'flow' => 'authenticated_issuance',
        'gross_amount_minor' => 5201,
        'sms_enabled_snapshot' => true,
        'contact_id' => $otherContact->getKey(),
    ]);

    app(RunSettledPaymentPipeline::class)->handle($process->getKey());

    expect($process->fresh()->sms_status)->toBe('skipped')
        ->and(FeedbackDeliveryRecord::query()->where('intent_key', 'payment.settled')->count())->toBe(0);
    Queue::assertNotPushed(DeliverQueuedFeedbackSmsJob::class);
});

it('does not route completion SMS to unsupported or invalid source accounts', function (string $institution, string $account): void {
    Queue::fake();
    config()->set('x-change.payment_feedback.sms.enabled', true);
    config()->set('x-change.payment_feedback.sms.flows.campaign_qr_ph', true);
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => $institution,
        'payer_account_ciphertext' => $account,
    ]);
    app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']);
    expect(FeedbackDeliveryRecord::query()->count())->toBe(0);
    Queue::assertNotPushed(DeliverQueuedFeedbackSmsJob::class);
    Http::assertNothingSent();
})->with([
    ['MYDBPHM2XXX', '09173011987'],
    ['UNKNOWN', '09173011987'],
    ['PAPHPHM1XXX', '12345'],
    ['GXCHPHM2XXX', ''],
    ['GXCHPHM2XXX', 'abc09173011987'],
]);

it('refuses an inline SMS driver for campaign completion delivery', function (): void {
    Queue::fake();
    config()->set('x-change.payment_feedback.sms.enabled', true);
    config()->set('x-change.payment_feedback.sms.flows.campaign_qr_ph', true);
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'PAPHPHM1XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    $registry = Mockery::mock(FeedbackChannelRegistryContract::class);
    $registry->shouldReceive('driver')->with('sms')->once()
        ->andReturn(Mockery::mock(FeedbackChannelDriverContract::class));
    app()->instance(FeedbackChannelRegistryContract::class, $registry);

    expect(fn () => app()->call([new AdvanceCampaignPaymentLifecycleJob($recognition->reference), 'handle']))
        ->toThrow(RuntimeException::class, 'Campaign completion SMS requires the queued SMS driver.');
    expect(FeedbackDeliveryRecord::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('queues the approved demo summary once after commit and reuses its journaled SMS delivery', function (): void {
    Queue::fake();
    Http::fake();
    config()->set('x-feedback.transports.sms.driver', 'engagespark');
    config()->set('x-change.settlement.policy_completion.demonstration_summary', ['enabled' => true, 'sms_enabled' => true]);
    DB::beginTransaction();
    $outcome = auiDemoSummaryOutcome();
    Queue::assertNotPushed(SendDemonstrationPolicySummaryJob::class);
    DB::commit();
    Queue::assertPushed(SendDemonstrationPolicySummaryJob::class, 1);
    PolicyCompletionOutcomeRecorded::dispatch(['outcome_reference' => $outcome->reference]);
    Queue::assertPushed(SendDemonstrationPolicySummaryJob::class, 1);
    $before = campaignPaymentFinancialCounts();
    $job = new SendDemonstrationPolicySummaryJob($outcome->reference);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);
    $record = FeedbackDeliveryRecord::query()->sole();
    expect($record->status)->toBe('queued')->and($record->attempt_count)->toBe(1)
        ->and($outcome->refresh()->status)->toBe(PolicyCompletionOutcomeStatus::Succeeded)
        ->and(campaignPaymentFinancialCounts())->toBe($before);
    $delivery = app(FeedbackDeliveryAttemptRecorderContract::class)->forCorrelation('campaign-demo-policy:'.$outcome->reference)[0];
    expect($delivery->recipient->phone)->toBe('639173011987');
    Queue::assertPushed(DeliverQueuedFeedbackSmsJob::class, fn ($sms): bool => str_contains($sms->message, 'DEMONSTRATION ONLY')
        && str_contains($sms->message, '/x/demo/policies/')
        && ! str_contains($sms->message, 'Private AUI Applicant'));
    Http::assertNothingSent();
});

it('serves submitted details only on a signed demo summary and rejects tampered expired or disabled links', function (): void {
    Queue::fake();
    Http::fake();
    config()->set('x-change.settlement.policy_completion.demonstration_summary.enabled', true);
    $outcome = auiDemoSummaryOutcome();
    $summaries = app(DemonstrationPolicySummary::class);
    $url = $summaries->url($outcome);
    $before = campaignPaymentFinancialCounts();
    auth()->logout();
    $this->assertGuest();
    $response = $this->get($url, ['X-Inertia' => 'true']);
    $response->assertSuccessful()->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertJsonPath('component', 'x-change/claim/DemonstrationPolicySummary')
        ->assertJsonCount(11, 'props.summary')
        ->assertJsonCount(5, 'props.applicant')
        ->assertJsonPath('props.applicant.name', 'Private AUI Applicant')
        ->assertJsonPath('props.applicant.mobile', '09173011987')
        ->assertJsonPath('props.applicant.address', null)
        ->assertJsonPath('encryptHistory', true)
        ->assertJsonPath('props.summary.reference', $outcome->provider_reference)
        ->assertJsonPath('props.summary.notice', 'Demonstration only. This is not an issued insurance policy and does not establish insurance coverage.');
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->getContent())->not->toContain('private_payload', 'applicant_evidence', 'artifact_path', 'payer_account')
        ->and($url)->not->toContain('Private', '09173011987')
        ->and(json_encode($summaries->present($outcome)))->not->toContain('Private AUI Applicant', '09173011987')
        ->and(campaignPaymentFinancialCounts())->toBe($before);
    $this->get(route('x-change.demo-policy.show', ['outcome' => $outcome->reference]))->assertForbidden();
    $this->get($url.'&extra=changed')->assertForbidden();
    $this->get(str_replace($outcome->reference, str_repeat('0', 26), $url))->assertNotFound();
    config()->set('x-change.settlement.policy_completion.demonstration_summary.enabled', false);
    $this->get($url)->assertNotFound();
    config()->set('x-change.settlement.policy_completion.demonstration_summary.enabled', true);
    $this->travel(8)->days();
    $this->get($url)->assertForbidden();
    expect($summaries->url($outcome))->toBeNull();
    Queue::assertNotPushed(SendDemonstrationPolicySummaryJob::class);
    Http::assertNothingSent();
});

it('shows only the five allowed submitted fields without changing policy transport or SMS payloads', function (): void {
    Queue::fake();
    Http::fake();
    config()->set('x-change.settlement.policy_completion.demonstration_summary.enabled', true);
    $outcome = auiDemoSummaryOutcome(applicant: [
        'name' => '<script>alert(1)</script>', 'mobile' => '09173011987',
        'email' => 'demo@example.test', 'address' => '123 Demo Street', 'birth_date' => '1990-01-02',
    ]);
    $summaries = app(DemonstrationPolicySummary::class);
    $response = $this->get($summaries->url($outcome), ['X-Inertia' => 'true']);
    $response->assertSuccessful()
        ->assertJsonPath('props.applicant.name', '<script>alert(1)</script>')
        ->assertJsonPath('props.applicant.email', 'demo@example.test')
        ->assertJsonPath('props.applicant.address', '123 Demo Street')
        ->assertJsonPath('props.applicant.birth_date', '1990-01-02')
        ->assertJsonCount(5, 'props.applicant');
    expect(json_encode($outcome->safe_result))->not->toContain('Demo Street', 'demo@example.test', '1990-01-02')
        ->and($summaries->url($outcome))->not->toContain('demo@example.test', '1990-01-02');
    Http::assertNothingSent();
});

it('does not expose or notify a demo summary for unsafe outcomes', function (string $change): void {
    Queue::fake();
    Http::fake();
    $outcome = auiDemoSummaryOutcome();
    config()->set('x-change.settlement.policy_completion.demonstration_summary', ['enabled' => true, 'sms_enabled' => true]);
    $request = $outcome->request;
    match ($change) {
        'failed' => $outcome->status = PolicyCompletionOutcomeStatus::Failed,
        'not_demo' => $outcome->result_code = 'policy_issued',
        'document_claim' => $outcome->safe_result = [...$outcome->safe_result, 'document_ready' => true],
        'no_approval' => $request->approved_at = null,
        'self_approval' => $request->approver_id = $request->requester_id,
        'wrong_driver' => $request->driver_id = 'another-driver',
        'pending' => $request->status = PolicyCompletionRequestStatus::AwaitingApproval,
        'disabled' => config()->set('x-change.settlement.policy_completion.demonstration_summary.enabled', false),
    };
    expect(app(DemonstrationPolicySummary::class)->url($outcome))->toBeNull();
    app(SendDemonstrationPolicySummarySms::class)->handle($outcome);
    expect(FeedbackDeliveryRecord::query()->count())->toBe(0);
    Queue::assertNotPushed(DeliverQueuedFeedbackSmsJob::class);
    Http::assertNothingSent();
})->with(['failed', 'not_demo', 'document_claim', 'no_approval', 'self_approval', 'wrong_driver', 'pending', 'disabled']);

it('does not send demo summary SMS to unsupported source accounts', function (): void {
    Queue::fake();
    Http::fake();
    $outcome = auiDemoSummaryOutcome(['payer_institution_ciphertext' => 'MYDBPHM2XXX', 'payer_account_ciphertext' => '09173011987']);
    config()->set('x-change.settlement.policy_completion.demonstration_summary', ['enabled' => true, 'sms_enabled' => true]);
    app(SendDemonstrationPolicySummarySms::class)->handle($outcome);
    expect(FeedbackDeliveryRecord::query()->count())->toBe(0);
    Queue::assertNotPushed(DeliverQueuedFeedbackSmsJob::class);
    Http::assertNothingSent();
});

it('requires a queued driver for demo summary SMS without changing the policy outcome', function (): void {
    Queue::fake();
    Http::fake();
    $outcome = auiDemoSummaryOutcome();
    config()->set('x-change.settlement.policy_completion.demonstration_summary', ['enabled' => true, 'sms_enabled' => true]);
    $registry = Mockery::mock(FeedbackChannelRegistryContract::class);
    $registry->shouldReceive('driver')->with('sms')->once()->andReturn(Mockery::mock(FeedbackChannelDriverContract::class));
    app()->instance(FeedbackChannelRegistryContract::class, $registry);
    expect(fn () => app(SendDemonstrationPolicySummarySms::class)->handle($outcome))
        ->toThrow(RuntimeException::class, 'requires the queued SMS driver')
        ->and($outcome->refresh()->status)->toBe(PolicyCompletionOutcomeStatus::Succeeded);
    Http::assertNothingSent();
});

it('does not enqueue a demo summary for a rolled back outcome', function (): void {
    Queue::fake();
    Http::fake();
    config()->set('x-change.settlement.policy_completion.demonstration_summary', ['enabled' => true, 'sms_enabled' => true]);
    DB::beginTransaction();
    auiDemoSummaryOutcome();
    DB::rollBack();
    Queue::assertNotPushed(SendDemonstrationPolicySummaryJob::class);
    expect(PolicyCompletionOutcome::query()->count())->toBe(0);
});

it('rejects a correctly signed demo summary link for a persisted failed outcome', function (): void {
    Queue::fake();
    Http::fake();
    config()->set('x-change.settlement.policy_completion.demonstration_summary', ['enabled' => true, 'sms_enabled' => true]);
    $outcome = auiDemoSummaryOutcome(result: new PolicyCompletionOutcomeData(PolicyCompletionOutcomeStatus::Failed, 'declined'));
    $url = URL::temporarySignedRoute('x-change.demo-policy.show', now()->addHour(), ['outcome' => $outcome->reference]);
    $this->get($url)->assertNotFound();
    Queue::assertNotPushed(SendDemonstrationPolicySummaryJob::class);
    expect(FeedbackDeliveryRecord::query()->count())->toBe(0);
});

it('uses the immutable published AUI plan even after campaign and template changes', function (): void {
    Queue::fake();
    Http::fake();
    [$recognition] = auiRecognizedPaymentForContinuation();
    $publication = publishTestAuiWorkflow($recognition);
    $campaign = $recognition->campaignRecord();
    $campaign->update(['settings' => ['scenario_run' => ['product' => ['premium_minor' => 999]]]]);
    PayCodeTemplate::query()->findOrFail($campaign->pay_code_template_id)->update(['instructions_ciphertext' => ['cash' => ['amount' => 999]]]);

    $decision = app(AuiPersonalAccidentCampaignCoverageDriver::class)->decide($recognition);
    expect($decision->eligible)->toBeTrue()
        ->and($decision->terms->coverageAmountMinor)->toBe(500000)
        ->and($decision->terms->terms['plan_code'])->toBe('PA5000_DAY')
        ->and($decision->terms->authorization['authority_reference'])->toBe($publication->reference)
        ->and($publication->getRawOriginal('snapshot'))->not->toContain('PA5000_DAY');
    Http::assertNothingSent();
});

it('runs the existing claim execution path with the published completion fields and no bank destination', function (): void {
    Queue::fake();
    Http::fake();
    [$recognition] = auiRecognizedPaymentForContinuation([
        'payer_institution_ciphertext' => 'GXCHPHM2XXX', 'payer_account_ciphertext' => '09173011987',
    ]);
    publishTestAuiWorkflow($recognition);
    $job = new AdvanceCampaignPaymentLifecycleJob($recognition->reference);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);
    $issuance = CompletionPayCodeIssuance::query()->sole();
    $voucher = $issuance->voucher;
    $workflow = app(ClaimWorkflowResolverContract::class)->resolve($voucher);
    expect($issuance->requirements_snapshot['applicant_fields'])->toContain('reference_code')
        ->and($issuance->requirements_snapshot['requires_otp'])->toBeFalse()
        ->and($issuance->requirements_snapshot['message'])->toBe('Published application details')
        ->and($workflow->requires_destination)->toBeFalse()
        ->and($workflow->title)->toBe('Complete Your Details');
    $result = app(SubmitCompiledFormClaim::class)->handle($voucher, new PreparedCompiledClaimData(
        $voucher->code, $voucher->getKey(), [
            'mobile' => '09173011987', 'name' => 'Synthetic Applicant', 'email' => 'synthetic@example.test',
            'address' => 'Synthetic address', 'birth_date' => '1990-01-01', 'reference_code' => 'SYNTHETIC-001',
        ],
    ));
    expect($result->claimed)->toBeTrue()
        ->and(CompletionClaimEvidenceProjection::query()->count())->toBe(1)
        ->and($voucher->refresh()->claims()->count())->toBe(1)
        ->and(PolicyCompletionRequest::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('does not fall back to scenario metadata when a published revision is missing or corrupt', function (bool $corrupt): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation();
    $publication = publishTestAuiWorkflow($recognition);
    if ($corrupt) {
        DB::table($publication->getTable())->where('id', $publication->getKey())->update(['snapshot_hash' => str_repeat('0', 64)]);
    } else {
        $recognition->campaign_revision_id = 'missing-revision';
    }
    expect(fn () => app(AuiPersonalAccidentCampaignCoverageDriver::class)->decide($recognition))->toThrow(DomainException::class)
        ->and(ProvisionalCoverage::query()->count())->toBe(0)
        ->and(CompletionPayCodeIssuance::query()->count())->toBe(0);
})->with([true, false]);

it('permits token rotation but rejects published destination and timeout drift', function (string $field, mixed $value, bool $allowed): void {
    Queue::fake();
    Http::fake();
    [$recognition] = auiRecognizedPaymentForContinuation();
    publishTestAuiWorkflow($recognition);
    config()->set('settlement-envelope.connections.aui-demo.'.$field, $value);
    $resolve = fn () => app(AuiPersonalAccidentCampaignCoverageDriver::class)->decide($recognition);
    if ($allowed) {
        expect($resolve()->eligible)->toBeTrue();
    } else {
        expect($resolve)->toThrow(DomainException::class);
    }
    Http::assertNothingSent();
})->with([
    ['auth.token', 'synthetic-rotated-token', true],
    ['base_url', 'https://different.pipedream.net/policy', false],
    ['timeout', 16, false], ['auth.type', 'none', false],
]);

it('blocks changed transport dispositions even if the named connection is unchanged', function (): void {
    Queue::fake();
    Http::fake();
    [$projection] = auiPolicyCompletionProjection();
    $recognition = $projection->issuance->coverage->recognition;
    publishTestAuiWorkflow($recognition);
    $prepared = app(PrepareCampaignPolicyCompletion::class)->handle($projection);
    config()->set('x-change.settlement.policy_completion.transports', [
        AuiPersonalAccidentPolicyCompletionDriver::DRIVER_ID.'@'.AuiPersonalAccidentPolicyCompletionDriver::DRIVER_VERSION => array_replace(policyCompletionTransportDisposition(), [
            'provider' => 'pipedream-test', 'submission_endpoint' => 'https://different.pipedream.net/policy',
        ]),
    ]);
    expect(fn () => app(DispatchAuiDemonstrationPolicyViaPipedream::class)->handle($prepared))
        ->toThrow(DomainException::class, 'does not match the published workflow connection');
    Http::assertNothingSent();
});

it('does not mutate or delete a campaign workflow publication', function (): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation();
    $publication = publishTestAuiWorkflow($recognition);
    expect(fn () => $publication->update(['snapshot_hash' => str_repeat('0', 64)]))->toThrow(LogicException::class)
        ->and(fn () => $publication->fresh()->delete())->toThrow(LogicException::class);
});

it('refuses unsupported or financially incompatible AUI publications', function (string $path, mixed $value): void {
    Queue::fake();
    [$recognition] = auiRecognizedPaymentForContinuation();
    $snapshot = publishTestAuiWorkflow($recognition)->snapshot;
    data_set($snapshot, $path, $value);
    expect(fn () => app(CampaignWorkflowPublicationSnapshot::class)->validate($snapshot))
        ->toThrow(DomainException::class);
})->with([
    ['workflow_id', 'philhealth.bst.demo'], ['entry_method', 'public_endpoint'], ['plan.premium_minor', 500],
    ['plan.coverage.duration_days', 2], ['connection', 'another-server'], ['instructions.cash.amount', 1],
    ['instructions.target_amount', 49], ['completion.applicant_fields', ['name', 'mobile']],
    ['completion.applicant_fields', ['name', 'mobile', 'email', 'address', 'birth_date', 'bank_account']],
]);

function publishTestAuiWorkflow(CampaignPaymentRecognition $recognition): CampaignWorkflowPublication
{
    config()->set('settlement-envelope.connections.aui-demo', [
        'driver' => 'http', 'base_url' => 'https://synthetic.pipedream.net/policy',
        'auth' => ['type' => 'bearer', 'token' => 'synthetic-test-token'], 'connect_timeout' => 3, 'timeout' => 15,
    ]);
    $campaign = $recognition->campaignRecord();
    $owner = $recognition->ownerRecord();
    $instructions = [
        'cash' => ['amount' => 0, 'currency' => 'PHP'], 'voucher_type' => 'settlement', 'target_amount' => 50,
        'inputs' => ['fields' => ['name', 'mobile', 'email', 'address', 'birth_date', 'reference_code']],
        'rider' => ['message' => 'Published application details'],
    ];
    $draft = PayCodeTemplate::query()->create([
        'owner_type' => $owner->getMorphClass(), 'owner_id' => (string) $owner->getKey(),
        'name' => 'Published AUI draft', 'base_template_key' => 'blank-pay-code', 'instructions_ciphertext' => $instructions,
        'include_amount' => true, 'include_purpose' => true, 'status' => 'published',
    ]);
    $snapshots = app(CampaignWorkflowPublicationSnapshot::class);
    $snapshot = $snapshots->fromDraft([
        'state' => 'draft_only', 'parameters' => [], 'entry_method' => 'payment_qr',
        'workflow' => [
            'id' => AuiPersonalAccidentCampaignCoverageDriver::DRIVER_ID,
            'version' => AuiPersonalAccidentCampaignCoverageDriver::DRIVER_VERSION,
            'workflow' => ['connection' => 'aui-demo', 'requires_review' => false, 'notifications' => []],
        ],
        'plan' => [
            'code' => 'PA5000_DAY', 'version' => '1', 'title' => 'Published one-day demonstration',
            'currency' => 'PHP', 'premium_minor' => 5000, 'benefit_minor' => 500000,
            'coverage' => ['basis' => 'day', 'duration_days' => 1],
        ],
    ], $instructions);

    return CampaignWorkflowPublication::query()->create([
        'endpoint_campaign_id' => $campaign->getKey(), 'campaign_revision_id' => $recognition->campaign_revision_id,
        'draft_template_id' => $draft->getKey(), 'snapshot' => $snapshot, 'snapshot_hash' => $snapshots->hash($snapshot),
        'published_by_type' => $owner->getMorphClass(), 'published_by_id' => (string) $owner->getKey(), 'published_at' => now(),
    ]);
}

function auiDemoSummaryOutcome(array $payer = [], ?PolicyCompletionOutcomeData $result = null, ?array $applicant = null): PolicyCompletionOutcome
{
    [$projection, $maker] = auiPolicyCompletionProjection($payer ?: [
        'payer_institution_ciphertext' => 'GXCHPHM2XXX', 'payer_account_ciphertext' => '09173011987',
    ], $applicant);
    $checker = actingAsTestUser(0);
    config()->set('x-change.settlement.policy_completion.maker_ids', [(string) $maker->getKey()]);
    config()->set('x-change.settlement.policy_completion.checker_ids', [(string) $checker->getKey()]);
    config()->set('x-change.settlement.policy_completion.outcome_recorder_ids', [(string) $checker->getKey()]);
    $request = app(RequestCampaignPolicyCompletion::class)->handle($projection, $maker, 'demo-summary-maker');
    app(ApproveCampaignPolicyCompletion::class)->handle($request, $checker, 'demo-summary-checker');
    $response = app(GenerateAuiDemonstrationPolicyResponse::class)->handle(app(PrepareCampaignPolicyCompletion::class)->handle($projection));

    return app(RecordCampaignPolicyCompletionOutcome::class)->handle($request, $checker, $result ?? $response->outcome());
}

/** @return array{CampaignPaymentRecognition, CampaignPaymentQrBinding} */
function auiRecognizedPaymentForContinuation(array $payer = []): array
{
    configureCampaignCoverageTestDriver();
    Http::fake();
    [$recognition, $binding] = recognizedCampaignPayment(5_000, $payer);
    $recognition->campaignRecord()->forceFill(['settings' => [
        'entry_mode' => CampaignEntryMode::ReusablePaymentQr->value,
        'scenario_run' => [
            'reference' => 'RUN-AUI-CONTINUATION',
            'scenario' => 'aui_on_demand_insurance_payment',
            'envelope_driver_id' => AuiPersonalAccidentCampaignCoverageDriver::DRIVER_ID,
            'envelope_driver_version' => AuiPersonalAccidentCampaignCoverageDriver::DRIVER_VERSION,
            'product' => [
                'name' => 'Cubao to Lucena Personal Accident Plan',
                'premium_minor' => 5_000,
                'insured_amount_minor' => 500_000,
                'currency' => 'PHP',
                'coverage_duration_hours' => 24,
            ],
        ],
    ]])->save();

    return [$recognition, $binding];
}

function campaignPaymentQrOwner(): User
{
    $owner = actingAsTestUser();
    $owner->forceFill(['name' => 'AUI Insurance'])->save();

    return $owner;
}

function configureCampaignCoverageTestDriver(): void
{
    config()->set('filesystems.disks.envelope-drivers', [
        'driver' => 'local',
        'root' => dirname(__DIR__, 3).'/Fixtures/envelope-drivers',
        'throw' => true,
    ]);
    config()->set('settlement-envelope.driver_disk', 'envelope-drivers');
    Storage::forgetDisk('envelope-drivers');
    app()->forgetInstance(DriverService::class);
    app()->forgetInstance(EnvelopeService::class);
}

/** @return array{CampaignPaymentRecognition, CampaignPaymentQrBinding} */
function recognizedCampaignPayment(int $amountMinor = 12_200, array $payer = []): array
{
    $owner = campaignPaymentQrOwner();
    $campaign = campaignPaymentQrCampaign($owner, CampaignEntryMode::ReusablePaymentQr);
    [$address, $artifact] = campaignPaymentQrAddress($owner);
    $binding = app(BindCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        address: $address,
        artifact: $artifact,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: $amountMinor,
    );
    $result = app(RecognizeQualifyingCampaignPayment::class)->handle(
        $binding,
        campaignPaymentObservation($address, 'transaction-coverage-'.str()->ulid(), 'settled', $amountMinor, $payer),
    );

    return [$result->recognition, $binding];
}

function campaignCoverageTerms(
    CampaignPaymentRecognition $recognition,
    array $terms = ['plan' => 'test-coverage'],
): ProvisionalCoverageTermsData {
    return new ProvisionalCoverageTermsData(
        driverId: 'campaign-provisional-coverage',
        driverVersion: '1.0.0',
        coverageType: 'provisional-service-coverage',
        currency: 'PHP',
        effectiveAt: $recognition->settled_at,
        expiresAt: $recognition->settled_at->addDay(),
        coverageAmountMinor: $recognition->gross_amount_minor,
        terms: $terms,
        authorization: [
            'authority' => 'campaign-driver',
            'authority_reference' => 'test-authorization',
        ],
    );
}

function auiCampaignCoverageTerms(
    CampaignPaymentRecognition $recognition,
): ProvisionalCoverageTermsData {
    return new ProvisionalCoverageTermsData(
        driverId: AuiPersonalAccidentPolicyCompletionDriver::DRIVER_ID,
        driverVersion: AuiPersonalAccidentPolicyCompletionDriver::DRIVER_VERSION,
        coverageType: 'personal-accident-provisional-cover',
        currency: 'PHP',
        effectiveAt: $recognition->settled_at,
        expiresAt: $recognition->settled_at->addDay(),
        coverageAmountMinor: $recognition->gross_amount_minor,
        terms: ['plan' => 'aui-on-demand-personal-accident'],
        authorization: [
            'authority' => 'campaign-driver',
            'authority_reference' => 'aui-test-authorization',
        ],
    );
}

/** @return array{CompletionClaimEvidenceProjection, User} */
it('automatically completes an opted in demo claim without a checker and queues its summary once', function (): void {
    Queue::fake();
    [$projection, $owner] = auiPolicyCompletionProjection([
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    configureAutomaticDemoPolicy($projection);
    $before = campaignPaymentFinancialCounts();
    $complete = app(CompleteAutomaticDemonstrationPolicy::class);
    $outcome = $complete->handle($projection);
    $replay = $complete->handle($projection->fresh());
    $request = $outcome->request;
    expect($outcome->is($replay))->toBeTrue()
        ->and($outcome->status)->toBe(PolicyCompletionOutcomeStatus::Succeeded)
        ->and($request->safe_context['authorization_mode'])->toBe('automatic_demo')
        ->and($request->approved_at)->toBeNull()
        ->and($request->approver_id)->toBeNull()
        ->and(PolicyCompletionRequest::query()->count())->toBe(1)
        ->and(PolicyCompletionOutcome::query()->count())->toBe(1)
        ->and(campaignPaymentFinancialCounts())->toBe($before)
        ->and(app(DemonstrationPolicySummary::class)->url($outcome))->not->toBeNull();
    Http::assertSentCount(1);
    Queue::assertPushed(SendDemonstrationPolicySummaryJob::class, 1);
    app()->call([new SendDemonstrationPolicySummaryJob($outcome->reference), 'handle']);
    app()->call([new SendDemonstrationPolicySummaryJob($outcome->reference), 'handle']);
    Queue::assertPushed(DeliverQueuedFeedbackSmsJob::class, 1);
    expect(fn () => app(RequestCampaignPolicyCompletion::class)->handle($projection, $owner, 'not-authorized'))
        ->toThrow(AuthorizationException::class);
});

it('completes a Medicard demonstration outcome once without changing AUI semantics', function (): void {
    Queue::fake();
    config()->set('x-change.payment_feedback.sms.enabled', true);
    config()->set('x-change.payment_feedback.sms.flows.campaign_qr_ph', true);
    config()->set('x-feedback.transports.sms.driver', 'engagespark');
    configureCampaignCoverageTestDriver();
    [$recognition, $binding] = recognizedCampaignPayment(5000, [
        'payer_institution_ciphertext' => 'GXCHPHM2XXX',
        'payer_account_ciphertext' => '09173011987',
    ]);
    expect(app(DriverService::class)->list())->toContain([
        'id' => MedicardDemoBenefitCampaignCoverageDriver::DRIVER_ID,
        'version' => MedicardDemoBenefitCampaignCoverageDriver::DRIVER_VERSION,
        'path' => 'medicard.demo-benefit.yaml',
        'source' => 'host',
    ]);
    $campaign = $recognition->campaignRecord();
    $settings = (array) $campaign->settings;
    data_set($settings, 'scenario_run', [
        'reference' => 'medicard-demo-scenario',
        'scenario' => 'medicard_demo_benefit',
        'envelope_driver_id' => MedicardDemoBenefitCampaignCoverageDriver::DRIVER_ID,
        'envelope_driver_version' => MedicardDemoBenefitCampaignCoverageDriver::DRIVER_VERSION,
        'product' => [
            'name' => 'MediCard Demo Benefit Pass',
            'currency' => 'PHP',
            'premium_minor' => 5000,
            'benefit_duration_hours' => 24,
        ],
    ]);
    $campaign->forceFill(['settings' => $settings])->save();
    $recognition->unsetRelation('binding');

    $decision = app(MedicardDemoBenefitCampaignCoverageDriver::class)
        ->decide($recognition->fresh());

    expect($decision->eligible)->toBeTrue()
        ->and($decision->terms?->coverageAmountMinor)->toBeNull()
        ->and(data_get($decision->terms?->terms, 'membership_created'))->toBeFalse()
        ->and(data_get($decision->terms?->terms, 'healthcare_coverage_created'))->toBeFalse();

    $job = new AdvanceCampaignPaymentLifecycleJob($recognition->reference);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    $bound = $recognition->fresh()->provisionalCoverage;
    $issued = $bound->completionPayCodeIssuance;

    expect($bound)->not->toBeNull()
        ->and($bound->driver_id)->toBe(MedicardDemoBenefitCampaignCoverageDriver::DRIVER_ID)
        ->and($bound->driver_version)->toBe(MedicardDemoBenefitCampaignCoverageDriver::DRIVER_VERSION)
        ->and(ProvisionalCoverage::query()->count())->toBe(1)
        ->and(CompletionPayCodeIssuance::query()->count())->toBe(1)
        ->and(FeedbackDeliveryRecord::query()->count())->toBe(1);

    app(SubmitPayCodeClaim::class)->handle($issued->voucher, [
        'mobile' => '09173011987',
        'inputs' => [
            'name' => 'Medicard Demo Participant',
            'mobile' => '09173011987',
            'email' => 'participant@example.test',
            'address' => 'Sanitized demonstration address',
            'birth_date' => '1990-01-01',
        ],
    ]);
    $projection = CompletionClaimEvidenceProjection::query()->sole();
    config()->set('x-change.settlement.policy_completion.automatic_demo', [
        'enabled' => true,
        'campaign_references' => [$campaign->reference],
    ]);
    config()->set('x-change.settlement.policy_completion.demonstration_summary.enabled', true);

    $complete = app(CompleteAutomaticDemonstrationPolicy::class);
    $outcome = $complete->handle($projection);
    $replay = $complete->handle($projection->fresh());

    expect($outcome->is($replay))->toBeTrue()
        ->and($outcome->result_code)->toBe('benefit_ready_demo')
        ->and($outcome->provider_reference)->toStartWith('MEDICARD-DEMO-')
        ->and(data_get($outcome->safe_result, 'decision'))->toBe('ready_demo')
        ->and($outcome->request->driver_id)->toBe(MedicardDemoBenefitPolicyCompletionDriver::DRIVER_ID)
        ->and(PolicyCompletionRequest::query()->count())->toBe(1)
        ->and(PolicyCompletionOutcome::query()->count())->toBe(1);

    $summary = app(DemonstrationPolicySummary::class);
    expect($summary->url($outcome))->not->toBeNull()
        ->and($summary->present($outcome)['title'])->toBe('Demo benefit summary')
        ->and($summary->present($outcome)['product'])->toBe('MediCard Demo Benefit Pass')
        ->and($summary->present($outcome)['notice'])->toContain('DEMONSTRATION ONLY', 'does not create MediCard membership');

    config()->set('x-change.settlement.policy_completion.demonstration_summary.sms_enabled', true);
    app(SendDemonstrationPolicySummarySms::class)->handle($outcome);
    expect(FeedbackDeliveryRecord::query()->count())->toBe(2);
    Queue::assertPushed(DeliverQueuedFeedbackSmsJob::class, 2);
    Queue::assertPushed(DeliverQueuedFeedbackSmsJob::class, fn ($job): bool => str_contains($job->message, 'PHP 50.00')
        && str_contains($job->message, 'no membership or healthcare coverage'));
    Queue::assertPushed(DeliverQueuedFeedbackSmsJob::class, fn ($job): bool => str_contains($job->message, 'Demo Benefit Summary')
        && str_contains($job->message, 'not membership'));

    Http::assertNothingSent();
});

it('rejects malformed Medicard private rehearsal product facts', function (string $path, mixed $value): void {
    configureCampaignCoverageTestDriver();
    [$recognition] = recognizedCampaignPayment(5000);
    $campaign = $recognition->campaignRecord();
    $settings = (array) $campaign->settings;
    data_set($settings, 'scenario_run', [
        'reference' => 'medicard-demo-scenario',
        'scenario' => 'medicard_demo_benefit',
        'envelope_driver_id' => MedicardDemoBenefitCampaignCoverageDriver::DRIVER_ID,
        'envelope_driver_version' => MedicardDemoBenefitCampaignCoverageDriver::DRIVER_VERSION,
        'product' => [
            'name' => 'MediCard Demo Benefit Pass',
            'currency' => 'PHP',
            'premium_minor' => 5000,
            'benefit_duration_hours' => 24,
        ],
    ]);
    data_set($settings, "scenario_run.{$path}", $value);
    $campaign->forceFill(['settings' => $settings])->save();
    $recognition->unsetRelation('binding');

    $decision = app(MedicardDemoBenefitCampaignCoverageDriver::class)
        ->decide($recognition->fresh());

    expect($decision->eligible)->toBeFalse()
        ->and($decision->reasonCode)->toBe('campaign_or_payment_not_qualified');
})->with([
    'wrong product name' => ['product.name', 'Unapproved Benefit Pass'],
    'wrong premium' => ['product.premium_minor', 4999],
    'wrong duration' => ['product.benefit_duration_hours', 48],
    'wrong currency' => ['product.currency', 'USD'],
    'wrong driver version' => ['envelope_driver_version', '2.0.0'],
]);

it('does not automatically complete disabled or unlisted campaigns', function (bool $enabled): void {
    Queue::fake();
    [$projection] = auiPolicyCompletionProjection();
    Http::preventStrayRequests();
    config()->set('x-change.settlement.policy_completion.automatic_demo', ['enabled' => $enabled, 'campaign_references' => []]);
    expect(fn () => app(CompleteAutomaticDemonstrationPolicy::class)->handle($projection))
        ->toThrow(DomainException::class, 'not enabled');
    CompletionClaimEvidenceProjected::dispatch(['projection_reference' => $projection->reference]);
    Queue::assertNotPushed(CompleteAutomaticDemonstrationPolicyJob::class);
    expect(PolicyCompletionRequest::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with([false, true]);

it('queues automatic demo completion only after commit and rechecks activation in the worker', function (): void {
    Queue::fake();
    [$projection] = auiPolicyCompletionProjection();
    configureAutomaticDemoPolicy($projection);
    DB::beginTransaction();
    CompletionClaimEvidenceProjected::dispatch(['projection_reference' => $projection->reference]);
    Queue::assertNotPushed(CompleteAutomaticDemonstrationPolicyJob::class);
    DB::commit();
    CompletionClaimEvidenceProjected::dispatch(['projection_reference' => $projection->reference]);
    Queue::assertPushed(CompleteAutomaticDemonstrationPolicyJob::class, 1);
    config()->set('x-change.settlement.policy_completion.automatic_demo.enabled', false);
    app()->call([new CompleteAutomaticDemonstrationPolicyJob($projection->reference), 'handle']);
    Http::assertNothingSent();
    expect(PolicyCompletionRequest::query()->count())->toBe(0);
});

it('resumes an automatic demo transport failure with the same request', function (): void {
    Queue::fake();
    [$projection] = auiPolicyCompletionProjection();
    configureAutomaticDemoPolicy($projection, failFirst: true);
    $complete = app(CompleteAutomaticDemonstrationPolicy::class);
    expect(fn () => $complete->handle($projection))->toThrow(DomainException::class);
    $request = PolicyCompletionRequest::query()->sole();
    expect($request->status)->toBe(PolicyCompletionRequestStatus::Authorized)
        ->and(PolicyCompletionOutcome::query()->count())->toBe(0);
    $outcome = $complete->handle($projection->fresh());
    expect($outcome->policy_completion_request_id)->toBe($request->id);
    Http::assertSentCount(2);
});

it('does not turn a manual request into an automatic demo request', function (): void {
    Queue::fake();
    [$other, $maker] = auiPolicyCompletionProjection();
    configureAutomaticDemoPolicy($other);
    config()->set('x-change.settlement.policy_completion.maker_ids', [(string) $maker->id]);
    app(RequestCampaignPolicyCompletion::class)->handle($other, $maker, 'manual-request');
    expect(fn () => app(CompleteAutomaticDemonstrationPolicy::class)->handle($other))->toThrow(DomainException::class, 'does not match');
    Http::assertNothingSent();
});

function configureAutomaticDemoPolicy(CompletionClaimEvidenceProjection $projection, bool $failFirst = false): void
{
    config()->set('x-change.settlement.policy_completion.automatic_demo', [
        'enabled' => true,
        'campaign_references' => [$projection->issuance->coverage->campaign->reference],
    ]);
    config()->set('x-change.settlement.policy_completion.demonstration_summary', ['enabled' => true, 'sms_enabled' => true]);
    config()->set('x-feedback.transports.sms.driver', 'engagespark');
    $disposition = array_replace(policyCompletionTransportDisposition(), [
        'provider' => 'pipedream-test',
        'submission_endpoint' => 'https://demo.m.pipedream.net/policy-completion',
    ]);
    config()->set('x-change.settlement.policy_completion.transports', [AuiPersonalAccidentPolicyCompletionDriver::DRIVER_ID.'@'.AuiPersonalAccidentPolicyCompletionDriver::DRIVER_VERSION => $disposition]);
    config()->set('services.aui.policy_completion_token', 'test-only-token');
    $response = app(GenerateAuiDemonstrationPolicyResponse::class)->handle(app(PrepareCampaignPolicyCompletion::class)->handle($projection));
    Http::preventStrayRequests();
    $sequence = Http::sequence();
    if ($failFirst) {
        $sequence->push([], 503);
    }
    $sequence->push($response->toArray());
    Http::fake(['https://demo.m.pipedream.net/*' => $sequence]);
}

function auiPolicyCompletionProjection(array $payer = [], ?array $applicant = null): array
{
    $applicant ??= ['name' => 'Private AUI Applicant', 'mobile' => '09173011987'];
    configureCampaignCoverageTestDriver();
    [$recognition, $binding] = recognizedCampaignPayment(12_200, $payer);
    $bound = app(BindProvisionalCoverage::class)->handle(
        $recognition,
        auiCampaignCoverageTerms($recognition),
    );
    $issued = app(IssueCompletionPayCode::class)->handle(
        $bound->coverage,
        $binding->standingFundingAddress->owner,
        new CompletionPayCodeInstructionsData(array_keys($applicant)),
    );
    app(SubmitPayCodeClaim::class)->handle($issued->voucher, [
        'mobile' => '09173011987',
        'inputs' => $applicant,
    ]);

    return [
        CompletionClaimEvidenceProjection::query()->sole(),
        $binding->standingFundingAddress->owner,
    ];
}

/** @return array<string, bool|int|string> */
function policyCompletionTransportDisposition(): array
{
    return [
        'schema' => 'x-change.policy-completion-transport-disposition.v1',
        'enabled' => true,
        'accepted' => true,
        'driver_id' => AuiPersonalAccidentPolicyCompletionDriver::DRIVER_ID,
        'driver_version' => AuiPersonalAccidentPolicyCompletionDriver::DRIVER_VERSION,
        'provider' => 'synthetic-test-provider',
        'contract_id' => 'aui-policy-completion',
        'contract_version' => '2026-09-23',
        'submission_endpoint' => 'https://policy-provider.example.test/v1/completions',
        'authentication_scheme' => 'bearer-token',
        'request_schema_reference' => 'test://policy-completion-request',
        'request_schema_version' => '1.0',
        'request_schema_digest' => 'sha256:'.str_repeat('a', 64),
        'response_schema_reference' => 'test://policy-completion-response',
        'response_schema_version' => '1.0',
        'response_schema_digest' => 'sha256:'.str_repeat('b', 64),
        'idempotency_mechanism' => 'provider-request-key',
        'connect_timeout_seconds' => 5,
        'response_timeout_seconds' => 15,
        'retry_policy' => 'selective-transient-only',
        'ambiguous_outcome_policy' => 'record-indeterminate-and-reconcile',
        'reconciliation_mode' => 'provider-status-query',
        'credential_reference' => 'services.aui.policy_completion_token',
        'acceptance_reference' => 'synthetic-test-acceptance',
        'accepted_at' => '2026-09-23T00:00:00+00:00',
        'accepted_by_reference' => 'test-architecture-authority',
    ];
}

function campaignCoverageOrchestrator(
    FakeCampaignCoverageDriver $driver,
): OrchestrateProvisionalCoverage {
    return new OrchestrateProvisionalCoverage(
        drivers: new CampaignCoverageDriverRegistry([$driver]),
        bind: app(BindProvisionalCoverage::class),
    );
}

function campaignPaymentQrCampaign(User $owner, CampaignEntryMode $entryMode): LeadCampaign
{
    $template = PayCodeTemplate::query()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => (string) $owner->getKey(),
        'name' => 'Campaign payment QR template '.str()->ulid(),
        'base_template_key' => 'blank-pay-code',
        'instructions_ciphertext' => [
            'cash' => ['amount' => 0, 'currency' => 'PHP'],
            'count' => 1,
            'prefix' => 'AUI',
            'mask' => '****',
        ],
        'include_amount' => true,
        'include_purpose' => true,
        'status' => 'active',
    ]);

    return app(CreateLeadCampaign::class)->handle($owner, $template, [
        'title' => 'AUI payment campaign '.str()->ulid(),
        'settings' => ['entry_mode' => $entryMode->value],
    ]);
}

/**
 * @return array{StandingFundingAddress, StandingFundingQrArtifact}
 */
function campaignPaymentQrAddress(
    User $owner,
    FundingAddressPurpose $purpose = FundingAddressPurpose::Payment,
): array {
    $addressValue = '91500'.str_pad((string) random_int(1, 9999999999999999), 16, '0', STR_PAD_LEFT);
    $address = StandingFundingAddress::query()->create([
        'binding_key' => hash('sha256', 'campaign-payment-qr-binding-'.$addressValue),
        'owner_type' => $owner::class,
        'owner_id' => $owner->getKey(),
        'account_reference' => 'campaign:'.$owner->getKey(),
        'provider_code' => 'netbank',
        'purpose' => $purpose,
        'recognition_mode' => FundingRecognitionMode::ObserveOnly,
        'status' => FundingAddressStatus::Active,
        'version' => 1,
        'provider_reference' => 'standing:netbank:'.$addressValue,
        'funding_address_ciphertext' => $addressValue,
        'funding_address_hash' => hash('sha256', $addressValue),
        'currency' => 'PHP',
        'activated_at' => now(),
        'metadata' => ['reusable' => true],
    ]);
    $artifact = $address->qrArtifacts()->create([
        'status' => 'active',
        'version' => 1,
        'artifact_fingerprint' => hash('sha256', 'artifact-'.$addressValue),
        'mime_type' => 'image/png',
        'qr_mode' => 'Static',
        'transaction_type' => 'P2M',
        'embedded_amount' => false,
        'provider_generated' => true,
        'payload_ciphertext' => base64_encode('campaign-payment-qr'),
        'display_snapshot_ciphertext' => ['provider' => 'netbank'],
        'generated_at' => now(),
    ]);

    return [$address, $artifact];
}

function campaignPaymentObservation(
    StandingFundingAddress $address,
    string $transactionId,
    string $status,
    int $amountMinor = 12_200,
    array $payer = [],
    ?CarbonImmutable $occurredAt = null,
): ProviderFundingObservation {
    $occurredAt ??= now()->addMinute()->toImmutable();

    return ProviderFundingObservation::query()->create([
        ...$payer,
        'observation_key' => hash('sha256', $transactionId.'-'.$status),
        'provider_code' => 'netbank',
        'provider_transaction_id' => $transactionId,
        'provider_operation_id' => 'operation-'.$transactionId,
        'funding_address' => 'sha256:'.$address->funding_address_hash,
        'provider_account_reference' => 'sha256:'.hash('sha256', 'campaign-provider-account'),
        'gross_amount_minor' => $amountMinor,
        'fee_amount_minor' => 0,
        'net_amount_minor' => $amountMinor,
        'currency' => 'PHP',
        'provider_status' => $status,
        'occurred_at' => $occurredAt,
        'settled_at' => $status === 'settled'
            ? $occurredAt->addMinute()
            : null,
        'verification_source' => 'campaign-payment-test',
        'payload_hash' => hash('sha256', $transactionId.'-'.$status.'-payload'),
        'metadata' => [
            'destination_verified' => true,
            'settlement_rail' => 'INSTAPAY',
            'normalization_version' => 'test-v1',
        ],
    ]);
}

/**
 * @return array{account_funding_receipts: int, funding_settlements: int, vouchers: int, wallet_transactions: int, treasury_operations: int}
 */
function campaignPaymentFinancialCounts(): array
{
    return [
        'account_funding_receipts' => AccountFundingReceipt::query()->count(),
        'funding_settlements' => FundingSettlement::query()->count(),
        'vouchers' => Voucher::query()->count(),
        'wallet_transactions' => Transaction::query()->count(),
        'treasury_operations' => TreasuryInventoryOperation::query()->count(),
    ];
}
