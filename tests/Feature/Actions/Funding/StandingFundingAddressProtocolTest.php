<?php

declare(strict_types=1);

use Bavix\Wallet\Models\Transaction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use LBHurtado\EmiCore\Actions\Funding\RecordProviderFundingObservation;
use LBHurtado\EmiCore\Contracts\StandingFundingAddressProvider;
use LBHurtado\EmiCore\Contracts\StandingFundingCorrectionPolicy;
use LBHurtado\EmiCore\Data\Funding\FundingQrCodeData;
use LBHurtado\EmiCore\Data\Funding\ProviderFundingObservationData;
use LBHurtado\EmiCore\Data\Funding\StandingFundingAddressData;
use LBHurtado\EmiCore\Data\Funding\StandingFundingAddressRequestData;
use LBHurtado\EmiCore\Data\Funding\StandingFundingObservationRequestData;
use LBHurtado\EmiCore\Enums\FundingAddressPurpose;
use LBHurtado\EmiCore\Models\ProviderFundingObservation;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose;
use LBHurtado\Wallet\Treasury\Models\TreasuryInventory;
use LBHurtado\Wallet\Treasury\Models\TreasuryInventoryOperation;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\XChange\Actions\Campaigns\BindCampaignPaymentQr;
use LBHurtado\XChange\Actions\Campaigns\ProvisionCampaignPaymentQr;
use LBHurtado\XChange\Actions\Funding\ActivateStandingFundingAddressBindingMigration;
use LBHurtado\XChange\Actions\Funding\ApproveStandingFundingAddressBindingMigration;
use LBHurtado\XChange\Actions\Funding\GenerateNetbankReusableFundingAddress;
use LBHurtado\XChange\Actions\Funding\InspectStandingFundingAddressBindingMigration;
use LBHurtado\XChange\Actions\Funding\OpenFundingSuspenseCase;
use LBHurtado\XChange\Actions\Funding\ProvisionStandingFundingAddress;
use LBHurtado\XChange\Actions\Funding\ReconcileDedicatedNetbankFundingReceipt;
use LBHurtado\XChange\Actions\Funding\RepairStandingFundingAddressBindingEffectiveAt;
use LBHurtado\XChange\Actions\Funding\RequestStandingFundingAddressBindingMigration;
use LBHurtado\XChange\Actions\Funding\SyncStandingFundingAddress;
use LBHurtado\XChange\Actions\Leads\CreateLeadCampaign;
use LBHurtado\XChange\Contracts\AppendableEventStoreContract;
use LBHurtado\XChange\Contracts\AuditLoggerContract;
use LBHurtado\XChange\Contracts\TreasuryAccountPortfolioProvisioningContract;
use LBHurtado\XChange\Enums\AccountFundingReceiptStatus;
use LBHurtado\XChange\Enums\CampaignEntryMode;
use LBHurtado\XChange\Enums\CampaignPaymentAmountMode;
use LBHurtado\XChange\Enums\FundingRecognitionMode;
use LBHurtado\XChange\Enums\StandingFundingAddressBindingMigrationStatus;
use LBHurtado\XChange\Enums\TreasuryOperatorCapability;
use LBHurtado\XChange\Events\FundingProjectionChanged;
use LBHurtado\XChange\Jobs\Campaigns\CreditCollectionCampaignProceedsJob;
use LBHurtado\XChange\Models\AccountFundingReceipt;
use LBHurtado\XChange\Models\CampaignPaymentEvidenceQuarantine;
use LBHurtado\XChange\Models\CampaignPaymentQrBinding;
use LBHurtado\XChange\Models\CampaignPaymentRecognition;
use LBHurtado\XChange\Models\FundingDestinationPreference;
use LBHurtado\XChange\Models\FundingSuspenseCase;
use LBHurtado\XChange\Models\LeadCampaign;
use LBHurtado\XChange\Models\PayCodeTemplate;
use LBHurtado\XChange\Models\StandingFundingAddress;
use LBHurtado\XChange\Models\StandingFundingAddressBindingEffectiveTimeCorrection;
use LBHurtado\XChange\Models\StandingFundingAddressBindingHead;
use LBHurtado\XChange\Models\StandingFundingAddressBindingMigration;
use LBHurtado\XChange\Models\StandingFundingAddressBindingRevision;
use LBHurtado\XChange\Models\TreasuryOperatorAuthorization;
use LBHurtado\XChange\Services\CheckProviderSourceAccountReadiness;
use LBHurtado\XChange\Services\Funding\StandingFundingAccountReferenceResolver;
use LBHurtado\XChange\Services\Funding\StandingFundingAddressBindingResolver;
use LBHurtado\XChange\Services\Funding\StandingFundingDestinationResolver;
use LBHurtado\XChange\Support\Logging\CacheAuditLogger;

beforeEach(function () {
    enableNetbankTreasuryForTests();
    config()->set('x-change.legal.eula.enabled', false);
});
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LBHurtado\EmiCore\Contracts\StandingFundingAddressProfileInspector;
use LBHurtado\EmiCore\Data\Funding\FundingDestinationData;
use LBHurtado\EmiCore\Data\Funding\StandingFundingAddressProfileData;
use LBHurtado\EmiCore\Data\Funding\StandingFundingAddressProfileRequestData;
use LBHurtado\XChange\Actions\Banking\AssignNetbankAccount;
use LBHurtado\XChange\Contracts\VerifiedTreasuryFundingAllocationContract;
use LBHurtado\XChange\Enums\StandingFundingRuntimeMode;
use LBHurtado\XChange\Exceptions\FundingDestinationUnavailable;
use LBHurtado\XChange\Exceptions\FundingSettlementDenied;
use LBHurtado\XChange\Exceptions\StandingFundingAddressBindingTimeUnavailable;
use LBHurtado\XChange\Exceptions\StandingFundingAddressConflict;
use LBHurtado\XChange\Models\StandingFundingRuntimeControl;
use LBHurtado\XChange\Models\StandingFundingSyncRun;
use LBHurtado\XChange\Services\Banking\AssignedBankTreasuryConnection;
use LBHurtado\XChange\Services\Funding\FundingQrMerchantProfileResolver;
use LBHurtado\XChange\Services\Funding\StandingFundingAddressProviderRegistry;
use LBHurtado\XChange\Services\Treasury\TreasuryAccountBalanceReadModel;
use LBHurtado\XChange\Services\Treasury\TreasuryProviderConnectionCatalog;
use LBHurtado\XChange\Services\Treasury\TreasuryProvisioningService;
use LBHurtado\XChange\Support\Auth\MobileNumber;
use LBHurtado\XJournal\Models\ExecutionJournalEntry;

beforeEach(function () {
    config()->set('x-change.funding.standing_addresses.limits', [
        'minimum_amount_minor' => 100,
        'maximum_amount_minor' => 5_000_000,
        'daily_limit_minor' => 10_000_000,
    ]);
    config()->set(
        'x-change.funding.standing_addresses.creditable_provider_statuses',
        ['settled'],
    );
    config()->set(
        'x-change.funding.standing_addresses.enforce_configured_recognition_mode',
        false,
    );
});

it('records the queue wait separately from a fixture-backed worker check', function (): void {
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $owner = actingAsTestUser(0);
    $wallet = $owner->wallet()->where('slug', 'platform')->firstOrFail();
    $address = provisionStandingAddress($owner, 'wallet:'.$wallet->uuid, FundingAddressPurpose::AccountFunding, FundingRecognitionMode::ObserveOnly);
    StandingFundingRuntimeControl::query()->create([
        'provider_code' => 'netbank',
        'mode' => StandingFundingRuntimeMode::Bounded,
        'generation' => 1,
        'batch_limit' => 1,
        'backlog_ceiling' => 25,
        'last_transition' => 'test_fixture',
        'transitioned_at' => now(),
    ]);
    Schema::create('standing_funding_test_jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    config([
        'x-change.funding.standing_addresses.enabled' => true,
        'x-change.funding.providers.netbank.enabled' => true,
        'queue.default' => 'standing-funding-test',
        'queue.connections.standing-funding-test' => [
            'driver' => 'database',
            'table' => 'standing_funding_test_jobs',
            'queue' => 'x-change-funding',
            'retry_after' => 90,
            'after_commit' => false,
        ],
    ]);

    $this->artisan('xchange:funding:sync-standing')->assertSuccessful();
    $run = StandingFundingSyncRun::query()->sole();
    expect($run->standing_funding_address_id)->toBe($address->getKey())
        ->and($run->getRawOriginal('queue_acknowledged_at'))->not->toBeNull()
        ->and($run->getRawOriginal('worker_picked_up_at'))->toBeNull();

    $this->travel(60)->seconds();
    config(['x-change.funding.verification_provider_rate_limit_per_minute' => 1]);
    RateLimiter::hit(md5('x-change-provider-verificationnetbank'), 60);
    $workerOptions = [
        'connection' => 'standing-funding-test',
        '--queue' => 'x-change-funding',
        '--once' => true,
    ];
    $this->artisan('queue:work', $workerOptions)->assertSuccessful();

    $run->refresh();
    $firstPickup = $run->getRawOriginal('worker_picked_up_at');
    expect($firstPickup)->not->toBeNull()
        ->and($run->started_at)->toBeNull()
        ->and($provider->observationRequests)->toBeEmpty();

    $this->travel(62)->seconds();
    $this->artisan('queue:work', $workerOptions)->assertSuccessful();

    $run->refresh();
    expect($run->getRawOriginal('worker_picked_up_at'))->toBe($firstPickup);
    $pickedUp = CarbonImmutable::parse($firstPickup);
    $acknowledged = CarbonImmutable::parse($run->getRawOriginal('queue_acknowledged_at'));
    expect($run->status->value)->toBe('succeeded')
        ->and($provider->observationRequests)->toHaveCount(1)
        ->and($acknowledged->diffInSeconds($pickedUp))->toBeGreaterThanOrEqual(59)
        ->and($run->started_at)->not->toBeNull()
        ->and($run->finished_at)->not->toBeNull();
});

it('persists an immutable purpose-bound address without storing plaintext', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);

    $first = app(ProvisionStandingFundingAddress::class)->handle(
        owner: $user,
        accountReference: 'wallet:'.$wallet->uuid,
        provider: 'netbank',
        purpose: FundingAddressPurpose::AccountFunding,
        recognitionMode: FundingRecognitionMode::ObserveOnly,
    );
    $second = app(ProvisionStandingFundingAddress::class)->handle(
        owner: $user,
        accountReference: 'wallet:'.$wallet->uuid,
        provider: 'netbank',
        purpose: FundingAddressPurpose::AccountFunding,
        recognitionMode: FundingRecognitionMode::Automatic,
    );

    expect($second->address->is($first->address))->toBeTrue()
        ->and($second->address->purpose)->toBe(FundingAddressPurpose::AccountFunding)
        ->and($second->address->recognition_mode)->toBe(FundingRecognitionMode::ObserveOnly)
        ->and(StandingFundingAddress::query()->count())->toBe(1)
        ->and($second->providerAddress->fundingAddress)->toBe($provider->fundingAddress)
        ->and($provider->requests)->toHaveCount(1);

    $stored = DB::table('x_change_standing_funding_addresses')->sole();
    $storedQr = DB::table('x_change_standing_funding_qr_artifacts')->sole();

    expect($stored->funding_address_ciphertext)->not->toContain($provider->fundingAddress)
        ->and($stored->funding_address_hash)->toBe(hash('sha256', $provider->fundingAddress))
        ->and($stored->derivation_scheme)->toBe('netbank-account-hmac-v2')
        ->and($stored->derivation_key_id)->toBe('test-key-v2')
        ->and($stored->derivation_counter)->toBe(0)
        ->and($stored->reference_length)->toBe(11)
        ->and($storedQr->payload_ciphertext)
        ->not->toContain($first->providerAddress->qrCode->base64Payload);
});

