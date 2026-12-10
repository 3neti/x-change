<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use LBHurtado\EmiCore\Contracts\FundingQrCodeDecoder;
use LBHurtado\EmiCore\Data\Funding\FundingInstructionsData;
use LBHurtado\EmiCore\Data\Funding\FundingQrCodeData;
use LBHurtado\EmiCore\Data\Funding\FundingQrDecodeResultData;
use LBHurtado\EmiCore\Data\Funding\FundingQrDisplayContentData;
use LBHurtado\EmiCore\Data\Funding\FundingQrDisplayContentFormat;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Actions\MachineSale\CreateMachineSale;
use LBHurtado\XChange\Actions\MachineSale\QueueMachineSaleAuthorization;
use LBHurtado\XChange\Actions\MachineSale\RecordMachineSaleDispensingResult;
use LBHurtado\XChange\Actions\MachineSale\RequestMachineSaleRefundReview;
use LBHurtado\XChange\Contracts\MachineSaleAuthorizationDeliveryContract;
use LBHurtado\XChange\Contracts\MachineSaleAuthorizationDeliveryWithReferenceContract;
use LBHurtado\XChange\Data\MachineSale\CreateMachineSaleData;
use LBHurtado\XChange\Data\MachineSale\MachineSaleAuthorizationDeliveryData;
use LBHurtado\XChange\Enums\MachineSaleStatus;
use LBHurtado\XChange\Enums\PartnerApiClientStatus;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Exceptions\MachineSaleQrPolicyRejected;
use LBHurtado\XChange\Jobs\MachineSale\DeliverMachineSaleAuthorizationJob;
use LBHurtado\XChange\Jobs\Payment\VerifyPaymentAttemptJob;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Models\MachineSaleAuthorizationOutbox;
use LBHurtado\XChange\Models\PartnerApiClient;
use LBHurtado\XChange\Models\PaymentAttempt;
use LBHurtado\XChange\Services\Commercial\ProvisionCommercialBaselines;
use LBHurtado\XChange\Services\Funding\FundingProviderAdapterRegistry;
use LBHurtado\XChange\Services\Payment\MachinePaymentWorkerReadiness;
use LBHurtado\XChange\Tests\Fakes\FakeFundingProviderAdapter;
use LBHurtado\XChange\Tests\Fakes\User;

beforeEach(function (): void {
    config()->set('x-change.lifecycle.defaults.user_model', User::class);
    config()->set('x-change.onboarding.issuer_model', User::class);
    config()->set('x-change.commercial.legal_trace.legal_entity_reference', 'legal-entity:x-change:machine-sale-test');
    config()->set('x-change.commercial.legal_trace.profile_version', 'machine-sale-test-v1');
    config()->set('x-change.funding.providers.netbank.enabled', true);
    config()->set('x-change.payment.attempts.enabled', true);
    config()->set('x-change.payment.attempts.provider', 'netbank');

    $catalog = config('x-commerce.catalogs.pay_code');
    $catalog['version'] = 901;
    $catalog['items']['voucher_type.payable']['unit_price_minor'] = 0;
    config()->set('x-commerce.catalogs.pay_code', $catalog);

    app(ProvisionCommercialBaselines::class)->provision('commissioning-manifest:machine-sale');

    $adapter = new FakeFundingProviderAdapter;
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);
});

