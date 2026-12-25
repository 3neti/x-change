<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use LBHurtado\EmiCore\Actions\Funding\RecordProviderFundingObservation;
use LBHurtado\EmiCore\Data\Funding\ProviderFundingObservationData;
use LBHurtado\EmiCore\Models\ProviderFundingObservation;
use LBHurtado\Voucher\Enums\VoucherState;
use LBHurtado\XChange\Actions\Funding\ApproveFundingRequestAndIssueCode;
use LBHurtado\XChange\Actions\Funding\CheckFundingRequestTransfer;
use LBHurtado\XChange\Actions\Funding\CreateFundingRequest;
use LBHurtado\XChange\Actions\Funding\PayApprovedFundingRequest;
use LBHurtado\XChange\Data\Funding\CreateFundingRequestData;
use LBHurtado\XChange\Enums\FundingRequestStatus;
use LBHurtado\XChange\Enums\FundingRequestType;
use LBHurtado\XChange\Enums\FundingTransferWindow;
use LBHurtado\XChange\Events\FundingProjectionChanged;
use LBHurtado\XChange\Events\FundingRequestChanged;
use LBHurtado\XChange\Jobs\Funding\ReconcileBankTransferFundingRequestJob;
use LBHurtado\XChange\Models\FundingRequestTransferMatch;
use LBHurtado\XChange\Models\VoucherCollection;
use LBHurtado\XChange\Services\Funding\FundingProviderAdapterRegistry;
use LBHurtado\XChange\Services\Treasury\TreasuryProviderConnectionCatalog;
use LBHurtado\XChange\Tests\Fakes\FakeFundingProviderAdapter;
use LBHurtado\XChange\Tests\Fakes\User;

it('queries the provider history adapter before matching and crediting', function () {
    $this->travelTo(new DateTimeImmutable('2026-07-27T21:15:00+08:00'));
    enableNetbankTreasuryForTests();
    $requester = actingAsTestUser(0);
    config()->set(
        'x-change.funding.standing_addresses.creditable_provider_statuses',
        ['settled'],
    );
    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingObservation = new ProviderFundingObservationData(
        provider: 'netbank',
        providerTransactionId: 'NETBANK-LIVE-HISTORY-1737',
        grossAmountMinor: 1_737,
        feeAmountMinor: 0,
        netAmountMinor: 1_737,
        currency: 'PHP',
        providerStatus: 'settled',
        verificationSource: 'netbank-corporate-transaction-history',
        payloadHash: hash('sha256', 'NETBANK-LIVE-HISTORY-1737'),
        occurredAt: new DateTimeImmutable('2026-07-27T21:12:00+08:00'),
        settledAt: new DateTimeImmutable('2026-07-27T21:12:00+08:00'),
        metadata: [
            'destination_verified' => true,
        ],
    );
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(
        FakeFundingProviderAdapter::class,
        'emi.funding-provider-adapters',
    );
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);
    $request = app(CreateFundingRequest::class)->handle(
        new CreateFundingRequestData(
            accountReference: 'wallet:'.$requester->wallet->uuid,
            requesterType: $requester::class,
            requesterId: (string) $requester->getKey(),
            fundingType: FundingRequestType::BankTransfer,
            requestedValueMinor: 1_737,
            currency: 'PHP',
            description: 'Live provider history lookup.',
            idempotencyKey: 'provider-history-lookup-1737',
            transferWindow: FundingTransferWindow::Recent,
        ),
    );

    $result = app(CheckFundingRequestTransfer::class)->handle($request);

    expect($result->status)->toBe('credited')
        ->and($adapter->lastVerification?->fundingAddress)
        ->toBe('113001000019')
        ->and($adapter->lastVerification?->expectedAmountMinor)->toBe(1_737)
        ->and($adapter->lastVerification?->destination?->bankAccountNumber)
        ->toBe('113001000019')
        ->and(ProviderFundingObservation::query()->sole()->verification_source)
        ->toBe('netbank-corporate-transaction-history')
        ->and((int) treasuryClientFundsLedger($requester)->balance)
        ->toBe(1_737);

    $this->travelBack();
});

