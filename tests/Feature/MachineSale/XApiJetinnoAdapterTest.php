<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use LBHurtado\EmiCore\Contracts\FundingQrCodeDecoder;
use LBHurtado\EmiCore\Data\Funding\FundingInstructionsData;
use LBHurtado\EmiCore\Data\Funding\FundingQrCodeData;
use LBHurtado\EmiCore\Data\Funding\FundingQrDecodeResultData;
use LBHurtado\EmiCore\Data\Funding\ProviderFundingObservationData;
use LBHurtado\EmiCore\Exceptions\ProviderFundingNotObserved;
use LBHurtado\XApi\ConnectionResolver;
use LBHurtado\XApi\Contracts\AuthorizationDelivery;
use LBHurtado\XApi\Contracts\DeviceRegistry;
use LBHurtado\XApi\Contracts\Driver;
use LBHurtado\XApi\Data\RegisteredDevice;
use LBHurtado\XApi\DriverRegistry;
use LBHurtado\XApi\Registry\MachineConnections;
use LBHurtado\XApi\XApiServiceProvider;
use LBHurtado\XApiJetinno\Contracts\MachineSales;
use LBHurtado\XApiJetinno\JetinnoServiceProvider;
use LBHurtado\XApiJetinno\JetinnoSignatureService;
use LBHurtado\XApiJetinno\QrCodePayload;
use LBHurtado\XChange\Actions\MachineSale\CreateMachineSale;
use LBHurtado\XChange\Actions\MachineSale\RecordMachineSaleDispensingResult;
use LBHurtado\XChange\Actions\MachineSale\RequestMachineSaleRefundReview;
use LBHurtado\XChange\Actions\Payment\VerifyPaymentAttempt;
use LBHurtado\XChange\Contracts\MachineSaleAuthorizationDeliveryContract;
use LBHurtado\XChange\Enums\MachineSaleStatus;
use LBHurtado\XChange\Enums\PartnerApiClientStatus;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Http\Controllers\PartnerApi\CheckPartnerMachineSalePaymentController;
use LBHurtado\XChange\Integrations\XApi\JetinnoMachineSales;
use LBHurtado\XChange\Jobs\MachineSale\DeliverMachineSaleAuthorizationJob;
use LBHurtado\XChange\Jobs\Payment\VerifyPaymentAttemptJob;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Models\MachineSaleAuthorizationOutbox;
use LBHurtado\XChange\Models\PartnerApiClient;
use LBHurtado\XChange\Models\VoucherCollection;
use LBHurtado\XChange\Services\Commercial\ProvisionCommercialBaselines;
use LBHurtado\XChange\Services\Funding\FundingProviderAdapterRegistry;
use LBHurtado\XChange\Services\MachineSale\MachineDisplayPolicyResolver;
use LBHurtado\XChange\Services\PartnerApi\PartnerApiRequestContext;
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
    config()->set('jetinno.environment', 'sandbox');
    config()->set('jetinno.connection', 'machine-a');
    config()->set('jetinno.allowed_notify_hosts', ['jetinno.test']);
    $catalog = config('x-commerce.catalogs.pay_code');
    $catalog['version'] = 901;
    $catalog['items']['voucher_type.payable']['unit_price_minor'] = 0;
    config()->set('x-commerce.catalogs.pay_code', $catalog);
    app(ProvisionCommercialBaselines::class)->provision('commissioning-manifest:machine-sale');
    $this->app->instance(FakeFundingProviderAdapter::class, new FakeFundingProviderAdapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);
});