it('decodes a provider QR on demand for the explicitly commissioned cloud channel and reuses the same payment', function (): void {
    Queue::fake();
    $provider = app(FakeFundingProviderAdapter::class);
    $provider->instructions = new FundingInstructionsData(
        provider: 'netbank', providerReference: 'fixture-qr', amountMinor: 1_000, currency: 'PHP', fundingAddress: '9150012345678901',
        qrCode: new FundingQrCodeData(mimeType: 'image/png', base64Payload: 'fixture-image', qrMode: 'dynamic', transactionType: 'p2m', embeddedAmount: true, providerGenerated: true),
    );
    $decoder = Mockery::mock(FundingQrCodeDecoder::class);
    $decoder->shouldReceive('decode')->twice()->andReturn(new FundingQrDecodeResultData(str_repeat('X', 175), [
        'amount' => ['num' => '1000', 'cur' => 'PHP'], 'destination_account' => '9150012345678901', 'qr_type' => 'Dynamic', 'qr_transaction_type' => 'P2M',
    ]));
    app()->instance('fixture.machine-qr-decoder', $decoder);
    config()->set('x-change.machine_sales.qr_decoders.netbank', 'fixture.machine-qr-decoder');
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(), 'oauth_client_id' => 'machine-qr-decode', 'name' => 'Cloud fixture',
        'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(), 'environment' => 'sandbox',
        'status' => PartnerApiClientStatus::Active, 'scopes' => ['pay-codes:issue'], 'mandate' => ['machine_display_channel' => 'jetinno-cloud-175'], 'activated_at' => now(),
    ]);
    $request = new CreateMachineSaleData('sandbox', 'DEVICE1', 'ORDER1', 'MERCHANT1', 'LATTE', 'Latte', 1_000, 'PHP', 'Latte', 'jetinno', null);
    $first = app(CreateMachineSale::class)->handle($client, $request);
    $replay = app(CreateMachineSale::class)->handle($client, $request);
    $sale = MachineSale::query()->sole();
    expect(strlen($first->qrContent))->toBe(175)
        ->and($replay->qrContent)->toBe($first->qrContent)
        ->and($replay->replayed)->toBeTrue()
        ->and($provider->instructionCalls)->toBe(1)
        ->and(Voucher::query()->count())->toBe(1)
        ->and(PaymentAttempt::query()->count())->toBe(1)
        ->and(json_encode(MachineSale::query()->sole()->metadata))->not->toContain(str_repeat('X', 175));

    Queue::fake();
    $this->artisan('xchange:payments:verify-open', ['--provider' => 'netbank', '--machine-active' => true])->assertSuccessful();
    Queue::assertPushed(VerifyPaymentAttemptJob::class, fn (VerifyPaymentAttemptJob $job): bool => $job->paymentAttemptId === $sale->payment_attempt_id);

    config()->set('x-change.machine_sales.fast_verification.dedicated_enabled', true);
    config()->set('queue.default', 'redis');
    Cache::put(MachinePaymentWorkerReadiness::heartbeatKey(), now()->toIso8601String(), 120);
    Queue::fake();
    $this->artisan('xchange:payments:machine-verifier', ['--once' => true])->assertSuccessful();
    Queue::assertPushed(VerifyPaymentAttemptJob::class, fn (VerifyPaymentAttemptJob $job): bool => $job->paymentAttemptId === $sale->payment_attempt_id
        && $job->trigger === PaymentVerificationTrigger::MachineFast
        && $job->queue === 'x-change-machine-payments');
    $this->artisan('xchange:payments:machine-verifier-health', ['--json' => true])
        ->expectsOutputToContain('"oldest_due_seconds":0');

    Queue::fake();
    $lostLease = Mockery::mock();
    $lostLease->shouldReceive('isOwnedByCurrentProcess')->andReturnFalse();
    app()->instance('x-change.machine-verifier.lease', $lostLease);
    try {
        $this->artisan('xchange:payments:verify-open', ['--machine-active' => true, '--machine-fast' => true])->assertFailed();
        Queue::assertNotPushed(VerifyPaymentAttemptJob::class);
    } finally {
        app()->forgetInstance('x-change.machine-verifier.lease');
    }

    Cache::forget(MachinePaymentWorkerReadiness::heartbeatKey());
    Queue::fake();
    $this->artisan('xchange:payments:machine-verifier', ['--once' => true])->assertSuccessful();
    Queue::assertNotPushed(VerifyPaymentAttemptJob::class);

    $sale->update(['status' => MachineSaleStatus::ReviewRequired]);
    Queue::fake();
    $this->artisan('xchange:payments:verify-open', ['--provider' => 'netbank', '--machine-active' => true])->assertSuccessful();
    Queue::assertNotPushed(VerifyPaymentAttemptJob::class);

    $sale->update(['status' => MachineSaleStatus::AwaitingPayment]);
    $sale->paymentAttempt->forceFill(['expires_at' => now()->subSecond()])->saveQuietly();
    Queue::fake();
    $this->artisan('xchange:payments:verify-open', ['--provider' => 'netbank', '--machine-active' => true])->assertSuccessful();
    Queue::assertNotPushed(VerifyPaymentAttemptJob::class);

    $sale->paymentAttempt->forceFill(['expires_at' => now()->addMinutes(10), 'instructions_created_at' => now()->subMinutes(4)])->saveQuietly();
    Queue::fake();
    $this->artisan('xchange:payments:verify-open', ['--provider' => 'netbank', '--machine-active' => true])->assertSuccessful();
    Queue::assertNotPushed(VerifyPaymentAttemptJob::class);
});

