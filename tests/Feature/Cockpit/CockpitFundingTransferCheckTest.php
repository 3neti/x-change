<?php

declare(strict_types=1);

use LBHurtado\EmiCore\Actions\Funding\RecordProviderFundingObservation;
use LBHurtado\EmiCore\Data\Funding\FundingVerificationData;
use LBHurtado\EmiCore\Data\Funding\ProviderFundingHistoryRequestData;
use LBHurtado\EmiCore\Data\Funding\ProviderFundingObservationData;
use LBHurtado\XChange\Actions\Funding\CheckFundingRequestTransfer;
use LBHurtado\XChange\Actions\Funding\CreateFundingRequest;
use LBHurtado\XChange\Data\Funding\CreateFundingRequestData;
use LBHurtado\XChange\Enums\FundingRequestType;
use LBHurtado\XChange\Jobs\Funding\ReconcileBankTransferFundingRequestJob;
use LBHurtado\XChange\Models\BankAccountAssignment;
use LBHurtado\XChange\Models\FundingDestinationPreference;
use LBHurtado\XChange\Models\FundingRequest;
use LBHurtado\XChange\Models\ProviderAccountLink;
use LBHurtado\XChange\Services\Cockpit\FundingRequestCockpitReadModel;
use LBHurtado\XChange\Services\Funding\FundingProviderAdapterRegistry;
use LBHurtado\XChange\Services\Payment\ProviderVerificationBudget;
use LBHurtado\XChange\Services\Treasury\TreasuryAccountBalanceReadModel;
use LBHurtado\XChange\Services\Treasury\TreasuryProviderConnectionCatalog;
use LBHurtado\XChange\Tests\Fakes\FakeFundingProviderAdapter;

it('enforces and presents the configured minimum bank transfer amount', function () {
    enableNetbankTreasuryForTests();
    $requester = actingAsTestUser(0);
    config()->set(
        'x-change.funding.requests.bank_transfer.minimum_requested_amount_minor',
        10_000,
    );

    $this->post(route('x-change.cockpit.funding.requests.store'), [
        'funding_type' => 'bank_transfer',
        'requested_value_minor' => 9_999,
        'currency' => 'PHP',
        'description' => 'Attempt a bank transfer below the configured minimum.',
        'transfer_window' => 'recent',
        'idempotency_key' => 'cockpit-bank-transfer-below-minimum',
    ])->assertSessionHasErrors([
        'requested_value_minor' => 'The minimum bank transfer amount is ₱100.00.',
    ]);

    $readModel = app(FundingRequestCockpitReadModel::class)
        ->forOperator($requester);

    expect(data_get(
        $readModel,
        'bank_transfer.minimum_requested_amount_minor',
    ))->toBe(10_000)
        ->and(data_get(
            $readModel,
            'bank_transfer.minimum_requested_amount',
        ))->toBe('₱100.00');
});

