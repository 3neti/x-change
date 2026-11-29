<?php

declare(strict_types=1);

use LBHurtado\XChange\Actions\MachineSale\CreateMachineSale;
use LBHurtado\XChange\Data\MachineSale\CreateMachineSaleData;
use LBHurtado\XChange\Enums\MachineSaleStatus;
use LBHurtado\XChange\Enums\PartnerApiClientStatus;
use LBHurtado\XChange\Jobs\Payment\VerifyPaymentAttemptJob;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Models\PartnerApiClient;
use LBHurtado\XChange\Services\Commercial\ProvisionCommercialBaselines;
use LBHurtado\XChange\Services\Funding\FundingProviderAdapterRegistry;
use LBHurtado\XChange\Tests\Fakes\FakeFundingProviderAdapter;
use LBHurtado\XChange\Tests\Fakes\User;
use Illuminate\Support\Facades\Queue;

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

it('issues one payable Pay Code and one provider QR for an idempotent machine sale', function (): void {
    Queue::fake();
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
        'mandate' => [],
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
        ->and($sale->payment_attempt_id)->not->toBeNull();

    Queue::assertPushed(VerifyPaymentAttemptJob::class, 1);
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
        'mandate' => [],
        'activated_at' => now(),
    ]);
    $request = new CreateMachineSaleData('sandbox', 'JL500-1', 'ORDER-1', 'MERCHANT-1', 'LATTE', 'Latte', 12_500, 'PHP', 'JL500 · Latte', 'jetinno-sandbox', null);

    app(CreateMachineSale::class)->handle($client, $request);

    expect(fn () => app(CreateMachineSale::class)->handle($client, new CreateMachineSaleData(
        'sandbox', 'JL500-1', 'ORDER-1', 'MERCHANT-1', 'LATTE', 'Latte', 12_600, 'PHP', 'JL500 · Latte', 'jetinno-sandbox', null,
    )))->toThrow(LogicException::class);
});
