<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use LBHurtado\EmiCore\Data\Funding\ProviderFundingObservationData;
use LBHurtado\EmiCore\Exceptions\ProviderFundingNotObserved;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;
use LBHurtado\XChange\Actions\PartnerApi\CreateOwnerPartnerApiClient;
use LBHurtado\XChange\Actions\PartnerApi\CreatePartnerApiClient;
use LBHurtado\XChange\Actions\PayCode\EstimatePayCodeCost;
use LBHurtado\XChange\Actions\PayCode\GeneratePayCode;
use LBHurtado\XChange\Actions\Payment\VerifyPaymentAttempt;
use LBHurtado\XChange\Contracts\ProviderFundingPolicyContract;
use LBHurtado\XChange\Data\DebitData;
use LBHurtado\XChange\Data\FundingDecisionData;
use LBHurtado\XChange\Data\IssuerData;
use LBHurtado\XChange\Data\PayCode\GeneratePayCodeResultData;
use LBHurtado\XChange\Data\PayCodeLinksData;
use LBHurtado\XChange\Data\PricingEstimateData;
use LBHurtado\XChange\Enums\PaymentAttemptStatus;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Models\DisbursementReconciliation;
use LBHurtado\XChange\Models\PartnerApiClient;
use LBHurtado\XChange\Models\PartnerApiOperation;
use LBHurtado\XChange\Models\PaymentAttempt;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Models\VoucherClaim;
use LBHurtado\XChange\Models\VoucherCollection;
use LBHurtado\XChange\Models\VoucherEventDelivery;
use LBHurtado\XChange\Models\WebhookConnection;
use LBHurtado\XChange\Services\Commercial\ProvisionCommercialBaselines;
use LBHurtado\XChange\Services\Funding\FundingProviderAdapterRegistry;
use LBHurtado\XChange\Tests\Fakes\FakeFundingProviderAdapter;
use LBHurtado\XChange\Tests\Fakes\User;

function partnerApiIssuer(array $scopes, array $mandate = []): array
{
    $issuer = User::query()->create([
        'name' => 'Saras Issuer',
        'email' => 'saras-'.str()->uuid().'@example.test',
        'password' => Hash::make('password'),
    ]);
    fundTestUserWallet($issuer);

    $credential = app(CreatePartnerApiClient::class)->handle(
        name: 'Saras AI Sandbox',
        issuer: $issuer,
        scopes: $scopes,
        mandate: $mandate,
    );
    $client = Client::query()->findOrFail($credential->client_id);

    Passport::actingAsClient($client, $scopes);

    return [$issuer, $credential];
}

function partnerApiPayCodePayload(float $amount = 100.00): array
{
    $payload = validVoucherInstructions($amount, 'INSTAPAY', [
        'cash' => [
            'validation' => [
                'mobile' => '09171234567',
            ],
        ],
        'metadata' => [],
    ])->toArray();

    unset($payload['slice_plan']);
    $payload['external_reference'] = 'test-obligation-'.str()->lower((string) str()->ulid());

    return $payload;
}

it('accepts the minimal unbound payable payload used by the POS collection', function (): void {
    Http::preventStrayRequests();
    config()->set('x-change.commercial.legal_trace.legal_entity_reference', 'legal-entity:x-change:test');
    config()->set('x-change.commercial.legal_trace.profile_version', 'test-v1');
    config()->set('x-change.payment.attempts.enabled', true);
    config()->set('x-change.payment.attempts.provider', 'netbank');
    config()->set('x-change.funding.providers.netbank.enabled', true);
    app(ProvisionCommercialBaselines::class)->provision('commissioning-manifest:pos-test');
    $adapter = new FakeFundingProviderAdapter;
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);
    partnerApiIssuer(['pay-codes:estimate', 'pay-codes:issue', 'pay-codes:pay'], ['unbound_pay_codes' => true]);

    $payload = [
        'voucher_type' => 'payable',
        'external_reference' => 'pos-test-001',
        'target_amount' => 10,
        'count' => 1,
        'cash' => ['amount' => 0, 'currency' => 'PHP', 'settlement_rail' => 'INSTAPAY', 'validation' => ['country' => 'PH']],
        'inputs' => ['fields' => []],
        'feedback' => ['email' => null, 'mobile' => null, 'webhook' => null],
        'rider' => ['message' => 'POS payment', 'url' => null, 'splash' => null],
        'execution' => ['schema' => 'voucher.execution.v2'],
    ];

    $this->postJson('/api/partner/v1/pay-code-estimates', $payload)->assertOk();
    $issue = $this->postJson('/api/partner/v1/pay-codes', $payload, ['Idempotency-Key' => 'pos-test-issue'])->assertCreated();
    $this->postJson('/api/partner/v1/pay-codes/'.$issue->json('data.code').'/payment-attempts', ['provider' => 'netbank'], [
        'Idempotency-Key' => 'pos-test-qr',
    ])->assertCreated()->assertJsonStructure(['data' => ['attempt' => ['reference', 'qr_code' => ['base64_payload']]]]);
});