it('holds a decoded QR for review when provider details do not match', function (string $field, string $badValue): void {
    Queue::fake();
    $provider = app(FakeFundingProviderAdapter::class);
    $provider->instructions = new FundingInstructionsData(
        provider: 'netbank', providerReference: 'fixture-mismatch', amountMinor: 1_000, currency: 'PHP', fundingAddress: '9150012345678901',
        qrCode: new FundingQrCodeData(mimeType: 'image/png', base64Payload: 'fixture-image', qrMode: 'dynamic', transactionType: 'p2m', embeddedAmount: true, providerGenerated: true),
    );
    $decoder = Mockery::mock(FundingQrCodeDecoder::class);
    $providerData = ['amount' => ['num' => '1000', 'cur' => 'PHP'], 'destination_account' => '9150012345678901', 'qr_type' => 'Dynamic', 'qr_transaction_type' => 'P2M'];
    data_set($providerData, $field, $badValue);
    $decoder->shouldReceive('decode')->once()->andReturn(new FundingQrDecodeResultData(str_repeat('X', 175), $providerData));
    app()->instance('fixture.machine-qr-decoder', $decoder);
    config()->set('x-change.machine_sales.qr_decoders.netbank', 'fixture.machine-qr-decoder');
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(), 'oauth_client_id' => 'machine-qr-mismatch', 'name' => 'Cloud fixture',
        'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(), 'environment' => 'sandbox',
        'status' => PartnerApiClientStatus::Active, 'scopes' => ['pay-codes:issue'], 'mandate' => ['machine_display_channel' => 'jetinno-cloud-175'], 'activated_at' => now(),
    ]);
    $request = new CreateMachineSaleData('sandbox', 'DEVICE1', 'ORDER1', 'MERCHANT1', 'LATTE', 'Latte', 1_000, 'PHP', 'Latte', 'jetinno', null);
    expect(fn () => app(CreateMachineSale::class)->handle($client, $request))->toThrow(MachineSaleQrPolicyRejected::class);
    expect(MachineSale::query()->sole()->status)->toBe(MachineSaleStatus::ReviewRequired)
        ->and(Voucher::query()->count())->toBe(1)
        ->and(PaymentAttempt::query()->count())->toBe(1);
})->with([
    ['destination_account', '9150099999999999'],
    ['amount.num', '1001'],
    ['amount.cur', 'USD'],
    ['qr_type', 'Static'],
    ['qr_transaction_type', 'P2P'],
]);

it('rejects an unavailable decoder before issuing a Pay Code', function (): void {
    config()->set('x-change.machine_sales.qr_decoders.netbank', 'missing-machine-decoder');
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(), 'oauth_client_id' => 'machine-qr-no-decoder', 'name' => 'Cloud fixture',
        'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(), 'environment' => 'sandbox',
        'status' => PartnerApiClientStatus::Active, 'scopes' => ['pay-codes:issue'], 'mandate' => ['machine_display_channel' => 'jetinno-cloud-175'], 'activated_at' => now(),
    ]);
    $request = new CreateMachineSaleData('sandbox', 'DEVICE1', 'ORDER1', 'MERCHANT1', 'LATTE', 'Latte', 1_000, 'PHP', 'Latte', 'jetinno', null);
    expect(fn () => app(CreateMachineSale::class)->handle($client, $request))->toThrow(RuntimeException::class, 'decoder is not available')
        ->and(Voucher::query()->count())->toBe(0)
        ->and(PaymentAttempt::query()->count())->toBe(0);
});