it('provisions and binds one reusable campaign payment QR idempotently', function () {
    config()->set('payment-gateway.netbank.funding.standing_address.scheme', 'netbank-account-hmac-v2');
    $owner = actingAsTestUser(0);
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    configureSharedCampaignPaymentDestination();
    $template = PayCodeTemplate::query()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => (string) $owner->getKey(),
        'name' => 'Cubao to Lucena Personal Accident Plan',
        'base_template_key' => 'blank-pay-code',
        'instructions_ciphertext' => [
            'cash' => ['amount' => 0, 'currency' => 'PHP'],
            'count' => 1,
            'prefix' => 'POLI',
            'mask' => '****',
        ],
        'include_amount' => true,
        'include_purpose' => true,
        'status' => 'active',
    ]);
    $campaignInput = [
        'title' => 'Cubao to Lucena Personal Accident Plan',
        'usage_key' => 'collection',
        'pay_code_template_id' => $template->id,
        'qr_merchant_name' => 'Hurtado Cousins',
    ];
    $route = route('x-change.cockpit.campaigns.endpoints.store');
    $this->post($route, $campaignInput)->assertSessionHasErrors('qr_merchant_name');
    $this->post($route, [...$campaignInput, 'collection_amount' => '50.00'])
        ->assertRedirect()->assertSessionHasNoErrors();
    $campaign = LeadCampaign::query()->where('title', $campaignInput['title'])->sole();
    $action = app(ProvisionCampaignPaymentQr::class);
    $rules = [
        'allowed_rails' => ['INSTAPAY'],
        'maximum_payments' => 500,
    ];

    $first = $action->handle(
        owner: $owner,
        campaign: $campaign,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: 5_000,
        permittedPaymentRules: $rules,
    );
    $replayed = $action->handle(
        owner: $owner,
        campaign: $campaign,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: 5_000,
        permittedPaymentRules: $rules,
    );

    $expectedAccountReference = implode(':', [
        'campaign',
        $campaign->reference,
        'revision',
        $campaign->active_template_version_id,
    ]);

    expect($replayed->is($first))->toBeTrue()
        ->and($first->fixed_amount_minor)->toBe(5_000)
        ->and($first->standingFundingAddress->purpose)->toBe(FundingAddressPurpose::Payment)
        ->and($first->standingFundingAddress->recognition_mode)->toBe(FundingRecognitionMode::ObserveOnly)
        ->and($first->qrArtifact->qr_mode)->toBe('dynamic')
        ->and($first->qrArtifact->embedded_amount)->toBeTrue()
        ->and(data_get($first->qrArtifact->display_snapshot_ciphertext, 'amount_minor'))->toBe(5_000)
        ->and($provider->requests)->toHaveCount(1)
        ->and($campaign->merchant_display_name)->toBe('Hurtado Cousins')
        ->and($provider->requests[0]->qrMerchant?->displayName)->toBe('Hurtado Cousins')
        ->and(app(FundingQrMerchantProfileResolver::class)->resolve($owner)->displayName)->not->toBe('Hurtado Cousins')
        ->and($provider->requests[0]->accountReference)->toBe($expectedAccountReference)
        ->and($provider->requests[0]->purpose)->toBe(FundingAddressPurpose::Payment)
        ->and($provider->requests[0]->qrAmountMinor)->toBe(5_000)
        ->and(StandingFundingAddress::query()->count())->toBe(1)
        ->and(CampaignPaymentQrBinding::query()->count())->toBe(1)
        ->and(AccountFundingReceipt::query()->count())->toBe(0)
        ->and(Transaction::query()->count())->toBe(0)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(0);
});

it('persists only recognition-supported rules when provisioning a campaign payment QR from the cockpit', function () {
    config()->set('payment-gateway.netbank.funding.standing_address.scheme', 'netbank-account-hmac-v2');
    $owner = actingAsTestUser(0);
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    configureSharedCampaignPaymentDestination();
    $template = PayCodeTemplate::query()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => (string) $owner->getKey(),
        'name' => 'Campaign payment QR controller contract',
        'base_template_key' => 'blank-pay-code',
        'instructions_ciphertext' => [
            'cash' => ['amount' => 0, 'currency' => 'PHP'],
            'count' => 1,
            'prefix' => 'POLI',
            'mask' => '****',
        ],
        'include_amount' => true,
        'include_purpose' => true,
        'status' => 'active',
    ]);
    $campaign = app(CreateLeadCampaign::class)->handle($owner, $template, [
        'title' => 'Campaign payment QR controller contract',
        'settings' => [
            'entry_mode' => CampaignEntryMode::ReusablePaymentQr->value,
            'scenario_run' => ['product' => ['premium_minor' => 5_000]],
        ],
    ]);

    $this->actingAs($owner)
        ->post(route('x-change.cockpit.campaigns.endpoints.payment-qr.store', $campaign->reference))
        ->assertRedirect(route('x-change.cockpit.campaigns.index'));

    $binding = CampaignPaymentQrBinding::query()->sole();

    expect($binding->permitted_payment_rules)->toBe([
        'allowed_rails' => ['INSTAPAY'],
    ])->and($binding->fixed_amount_minor)->toBe(5_000)
        ->and($binding->qrArtifact->qr_mode)->toBe('dynamic')
        ->and($binding->qrArtifact->embedded_amount)->toBeTrue()
        ->and(data_get($binding->qrArtifact->display_snapshot_ciphertext, 'amount_minor'))->toBe(5_000)
        ->and($provider->requests)->toHaveCount(1)
        ->and($provider->requests[0]->qrAmountMinor)->toBe(5_000);
});

it('uses the verified Account mobile when provisioning a mobile-derived campaign payment QR', function () {
    config()->set('payment-gateway.netbank.funding.standing_address.scheme', 'netbank-mobile-v1');
    $owner = actingAsTestUser(0);
    $owner->forceFill([
        'mobile' => '09175180722',
        'mobile_verified_at' => now(),
    ])->save();
    $provider = new StandingFundingAddressProviderFake;
    $provider->scheme = 'netbank-mobile-v1';
    bindStandingFundingProvider($provider);
    configureSharedCampaignPaymentDestination();
    $template = PayCodeTemplate::query()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => (string) $owner->getKey(),
        'name' => 'Mobile-routed campaign template',
        'base_template_key' => 'blank-pay-code',
        'instructions_ciphertext' => [
            'cash' => ['amount' => 0, 'currency' => 'PHP'],
            'count' => 1,
            'prefix' => 'POLI',
            'mask' => '****',
        ],
        'include_amount' => true,
        'include_purpose' => true,
        'status' => 'active',
    ]);
    $campaign = app(CreateLeadCampaign::class)->handle($owner, $template, [
        'title' => 'Mobile-routed campaign',
        'settings' => ['entry_mode' => CampaignEntryMode::ReusablePaymentQr->value],
    ]);

    app(ProvisionCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: 5_000,
    );

    expect($provider->requests)->toHaveCount(1)
        ->and($provider->requests[0]->routingReference)->toBe('09175180722');
});

it('rejects mobile-derived campaign payment QR provisioning without a verified Account mobile', function () {
    config()->set('payment-gateway.netbank.funding.standing_address.scheme', 'netbank-mobile-v1');
    $owner = actingAsTestUser(0);
    $owner->forceFill([
        'mobile' => '09175180722',
        'mobile_verified_at' => null,
    ])->save();
    $provider = new StandingFundingAddressProviderFake;
    $provider->scheme = 'netbank-mobile-v1';
    bindStandingFundingProvider($provider);
    configureSharedCampaignPaymentDestination();
    $template = PayCodeTemplate::query()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => (string) $owner->getKey(),
        'name' => 'Unverified mobile campaign template',
        'base_template_key' => 'blank-pay-code',
        'instructions_ciphertext' => [
            'cash' => ['amount' => 0, 'currency' => 'PHP'],
            'count' => 1,
            'prefix' => 'POLI',
            'mask' => '****',
        ],
        'include_amount' => true,
        'include_purpose' => true,
        'status' => 'active',
    ]);
    $campaign = app(CreateLeadCampaign::class)->handle($owner, $template, [
        'title' => 'Unverified mobile campaign',
        'settings' => ['entry_mode' => CampaignEntryMode::ReusablePaymentQr->value],
    ]);

    expect(fn () => app(ProvisionCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: 5_000,
    ))->toThrow(ValidationException::class, 'Verify the Account mobile')
        ->and($provider->requests)->toBeEmpty();
});

it('rejects cross-account campaign payment QR provisioning before calling the provider', function () {
    $owner = actingAsTestUser(0);
    $otherAccount = actingAsTestUser(0);
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    configureSharedCampaignPaymentDestination();
    $template = PayCodeTemplate::query()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => (string) $owner->getKey(),
        'name' => 'Owned campaign template',
        'base_template_key' => 'blank-pay-code',
        'instructions_ciphertext' => [
            'cash' => ['amount' => 0, 'currency' => 'PHP'],
            'count' => 1,
            'prefix' => 'POLI',
            'mask' => '****',
        ],
        'include_amount' => true,
        'include_purpose' => true,
        'status' => 'active',
    ]);
    $campaign = app(CreateLeadCampaign::class)->handle($owner, $template, [
        'title' => 'Owned campaign',
        'settings' => ['entry_mode' => CampaignEntryMode::ReusablePaymentQr->value],
    ]);

    expect(fn () => app(ProvisionCampaignPaymentQr::class)->handle(
        owner: $otherAccount,
        campaign: $campaign,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: 5_000,
    ))->toThrow(ValidationException::class, 'must belong')
        ->and($provider->requests)->toBeEmpty()
        ->and(StandingFundingAddress::query()->count())->toBe(0)
        ->and(CampaignPaymentQrBinding::query()->count())->toBe(0);
});

it('rejects invalid campaign payment terms before calling the provider', function () {
    $owner = actingAsTestUser(0);
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    configureSharedCampaignPaymentDestination();
    $template = PayCodeTemplate::query()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => (string) $owner->getKey(),
        'name' => 'Invalid terms template',
        'base_template_key' => 'blank-pay-code',
        'instructions_ciphertext' => [
            'cash' => ['amount' => 0, 'currency' => 'PHP'],
            'count' => 1,
            'prefix' => 'POLI',
            'mask' => '****',
        ],
        'include_amount' => true,
        'include_purpose' => true,
        'status' => 'active',
    ]);
    $campaign = app(CreateLeadCampaign::class)->handle($owner, $template, [
        'title' => 'Invalid terms campaign',
        'settings' => ['entry_mode' => CampaignEntryMode::ReusablePaymentQr->value],
    ]);

    expect(fn () => app(ProvisionCampaignPaymentQr::class)->handle(
        owner: $owner,
        campaign: $campaign,
        amountMode: CampaignPaymentAmountMode::Fixed,
        fixedAmountMinor: 0,
    ))->toThrow(ValidationException::class, 'inconsistent')
        ->and($provider->requests)->toBeEmpty()
        ->and(StandingFundingAddress::query()->count())->toBe(0);
});

it('resolves the stable Client Funds ledger instead of the legacy default wallet', function () {
    $user = actingAsTestUser(0);
    $legacyWallet = $user->wallet()->where('slug', 'platform')->sole();

    app(TreasuryAccountPortfolioProvisioningContract::class)->provision(
        $user,
        ['netbank-primary'],
    );

    $clientFunds = TreasuryPosition::query()
        ->whereMorphedTo('principal', $user)
        ->where('provider', 'netbank')
        ->where('currency', 'PHP')
        ->where('purpose', TreasuryPositionPurpose::ClientFunds)
        ->sole();
    $resolved = app(StandingFundingAccountReferenceResolver::class)
        ->resolve($user, 'netbank', 'PHP');

    expect($resolved)
        ->toBe('wallet:'.$clientFunds->internal_ledger_uuid)
        ->not->toBe('wallet:'.$legacyWallet->uuid);
});

