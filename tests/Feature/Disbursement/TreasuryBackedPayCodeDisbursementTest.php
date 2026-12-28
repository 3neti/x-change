<?php

declare(strict_types=1);

use Bavix\Wallet\Models\Wallet;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use LBHurtado\EmiCore\Data\PayoutRequestData;
use LBHurtado\EmiPaynamicsConstellation\Exceptions\PendingConstellationOtpException;
use LBHurtado\FormFlowManager\Data\FormFlowInstructionsData;
use LBHurtado\FormFlowManager\Services\FormFlowService;
use LBHurtado\FormHandlerDocument\Events\DocumentSubmitted;
use LBHurtado\FormHandlerDocument\Services\StoreDocumentSubmission;
use LBHurtado\SettlementEnvelope\Services\EnvelopeService;
use LBHurtado\Voucher\Data\VoucherInstructionsData;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryInventoryOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryData;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryRecognitionData;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose;
use LBHurtado\Wallet\Treasury\Models\TreasuryInventory;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\XChange\Actions\Campaigns\SubmitCampaignPayoutRecoveryClaim;
use LBHurtado\XChange\Actions\Disbursement\RefurbishRejectedPayCodePayout;
use LBHurtado\XChange\Actions\Disbursement\RestoreUnsubmittedPayoutCorrection;
use LBHurtado\XChange\Actions\Funding\IssueTreasuryBackedPayCode;
use LBHurtado\XChange\Actions\Redemption\SubmitPayCodeClaim;
use LBHurtado\XChange\Contracts\Claim\ClaimApprovalOtpAuthorizer;
use LBHurtado\XChange\Contracts\PricingServiceContract;
use LBHurtado\XChange\Contracts\TreasuryAccountPortfolioProvisioningContract;
use LBHurtado\XChange\Contracts\VerifiedTreasuryFundingAllocationContract;
use LBHurtado\XChange\Events\DisbursementConfirmed;
use LBHurtado\XChange\Events\DisbursementRejected;
use LBHurtado\XChange\Exceptions\IncompleteClaimEvidence;
use LBHurtado\XChange\Jobs\Feedback\DeliverQueuedFeedbackSmsJob;
use LBHurtado\XChange\Jobs\Redemption\DispatchVoucherRedemptionFeedbackJob;
use LBHurtado\XChange\Models\DisbursementReconciliation;
use LBHurtado\XChange\Models\PayoutDestinationRevision;
use LBHurtado\XChange\Models\VoucherBankSource;
use LBHurtado\XChange\Models\VoucherClaim;
use LBHurtado\XChange\Services\Claim\ClaimDocumentAccess;
use LBHurtado\XChange\Services\Claim\ClaimDocumentEvidence;
use LBHurtado\XChange\Services\ClaimPayoutLocalityContext;
use LBHurtado\XChange\Services\ClaimPayoutLocalityEvidence;
use LBHurtado\XChange\Services\Commercial\LocalDocumentPricingActivation;
use LBHurtado\XChange\Services\Commercial\ProvisionCommercialBaselines;
use LBHurtado\XChange\Services\Execution\DurableTreasuryPayout;
use LBHurtado\XChange\Services\Execution\ExecutionAwarePostRedemptionGate;
use LBHurtado\XChange\Services\Execution\TreasuryBackedPayCodeDisbursement;
use LBHurtado\XChange\Services\Treasury\TreasuryPayCodeAccountingService;
use LBHurtado\XChange\Support\Claim\ClaimApprovalResumePayloadSession;
use LBHurtado\XChange\Support\Claim\FormFlowClaimPayloadNormalizer;
use LBHurtado\XJournal\Data\ExecutionJournalEntryData;
use LBHurtado\XJournal\Models\ExecutionJournalEntry;
use LBHurtado\XJournal\Services\ExecutionJournalRecorder;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;

beforeEach(function (): void {
    config()->set('x-change.provider_runtime.default_provider', 'netbank');
    config()->set('x-change.provider_runtime.providers.netbank.enabled', true);
    config()->set('omnipay.gateways.netbank.options.rails.INSTAPAY', [
        'enabled' => true,
        'min_amount' => 1,
        'max_amount' => 5_000_000,
        'fee' => 1_000,
    ]);
    config()->set('omnipay.gateways.netbank.options.rails.PESONET', [
        'enabled' => true,
        'min_amount' => 1,
        'max_amount' => 100_000_000,
        'fee' => 2_500,
    ]);
});

it('disburses through a simulated provider only after the required claim document is uploaded', function (): void {
    config()->set('x-change.commercial.legal_trace.legal_entity_reference', 'legal-entity:x-change:test');
    config()->set('x-change.commercial.legal_trace.profile_version', 'test-v1');
    $catalog = config('x-commerce.catalogs.pay_code');
    unset($catalog['items']['inputs.fields.documents']);
    $catalog['version'] = 3;
    config()->set('x-commerce.catalogs.pay_code', $catalog);
    app(ProvisionCommercialBaselines::class)->provision('commissioning-manifest:document-lifecycle');
    app(LocalDocumentPricingActivation::class)->activate('sandbox-owner:document-lifecycle');
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class, DeliverQueuedFeedbackSmsJob::class]);
    $this->app->register(MediaLibraryServiceProvider::class);
    (require __DIR__.'/../../../vendor/spatie/laravel-medialibrary/database/migrations/create_media_table.php.stub')->up();
    (require __DIR__.'/../../../vendor/3neti/form-handler-document/database/migrations/2026_11_08_000001_create_form_flow_document_submissions.php')->up();
    Storage::fake('local');
    config()->set('filesystems.disks.local.visibility', 'private');
    config()->set('document-handler.disk', 'local');
    $documents = [['key' => 'id', 'label' => 'Identity', 'accept' => ['application/pdf'], 'required' => true]];
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout(additionalInputs: ['fields' => ['documents'], 'documents' => $documents]);
    $persistedInstructions = VoucherInstructionsData::createFromAttribs($voucher->metadata['instructions']);
    $estimate = app(PricingServiceContract::class)->estimate($persistedInstructions);
    expect(data_get($voucher->metadata, 'instructions.inputs.documents.0.label'))->toBe('Identity')
        ->and(collect($estimate['charges'])->firstWhere('catalog_item_reference', 'inputs.fields.documents')['price_minor'])->toBe(200);
    app(EnvelopeService::class)->create($voucher->code, 'x-change.documents', '1.1.0', $voucher);
    $flow = app(FormFlowService::class)->startFlow(FormFlowInstructionsData::from([
        'reference_id' => 'claim-'.$voucher->code.'-test', 'steps' => [], 'metadata' => ['voucher_code' => $voucher->code],
    ]));
    $request = Request::create('/');
    $request->setLaravelSession(app('session.store'));
    $this->app->instance('request', $request);
    $access = app(ClaimDocumentAccess::class);
    $access->grant($request, $voucher, $flow['flow_id']);
    app(ClaimDocumentEvidence::class)->establish($request, $voucher, $flow['flow_id']);
    $payload = [
        'mobile' => '09173011987', 'recipient_country' => 'PH',
        'bank_account' => ['bank_code' => 'GXCHPHM2XXX', 'account_number' => '09173011987'],
        'inputs' => ['documents' => []], '_meta' => ['idempotency_key' => 'document-payout-test'],
    ];
    $provider = fakePayoutProvider()->willReturnSuccessfulResult(transactionId: 'DOCUMENT-PAYOUT', provider: 'netbank');
    expect(fn () => app(SubmitPayCodeClaim::class)->handle($voucher, $payload))
        ->toThrow(IncompleteClaimEvidence::class);
    expect($provider->lastRequest)->toBeNull();
    $scope = $access->authorizeUpload($request, $flow['flow_id'], 'id');
    $submission = app(StoreDocumentSubmission::class)->store(
        UploadedFile::fake()->createWithContent('id.pdf', "%PDF-1.4\n% sample\n"), $scope,
    );
    event(new DocumentSubmitted($flow['flow_id'], $submission));
    $payload['inputs']['documents'] = [['key' => 'id', 'reference' => $submission->reference]];
    $result = app(SubmitPayCodeClaim::class)->handle($voucher->refresh(), $payload);
    expect($result->status)->toBe('succeeded')->and($provider->lastRequest)->not->toBeNull();
});