it('creates and reuses the same sale with its frozen connection through the adapter', function (): void {
    Queue::fake();
    config()->set('jetinno.environment', 'test');
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(), 'oauth_client_id' => 'adapter-client', 'name' => 'Adapter',
        'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(),
        'environment' => 'sandbox', 'status' => PartnerApiClientStatus::Active,
        'scopes' => ['pay-codes:issue'], 'mandate' => ['machine_display_channel' => 'jetinno-jl500'], 'activated_at' => now(),
    ]);
    $registry = new class((string) $client->getKey()) implements DeviceRegistry
    {
        public function __construct(private string $clientId) {}

        public function findActive(string $environment, string $deviceNo): ?RegisteredDevice
        {
            return new RegisteredDevice('device', 'test', 'merchant', $this->clientId);
        }
    };
    $adapter = new JetinnoMachineSales($registry, app(CreateMachineSale::class), app(RecordMachineSaleDispensingResult::class), app(RequestMachineSaleRefundReview::class), app(MachineDisplayPolicyResolver::class));
    $payload = QrCodePayload::fromArray(['deviceNo' => 'device', 'merchantNo' => 'merchant', 'productId' => 'latte', 'productName' => 'Latte', 'orderNo' => 'order', 'orderAmount' => '12500', 'notifyUrl' => 'https://jetinno.test/notify']);
    $first = $adapter->issue($payload);
    $second = $adapter->issue($payload);
    expect($second->qrContent)->toBe($first->qrContent)
        ->and(MachineSale::query()->count())->toBe(1)
        ->and(data_get(MachineSale::query()->sole()->metadata, 'x_api_connection'))->toBe('machine-a');
    $sale = MachineSale::query()->sole();
    expect($sale->product_id)->toBe('latte')
        ->and($sale->product_name)->toBe('Latte')
        ->and($sale->amount_minor)->toBe(12_500);
    $attempt = $sale->paymentAttempt;
    $provider = app(FakeFundingProviderAdapter::class);
    $provider->fundingVerificationResolver = fn () => throw new ProviderFundingNotObserved;
    $context = app(PartnerApiRequestContext::class);
    $context->setClient($client);
    $check = app(CheckPartnerMachineSalePaymentController::class);
    $firstCheck = app()->call($check, ['device' => 'device', 'order' => 'order']);
    expect($firstCheck->getData(true)['data']['state'])->toBe('awaiting_payment');
    expect($sale->fresh()->status)->toBe(MachineSaleStatus::AwaitingPayment);
    $provider->fundingVerificationResolver = null;
    $provider->fundingObservation = new ProviderFundingObservationData(
        provider: $attempt->provider_code, providerTransactionId: 'jetinno-fixture-payment',
        grossAmountMinor: $attempt->expected_amount_minor, feeAmountMinor: 0, netAmountMinor: $attempt->expected_amount_minor,
        currency: $attempt->currency, providerStatus: 'settled', verificationSource: 'fixture',
        payloadHash: hash('sha256', 'jetinno-fixture-payment'),
        fundingAddress: 'sha256:'.hash('sha256', (string) $attempt->funding_address_ciphertext),
        occurredAt: now()->toDateTimeImmutable(), settledAt: now()->toDateTimeImmutable(), metadata: ['destination_verified' => true],
    );
    $paidCheck = app()->call($check, ['device' => 'device', 'order' => 'order']);
    $repeatedCheck = app()->call($check, ['device' => 'device', 'order' => 'order']);
    expect($paidCheck->getData(true)['data']['state'])->toBe('settled')
        ->and($repeatedCheck->getData(true)['data']['state'])->toBe('settled');
    expect(VoucherCollection::query()->count())->toBe(1)
        ->and($sale->fresh()->status)->toBe(MachineSaleStatus::PaymentConfirmed);
    $outbox = MachineSaleAuthorizationOutbox::query()->sole();
    $calls = 0;
    $driver = new class($calls) implements AuthorizationDelivery, Driver
    {
        public function __construct(private int &$calls) {}

        public function key(): string
        {
            return 'jetinno';
        }

        public function deliver(string $deviceNo, string $orderNo, array $metadata, array $connection = []): void
        {
            $this->calls++;
        }
    };
    $registry = new DriverRegistry;
    $registry->register($driver);
    app()->instance(ConnectionResolver::class, new ConnectionResolver($registry));
    config()->set('x-api.default', 'different-connection');
    config()->set('x-api.connections.machine-a', ['enabled' => true, 'driver' => 'jetinno']);
    $wrongDriver = new class implements AuthorizationDelivery, Driver
    {
        public function key(): string
        {
            return 'other-vendor';
        }

        public function deliver(string $deviceNo, string $orderNo, array $metadata, array $connection = []): void
        {
            throw new RuntimeException('Wrong driver was invoked.');
        }
    };
    $registry->register($wrongDriver);
    $job = new DeliverMachineSaleAuthorizationJob($outbox->getKey());
    $fallback = app(MachineSaleAuthorizationDeliveryContract::class);
    config()->set('x-api.connections.machine-a.driver', 'other-vendor');
    expect(fn () => $job->handle($fallback))->toThrow(RuntimeException::class, 'no longer matches');
    config()->set('x-api.connections.machine-a.driver', 'jetinno');
    $job->handle($fallback);
    $job->handle($fallback);
    expect($calls)->toBe(1)
        ->and($sale->refresh()->status)->toBe(MachineSaleStatus::AuthorizationDelivered);
    expect(fn () => $adapter->recordDispensingResult('device', 'order', true, ['isFinish' => 'SUCCESS', 'productId' => 'other', 'orderAmount' => '12500']))->toThrow(DomainException::class, 'does not match');
    expect($sale->refresh()->status)->toBe(MachineSaleStatus::AuthorizationDelivered);
    $adapter->recordDispensingResult('device', 'order', true, ['isFinish' => 'SUCCESS', 'productId' => 'latte', 'orderAmount' => '12500']);
    expect($sale->refresh()->status)->toBe(MachineSaleStatus::Dispensed);
});