it('corrects an unused same-owner mobile binding when its old Account is orphaned', function () {
    $provider = new StandingFundingAddressProviderFake;
    $provider->scheme = 'netbank-mobile-v1';
    $provider->counterZeroAddress = '9150009173011987';
    bindStandingFundingProvider($provider);

    $owner = actingAsTestUser(0);
    $wallet = $owner->wallet()->where('slug', 'platform')->sole();
    $action = app(ProvisionStandingFundingAddress::class);
    $first = $action->handle(
        owner: $owner,
        accountReference: 'wallet:orphaned-ledger',
        provider: 'netbank',
        purpose: FundingAddressPurpose::AccountFunding,
        recognitionMode: FundingRecognitionMode::ObserveOnly,
    )->address;
    $corrected = $action->handle(
        owner: $owner,
        accountReference: 'wallet:'.$wallet->uuid,
        provider: 'netbank',
        purpose: FundingAddressPurpose::AccountFunding,
        recognitionMode: FundingRecognitionMode::ObserveOnly,
    )->address;

    expect($corrected->is($first))->toBeTrue()
        ->and($corrected->account_reference)->toBe('wallet:'.$wallet->uuid)
        ->and(app(StandingFundingAddressBindingResolver::class)
            ->current($corrected)->accountReference)->toBe('wallet:'.$wallet->uuid)
        ->and($corrected->version)->toBe(2)
        ->and(data_get($corrected->metadata, 'binding_corrected'))->toBeTrue()
        ->and(AccountFundingReceipt::query()->count())->toBe(0)
        ->and(StandingFundingAddress::query()->count())->toBe(1);
});

it('recognizes settled provider evidence and credits an Account exactly once', function () {
    config()->set('x-change.funding.broadcast_enabled', true);
    Event::fake([FundingProjectionChanged::class]);
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::Automatic,
    );
    $provider->observations = [
        standingFundingObservation($provider->fundingAddress),
    ];

    $first = app(SyncStandingFundingAddress::class)->handle($address);
    $second = app(SyncStandingFundingAddress::class)->handle($address->refresh());
    $receipt = AccountFundingReceipt::query()->sole();

    expect($first->settled)->toBe(1)
        ->and($first->applied)->toBe(1)
        ->and($second->settled)->toBe(1)
        ->and($second->applied)->toBe(0)
        ->and($receipt->status)->toBe(AccountFundingReceiptStatus::Settled)
        ->and($receipt->gross_amount_minor)->toBe(25_000)
        ->and($receipt->net_amount_minor)->toBe(24_950)
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(24_950)
        ->and(AccountFundingReceipt::query()->count())->toBe(1)
        ->and(TreasuryInventory::query()->sole()->balance_minor)->toBe(24_950)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(1)
        ->and(Transaction::query()->where('type', Transaction::TYPE_DEPOSIT)->count())->toBe(2);

    Event::assertDispatchedTimes(FundingProjectionChanged::class, 1);
    Event::assertDispatched(
        FundingProjectionChanged::class,
        fn (FundingProjectionChanged $event): bool => $event->broadcastWith()['reason']
            === 'account_funding_settled',
    );
});

it('synchronizes funding without materializing the legacy unbounded event index', function () {
    Cache::forever('xchange:events:index', array_fill(0, 50_000, 'legacy-event'));
    app()->instance(
        AuditLoggerContract::class,
        new CacheAuditLogger(app(AppendableEventStoreContract::class)),
    );

    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::Automatic,
    );
    $provider->observations = [
        standingFundingObservation($provider->fundingAddress),
    ];

    $result = app(SyncStandingFundingAddress::class)->handle($address);

    expect($result->applied)->toBe(1)
        ->and(Cache::get('xchange:events:index'))->toHaveCount(50_000)
        ->and(Cache::get('xchange:events:v2:recent-buckets'))->not->toBeEmpty();
});

it('keeps a realtime broadcast outage outside the committed Account credit', function () {
    config()->set('x-change.funding.broadcast_enabled', true);
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::Automatic,
    );
    $provider->observations = [
        standingFundingObservation($provider->fundingAddress),
    ];
    $audit = fakeAuditLogger();
    Event::listen(
        FundingProjectionChanged::class,
        fn () => throw new RuntimeException(
            'wss://signed-secret@unavailable-reverb.test',
        ),
    );

    $result = app(SyncStandingFundingAddress::class)->handle($address);
    $receipt = AccountFundingReceipt::query()->sole();
    $serializedAudit = json_encode($audit->last(), JSON_THROW_ON_ERROR);

    expect($result->applied)->toBe(1)
        ->and($receipt->status)->toBe(AccountFundingReceiptStatus::Settled)
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(24_950)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(1)
        ->and(Transaction::query()->where('type', Transaction::TYPE_DEPOSIT)->count())->toBe(2)
        ->and($audit->hasEvent('funding.projection.broadcast_failed'))->toBeTrue()
        ->and($serializedAudit)->not->toContain('signed-secret')
        ->and($serializedAudit)->not->toContain('unavailable-reverb.test');
});

it('can recognize a pending NetBank observation exactly once when explicitly configured', function () {
    config()->set(
        'x-change.funding.standing_addresses.creditable_provider_statuses',
        ['settled', 'pending'],
    );
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::Automatic,
    );
    $provider->observations = [
        standingFundingObservation(
            $provider->fundingAddress,
            providerStatus: 'pending',
        ),
    ];

    $first = app(SyncStandingFundingAddress::class)->handle($address);
    $second = app(SyncStandingFundingAddress::class)->handle($address->refresh());
    $receipt = AccountFundingReceipt::query()->sole();

    expect($first->applied)->toBe(1)
        ->and($second->applied)->toBe(0)
        ->and($receipt->status)->toBe(AccountFundingReceiptStatus::Settled)
        ->and($receipt->metadata['provider_status_at_recognition'])->toBe('pending')
        ->and($receipt->metadata['provisional_recognition'])->toBeTrue()
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(24_950)
        ->and(AccountFundingReceipt::query()->count())->toBe(1)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(1)
        ->and(Transaction::query()->where('type', Transaction::TYPE_DEPOSIT)->count())->toBe(2);
});

it('converges pending evidence to settled without applying the Account credit again', function () {
    config()->set(
        'x-change.funding.standing_addresses.creditable_provider_statuses',
        ['settled', 'pending'],
    );
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::Automatic,
    );
    $provider->observations = [
        standingFundingObservation(
            $provider->fundingAddress,
            providerStatus: 'pending',
        ),
    ];

    $pending = app(SyncStandingFundingAddress::class)->handle($address);
    $provider->observations = [
        standingFundingObservation(
            $provider->fundingAddress,
            providerStatus: 'settled',
        ),
    ];
    $settled = app(SyncStandingFundingAddress::class)->handle($address->refresh());
    $receipt = AccountFundingReceipt::query()->sole();

    expect($pending->applied)->toBe(1)
        ->and($settled->applied)->toBe(0)
        ->and($receipt->status)->toBe(AccountFundingReceiptStatus::Settled)
        ->and($receipt->providerFundingObservation->provider_status)->toBe('settled')
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(24_950)
        ->and(AccountFundingReceipt::query()->count())->toBe(1)
        ->and(ProviderFundingObservation::query()->count())->toBe(2)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(1)
        ->and(Transaction::query()->where('type', Transaction::TYPE_DEPOSIT)->count())->toBe(2);
});

it('can enforce the configured automatic mode for an existing observe-only address', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::ObserveOnly,
    );
    $provider->observations = [
        standingFundingObservation($provider->fundingAddress),
    ];

    $observed = app(SyncStandingFundingAddress::class)->handle($address);
    config()->set(
        'x-change.funding.standing_addresses.default_recognition_mode',
        FundingRecognitionMode::Automatic->value,
    );
    config()->set(
        'x-change.funding.standing_addresses.enforce_configured_recognition_mode',
        true,
    );
    $applied = app(SyncStandingFundingAddress::class)->handle($address->refresh());

    expect($observed->applied)->toBe(0)
        ->and($applied->applied)->toBe(1)
        ->and($address->refresh()->recognition_mode)->toBe(FundingRecognitionMode::Automatic)
        ->and($address->version)->toBe(2)
        ->and(AccountFundingReceipt::query()->sole()->status)
        ->toBe(AccountFundingReceiptStatus::Settled)
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(24_950)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(1)
        ->and(Transaction::query()->where('type', Transaction::TYPE_DEPOSIT)->count())->toBe(2);
});

it('credits a shared funding address when another NetBank Treasury connection is active', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    configureSharedCampaignPaymentDestination();
    app()->instance(TreasuryProviderConnectionCatalog::class, new TreasuryProviderConnectionCatalog([
        'netbank-primary' => [
            'provider' => 'netbank',
            'mode' => 'required',
            'currency' => 'PHP',
            'inventory_reference' => 'inventory:netbank:vca-cash',
            'settlement_resource_reference' => 'resource:netbank:corporate-vca',
            'settlement_resource_type' => 'cash_at_bank',
            'custody_mode' => 'provider_projection',
        ],
        'personal-netbank' => [
            'provider' => 'netbank',
            'mode' => 'required',
            'currency' => 'PHP',
            'inventory_reference' => 'inventory:netbank:personal',
            'settlement_resource_reference' => 'resource:netbank:personal',
            'settlement_resource_type' => 'cash_at_bank',
            'custody_mode' => 'provider_projection',
        ],
    ]));
    foreach ([
        TreasuryProvisioningService::class,
        TreasuryAccountPortfolioProvisioningContract::class,
        VerifiedTreasuryFundingAllocationContract::class,
    ] as $service) {
        app()->forgetInstance($service);
    }
    $destination = new FundingDestinationData(
        provider: 'netbank',
        mode: 'shared',
        destinationType: 'bank_account',
        accountReference: 'wallet:'.$wallet->uuid,
        displayReference: 'X-Change Test · 113-001-00001-9',
        fingerprint: hash('sha256', 'shared-netbank-primary'),
        verificationStatus: 'configured',
        bankAccountNumber: '113-001-00001-9',
        bankAccountName: 'X-Change Test',
        routingAlias: '91500',
    );
    $address = app(ProvisionStandingFundingAddress::class)->handle(
        owner: $user,
        accountReference: 'wallet:'.$wallet->uuid,
        provider: 'netbank',
        purpose: FundingAddressPurpose::AccountFunding,
        recognitionMode: FundingRecognitionMode::Automatic,
        destination: $destination,
    )->address;
    $provider->observations = [standingFundingObservation($provider->fundingAddress)];

    $result = app(SyncStandingFundingAddress::class)->handle($address);

    expect($result->applied)->toBe(1)
        ->and(AccountFundingReceipt::query()->sole()->status)
        ->toBe(AccountFundingReceiptStatus::Settled)
        ->and(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(24_950);
});

it('refuses recognition when a receipt no longer points to its bound Account', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::ObserveOnly,
    );
    $provider->observations = [
        standingFundingObservation($provider->fundingAddress),
    ];

    app(SyncStandingFundingAddress::class)->handle($address);
    AccountFundingReceipt::query()->sole()
        ->forceFill(['account_reference' => 'wallet:wrong-account'])
        ->saveQuietly();
    config()->set(
        'x-change.funding.standing_addresses.default_recognition_mode',
        FundingRecognitionMode::Automatic->value,
    );
    config()->set(
        'x-change.funding.standing_addresses.enforce_configured_recognition_mode',
        true,
    );

    $result = app(SyncStandingFundingAddress::class)->handle($address->refresh());

    expect($result->applied)->toBe(0)
        ->and($result->suspense)->toBe(1)
        ->and(AccountFundingReceipt::query()->sole()->status)
        ->toBe(AccountFundingReceiptStatus::Suspense)
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(0)
        ->and(Transaction::query()->where('type', Transaction::TYPE_DEPOSIT)->count())->toBe(0);
});