it('resumes a matched processing transfer exactly once', function () {
    $this->travelTo(new DateTimeImmutable('2026-07-27T21:15:00+08:00'));
    enableNetbankTreasuryForTests();
    $connections = config('x-change.treasury.connections');
    $connections['netbank-secondary'] = [
        'provider' => 'netbank',
        'mode' => 'required',
        'currency' => 'PHP',
        'decimal_places' => 2,
        'inventory_reference' => 'inventory:netbank:secondary',
        'settlement_resource_reference' => 'resource:netbank:secondary',
        'settlement_resource_type' => 'cash_at_bank',
        'custody_mode' => 'provider_projection',
        'required_capabilities' => [
            'readiness_probe',
            'balance_read',
            'funding_evidence_read',
            'funding_instruction_issue',
        ],
    ];
    config()->set('x-change.treasury.connections', $connections);
    app()->forgetInstance(TreasuryProviderConnectionCatalog::class);
    $requester = actingAsTestUser(0);
    $request = app(CreateFundingRequest::class)->handle(
        new CreateFundingRequestData(
            accountReference: 'wallet:'.$requester->wallet->uuid,
            requesterType: $requester::class,
            requesterId: (string) $requester->getKey(),
            fundingType: FundingRequestType::BankTransfer,
            requestedValueMinor: 10_415,
            currency: 'PHP',
            description: 'Interrupted verified provider funding.',
            idempotencyKey: 'resumable-provider-funding-10415',
            transferWindow: FundingTransferWindow::Recent,
        ),
    );
    $observation = app(RecordProviderFundingObservation::class)->handle(
        new ProviderFundingObservationData(
            provider: 'netbank',
            providerTransactionId: 'NETBANK-INBOUND-10415-RESUME',
            grossAmountMinor: 10_415,
            feeAmountMinor: 0,
            netAmountMinor: 10_415,
            currency: 'PHP',
            providerStatus: 'settled',
            verificationSource: 'netbank-vca-transaction-history',
            payloadHash: hash('sha256', 'resumable-provider-funding-10415'),
            occurredAt: new DateTimeImmutable('2026-07-27T21:12:00+08:00'),
            settledAt: new DateTimeImmutable('2026-07-27T21:12:00+08:00'),
            metadata: [
                'destination_verified' => true,
                'connection_reference' => 'netbank-primary',
            ],
        ),
    );
    FundingRequestTransferMatch::query()->create([
        'funding_request_id' => $request->getKey(),
        'provider_funding_observation_id' => $observation->getKey(),
        'provider_code' => 'netbank',
        'connection_reference' => 'netbank-primary',
        'amount_minor' => 10_415,
        'currency' => 'PHP',
        'status' => 'matched',
        'matched_at' => now(),
    ]);
    $request->forceFill([
        'status' => FundingRequestStatus::PayCodeIssued,
        'approved_value_minor' => 10_415,
    ])->saveQuietly();
    $request->voucher->forceFill(['state' => VoucherState::ACTIVE])->saveQuietly();

    $credited = app(CheckFundingRequestTransfer::class)->handle($request->refresh());
    $replay = app(CheckFundingRequestTransfer::class)->handle($request->refresh());

    expect($credited->status)->toBe('credited')
        ->and($credited->credited)->toBeTrue()
        ->and($replay->status)->toBe('already_credited')
        ->and($request->refresh()->status)->toBe(FundingRequestStatus::Completed)
        ->and(VoucherCollection::query()->sole()->provider_transaction_id)
        ->toBe('NETBANK-INBOUND-10415-RESUME')
        ->and((int) treasuryClientFundsLedger($requester)->balance)
        ->toBe(10_415);

    $this->travelBack();
});

it('queues active Bank Transfer requests for scheduled recovery', function () {
    $this->travelTo(new DateTimeImmutable('2026-07-27T21:15:00+08:00'));
    enableNetbankTreasuryForTests();
    Queue::fake();
    $requester = actingAsTestUser(0);
    config()->set(
        'x-change.funding.requests.bank_transfer.reserved_amounts.enabled',
        true,
    );

    $request = app(CreateFundingRequest::class)->handle(
        new CreateFundingRequestData(
            accountReference: 'wallet:'.$requester->wallet->uuid,
            requesterType: $requester::class,
            requesterId: (string) $requester->getKey(),
            fundingType: FundingRequestType::BankTransfer,
            requestedValueMinor: 10_000,
            currency: 'PHP',
            description: 'Scheduled Bank Transfer recovery.',
            idempotencyKey: 'scheduled-bank-transfer-recovery-10000',
            transferWindow: FundingTransferWindow::Recent,
        ),
    );

    $this->artisan('xchange:funding:reconcile-bank-transfers --limit=10')
        ->assertSuccessful();

    Queue::assertPushed(
        ReconcileBankTransferFundingRequestJob::class,
        fn (ReconcileBankTransferFundingRequestJob $job): bool => $job->fundingRequestId === (int) $request->getKey(),
    );

    $this->travelBack();
});

