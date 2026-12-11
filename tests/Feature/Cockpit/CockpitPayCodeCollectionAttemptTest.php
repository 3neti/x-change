<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use LBHurtado\EmiCore\Data\Funding\ProviderFundingObservationData;
use LBHurtado\EmiCore\Exceptions\ProviderFundingNotObserved;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Actions\Payment\CreatePaymentAttempt;
use LBHurtado\XChange\Actions\Payment\RecordObservedPaymentTransaction;
use LBHurtado\XChange\Actions\Payment\SettleVerifiedPaymentAttempt;
use LBHurtado\XChange\Data\Payment\ObservedPaymentTransactionData;
use LBHurtado\XChange\Enums\PaymentAttemptStatus;
use LBHurtado\XChange\Models\PaymentAttempt;
use LBHurtado\XChange\Models\VoucherCollection;
use LBHurtado\XChange\Services\Funding\FundingProviderAdapterRegistry;
use LBHurtado\XChange\Services\Payment\ProviderVerificationBudget;
use LBHurtado\XChange\Tests\Fakes\FakeFundingProviderAdapter;
use LBHurtado\XChange\Tests\Fakes\User;

beforeEach(function (): void {
    config()->set('x-change.funding.providers.netbank.enabled', true);
    config()->set('x-change.payment.attempts.enabled', true);
    config()->set('x-change.payment.attempts.provider', 'netbank');

    $this->paymentAdapter = new FakeFundingProviderAdapter;
    $this->app->instance(FakeFundingProviderAdapter::class, $this->paymentAdapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);
});

it('returns operator-safe payment QR instructions and replays one attempt', function (): void {
    $user = actingAsTestUser();
    $voucher = cockpitCollectibleVoucher($user);
    $route = route('x-change.cockpit.pay-codes.collection-attempts.store', [
        'code' => strtolower((string) $voucher->code),
    ]);

    $this->postJson($route)
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
        ->assertJsonPath('schema', 'x-change.cockpit.payment-attempt.v1')
        ->assertJsonPath('attempt.status', 'awaiting_payment')
        ->assertJsonPath('attempt.qr_code.mime_type', 'image/png')
        ->assertJsonPath('attempt.qr_code.embedded_amount', true)
        ->assertJsonMissingPath('attempt.provider_request_id')
        ->assertJsonStructure(['attempt' => ['reference', 'qr_code' => ['base64_payload']]]);

    $this->postJson($route)->assertOk();

    expect(PaymentAttempt::query()
        ->where('voucher_id', $voucher->getKey())
        ->count())->toBe(1);
});

it('conceals another operators Pay Code', function (): void {
    $owner = actingAsTestUser();
    $voucher = cockpitCollectibleVoucher($owner);
    $other = actingAsTestUser();

    $this->actingAs($other)
        ->postJson(route('x-change.cockpit.pay-codes.collection-attempts.store', [
            'code' => $voucher->code,
        ]))
        ->assertNotFound();

    expect(PaymentAttempt::query()->count())->toBe(0);
});

it('checks a same-session POS payment synchronously and settles it once', function (): void {
    $user = actingAsTestUser();
    $voucher = cockpitCollectibleVoucher($user);
    $createUrl = route('x-change.cockpit.pay-codes.collection-attempts.store', [
        'code' => $voucher->code,
    ]);

    $this->postJson($createUrl)->assertOk();
    $attempt = PaymentAttempt::query()->sole();
    $this->paymentAdapter->fundingObservation = cockpitExactPaymentObservation($attempt);
    $checkUrl = route('x-change.cockpit.pay-codes.payment-attempts.checks.store', [
        'code' => $voucher->code,
        'attempt' => $attempt->reference,
    ]);

    config()->set('x-change.payment.attempts.verification_provider_rate_limit_per_minute', 1);
    $budget = app(ProviderVerificationBudget::class);
    expect($budget->acquire($attempt->provider_code)['allowed'])->toBeTrue();

    $this->postJson($checkUrl)->assertStatus(429)->assertHeader('Retry-After');
    expect($attempt->fresh()->status)->toBe(PaymentAttemptStatus::AwaitingPayment)
        ->and(VoucherCollection::query()->count())->toBe(0);
    $this->travel(61)->seconds();

    $this->postJson($checkUrl)
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
        ->assertJsonPath('schema', 'x-change.cockpit.payment-attempt-check.v1')
        ->assertJsonPath('attempt.status', 'settled')
        ->assertJsonPath('attempt.can_check', false)
        ->assertJsonPath('message', 'Payment confirmed.');

    $this->postJson($checkUrl)
        ->assertOk()
        ->assertJsonPath('attempt.status', 'settled');

    expect($attempt->fresh()->status)->toBe(PaymentAttemptStatus::Settled)
        ->and(VoucherCollection::query()->count())->toBe(1);
});