it('uses the claim locality in the treasury-backed payout', function (): void {
    config()->set('x-change.payout_locality.enabled', true);
    config()->set('x-change.payout_locality.submission_guard_enabled', true);
    config()->set('x-change.payout_locality.coordinate_endpoint', '');
    config()->set('x-change.payout_locality.coordinate_api_key', '');
    config()->set('location-handler.opencage_endpoint', 'https://geocoder.test/reverse');
    config()->set('location-handler.opencage_api_key', 'test-key');
    Http::fake(['geocoder.test/*' => Http::response(['results' => [['components' => ['country_code' => 'ph', 'village' => 'Claimant Barangay', 'city' => 'Manila', 'postcode' => '1000']]]])]);
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $payload = app(FormFlowClaimPayloadNormalizer::class)->normalize(['location_capture' => ['latitude' => 14.5, 'longitude' => 121.0]]);
    $evidence = app(ClaimPayoutLocalityEvidence::class)->capture(Request::create('/', 'POST'), $payload['inputs']['location'], true);
    app(ClaimPayoutLocalityContext::class)->remember($voucher, 'treasury-locality-claim', $evidence);
    $provider = fakePayoutProvider()->willReturnSuccessfulResult(transactionId: 'LOCALITY-1', provider: 'netbank');
    $result = app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09173011987', 'recipient_country' => 'PH',
        'bank_account' => ['bank_code' => 'GXCHPHM2XXX', 'account_number' => '09173011987'],
        '_meta' => ['idempotency_key' => 'treasury-locality-claim'],
    ]);
    expect($provider->lastRequest?->recipient?->address?->address1)->toBe('Claimant Barangay')
        ->and($result->status)->toBe('succeeded');
    expect(DB::table('x_change_payout_submission_claims')->where('voucher_id', $voucher->getKey())->count())->toBe(1);
    expect(DB::table('x_change_treasury_payout_outbox')->where('voucher_id', $voucher->getKey())->value('status'))->toBe('completed');
    DB::table('x_change_treasury_payout_outbox')->where('voucher_id', $voucher->getKey())->update([
        'status' => 'processing', 'lease_token' => 'abandoned', 'lease_until' => now()->subMinute(),
    ]);
    $this->artisan('x-change:claim:deliver-treasury-payouts', ['--limit' => 10])->assertSuccessful();
    $provider->assertDisburseCalledTimes(1);
    expect(DB::table('x_change_treasury_payout_outbox')->where('voucher_id', $voucher->getKey())->value('status'))->toBe('completed');
});

it('submits a location-enabled claim through the web endpoint to a simulated treasury payout', function (): void {
    config()->set('x-change.payout_locality.enabled', true);
    config()->set('x-change.payout_locality.submission_guard_enabled', true);
    config()->set('x-change.payout_locality.coordinate_endpoint', '');
    config()->set('x-change.payout_locality.coordinate_api_key', '');
    config()->set('location-handler.opencage_endpoint', 'https://geocoder.test/reverse');
    config()->set('location-handler.opencage_api_key', 'test-key');
    Http::fake(['geocoder.test/*' => Http::response(['results' => [['components' => ['country_code' => 'ph', 'village' => 'Claimant Barangay', 'city' => 'Manila', 'postcode' => '1000']]]])]);
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout(true);
    $provider = fakePayoutProvider()->willReturnSuccessfulResult(transactionId: 'LOCALITY-WEB', provider: 'netbank');
    $flow = Mockery::mock(FormFlowService::class);
    $flow->shouldReceive('getFlowState')->once()->andReturn([
        'flow_id' => 'locality-web',
        'collected_data' => [
            'wallet' => ['mobile' => '09173011987', 'bank_code' => 'GXCHPHM2XXX', 'account_number' => '09173011987'],
            'location_capture' => ['latitude' => 14.5, 'longitude' => 121.0],
        ],
    ]);
    $flow->shouldReceive('clearFlow')->once()->with('locality-web');
    app()->instance(FormFlowService::class, $flow);

    $this->post(route('x-change.claim.submit', ['code' => $voucher->code]), ['flow_id' => 'locality-web'])
        ->assertRedirect(route('x-change.claim.success', ['code' => $voucher->code]));
    expect($provider->lastRequest?->recipient?->address?->address1)->toBe('Claimant Barangay')
        ->and($provider->lastRequest?->recipient?->address?->source)->toBe('location');
    $provider->assertDisburseCalledTimes(1);
    Http::assertSentCount(1);
});

it('surfaces a treasury provider approval challenge after the redemption commits', function (): void {
    config()->set('x-change.payout_locality.submission_guard_enabled', true);
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider();
    $reference = $voucher->code.'-09173011987-S1';
    $provider->nextException = PendingConstellationOtpException::fromPayload([
        'request_id' => $reference, 'account_number' => 'private-account',
    ]);
    $result = app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09173011987', 'recipient_country' => 'PH',
        'bank_account' => ['bank_code' => 'GXCHPHM2XXX', 'account_number' => '09173011987'],
        '_meta' => ['idempotency_key' => 'treasury-approval-claim'],
    ]);
    expect($result->status)->toBe('approval_required')
        ->and(data_get($result->meta, 'reference_id'))->toBe($reference)
        ->and(DB::table('x_change_treasury_payout_outbox')->where('voucher_id', $voucher->id)->value('status'))->toBe('approval_required')
        ->and(DB::table('x_change_treasury_payout_outbox')->where('voucher_id', $voucher->id)->value('approval_ciphertext'))->not->toContain('private-account');
    expect(app(DurableTreasuryPayout::class)->approvalFor($voucher, 'another-claim'))->toBeNull();
    $provider->willReturnSuccessfulResult(transactionId: 'APPROVED-PAYOUT', provider: 'netbank');
    $continued = app(SubmitPayCodeClaim::class)->handle($voucher->refresh(), [
        'mobile' => '09173011987', 'recipient_country' => 'PH',
        'bank_account' => ['bank_code' => 'GXCHPHM2XXX', 'account_number' => '09173011987'],
        '_meta' => ['idempotency_key' => 'treasury-approval-claim'],
        'approval' => ['resume' => true, 'provider' => 'paynamics', 'reference_id' => $reference],
        'otp' => ['verified' => true],
    ]);
    expect($continued->disbursement['transaction_id'])->toBe('APPROVED-PAYOUT')
        ->and(DB::table('x_change_treasury_payout_outbox')->where('voucher_id', $voucher->id)->value('status'))->toBe('completed')
        ->and(data_get($voucher->refresh()->metadata, 'treasury.pay_code_reservation.status'))->toBe('settled')
        ->and(VoucherClaim::query()->where('voucher_id', $voucher->id)->exists())->toBeTrue();
    $provider->assertDisburseCalledTimes(1);
});

it('completes a treasury approval through the session-bound OTP endpoint', function (): void {
    config()->set('x-change.payout_locality.submission_guard_enabled', true);
    $this->withoutMiddleware();
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider();
    $reference = $voucher->code.'-09173011987-S1';
    $provider->nextException = PendingConstellationOtpException::fromPayload(['request_id' => $reference]);
    $payload = [
        'mobile' => '09173011987', 'recipient_country' => 'PH',
        'bank_account' => ['bank_code' => 'GXCHPHM2XXX', 'account_number' => '09173011987'],
        '_meta' => ['idempotency_key' => 'treasury-otp-session'],
    ];
    expect(app(SubmitPayCodeClaim::class)->handle($voucher, $payload)->status)->toBe('approval_required');
    app(ClaimApprovalResumePayloadSession::class)->put($voucher, $payload);
    $this->app->bind(ClaimApprovalOtpAuthorizer::class, fn () => new class implements ClaimApprovalOtpAuthorizer
    {
        public function authorize(Voucher $voucher, array $payload): array
        {
            return ['status' => 'completed', 'voucher_code' => $voucher->code, 'reference_id' => $payload['reference_id'], 'provider' => $payload['provider']];
        }
    });
    $provider->willReturnSuccessfulResult(transactionId: 'OTP-APPROVED', provider: 'netbank');
    $this->post(route('x-change.claim.approval.otp', ['code' => $voucher->code]), [
        'otp' => '123456', 'reference_id' => $reference, 'provider' => 'paynamics',
    ])->assertRedirect(route('x-change.claim.success', ['code' => $voucher->code]));
    expect(data_get($voucher->refresh()->metadata, 'treasury.pay_code_reservation.status'))->toBe('settled')
        ->and(DB::table('x_change_treasury_payout_outbox')->where('voucher_id', $voucher->id)->value('status'))->toBe('completed');
    $provider->assertDisburseCalledTimes(1);
    $this->post(route('x-change.claim.approval.otp', ['code' => $voucher->code]), [
        'otp' => '123456', 'reference_id' => $reference, 'provider' => 'paynamics',
    ]);
    $provider->assertDisburseCalledTimes(1);
});