it('lets only the request owner check an InstaPay reference without crediting sender evidence', function () {
    enableNetbankTreasuryForTests();
    $requester = actingAsTestUser(0);
    config()->set(
        'payment-gateway.netbank.funding.corporate_account_number',
        '113-001-00001-9',
    );
    $fundingRequest = app(CreateFundingRequest::class)->handle(
        new CreateFundingRequestData(
            accountReference: 'wallet:'.$requester->wallet->uuid,
            requesterType: $requester::class,
            requesterId: (string) $requester->getKey(),
            fundingType: FundingRequestType::BankTransfer,
            requestedValueMinor: 25_000,
            currency: 'PHP',
            description: 'InstaPay transfer to the configured NetBank account.',
            idempotencyKey: 'cockpit-provider-transfer-check-1001',
            externalReference: '026208691236',
        ),
    );

    config()->set('x-change.funding.verification_provider_rate_limit_per_minute', 1);
    $budget = app(ProviderVerificationBudget::class);
    expect($budget->acquire('netbank', priority: true)['allowed'])->toBeTrue();

    $this->post(route(
        'x-change.cockpit.funding.requests.transfer-checks.store',
        ['fundingRequest' => $fundingRequest->reference],
    ))->assertSessionHas('funding_notice', 'NetBank checks are busy. Try again shortly.');
    $this->travel(61)->seconds();

    $this->post(route(
        'x-change.cockpit.funding.requests.transfer-checks.store',
        ['fundingRequest' => $fundingRequest->reference],
    ))->assertRedirect(route('x-change.cockpit.funding.index', [
        'mode' => 'bank_transfer',
    ]))->assertSessionHas(
        'funding_notice',
        'No exact receiver-side provider record is available yet.',
    );

    $readModel = app(FundingRequestCockpitReadModel::class)
        ->forOperator($requester);

    expect(data_get($readModel, 'requests.0.transfer'))->toMatchArray([
        'provider' => 'netbank',
        'target_label' => 'NetBank ••••0019',
        'reference_hint' => '••••1236',
        'verification_status' => 'provider_unavailable',
        'can_check' => true,
        'provider_authority_required' => true,
    ])->and($fundingRequest->events()
        ->where('event_type', 'provider_check_awaiting_evidence')
        ->count())->toBe(1);

    $otherUser = actingAsTestUser(0);

    $this->actingAs($otherUser)->post(route(
        'x-change.cockpit.funding.requests.transfer-checks.store',
        ['fundingRequest' => $fundingRequest->reference],
    ))->assertNotFound();
});

it('creates a reserved exact transfer instruction without checking the provider early', function () {
    $originalTimezone = date_default_timezone_get();
    date_default_timezone_set('Asia/Manila');
    $this->travelTo(new DateTimeImmutable('2026-07-27T12:00:00+08:00'));
    config()->set('app.timezone', 'Asia/Manila');
    enableNetbankTreasuryForTests();
    $requester = actingAsTestUser(0);
    config()->set(
        'x-change.funding.requests.bank_transfer.reserved_amounts.enabled',
        true,
    );
    config()->set(
        'x-change.funding.requests.bank_transfer.reserved_amounts.minimum_adjustment_minor',
        537,
    );
    config()->set(
        'x-change.funding.requests.bank_transfer.reserved_amounts.maximum_adjustment_minor',
        537,
    );
    config()->set(
        'payment-gateway.netbank.funding.corporate_account_number',
        '113-001-00001-9',
    );

    $this->app->instance(
        FundingProviderAdapterRegistry::class,
        new FundingProviderAdapterRegistry([new FakeFundingProviderAdapter]),
    );

    $this->post(route('x-change.cockpit.funding.requests.store'), [
        'funding_type' => 'bank_transfer',
        'requested_value_minor' => 100_000,
        'currency' => 'PHP',
        'description' => 'Reserve an exact NetBank transfer instruction.',
        'transfer_window' => 'recent',
        'idempotency_key' => 'cockpit-reserved-transfer-1000',
    ])->assertRedirect(route('x-change.cockpit.funding.index', [
        'mode' => 'bank_transfer',
    ]))->assertSessionHas(
        'funding_notice',
        'Transfer exactly ₱1,005.37 to NetBank, then select Check NetBank. The full amount will be credited.',
    );

    $request = FundingRequest::query()->sole();
    $readModel = app(FundingRequestCockpitReadModel::class)
        ->forOperator($requester);

    expect($request->events()
        ->where('event_type', 'provider_check_awaiting_evidence')
        ->count())->toBe(0)
        ->and(data_get($readModel, 'schema'))
        ->toBe('x-change.cockpit.account-funding-requests.v3')
        ->and(data_get($readModel, 'requests.0.requested_value'))
        ->toBe('₱1,000.00')
        ->and(data_get($readModel, 'requests.0.transfer'))->toMatchArray([
            'requested_amount' => '₱1,000.00',
            'matching_adjustment' => '₱5.37',
            'expected_amount' => '₱1,005.37',
            'instruction_status' => 'reserved',
            'full_expected_amount_is_credited' => true,
            'can_check' => true,
        ])
        ->and(data_get(
            $readModel,
            'requests.0.transfer.instruction_expires_at',
        ))->toBe('2026-07-27T12:10:00+08:00')
        ->and(data_get(
            $readModel,
            'bank_transfer.reserved_exact_amounts_enabled',
        ))->toBeTrue()
        ->and(data_get(
            $readModel,
            'bank_transfer.instruction_valid_for_minutes',
        ))->toBe(10);

    $this->travelBack();
    date_default_timezone_set($originalTimezone);
});