it('does not run a concurrent Bank Transfer provider check', function () {
    enableNetbankTreasuryForTests();
    $requester = actingAsTestUser(0);
    $request = app(CreateFundingRequest::class)->handle(
        new CreateFundingRequestData(
            accountReference: 'wallet:'.$requester->wallet->uuid,
            requesterType: $requester::class,
            requesterId: (string) $requester->getKey(),
            fundingType: FundingRequestType::BankTransfer,
            requestedValueMinor: 10_000,
            currency: 'PHP',
            description: 'Concurrent Bank Transfer provider check.',
            idempotencyKey: 'concurrent-bank-transfer-check-10000',
            transferWindow: FundingTransferWindow::Recent,
        ),
    );
    $lock = Cache::lock(
        'x-change:funding-request:provider-check:'.$request->getKey(),
        120,
    );
    expect($lock->get())->toBeTrue();

    try {
        $result = app(CheckFundingRequestTransfer::class)->handle($request);

        expect($result->status)->toBe('checking_in_progress')
            ->and($result->credited)->toBeFalse();
    } finally {
        $lock->release();
    }
});

it('matches UTC provider observations while the application uses Manila time', function () {
    $originalTimezone = date_default_timezone_get();
    date_default_timezone_set('Asia/Manila');
    config()->set('app.timezone', 'Asia/Manila');

    try {
        $this->travelTo(new DateTimeImmutable('2026-07-27T11:45:00+08:00'));
        enableNetbankTreasuryForTests();
        $requester = actingAsTestUser(0);
        config()->set(
            'x-change.funding.requests.bank_transfer.provider_history_enabled',
            false,
        );
        config()->set(
            'x-change.funding.standing_addresses.creditable_provider_statuses',
            ['settled'],
        );
        $request = app(CreateFundingRequest::class)->handle(
            new CreateFundingRequestData(
                accountReference: 'wallet:'.$requester->wallet->uuid,
                requesterType: $requester::class,
                requesterId: (string) $requester->getKey(),
                fundingType: FundingRequestType::BankTransfer,
                requestedValueMinor: 13_799,
                currency: 'PHP',
                description: 'Manila-time provider history lookup.',
                idempotencyKey: 'provider-history-manila-time-13799',
                transferWindow: FundingTransferWindow::Recent,
            ),
        );
        app(RecordProviderFundingObservation::class)->handle(
            new ProviderFundingObservationData(
                provider: 'netbank',
                providerTransactionId: 'NETBANK-MANILA-TIME-13799',
                grossAmountMinor: 13_799,
                feeAmountMinor: 0,
                netAmountMinor: 13_799,
                currency: 'PHP',
                providerStatus: 'settled',
                verificationSource: 'netbank-corporate-transaction-history',
                payloadHash: hash('sha256', 'NETBANK-MANILA-TIME-13799'),
                occurredAt: new DateTimeImmutable('2026-07-27T11:37:50+08:00'),
                settledAt: new DateTimeImmutable('2026-07-27T11:38:00+08:00'),
                metadata: [
                    'destination_verified' => true,
                    'connection_reference' => 'netbank-primary',
                ],
            ),
        );

        $result = app(CheckFundingRequestTransfer::class)->handle($request);

        expect($result->status)->toBe('credited')
            ->and((int) treasuryClientFundsLedger($requester)->balance)
            ->toBe(13_799);
    } finally {
        $this->travelBack();
        date_default_timezone_set($originalTimezone);
    }
});