it('keeps observe-only receipts out of Account and Treasury balances', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::ObserveOnly,
    );
    $provider->observations = [
        standingFundingObservation($provider->fundingAddress),
    ];

    $result = app(SyncStandingFundingAddress::class)->handle($address);
    $receipt = AccountFundingReceipt::query()->sole();

    expect($result->observed)->toBe(1)
        ->and($receipt->status)->toBe(AccountFundingReceiptStatus::Observed)
        ->and($receipt->verified_at)->not->toBeNull()
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(0);
});

it('requires owner approval before supervised recognition can credit the Account', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::Supervised,
    );
    $provider->observations = [
        standingFundingObservation($provider->fundingAddress),
    ];

    $result = app(SyncStandingFundingAddress::class)->handle($address);
    $receipt = AccountFundingReceipt::query()->sole();

    expect($result->awaitingApproval)->toBe(1)
        ->and($receipt->status)->toBe(AccountFundingReceiptStatus::AwaitingApproval)
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0);

    $response = $this->postJson(route(
        'x-change.cockpit.funding.standing-addresses.netbank.receipts.approve',
        $receipt,
    ));
    $settled = $receipt->refresh();

    $response
        ->assertOk()
        ->assertJsonPath('schema', 'x-change.cockpit.account-funding-receipt-approval.v1')
        ->assertJsonPath('receipt.status', 'settled');

    expect($settled->status)->toBe(AccountFundingReceiptStatus::Settled)
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(24_950)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(1);
});

it('preserves legacy evidence while correcting a post-activation NetBank credit once', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::ObserveOnly,
    );
    $occurredAt = $address->activated_at->addMinute()->toDateTimeImmutable();
    $provider->observations = [
        standingFundingObservation(
            $provider->fundingAddress,
            'netbank-corrected-transaction',
            2_500,
            feeAmountMinor: 2_500,
            netAmountMinor: 0,
            occurredAt: $occurredAt,
        ),
    ];

    $legacy = app(SyncStandingFundingAddress::class)->handle($address);
    $receipt = AccountFundingReceipt::query()->sole();
    $originalObservation = $receipt->providerFundingObservation()->sole();

    expect($legacy->suspense)->toBe(1)
        ->and($receipt->status)->toBe(AccountFundingReceiptStatus::Suspense)
        ->and($receipt->suspense_reason)->toBe('non_positive_net_amount')
        ->and($originalObservation->fee_amount_minor)->toBe(2_500)
        ->and($originalObservation->net_amount_minor)->toBe(0);

    $provider->observations = [
        standingFundingObservation(
            $provider->fundingAddress,
            'netbank-corrected-transaction',
            2_500,
            feeAmountMinor: 0,
            netAmountMinor: 2_500,
            occurredAt: $occurredAt,
            metadata: [
                'destination_verified' => true,
                'address_purpose' => FundingAddressPurpose::AccountFunding->value,
                'normalization_version' => 'netbank-standing-credit-v2',
                'incoming_credit_amount_is_net_received' => true,
            ],
        ),
    ];

    $corrected = app(SyncStandingFundingAddress::class)->handle($address->refresh());
    $receipt->refresh();
    $correctedObservation = $receipt->providerFundingObservation()->sole();
    $case = FundingSuspenseCase::query()->sole();

    expect($corrected->awaitingApproval)->toBe(1)
        ->and($receipt->status)->toBe(AccountFundingReceiptStatus::AwaitingApproval)
        ->and($receipt->gross_amount_minor)->toBe(2_500)
        ->and($receipt->fee_amount_minor)->toBe(0)
        ->and($receipt->net_amount_minor)->toBe(2_500)
        ->and($receipt->suspense_reason)->toBeNull()
        ->and($receipt->metadata['normalization_correction']['original_observation_id'])
        ->toBe($originalObservation->getKey())
        ->and($correctedObservation->getKey())->not->toBe($originalObservation->getKey())
        ->and($correctedObservation->metadata['normalization_version'])
        ->toBe('netbank-standing-credit-v2')
        ->and($originalObservation->fresh()->fee_amount_minor)->toBe(2_500)
        ->and($originalObservation->fresh()->net_amount_minor)->toBe(0)
        ->and($case->status)->toBe('resolved')
        ->and($case->resolution_code)->toBe('normalization_corrected')
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(ProviderFundingObservation::query()->count())->toBe(2);

    $response = $this->postJson(route(
        'x-change.cockpit.funding.standing-addresses.netbank.receipts.approve',
        $receipt,
    ));
    $replayed = app(SyncStandingFundingAddress::class)->handle($address->refresh());

    $response->assertOk()->assertJsonPath('receipt.status', 'settled');
    expect($replayed->settled)->toBe(1)
        ->and($receipt->refresh()->status)->toBe(AccountFundingReceiptStatus::Settled)
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(2_500)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(1)
        ->and(Transaction::query()->where('type', Transaction::TYPE_DEPOSIT)->count())->toBe(2)
        ->and(AccountFundingReceipt::query()->count())->toBe(1)
        ->and(ProviderFundingObservation::query()->count())->toBe(2);
});

it('does not record or recognize provider transactions from before address activation', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::Automatic,
    );
    $provider->observations = [
        standingFundingObservation(
            $provider->fundingAddress,
            'pre-activation-transaction',
            occurredAt: $address->activated_at->subSecond()->toDateTimeImmutable(),
        ),
    ];

    $result = app(SyncStandingFundingAddress::class)->handle($address);

    expect($result->observed)->toBe(0)
        ->and($result->settled)->toBe(0)
        ->and($result->awaitingApproval)->toBe(0)
        ->and($result->suspense)->toBe(0)
        ->and(AccountFundingReceipt::query()->count())->toBe(0)
        ->and(ProviderFundingObservation::query()->count())->toBe(0)
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(0);
});

it('recovers a corrected observation previously classified as changed evidence', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::ObserveOnly,
    );
    $occurredAt = $address->activated_at->addMinute()->toDateTimeImmutable();
    $provider->observations = [
        standingFundingObservation(
            $provider->fundingAddress,
            'previously-changed-evidence',
            2_500,
            feeAmountMinor: 2_500,
            netAmountMinor: 0,
            occurredAt: $occurredAt,
        ),
    ];

    app(SyncStandingFundingAddress::class)->handle($address);
    $receipt = AccountFundingReceipt::query()->sole();
    $originalObservationId = $receipt->provider_funding_observation_id;
    $correctedData = standingFundingObservation(
        $provider->fundingAddress,
        'previously-changed-evidence',
        2_500,
        feeAmountMinor: 0,
        netAmountMinor: 2_500,
        occurredAt: $occurredAt,
        metadata: [
            'destination_verified' => true,
            'address_purpose' => FundingAddressPurpose::AccountFunding->value,
            'normalization_version' => 'netbank-standing-credit-v2',
            'incoming_credit_amount_is_net_received' => true,
        ],
        payloadHash: hash('sha256', 'updated-provider-history-payload'),
    );
    $correctedObservation = app(RecordProviderFundingObservation::class)
        ->handle($correctedData);
    $receipt->forceFill([
        'provider_funding_observation_id' => $correctedObservation->getKey(),
        'status' => AccountFundingReceiptStatus::Suspense,
        'suspense_reason' => 'provider_evidence_changed',
    ])->saveQuietly();
    app(OpenFundingSuspenseCase::class)->handle(
        provider: 'netbank',
        reasonCode: 'provider_evidence_changed',
        observation: $correctedObservation,
        details: ['account_funding_receipt_reference' => $receipt->reference],
    );
    $provider->observations = [$correctedData];

    $result = app(SyncStandingFundingAddress::class)->handle($address->refresh());

    expect($result->awaitingApproval)->toBe(1)
        ->and($receipt->refresh()->status)->toBe(AccountFundingReceiptStatus::AwaitingApproval)
        ->and($receipt->provider_funding_observation_id)->toBe($correctedObservation->getKey())
        ->and($receipt->metadata['normalization_correction']['original_observation_id'])
        ->toBe($originalObservationId)
        ->and($receipt->net_amount_minor)->toBe(2_500)
        ->and(FundingSuspenseCase::query()->where('status', 'open')->count())->toBe(0)
        ->and(FundingSuspenseCase::query()->where('status', 'resolved')->count())->toBe(2)
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0);
});

it('quarantines previously imported pre-activation receipts without changing balances', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::Automatic,
    );
    $address->forceFill(['activated_at' => now()->subMinutes(10)])->saveQuietly();
    $provider->observations = [
        standingFundingObservation(
            $provider->fundingAddress,
            'imported-before-boundary',
            2_500,
            feeAmountMinor: 2_500,
            netAmountMinor: 0,
            occurredAt: now()->subMinutes(5)->toDateTimeImmutable(),
        ),
    ];

    app(SyncStandingFundingAddress::class)->handle($address->refresh());

    $receipt = AccountFundingReceipt::query()->sole();

    expect($receipt->status)->toBe(AccountFundingReceiptStatus::Suspense)
        ->and(FundingSuspenseCase::query()->sole()->status)->toBe('open');

    $address->forceFill(['activated_at' => now()])->saveQuietly();
    $result = app(SyncStandingFundingAddress::class)->handle($address->refresh());

    expect($result->settled)->toBe(0)
        ->and($receipt->refresh()->status)->toBe(AccountFundingReceiptStatus::Ignored)
        ->and($receipt->suspense_reason)->toBe('pre_activation_transaction')
        ->and(FundingSuspenseCase::query()->sole()->status)->toBe('resolved')
        ->and(FundingSuspenseCase::query()->sole()->resolution_code)
        ->toBe('pre_activation_ignored')
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(0);
});

it('routes unknown destinations and amount-limit failures to suspense', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::Automatic,
    );

    $provider->observations = [
        standingFundingObservation('unregistered-destination', 'txn-unknown'),
    ];
    $unknown = app(SyncStandingFundingAddress::class)->handle($address);

    $provider->observations = [
        standingFundingObservation($provider->fundingAddress, 'txn-too-large', 5_000_001),
    ];
    $limited = app(SyncStandingFundingAddress::class)->handle($address->refresh());

    expect($unknown->suspense)->toBe(1)
        ->and($limited->suspense)->toBe(1)
        ->and(FundingSuspenseCase::query()->pluck('reason_code')->all())
        ->toContain('unknown_funding_address', 'above_maximum_amount')
        ->and(AccountFundingReceipt::query()->sole()->status)
        ->toBe(AccountFundingReceiptStatus::Suspense)
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0);
});

it('classifies payment-purpose observations without crediting the Account', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::Payment,
        FundingRecognitionMode::Automatic,
    );
    $provider->observations = [
        standingFundingObservation($provider->fundingAddress),
    ];

    $first = app(SyncStandingFundingAddress::class)->handle($address);
    $second = app(SyncStandingFundingAddress::class)->handle($address->refresh());
    $observation = ProviderFundingObservation::query()->sole();

    expect($first->observed)->toBe(1)
        ->and($second->observed)->toBe(1)
        ->and(ProviderFundingObservation::query()->count())->toBe(1)
        ->and($observation->provider_transaction_id)->toBe('provider-transaction-1')
        ->and($observation->provider_status)->toBe('settled')
        ->and(AccountFundingReceipt::query()->count())->toBe(0)
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(0);
});