it('freezes the selected account through payment, default changes and replay', function () {
    config()->set('x-change.funding.requests.bank_transfer.reserved_amounts.enabled', true);
    $this->travelTo(new DateTimeImmutable('2026-07-27T04:00:00Z'));
    enableNetbankTreasuryForTests();
    $owner = actingAsTestUser(0);
    $shared = config('x-change.treasury.connections.netbank-primary');
    config()->set('x-change.treasury.connections.netbank-dedicated-0068', array_replace($shared, [
        'inventory_reference' => 'inventory:netbank:dedicated-0068',
        'settlement_resource_reference' => 'resource:netbank:dedicated-0068',
    ]));
    app()->forgetInstance(TreasuryProviderConnectionCatalog::class);
    $link = ProviderAccountLink::query()->create([
        'owner_type' => $owner::class,
        'owner_id' => $owner->id,
        'provider' => 'netbank',
        'topology' => 'dedicated',
        'purpose' => 'funding',
        'mode' => 'dedicated',
        'status' => 'ready',
        'ready_at' => now(),
        'routing_profile_ciphertext' => ['bank_account_number' => '113-001-00006-8'],
    ]);
    BankAccountAssignment::query()->create([
        'owner_type' => $owner::class,
        'owner_id' => $owner->id,
        'provider' => 'netbank',
        'provider_account_link_id' => $link->id,
        'account_fingerprint' => hash('sha256', '113001000068'),
        'details_ciphertext' => ['account_number' => '113-001-00006-8'],
        'treasury_connection_reference' => 'netbank-dedicated-0068',
        'treasury_inventory_reference' => 'inventory:netbank:dedicated-0068',
        'treasury_resource_reference' => 'resource:netbank:dedicated-0068',
    ]);
    $preference = FundingDestinationPreference::query()->create([
        'owner_type' => $owner::class,
        'owner_id' => $owner->id,
        'provider_code' => 'netbank',
        'mode' => 'dedicated',
        'provider_account_link_id' => $link->id,
        'version' => 1,
    ]);
    $adapter = new class extends FakeFundingProviderAdapter
    {
        public function createFundingHistoryRequest(ProviderFundingHistoryRequestData $request): ?FundingVerificationData
        {
            config()->set('payment-gateway.netbank.funding.corporate_account_number', match ($request->connectionReference) {
                'netbank-dedicated-0068' => '113-001-00006-8',
                'netbank-primary' => '113-001-00001-9',
            });

            return parent::createFundingHistoryRequest($request);
        }
    };
    $this->app->instance(
        FundingProviderAdapterRegistry::class,
        new FundingProviderAdapterRegistry([$adapter]),
    );
    $fields = [
        'funding_type' => 'bank_transfer',
        'requested_value_minor' => 100_000,
        'currency' => 'PHP',
        'transfer_window' => 'recent',
    ];
    $url = route('x-change.cockpit.funding.requests.store');
    $this->post($url, $fields + ['idempotency_key' => 'unavailable-top-up', 'funding_account' => '999'])->assertSessionHasErrors('funding_account');
    $this->post($url, $fields + ['idempotency_key' => 'dedicated-top-up'])->assertSessionHasNoErrors();
    $dedicated = FundingRequest::query()->sole();
    $this->post($url, $fields + ['idempotency_key' => 'shared-top-up', 'funding_account' => 'shared'])->assertSessionHasNoErrors();
    $sharedRequest = FundingRequest::query()->whereKeyNot($dedicated->id)->sole();
    $preference->update(['mode' => 'shared', 'provider_account_link_id' => null, 'version' => 2]);
    $other = actingAsTestUser(0);
    $this->post($url, $fields + ['idempotency_key' => 'other-owner-top-up', 'funding_account' => (string) $link->id])
        ->assertSessionHasErrors('funding_account');
    $this->actingAs($owner);

    expect($dedicated->transferAmountReservation->connection_reference)->toBe('netbank-dedicated-0068')
        ->and($sharedRequest->transferAmountReservation->connection_reference)->toBe('netbank-primary');
    $readModel = app(FundingRequestCockpitReadModel::class)->forOperator($owner);
    expect(collect($readModel['requests'])->firstWhere('reference', $dedicated->reference)['transfer']['account_number'])
        ->toBe('113-001-00006-8');

    $observation = new ProviderFundingObservationData(
        provider: 'netbank',
        providerTransactionId: 'dedicated-fixture-payment',
        grossAmountMinor: $dedicated->transferAmountReservation->expected_amount_minor,
        feeAmountMinor: 0,
        netAmountMinor: $dedicated->transferAmountReservation->expected_amount_minor,
        currency: 'PHP',
        providerStatus: 'settled',
        verificationSource: 'fixture',
        payloadHash: hash('sha256', 'dedicated-fixture-payment'),
        occurredAt: now()->toDateTimeImmutable(),
        providerAccountReference: 'sha256:'.hash('sha256', '113-001-00001-9'),
        metadata: ['destination_verified' => true, 'connection_reference' => 'netbank-dedicated-0068'],
    );
    app(RecordProviderFundingObservation::class)->handle($observation);
    config()->set('x-change.funding.requests.bank_transfer.provider_history_enabled', false);
    $check = app(CheckFundingRequestTransfer::class);
    expect($check->handle($dedicated)->credited)->toBeFalse();

    config()->set('x-change.funding.requests.bank_transfer.provider_history_enabled', true);
    $adapter->fundingObservation = clone $observation;
    $adapter->fundingObservation->providerTransactionId = 'dedicated-fixture-matching-payment';
    $adapter->fundingObservation->payloadHash = hash('sha256', 'dedicated-fixture-matching-payment');
    $adapter->fundingObservation->providerAccountReference = 'sha256:'.hash('sha256', '113-001-00006-8');
    expect($check->handle($dedicated)->credited)->toBeTrue()
        ->and($adapter->lastVerification?->fundingAddress)->toBe('113001000068')
        ->and($check->handle($dedicated, acquireProviderBudget: true)->status)->toBe('already_credited');
    $balances = app(TreasuryAccountBalanceReadModel::class);
    expect($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-dedicated-0068', 'PHP'))
        ->toBe($dedicated->transferAmountReservation->expected_amount_minor)
        ->and($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP') ?? 0)->toBe(0);

    $adapter->fundingObservation = clone $observation;
    $adapter->fundingObservation->providerTransactionId = 'shared-fixture-payment';
    $adapter->fundingObservation->payloadHash = hash('sha256', 'shared-fixture-payment');
    $adapter->fundingObservation->grossAmountMinor = $sharedRequest->transferAmountReservation->expected_amount_minor;
    $adapter->fundingObservation->netAmountMinor = $sharedRequest->transferAmountReservation->expected_amount_minor;
    $job = new ReconcileBankTransferFundingRequestJob($sharedRequest->id);
    $job->handle($check);
    $job->handle($check);
    expect($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))
        ->toBe($sharedRequest->transferAmountReservation->expected_amount_minor)
        ->and($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-dedicated-0068', 'PHP'))
        ->toBe($dedicated->transferAmountReservation->expected_amount_minor);
});