it('does not present an approval continuation with pending payout as paid', function (): void {
    config()->set('x-change.payout_locality.submission_guard_enabled', true);
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider();
    $reference = $voucher->code.'-09173011987-S1';
    $provider->nextException = PendingConstellationOtpException::fromPayload(['request_id' => $reference]);
    $payload = [
        'mobile' => '09173011987', 'recipient_country' => 'PH',
        'bank_account' => ['bank_code' => 'GXCHPHM2XXX', 'account_number' => '09173011987'],
        '_meta' => ['idempotency_key' => 'pending-approval-claim'],
    ];
    expect(app(SubmitPayCodeClaim::class)->handle($voucher, $payload)->status)->toBe('approval_required');
    $provider->willReturnPendingResult(transactionId: 'PENDING-APPROVED', provider: 'netbank');
    $payload['approval'] = ['resume' => true, 'provider' => 'paynamics', 'reference_id' => $reference];
    $payload['otp'] = ['verified' => true];
    $result = app(SubmitPayCodeClaim::class)->handle($voucher->refresh(), $payload);
    expect($result->status)->toBe('pending_review')->and($result->disbursed_amount)->toBe(0.0)
        ->and(data_get($voucher->refresh()->metadata, 'treasury.pay_code_reservation.status'))->toBe('reserved');
});

it('does not submit a treasury payout when redemption is rolled back', function (): void {
    config()->set('x-change.payout_locality.submission_guard_enabled', true);
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider();
    DB::beginTransaction();
    try {
        app(ExecutionAwarePostRedemptionGate::class)->handle($voucher, fn (Voucher $voucher): Voucher => $voucher);
        $provider->assertNoDisbursementAttempted();
    } finally {
        DB::rollBack();
    }
    $provider->assertNoDisbursementAttempted();
    expect(DB::table('x_change_payout_submission_claims')->where('voucher_id', $voucher->getKey())->count())->toBe(0);
    expect(DB::table('x_change_treasury_payout_outbox')->where('voucher_id', $voucher->getKey())->count())->toBe(0);
});

it('recovers a committed treasury payout when the immediate post-commit callback is lost', function (): void {
    config()->set('x-change.payout_locality.submission_guard_enabled', true);
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider()->willReturnSuccessfulResult(transactionId: 'OUTBOX-RECOVERED', provider: 'netbank');
    $connection = DB::connection();
    $originalManager = app('db.transactions');
    $connection->setTransactionManager(new class extends DatabaseTransactionsManager
    {
        public function commit($connection, $levelBeingCommitted, $newTransactionLevel)
        {
            return [];
        }
    });
    try {
        DB::transaction(fn () => app(SubmitPayCodeClaim::class)->handle($voucher, [
            'mobile' => '09173011987', 'recipient_country' => 'PH',
            'bank_account' => ['bank_code' => 'GXCHPHM2XXX', 'account_number' => '09173011987'],
            '_meta' => ['idempotency_key' => 'outbox-crash-test'],
        ]));
    } finally {
        $connection->setTransactionManager($originalManager);
    }
    $provider->assertNoDisbursementAttempted();
    expect(DB::table('x_change_treasury_payout_outbox')->where('voucher_id', $voucher->getKey())->value('status'))->toBe('pending');
    $this->artisan('x-change:claim:deliver-treasury-payouts', ['--limit' => 10])->assertSuccessful();
    $provider->assertDisburseCalledTimes(1);
    expect(DB::table('x_change_treasury_payout_outbox')->where('voucher_id', $voucher->getKey())->value('status'))->toBe('completed');
    $this->artisan('x-change:claim:deliver-treasury-payouts', ['--limit' => 10])->assertSuccessful();
    $provider->assertDisburseCalledTimes(1);
});

it('holds an interrupted submission for review rather than sending it again', function (): void {
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider();
    DB::table('x_change_treasury_payout_outbox')->insert([
        'voucher_id' => $voucher->getKey(), 'status' => 'processing', 'lease_token' => 'abandoned',
        'lease_until' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('x_change_payout_submission_claims')->insert([
        'voucher_id' => $voucher->getKey(), 'reference_hash' => hash('sha256', 'uncertain-reference'),
        'claim_type' => 'withdraw', 'created_at' => now(),
    ]);
    $this->artisan('x-change:claim:deliver-treasury-payouts')->assertSuccessful();
    $provider->assertNoDisbursementAttempted();
    expect(DB::table('x_change_treasury_payout_outbox')->where('voucher_id', $voucher->getKey())->value('status'))->toBe('review');
});

it('moves an interrupted approval continuation to review without resubmitting', function (): void {
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider();
    DB::table('x_change_treasury_payout_outbox')->insert([
        'voucher_id' => $voucher->id, 'status' => 'approval_required', 'created_at' => now()->subMinutes(10), 'updated_at' => now(),
    ]);
    DB::table('x_change_payout_submission_claims')->insert([
        'voucher_id' => $voucher->id, 'reference_hash' => hash('sha256', 'approval-reference'),
        'claim_type' => 'approval', 'created_at' => now()->subMinutes(10),
    ]);
    $this->artisan('x-change:claim:deliver-treasury-payouts')->assertSuccessful();
    $provider->assertNoDisbursementAttempted();
    expect(DB::table('x_change_treasury_payout_outbox')->where('voucher_id', $voucher->id)->value('status'))->toBe('review');
});

it('pays a treasury-backed pay code without a legacy cash entity', function (): void {
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['issuer' => $issuer, 'voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider()->willReturnSuccessfulResult(
        transactionId: 'NETBANK-TREASURY-PAYOUT-1',
        provider: 'netbank',
    );
    $reserveBefore = treasuryBackedPayoutPositionBalance(
        $issuer,
        TreasuryPositionPurpose::PayCodeReserve,
    );
    $inventoryBefore = (int) TreasuryInventory::query()->sum('balance_minor');

    $result = app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09173011987',
        'recipient_country' => 'PH',
        'bank_account' => [
            'bank_code' => 'GXCHPHM2XXX',
            'account_number' => '09173011987',
        ],
    ]);

    $reconciliation = DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->sole();

    expect($result->claimed)->toBeTrue()
        ->and($result->status)->toBe('succeeded')
        ->and($result->disbursed_amount)->toBe(20.0)
        ->and($voucher->refresh()->cash)->toBeNull()
        ->and($reconciliation->status)->toBe('succeeded')
        ->and($reconciliation->provider_transaction_id)->toBe('NETBANK-TREASURY-PAYOUT-1')
        ->and($reconciliation->internal_status)->toBe('finalized')
        ->and(data_get(
            $voucher->metadata,
            'treasury.pay_code_reservation.status',
        ))->toBe('settled')
        ->and(treasuryBackedPayoutPositionBalance(
            $issuer,
            TreasuryPositionPurpose::PayCodeReserve,
        ))->toBe($reserveBefore - 2_000)
        ->and((int) TreasuryInventory::query()->sum('balance_minor'))
        ->toBe($inventoryBefore - 2_000)
        ->and(ExecutionJournalEntry::query()
            ->where('event_type', 'pay_code.disbursement.settled')
            ->where('subject_id', (string) $voucher->getKey())
            ->count())->toBe(1);
    expect(VoucherClaim::query()->where('voucher_id', $voucher->getKey())->sole())
        ->status->toBe('succeeded')
        ->disbursed_amount_minor->toBe(2_000);
    $journal = ExecutionJournalEntry::query()
        ->where('event_type', 'pay_code.disbursement.settled')
        ->sole();
    expect($journal->correlation_id)->toBe('pay-code-disbursement:'.$voucher->code)
        ->and($journal->execution_id)->toBe((string) $reconciliation->getKey())
        ->and($journal->money['minor_amount'])->toBe(2_000)
        ->and($journal->money['currency'])->toBe('PHP')
        ->and($journal->payload['provider_status'])->toBe('succeeded')
        ->and($journal->payload['internal_status'])->toBe('finalized')
        ->and($journal->metadata['accounting_authority'])
        ->toBe('treasury_position_operations');

    DisbursementConfirmed::dispatch($reconciliation->fresh());

    expect(ExecutionJournalEntry::query()
        ->where('event_type', 'pay_code.disbursement.settled')
        ->where('subject_id', (string) $voucher->getKey())
        ->count())->toBe(1);
    $provider->assertDisburseCalledTimes(1);
    expect($provider->lastRequest?->amount)->toBe(20.0)
        ->and($provider->lastRequest?->bank_code)->toBe('GXCHPHM2XXX')
        ->and($provider->lastRequest?->account_number)->toBe('09173011987')
        ->and($provider->lastRequest?->external_id)->toBe((string) $voucher->getKey())
        ->and($provider->lastRequest?->external_code)->toBe($voucher->code);
});