it('credits one recent exact amount and time match without trusting the sender reference', function () {
    $this->travelTo(new DateTimeImmutable('2026-07-27T21:15:00+08:00'));
    Event::fake([
        FundingProjectionChanged::class,
        FundingRequestChanged::class,
    ]);
    enableNetbankTreasuryForTests();
    $requester = actingAsTestUser(0);
    config()->set(
        'x-change.funding.standing_addresses.creditable_provider_statuses',
        ['settled'],
    );
    $request = app(CreateFundingRequest::class)->handle(
        new CreateFundingRequestData(
            accountReference: 'wallet:'.$requester->wallet->uuid,
            requesterType: $requester::class,
            requesterId: (string) $requester->getKey(),
            fundingType: FundingRequestType::BankTransfer,
            requestedValueMinor: 25_000,
            currency: 'PHP',
            description: 'InstaPay transfer to the configured NetBank account.',
            idempotencyKey: 'provider-funding-request-250-1001',
            externalReference: 'SENDER-VISIBLE-REFERENCE',
            transferWindow: FundingTransferWindow::Recent,
        ),
    );

    expect($request->voucher->state)->toBe(VoucherState::LOCKED);

    $pending = app(CheckFundingRequestTransfer::class)->handle($request);

    expect($pending->status)->toBe('awaiting_provider_evidence')
        ->and($pending->credited)->toBeFalse()
        ->and($request->refresh()->status)->toBe(FundingRequestStatus::Submitted)
        ->and(VoucherCollection::query()->count())->toBe(0);

    app(RecordProviderFundingObservation::class)->handle(
        new ProviderFundingObservationData(
            provider: 'netbank',
            providerTransactionId: 'NETBANK-INBOUND-250-1001',
            grossAmountMinor: 25_000,
            feeAmountMinor: 0,
            netAmountMinor: 25_000,
            currency: 'PHP',
            providerStatus: 'settled',
            verificationSource: 'netbank-corporate-transaction-history',
            payloadHash: hash('sha256', 'provider-funding-request-250-1001'),
            providerOperationId: 'NETBANK-OPERATION-250-1001',
            occurredAt: new DateTimeImmutable('2026-07-27T21:10:00+08:00'),
            settledAt: new DateTimeImmutable('2026-07-27T21:10:00+08:00'),
            metadata: [
                'destination_verified' => true,
                'connection_reference' => 'netbank-primary',
                'normalization_version' => 'netbank-corporate-history-v1',
            ],
        ),
    );

    $credited = app(CheckFundingRequestTransfer::class)
        ->handle($request->refresh());
    $replay = app(CheckFundingRequestTransfer::class)
        ->handle($request->refresh());

    expect($credited->status)->toBe('credited')
        ->and($credited->credited)->toBeTrue()
        ->and($replay->status)->toBe('already_credited')
        ->and($replay->credited)->toBeFalse()
        ->and($request->refresh()->status)->toBe(FundingRequestStatus::Completed)
        ->and(VoucherCollection::query()->count())->toBe(1)
        ->and(VoucherCollection::query()->sole()->execution_driver)
        ->toBe('x_change_provider_funding')
        ->and(VoucherCollection::query()->sole()->provider_transaction_id)
        ->toBe('NETBANK-INBOUND-250-1001')
        ->and(FundingRequestTransferMatch::query()->sole()->status)
        ->toBe('credited')
        ->and((int) treasuryClientFundsLedger($requester)->balance)
        ->toBe(25_000);

    $this->travelBack();
});