it('keeps a same-session POS check awaiting payment when no exact evidence exists', function (): void {
    $user = actingAsTestUser();
    $voucher = cockpitCollectibleVoucher($user);
    $this->postJson(route('x-change.cockpit.pay-codes.collection-attempts.store', [
        'code' => $voucher->code,
    ]))->assertOk();
    $attempt = PaymentAttempt::query()->sole();
    $this->paymentAdapter->fundingVerificationResolver = static fn () => throw new ProviderFundingNotObserved;

    $this->postJson(route('x-change.cockpit.pay-codes.payment-attempts.checks.store', [
        'code' => $voucher->code,
        'attempt' => $attempt->reference,
    ]))
        ->assertOk()
        ->assertJsonPath('attempt.status', 'awaiting_payment')
        ->assertJsonPath('attempt.can_check', true)
        ->assertJsonPath('message', 'Awaiting payment. No exact settled payment is visible yet.');

    expect(VoucherCollection::query()->count())->toBe(0);
});

it('marks mismatched POS payment evidence for review without collection', function (): void {
    $user = actingAsTestUser();
    $voucher = cockpitCollectibleVoucher($user);
    $this->postJson(route('x-change.cockpit.pay-codes.collection-attempts.store', [
        'code' => $voucher->code,
    ]))->assertOk();
    $attempt = PaymentAttempt::query()->sole();

    $this->postJson(route('x-change.cockpit.pay-codes.payment-attempts.checks.store', [
        'code' => $voucher->code,
        'attempt' => $attempt->reference,
    ]))
        ->assertOk()
        ->assertJsonPath('attempt.status', 'suspense')
        ->assertJsonPath('attempt.can_check', false)
        ->assertJsonPath('message', 'Payment needs review.');

    expect(VoucherCollection::query()->count())->toBe(0);
});

it('preserves verified POS evidence when collection settlement needs recovery', function (): void {
    $user = actingAsTestUser();
    $voucher = cockpitCollectibleVoucher($user);
    $this->postJson(route('x-change.cockpit.pay-codes.collection-attempts.store', [
        'code' => $voucher->code,
    ]))->assertOk();
    $attempt = PaymentAttempt::query()->sole();
    $this->paymentAdapter->fundingObservation = cockpitExactPaymentObservation($attempt);
    $settle = Mockery::mock(SettleVerifiedPaymentAttempt::class);
    $settle->shouldReceive('handle')->once()->andThrow(new RuntimeException('settlement unavailable'));
    app()->instance(SettleVerifiedPaymentAttempt::class, $settle);
    Exceptions::fake();

    $this->postJson(route('x-change.cockpit.pay-codes.payment-attempts.checks.store', [
        'code' => $voucher->code,
        'attempt' => $attempt->reference,
    ]))
        ->assertOk()
        ->assertJsonPath('attempt.status', 'verified')
        ->assertJsonPath('attempt.can_check', false)
        ->assertJsonPath('message', 'Payment verified — completing collection. Do not pay again.');

    expect(VoucherCollection::query()->count())->toBe(0);
    Exceptions::assertReported(RuntimeException::class);
});

it('requires the Cockpit browser session that created the payment QR', function (): void {
    $user = actingAsTestUser();
    $voucher = cockpitCollectibleVoucher($user);
    $this->postJson(route('x-change.cockpit.pay-codes.collection-attempts.store', [
        'code' => $voucher->code,
    ]))->assertOk();
    $attempt = PaymentAttempt::query()->sole();

    $this->withSession(['x-change.cockpit.payment.browser-key' => 'different-cockpit-session'])
        ->postJson(route('x-change.cockpit.pay-codes.payment-attempts.checks.store', [
            'code' => $voucher->code,
            'attempt' => $attempt->reference,
        ]))
        ->assertNotFound();
});