it('uses the persisted claim destination instead of the claimant mobile fallback', function (): void {
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider()->willReturnSuccessfulResult(
        transactionId: 'NETBANK-PNB-PAYOUT-1',
        provider: 'netbank',
    );

    $result = app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09455517752',
        'recipient_country' => 'PH',
        'bank_account' => [
            'bank_code' => 'PNBMPHMMTOD',
            'account_number' => '143810077254',
        ],
    ]);

    $claim = VoucherClaim::query()
        ->where('voucher_id', $voucher->getKey())
        ->sole();
    $reconciliation = DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->sole();

    expect($result->status)->toBe('succeeded')
        ->and($claim->bank_code)->toBe('PNBMPHMMTOD')
        ->and($claim->account_number_masked)->toBe('********7254')
        ->and($reconciliation->bank_code)->toBe('PNBMPHMMTOD')
        ->and($reconciliation->account_number_masked)->toBe('********7254')
        ->and($provider->lastRequest?->bank_code)->toBe('PNBMPHMMTOD')
        ->and($provider->lastRequest?->account_number)->toBe('143810077254')
        ->and($provider->lastRequest?->account_number)->not->toBe('09455517752');
    $provider->assertDisburseCalledTimes(1);
});

it('uses the recorded disbursable claim when redundant value flow matches it', function (): void {
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $metadata = (array) $voucher->metadata;
    data_set(
        $metadata,
        'instructions.execution.metadata.value_flow.destination',
        'instapay.gcash.mobile:09173011987',
    );
    $voucher->forceFill(['metadata' => $metadata])->saveQuietly();
    $provider = fakePayoutProvider()->willReturnSuccessfulResult(
        transactionId: 'NETBANK-VALUE-FLOW-PAYOUT-1',
        provider: 'netbank',
    );

    $result = app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09173011987',
        'recipient_country' => 'PH',
        'bank_account' => [
            'bank_code' => 'GXCHPHM2XXX',
            'account_number' => '09173011987',
        ],
    ]);

    expect($result->status)->toBe('succeeded')
        ->and($provider->lastRequest?->bank_code)->toBe('GXCHPHM2XXX')
        ->and($provider->lastRequest?->account_number)->toBe('09173011987');
    $provider->assertDisburseCalledTimes(1);
});

it('ignores a conflicting value flow destination and pays the recorded disbursable claim', function (): void {
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $metadata = (array) $voucher->metadata;
    data_set(
        $metadata,
        'instructions.execution.metadata.value_flow.destination',
        'instapay.gcash.mobile:09179999999',
    );
    $voucher->forceFill(['metadata' => $metadata])->saveQuietly();
    $provider = fakePayoutProvider()->willReturnSuccessfulResult(
        transactionId: 'CLAIM-DESTINATION-ONLY',
        provider: 'netbank',
    );

    $result = app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09173011987',
        'recipient_country' => 'PH',
        'bank_account' => [
            'bank_code' => 'GXCHPHM2XXX',
            'account_number' => '09173011987',
        ],
    ]);

    expect($result->status)->toBe('succeeded')
        ->and($provider->lastRequest?->account_number)->toBe('09173011987');

    $provider->assertDisburseCalledTimes(1);
});

it('fails closed before the provider when the resolved destination differs from the claim', function (): void {
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider()->willReturnSuccessfulResult(
        transactionId: 'MUST-NOT-BE-SUBMITTED',
        provider: 'netbank',
    );
    $contact = fakePayoutContact(mobile: '09455517752');
    $contact->bank_account = 'GXCHPHM2XXX:09455517752';
    $contact->save();
    $voucher->redeemers()->forceCreate([
        'redeemer_id' => $contact->getKey(),
        'redeemer_type' => $contact::class,
        'metadata' => [
            'redemption' => [
                'bank_account' => 'PNBMPHMMTOD:143810077254',
            ],
        ],
    ]);
    $voucher->forceFill(['redeemed_at' => now()])->save();
    VoucherClaim::query()->create([
        'voucher_id' => $voucher->getKey(),
        'claim_number' => 1,
        'status' => 'prepared',
        'claimer_mobile' => '09455517752',
        'bank_code' => 'GXCHPHM2XXX',
        'account_number_masked' => '*******7752',
    ]);

    expect(fn () => app(TreasuryBackedPayCodeDisbursement::class)->handle(
        $voucher->fresh(),
    ))->toThrow(
        RuntimeException::class,
        'Resolved payout destination does not match the recorded claim destination.',
    );
    $provider->assertNoDisbursementAttempted();
    expect(DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->count())->toBe(0);
});

it('journals settlement reached through scheduled provider reconciliation', function (): void {
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['issuer' => $issuer, 'voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider()
        ->willReturnPendingResult(
            transactionId: 'NETBANK-TREASURY-PENDING-1',
            provider: 'netbank',
        )
        ->willResolveCheckStatusAsSuccessful(
            transactionId: 'NETBANK-TREASURY-PENDING-1',
            provider: 'netbank',
        );
    $reserveBefore = treasuryBackedPayoutPositionBalance(
        $issuer,
        TreasuryPositionPurpose::PayCodeReserve,
    );
    $inventoryBefore = (int) TreasuryInventory::query()->sum('balance_minor');

    $result = app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09173011987',
        'recipient_country' => 'PH',
        'bank_account' => [
            'bank_code' => 'GXCHPHM2XXX',
            'account_number' => '09173011987',
        ],
    ]);

    $reconciliation = DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->sole();

    expect($result->status)->toBe('pending_review')
        ->and($reconciliation->status)->toBe('pending')
        ->and($reconciliation->internal_status)->not->toBe('finalized')
        ->and(ExecutionJournalEntry::query()
            ->where('event_type', 'pay_code.disbursement.settled')
            ->count())->toBe(0);

    $this->artisan('xchange:reconcile:pending', ['--json' => true])
        ->assertSuccessful();

    expect($reconciliation->refresh()->status)->toBe('succeeded')
        ->and($reconciliation->internal_status)->toBe('finalized')
        ->and(data_get(
            $voucher->refresh()->metadata,
            'treasury.pay_code_reservation.status',
        ))->toBe('settled')
        ->and(data_get($voucher->metadata, 'disbursement.status'))->toBe('completed')
        ->and(data_get($voucher->metadata, 'disbursement.requires_recovery'))->toBeFalse()
        ->and(data_get($voucher->metadata, 'disbursement.rejection_reason'))->toBeNull()
        ->and(treasuryBackedPayoutPositionBalance(
            $issuer,
            TreasuryPositionPurpose::PayCodeReserve,
        ))->toBe($reserveBefore - 2_000)
        ->and((int) TreasuryInventory::query()->sum('balance_minor'))
        ->toBe($inventoryBefore - 2_000)
        ->and(ExecutionJournalEntry::query()
            ->where('event_type', 'pay_code.disbursement.settled')
            ->where('subject_id', (string) $voucher->getKey())
            ->count())->toBe(1)
        ->and($provider->disburseCallCount)->toBe(1)
        ->and($provider->checkStatusCallCount)->toBe(1);

    $this->artisan('xchange:reconcile:pending', ['--json' => true])
        ->assertSuccessful();

    expect(ExecutionJournalEntry::query()
        ->where('event_type', 'pay_code.disbursement.settled')
        ->where('subject_id', (string) $voucher->getKey())
        ->count())->toBe(1)
        ->and($provider->disburseCallCount)->toBe(1)
        ->and($provider->checkStatusCallCount)->toBe(1);
});

