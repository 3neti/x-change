<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use LBHurtado\EmiCore\Data\Funding\ProviderFundingObservationData;
use LBHurtado\EmiCore\Exceptions\ProviderFundingNotObserved;
use LBHurtado\XChange\Models\VoucherCollection;
use LBHurtado\XApi\ConnectionResolver;
use LBHurtado\XApi\Contracts\AuthorizationDelivery;
use LBHurtado\XApi\Contracts\Driver;
use LBHurtado\XApi\Contracts\MachineRegistry;
use LBHurtado\XApi\Data\MachineProduct;
use LBHurtado\XApi\DriverRegistry;
use LBHurtado\XApiJetinno\QrCodePayload;
use LBHurtado\XChange\Actions\MachineSale\CreateMachineSale;
use LBHurtado\XChange\Actions\MachineSale\RecordMachineSaleDispensingResult;
use LBHurtado\XChange\Actions\MachineSale\RequestMachineSaleRefundReview;
use LBHurtado\XChange\Actions\Payment\VerifyPaymentAttempt;
use LBHurtado\XChange\Contracts\MachineSaleAuthorizationDeliveryContract;
use LBHurtado\XChange\Enums\MachineSaleStatus;
use LBHurtado\XChange\Enums\PartnerApiClientStatus;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Integrations\XApi\JetinnoMachineSales;
use LBHurtado\XChange\Jobs\MachineSale\DeliverMachineSaleAuthorizationJob;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Models\MachineSaleAuthorizationOutbox;
use LBHurtado\XChange\Models\PartnerApiClient;
use LBHurtado\XChange\Services\Commercial\ProvisionCommercialBaselines;
use LBHurtado\XChange\Services\Funding\FundingProviderAdapterRegistry;
use LBHurtado\XChange\Tests\Fakes\FakeFundingProviderAdapter;
use LBHurtado\XChange\Tests\Fakes\User;

beforeEach(function (): void {
    if (! interface_exists(MachineRegistry::class) || ! class_exists(QrCodePayload::class)) {
        $this->markTestSkipped('x-api and the Jetinno driver are required for this integration test.');
    }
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
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) str()->ulid(), 'oauth_client_id' => 'adapter-client', 'name' => 'Adapter',
        'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(),
        'environment' => 'sandbox', 'status' => PartnerApiClientStatus::Active,
        'scopes' => ['pay-codes:issue'], 'mandate' => ['machine_display_channel' => 'jetinno-jl500'], 'activated_at' => now(),
    ]);
    $registry = new class((string) $client->getKey()) implements MachineRegistry
    {
        public function __construct(private string $clientId) {}

        public function findProduct(string $environment, string $deviceNo, string $productId): ?MachineProduct
        {
            return new MachineProduct('device', 'sandbox', 'merchant', 'latte', 'Latte', 12500, $this->clientId);
        }
    };
    $adapter = new JetinnoMachineSales($registry, app(CreateMachineSale::class), app(RecordMachineSaleDispensingResult::class), app(RequestMachineSaleRefundReview::class));
    $payload = QrCodePayload::fromArray(['deviceNo' => 'device', 'merchantNo' => 'merchant', 'productId' => 'latte', 'productName' => 'Latte', 'orderNo' => 'order', 'orderAmount' => '125.00', 'notifyUrl' => 'https://jetinno.test/notify']);
    $first = $adapter->issue($payload);
    $second = $adapter->issue($payload);
    expect($second->qrContent)->toBe($first->qrContent)
        ->and(MachineSale::query()->count())->toBe(1)
        ->and(data_get(MachineSale::query()->sole()->metadata, 'x_api_connection'))->toBe('machine-a');
    $sale = MachineSale::query()->sole();
    $attempt = $sale->paymentAttempt;
    $provider = app(FakeFundingProviderAdapter::class);
    $provider->fundingVerificationResolver = fn () => throw new ProviderFundingNotObserved;
    $verify = app(VerifyPaymentAttempt::class);
    $verify->handle($attempt, PaymentVerificationTrigger::Schedule);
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
    $verify->handle($attempt->fresh(), PaymentVerificationTrigger::Schedule);
    $verify->handle($attempt->fresh(), PaymentVerificationTrigger::Schedule);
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
    $job = new DeliverMachineSaleAuthorizationJob($outbox->getKey());
    $fallback = app(MachineSaleAuthorizationDeliveryContract::class);
    $job->handle($fallback);
    $job->handle($fallback);
    expect($calls)->toBe(1)
        ->and($sale->refresh()->status)->toBe(MachineSaleStatus::AuthorizationDelivered);
    $adapter->recordDispensingResult('device', 'order', true, ['result' => 'SUCCESS']);
    expect($sale->refresh()->status)->toBe(MachineSaleStatus::Dispensed);
});