it('routes adverse campaign payment observations to durable attention without crediting', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'campaign:payment-attention',
        FundingAddressPurpose::Payment,
        FundingRecognitionMode::ObserveOnly,
    );
    $template = PayCodeTemplate::query()->create([
        'owner_type' => $user->getMorphClass(),
        'owner_id' => (string) $user->getKey(),
        'name' => 'Payment attention template',
        'base_template_key' => 'blank-pay-code',
        'instructions_ciphertext' => [
            'cash' => ['amount' => 0, 'currency' => 'PHP'],
            'count' => 1,
            'prefix' => 'PAY',
            'mask' => '****',
        ],
        'include_amount' => true,
        'include_purpose' => true,
        'status' => 'active',
    ]);
    $campaign = app(CreateLeadCampaign::class)->handle($user, $template, [
        'title' => 'Payment attention campaign',
        'settings' => ['entry_mode' => CampaignEntryMode::ReusablePaymentQr->value],
    ]);
    app(BindCampaignPaymentQr::class)->handle(
        owner: $user,
        campaign: $campaign,
        address: $address,
        artifact: $address->qrArtifacts()->sole(),
        amountMode: CampaignPaymentAmountMode::Open,
    );
    $provider->observations = [
        standingFundingObservation(
            $provider->fundingAddress,
            providerStatus: 'returned',
            metadata: [
                'destination_verified' => true,
                'address_purpose' => FundingAddressPurpose::Payment->value,
            ],
        ),
    ];

    $result = app(SyncStandingFundingAddress::class)->handle($address);

    expect($result->suspense)->toBe(1)
        ->and($result->settled)->toBe(0)
        ->and($result->applied)->toBe(0)
        ->and(CampaignPaymentEvidenceQuarantine::query()->sole()->reason_code)
        ->toBe('adverse_status')
        ->and(AccountFundingReceipt::query()->count())->toBe(0)
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(Transaction::query()->count())->toBe(0)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(0);
});

it('recognizes a qualifying campaign payment during synchronization without applying funds', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'campaign:payment-recognition',
        FundingAddressPurpose::Payment,
        FundingRecognitionMode::ObserveOnly,
    );
    $template = PayCodeTemplate::query()->create([
        'owner_type' => $user->getMorphClass(),
        'owner_id' => (string) $user->getKey(),
        'name' => 'Payment recognition template',
        'base_template_key' => 'blank-pay-code',
        'instructions_ciphertext' => [
            'cash' => ['amount' => 0, 'currency' => 'PHP'],
            'count' => 1,
            'prefix' => 'PAY',
            'mask' => '****',
        ],
        'include_amount' => true,
        'include_purpose' => true,
        'status' => 'active',
    ]);
    $campaign = app(CreateLeadCampaign::class)->handle($user, $template, [
        'title' => 'Payment recognition campaign',
        'settings' => ['entry_mode' => CampaignEntryMode::ReusablePaymentQr->value],
    ]);
    app(BindCampaignPaymentQr::class)->handle(
        owner: $user,
        campaign: $campaign,
        address: $address,
        artifact: $address->qrArtifacts()->sole(),
        amountMode: CampaignPaymentAmountMode::Open,
        permittedPaymentRules: ['allowed_rails' => ['INSTAPAY']],
    );
    $provider->observations = [
        standingFundingObservation(
            $provider->fundingAddress,
            metadata: [
                'destination_verified' => true,
                'address_purpose' => FundingAddressPurpose::Payment->value,
                'settlement_rail' => 'INSTAPAY',
            ],
        ),
    ];

    $first = app(SyncStandingFundingAddress::class)->handle($address);
    $second = app(SyncStandingFundingAddress::class)->handle($address->refresh());

    expect($first->recognized)->toBe(1)
        ->and($second->recognized)->toBe(1)
        ->and($first->applied)->toBe(0)
        ->and(CampaignPaymentRecognition::query()->count())->toBe(1)
        ->and(CampaignPaymentEvidenceQuarantine::query()->count())->toBe(0)
        ->and(AccountFundingReceipt::query()->count())->toBe(0)
        ->and((int) $wallet->refresh()->balanceInt)->toBe(0)
        ->and(Transaction::query()->count())->toBe(0)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(0);
});

it('retries an HMAC derivation collision with the next persisted counter', function () {
    $provider = new StandingFundingAddressProviderFake;
    $provider->counterZeroAddress = '9150000000000000';
    bindStandingFundingProvider($provider);

    $firstOwner = actingAsTestUser(0);
    $firstWallet = $firstOwner->wallet()->where('slug', 'platform')->firstOrFail();
    $first = provisionStandingAddress(
        $firstOwner,
        'wallet:'.$firstWallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::ObserveOnly,
    );

    $secondOwner = actingAsTestUser(0);
    $secondWallet = $secondOwner->wallet()->where('slug', 'platform')->firstOrFail();
    $second = provisionStandingAddress(
        $secondOwner,
        'wallet:'.$secondWallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::ObserveOnly,
    );

    expect($first->funding_address_ciphertext)->toBe('9150000000000000')
        ->and($first->derivation_counter)->toBe(0)
        ->and($second->funding_address_ciphertext)->not->toBe($first->funding_address_ciphertext)
        ->and($second->derivation_counter)->toBe(1)
        ->and(StandingFundingAddress::query()->count())->toBe(2);
});

it('fails closed when two mobile-derived bindings resolve to the same address', function () {
    $provider = new StandingFundingAddressProviderFake;
    $provider->scheme = 'netbank-mobile-v1';
    $provider->counterZeroAddress = '9150009173011987';
    bindStandingFundingProvider($provider);

    $firstOwner = actingAsTestUser(0);
    $firstWallet = $firstOwner->wallet()->where('slug', 'platform')->firstOrFail();
    provisionStandingAddress(
        $firstOwner,
        'wallet:'.$firstWallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::ObserveOnly,
    );

    $secondOwner = actingAsTestUser(0);
    $secondWallet = $secondOwner->wallet()->where('slug', 'platform')->firstOrFail();

    expect(fn () => provisionStandingAddress(
        $secondOwner,
        'wallet:'.$secondWallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::ObserveOnly,
    ))->toThrow(InvalidArgumentException::class, 'already bound to a different funding ledger');
    expect(StandingFundingAddress::query()->count())->toBe(1);
});