it('holds a provider-rejected payout for beneficiary correction without changing inventory', function (): void {
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['issuer' => $issuer, 'voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider()->willReturnPendingResult(
        transactionId: 'NETBANK-TREASURY-REJECTED-1',
        provider: 'netbank',
    );
    $reserveBefore = treasuryBackedPayoutPositionBalance(
        $issuer,
        TreasuryPositionPurpose::PayCodeReserve,
    );
    $payableBefore = treasuryBackedPayoutPositionBalance(
        $issuer,
        TreasuryPositionPurpose::BeneficiaryPayoutPayable,
    );
    $inventoryBefore = (int) TreasuryInventory::query()->sum('balance_minor');

    $result = app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09173011987',
        'recipient_country' => 'PH',
        'bank_account' => [
            'bank_code' => 'GXCHPHM2XXX',
            'account_number' => '09173011987',
        ],
    ]);
    $reconciliation = DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->sole();
    $reconciliation->forceFill([
        'status' => 'failed',
        'needs_review' => false,
        'error_message' => 'AC01 (Incorrect account number)',
        'completed_at' => now(),
    ])->save();

    DisbursementRejected::dispatch($reconciliation->fresh());

    expect($result->status)->toBe('pending_review')
        ->and($reconciliation->refresh()->internal_status)->toBe('recovery_opened')
        ->and(data_get(
            $voucher->refresh()->metadata,
            'treasury.pay_code_reservation.status',
        ))->toBe('recovery_pending')
        ->and(data_get($voucher->metadata, 'disbursement.status'))->toBe('rejected')
        ->and(data_get($voucher->metadata, 'disbursement.requires_recovery'))->toBeTrue()
        ->and(treasuryBackedPayoutPositionBalance(
            $issuer,
            TreasuryPositionPurpose::PayCodeReserve,
        ))->toBe($reserveBefore - 2_000)
        ->and(treasuryBackedPayoutPositionBalance(
            $issuer,
            TreasuryPositionPurpose::BeneficiaryPayoutPayable,
        ))->toBe($payableBefore + 2_000)
        ->and((int) TreasuryInventory::query()->sum('balance_minor'))->toBe($inventoryBefore)
        ->and(ExecutionJournalEntry::query()
            ->where('event_type', 'pay_code.disbursement.rejected')
            ->where('subject_id', (string) $voucher->getKey())
            ->count())->toBe(1);

    $claim = VoucherClaim::query()->where('voucher_id', $voucher->getKey())->sole();
    expect($claim->status)->toBe('payout_rejected')
        ->and($claim->disbursed_amount_minor)->toBe(0)
        ->and($claim->failure_message)->toBe('AC01 (Incorrect account number)');
    Bus::assertDispatched(
        DispatchVoucherRedemptionFeedbackJob::class,
        fn (DispatchVoucherRedemptionFeedbackJob $job): bool => $job->outcomeFingerprint
            === 'provider-rejected:NETBANK-TREASURY-REJECTED-1',
    );

    DisbursementRejected::dispatch($reconciliation->fresh());

    expect(treasuryBackedPayoutPositionBalance(
        $issuer,
        TreasuryPositionPurpose::PayCodeReserve,
    ))->toBe($reserveBefore - 2_000)
        ->and(treasuryBackedPayoutPositionBalance(
            $issuer,
            TreasuryPositionPurpose::BeneficiaryPayoutPayable,
        ))->toBe($payableBefore + 2_000)
        ->and((int) TreasuryInventory::query()->sum('balance_minor'))->toBe($inventoryBefore)
        ->and(ExecutionJournalEntry::query()
            ->where('event_type', 'pay_code.disbursement.rejected')
            ->where('subject_id', (string) $voucher->getKey())
            ->count())->toBe(1);
    $provider->assertDisburseCalledTimes(1);
    $holdReference = data_get($voucher->metadata, 'treasury.pay_code_reservation.recovery_operation_reference');
    $hold = \LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation::query()
        ->where('operation_reference', $holdReference)->sole();
    $connection = $hold->destinationPosition->connection_reference;
    $destination = \LBHurtado\Wallet\Treasury\Models\TreasuryPosition::query()->whereMorphedTo('principal', $issuer)
        ->where('connection_reference', $connection)->where('purpose', TreasuryPositionPurpose::ClientFunds)->sole();
    $entry = [
        'id' => $reconciliation->id, 'code' => $voucher->code, 'amount_minor' => 2000,
        'transaction' => 'NETBANK-TREASURY-REJECTED-1', 'hold' => $holdReference,
        'evidence' => 'fixture-provider-rejection',
    ];
    $close = fn (array $approved) => app(\LBHurtado\XChange\Services\Treasury\CloseRejectedPayoutForCutover::class)->run(
        $approved, $connection, $destination->position_reference, str_repeat('e', 64),
    );
    expect(fn () => \Illuminate\Support\Facades\DB::transaction(fn () => $close([...$entry, 'transaction' => 'wrong'])))
        ->toThrow(DomainException::class, 'approved cutover record');
    expect(fn () => \Illuminate\Support\Facades\DB::transaction(function () use ($close, $entry): void {
        $close($entry);
        throw new RuntimeException('fixture payout rollback');
    }))->toThrow(RuntimeException::class, 'fixture payout rollback');
    expect($reconciliation->refresh()->internal_status)->toBe('recovery_opened');
    \Illuminate\Support\Facades\DB::transaction(fn () => $close($entry));
    expect($reconciliation->refresh()->internal_status)->toBe('recovery_closed')
        ->and($voucher->refresh()->state->value)->toBe('cancelled')
        ->and((int) TreasuryInventory::query()->sum('balance_minor'))->toBe($inventoryBefore)
        ->and($provider->disburseCallCount)->toBe(1)
        ->and($provider->checkStatusCallCount)->toBe(0);
});