it('issues a payable QR and settles delayed provider evidence exactly once', function (): void {
    Http::preventStrayRequests();
    config()->set('x-change.commercial.legal_trace.legal_entity_reference', 'legal-entity:x-change:test');
    config()->set('x-change.commercial.legal_trace.profile_version', 'test-v1');
    config()->set('x-change.payment.attempts.enabled', true);
    config()->set('x-change.payment.attempts.provider', 'netbank');
    config()->set('x-change.funding.providers.netbank.enabled', true);
    app(ProvisionCommercialBaselines::class)->provision('commissioning-manifest:partner-qr-test');
    $adapter = new FakeFundingProviderAdapter;
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);
    [$issuer] = partnerApiIssuer(['pay-codes:estimate', 'pay-codes:issue', 'pay-codes:pay', 'pay-codes:read']);
    WebhookConnection::query()->create([
        'owner_type' => $issuer->getMorphClass(), 'owner_id' => (string) $issuer->getKey(),
        'key' => 'payment-demo', 'name' => 'Payment demo', 'base_url' => 'https://receiver.example.invalid',
        'status' => 'active', 'auth_type' => 'hmac_sha256', 'secret' => str_repeat('s', 32),
        'supported_events' => ['payment.collected'], 'supported_methods' => ['POST'], 'default_headers' => [], 'configuration_version' => 1,
    ]);
    $payload = partnerApiPayCodePayload(0.0);
    $payload['voucher_type'] = 'payable';
    $payload['target_amount'] = 100;
    $payload['execution'] = ['schema' => 'voucher.execution.v2', 'events' => ['subscriptions' => [[
        'event' => 'payment.collected', 'delivery' => ['method' => 'POST', 'connection' => 'payment-demo', 'path' => '/payment', 'payload' => [
            'external_reference' => '{{external_reference}}', 'amount_minor' => '{{amount_minor}}', 'currency' => '{{currency}}',
        ]],
    ]]]];
    $this->postJson('/api/partner/v1/pay-code-estimates', $payload)->assertOk();
    $issueHeaders = ['Idempotency-Key' => 'journey-issuance'];
    $issue = $this->postJson('/api/partner/v1/pay-codes', $payload, $issueHeaders)->assertCreated();
    $code = $issue->json('data.code');
    $this->postJson('/api/partner/v1/pay-codes', $payload, $issueHeaders)->assertOk()->assertJsonPath('data.code', $code);
    $qrHeaders = ['Idempotency-Key' => 'journey-qr'];
    $qr = $this->postJson("/api/partner/v1/pay-codes/{$code}/payment-attempts", [], $qrHeaders)->assertCreated();
    $qr->assertJsonStructure(['data' => ['attempt' => ['reference', 'qr_code' => ['base64_payload']]]]);
    $this->postJson("/api/partner/v1/pay-codes/{$code}/payment-attempts", [], $qrHeaders)->assertOk()->assertJsonPath('meta.idempotency.replayed', true);
    $attempt = PaymentAttempt::query()->sole();
    $attemptUrl = "/api/partner/v1/pay-codes/{$code}/payment-attempts/{$attempt->reference}";
    $verify = app(VerifyPaymentAttempt::class);
    $adapter->fundingVerificationResolver = fn () => throw new ProviderFundingNotObserved;
    $verify->handle($attempt, PaymentVerificationTrigger::Schedule);
    expect($attempt->fresh()->status)->toBe(PaymentAttemptStatus::AwaitingPayment)
        ->and(VoucherCollection::query()->count())->toBe(0);
    $this->getJson($attemptUrl)->assertOk()->assertJsonPath('data.state', 'awaiting_payment');
    $this->getJson("/api/partner/v1/pay-codes/OTHER/payment-attempts/{$attempt->reference}")->assertNotFound();
    $this->getJson("/api/partner/v1/pay-codes/{$code}")->assertOk()
        ->assertJsonPath('data.consumer_status', 'processing')
        ->assertJsonPath('data.collection.is_fully_collected', false);
    $adapter->fundingVerificationResolver = null;
    $adapter->fundingObservation = new ProviderFundingObservationData(
        provider: $attempt->provider_code, providerTransactionId: 'partner-journey-payment',
        grossAmountMinor: $attempt->expected_amount_minor, feeAmountMinor: 0, netAmountMinor: $attempt->expected_amount_minor,
        currency: $attempt->currency, providerStatus: 'settled', verificationSource: 'fake-authoritative-vca-history',
        payloadHash: hash('sha256', 'partner-journey-payment'),
        fundingAddress: 'sha256:'.hash('sha256', (string) $attempt->funding_address_ciphertext),
        occurredAt: now()->toDateTimeImmutable(), settledAt: now()->toDateTimeImmutable(),
        metadata: ['destination_verified' => true],
    );
    $verify->handle($attempt->fresh(), PaymentVerificationTrigger::Schedule);
    $verify->handle($attempt->fresh(), PaymentVerificationTrigger::Schedule);
    expect($attempt->fresh()->status)->toBe(PaymentAttemptStatus::Settled)
        ->and(VoucherCollection::query()->count())->toBe(1)
        ->and($adapter->instructionCalls)->toBe(1);
    $this->getJson($attemptUrl)->assertOk()->assertJsonPath('data.state', 'settled');
    $delivery = VoucherEventDelivery::query()->sole();
    expect(json_decode($delivery->body, true))->toMatchArray(['external_reference' => $payload['external_reference'], 'amount_minor' => '10000', 'currency' => 'PHP']);
    Http::fake(['receiver.example.invalid/*' => Http::response('', 200)]);
    expect(app(LBHurtado\XChange\Services\Execution\VoucherEventDelivery::class)->deliver($delivery->id))->toBeTrue();
    Http::assertSent(fn ($request) => $request->header('X-XChange-Signature')[0] === 'sha256='.hash_hmac('sha256', $request->header('X-XChange-Timestamp')[0].'.'.$request->body(), str_repeat('s', 32)));
    $this->getJson("/api/partner/v1/pay-codes/{$code}")->assertOk()
        ->assertJsonPath('data.consumer_status', 'paid')
        ->assertJsonPath('data.collection.is_fully_collected', true)
        ->assertJsonPath('data.receipt.amount_paid_minor', 10000);
});