it('handles the signed HTTP journey and retries an unsuccessful payment authorization', function (bool $cloudQr): void {
    Queue::fake();
    Http::preventStrayRequests();
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(), 'oauth_client_id' => 'jetinno-http-client', 'name' => 'Jetinno fixture',
        'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(),
        'environment' => 'sandbox', 'status' => PartnerApiClientStatus::Active,
        'scopes' => ['pay-codes:issue'], 'mandate' => ['machine_display_channel' => $cloudQr ? 'jetinno-cloud-175' : 'jetinno-jl500'], 'activated_at' => now(),
    ]);
    if ($cloudQr) {
        config()->set('jetinno.max_qr_content_length', 175);
        app(FakeFundingProviderAdapter::class)->instructions = new FundingInstructionsData(
            provider: 'netbank', providerReference: 'cloud-qr', amountMinor: 12500, currency: 'PHP', fundingAddress: '9150012345678901',
            qrCode: new FundingQrCodeData(mimeType: 'image/png', base64Payload: 'fixture-image', qrMode: 'dynamic', transactionType: 'p2m', embeddedAmount: true, providerGenerated: true),
        );
        $decoder = Mockery::mock(FundingQrCodeDecoder::class);
        $decoder->shouldReceive('decode')->twice()->andReturn(new FundingQrDecodeResultData(str_repeat('X', 175), [
            'amount' => ['num' => '12500', 'cur' => 'PHP'], 'destination_account' => '9150012345678901', 'qr_type' => 'Dynamic', 'qr_transaction_type' => 'P2M',
        ]));
        app()->instance('fixture.http-machine-qr-decoder', $decoder);
        config()->set('x-change.machine_sales.qr_decoders.netbank', 'fixture.http-machine-qr-decoder');
    }
    config()->set('jetinno.enabled', true);
    config()->set('jetinno.username', 'incoming-user');
    config()->set('jetinno.api_key', 'incoming-key');
    config()->set('jetinno.authorization_status_field', 'status');
    config()->set('jetinno.authorization_success_value', 'PAYSUCCESS');
    config()->set('x-api.connections.machine-a', [
        'enabled' => true, 'driver' => 'jetinno', 'username' => 'callback-user', 'api_key' => 'callback-key',
        'allowed_notify_hosts' => ['jetinno.test'],
    ]);
    $this->app->register(XApiServiceProvider::class);
    $this->app->register(JetinnoServiceProvider::class);
    foreach ([
        'x_api_machines' => '2026_12_08_000001_create_x_api_registry_tables.php',
        'x_api_machine_connections' => '2026_12_13_000001_create_x_api_machine_connections.php',
    ] as $table => $file) {
        if (! Schema::hasTable($table)) {
            $migration = require InstalledVersions::getInstallPath('3neti/x-api').'/database/migrations/'.$file;
            $migration->up();
        }
    }
    $merchant = DB::table('x_api_merchants')->insertGetId([
        'merchant_number' => 'merchant', 'name' => 'Fixture merchant',
    ]);
    $connections = app(MachineConnections::class);
    $ownerType = $issuer->getMorphClass();
    $ownerId = (string) $issuer->getKey();
    $clientId = (string) $client->getKey();
    $connection = $connections->create($ownerType, $ownerId, 'Fixture connection', 'jetinno', 'sandbox');
    expect($connections->commission($ownerType, $ownerId, $connection, $clientId, $merchant, 'machine-a'))->toBeTrue()
        ->and($connections->addDevice($ownerType, $ownerId, $connection, $clientId, 'machine-a', 'device', 'Fixture device'))->toBeTrue();
    $this->app->bind(MachineSales::class, JetinnoMachineSales::class);
    $signature = app(JetinnoSignatureService::class);
    $envelope = function (array $body) use ($signature): array {
        $data = $body;
        $time = now('Asia/Manila')->format('YmdHis');
        $fields = array_values(array_diff(array_keys($data), ['merchantNo', 'payType', 'attach']));

        return ['username' => 'incoming-user', 'time' => $time, 'data' => $data, 'sign' => $signature->sign('incoming-user', $time, $data, signedFields: $fields)];
    };
    $request = $envelope(['deviceNo' => 'device', 'productId' => 'latte', 'productName' => 'Latte', 'orderNo' => 'order', 'orderAmount' => '12500', 'notifyUrl' => 'https://jetinno.test/notify']);
    $first = $this->postJson('/jetinno/getQrCode', $request)->assertOk()->assertJsonPath('returnCode', 'SUCCESS');
    $this->withHeader('X-Inertia', 'true')->get(route('x-change.cockpit.machines.index'))
        ->assertOk()
        ->assertJsonPath('props.devices.0.last_request.status', 'QR generated')
        ->assertJsonPath('props.devices.0.last_request.order_reference', 'order');
    if ($cloudQr) {
        expect($first->json('data.qrCode'))->toHaveLength(175);
    }
    $this->postJson('/jetinno/getQrCode', $request)->assertOk()->assertJsonPath('data.qrCode', $first->json('data.qrCode'));
    $sale = MachineSale::query()->sole();
    $attempt = $sale->paymentAttempt;
    $provider = app(FakeFundingProviderAdapter::class);
    $provider->fundingVerificationResolver = fn () => throw new ProviderFundingNotObserved;
    $verify = app(VerifyPaymentAttempt::class);
    $fastJob = new VerifyPaymentAttemptJob((int) $attempt->getKey(), 'netbank', PaymentVerificationTrigger::MachineFast);
    $fastJob->handle($verify);
    expect(MachineSaleAuthorizationOutbox::query()->count())->toBe(0);
    $provider->fundingVerificationResolver = null;
    $provider->fundingObservation = new ProviderFundingObservationData(
        provider: $attempt->provider_code, providerTransactionId: 'jetinno-http-fixture',
        grossAmountMinor: $attempt->expected_amount_minor, feeAmountMinor: 0, netAmountMinor: $attempt->expected_amount_minor,
        currency: $attempt->currency, providerStatus: 'settled', verificationSource: 'fixture',
        payloadHash: hash('sha256', 'jetinno-http-fixture'),
        fundingAddress: 'sha256:'.hash('sha256', (string) $attempt->funding_address_ciphertext),
        occurredAt: now()->toDateTimeImmutable(), settledAt: now()->toDateTimeImmutable(), metadata: ['destination_verified' => true],
    );
    $fastJob->handle($verify);
    $verify->handle($attempt->fresh(), PaymentVerificationTrigger::Schedule);
    expect(VoucherCollection::query()->count())->toBe(1)
        ->and($sale->fresh()->status)->toBe(MachineSaleStatus::PaymentConfirmed)
        ->and($attempt->events()->where('event_type', 'provider_payment_verified')->where('trigger', 'machine_fast')->exists())->toBeTrue();
    Http::fake(['https://jetinno.test/notify' => Http::sequence()->push([], 503)->push(['returnCode' => 'SUCCESS', 'msg' => 'OK'], 200)]);
    $outbox = MachineSaleAuthorizationOutbox::query()->sole();
    $job = new DeliverMachineSaleAuthorizationJob($outbox->getKey());
    $fallback = app(MachineSaleAuthorizationDeliveryContract::class);
    try {
        $job->handle($fallback);
        $this->fail('The first callback should fail.');
    } catch (RequestException) {
        expect($outbox->fresh()->delivered_at)->toBeNull();
    }
    $job->handle($fallback);
    $job->handle($fallback);
    Http::assertSentCount(2);
    expect($sale->fresh()->status)->toBe(MachineSaleStatus::AuthorizationDelivered);
    $this->postJson('/jetinno/productdone', $envelope(['deviceNo' => 'device', 'productId' => 'latte', 'orderNo' => 'order', 'orderAmount' => '12500', 'isFinish' => 'SUCCESS']))
        ->assertOk()->assertJsonPath('returnCode', 'SUCCESS');
    expect($sale->fresh()->status)->toBe(MachineSaleStatus::Dispensed);
})->with([false, true]);