it('keeps the initial check on the ordinary queue when the dedicated worker is unavailable', function (): void {
    Queue::fake();
    config()->set('x-change.machine_sales.fast_verification.dedicated_enabled', true);
    config()->set('queue.default', 'redis');
    Cache::forget(MachinePaymentWorkerReadiness::heartbeatKey());
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(), 'oauth_client_id' => 'machine-worker-unavailable', 'name' => 'Worker unavailable',
        'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(), 'environment' => 'sandbox',
        'status' => PartnerApiClientStatus::Active, 'scopes' => ['pay-codes:issue'],
        'mandate' => ['machine_display_channel' => 'jetinno-jl500'], 'activated_at' => now(),
    ]);
    $request = new CreateMachineSaleData('sandbox', 'DEVICE1', 'ORDER1', 'MERCHANT1', 'LATTE', 'Latte', 1_000, 'PHP', 'Latte', 'jetinno', null);

    app(CreateMachineSale::class)->handle($client, $request);

    Queue::assertPushed(VerifyPaymentAttemptJob::class, fn (VerifyPaymentAttemptJob $job): bool => $job->trigger === PaymentVerificationTrigger::Schedule
        && $job->queue === 'x-change-funding');
});

it('issues one payable Pay Code and one provider QR for an idempotent machine sale', function (): void {
    Queue::fake();
    config()->set('x-change.machine_sales.fast_verification.dedicated_enabled', true);
    config()->set('queue.default', 'redis');
    Cache::put(MachinePaymentWorkerReadiness::heartbeatKey(), now()->toIso8601String(), 120);
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(),
        'oauth_client_id' => 'machine-sale-client',
        'name' => 'JL500 test client',
        'issuer_type' => $issuer->getMorphClass(),
        'issuer_id' => (string) $issuer->getKey(),
        'environment' => 'sandbox',
        'status' => PartnerApiClientStatus::Active,
        'scopes' => ['pay-codes:issue'],
        'mandate' => ['machine_display_channel' => 'jetinno-jl500'],
        'activated_at' => now(),
    ]);
    $request = new CreateMachineSaleData(
        environment: 'sandbox',
        deviceNo: 'JL500-1',
        orderNo: 'ORDER-1',
        merchantNo: 'MERCHANT-1',
        productId: 'LATTE',
        productName: 'Latte',
        amountMinor: 12_500,
        currency: 'PHP',
        purpose: 'JL500 · Latte',
        callbackProfile: 'jetinno-sandbox',
        attach: 'opaque-attach',
    );

    $first = app(CreateMachineSale::class)->handle($client, $request);
    $replay = app(CreateMachineSale::class)->handle($client, $request);
    $sale = MachineSale::query()->sole();

    expect($first->replayed)->toBeFalse()
        ->and($replay->replayed)->toBeTrue()
        ->and($replay->payCode)->toBe($first->payCode)
        ->and($first->qrContent)->toBe('000201010212')
        ->and($first->qrFormat)->toBe('emv_payload')
        ->and($sale->status)->toBe(MachineSaleStatus::AwaitingPayment)
        ->and($sale->voucher_id)->not->toBeNull()
        ->and($sale->payment_attempt_id)->not->toBeNull()
        ->and((float) data_get($sale->voucher->metadata, 'instructions.cash.amount'))->toBe(0.0)
        ->and((float) data_get($sale->voucher->metadata, 'instructions.target_amount'))->toBe(125.0);

    Queue::assertPushed(VerifyPaymentAttemptJob::class, 1);
    Queue::assertPushed(VerifyPaymentAttemptJob::class, fn (VerifyPaymentAttemptJob $job): bool => $job->trigger === PaymentVerificationTrigger::MachineFast
        && $job->queue === 'x-change-machine-payments');

    app(QueueMachineSaleAuthorization::class)->handle($sale->paymentAttempt);
    $outbox = MachineSaleAuthorizationOutbox::query()->sole();
    $legacyCalls = 0;
    $this->app->instance(MachineSaleAuthorizationDeliveryWithReferenceContract::class, new stdClass);
    $this->app->instance(MachineSaleAuthorizationDeliveryContract::class, new class($legacyCalls) implements MachineSaleAuthorizationDeliveryContract
    {
        public function __construct(private int &$calls) {}

        public function deliver(MachineSale $sale): void
        {
            $this->calls++;
        }
    });
    (new DeliverMachineSaleAuthorizationJob($outbox->getKey()))->handle(app(MachineSaleAuthorizationDeliveryContract::class));

    $authorized = $sale->refresh();
    expect($authorized->status)->toBe(MachineSaleStatus::AuthorizationDelivered)
        ->and($outbox->refresh()->delivered_at)->not->toBeNull()
        ->and($legacyCalls)->toBe(1);

    $failed = app(RecordMachineSaleDispensingResult::class)->handle($authorized, false, ['result' => 'ERROR']);
    $refund = app(RequestMachineSaleRefundReview::class)->handle($failed, 'dispense_failed');

    expect($failed->status)->toBe(MachineSaleStatus::DispenseFailed)
        ->and($refund->status)->toBe(MachineSaleStatus::RefundPending);
});