it('refurbishes the same pay code with an immutable corrected destination and settles once', function (): void {
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['issuer' => $issuer, 'voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider()->willReturnPendingResult(
        transactionId: 'NETBANK-REFURBISH-REJECTED-1',
        provider: 'netbank',
    );
    app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09707616025',
        'recipient_country' => 'PH',
        'bank_account' => [
            'bank_code' => 'GXCHPHM2XXX',
            'account_number' => '09707616025',
        ],
    ]);
    $originalReconciliation = DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->sole();
    $originalReconciliation->forceFill([
        'status' => 'failed',
        'needs_review' => false,
        'error_message' => 'AC01 (Incorrect account number)',
        'completed_at' => now(),
        'bank_source_snapshot' => ['provider' => 'netbank', 'account_number' => '991100001234', 'customer_id' => '1234'],
        'payout_identity_snapshot' => [
            'recipient' => ['role' => 'recipient', 'name' => 'Recipient', 'address' => ['address1' => 'Recovery locality', 'city' => 'Manila', 'country' => 'PH', 'postal_code' => '1000', 'source' => 'synthetic']],
        ],
    ])->save();
    DisbursementRejected::dispatch($originalReconciliation->fresh());
    $corruptSource = VoucherBankSource::query()->create([
        'voucher_id' => $voucher->getKey(),
        'source_ciphertext' => ['provider' => 'netbank', 'account_number' => '991100009999', 'customer_id' => '1234'],
    ]);
    expect(fn () => app(RefurbishRejectedPayCodePayout::class)->handle(
        voucher: $voucher, requestedBy: $issuer, bankCode: 'GXCHPHM2XXX', accountNumber: '09173011987',
    ))->toThrow(RuntimeException::class, 'does not match');
    $provider->assertDisburseCalledTimes(1);
    $corruptSource->delete();
    $payableBefore = treasuryBackedPayoutPositionBalance(
        $issuer,
        TreasuryPositionPurpose::BeneficiaryPayoutPayable,
    );
    $inventoryBefore = (int) TreasuryInventory::query()->sum('balance_minor');
    $provider->willReturnSuccessfulResult(
        transactionId: 'NETBANK-REFURBISH-SUCCEEDED-1',
        provider: 'netbank',
    );

    $result = app(RefurbishRejectedPayCodePayout::class)->handle(
        voucher: $voucher,
        requestedBy: $issuer,
        bankCode: 'GXCHPHM2XXX',
        accountNumber: '09173011987',
        mobile: '639173011987',
    );

    expect($result)->toMatchArray([
        'success' => true,
        'pay_code' => $voucher->code,
        'claim_preserved' => true,
        'destination_version' => 1,
        'validation_status' => 'format_valid_provider_unverified',
        'provider_reference' => $voucher->code.'-R1',
        'provider_transaction_id' => 'NETBANK-REFURBISH-SUCCEEDED-1',
        'status' => 'succeeded',
    ])->and(PayoutDestinationRevision::query()->count())->toBe(1)
        ->and(DisbursementReconciliation::query()
            ->where('voucher_id', $voucher->getKey())->count())->toBe(2)
        ->and($originalReconciliation->refresh()->status)->toBe('failed')
        ->and($originalReconciliation->error_message)->toBe('AC01 (Incorrect account number)')
        ->and(data_get(
            $voucher->refresh()->metadata,
            'treasury.pay_code_reservation.status',
        ))->toBe('settled')
        ->and(treasuryBackedPayoutPositionBalance(
            $issuer,
            TreasuryPositionPurpose::BeneficiaryPayoutPayable,
        ))->toBe($payableBefore - 2_000)
        ->and((int) TreasuryInventory::query()->sum('balance_minor'))
        ->toBe($inventoryBefore - 2_000);

    $revision = PayoutDestinationRevision::query()->sole();
    $settledReconciliation = DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->latest('id')
        ->firstOrFail();
    $settledClaim = VoucherClaim::query()
        ->where('voucher_id', $voucher->getKey())
        ->sole();

    expect($provider->lastRequest?->recipient?->address?->address1)->toBe('Recovery locality')
        ->and($provider->lastRequest?->source_account?->account_number)->toBe('991100001234')
        ->and($settledReconciliation->bank_source_snapshot['account_number'])->toBe('991100001234')
        ->and(data_get($settledReconciliation->payout_identity_snapshot, 'recipient.address.address1'))->toBe('Recovery locality')
        ->and($revision->account_number_ciphertext)->toBe('09173011987')
        ->and($revision->mobile_ciphertext)->toBe('09173011987')
        ->and($revision->account_number_masked)->toBe('*******1987')
        ->and(data_get($revision->validation_metadata, 'institution_key'))->toBe('gcash')
        ->and(data_get($revision->validation_metadata, 'institution_name'))->toBe('GCash')
        ->and(data_get($revision->validation_metadata, 'settlement_rail'))->toBe('INSTAPAY')
        ->and(DB::table('x_change_payout_destination_revisions')
            ->value('account_number_ciphertext'))->not->toContain('09173011987')
        ->and((string) DB::table('disbursement_reconciliations')
            ->where('claim_type', 'payout_recovery')
            ->value('raw_request'))->not->toContain('09173011987')
        ->and($settledClaim->status)->toBe('succeeded')
        ->and(data_get($settledClaim->meta, 'disbursement.status'))->toBe('succeeded')
        ->and(data_get($settledClaim->meta, 'disbursement.reconciliation_id'))
        ->toBe($settledReconciliation->getKey())
        ->and(data_get($settledClaim->meta, 'disbursement.provider_transaction_id'))
        ->toBe('NETBANK-REFURBISH-SUCCEEDED-1');
    expect(ExecutionJournalEntry::query()
        ->where('event_type', 'pay_code.payout_destination.revised')
        ->where('subject_id', (string) $voucher->getKey())
        ->count())->toBe(1);
    $provider->assertDisburseCalledTimes(2);

    expect(fn () => app(RefurbishRejectedPayCodePayout::class)->handle(
        voucher: $voucher,
        requestedBy: $issuer,
        bankCode: 'GXCHPHM2XXX',
        accountNumber: '09173011987',
    ))->toThrow(RuntimeException::class);
    $provider->assertDisburseCalledTimes(2);
});

it('lets the canonical otp claim flow correct the same rejected campaign pay code', function (): void {
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['issuer' => $issuer, 'voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider()->willReturnPendingResult(
        transactionId: 'NETBANK-CAMPAIGN-RECOVERY-ORIGINAL-1',
        provider: 'netbank',
    );
    app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09175180722',
        'recipient_country' => 'PH',
        'bank_account' => [
            'bank_code' => 'BNORPHMMXXX',
            'account_number' => '12345678901',
        ],
    ]);
    $rejection = DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->sole();
    $rejection->forceFill([
        'status' => 'failed',
        'needs_review' => false,
        'error_message' => 'AC01 (Incorrect account number)',
        'completed_at' => now(),
    ])->save();
    DisbursementRejected::dispatch($rejection->fresh());
    $metadata = (array) $voucher->refresh()->metadata;
    data_set($metadata, 'instructions.cash.validation.mobile', '09175180722');
    data_set($metadata, 'instructions.validation.otp', ['required' => true, 'on_failure' => 'block']);
    data_set($metadata, 'instructions.inputs.fields', ['mobile', 'otp']);
    data_set($metadata, 'instructions.metadata.custom.claim_evidence.requirements', ['mobile', 'otp']);
    data_set($metadata, 'instructions.metadata.custom.campaign.claim_activation', 'provider_rejection');
    $voucher->forceFill(['metadata' => $metadata])->saveQuietly();
    $provider->willReturnSuccessfulResult(
        transactionId: 'NETBANK-CAMPAIGN-RECOVERY-SUCCEEDED-1',
        provider: 'netbank',
    );

    $result = app(SubmitCampaignPayoutRecoveryClaim::class)->handle($voucher, [
        'mobile' => '09175180722',
        'bank_code' => 'GXCHPHM2XXX',
        'account_number' => '09175180722',
        'inputs' => [
            'mobile' => '09175180722',
            'otp_verified' => true,
            'otp' => [
                'verified' => true,
                'mobile' => '09175180722',
                'verified_at' => now()->toIso8601String(),
                'verification_reference' => 'simulation:campaign-recovery',
                'verification_purpose' => 'form_flow.otp',
            ],
        ],
    ]);

    expect($result->claimed)->toBeTrue()
        ->and($result->voucher_code)->toBe($voucher->code)
        ->and($result->status)->toBe('succeeded')
        ->and(DisbursementReconciliation::query()
            ->where('voucher_id', $voucher->getKey())->count())->toBe(2)
        ->and(data_get($voucher->refresh()->metadata, 'treasury.pay_code_reservation.status'))
        ->toBe('settled')
        ->and(ExecutionJournalEntry::query()
            ->where('event_type', 'pay_code.payout_destination.revised')
            ->where('subject_id', (string) $voucher->getKey())
            ->sole()->metadata['source'])
        ->toBe('cockpit_payout_recovery');
    $provider->assertDisburseCalledTimes(2);
});

it('falls back to the claimant mobile and reopens correction when the provider rejects submission', function (): void {
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['issuer' => $issuer, 'voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider()->willReturnPendingResult(
        transactionId: 'NETBANK-REFURBISH-ORIGINAL-1',
        provider: 'netbank',
    );
    app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09707616025',
        'recipient_country' => 'PH',
        'bank_account' => [
            'bank_code' => 'GXCHPHM2XXX',
            'account_number' => '09707616025',
        ],
    ]);
    $originalReconciliation = DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->sole();
    $originalReconciliation->forceFill([
        'status' => 'failed',
        'needs_review' => false,
        'error_message' => 'AC01 (Incorrect account number)',
        'completed_at' => now(),
    ])->save();
    DisbursementRejected::dispatch($originalReconciliation->fresh());
    $payableBefore = treasuryBackedPayoutPositionBalance(
        $issuer,
        TreasuryPositionPurpose::BeneficiaryPayoutPayable,
    );
    $inventoryBefore = (int) TreasuryInventory::query()->sum('balance_minor');
    $provider->willReturnFailedResult(
        provider: 'netbank',
        metadata: [
            'provider_submission_accepted' => false,
            'failure_phase' => 'provider_submission',
            'failure_code' => 'submission_not_accepted',
            'failure_message' => 'NetBank did not accept the payout submission.',
        ],
    );

    $result = app(RefurbishRejectedPayCodePayout::class)->handle(
        voucher: $voucher,
        requestedBy: $issuer,
        bankCode: 'GXCHPHM2XXX',
        accountNumber: '09853353980',
    );

    $failedRetry = DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->latest('id')
        ->firstOrFail();
    $firstRevision = PayoutDestinationRevision::query()->sole();

    expect($result)->toMatchArray([
        'success' => false,
        'status' => 'failed',
        'provider_submission_accepted' => false,
        'provider_transaction_id' => null,
    ])->and($firstRevision->mobile_ciphertext)->toBe('09707616025')
        ->and($failedRetry->internal_status)->toBe('submission_failed')
        ->and($failedRetry->provider_transaction_id)->toBeNull()
        ->and($failedRetry->needs_review)->toBeFalse()
        ->and(VoucherClaim::query()
            ->where('voucher_id', $voucher->getKey())->sole()->status)
        ->toBe('payout_rejected')
        ->and(data_get(
            $voucher->refresh()->metadata,
            'treasury.pay_code_reservation.status',
        ))->toBe('recovery_pending')
        ->and(treasuryBackedPayoutPositionBalance(
            $issuer,
            TreasuryPositionPurpose::BeneficiaryPayoutPayable,
        ))->toBe($payableBefore)
        ->and((int) TreasuryInventory::query()->sum('balance_minor'))
        ->toBe($inventoryBefore)
        ->and(ExecutionJournalEntry::query()
            ->where('event_type', 'pay_code.payout_retry.submission_failed')
            ->where('subject_id', (string) $voucher->getKey())
            ->count())->toBe(1);
    $provider->assertDisburseCalledTimes(2);

    $this->artisan('xchange:reconcile:pending', ['--json' => true])
        ->assertSuccessful();
    expect($provider->checkStatusCallCount)->toBe(0);

    $provider->willReturnSuccessfulResult(
        transactionId: 'NETBANK-REFURBISH-SUCCEEDED-2',
        provider: 'netbank',
    );
    $secondResult = app(RefurbishRejectedPayCodePayout::class)->handle(
        voucher: $voucher->fresh(),
        requestedBy: $issuer,
        bankCode: 'GXCHPHM2XXX',
        accountNumber: '09173011987',
        mobile: '639173011987',
    );

    expect($secondResult)->toMatchArray([
        'success' => true,
        'status' => 'succeeded',
        'destination_version' => 2,
        'provider_transaction_id' => 'NETBANK-REFURBISH-SUCCEEDED-2',
    ])->and(PayoutDestinationRevision::query()->count())->toBe(2)
        ->and(VoucherClaim::query()
            ->where('voucher_id', $voucher->getKey())->sole()->status)
        ->toBe('succeeded');
    $provider->assertDisburseCalledTimes(3);
    $provider->assertLastRequest(function (PayoutRequestData $request): void {
        expect($request->mobile)->toBe('09173011987');
    });
});