it('does not allow a payment attempt to be checked through another Pay Code', function (): void {
    $user = actingAsTestUser();
    $first = cockpitCollectibleVoucher($user);
    $second = cockpitCollectibleVoucher($user);
    $this->postJson(route('x-change.cockpit.pay-codes.collection-attempts.store', [
        'code' => $first->code,
    ]))->assertOk();
    $attempt = PaymentAttempt::query()->sole();

    $this->postJson(route('x-change.cockpit.pay-codes.payment-attempts.checks.store', [
        'code' => $second->code,
        'attempt' => $attempt->reference,
    ]))->assertNotFound();
});

it('shows provider-reported transactions only to the Pay Code owner', function (): void {
    $owner = actingAsTestUser();
    $voucher = cockpitCollectibleVoucher($owner);
    $attempt = app(CreatePaymentAttempt::class)->handle($voucher, 'netbank', 'owner-session', 'owner-request');
    app(RecordObservedPaymentTransaction::class)->handle($attempt, new ObservedPaymentTransactionData(
        'provider-credit-1', 2500, 'PHP', 'settled',
        payerName: 'Apple Hurtado', payerAccountNumber: '09175180722', payerInstitutionCode: 'GCASH',
    ));
    $url = route('x-change.cockpit.pay-codes.payment-transactions.index', [
        'code' => $voucher->code,
        'attempt' => $attempt->reference,
    ]);

    $this->getJson($url)->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
        ->assertJsonPath('transactions.0.amount_minor', 2500)
        ->assertJsonPath('transactions.0.payer.name', 'Apple Hurtado')
        ->assertJsonPath('transactions.0.payer.account_number', '09175180722')
        ->assertJsonPath('transactions.0.payer.provenance', 'provider_reported')
        ->assertJsonPath('transactions.0.payer.mobile_verified', false);

    $other = actingAsTestUser();
    $this->actingAs($other)->getJson($url)->assertNotFound();
    auth()->logout();
    $this->getJson($url)->assertUnauthorized();
});

it('does not expose an attempt belonging to a different Pay Code', function (): void {
    $owner = actingAsTestUser();
    $first = cockpitCollectibleVoucher($owner);
    $second = cockpitCollectibleVoucher($owner);
    $attempt = app(CreatePaymentAttempt::class)->handle($first, 'netbank', 'first-session', 'first-request');

    $this->getJson(route('x-change.cockpit.pay-codes.payment-transactions.index', [
        'code' => $second->code,
        'attempt' => $attempt->reference,
    ]))->assertNotFound();
});

function cockpitCollectibleVoucher(User $user): Voucher
{
    return issueVoucher(validVoucherInstructions(
        amount: 0.00,
        settlementRail: 'INSTAPAY',
        overrides: [
            'voucher_type' => 'payable',
            'target_amount' => 100.00,
            'metadata' => [
                'flow_type' => 'collectible',
                'issuer_id' => (string) $user->id,
                'collection_wallet_id' => $user->wallet->id,
            ],
        ],
    ));
}

function cockpitExactPaymentObservation(PaymentAttempt $attempt): ProviderFundingObservationData
{
    return new ProviderFundingObservationData(
        provider: $attempt->provider_code,
        providerTransactionId: 'cockpit-payment-'.str()->uuid(),
        grossAmountMinor: $attempt->expected_amount_minor,
        feeAmountMinor: 0,
        netAmountMinor: $attempt->expected_amount_minor,
        currency: $attempt->currency,
        providerStatus: 'settled',
        verificationSource: 'fake-authoritative-vca-history',
        payloadHash: hash('sha256', 'cockpit-payment-'.str()->uuid()),
        fundingAddress: 'sha256:'.hash('sha256', (string) $attempt->funding_address_ciphertext),
        occurredAt: new DateTimeImmutable('2026-11-29T04:59:00+00:00'),
        settledAt: new DateTimeImmutable('2026-11-29T05:00:00+00:00'),
        metadata: [
            'destination_verified' => true,
        ],
    );
}