it('rejects a changed replay for the same machine order', function (): void {
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(),
        'oauth_client_id' => 'machine-sale-client-2',
        'name' => 'JL500 replay client',
        'issuer_type' => $issuer->getMorphClass(),
        'issuer_id' => (string) $issuer->getKey(),
        'environment' => 'sandbox',
        'status' => PartnerApiClientStatus::Active,
        'scopes' => ['pay-codes:issue'],
        'mandate' => ['machine_display_channel' => 'jetinno-jl500'],
        'activated_at' => now(),
    ]);
    $request = new CreateMachineSaleData('sandbox', 'JL500-1', 'ORDER-1', 'MERCHANT-1', 'LATTE', 'Latte', 12_500, 'PHP', 'JL500 · Latte', 'jetinno-sandbox', null);

    app(CreateMachineSale::class)->handle($client, $request);

    expect(fn () => app(CreateMachineSale::class)->handle($client, new CreateMachineSaleData(
        'sandbox', 'JL500-1', 'ORDER-1', 'MERCHANT-1', 'LATTE', 'Latte', 12_600, 'PHP', 'JL500 · Latte', 'jetinno-sandbox', null,
    )))->toThrow(LogicException::class);
});

it('requires an explicitly commissioned machine display policy', function (): void {
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(), 'oauth_client_id' => 'machine-sale-uncommissioned', 'name' => 'Uncommissioned machine client',
        'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(), 'environment' => 'sandbox',
        'status' => PartnerApiClientStatus::Active, 'scopes' => ['pay-codes:issue'], 'mandate' => [], 'activated_at' => now(),
    ]);
    $request = new CreateMachineSaleData('sandbox', 'JL500-NO-POLICY', 'ORDER-1', 'MERCHANT-1', 'LATTE', 'Latte', 1_000, 'PHP', 'JL500 · Latte', 'jetinno-sandbox', null);

    expect(fn () => app(CreateMachineSale::class)->handle($client, $request))
        ->toThrow(InvalidArgumentException::class);

    expect(MachineSale::query()->count())->toBe(0)
        ->and(Voucher::query()->count())->toBe(0)
        ->and(PaymentAttempt::query()->count())->toBe(0);
});