it('guardedly restores an older correction with no provider transaction for explicit retry', function (): void {
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['issuer' => $issuer, 'voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider()->willReturnPendingResult(
        transactionId: 'NETBANK-RESTORE-ORIGINAL-1',
        provider: 'netbank',
    );
    app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09707616025',
        'recipient_country' => 'PH',
        'bank_account' => [
            'bank_code' => 'GXCHPHM2XXX',
            'account_number' => '09707616025',
        ],
    ]);
    $originalReconciliation = DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->sole();
    $originalReconciliation->forceFill([
        'status' => 'failed',
        'needs_review' => false,
        'error_message' => 'AC01 (Incorrect account number)',
        'completed_at' => now(),
    ])->save();
    DisbursementRejected::dispatch($originalReconciliation->fresh());
    $payableBefore = treasuryBackedPayoutPositionBalance(
        $issuer,
        TreasuryPositionPurpose::BeneficiaryPayoutPayable,
    );
    $inventoryBefore = (int) TreasuryInventory::query()->sum('balance_minor');
    $provider->willThrow(new RuntimeException('Synthetic local persistence failure.'));

    $retry = app(RefurbishRejectedPayCodePayout::class)->handle(
        voucher: $voucher,
        requestedBy: $issuer,
        bankCode: 'GXCHPHM2XXX',
        accountNumber: '09853353980',
    );
    $unknownReconciliation = DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->latest('id')
        ->firstOrFail();

    expect($retry['status'])->toBe('unknown')
        ->and($unknownReconciliation->provider_transaction_id)->toBeNull()
        ->and($unknownReconciliation->needs_review)->toBeTrue()
        ->and(VoucherClaim::query()
            ->where('voucher_id', $voucher->getKey())->sole()->status)
        ->toBe('payout_retry_pending');

    $restored = app(RestoreUnsubmittedPayoutCorrection::class)->handle(
        code: (string) $voucher->code,
        restoredBy: $issuer,
        evidenceReference: 'netbank-dashboard:no-operation:F6BG-R1',
        confirmedProviderDidNotAccept: true,
        reconciliationId: (int) $unknownReconciliation->getKey(),
    );

    expect($restored)->toMatchArray([
        'success' => true,
        'reconciliation_status' => 'failed',
        'internal_status' => 'submission_failed',
        'claim_status' => 'payout_rejected',
        'reservation_status' => 'recovery_pending',
        'provider_submission_accepted' => false,
        'provider_call_performed' => false,
        'treasury_changed' => false,
        'replayed' => false,
    ])->and($unknownReconciliation->refresh()->needs_review)->toBeFalse()
        ->and(treasuryBackedPayoutPositionBalance(
            $issuer,
            TreasuryPositionPurpose::BeneficiaryPayoutPayable,
        ))->toBe($payableBefore)
        ->and((int) TreasuryInventory::query()->sum('balance_minor'))
        ->toBe($inventoryBefore)
        ->and(ExecutionJournalEntry::query()
            ->where('event_type', 'pay_code.payout_retry.restored')
            ->where('subject_id', (string) $voucher->getKey())
            ->count())->toBe(1);

    $replayed = app(RestoreUnsubmittedPayoutCorrection::class)->handle(
        code: (string) $voucher->code,
        restoredBy: $issuer,
        evidenceReference: 'netbank-dashboard:no-operation:F6BG-R1',
        confirmedProviderDidNotAccept: true,
        reconciliationId: (int) $unknownReconciliation->getKey(),
    );

    expect($replayed['replayed'])->toBeTrue()
        ->and(ExecutionJournalEntry::query()
            ->where('event_type', 'pay_code.payout_retry.restored')
            ->where('subject_id', (string) $voucher->getKey())
            ->count())->toBe(1)
        ->and($provider->checkStatusCallCount)->toBe(0);
});

it('blocks an invalid corrected wallet destination before a provider call', function (): void {
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['issuer' => $issuer, 'voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider()->willReturnPendingResult(
        transactionId: 'NETBANK-REFURBISH-INVALID-1',
        provider: 'netbank',
    );
    app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09707616025',
        'recipient_country' => 'PH',
        'bank_account' => [
            'bank_code' => 'GXCHPHM2XXX',
            'account_number' => '09707616025',
        ],
    ]);
    $reconciliation = DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->sole();
    $reconciliation->forceFill([
        'status' => 'failed',
        'needs_review' => false,
        'error_message' => 'AC01 (Incorrect account number)',
        'completed_at' => now(),
    ])->save();
    DisbursementRejected::dispatch($reconciliation->fresh());

    expect(fn () => app(RefurbishRejectedPayCodePayout::class)->handle(
        voucher: $voucher,
        requestedBy: $issuer,
        bankCode: 'GXCHPHM2XXX',
        accountNumber: '12345678',
    ))->toThrow(
        ValidationException::class,
        'This wallet requires an 11-digit Philippine mobile account beginning with 09.',
    );

    $provider->assertDisburseCalledTimes(1);
    expect(PayoutDestinationRevision::query()->count())->toBe(0);

    expect(fn () => app(RefurbishRejectedPayCodePayout::class)->handle(
        voucher: $voucher,
        requestedBy: $issuer,
        bankCode: 'NOT-A-SUPPORTED-INSTITUTION',
        accountNumber: '143810077254',
    ))->toThrow(
        ValidationException::class,
        'Choose a supported bank or wallet from the institution list.',
    );

    $provider->assertDisburseCalledTimes(1);
    expect(PayoutDestinationRevision::query()->count())->toBe(0);
});