it('rejects a machine linked to a client from another environment before issuing', function (string $machineEnvironment, string $clientEnvironment): void {
    Queue::fake();
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(), 'oauth_client_id' => 'wrong-environment-client', 'name' => 'Wrong environment',
        'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(),
        'environment' => $clientEnvironment, 'status' => PartnerApiClientStatus::Active,
        'scopes' => ['pay-codes:issue'], 'mandate' => ['machine_display_channel' => 'jetinno-jl500'], 'activated_at' => now(),
    ]);
    config()->set('jetinno.environment', $machineEnvironment);
    $registry = new class((string) $client->getKey()) implements DeviceRegistry
    {
        public function __construct(private string $clientId) {}

        public function findActive(string $environment, string $deviceNo): ?RegisteredDevice
        {
            return new RegisteredDevice('device', $environment, 'merchant', $this->clientId);
        }
    };
    $adapter = new JetinnoMachineSales($registry, app(CreateMachineSale::class), app(RecordMachineSaleDispensingResult::class), app(RequestMachineSaleRefundReview::class), app(MachineDisplayPolicyResolver::class));
    $payload = QrCodePayload::fromArray(['deviceNo' => 'device', 'merchantNo' => 'merchant', 'productId' => 'latte', 'productName' => 'Latte', 'orderNo' => 'order', 'orderAmount' => '12500', 'notifyUrl' => 'https://jetinno.test/notify']);
    expect(fn () => $adapter->issue($payload))->toThrow(DomainException::class, 'same environment');
    expect(MachineSale::query()->count())->toBe(0);
    $this->assertDatabaseHas('x_change_machine_request_statuses', [
        'partner_api_client_id' => $client->getKey(),
        'device_id' => 'device',
        'order_reference' => 'order',
        'outcome' => 'rejected',
    ]);
})->with([['test', 'production'], ['production', 'sandbox']]);