it('reserves an older exact transfer and credits it only after checker approval', function () {
    $this->travelTo(new DateTimeImmutable('2026-07-27T21:30:00+08:00'));
    enableNetbankTreasuryForTests();
    $requester = actingAsTestUser(0);
    $checker = User::query()->create([
        'name' => 'Provider Transfer Checker',
        'email' => 'provider-transfer-checker@example.test',
        'password' => 'password',
    ]);
    config()->set('x-change.funding.requests.checker_ids', [
        (string) $checker->getKey(),
    ]);
    config()->set(
        'x-change.funding.standing_addresses.creditable_provider_statuses',
        ['settled'],
    );
    config()->set(
        'x-change.funding.requests.bank_transfer.automatic_credit_window_minutes',
        10,
    );
    $request = app(CreateFundingRequest::class)->handle(
        new CreateFundingRequestData(
            accountReference: 'wallet:'.$requester->wallet->uuid,
            requesterType: $requester::class,
            requesterId: (string) $requester->getKey(),
            fundingType: FundingRequestType::BankTransfer,
            requestedValueMinor: 30_000,
            currency: 'PHP',
            description: 'Older InstaPay transfer to the configured NetBank account.',
            idempotencyKey: 'provider-funding-request-300-older',
            externalReference: 'AUDIT-ONLY-REFERENCE',
            transferWindow: FundingTransferWindow::LastHour,
        ),
    );
    app(RecordProviderFundingObservation::class)->handle(
        new ProviderFundingObservationData(
            provider: 'netbank',
            providerTransactionId: 'NETBANK-INBOUND-300-OLDER',
            grossAmountMinor: 30_000,
            feeAmountMinor: 0,
            netAmountMinor: 30_000,
            currency: 'PHP',
            providerStatus: 'settled',
            verificationSource: 'netbank-corporate-transaction-history',
            payloadHash: hash('sha256', 'provider-funding-request-300-older'),
            occurredAt: new DateTimeImmutable('2026-07-27T21:00:00+08:00'),
            settledAt: new DateTimeImmutable('2026-07-27T21:00:00+08:00'),
            metadata: [
                'destination_verified' => true,
                'connection_reference' => 'netbank-primary',
            ],
        ),
    );

    $result = app(CheckFundingRequestTransfer::class)->handle($request);
    $replay = app(CheckFundingRequestTransfer::class)
        ->handle($request->refresh());

    expect($result->status)->toBe('approval_required')
        ->and($result->credited)->toBeFalse()
        ->and($replay->status)->toBe('approval_required')
        ->and($request->refresh()->status)
        ->toBe(FundingRequestStatus::AwaitingApproval)
        ->and($request->voucher->refresh()->state)->toBe(VoucherState::LOCKED)
        ->and(FundingRequestTransferMatch::query()->sole()->status)
        ->toBe('awaiting_approval')
        ->and(VoucherCollection::query()->count())->toBe(0)
        ->and((int) $requester->wallet->fresh()->balance)->toBe(0);

    $approval = app(ApproveFundingRequestAndIssueCode::class)->approve(
        $request->refresh(),
        $checker::class,
        (string) $checker->getKey(),
    );

    expect($approval->newlyApproved)->toBeTrue()
        ->and($request->refresh()->status)
        ->toBe(FundingRequestStatus::PayCodeIssued)
        ->and($request->voucher->refresh()->state)->toBe(VoucherState::ACTIVE);

    $collection = app(PayApprovedFundingRequest::class)->handle(
        $request->voucher->refresh(),
    );
    $replayed = app(PayApprovedFundingRequest::class)->handle(
        $request->voucher->refresh(),
    );

    expect($collection->execution_driver)->toBe('x_change_provider_funding')
        ->and($collection->provider_transaction_id)
        ->toBe('NETBANK-INBOUND-300-OLDER')
        ->and($replayed->is($collection))->toBeTrue()
        ->and($request->refresh()->status)->toBe(FundingRequestStatus::Completed)
        ->and(FundingRequestTransferMatch::query()->sole()->status)
        ->toBe('credited')
        ->and(VoucherCollection::query()->count())->toBe(1)
        ->and((int) treasuryClientFundsLedger($requester)->balance)
        ->toBe(30_000);

    $this->travelBack();
});

it('uses the configured automatic credit freshness limit', function () {
    $this->travelTo(new DateTimeImmutable('2026-07-27T21:30:00+08:00'));
    enableNetbankTreasuryForTests();
    $requester = actingAsTestUser(0);
    config()->set(
        'x-change.funding.standing_addresses.creditable_provider_statuses',
        ['settled'],
    );
    config()->set(
        'x-change.funding.requests.bank_transfer.automatic_credit_window_minutes',
        15,
    );
    $request = app(CreateFundingRequest::class)->handle(
        new CreateFundingRequestData(
            accountReference: 'wallet:'.$requester->wallet->uuid,
            requesterType: $requester::class,
            requesterId: (string) $requester->getKey(),
            fundingType: FundingRequestType::BankTransfer,
            requestedValueMinor: 12_300,
            currency: 'PHP',
            description: 'Configured freshness window transfer.',
            idempotencyKey: 'provider-funding-request-configured-window',
            transferWindow: FundingTransferWindow::Recent,
        ),
    );
    app(RecordProviderFundingObservation::class)->handle(
        new ProviderFundingObservationData(
            provider: 'netbank',
            providerTransactionId: 'NETBANK-INBOUND-CONFIGURED-WINDOW',
            grossAmountMinor: 12_300,
            feeAmountMinor: 0,
            netAmountMinor: 12_300,
            currency: 'PHP',
            providerStatus: 'settled',
            verificationSource: 'netbank-corporate-transaction-history',
            payloadHash: hash('sha256', 'provider-funding-request-configured-window'),
            occurredAt: new DateTimeImmutable('2026-07-27T21:18:00+08:00'),
            settledAt: new DateTimeImmutable('2026-07-27T21:18:00+08:00'),
            metadata: [
                'destination_verified' => true,
                'connection_reference' => 'netbank-primary',
            ],
        ),
    );

    $result = app(CheckFundingRequestTransfer::class)->handle($request);

    expect($result->status)->toBe('credited')
        ->and((int) treasuryClientFundsLedger($requester)->balance)
        ->toBe(12_300);

    $this->travelBack();
});