it('persists an immutable policy snapshot and reuses it after policy changes', function (): void {
    Queue::fake();
    config()->set('x-change.machine_sales.display_policies.jetinno-jl500.policy_version', '1');
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(), 'oauth_client_id' => 'machine-sale-snapshot',
        'name' => 'JL500 snapshot client', 'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(),
        'environment' => 'sandbox', 'status' => PartnerApiClientStatus::Active, 'scopes' => ['pay-codes:issue'], 'mandate' => ['machine_display_channel' => 'jetinno-jl500'], 'activated_at' => now(),
    ]);
    $request = new CreateMachineSaleData('sandbox', 'JL500-SNAPSHOT', 'ORDER-1', 'MERCHANT-1', 'LATTE', 'Latte', 12_500, 'PHP', 'JL500 · Latte', 'jetinno-sandbox', null);

    $first = app(CreateMachineSale::class)->handle($client, $request);
    $sale = MachineSale::query()->sole();
    $snapshot = data_get($sale->metadata, 'machine_display_policy');

    config()->set('x-change.machine_sales.display_policies.jetinno-jl500.policy_version', '2');
    config()->set('x-change.machine_sales.display_policies.jetinno-jl500.maximum_content_length', 1);
    $replay = app(CreateMachineSale::class)->handle($client, $request);

    config()->set('x-change.machine_sales.display_policies.jetinno-jl500.maximum_content_length', 256);
    $newRequest = new CreateMachineSaleData('sandbox', 'JL500-SNAPSHOT', 'ORDER-2', 'MERCHANT-1', 'LATTE', 'Latte', 12_500, 'PHP', 'JL500 · Latte', 'jetinno-sandbox', null);
    app(CreateMachineSale::class)->handle($client, $newRequest);
    $newSale = MachineSale::query()->where('order_no', 'ORDER-2')->sole();

    expect($replay->replayed)->toBeTrue()
        ->and($replay->qrContent)->toBe($first->qrContent)
        ->and(data_get($snapshot, 'policy_version'))->toBe('1')
        ->and(data_get($snapshot, 'resolved_format'))->toBe('emv_payload')
        ->and(json_encode($sale->metadata))->not->toContain('000201010212')
        ->and(data_get($newSale->metadata, 'machine_display_policy.policy_version'))->toBe('2')
        ->and(MachineSale::query()->count())->toBe(2);
});

it('creates a recoverable review state when provider content violates policy', function (): void {
    Queue::fake();
    config()->set('x-change.machine_sales.display_policies.jetinno-jl500.maximum_content_length', 5);
    $adapter = app(FakeFundingProviderAdapter::class);
    $adapter->instructions = new FundingInstructionsData(
        provider: 'netbank', providerReference: 'provider-reference', amountMinor: 1_000, currency: 'PHP', fundingAddress: '915001234567890123456',
        qrCode: new FundingQrCodeData(
            mimeType: 'image/png', base64Payload: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/lDoLpwAAAABJRU5ErkJggg==', qrMode: 'dynamic', transactionType: 'p2m', embeddedAmount: true,
            providerGenerated: true,
            displayContent: new FundingQrDisplayContentData(
                format: FundingQrDisplayContentFormat::EmvPayload,
                value: '000201010212',
            ),
        ),
    );
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(), 'oauth_client_id' => 'machine-sale-rejected', 'name' => 'JL500 rejected client',
        'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(), 'environment' => 'sandbox',
        'status' => PartnerApiClientStatus::Active, 'scopes' => ['pay-codes:issue'], 'mandate' => ['machine_display_channel' => 'jetinno-jl500'], 'activated_at' => now(),
    ]);
    $request = new CreateMachineSaleData('sandbox', 'JL500-REJECTED', 'ORDER-1', 'MERCHANT-1', 'LATTE', 'Latte', 1_000, 'PHP', 'JL500 · Latte', 'jetinno-sandbox', null);

    $firstFailure = null;
    try {
        app(CreateMachineSale::class)->handle($client, $request);
    } catch (MachineSaleQrPolicyRejected $exception) {
        $firstFailure = $exception;
    }
    expect($firstFailure)->toBeInstanceOf(MachineSaleQrPolicyRejected::class);

    $sale = MachineSale::query()->sole();
    expect($sale->status)->toBe(MachineSaleStatus::ReviewRequired)
        ->and($sale->voucher_id)->not->toBeNull()
        ->and($sale->payment_attempt_id)->not->toBeNull()
        ->and(MachineSaleAuthorizationOutbox::query()->count())->toBe(0)
        ->and(json_encode($sale->metadata))->not->toContain('000201010212');

    $instructionCalls = $adapter->instructionCalls;
    $secondFailure = null;
    try {
        app(CreateMachineSale::class)->handle($client, $request);
    } catch (MachineSaleQrPolicyRejected $exception) {
        $secondFailure = $exception;
    }
    expect($secondFailure)->toBeInstanceOf(MachineSaleQrPolicyRejected::class)
        ->and($secondFailure->saleReference)->toBe($firstFailure->saleReference)
        ->and($secondFailure->classification)->toBe($firstFailure->classification)
        ->and($adapter->instructionCalls)->toBe($instructionCalls)
        ->and(MachineSale::query()->count())->toBe(1)
        ->and(Voucher::query()->count())->toBe(1)
        ->and(PaymentAttempt::query()->count())->toBe(1)
        ->and(MachineSaleAuthorizationOutbox::query()->count())->toBe(0);

    expect(fn () => app(RecordMachineSaleDispensingResult::class)->handle($sale, true))
        ->toThrow(LogicException::class);
});