it('retries a provider-confirmed settlement when its journal write initially fails', function (): void {
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['issuer' => $issuer, 'voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider()->willReturnSuccessfulResult(
        transactionId: 'NETBANK-TREASURY-JOURNAL-RETRY-1',
        provider: 'netbank',
    );
    $provider->willResolveCheckStatusAsSuccessful(
        transactionId: 'NETBANK-TREASURY-JOURNAL-RETRY-1',
        provider: 'netbank',
    );
    $realRecorder = app(ExecutionJournalRecorder::class);
    $failingRecorder = Mockery::mock(ExecutionJournalRecorder::class);
    $failedSettlementWrite = false;
    $failingRecorder->shouldReceive('record')
        ->andReturnUsing(function (ExecutionJournalEntryData $entry) use ($realRecorder, &$failedSettlementWrite) {
            if ($entry->eventType === 'pay_code.disbursement.settled' && ! $failedSettlementWrite) {
                $failedSettlementWrite = true;

                throw new RuntimeException('Synthetic journal outage.');
            }

            return $realRecorder->record($entry);
        });
    $this->app->instance(ExecutionJournalRecorder::class, $failingRecorder);
    $reserveBefore = treasuryBackedPayoutPositionBalance(
        $issuer,
        TreasuryPositionPurpose::PayCodeReserve,
    );
    $inventoryBefore = (int) TreasuryInventory::query()->sum('balance_minor');

    $result = app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09173011987',
        'recipient_country' => 'PH',
        'bank_account' => [
            'bank_code' => 'GXCHPHM2XXX',
            'account_number' => '09173011987',
        ],
    ]);

    $reconciliation = DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->sole();

    expect($result->status)->toBe('succeeded')
        ->and($reconciliation->status)->toBe('succeeded')
        ->and($reconciliation->internal_status)->toBe('journal_pending')
        ->and(data_get(
            $voucher->refresh()->metadata,
            'treasury.pay_code_reservation.status',
        ))->toBe('settled')
        ->and(treasuryBackedPayoutPositionBalance(
            $issuer,
            TreasuryPositionPurpose::PayCodeReserve,
        ))->toBe($reserveBefore - 2_000)
        ->and((int) TreasuryInventory::query()->sum('balance_minor'))
        ->toBe($inventoryBefore - 2_000)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'pay_code.disbursement.settled')->count())->toBe(0)
        ->and($provider->disburseCallCount)->toBe(1);

    $this->app->instance(ExecutionJournalRecorder::class, $realRecorder);

    $this->artisan('xchange:reconcile:pending', ['--json' => true])
        ->assertSuccessful();

    expect($reconciliation->refresh()->internal_status)->toBe('finalized')
        ->and(data_get(
            $voucher->refresh()->metadata,
            'treasury.pay_code_reservation.status',
        ))->toBe('settled')
        ->and(treasuryBackedPayoutPositionBalance(
            $issuer,
            TreasuryPositionPurpose::PayCodeReserve,
        ))->toBe($reserveBefore - 2_000)
        ->and((int) TreasuryInventory::query()->sum('balance_minor'))
        ->toBe($inventoryBefore - 2_000)
        ->and(ExecutionJournalEntry::query()
            ->where('event_type', 'pay_code.disbursement.settled')
            ->count())->toBe(1)
        ->and($provider->disburseCallCount)->toBe(1)
        ->and($provider->checkStatusCallCount)->toBe(1);
});

function treasuryBackedPayoutPositionBalance(
    object $owner,
    TreasuryPositionPurpose $purpose,
): int {
    $position = TreasuryPosition::query()
        ->whereMorphedTo('principal', $owner)
        ->where('connection_reference', 'netbank-primary')
        ->where('purpose', $purpose)
        ->sole();

    return (int) Wallet::query()
        ->findOrFail($position->internal_ledger_id)
        ->balance;
}

it('refuses missing Treasury payout recovery without explicit provider confirmation', function (): void {
    $provider = fakePayoutProvider();

    $this->artisan('xchange:disbursement:resume-missing-treasury', [
        'code' => 'CAMP-SAFE',
        '--json' => true,
    ])->assertFailed();

    $provider->assertNoDisbursementAttempted();
});

it('resumes the known pre-provider reference persistence failure exactly once', function (): void {
    Bus::fake([DispatchVoucherRedemptionFeedbackJob::class]);
    ['voucher' => $voucher] = treasuryBackedVoucherForPayout();
    $provider = fakePayoutProvider()->willReturnSuccessfulResult(
        transactionId: 'NETBANK-TREASURY-RECOVERY-1',
        provider: 'netbank',
    );
    $providerReference = $voucher->code.'-09173011987-S2';
    DisbursementReconciliation::query()->create([
        'voucher_id' => $voucher->getKey(),
        'voucher_code' => $voucher->code,
        'claim_type' => 'withdraw',
        'provider' => 'unknown',
        'provider_reference' => $providerReference,
        'status' => 'unknown',
        'internal_status' => 'recorded',
        'amount' => 20,
        'currency' => 'PHP',
        'bank_code' => 'GXCHPHM2XXX',
        'account_number_masked' => '*******1987',
        'settlement_rail' => 'INSTAPAY',
        'attempt_count' => 1,
        'attempted_at' => now(),
        'needs_review' => true,
        'review_reason' => 'Gateway outcome uncertain',
        'error_message' => 'null external_reference_code on disbursement_attempts',
    ]);

    $claim = app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09173011987',
        'recipient_country' => 'PH',
        'bank_account' => [
            'bank_code' => 'GXCHPHM2XXX',
            'account_number' => '09173011987',
        ],
    ]);

    expect($claim->claimed)->toBeTrue();
    $provider->assertNoDisbursementAttempted();

    $this->artisan('xchange:disbursement:resume-missing-treasury', [
        'code' => $voucher->code,
        '--confirm-no-provider-transfer' => true,
        '--json' => true,
    ])->assertSuccessful();

    $reconciliation = DisbursementReconciliation::query()
        ->where('voucher_id', $voucher->getKey())
        ->sole();

    expect($reconciliation->status)->toBe('succeeded')
        ->and($reconciliation->provider_transaction_id)->toBe('NETBANK-TREASURY-RECOVERY-1')
        ->and($reconciliation->needs_review)->toBeFalse()
        ->and($reconciliation->error_message)->toBeNull()
        ->and(data_get(
            $voucher->refresh()->metadata,
            'treasury.pay_code_reservation.status',
        ))->toBe('settled');
    expect(VoucherClaim::query()->where('voucher_id', $voucher->getKey())->sole())
        ->status->toBe('succeeded')
        ->disbursed_amount_minor->toBe(2_000)
        ->completed_at->not->toBeNull();
    $provider->assertDisburseCalledTimes(1);

    $this->artisan('xchange:disbursement:resume-missing-treasury', [
        'code' => $voucher->code,
        '--confirm-no-provider-transfer' => true,
        '--json' => true,
    ])->assertFailed();
    $provider->assertDisburseCalledTimes(1);
});

/**
 * @return array{issuer: object, voucher: Voucher}
 */
function treasuryBackedVoucherForPayout(bool $withLocation = false, array $additionalInputs = []): array
{
    $issuer = actingAsTestUser();
    enableNetbankTreasuryForTests();
    app(TreasuryAccountPortfolioProvisioningContract::class)->provision(
        $issuer,
        ['netbank-primary'],
    );
    $inventoryOperations = app(TreasuryInventoryOperationContract::class);
    $inventoryOperations->registerInventory(new TreasuryInventoryData(
        inventoryReference: 'inventory:netbank:vca-cash',
        resourceType: 'cash_at_bank',
        currency: 'PHP',
        capacityMinor: 0,
        status: 'requested',
        idempotencyKey: 'register:inventory:netbank:treasury-backed-payout',
        externalReference: 'resource:netbank:corporate-vca',
    ));
    $inventoryOperations->recognize(new TreasuryInventoryRecognitionData(
        operationReference: 'funding-recognition:netbank:treasury-backed-payout',
        inventoryReference: 'inventory:netbank:vca-cash',
        settlementResourceReference: 'resource:netbank:corporate-vca',
        amountMinor: 5_000,
        currency: 'PHP',
        status: 'requested',
        idempotencyKey: 'funding-recognition-key:netbank:treasury-backed-payout',
        externalReference: 'netbank:treasury-backed-payout',
    ));
    app(VerifiedTreasuryFundingAllocationContract::class)->allocate(
        accountReference: 'wallet:'.$issuer->wallet->uuid,
        provider: 'netbank',
        amountMinor: 5_000,
        currency: 'PHP',
        evidenceReference: 'netbank:treasury-backed-payout',
    );
    $instructions = validVoucherInstructions(
        amount: 20,
        overrides: [
            'metadata' => [
                'flow_type' => 'disbursable',
                'issuer_id' => (string) $issuer->getKey(),
            ],
        ],
    )->toArray();
    if ($withLocation) {
        data_set($instructions, 'inputs.fields', ['location']);
    }
    if ($additionalInputs !== []) {
        data_set($instructions, 'inputs', $additionalInputs);
    }
    $voucher = app(IssueTreasuryBackedPayCode::class)->handle(
        issuer: $issuer,
        instructions: $instructions,
        expiresAt: now()->addWeek(),
    );
    app(TreasuryPayCodeAccountingService::class)->reserve(
        accountOwner: $issuer,
        voucher: $voucher,
        connectionReference: 'netbank-primary',
        providerPrincipalMinor: 2_000,
        currency: 'PHP',
    );

    return compact('issuer', 'voucher');
}