it('preserves executable event and subscription validation for estimates and issuance', function (string $path): void {
    partnerApiIssuer(['pay-codes:estimate', 'pay-codes:issue']);
    $payload = partnerApiPayCodePayload();
    $payload['execution'] = ['schema' => 'voucher.execution.v2', 'events' => [
        'claim.confirmed' => ['requires' => ['otp']],
        'subscriptions' => [[
            'event' => 'payment.collected',
            'delivery' => ['method' => 'DELETE', 'connection' => 'payment-demo'],
        ]],
    ]];

    $this->postJson($path, $payload, ['Idempotency-Key' => 'invalid-event-rules'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['execution.events.claim.confirmed.actor', 'execution.events.subscriptions.0.delivery.method']);

    $payload['execution']['events'] = ['subscriptions' => [[
        'event' => 'payment.collected',
        'delivery' => ['method' => 'POST', 'connection' => 'payment-demo'],
    ]]];
    unset($payload['execution']['schema']);
    $this->postJson($path, $payload, ['Idempotency-Key' => 'invalid-subscription-schema'])
        ->assertUnprocessable()->assertJsonValidationErrors('execution.events.subscriptions');
})->with(['/api/partner/v1/pay-code-estimates', '/api/partner/v1/pay-codes']);

it('rejects invalid monetary values without an internal error', function (string $path): void {
    partnerApiIssuer(['pay-codes:estimate', 'pay-codes:issue']);
    $payload = partnerApiPayCodePayload();
    data_set($payload, 'cash.amount', 1.001);
    $this->postJson($path, $payload, ['Idempotency-Key' => 'invalid-amount'])->assertUnprocessable();
    data_set($payload, 'cash.amount', 1);
    data_set($payload, 'cash.currency', 'INVALID');
    $this->postJson($path, $payload, ['Idempotency-Key' => 'invalid-currency'])->assertUnprocessable();
    data_set($payload, 'cash.currency', 'PHP');
    data_set($payload, 'cash.amount', 0);
    $payload['voucher_type'] = 'payable';
    $payload['target_amount'] = '999999999999999999999999999';
    $this->postJson($path, $payload, ['Idempotency-Key' => 'invalid-target'])->assertUnprocessable();
    unset($payload['voucher_type'], $payload['target_amount']);
    data_set($payload, 'cash.amount', 1);
    $payload['count'] = PHP_INT_MAX;
    $this->postJson($path, $payload, ['Idempotency-Key' => 'invalid-total'])->assertUnprocessable();
})->with(['/api/partner/v1/pay-code-estimates', '/api/partner/v1/pay-codes']);

function partnerApiIssueResult(int|string $issuerId, string $externalReference): GeneratePayCodeResultData
{
    $issuer = User::query()->findOrFail($issuerId);
    $voucher = new Voucher([
        'code' => 'SARS-1234',
        'metadata' => [
            'instructions' => [
                'cash' => ['amount' => 100.0, 'currency' => 'PHP'],
                'metadata' => [
                    'custom' => ['external_reference' => $externalReference],
                ],
            ],
        ],
        'state' => 'active',
    ]);
    $voucher->owner()->associate($issuer);
    $voucher->save();

    return new GeneratePayCodeResultData(
        voucher_id: $voucher->getKey(),
        code: (string) $voucher->code,
        amount: 100.0,
        currency: 'PHP',
        issuer: new IssuerData(id: $issuerId),
        cost: new PricingEstimateData(
            currency: 'PHP',
            base_fee: 1.0,
            total: 1.0,
        ),
        wallet: ['balance_before' => 1000.0, 'balance_after' => 899.0],
        debit: new DebitData(id: 501, amount: 101.0),
        links: new PayCodeLinksData(
            redeem: 'https://example.test/x/claim/SARS-1234',
            redeem_path: '/x/claim/SARS-1234',
            pay: 'https://example.test/x/pay/SARS-1234',
            pay_path: '/x/pay/SARS-1234',
        ),
    );
}

it('enforces the per-issuance mandate on collection targets without replacing principal accounting', function (string $type, float $principal): void {
    partnerApiIssuer(['pay-codes:estimate', 'pay-codes:issue'], ['maximum_amount_minor' => 5000]);
    $action = Mockery::mock(EstimatePayCodeCost::class);
    $action->shouldNotReceive('handle');
    $this->app->instance(EstimatePayCodeCost::class, $action);

    $payload = partnerApiPayCodePayload($principal);
    $payload['voucher_type'] = $type;
    $payload['target_amount'] = 50.01;

    $this->postJson('/api/partner/v1/pay-code-estimates', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('target_amount');

    $issue = Mockery::mock(GeneratePayCode::class);
    $issue->shouldNotReceive('handle');
    $this->app->instance(GeneratePayCode::class, $issue);
    $this->postJson('/api/partner/v1/pay-codes', $payload, ['Idempotency-Key' => 'limit-test'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('target_amount');
})->with([
    'payable' => ['payable', 0.0],
    'settlement' => ['settlement', 25.0],
]);

it('rejects collection targets with fractional centavos before mandate evaluation', function (): void {
    partnerApiIssuer(['pay-codes:estimate']);
    $payload = partnerApiPayCodePayload(0.0);
    $payload['voucher_type'] = 'payable';
    $payload['target_amount'] = 50.001;

    $this->postJson('/api/partner/v1/pay-code-estimates', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('target_amount');
});

it('accepts a zero principal for the v2 collect-for-settlement estimate and rejects contradictory amounts', function (): void {
    partnerApiIssuer(['pay-codes:estimate']);
    $action = Mockery::mock(EstimatePayCodeCost::class);
    $action->shouldReceive('handle')->once()->with(Mockery::on(fn (array $payload): bool => (float) data_get($payload, 'cash.amount') === 0.0
        && data_get($payload, 'execution.metadata.settlement_workflow') === 'collect_for_settlement'
    ))->andReturn(new PricingEstimateData(currency: 'PHP', total: 5.0));
    $this->app->instance(EstimatePayCodeCost::class, $action);
    $payload = partnerApiPayCodePayload(0.0);
    $payload['voucher_type'] = 'settlement';
    $payload['target_amount'] = 100;
    $payload['execution'] = [
        'schema' => 'voucher.execution.v2',
        'driver' => 'default',
        'metadata' => ['settlement_workflow' => 'collect_for_settlement'],
    ];

    $this->postJson('/api/partner/v1/pay-code-estimates', $payload)->assertOk();
    data_set($payload, 'cash.amount', 1);
    $this->postJson('/api/partner/v1/pay-code-estimates', $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('cash.amount');
});

it('issues and replays an account-bound zero principal settlement instruction', function (): void {
    [$issuer] = partnerApiIssuer(['pay-codes:issue']);
    $payload = partnerApiPayCodePayload(0.0);
    $payload['voucher_type'] = 'settlement';
    $payload['target_amount'] = 100;
    $payload['execution'] = [
        'schema' => 'voucher.execution.v2',
        'driver' => 'default',
        'metadata' => ['settlement_workflow' => 'collect_for_settlement'],
    ];
    $result = partnerApiIssueResult($issuer->getKey(), $payload['external_reference']);
    $action = Mockery::mock(GeneratePayCode::class);
    $action->shouldReceive('handle')->once()->with(Mockery::on(fn (array $instructions): bool => (float) data_get($instructions, 'cash.amount') === 0.0
        && data_get($instructions, 'metadata.issuer_id') === (string) $issuer->getKey()
        && data_get($instructions, 'execution.metadata.settlement_workflow') === 'collect_for_settlement'
    ))->andReturn($result);
    $this->app->instance(GeneratePayCode::class, $action);

    $headers = ['Idempotency-Key' => 'settlement-zero-principal'];
    $this->postJson('/api/partner/v1/pay-codes', $payload, $headers)->assertCreated();
    $this->postJson('/api/partner/v1/pay-codes', $payload, $headers)
        ->assertOk()->assertJsonPath('meta.idempotency.replayed', true);
    expect(PartnerApiOperation::query()->sole()->principal_minor)->toBe(0);
});

it('persists a zero principal settlement through the real account-backed issuance action', function (): void {
    Http::preventStrayRequests();
    config()->set('x-change.commercial.legal_trace.legal_entity_reference', 'legal-entity:x-change:test');
    config()->set('x-change.commercial.legal_trace.profile_version', 'test-v1');
    app(ProvisionCommercialBaselines::class)->provision('commissioning-manifest:partner-settlement-test');
    partnerApiIssuer(['pay-codes:issue', 'pay-codes:read']);
    $payload = partnerApiPayCodePayload(0.0);
    $payload['voucher_type'] = 'settlement';
    $payload['target_amount'] = 100;
    $payload['execution'] = [
        'schema' => 'voucher.execution.v2',
        'driver' => 'default',
        'metadata' => ['settlement_workflow' => 'collect_for_settlement'],
    ];

    $response = $this->postJson('/api/partner/v1/pay-codes', $payload, ['Idempotency-Key' => 'real-zero-settlement'])
        ->assertCreated();
    $voucher = Voucher::query()->where('code', $response->json('data.code'))->sole();
    expect((float) data_get($voucher->metadata, 'instructions.cash.amount'))->toBe(0.0)
        ->and((float) data_get($voucher->metadata, 'instructions.target_amount'))->toBe(100.0)
        ->and(data_get($voucher->metadata, 'instructions.execution.metadata.settlement_workflow'))->toBe('collect_for_settlement');
});

it('estimates through the production pricing action with token-bound issuer identity', function () {
    [$issuer] = partnerApiIssuer(['pay-codes:estimate']);

    $estimate = new PricingEstimateData(
        currency: 'PHP',
        base_fee: 15.0,
        total: 15.5,
        pay_code_value: 100.0,
        account_debit: 115.5,
    );
    $action = Mockery::mock(EstimatePayCodeCost::class);
    $action->shouldReceive('handle')->once()->with(Mockery::on(function (array $payload) use ($issuer): bool {
        expect(data_get($payload, 'metadata.issuer_id'))->toBe((string) $issuer->getKey());

        return true;
    }))->andReturn($estimate);
    $this->app->instance(EstimatePayCodeCost::class, $action);

    $this->postJson('/api/partner/v1/pay-code-estimates', partnerApiPayCodePayload())
        ->assertSuccessful()
        ->assertJsonPath('data.currency', 'PHP')
        ->assertJsonPath('data.account_debit', 115.5);
});

it('issues idempotently and never accepts caller-controlled issuer identity', function () {
    [$issuer] = partnerApiIssuer(['pay-codes:issue']);
    $payload = partnerApiPayCodePayload();
    $result = partnerApiIssueResult($issuer->getKey(), (string) $payload['external_reference']);
    $action = Mockery::mock(GeneratePayCode::class);
    $action->shouldReceive('handle')->once()->with(Mockery::on(function (array $payload) use ($issuer): bool {
        expect(data_get($payload, 'metadata.issuer_id'))->toBe((string) $issuer->getKey())
            ->and(data_get($payload, '_meta.idempotency_key'))->toBe('saras-issue-001')
            ->and(data_get($payload, '_meta.correlation_id'))->toBe('saras-run-001');

        return true;
    }))->andReturn($result);
    $this->app->instance(GeneratePayCode::class, $action);

    $headers = ['Idempotency-Key' => 'saras-issue-001', 'X-Correlation-ID' => 'saras-run-001'];

    $this->postJson('/api/partner/v1/pay-codes', $payload, $headers)
        ->assertCreated()
        ->assertHeader('X-Correlation-ID', 'saras-run-001')
        ->assertJsonPath('data.code', 'SARS-1234')
        ->assertJsonPath('data.links.pay', 'https://example.test/x/pay/SARS-1234')
        ->assertJsonPath('data.links.pay_path', '/x/pay/SARS-1234')
        ->assertJsonPath('data.external_reference', $payload['external_reference'])
        ->assertJsonPath('data.consumer_status', null)
        ->assertJsonPath('meta.correlation_id', 'saras-run-001')
        ->assertJsonPath('meta.idempotency.replayed', false);

    $this->postJson('/api/partner/v1/pay-codes', $payload, $headers)
        ->assertSuccessful()
        ->assertHeader('X-Correlation-ID', 'saras-run-001')
        ->assertJsonPath('data.code', 'SARS-1234')
        ->assertJsonPath('meta.idempotency.replayed', true);

    expect(PartnerApiOperation::query()->count())->toBe(1)
        ->and(PartnerApiOperation::query()->sole()->principal_minor)->toBe(10000);

    $impersonation = partnerApiPayCodePayload();
    data_set($impersonation, 'metadata.issuer_id', '999999');
    $this->postJson('/api/partner/v1/pay-codes', $impersonation, ['Idempotency-Key' => 'saras-issue-002'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('metadata.issuer_id');
});

it('reports a disburse-then-collect voucher as pending until its principal is disbursed', function (): void {
    [$issuer] = partnerApiIssuer(['pay-codes:issue', 'pay-codes:read']);
    $payload = partnerApiPayCodePayload(50);
    $payload['voucher_type'] = 'settlement';
    $payload['target_amount'] = 60;
    $payload['rules'] = ['settlement_mode' => 'disburse_then_repay', 'min_payment' => 30, 'max_payment' => 30];
    $payload['execution'] = ['schema' => 'voucher.execution.v2', 'driver' => 'default'];
    $result = partnerApiIssueResult($issuer->getKey(), (string) $payload['external_reference']);
    $voucher = Voucher::query()->findOrFail($result->voucher_id);
    $voucher->voucher_type = 'settlement';
    $voucher->target_amount = 60;
    $metadata = $voucher->metadata;
    data_set($metadata, 'instructions.voucher_type', 'settlement');
    data_set($metadata, 'instructions.target_amount', 60);
    data_set($metadata, 'instructions.rules', $payload['rules']);
    $voucher->metadata = $metadata;
    $voucher->save();
    $action = Mockery::mock(GeneratePayCode::class);
    $action->shouldReceive('handle')->once()->andReturn($result);
    $this->app->instance(GeneratePayCode::class, $action);

    $this->postJson('/api/partner/v1/pay-codes', $payload, ['Idempotency-Key' => 'settlement-stage'])
        ->assertCreated()->assertJsonPath('data.consumer_status', 'pending');
    $this->getJson('/api/partner/v1/pay-codes/'.$voucher->code)
        ->assertOk()->assertJsonPath('data.consumer_status', 'pending')
        ->assertJsonPath('data.collection_state.next_action', 'claim');

    VoucherClaim::query()->create([
        'voucher_id' => $voucher->id, 'claim_number' => 1, 'claim_type' => 'withdraw',
        'status' => 'pending', 'requested_amount_minor' => 5000, 'currency' => 'PHP',
        'idempotency_key' => 'settlement-stage-claim',
    ]);
    $this->getJson('/api/partner/v1/pay-codes/'.$voucher->code)
        ->assertOk()->assertJsonPath('data.consumer_status', 'pending')
        ->assertJsonPath('data.collection_state.next_action', 'none');

    $voucher->forceFill(['redeemed_at' => now()])->save();
    $payout = DisbursementReconciliation::query()->create([
        'voucher_id' => $voucher->id, 'voucher_code' => $voucher->code, 'claim_type' => 'withdraw',
        'provider' => 'netbank', 'provider_reference' => 'settlement-principal',
        'status' => 'pending', 'internal_status' => 'recorded', 'amount' => 50, 'currency' => 'PHP',
        'provider_transaction_id' => 'bank-123',
        'meta' => ['provider_response' => ['received' => true, 'status' => 'pending']],
    ]);
    $this->getJson('/api/partner/v1/pay-codes/'.$voucher->code)
        ->assertOk()->assertJsonPath('data.consumer_status', 'payable')
        ->assertJsonPath('data.collection_state.next_action', 'pay');

    $payout->update(['status' => 'failed']);
    $this->getJson('/api/partner/v1/pay-codes/'.$voucher->code)
        ->assertOk()->assertJsonPath('data.consumer_status', 'pending')
        ->assertJsonPath('data.collection_state.next_action', 'none');

    $voucher->update(['expires_at' => now()->subMinute()]);
    $this->getJson('/api/partner/v1/pay-codes/'.$voucher->code)
        ->assertOk()->assertJsonPath('data.consumer_status', 'expired')
        ->assertJsonPath('data.collection_state.next_action', 'none');
});

it('enforces the append-only daily principal ceiling before issuance', function () {
    [$issuer, $credential] = partnerApiIssuer(['pay-codes:issue'], [
        'maximum_amount_minor' => 5000,
        'daily_principal_limit_minor' => 5000,
    ]);
    $client = PartnerApiClient::query()
        ->where('reference', $credential->reference)
        ->sole();
    PartnerApiOperation::query()->create([
        'partner_api_client_id' => $client->getKey(),
        'operation' => 'pay_code_issued',
        'idempotency_key' => 'earlier-issuance',
        'subject_reference' => 'EARLIER',
        'principal_minor' => 4000,
        'currency' => 'PHP',
        'occurred_at' => now(),
    ]);
    $action = Mockery::mock(GeneratePayCode::class);
    $action->shouldNotReceive('handle');
    $this->app->instance(GeneratePayCode::class, $action);

    $this->postJson('/api/partner/v1/pay-codes', partnerApiPayCodePayload(10.01), [
        'Idempotency-Key' => 'daily-limit-issuance',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('cash.amount');

    expect(PartnerApiOperation::query()->count())->toBe(1);
});

it('enforces mandate amount rail and recipient binding before invoking issuance', function () {
    partnerApiIssuer(['pay-codes:issue'], [
        'maximum_amount_minor' => 5000,
        'settlement_rails' => ['INSTAPAY'],
        'unbound_pay_codes' => false,
    ]);
    $action = Mockery::mock(GeneratePayCode::class);
    $action->shouldNotReceive('handle');
    $this->app->instance(GeneratePayCode::class, $action);

    $tooLarge = partnerApiPayCodePayload(50.01);
    $this->postJson('/api/partner/v1/pay-codes', $tooLarge, ['Idempotency-Key' => 'saras-limit-001'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('cash.amount');

    $wrongRail = partnerApiPayCodePayload(50.00);
    data_set($wrongRail, 'cash.settlement_rail', 'PESONET');
    $this->postJson('/api/partner/v1/pay-codes', $wrongRail, ['Idempotency-Key' => 'saras-limit-002'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('cash.settlement_rail');

    $unbound = partnerApiPayCodePayload(50.00);
    data_set($unbound, 'cash.validation.mobile', null);
    $this->postJson('/api/partner/v1/pay-codes', $unbound, ['Idempotency-Key' => 'saras-limit-003'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('cash.validation');

    $batch = partnerApiPayCodePayload(30.00);
    data_set($batch, 'count', 2);
    $this->postJson('/api/partner/v1/pay-codes', $batch, ['Idempotency-Key' => 'saras-limit-004'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('cash.amount');

    $onboarding = partnerApiPayCodePayload(10.00);
    data_set($onboarding, 'onboarding', true);
    $this->postJson('/api/partner/v1/pay-codes', $onboarding, ['Idempotency-Key' => 'saras-limit-005'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('onboarding');

    $longLived = partnerApiPayCodePayload(10.00);
    data_set($longLived, 'ttl', 'P8D');
    $this->postJson('/api/partner/v1/pay-codes', $longLived, ['Idempotency-Key' => 'saras-limit-006'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('ttl');
});

it('requires an explicit stored-value Partner API mandate profile', function (): void {
    partnerApiIssuer(['pay-codes:issue'], [
        'maximum_amount_minor' => 20_000,
        'daily_principal_limit_minor' => 20_000,
        'settlement_rails' => ['INSTAPAY'],
        'voucher_profiles' => ['disbursement'],
        'unbound_pay_codes' => false,
    ]);
    $action = Mockery::mock(GeneratePayCode::class);
    $action->shouldNotReceive('handle');
    $this->app->instance(GeneratePayCode::class, $action);
    $payload = partnerApiPayCodePayload();
    $payload['stored_value'] = [
        'enabled' => true,
        'replenishable' => false,
        'maximum_balance' => 100,
        'otp_required_above' => null,
    ];

    $this->postJson('/api/partner/v1/pay-codes', $payload, [
        'Idempotency-Key' => 'saras-stored-value-profile',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('stored_value.enabled');
});

it('requires an idempotency key and the exact OAuth scope', function () {
    partnerApiIssuer(['pay-codes:estimate']);

    $this->postJson('/api/partner/v1/pay-codes', partnerApiPayCodePayload())
        ->assertForbidden();

    [$issuer] = partnerApiIssuer(['pay-codes:issue']);
    $this->postJson('/api/partner/v1/pay-codes', partnerApiPayCodePayload())
        ->assertUnprocessable()
        ->assertJsonValidationErrors('_partner.idempotency_key');
});

it('issues and replays an actual pay code for a simulated partner account', function (bool $sharedTreasury): void {
    Http::preventStrayRequests();
    if ($sharedTreasury) {
        enableNetbankTreasuryForTests();
        config()->set('x-change.commercial.enabled', true);
    }
    config()->set('x-change.commercial.legal_trace.legal_entity_reference', 'legal-entity:x-change:test');
    config()->set('x-change.commercial.legal_trace.profile_version', 'test-v1');
    app(ProvisionCommercialBaselines::class)->provision('commissioning-manifest:partner-api-simulation');
    [$issuer] = partnerApiIssuer(['pay-codes:estimate', 'pay-codes:issue', 'pay-codes:read', 'pay-codes:cancel']);
    if ($sharedTreasury) {
        fundTestUserClientFunds($issuer, 1_000_000);
        $funding = Mockery::mock(ProviderFundingPolicyContract::class);
        $funding->shouldReceive('assertCanIssue')->andReturn(FundingDecisionData::allowed('local_ledger', 1_000_000, 10000, 'PHP', meta: ['provider' => 'netbank', 'topology' => 'ledger_pooled']));
        app()->instance(ProviderFundingPolicyContract::class, $funding);
    }
    $payload = [
        'external_reference' => 'documented-example-001',
        'cash' => ['amount' => 100, 'currency' => 'PHP', 'validation' => ['mobile' => '09171234567']],
        'inputs' => ['fields' => []],
        'feedback' => ['mobile' => null],
        'rider' => ['message' => null],
        'count' => 1,
    ];
    $headers = ['Idempotency-Key' => 'simulated-real-issuance'];

    $this->postJson('/api/partner/v1/pay-code-estimates', $payload)->assertSuccessful();
    $issued = $this->postJson('/api/partner/v1/pay-codes', $payload, $headers)->assertCreated();
    $code = $issued->json('data.code');
    expect($code)->toBeString()->not->toBeEmpty();
    $this->postJson('/api/partner/v1/pay-codes', $payload, $headers)
        ->assertOk()->assertJsonPath('data.code', $code)->assertJsonPath('meta.idempotency.replayed', true);
    $this->getJson('/api/partner/v1/pay-codes/'.$code)->assertOk();
    if ($sharedTreasury) {
        $voucher = Voucher::query()->where('code', $code)->sole();
        $reservation = data_get($voucher->metadata, 'treasury.pay_code_reservation');
        expect($reservation['amount_minor'])->toBe(10000)
            ->and($reservation['status'])->toBe('reserved')
            ->and(TreasuryPositionOperation::query()->where('operation_reference', $reservation['operation_reference'])->count())->toBe(1)
            ->and(ReserveTransfer::query()->count())->toBe(0);
    }
    $payload['cash']['amount'] = 101;
    $this->postJson('/api/partner/v1/pay-codes', $payload, $headers)->assertStatus(409);
    $this->postJson('/api/partner/v1/pay-codes/'.$code.'/cancellation', ['reason' => 'Simulation complete'], ['Idempotency-Key' => 'simulated-cancellation'])->assertOk();
})->with(['default fixture' => false, 'shared escrow' => true]);

it('obtains a real OAuth token and issues a pay code against simulated funds', function (): void {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    expect($key)->not->toBeFalse();
    openssl_pkey_export($key, $privateKey);
    $details = openssl_pkey_get_details($key);
    config()->set('passport.private_key', $privateKey);
    config()->set('passport.public_key', $details['key']);
    config()->set('x-change.commercial.legal_trace.legal_entity_reference', 'legal-entity:x-change:test');
    config()->set('x-change.commercial.legal_trace.profile_version', 'test-v1');
    app(ProvisionCommercialBaselines::class)->provision('commissioning-manifest:partner-oauth-simulation');
    $issuer = User::query()->create(['name' => 'Test Issuer', 'email' => 'oauth-'.str()->uuid().'@example.test', 'password' => Hash::make('test-password')]);
    fundTestUserWallet($issuer);
    $credential = app(CreatePartnerApiClient::class)->handle(
        name: 'OAuth Simulation', issuer: $issuer, scopes: ['capabilities:read', 'pay-codes:estimate', 'pay-codes:issue', 'pay-codes:read', 'pay-codes:cancel'],
    );
    $token = $this->postJson('/oauth/token', [
        'grant_type' => 'client_credentials', 'client_id' => $credential->client_id,
        'client_secret' => $credential->client_secret, 'scope' => implode(' ', $credential->scopes),
    ])->assertOk()->json('access_token');
    expect($token)->toBeString()->not->toBeEmpty();
    $this->withToken($token)->getJson('/api/partner/v1/capabilities')->assertOk();
    $payload = [
        'external_reference' => 'oauth-simulation-001', 'cash' => ['amount' => 100, 'currency' => 'PHP', 'validation' => ['mobile' => '09171234567']],
        'inputs' => ['fields' => []], 'feedback' => ['mobile' => null], 'rider' => ['message' => null], 'count' => 1,
    ];
    $this->withToken($token)->postJson('/api/partner/v1/pay-code-estimates', $payload)->assertOk();
    $response = $this->withToken($token)->postJson('/api/partner/v1/pay-codes', $payload, ['Idempotency-Key' => 'oauth-simulation-001'])->assertCreated();
    $code = $response->json('data.code');
    $this->withToken($token)->getJson('/api/partner/v1/pay-codes/'.$code)->assertOk();
    $this->withToken($token)->postJson('/api/partner/v1/pay-codes/'.$code.'/cancellation', ['reason' => 'Simulation complete'], ['Idempotency-Key' => 'oauth-cancel-001'])->assertOk();
});

it('uses owner-created credentials to estimate and issue with simulated funds', function (): void {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $privateKey);
    $details = openssl_pkey_get_details($key);
    config()->set('passport.private_key', $privateKey);
    config()->set('passport.public_key', $details['key']);
    config()->set('x-change.commercial.legal_trace.legal_entity_reference', 'legal-entity:x-change:test');
    config()->set('x-change.commercial.legal_trace.profile_version', 'test-v1');
    app(ProvisionCommercialBaselines::class)->provision('commissioning-manifest:owner-oauth-simulation');
    $system = User::query()->create(['name' => 'System', 'email' => 'owner-oauth-system@example.test', 'password' => 'password']);
    config()->set('account.system_user.candidates', ['x-change' => ['model' => User::class, 'identifier' => $system->email, 'identifier_column' => 'email']]);
    $owner = User::query()->create(['name' => 'Owner', 'email' => 'owner-oauth@example.test', 'password' => 'password']);
    fundTestUserWallet($owner);
    $credential = app(CreateOwnerPartnerApiClient::class)->handle($owner, 'Owner simulation', ['capabilities:read', 'pay-codes:estimate', 'pay-codes:issue', 'pay-codes:read'], []);
    $token = $this->postJson('/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $credential->client_id, 'client_secret' => $credential->client_secret, 'scope' => implode(' ', $credential->scopes)])->assertOk()->json('access_token');
    $payload = ['external_reference' => 'owner-oauth-simulation', 'cash' => ['amount' => 100, 'currency' => 'PHP', 'validation' => ['mobile' => '09171234567']], 'inputs' => ['fields' => []], 'feedback' => ['mobile' => null], 'rider' => ['message' => null], 'count' => 1];
    $this->withToken($token)->getJson('/api/partner/v1/capabilities')->assertOk();
    $this->withToken($token)->postJson('/api/partner/v1/pay-code-estimates', $payload)->assertOk();
    $response = $this->withToken($token)->postJson('/api/partner/v1/pay-codes', $payload, ['Idempotency-Key' => 'owner-oauth-simulation'])->assertCreated();
    $this->withToken($token)->getJson('/api/partner/v1/pay-codes/'.$response->json('data.code'))->assertOk();
});