it('fails closed when replayed provider content no longer matches the policy snapshot', function (): void {
    Queue::fake();
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(), 'oauth_client_id' => 'machine-sale-tamper', 'name' => 'JL500 tamper client',
        'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(), 'environment' => 'sandbox',
        'status' => PartnerApiClientStatus::Active, 'scopes' => ['pay-codes:issue'], 'mandate' => ['machine_display_channel' => 'jetinno-jl500'], 'activated_at' => now(),
    ]);
    $request = new CreateMachineSaleData('sandbox', 'JL500-TAMPER', 'ORDER-1', 'MERCHANT-1', 'LATTE', 'Latte', 1_000, 'PHP', 'JL500 · Latte', 'jetinno-sandbox', null);
    app(CreateMachineSale::class)->handle($client, $request);

    $sale = MachineSale::query()->sole();
    $attempt = $sale->paymentAttempt;
    $instructions = $attempt->instructions_ciphertext;
    data_set($instructions, 'qr_code.display_content.value', 'tampered-provider-content');
    PaymentAttempt::withoutEvents(fn () => $attempt->forceFill(['instructions_ciphertext' => $instructions])->save());
    $instructionCalls = app(FakeFundingProviderAdapter::class)->instructionCalls;

    $failure = null;
    try {
        app(CreateMachineSale::class)->handle($client, $request);
    } catch (MachineSaleQrPolicyRejected $exception) {
        $failure = $exception;
    }

    expect($failure)->toBeInstanceOf(MachineSaleQrPolicyRejected::class)
        ->and($failure->classification)->toBe('stored_display_content_hash_mismatch')
        ->and(app(FakeFundingProviderAdapter::class)->instructionCalls)->toBe($instructionCalls)
        ->and(MachineSale::query()->count())->toBe(1)
        ->and(PaymentAttempt::query()->count())->toBe(1)
        ->and(MachineSaleAuthorizationOutbox::query()->count())->toBe(0);
});

it('records distinct safe policy rejection evidence for each incompatible provider result', function (): void {
    Queue::fake();
    $adapter = app(FakeFundingProviderAdapter::class);
    $cases = [
        ['name' => 'missing', 'format' => null, 'value' => null, 'providerGenerated' => null, 'classification' => 'missing_display_content'],
        ['name' => 'unsupported', 'format' => FundingQrDisplayContentFormat::ProviderPayload, 'value' => 'provider-value', 'providerGenerated' => true, 'classification' => 'unsupported_display_format'],
        ['name' => 'not-provider-generated', 'format' => FundingQrDisplayContentFormat::EmvPayload, 'value' => '000201010212', 'providerGenerated' => false, 'classification' => 'display_content_not_provider_generated'],
        ['name' => 'over-limit', 'format' => FundingQrDisplayContentFormat::EmvPayload, 'value' => '000201010212', 'providerGenerated' => true, 'classification' => 'display_content_too_long'],
    ];

    foreach ($cases as $case) {
        config()->set('x-change.machine_sales.display_policies.jetinno-jl500.maximum_content_length', $case['name'] === 'over-limit' ? 5 : 256);
        $adapter->instructions = new FundingInstructionsData(
            provider: 'netbank', providerReference: 'provider-'.$case['name'], amountMinor: 1_000, currency: 'PHP', fundingAddress: '915001234567890123456',
            qrCode: new FundingQrCodeData(
                mimeType: 'image/png', base64Payload: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/lDoLpwAAAABJRU5ErkJggg==', qrMode: 'dynamic', transactionType: 'p2m', embeddedAmount: true,
                providerGenerated: true,
                displayContent: $case['format'] === null ? null : new FundingQrDisplayContentData(
                    format: $case['format'], value: $case['value'], providerGenerated: $case['providerGenerated'],
                ),
            ),
        );
        $issuer = actingAsTestUser();
        $client = PartnerApiClient::query()->create([
            'reference' => (string) str()->ulid(), 'oauth_client_id' => 'machine-sale-'.$case['name'], 'name' => 'JL500 '.$case['name'],
            'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(), 'environment' => 'sandbox',
            'status' => PartnerApiClientStatus::Active, 'scopes' => ['pay-codes:issue'], 'mandate' => ['machine_display_channel' => 'jetinno-jl500'], 'activated_at' => now(),
        ]);
        $request = new CreateMachineSaleData('sandbox', 'JL500-'.strtoupper($case['name']), 'ORDER-1', 'MERCHANT-1', 'LATTE', 'Latte', 1_000, 'PHP', 'JL500 · Latte', 'jetinno-sandbox', null);

        expect(fn () => app(CreateMachineSale::class)->handle($client, $request))
            ->toThrow(MachineSaleQrPolicyRejected::class);

        $sale = MachineSale::query()->where('device_no', $request->deviceNo)->sole();
        $policy = data_get($sale->metadata, 'machine_display_policy');
        expect(data_get($policy, 'failure.classification'))->toBe($case['classification'])
            ->and(array_key_exists('resolved_format', $policy))->toBeTrue()
            ->and(array_key_exists('provider_generated', $policy))->toBeTrue()
            ->and(array_key_exists('content_hash', $policy))->toBeTrue()
            ->and(data_get($policy, 'resolved_at'))->not->toBeNull()
            ->and(json_encode($sale->metadata))->not->toContain('000201010212');
    }
});