it('migrates a receipt-bearing legacy QR binding without rewriting history or moving Inventory', function () {
    CarbonImmutable::setTestNow('2026-08-17T18:00:00+08:00');
    Event::fake([FundingProjectionChanged::class]);
    $provider = new StandingFundingAddressProviderFake;
    $provider->scheme = 'netbank-mobile-v1';
    bindStandingFundingProvider($provider);
    $owner = actingAsTestUser(0);
    $legacyWallet = $owner->wallet()->where('slug', 'platform')->sole();
    $address = provisionStandingAddress(
        $owner,
        'wallet:'.$legacyWallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::Automatic,
    );

    StandingFundingAddressBindingHead::query()->whereKey($address->getKey())->delete();
    DB::table('x_change_standing_funding_address_binding_revisions')
        ->where('standing_funding_address_id', $address->getKey())
        ->delete();
    $provider->observations = collect(range(1, 15))
        ->map(fn (int $sequence) => standingFundingObservation(
            $provider->fundingAddress,
            providerTransactionId: 'legacy-provider-transaction-'.$sequence,
            occurredAt: now()->addMinutes($sequence)->toDateTimeImmutable(),
        ))
        ->all();
    app(SyncStandingFundingAddress::class)->handle($address->refresh());

    ProviderFundingObservation::query()->create([
        'observation_key' => hash('sha256', 'legacy-provider-transaction-1:pending'),
        'provider_code' => 'netbank',
        'provider_transaction_id' => 'legacy-provider-transaction-1',
        'funding_address' => 'sha256:'.$address->funding_address_hash,
        'provider_account_reference' => 'sha256:'.hash('sha256', 'corporate-account'),
        'gross_amount_minor' => 25_000,
        'fee_amount_minor' => 50,
        'net_amount_minor' => 24_950,
        'currency' => 'PHP',
        'provider_status' => 'pending',
        'occurred_at' => now()->addMinute(),
        'verification_source' => 'netbank-vca-transaction-history',
        'payload_hash' => hash('sha256', 'legacy-provider-transaction-1:pending'),
        'metadata' => [
            'destination_verified' => true,
            'address_purpose' => FundingAddressPurpose::AccountFunding->value,
        ],
    ]);

    $receipt = AccountFundingReceipt::query()->oldest('id')->firstOrFail();
    $addressBefore = (array) DB::table('x_change_standing_funding_addresses')
        ->where('id', $address->getKey())->sole();
    $receiptsBefore = DB::table('x_change_account_funding_receipts')
        ->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    $qrBefore = (array) DB::table('x_change_standing_funding_qr_artifacts')
        ->where('standing_funding_address_id', $address->getKey())->sole();
    $inventoryBefore = TreasuryInventory::query()->sole()->balance_minor;
    app(TreasuryAccountPortfolioProvisioningContract::class)->provision($owner, ['netbank-primary']);
    $targetClientFunds = TreasuryPosition::query()
        ->whereMorphedTo('principal', $owner)
        ->where('provider', 'netbank')
        ->where('currency', 'PHP')
        ->where('purpose', TreasuryPositionPurpose::ClientFunds)
        ->sole();
    $targetReference = 'wallet:'.$targetClientFunds->internal_ledger_uuid;

    expect(fn () => provisionStandingAddress(
        $owner,
        $targetReference,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::Automatic,
    ))->toThrow(
        StandingFundingAddressConflict::class,
        'requires an approved ledger-binding migration',
    );
    $providerRequestCount = count($provider->requests);
    $providerObservationCount = count($provider->observationRequests);
    $maker = actingAsTestUser(0);
    $checker = actingAsTestUser(0);
    grantFundingBindingCapability($maker, TreasuryOperatorCapability::ViewFundingBindings);
    grantFundingBindingCapability($maker, TreasuryOperatorCapability::RequestFundingBindings);
    grantFundingBindingCapability($maker, TreasuryOperatorCapability::ApproveFundingBindings);
    grantFundingBindingCapability($checker, TreasuryOperatorCapability::ApproveFundingBindings);
    grantFundingBindingCapability($checker, TreasuryOperatorCapability::ExecuteFundingBindings);

    $effectiveAt = CarbonImmutable::parse('2026-08-17T21:00:00+08:00');
    $preview = app(InspectStandingFundingAddressBindingMigration::class)
        ->handle($address->refresh(), $effectiveAt);

    $this->artisan('x-change:funding:migrate-standing-address-binding', [
        '--address' => $address->reference,
        '--to-current-client-funds' => true,
        '--effective-at' => $effectiveAt->toRfc3339String(),
        '--operator' => $maker->getKey(),
        '--json' => true,
    ])->assertSuccessful();

    expect($preview['safe'])->toBeTrue()
        ->and($preview['evidence']['receipt_count'])->toBe(15)
        ->and($preview['evidence']['unattributed_observation_count'])->toBe(0)
        ->and($preview['evidence']['provider_calls'])->toBeFalse()
        ->and(StandingFundingAddressBindingMigration::query()->count())->toBe(0)
        ->and(StandingFundingAddressBindingRevision::query()->count())->toBe(0);

    $migration = app(RequestStandingFundingAddressBindingMigration::class)->handle(
        $address->refresh(), $maker, 'legacy-qr-binding-cutover-1', $effectiveAt,
    );
    $requestReplay = app(RequestStandingFundingAddressBindingMigration::class)->handle(
        $address->refresh(), $maker, 'legacy-qr-binding-cutover-1', $effectiveAt,
    );
    expect($requestReplay->getKey())->toBe($migration->getKey());
    expect(fn () => app(RequestStandingFundingAddressBindingMigration::class)->handle(
        $address->refresh(),
        $maker,
        'legacy-qr-binding-cutover-1',
        $effectiveAt->addMinute(),
    ))->toThrow(DomainException::class, 'idempotency key conflicts');
    expect(fn () => app(ApproveStandingFundingAddressBindingMigration::class)->handle(
        $migration,
        $maker,
        'approval:self-check-not-allowed',
    ))->toThrow(DomainException::class, 'independent from its maker');
    $approved = app(ApproveStandingFundingAddressBindingMigration::class)->handle(
        $migration, $checker, 'approval:legacy-qr-binding-cutover-1',
    );
    $activated = app(ActivateStandingFundingAddressBindingMigration::class)
        ->handle($approved, $checker);
    $replayed = app(ActivateStandingFundingAddressBindingMigration::class)
        ->handle($activated, $checker);

    $activatedRevisionId = $activated->refresh()->activated_binding_revision_id;
    expect((string) DB::table('x_change_standing_funding_address_binding_revisions')
        ->where('id', $activatedRevisionId)
        ->value('effective_at'))->toStartWith('2026-08-17 13:00:00');

    DB::table('x_change_standing_funding_address_binding_revisions')
        ->where('id', $activatedRevisionId)
        ->update(['effective_at' => '2026-08-17 21:00:00.000000']);
    CarbonImmutable::setTestNow('2026-08-17T21:10:00+08:00');
    $correction = app(RepairStandingFundingAddressBindingEffectiveAt::class)->handle(
        $activated,
        $checker,
        'legacy-qr-binding-timezone-correction-1',
        'user-approved:legacy-qr-binding-timezone-correction-1',
    );
    $correctionReplay = app(RepairStandingFundingAddressBindingEffectiveAt::class)->handle(
        $activated,
        $checker,
        'legacy-qr-binding-timezone-correction-1',
        'user-approved:legacy-qr-binding-timezone-correction-1',
    );

    $bindings = app(StandingFundingAddressBindingResolver::class);
    $beforeCutover = $bindings->at($address->refresh(), $effectiveAt->subMicrosecond());
    $atCutover = $bindings->at($address->refresh(), $effectiveAt);

    expect(fn () => $bindings->at($address->refresh(), null))
        ->toThrow(
            StandingFundingAddressBindingTimeUnavailable::class,
        );

    expect($activated->status)->toBe(StandingFundingAddressBindingMigrationStatus::Activated)
        ->and($replayed->getKey())->toBe($activated->getKey())
        ->and(StandingFundingAddressBindingRevision::query()->count())->toBe(2)
        ->and(StandingFundingAddressBindingEffectiveTimeCorrection::query()->count())->toBe(1)
        ->and($correctionReplay->is($correction))->toBeTrue()
        ->and($correction->original_effective_at->toRfc3339String())->toBe('2026-08-17T21:00:00+00:00')
        ->and($correction->corrected_effective_at->toRfc3339String())->toBe('2026-08-17T13:00:00+00:00')
        ->and($beforeCutover->accountReference)->toBe('wallet:'.$legacyWallet->uuid)
        ->and($atCutover->accountReference)->toBe($targetReference)
        ->and($receipt->refresh()->standing_funding_address_binding_revision_id)->toBeNull()
        ->and($receipt->account_reference)->toBe('wallet:'.$legacyWallet->uuid)
        ->and(AccountFundingReceipt::query()
            ->whereNotNull('standing_funding_address_binding_revision_id')->count())->toBe(0)
        ->and(TreasuryInventory::query()->sole()->balance_minor)->toBe($inventoryBefore)
        ->and(count($provider->requests))->toBe($providerRequestCount)
        ->and(count($provider->observationRequests))->toBe($providerObservationCount)
        ->and((array) DB::table('x_change_standing_funding_addresses')
            ->where('id', $address->getKey())->sole())->toBe($addressBefore)
        ->and(DB::table('x_change_account_funding_receipts')->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all())->toBe($receiptsBefore)
        ->and((array) DB::table('x_change_standing_funding_qr_artifacts')
            ->where('standing_funding_address_id', $address->getKey())->sole())->toBe($qrBefore);

    $journalEntries = ExecutionJournalEntry::query()
        ->whereIn('event_type', [
            'funding.standing_address.binding_migration.requested',
            'funding.standing_address.binding_migration.approved',
            'funding.standing_address.binding_revision.activated',
            'funding.standing_address.binding_revision.effective_at_corrected',
        ])
        ->orderBy('id')
        ->get();
    $serializedJournal = $journalEntries->toJson();

    expect($journalEntries)->toHaveCount(4)
        ->and($serializedJournal)->not->toContain($legacyWallet->uuid)
        ->and($serializedJournal)->not->toContain($targetClientFunds->internal_ledger_uuid);

    CarbonImmutable::setTestNow($effectiveAt->addSecond());
    expect($bindings->current($address->refresh())->accountReference)->toBe($targetReference);

    $legacyBalanceBefore = $legacyWallet->refresh()->balanceInt;
    $targetBalanceBefore = treasuryClientFundsLedger($owner)->getBalanceIntAttribute();
    $provider->observations[] = standingFundingObservation(
        $provider->fundingAddress,
        providerTransactionId: 'post-cutover-provider-transaction',
        occurredAt: $effectiveAt->addSecond()->toDateTimeImmutable(),
    );
    app(SyncStandingFundingAddress::class)->handle($address->refresh());
    $postCutoverReceipt = AccountFundingReceipt::query()
        ->where('provider_transaction_key', hash('sha256', implode("\0", [
            'netbank',
            'post-cutover-provider-transaction',
        ])))
        ->sole();

    expect($postCutoverReceipt->standing_funding_address_binding_revision_id)
        ->toBe($activated->activated_binding_revision_id)
        ->and($postCutoverReceipt->account_reference)->toBe($targetReference)
        ->and($legacyWallet->refresh()->balanceInt)->toBe($legacyBalanceBefore)
        ->and(treasuryClientFundsLedger($owner)->getBalanceIntAttribute())
        ->toBe($targetBalanceBefore + 24_950);

    ProviderFundingObservation::query()->create([
        'observation_key' => hash('sha256', 'unrepresented-provider-transaction'),
        'provider_code' => 'netbank',
        'provider_transaction_id' => 'unrepresented-provider-transaction',
        'funding_address' => 'sha256:'.$address->funding_address_hash,
        'provider_account_reference' => 'sha256:'.hash('sha256', 'corporate-account'),
        'gross_amount_minor' => 25_000,
        'fee_amount_minor' => 50,
        'net_amount_minor' => 24_950,
        'currency' => 'PHP',
        'provider_status' => 'settled',
        'occurred_at' => $effectiveAt->addMinutes(2),
        'settled_at' => $effectiveAt->addMinutes(3),
        'verification_source' => 'netbank-vca-transaction-history',
        'payload_hash' => hash('sha256', 'unrepresented-provider-transaction:settled'),
        'metadata' => [
            'destination_verified' => true,
            'address_purpose' => FundingAddressPurpose::AccountFunding->value,
        ],
    ]);
    $unsafePreview = app(InspectStandingFundingAddressBindingMigration::class)
        ->handle($address->refresh(), $effectiveAt->addHours(2));

    expect($unsafePreview['safe'])->toBeFalse()
        ->and($unsafePreview['evidence']['unattributed_observation_count'])->toBe(1)
        ->and($unsafePreview['evidence']['predicates']['no_unattributed_provider_observations'])
        ->toBeFalse();
    CarbonImmutable::setTestNow();
});

function grantFundingBindingCapability(
    object $operator,
    TreasuryOperatorCapability $capability,
): void {
    TreasuryOperatorAuthorization::query()->create([
        'operator_type' => $operator->getMorphClass(),
        'operator_id' => $operator->getKey(),
        'capability' => $capability->value,
        'authorization_reference' => 'test:'.$capability->value.':'.$operator->getKey(),
        'granted_by_type' => $operator->getMorphClass(),
        'granted_by_id' => $operator->getKey(),
        'valid_from' => now()->subMinute(),
    ]);
}

function bindStandingFundingProvider(StandingFundingAddressProviderFake $provider): void
{
    app()->instance(
        StandingFundingAddressProviderRegistry::class,
        new StandingFundingAddressProviderRegistry([$provider]),
    );
}

function configureSharedCampaignPaymentDestination(): void
{
    config()->set('payment-gateway.netbank.funding.corporate_account_number', '113-001-00001-9');
    config()->set('payment-gateway.netbank.funding.corporate_account_name', 'X-Change Test');
    config()->set('payment-gateway.netbank.funding.vca_alias', '91500');
}

function provisionStandingAddress(
    object $owner,
    string $accountReference,
    FundingAddressPurpose $purpose,
    FundingRecognitionMode $recognitionMode,
): StandingFundingAddress {
    return app(ProvisionStandingFundingAddress::class)->handle(
        owner: $owner,
        accountReference: $accountReference,
        provider: 'netbank',
        purpose: $purpose,
        recognitionMode: $recognitionMode,
    )->address;
}

function standingFundingObservation(
    string $fundingAddress,
    string $providerTransactionId = 'provider-transaction-1',
    int $grossAmountMinor = 25_000,
    int $feeAmountMinor = 50,
    ?int $netAmountMinor = null,
    ?DateTimeImmutable $occurredAt = null,
    ?array $metadata = null,
    ?string $payloadHash = null,
    string $providerStatus = 'settled',
): ProviderFundingObservationData {
    $effectiveOccurredAt = $occurredAt ?? now()->addMinute()->toDateTimeImmutable();

    return new ProviderFundingObservationData(
        provider: 'netbank',
        providerTransactionId: $providerTransactionId,
        grossAmountMinor: $grossAmountMinor,
        feeAmountMinor: $feeAmountMinor,
        netAmountMinor: $netAmountMinor ?? $grossAmountMinor - $feeAmountMinor,
        currency: 'PHP',
        providerStatus: $providerStatus,
        verificationSource: 'netbank-vca-transaction-history',
        payloadHash: $payloadHash ?? hash('sha256', $providerTransactionId.':'.$providerStatus),
        fundingAddress: 'sha256:'.hash('sha256', $fundingAddress),
        providerAccountReference: 'sha256:'.hash('sha256', 'corporate-account'),
        occurredAt: $effectiveOccurredAt,
        settledAt: $providerStatus === 'settled'
            ? $effectiveOccurredAt->modify('+1 minute')
            : null,
        metadata: $metadata ?? [
            'destination_verified' => true,
            'address_purpose' => FundingAddressPurpose::AccountFunding->value,
        ],
    );
}

final class StandingFundingAddressProviderFake implements StandingFundingAddressProfileInspector, StandingFundingAddressProvider, StandingFundingCorrectionPolicy
{
    public string $fundingAddress = '9150012345678901';

    public string $scheme = 'netbank-account-hmac-v2';

    public ?string $counterZeroAddress = null;

    /** @var list<ProviderFundingObservationData> */
    public array $observations = [];

    /** @var list<StandingFundingAddressRequestData> */
    public array $requests = [];

    /** @var list<StandingFundingObservationRequestData> */
    public array $observationRequests = [];

    public function providerCode(): string
    {
        return 'netbank';
    }

    public function correctionVersion(ProviderFundingObservation $original, ProviderFundingObservation $corrected): ?string
    {
        return $original->provider_code === 'netbank'
            && $corrected->provider_code === 'netbank'
            && $original->fee_amount_minor === $original->gross_amount_minor
            && $original->net_amount_minor === 0
            && $corrected->fee_amount_minor === 0
            && $corrected->net_amount_minor === $corrected->gross_amount_minor
            && data_get($corrected->metadata, 'normalization_version') === 'netbank-standing-credit-v2'
            && data_get($corrected->metadata, 'incoming_credit_amount_is_net_received') === true
                ? 'netbank-standing-credit-v2'
                : null;
    }

    public function inspectStandingFundingAddressProfile(StandingFundingAddressProfileRequestData $request): StandingFundingAddressProfileData
    {
        $scheme = (string) config('payment-gateway.netbank.funding.standing_address.scheme', 'netbank-account-hmac-v2');
        $requiresMobile = $scheme === 'netbank-mobile-v1';
        $mobile = MobileNumber::normalize($request->mobile);
        $valid = $request->mobileVerified && is_string($mobile) && preg_match('/\A639\d{9}\z/', $mobile) === 1;

        return new StandingFundingAddressProfileData(
            configured: true, ready: ! $requiresMobile || $valid, status: $valid ? 'available' : 'mobile_not_verified',
            scheme: $scheme, schemeLabel: 'Test profile', schemeWarning: null, productionSafe: ! $requiresMobile,
            requiresVerifiedMobile: $requiresMobile, routingReference: $requiresMobile && $valid ? '0'.substr($mobile, 2) : null,
        );
    }