it('rejects an overlong display policy before creating a sale', function (): void {
    Queue::fake();
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(), 'oauth_client_id' => 'oversize-policy-client', 'name' => 'Oversize policy',
        'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(),
        'environment' => 'sandbox', 'status' => PartnerApiClientStatus::Active,
        'scopes' => ['pay-codes:issue'], 'mandate' => ['machine_display_channel' => 'jetinno-jl500'], 'activated_at' => now(),
    ]);
    config()->set('x-change.machine_sales.display_policies.jetinno-jl500.maximum_content_length', 256);
    $registry = new class((string) $client->getKey()) implements DeviceRegistry
    {
        public function __construct(private string $clientId) {}

        public function findActive(string $environment, string $deviceNo): ?RegisteredDevice
        {
            return new RegisteredDevice('device', $environment, 'merchant', $this->clientId);
        }
    };
    $adapter = new JetinnoMachineSales($registry, app(CreateMachineSale::class), app(RecordMachineSaleDispensingResult::class), app(RequestMachineSaleRefundReview::class), app(MachineDisplayPolicyResolver::class));
    $payload = QrCodePayload::fromArray(['deviceNo' => 'device', 'productId' => 'latte', 'productName' => 'Latte', 'orderNo' => 'order', 'orderAmount' => '12500', 'notifyUrl' => 'https://jetinno.test/notify']);
    expect(fn () => $adapter->issue($payload))->toThrow(DomainException::class, 'length limit');
    expect(MachineSale::query()->count())->toBe(0);
});