it('uses the reference-aware delivery only when explicitly bound and falls back to legacy delivery', function (): void {
    Queue::fake();
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(), 'oauth_client_id' => 'machine-sale-delivery', 'name' => 'JL500 delivery client',
        'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(), 'environment' => 'sandbox',
        'status' => PartnerApiClientStatus::Active, 'scopes' => ['pay-codes:issue'], 'mandate' => ['machine_display_channel' => 'jetinno-jl500'], 'activated_at' => now(),
    ]);
    $request = new CreateMachineSaleData('sandbox', 'JL500-DELIVERY', 'ORDER-1', 'MERCHANT-1', 'LATTE', 'Latte', 1_000, 'PHP', 'JL500 · Latte', 'jetinno-sandbox', null);
    $sale = tap(app(CreateMachineSale::class)->handle($client, $request), fn () => null);
    $model = MachineSale::query()->sole();
    app(QueueMachineSaleAuthorization::class)->handle($model->paymentAttempt);
    $outbox = MachineSaleAuthorizationOutbox::query()->sole();
    $received = null;
    $this->app->instance(MachineSaleAuthorizationDeliveryWithReferenceContract::class, new class implements MachineSaleAuthorizationDeliveryWithReferenceContract
    {
        public function deliver(MachineSaleAuthorizationDeliveryData $delivery): void
        {
            throw new RuntimeException('temporary transport outage');
        }
    });
    expect(fn () => (new DeliverMachineSaleAuthorizationJob($outbox->getKey()))->handle(app(MachineSaleAuthorizationDeliveryContract::class)))
        ->toThrow(RuntimeException::class);

    $attemptedReference = $outbox->refresh()->reference;
    $received = null;
    $this->app->instance(MachineSaleAuthorizationDeliveryWithReferenceContract::class, new class($received) implements MachineSaleAuthorizationDeliveryWithReferenceContract
    {
        public function __construct(private mixed &$received) {}

        public function deliver(MachineSaleAuthorizationDeliveryData $delivery): void
        {
            $this->received = $delivery->deliveryReference;
        }
    });
    (new DeliverMachineSaleAuthorizationJob($outbox->getKey()))->handle(app(MachineSaleAuthorizationDeliveryContract::class));
    expect($received)->toBe($attemptedReference)
        ->and(MachineSaleAuthorizationOutbox::query()->count())->toBe(1)
        ->and($outbox->refresh()->attempts)->toBe(2)
        ->and($outbox->delivered_at)->not->toBeNull();
});