    public function createStandingFundingAddress(
        StandingFundingAddressRequestData $request,
    ): StandingFundingAddressData {
        $this->requests[] = $request;
        $this->fundingAddress = $request->existingFundingAddress
            ?? ($request->derivationCounter === 0 && $this->counterZeroAddress !== null
                ? $this->counterZeroAddress
                : '91500'.str_pad(
                    (string) (hexdec(substr(hash(
                        'sha256',
                        $request->ownerReference.'|'.$request->purpose->value.'|'.$request->derivationCounter,
                    ), 0, 8)) % 100_000_000_000),
                    11,
                    '0',
                    STR_PAD_LEFT,
                ));

        return new StandingFundingAddressData(
            provider: 'netbank',
            providerReference: 'provider-address-1',
            fundingAddress: $this->fundingAddress,
            accountReference: $request->accountReference,
            purpose: $request->purpose,
            currency: $request->currency,
            qrCode: new FundingQrCodeData(
                mimeType: 'image/png',
                base64Payload: 'cG5n',
                qrMode: $request->qrAmountMinor === null ? 'static' : 'dynamic',
                transactionType: 'p2m',
                embeddedAmount: $request->qrAmountMinor !== null,
                providerGenerated: true,
            ),
            supportsCollisionRetry: $request->existingFundingAddress === null
                && $this->scheme === 'netbank-account-hmac-v2',
            displayData: [
                'derivation_scheme' => $request->existingFundingAddress === null
                    ? $this->scheme
                    : null,
                'derivation_key_id' => $request->existingFundingAddress === null
                    && $this->scheme === 'netbank-account-hmac-v2'
                    ? 'test-key-v2'
                    : null,
                'derivation_counter' => $request->existingFundingAddress === null
                    ? $request->derivationCounter
                    : null,
                'reference_length' => 11,
                'amount_minor' => $request->qrAmountMinor,
            ],
        );
    }

    public function observeStandingFundingAddress(
        StandingFundingObservationRequestData $request,
    ): array {
        $this->observationRequests[] = $request;

        return $this->observations;
    }
}

it('suspends a shared standing address whose frozen bank account differs from the shared account', function () {
    config()->set('payment-gateway.netbank.funding.corporate_account_number', '113-001-00001-9');
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress($user, 'wallet:'.$wallet->uuid, FundingAddressPurpose::AccountFunding, FundingRecognitionMode::Automatic);
    $snapshot = ['provider' => 'netbank', 'mode' => 'shared', 'bankAccountNumber' => '113-001-00006-8'];
    $address->forceFill(['destination_snapshot_ciphertext' => $snapshot])->saveQuietly();
    DB::table('x_change_standing_funding_address_binding_revisions')
        ->where('standing_funding_address_id', $address->id)
        ->update(['destination_snapshot_ciphertext' => Crypt::encryptString(json_encode($snapshot))]);
    $provider->observations = [standingFundingObservation($provider->fundingAddress)];

    $result = app(SyncStandingFundingAddress::class)->handle($address->refresh());
    expect($result->applied)->toBe(0)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(0)
        ->and(AccountFundingReceipt::query()->sole()->status)->toBe(AccountFundingReceiptStatus::Suspense);
});

it('suspends dedicated NetBank standing deposits instead of crediting shared Treasury', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $address = provisionStandingAddress(
        $user,
        'wallet:'.$wallet->uuid,
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::Automatic,
    );
    $snapshot = ['provider' => 'netbank', 'mode' => 'dedicated', 'bankAccountNumber' => '991100001234'];
    $address->forceFill(['destination_snapshot_ciphertext' => $snapshot])->saveQuietly();
    Illuminate\Support\Facades\DB::table('x_change_standing_funding_address_binding_revisions')
        ->where('standing_funding_address_id', $address->id)
        ->update(['destination_snapshot_ciphertext' => Crypt::encryptString(json_encode($snapshot))]);
    $provider->observations = [standingFundingObservation($provider->fundingAddress)];

    $result = app(SyncStandingFundingAddress::class)->handle($address->refresh());
    expect($result->settled)->toBe(0)
        ->and($result->applied)->toBe(0)
        ->and(TreasuryInventoryOperation::query()->count())->toBe(0)
        ->and(AccountFundingReceipt::query()->sole()->status)->toBe(AccountFundingReceiptStatus::Suspense);
});

it('does not provision a dedicated NetBank standing address without isolated Treasury', function () {
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $accountReference = 'wallet:'.$wallet->uuid;
    $destination = new FundingDestinationData(
        provider: 'netbank', mode: 'dedicated', destinationType: 'bank_account',
        accountReference: $accountReference, displayReference: 'Example', fingerprint: 'example',
        verificationStatus: 'assigned', bankAccountNumber: '991100001234',
    );

    expect(fn () => app(ProvisionStandingFundingAddress::class)->handle(
        owner: $user, accountReference: $accountReference, provider: 'netbank',
        purpose: FundingAddressPurpose::AccountFunding, recognitionMode: FundingRecognitionMode::Automatic,
        destination: $destination,
    ))->toThrow(FundingDestinationUnavailable::class, 'not available yet');
    expect(StandingFundingAddress::query()->count())->toBe(0);
});