it('recovers one exact late NetBank transfer through independent approval and credits it once', function () {
    $this->travelTo(new DateTimeImmutable('2026-12-25T14:23:48+08:00'));
    enableNetbankTreasuryForTests();
    config()->set('x-change.funding.requests.bank_transfer.reserved_amounts.enabled', true);
    $requester = actingAsTestUser(0);
    $maker = User::query()->create(['name' => 'Maker', 'email' => 'late-maker@example.test', 'password' => 'password']);
    $checker = User::query()->create(['name' => 'Checker', 'email' => 'late-checker@example.test', 'password' => 'password']);
    config()->set('x-change.funding.requests.maker_ids', [(string) $maker->getKey()]);
    config()->set('x-change.funding.requests.checker_ids', [(string) $maker->getKey(), (string) $checker->getKey()]);
    $request = app(CreateFundingRequest::class)->handle(new CreateFundingRequestData(
        accountReference: 'wallet:'.$requester->wallet->uuid,
        requesterType: $requester::class,
        requesterId: (string) $requester->getKey(),
        fundingType: FundingRequestType::BankTransfer,
        requestedValueMinor: 500_000,
        currency: 'PHP',
        description: 'Late bank transfer fixture.',
        idempotencyKey: 'late-netbank-transfer-fixture',
        transferWindow: FundingTransferWindow::Recent,
    ));
    $amount = $request->transferAmountReservation->expected_amount_minor;
    $bankTime = new DateTimeImmutable('2026-12-25T14:50:14+08:00');
    $this->travelTo(new DateTimeImmutable('2026-12-25T14:53:00+08:00'));
    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingObservation = new ProviderFundingObservationData(
        provider: 'netbank',
        providerTransactionId: '123456789',
        grossAmountMinor: $amount,
        feeAmountMinor: 0,
        netAmountMinor: $amount,
        currency: 'PHP',
        providerStatus: 'settled',
        verificationSource: 'netbank-corporate-account-transaction-history',
        payloadHash: hash('sha256', 'late-netbank-transfer-fixture'),
        occurredAt: $bankTime,
        settledAt: $bankTime,
        metadata: ['destination_verified' => true],
    );
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);

    $arguments = [
        'request' => $request->reference,
        'transaction' => '123456789',
        '--bank-time' => $bankTime->format(DATE_ATOM),
        '--operator' => (string) $maker->getKey(),
        '--reason' => 'Original receipt and account history reviewed.',
    ];
    $command = 'x-change:funding:recover-late-netbank-transfer';
    $this->artisan($command, [...$arguments, 'transaction' => '123456780', '--commit' => true])->assertFailed();
    $this->artisan($command, [...$arguments, '--operator' => (string) $requester->getKey(), '--commit' => true])->assertFailed();
    $this->artisan($command, $arguments)->expectsOutputToContain('preview_ready')->assertSuccessful();
    expect(ProviderFundingObservation::query()->count())->toBe(0);
    $this->artisan($command, [...$arguments, '--commit' => true])->expectsOutputToContain('approval_required')->assertSuccessful();
    $this->artisan($command, [...$arguments, '--commit' => true])->expectsOutputToContain('already_matched')->assertSuccessful();

    expect($request->refresh()->status)->toBe(FundingRequestStatus::AwaitingApproval)
        ->and($request->reviewed_by_id)->toBe((string) $maker->getKey())
        ->and($request->events()->where('event_type', 'late_provider_transfer_matched_for_approval')->count())->toBe(1)
        ->and(VoucherCollection::query()->count())->toBe(0);

    $approve = app(ApproveFundingRequestAndIssueCode::class);
    expect(fn () => $approve->approve($request, $maker::class, (string) $maker->getKey()))->toThrow(RuntimeException::class);
    $approve->approve($request, $checker::class, (string) $checker->getKey());

    $pay = app(PayApprovedFundingRequest::class);
    $first = $pay->handle($request->voucher->refresh());
    expect($pay->handle($request->voucher->refresh())->is($first))->toBeTrue()
        ->and(VoucherCollection::query()->where('provider_transaction_id', '123456789')->count())->toBe(1)
        ->and($request->refresh()->status)->toBe(FundingRequestStatus::Completed)
        ->and((int) treasuryClientFundsLedger($requester)->balance)->toBe($amount);
    $this->artisan($command, [...$arguments, '--commit' => true])->expectsOutputToContain('already_credited')->assertSuccessful();
});