it('keeps shared and dedicated standing addresses separate for the same wallet', function (bool $migrateExisting) {
    config()->set([
        'x-change.funding.dedicated_netbank_standing_enabled' => true,
        'x-change.funding.standing_addresses.enabled' => true,
        'x-change.funding.standing_addresses.default_recognition_mode' => 'automatic',
    ]);
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    bindStandingFundingProvider($provider);
    $action = app(ProvisionStandingFundingAddress::class);
    $reference = 'wallet:'.$wallet->uuid;
    $shared = $action->handle($user, $reference, 'netbank', FundingAddressPurpose::AccountFunding, FundingRecognitionMode::Automatic);

    $assignment = app(AssignNetbankAccount::class)->handle($user, [
        'account_number' => '991100001234', 'account_name' => 'Example', 'customer_id' => '1234', 'vca_alias' => '54321',
    ]);
    $assignment->providerAccountLink->forceFill(['status' => 'ready', 'verification_status' => 'routing_configured', 'ready_at' => now(), 'capabilities' => ['funding']])->save();
    app()->instance(TreasuryProviderConnectionCatalog::class,
        new TreasuryProviderConnectionCatalog([
            'netbank-primary' => ['provider' => 'netbank', 'mode' => 'required', 'currency' => 'PHP',
                'inventory_reference' => 'inventory:netbank:vca-cash', 'settlement_resource_reference' => 'resource:netbank:corporate-vca',
                'settlement_resource_type' => 'cash_at_bank', 'custody_mode' => 'provider_projection'],
            'personal' => ['provider' => 'netbank', 'mode' => 'required', 'currency' => 'PHP',
                'inventory_reference' => 'inventory:personal', 'settlement_resource_reference' => 'resource:personal',
                'settlement_resource_type' => 'cash_at_bank', 'custody_mode' => 'provider_projection'],
        ]));
    app(AssignedBankTreasuryConnection::class)->bind($user, $assignment->id, 'personal');
    $destination = new FundingDestinationData(
        provider: 'netbank', mode: 'dedicated', destinationType: 'bank_account', accountReference: $reference,
        displayReference: 'Example', fingerprint: hash('sha256', 'personal'), verificationStatus: 'routing_configured',
        bankAccountNumber: '991100001234', bankAccountName: 'Example', routingAlias: '54321', metadata: [
            'assigned_bank_account_link_id' => $assignment->provider_account_link_id, 'treasury_connection_reference' => 'personal',
            'treasury_inventory_reference' => 'inventory:personal', 'treasury_resource_reference' => 'resource:personal',
        ],
    );
    $provider->counterZeroAddress = '9150012345678901';
    expect(fn () => $action->handle($user, $reference, 'netbank', FundingAddressPurpose::AccountFunding, FundingRecognitionMode::Automatic, destination: $destination))
        ->toThrow(FundingDestinationUnavailable::class, 'different funding account');
    expect(StandingFundingAddress::query()->count())->toBe(1);
    FundingDestinationPreference::query()->create([
        'owner_type' => $user->getMorphClass(), 'owner_id' => $user->getKey(),
        'provider_code' => 'netbank', 'mode' => 'dedicated',
        'provider_account_link_id' => $assignment->provider_account_link_id,
    ]);
    app(TreasuryAccountPortfolioProvisioningContract::class)->provision($user, ['netbank-primary', 'personal']);
    $position = TreasuryPosition::query()->whereMorphedTo('principal', $user)
        ->where('purpose', TreasuryPositionPurpose::ClientFunds)->where('connection_reference', 'personal')->sole();
    $reference = 'wallet:'.$position->internal_ledger_uuid;

    $provider->counterZeroAddress = '5432112345678901';
    $provider->observations = [standingFundingObservation(
        '5432112345678901',
        'already-settled-before-commissioning',
        occurredAt: now()->subDay()->toDateTimeImmutable(),
    )];
    $generate = app(GenerateNetbankReusableFundingAddress::class);
    $legacy = null;
    if ($migrateExisting) {
        $sharedPosition = TreasuryPosition::query()->whereMorphedTo('principal', $user)
            ->where('purpose', TreasuryPositionPurpose::ClientFunds)->where('connection_reference', 'netbank-primary')->sole();
        $formerReference = 'wallet:'.$sharedPosition->internal_ledger_uuid;
        $legacy = $action->handle($user, $formerReference, 'netbank', FundingAddressPurpose::AccountFunding, FundingRecognitionMode::Automatic,
            destination: app(StandingFundingDestinationResolver::class)->resolve($user, $formerReference),
            qrMerchant: app(FundingQrMerchantProfileResolver::class)->resolve($user))->address;
        $historicalObservation = ProviderFundingObservation::query()->create([
            'provider_code' => 'netbank',
            'provider_transaction_id' => 'historical-0068-receipt',
            'observation_key' => hash('sha256', 'historical-0068-observation'),
            'funding_address' => 'sha256:'.$legacy->funding_address_hash,
            'gross_amount_minor' => 100,
            'fee_amount_minor' => 0,
            'net_amount_minor' => 100,
            'currency' => 'PHP',
            'provider_status' => 'settled',
            'occurred_at' => now(),
            'settled_at' => now(),
            'verification_source' => 'test',
            'payload_hash' => hash('sha256', 'historical-0068-evidence'),
        ]);
        $historicalReceipt = $legacy->receipts()->create([
            'provider_funding_observation_id' => $historicalObservation->id,
            'provider_transaction_key' => hash('sha256', "netbank\0historical-0068-receipt"),
            'provider_code' => 'netbank',
            'account_reference' => $formerReference,
            'purpose' => FundingAddressPurpose::AccountFunding,
            'recognition_mode_snapshot' => FundingRecognitionMode::Automatic,
            'status' => AccountFundingReceiptStatus::Observed,
            'gross_amount_minor' => 100,
            'fee_amount_minor' => 0,
            'net_amount_minor' => 100,
            'currency' => 'PHP',
            'observed_at' => now(),
        ]);
        $this->travel(2)->seconds();
        $originalQr = $legacy->qrArtifacts()->sole()->getRawOriginal();
        $providerRequestCount = count($provider->requests);

        $anotherUser = actingAsTestUser(0);
        expect(fn () => app(ActivateStandingFundingAddressBindingMigration::class)
            ->forDedicatedOwner($legacy, $anotherUser, $reference))->toThrow(StandingFundingAddressConflict::class);
        expect(fn () => $generate->handle($user))->toThrow(StandingFundingAddressConflict::class);
        $historicalReceipt->forceFill(['status' => AccountFundingReceiptStatus::Settled])->saveQuietly();
        $originalReceipt = $historicalReceipt->refresh()->getRawOriginal();
    }

    $response = $this->actingAs($user)->postJson(route('x-change.cockpit.funding.standing-addresses.netbank.store'), [
        'confirm_account_funding_address' => true,
    ])->assertOk();
    $qr = $generate->handle($user);
    $response->assertJsonPath('address.reference', $qr->reference);

    if ($legacy !== null) {
        $migration = StandingFundingAddressBindingMigration::query()->whereBelongsTo($legacy)->sole();

        expect($qr->reference)->toBe($legacy->reference)
            ->and($legacy->qrArtifacts()->sole()->getRawOriginal())->toBe($originalQr)
            ->and($historicalReceipt->refresh()->getRawOriginal())->toBe($originalReceipt)
            ->and($migration->activatedBy->is($user))->toBeTrue()
            ->and($migration->checker_id)->toBeNull()
            ->and($provider->requests)->toHaveCount($providerRequestCount);
    }
    $personal = StandingFundingAddress::query()->where('reference', $qr->reference)->sole();
    expect($personal->is($shared->address))->toBeFalse()
        ->and($qr->fundingAddress)->toBe('5432112345678901')
        ->and(app(StandingFundingAddressBindingResolver::class)->current($personal)->accountReference)->toBe($reference)
        ->and(data_get($personal->destination_snapshot_ciphertext, 'metadata.treasury_connection_reference'))->toBe('personal');

    $metadata = $personal->metadata ?? [];
    $metadata['ledger_watermark'] = ['status' => 'unavailable'];
    $personal->forceFill(['metadata' => $metadata])->saveQuietly();
    $provider->observations = [standingFundingObservation(
        '5432112345678901',
        'blocked-without-watermark',
        occurredAt: $personal->activated_at->subMinute()->toDateTimeImmutable(),
    )];
    expect(app(SyncStandingFundingAddress::class)->handle($personal->refresh())->applied)->toBe(0)
        ->and(AccountFundingReceipt::query()->count())->toBe($migrateExisting ? 1 : 0);
    $metadata['ledger_watermark'] = ['status' => 'captured'];
    $personal->forceFill(['metadata' => $metadata])->saveQuietly();

    foreach ([TreasuryProvisioningService::class,
        TreasuryAccountPortfolioProvisioningContract::class,
        VerifiedTreasuryFundingAllocationContract::class] as $service) {
        app()->forgetInstance($service);
    }
    $provider->observations = [
        standingFundingObservation(
            '5432112345678901',
            'already-settled-before-commissioning',
            occurredAt: now()->subDay()->toDateTimeImmutable(),
        ),
        standingFundingObservation(
            '5432112345678901',
            'personal-standing-fixture',
            occurredAt: $migrateExisting ? now()->toDateTimeImmutable() : $personal->activated_at->subMinute()->toDateTimeImmutable(),
        ),
    ];
    $first = app(SyncStandingFundingAddress::class)->handle($personal);
    $second = app(SyncStandingFundingAddress::class)->handle($personal->refresh());
    expect($first->applied)->toBe(1)->and($second->applied)->toBe(0)
        ->and(AccountFundingReceipt::query()->where('account_reference', $reference)->sole()->treasury_inventory_reference)->toBe('inventory:personal')
        ->and((bool) data_get(AccountFundingReceipt::query()->where('account_reference', $reference)->sole()->metadata, 'ledger_watermark_timestamp_anomaly_accepted'))->toBe(! $migrateExisting)
        ->and($personal->ledgerWatermarks()->count())->toBe(1)
        ->and(TreasuryInventory::query()->where('inventory_reference', 'inventory:personal')->sole()->balance_minor)->toBe(24_950)
        ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($user, 'netbank', 'personal', 'PHP'))->toBe(24_950)
        ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($user, 'netbank', 'netbank-primary', 'PHP'))->toBe(0)
        ->and(TreasuryInventory::query()->where('inventory_reference', 'inventory:netbank:vca-cash')->exists())->toBeFalse();

    $template = PayCodeTemplate::query()->create([
        'owner_type' => $user->getMorphClass(),
        'owner_id' => (string) $user->getKey(),
        'name' => 'Campaign proceeds test',
        'base_template_key' => 'blank-pay-code',
        'instructions_ciphertext' => ['cash' => ['amount' => 0, 'currency' => 'PHP'], 'count' => 1, 'prefix' => 'TEST', 'mask' => '****'],
        'status' => 'active',
    ]);
    $campaign = app(CreateLeadCampaign::class)->handle($user, $template, [
        'title' => 'Campaign proceeds test',
        'settings' => ['entry_mode' => CampaignEntryMode::ReusablePaymentQr->value, 'collection_amount_minor' => 24_950],
    ]);
    $provider->counterZeroAddress = '5432112345678902';
    $campaignQr = $action->handle($user, 'campaign:'.$campaign->reference.':revision:'.$campaign->active_template_version_id,
        'netbank', FundingAddressPurpose::Payment, FundingRecognitionMode::ObserveOnly, destination: $destination);
    $binding = app(BindCampaignPaymentQr::class)->handle(
        $user, $campaign, $campaignQr->address, $campaignQr->address->qrArtifacts()->sole(), CampaignPaymentAmountMode::Open,
    );
    $provider->observations = [standingFundingObservation(
        '5432112345678902', 'campaign-proceeds-fixture',
        occurredAt: $campaignQr->address->activated_at->addSecond()->toDateTimeImmutable(),
    )];
    Queue::fake();
    expect(app(SyncStandingFundingAddress::class)->handle($campaignQr->address, 'schedule')->recognized)->toBe(1);
    $payment = CampaignPaymentRecognition::query()->where('campaign_payment_qr_binding_id', $binding->id)->sole();
    $before = $payment->getRawOriginal();

    $balance = Mockery::mock(CheckProviderSourceAccountReadiness::class);
    $balance->shouldReceive('handle')->twice()->with(49_900, 'netbank', '991100001234')
        ->andReturn(
            ['ready' => true, 'checked' => true, 'currency' => 'PHP', 'available_balance_minor' => 49_899],
            ['ready' => true, 'checked' => true, 'currency' => 'PHP', 'available_balance_minor' => 49_900],
        );
    app()->instance(CheckProviderSourceAccountReadiness::class, $balance);
    Queue::assertPushed(CreditCollectionCampaignProceedsJob::class, 1);
    $job = Queue::pushed(CreditCollectionCampaignProceedsJob::class)->sole();
    expect($job->recognitionReference)->toBe($payment->reference);
    expect(fn () => app()->call([$job, 'handle']))
        ->toThrow(FundingSettlementDenied::class, 'bank balance');
    expect(AccountFundingReceipt::query()->count())->toBe($migrateExisting ? 2 : 1);
    app()->call([$job, 'handle']);
    $receipt = AccountFundingReceipt::query()->where('provider_transaction_key', $payment->provider_transaction_key)->sole();
    app()->call([$job, 'handle']);
    $replayed = AccountFundingReceipt::query()->where('provider_transaction_key', $payment->provider_transaction_key)->sole();

    expect($replayed->is($receipt))->toBeTrue()
        ->and($receipt->wallet_transaction_id)->not->toBeNull()
        ->and($payment->fresh()->getRawOriginal())->toBe($before)
        ->and(AccountFundingReceipt::query()->count())->toBe($migrateExisting ? 3 : 2)
        ->and(TreasuryInventory::query()->where('inventory_reference', 'inventory:personal')->sole()->balance_minor)->toBe(49_900)
        ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($user, 'netbank', 'personal', 'PHP'))->toBe(49_900)
        ->and(TreasuryInventory::query()->where('inventory_reference', 'inventory:netbank:vca-cash')->exists())->toBeFalse();

})->with(['new binding' => false, 'audited legacy migration' => true]);

it('reconciles the scoped dedicated NetBank receipt once despite a provider timestamp anomaly', function (): void {
    config()->set('x-change.funding.dedicated_netbank_standing_enabled', true);
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->firstOrFail();
    $provider = new StandingFundingAddressProviderFake;
    $provider->counterZeroAddress = '8962809173011987';
    bindStandingFundingProvider($provider);
    $assignment = app(AssignNetbankAccount::class)->handle($user, [
        'account_number' => '113-001-00006-8',
        'account_name' => 'Intel-soln Philippines Inc.',
        'customer_id' => '2720777',
        'vca_alias' => '89628',
    ]);
    $assignment->providerAccountLink->forceFill([
        'status' => 'ready',
        'ready_at' => now(),
        'capabilities' => ['funding'],
    ])->save();
    app()->instance(TreasuryProviderConnectionCatalog::class, new TreasuryProviderConnectionCatalog([
        'personal' => [
            'provider' => 'netbank',
            'mode' => 'required',
            'currency' => 'PHP',
            'inventory_reference' => 'inventory:intel-soln-00006-8',
            'settlement_resource_reference' => 'resource:intel-soln-00006-8',
            'settlement_resource_type' => 'cash_at_bank',
            'custody_mode' => 'provider_projection',
        ],
    ]));
    app(AssignedBankTreasuryConnection::class)->bind($user, $assignment->id, 'personal');
    foreach ([
        TreasuryProvisioningService::class,
        TreasuryAccountPortfolioProvisioningContract::class,
        VerifiedTreasuryFundingAllocationContract::class,
    ] as $service) {
        app()->forgetInstance($service);
    }
    $destination = new FundingDestinationData(
        provider: 'netbank',
        mode: 'dedicated',
        destinationType: 'bank_account',
        accountReference: 'wallet:'.$wallet->uuid,
        displayReference: 'Intel-soln Philippines Inc. · 113-001-00006-8',
        fingerprint: hash('sha256', 'intel-soln-00006-8'),
        verificationStatus: 'routing_configured',
        bankAccountNumber: '113-001-00006-8',
        bankAccountName: 'Intel-soln Philippines Inc.',
        routingAlias: '89628',
        metadata: [
            'assigned_bank_account_link_id' => $assignment->provider_account_link_id,
            'treasury_connection_reference' => 'personal',
            'treasury_inventory_reference' => 'inventory:intel-soln-00006-8',
            'treasury_resource_reference' => 'resource:intel-soln-00006-8',
        ],
    );
    $address = app(ProvisionStandingFundingAddress::class)->handle(
        $user,
        'wallet:'.$wallet->uuid,
        'netbank',
        FundingAddressPurpose::AccountFunding,
        FundingRecognitionMode::Automatic,
        destination: $destination,
    )->address;
    $provider->observations = [standingFundingObservation(
        '8962809173011987',
        '496143170',
        grossAmountMinor: 7_500,
        feeAmountMinor: 0,
        netAmountMinor: 7_500,
        occurredAt: $address->activated_at->subDay()->toDateTimeImmutable(),
    )];

    $first = app(ReconcileDedicatedNetbankFundingReceipt::class)->handle(
        $address,
        '496143170',
        7_500,
        'maya-payment:871256C6EDA9',
    );
    $second = app(ReconcileDedicatedNetbankFundingReceipt::class)->handle(
        $address,
        '496143170',
        7_500,
        'maya-payment:871256C6EDA9',
    );

    expect($first->id)->toBe($second->id)
        ->and($first->status)->toBe(AccountFundingReceiptStatus::Settled)
        ->and($first->net_amount_minor)->toBe(7_500)
        ->and(data_get($first->metadata, 'ledger_watermark_timestamp_anomaly_accepted'))->toBeTrue()
        ->and(data_get($address->fresh()->metadata, 'scoped_reconciliation.payer_evidence_reference_hash'))
        ->toBe(hash('sha256', 'maya-payment:871256C6EDA9'))
        ->and(AccountFundingReceipt::query()->where('provider_transaction_key', hash('sha256', "netbank\0".'496143170'))->count())
        ->toBe(1);
});
