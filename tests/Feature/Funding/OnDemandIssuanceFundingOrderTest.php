<?php

declare(strict_types=1);

use Bavix\Wallet\Exceptions\InsufficientFunds;
use Bavix\Wallet\Models\Wallet;
use GuzzleHttp\Psr7\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use LBHurtado\EmiCore\Actions\Funding\RecordProviderFundingObservation;
use LBHurtado\EmiCore\Data\Funding\FundingDestinationData;
use LBHurtado\EmiCore\Data\Funding\ProviderFundingObservationData;
use LBHurtado\EmiCore\Exceptions\ProviderFundingNotObserved;
use LBHurtado\EmiCore\Models\ProviderFundingObservation;
use LBHurtado\PaymentGateway\Exceptions\NetbankFundingRequestFailed;
use LBHurtado\PaymentGateway\Funding\NetbankFundingApiClient;
use LBHurtado\PaymentGateway\Funding\NetbankFundingProviderAdapter;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryHoldOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryHoldPlacementData;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose;
use LBHurtado\Wallet\Treasury\Models\TreasuryAllocation;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;
use LBHurtado\XChange\Actions\Funding\ApproveFundingReconciliation;
use LBHurtado\XChange\Actions\Funding\AssessIssuanceFundingAttribution;
use LBHurtado\XChange\Actions\Funding\AssessPaidOnDemandIssuanceRecovery;
use LBHurtado\XChange\Actions\Funding\CancelPaidCockpitIssuanceToClientFunds;
use LBHurtado\XChange\Actions\Funding\ClaimFundingEvidence;
use LBHurtado\XChange\Actions\Funding\ClassifyOnDemandIssuanceFundingMismatch;
use LBHurtado\XChange\Actions\Funding\ExecutePaidOnDemandIssuanceRecovery;
use LBHurtado\XChange\Actions\Funding\ExpireOnDemandIssuanceFundingOrder;
use LBHurtado\XChange\Actions\Funding\LockIssuanceFundingAttribution;
use LBHurtado\XChange\Actions\Funding\OpenFundingSuspenseCase;
use LBHurtado\XChange\Actions\Funding\PrepareOnDemandPayCodeIssuance;
use LBHurtado\XChange\Actions\Funding\RequestFundingReconciliation;
use LBHurtado\XChange\Actions\Funding\RequestOnDemandPayCodeIssuanceRetry;
use LBHurtado\XChange\Actions\Funding\ReserveOnDemandIssuanceAmountLease;
use LBHurtado\XChange\Actions\Funding\RetryOnDemandFundingInstructions;
use LBHurtado\XChange\Actions\Funding\ReverseSettledFundingIntent;
use LBHurtado\XChange\Actions\Funding\SettleVerifiedFundingIntent;
use LBHurtado\XChange\Actions\Funding\TransitionPayCodeIssuanceFundingOrder;
use LBHurtado\XChange\Actions\Funding\VerifyFundingIntent;
use LBHurtado\XChange\Actions\PartnerApi\CreatePartnerApiClient;
use LBHurtado\XChange\Actions\PayCode\GeneratePayCode;
use LBHurtado\XChange\Contracts\AccountBalanceReadModelContract;
use LBHurtado\XChange\Contracts\TreasuryAccountPortfolioProvisioningContract;
use LBHurtado\XChange\Contracts\VerifiedTreasuryFundingAllocationContract;
use LBHurtado\XChange\Data\DebitData;
use LBHurtado\XChange\Data\Funding\FundingIntentVerificationData;
use LBHurtado\XChange\Data\IssuerData;
use LBHurtado\XChange\Data\PayCode\GeneratePayCodeResultData;
use LBHurtado\XChange\Data\PayCodeLinksData;
use LBHurtado\XChange\Data\PricingEstimateData;
use LBHurtado\XChange\Enums\FundingIntentPurpose;
use LBHurtado\XChange\Enums\FundingIntentStatus;
use LBHurtado\XChange\Enums\FundingReconciliationAction;
use LBHurtado\XChange\Enums\FundingVerificationTrigger;
use LBHurtado\XChange\Enums\OnDemandIssuanceFundingBasis;
use LBHurtado\XChange\Enums\PayCodeIssuanceFundingOrderStatus;
use LBHurtado\XChange\Exceptions\FundingEvidenceAlreadyClaimed;
use LBHurtado\XChange\Exceptions\FundingIntentConflict;
use LBHurtado\XChange\Exceptions\FundingSettlementDenied;
use LBHurtado\XChange\Exceptions\OnDemandFundingInstructionsUnavailable;
use LBHurtado\XChange\Exceptions\PayCodeIssuanceFailed;
use LBHurtado\XChange\Jobs\Funding\ResumeOnDemandPayCodeIssuanceJob;
use LBHurtado\XChange\Jobs\Funding\VerifyFundingIntentJob;
use LBHurtado\XChange\Models\FundingEvidenceClaim;
use LBHurtado\XChange\Models\FundingEvidenceClaimSupersession;
use LBHurtado\XChange\Models\FundingIntent;
use LBHurtado\XChange\Models\FundingSettlement;
use LBHurtado\XChange\Models\FundingSuspenseCase;
use LBHurtado\XChange\Models\PartnerApiClient;
use LBHurtado\XChange\Models\PartnerApiPayCodeReference;
use LBHurtado\XChange\Models\PayCodeIssuanceFundingOrder;
use LBHurtado\XChange\Models\PayCodeIssuanceFundingOrderEvent;
use LBHurtado\XChange\Models\VoucherCollection;
use LBHurtado\XChange\Services\Accounts\AccountLifecycle;
use LBHurtado\XChange\Services\CheckProviderSourceAccountReadiness;
use LBHurtado\XChange\Services\Cockpit\FundingCockpitReadModelProvider;
use LBHurtado\XChange\Services\Cockpit\FundingInstructionPresenter;
use LBHurtado\XChange\Services\Cockpit\FundingMethodSelectorCockpitReadModel;
use LBHurtado\XChange\Services\Cockpit\OnDemandIssuanceFundingOrderPresenter;
use LBHurtado\XChange\Services\Commercial\ProvisionCommercialBaselines;
use LBHurtado\XChange\Services\Funding\FundingProviderAdapterRegistry;
use LBHurtado\XChange\Services\Funding\ManualFundingVerificationDeadline;
use LBHurtado\XChange\Services\Funding\OnDemandIssuanceFundingPolicy;
use LBHurtado\XChange\Services\Funding\OnDemandIssuanceFundingRequirement;
use LBHurtado\XChange\Services\PartnerApi\PartnerIssuanceReservationService;
use LBHurtado\XChange\Services\Payment\ProviderEvidenceLock;
use LBHurtado\XChange\Services\Treasury\TreasuryProviderConnectionCatalog;
use LBHurtado\XChange\Support\Funding\FundingDestinationSnapshot;
use LBHurtado\XChange\Tests\Fakes\FakeFundingProviderAdapter;
use LBHurtado\XChange\Tests\Fakes\User;
use LBHurtado\XChange\Tests\Support\VerifyNowWorkerRace;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    config()->set('x-change.legal.eula.enabled', false);
});

it('is disabled by default and validates the configured application-wide basis', function (): void {
    $policy = app(OnDemandIssuanceFundingPolicy::class);

    expect($policy->enabled())->toBeFalse()
        ->and($policy->basis())->toBe(OnDemandIssuanceFundingBasis::FullAmount);

    config()->set('x-change.issuance_funding.on_demand.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.basis', 'shortfall');

    expect($policy->enabled())->toBeTrue()
        ->and($policy->basis())->toBe(OnDemandIssuanceFundingBasis::Shortfall);
});

it('does not require the issuer mobile for an externally paid on-demand order', function (): void {
    config()->set('x-change.funding.providers.netbank.enabled', true);
    Queue::fake();
    enableNetbankTreasuryForTests();
    $issuer = actingAsTestUser(0);
    $issuer->forceFill([
        'mobile' => '639171234567',
        'mobile_verified_at' => now(),
    ])->save();
    $adapter = new FakeFundingProviderAdapter;
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);

    $order = app(PrepareOnDemandPayCodeIssuance::class)->handle(
        issuer: $issuer,
        instructions: ['cash' => ['amount' => 50, 'currency' => 'PHP']],
        pricing: new PricingEstimateData(
            currency: 'PHP',
            pay_code_value: 50,
            account_debit: 50,
        ),
        idempotencyKey: 'external-payer-without-mobile',
    );
    $intent = $order->fundingIntent;

    expect(data_get($intent->metadata, 'payer_identity_match_required'))->toBeFalse();

    Gate::define('x-change.manage-account-lifecycle', fn () => true);
    app(AccountLifecycle::class)->transition($issuer, $issuer, 'suspended', 'Test suspension');
    $pricing = new PricingEstimateData(currency: 'PHP', pay_code_value: 50, account_debit: 50);
    $instructions = ['cash' => ['amount' => 50, 'currency' => 'PHP']];
    config()->set('x-change.issuance_funding.on_demand.basis', 'shortfall');
    $replay = app(PrepareOnDemandPayCodeIssuance::class)->handle($issuer, $instructions, $pricing, 'external-payer-without-mobile');
    expect($replay->is($order))->toBeTrue();
    expect(fn () => app(PrepareOnDemandPayCodeIssuance::class)->handle($issuer, $instructions, $pricing, 'external-payer-without-mobile', OnDemandIssuanceFundingBasis::Shortfall))
        ->toThrow(FundingIntentConflict::class);
    config()->set('x-change.issuance_funding.on_demand.basis', 'full_amount');
    expect(fn () => app(PrepareOnDemandPayCodeIssuance::class)->handle($issuer, $instructions, $pricing, 'suspended-new-order'))
        ->toThrow(HttpException::class, 'The account is suspended.');

    $adapter->fundingObservation = new ProviderFundingObservationData(
        provider: 'netbank',
        providerTransactionId: 'EXTERNAL-NO-MOBILE',
        grossAmountMinor: $intent->expected_amount_minor,
        feeAmountMinor: 0,
        netAmountMinor: $intent->expected_amount_minor,
        currency: 'PHP',
        providerStatus: 'settled',
        verificationSource: 'netbank-test',
        payloadHash: hash('sha256', 'external-no-mobile'),
        fundingAddress: 'sha256:'.hash('sha256', (string) $intent->funding_address_ciphertext),
        providerAccountReference: 'sha256:'.hash('sha256', (string) $intent->funding_address_ciphertext),
        occurredAt: now()->toDateTimeImmutable(),
        settledAt: now()->toDateTimeImmutable(),
        metadata: ['destination_verified' => true],
    );

    $verified = app(VerifyFundingIntent::class)->handle(
        $intent,
        new FundingIntentVerificationData(
            trigger: FundingVerificationTrigger::Operator,
            actorId: (string) $issuer->getKey(),
        ),
    );

    expect($verified->status)->toBe(FundingIntentStatus::Verified)
        ->and($verified->suspenseCases()->exists())->toBeFalse();
});

it('calculates full amount and shortfall funding from the authoritative balance', function (): void {
    $user = actingAsTestUser(3_000);
    $pricing = new PricingEstimateData(
        currency: 'PHP',
        pay_code_value: 50,
        account_debit: 50,
    );

    config()->set('x-change.issuance_funding.on_demand.basis', 'full_amount');
    $fullAmount = app(OnDemandIssuanceFundingRequirement::class)->for($user, $pricing);

    expect($fullAmount->basis)->toBe(OnDemandIssuanceFundingBasis::FullAmount)
        ->and($fullAmount->requiredAmountMinor)->toBe(5_000)
        ->and($fullAmount->reservedClientFundsMinor)->toBe(0)
        ->and($fullAmount->externalAmountMinor)->toBe(5_000);

    config()->set('x-change.issuance_funding.on_demand.basis', 'shortfall');
    $shortfall = app(OnDemandIssuanceFundingRequirement::class)->for($user, $pricing);

    expect($shortfall->basis)->toBe(OnDemandIssuanceFundingBasis::Shortfall)
        ->and($shortfall->requiredAmountMinor)->toBe(5_000)
        ->and($shortfall->reservedClientFundsMinor)->toBe(3_000)
        ->and($shortfall->externalAmountMinor)->toBe(2_000);
});

it('allows a zero issuer debit without requiring external funding', function (): void {
    $user = actingAsTestUser(0);
    $pricing = new PricingEstimateData(currency: 'PHP', pay_code_value: 0, account_debit: 0);

    foreach ([OnDemandIssuanceFundingBasis::FullAmount, OnDemandIssuanceFundingBasis::Shortfall] as $basis) {
        $requirement = app(OnDemandIssuanceFundingRequirement::class)->forBasis($user, $pricing, $basis);
        expect($requirement->requiredAmountMinor)->toBe(0)
            ->and($requirement->reservedClientFundsMinor)->toBe(0)
            ->and($requirement->externalAmountMinor)->toBe(0);
    }

    expect(fn () => app(PrepareOnDemandPayCodeIssuance::class)->handle($user, [], $pricing, 'zero-funding-order'))
        ->toThrow(RuntimeException::class, 'A funding order requires a positive authoritative amount.');
});

it('blocks a charged on-demand order before presenting payment instructions when charging is unauthorized', function (): void {
    config()->set('x-change.deployment.runtime_tier', 'production');
    config()->set('x-change.commercial.beta_customer_charging_exception.enabled', false);
    $user = actingAsTestUser(0);

    expect(fn () => app(PrepareOnDemandPayCodeIssuance::class)->handle(
        issuer: $user,
        instructions: [],
        pricing: new PricingEstimateData(
            currency: 'PHP',
            pay_code_value: 37,
            account_debit: 52,
            customer_charge_minor: 1_500,
        ),
        idempotencyKey: 'unauthorized-charged-order',
    ))->toThrow(PayCodeIssuanceFailed::class);

    expect(PayCodeIssuanceFundingOrder::query()->count())->toBe(0);
});

it('keeps bank transfer primary and fails fixed QR and Pay Code methods closed', function (): void {
    config()->set('x-change.funding.requests.bank_transfer.enabled', true);

    $selector = app(FundingMethodSelectorCockpitReadModel::class)->forOnDemandIssuance(
        orderReference: 'ORDER-1',
        amountMinor: 5_000,
        currency: 'PHP',
        status: 'awaiting_payment',
        expiresAt: now()->addMinutes(30)->toIso8601String(),
        fundingInstructions: [
            'reference' => 'INTENT-1',
            'funding_address' => '113-001-00001-9',
        ],
    );

    expect($selector['context'])->toBe('pay_code_issuance')
        ->and($selector['default_mode'])->toBe('bank_transfer')
        ->and(data_get($selector, 'amount.required_minor'))->toBe(5_000)
        ->and(data_get($selector, 'methods.0.key'))->toBe('bank_transfer')
        ->and(data_get($selector, 'methods.0.selectable'))->toBeTrue()
        ->and(data_get($selector, 'methods.1.key'))->toBe('qr_ph')
        ->and(data_get($selector, 'methods.1.selectable'))->toBeFalse()
        ->and(data_get($selector, 'methods.2.key'))->toBe('pay_code')
        ->and(data_get($selector, 'methods.2.selectable'))->toBeFalse();
});

it('projects an exact fixed-amount QR Ph without changing the default payment method', function (): void {
    config()->set('x-change.funding.requests.bank_transfer.enabled', true);
    $selector = app(FundingMethodSelectorCockpitReadModel::class)->forOnDemandIssuance(
        orderReference: 'ORDER-QR-1',
        amountMinor: 5_317,
        currency: 'PHP',
        status: 'awaiting_payment',
        expiresAt: now()->addMinutes(30)->toIso8601String(),
        fundingInstructions: [
            'reference' => 'INTENT-QR-1',
            'qr_code' => 'data:image/png;base64,ZmFrZQ==',
            'qr_mode' => 'dynamic',
            'transaction_type' => 'p2m',
            'embedded_amount' => true,
            'provider_generated' => true,
        ],
    );

    expect($selector['default_mode'])->toBe('bank_transfer')
        ->and(data_get($selector, 'methods.1.selectable'))->toBeTrue()
        ->and(data_get($selector, 'qr_ph.fixed_amount'))->toBeTrue()
        ->and(data_get($selector, 'qr_ph.amount_minor'))->toBe(5_317)
        ->and(data_get($selector, 'qr_ph.image'))->toBe('data:image/png;base64,ZmFrZQ==')
        ->and(data_get($selector, 'qr_ph.provider_generated'))->toBeTrue();
});

it('records safe QR provider failure details and returns a recoverable attention order', function (): void {
    config()->set('x-change.funding.providers.netbank.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.basis', 'full_amount');
    config()->set('x-change.issuance_funding.on_demand.fixed_qr_ph.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.fixed_qr_ph.netbank_mode', 'direct_qr');
    config()->set('payment-gateway.netbank.funding.reference_key', 'failure-fixture-key');
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $client = Mockery::mock(NetbankFundingApiClient::class);
    $client->shouldReceive('generateQrCode')
        ->once()
        ->andThrow(NetbankFundingRequestFailed::forOperation('generate-qrph', 503));
    $this->app->instance(NetbankFundingApiClient::class, $client);
    $this->app->instance(FundingProviderAdapterRegistry::class, new FundingProviderAdapterRegistry([
        new NetbankFundingProviderAdapter($client),
    ]));

    $exception = null;
    try {
        app(PrepareOnDemandPayCodeIssuance::class)->handle(
            issuer: $user,
            instructions: ['cash' => ['amount' => 500, 'currency' => 'PHP']],
            pricing: new PricingEstimateData(
                currency: 'PHP',
                pay_code_value: 500,
                account_debit: 508.20,
            ),
            idempotencyKey: 'provider-failure-fixture',
        );
    } catch (OnDemandFundingInstructionsUnavailable $caught) {
        $exception = $caught;
    }

    $order = PayCodeIssuanceFundingOrder::query()->with(['fundingIntent', 'events'])->sole();
    expect($exception)->toBeInstanceOf(OnDemandFundingInstructionsUnavailable::class)
        ->and($exception->operation)->toBe('generate-qrph')
        ->and($exception->httpStatus)->toBe(503)
        ->and($exception->classification)->toBe('provider_unavailable')
        ->and($exception->getMessage())->toBe('Payment QR temporarily unavailable. Do not pay yet.')
        ->and($order->status)->toBe(PayCodeIssuanceFundingOrderStatus::IssuanceAttention)
        ->and($order->voucher_id)->toBeNull()
        ->and($order->fundingIntent->status)->toBe(FundingIntentStatus::PendingInstructions)
        ->and(data_get($order->metadata, 'funding_instruction_failure.operation'))->toBe('generate-qrph')
        ->and(data_get($order->metadata, 'funding_instruction_failure.http_status'))->toBe(503)
        ->and(data_get($order->metadata, 'funding_instruction_failure.classification'))->toBe('provider_unavailable')
        ->and(data_get($order->metadata, 'funding_instruction_failure'))->not->toHaveKey('response_body')
        ->and($order->events->last()->event_type)->toBe('funding_instructions_failed')
        ->and($order->events->last()->metadata)->toMatchArray([
            'operation' => 'generate-qrph',
            'http_status' => 503,
            'classification' => 'provider_unavailable',
            'retryable' => true,
        ])
        ->and(PayCodeIssuanceFundingOrder::query()->count())->toBe(1)
        ->and(FundingIntent::query()->count())->toBe(1);

    $projection = app(OnDemandIssuanceFundingOrderPresenter::class)->present($order->refresh());

    expect(data_get($projection, 'lifecycle.message'))
        ->toBe('Payment QR temporarily unavailable. Do not pay yet; retry when it is available.')
        ->and(data_get($projection, 'funding_instruction_failure.operation'))->toBe('generate-qrph')
        ->and(data_get($projection, 'funding_instruction_failure.http_status'))->toBe(503)
        ->and(data_get($projection, 'actions.retry_funding_instructions'))->toBeString();
});

it('classifies invalid QR and OAuth failures without exposing provider responses', function (string $operation, ?int $status, string $classification): void {
    config()->set('x-change.funding.providers.netbank.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.basis', 'full_amount');
    config()->set('x-change.issuance_funding.on_demand.fixed_qr_ph.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.fixed_qr_ph.netbank_mode', 'direct_qr');
    config()->set('payment-gateway.netbank.funding.reference_key', 'failure-fixture-key');
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $client = Mockery::mock(NetbankFundingApiClient::class);
    $client->shouldReceive('generateQrCode')
        ->once()
        ->andThrow($status === null
            ? NetbankFundingRequestFailed::invalidResponse($operation)
            : NetbankFundingRequestFailed::forOperation($operation, $status));
    $this->app->instance(NetbankFundingApiClient::class, $client);
    $this->app->instance(FundingProviderAdapterRegistry::class, new FundingProviderAdapterRegistry([
        new NetbankFundingProviderAdapter($client),
    ]));

    expect(fn () => app(PrepareOnDemandPayCodeIssuance::class)->handle(
        issuer: $user,
        instructions: ['cash' => ['amount' => 500, 'currency' => 'PHP']],
        pricing: new PricingEstimateData(currency: 'PHP', pay_code_value: 500, account_debit: 508.20),
        idempotencyKey: 'provider-'.$operation,
    ))->toThrow(OnDemandFundingInstructionsUnavailable::class);

    $order = PayCodeIssuanceFundingOrder::query()->with('fundingIntent')->sole();
    expect(data_get($order->metadata, 'funding_instruction_failure.operation'))->toBe($operation)
        ->and(data_get($order->metadata, 'funding_instruction_failure.http_status'))->toBe($status)
        ->and(data_get($order->metadata, 'funding_instruction_failure.classification'))->toBe($classification)
        ->and($order->voucher_id)->toBeNull()
        ->and($order->fundingIntent->status)->toBe(FundingIntentStatus::PendingInstructions);
})->with([
    'invalid response' => ['generate-qrph', null, 'invalid_response'],
    'oauth failure' => ['oauth-token', 401, 'authentication_failed'],
]);

it('replays the same failed order without reinvoking NetBank and can retry its instructions safely', function (): void {
    config()->set('x-change.funding.providers.netbank.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.basis', 'full_amount');
    config()->set('x-change.issuance_funding.on_demand.fixed_qr_ph.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.fixed_qr_ph.netbank_mode', 'direct_qr');
    config()->set('payment-gateway.netbank.funding.reference_key', 'retry-fixture-key');
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $qrPayload = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/lDoLpwAAAABJRU5ErkJggg==';
    $client = Mockery::mock(NetbankFundingApiClient::class);
    $client->shouldReceive('generateQrCode')->once()
        ->andThrow(NetbankFundingRequestFailed::forOperation('generate-qrph', 503));
    $this->app->instance(NetbankFundingApiClient::class, $client);
    $this->app->instance(FundingProviderAdapterRegistry::class, new FundingProviderAdapterRegistry([
        new NetbankFundingProviderAdapter($client),
    ]));
    $pricing = new PricingEstimateData(currency: 'PHP', pay_code_value: 500, account_debit: 508.20);

    expect(fn () => app(PrepareOnDemandPayCodeIssuance::class)->handle(
        issuer: $user,
        instructions: ['cash' => ['amount' => 500, 'currency' => 'PHP']],
        pricing: $pricing,
        idempotencyKey: 'retryable-provider-failure',
    ))->toThrow(OnDemandFundingInstructionsUnavailable::class);

    $first = PayCodeIssuanceFundingOrder::query()->with('fundingIntent')->sole();
    $replayed = app(PrepareOnDemandPayCodeIssuance::class)->handle(
        issuer: $user,
        instructions: ['cash' => ['amount' => 500, 'currency' => 'PHP']],
        pricing: $pricing,
        idempotencyKey: 'retryable-provider-failure',
    );

    expect($replayed->getKey())->toBe($first->getKey())
        ->and(PayCodeIssuanceFundingOrder::query()->count())->toBe(1)
        ->and(FundingIntent::query()->count())->toBe(1)
        ->and($replayed->amount_lease_active_key)->toBe($first->amount_lease_active_key)
        ->and($replayed->fundingIntent->status)->toBe(FundingIntentStatus::PendingInstructions);

    $successfulClient = Mockery::mock(NetbankFundingApiClient::class);
    $successfulClient->shouldReceive('generateQrCode')->once()->andReturn($qrPayload);
    $this->app->instance(NetbankFundingApiClient::class, $successfulClient);
    $this->app->instance(FundingProviderAdapterRegistry::class, new FundingProviderAdapterRegistry([
        new NetbankFundingProviderAdapter($successfulClient),
    ]));

    $retried = app(RetryOnDemandFundingInstructions::class)->handle(
        order: $first->refresh(),
        actorType: $user::class,
        actorId: (string) $user->getKey(),
    );

    expect($retried->status)->toBe(PayCodeIssuanceFundingOrderStatus::AwaitingPayment)
        ->and($retried->fundingIntent->status)->toBe(FundingIntentStatus::AwaitingFunds)
        ->and($retried->voucher_id)->toBeNull()
        ->and($retried->events->last()->event_type)->toBe('funding_instructions_retry_succeeded')
        ->and($retried->treasury_hold_reference)->toBe($first->treasury_hold_reference)
        ->and($retried->amount_lease_active_key)->toBe($first->amount_lease_active_key);
});

it('presents the corporate destination for on-demand bank transfer without replacing the QR address', function (): void {
    $intent = fundingIntentAwaitingOnDemandBankTransfer();
    $qrAddress = '915008422914050308952';
    $qrPayload = base64_encode("\x89PNG\r\n\x1a\nfixture");

    $intent->forceFill([
        'instructions_ciphertext' => [
            'provider' => 'netbank',
            'amount_minor' => 6_650,
            'currency' => 'PHP',
            'funding_address' => $qrAddress,
            'display_data' => [
                'institution' => 'NetBank',
                'account_name' => 'QR Merchant',
                'destination_account' => $qrAddress,
                'delivery' => 'scan-to-pay',
            ],
            'qr_code' => [
                'mime_type' => 'image/png',
                'base64_payload' => $qrPayload,
                'qr_mode' => 'dynamic',
                'transaction_type' => 'p2m',
                'embedded_amount' => true,
                'provider_generated' => true,
            ],
        ],
    ])->saveQuietly();

    $projection = app(FundingInstructionPresenter::class)->forIntent($intent->refresh());

    expect($projection['funding_address'])->toBe('113-001-00001-9')
        ->and($projection['account_name'])->toBe('Test Treasury')
        ->and($projection['qr_code'])->toBe('data:image/png;base64,'.$qrPayload)
        ->and($intent->refresh()->funding_address_ciphertext)->toBe($qrAddress);
});

it('preserves provider funding addresses outside on-demand issuance', function (): void {
    $intent = fundingIntentAwaitingOnDemandBankTransfer();
    $intent->forceFill([
        'purpose' => FundingIntentPurpose::AccountFunding,
        'instructions_ciphertext' => [
            'provider' => 'netbank',
            'amount_minor' => 6_650,
            'currency' => 'PHP',
            'funding_address' => '915008422914050308952',
            'display_data' => [
                'institution' => 'NetBank',
                'account_name' => 'QR Merchant',
            ],
        ],
    ])->saveQuietly();

    $projection = app(FundingInstructionPresenter::class)->forIntent($intent->refresh());

    expect($projection['funding_address'])->toBe('915008422914050308952')
        ->and($projection['account_name'])->toBe('QR Merchant');
});

it('persists append-only order state and exposes only owner-scoped routes', function (): void {
    $user = User::query()->create([
        'name' => 'On-Demand Operator',
        'email' => 'on-demand@example.test',
        'password' => 'password',
    ]);
    $order = issuanceFundingOrder($user);

    $transitioned = app(TransitionPayCodeIssuanceFundingOrder::class)->handle(
        order: $order,
        status: PayCodeIssuanceFundingOrderStatus::PayerAcknowledged,
        eventType: 'payer_acknowledged',
        actorType: $user::class,
        actorId: (string) $user->getKey(),
        attributes: ['payer_acknowledged_at' => now()],
    );

    expect($transitioned->status)->toBe(PayCodeIssuanceFundingOrderStatus::PayerAcknowledged)
        ->and($transitioned->version)->toBe(2)
        ->and(PayCodeIssuanceFundingOrderEvent::query()->count())->toBe(2)
        ->and(fn () => $transitioned->update(['required_amount_minor' => 1]))
        ->toThrow(LogicException::class, 'guarded actions')
        ->and(Route::has('x-change.cockpit.quick-generate.funding-orders.show'))->toBeTrue()
        ->and(Route::has('x-change.cockpit.quick-generate.funding-orders.acknowledge'))->toBeTrue()
        ->and(Route::has('x-change.cockpit.quick-generate.funding-orders.verification'))->toBeTrue()
        ->and(Route::has('x-change.cockpit.quick-generate.funding-orders.cancel'))->toBeTrue();
});

it('isolates polling, acknowledgement, and cancellation throttle buckets', function (): void {
    $showMiddleware = Route::getRoutes()
        ->getByName('x-change.cockpit.quick-generate.funding-orders.show')
        ?->gatherMiddleware();
    $acknowledgeMiddleware = Route::getRoutes()
        ->getByName('x-change.cockpit.quick-generate.funding-orders.acknowledge')
        ?->gatherMiddleware();
    $cancelMiddleware = Route::getRoutes()
        ->getByName('x-change.cockpit.quick-generate.funding-orders.cancel')
        ?->gatherMiddleware();
    $verificationMiddleware = Route::getRoutes()
        ->getByName('x-change.cockpit.quick-generate.funding-orders.verification')
        ?->gatherMiddleware();

    expect($showMiddleware)->toContain('throttle:60,1,quick-generate-funding-order-read:')
        ->and($acknowledgeMiddleware)->toContain('throttle:6,1,quick-generate-funding-order-check:')
        ->and($verificationMiddleware)->toContain('throttle:15,1,quick-generate-funding-order-monitor:')
        ->and($cancelMiddleware)->toContain('throttle:6,1,quick-generate-funding-order-cancel:');
});

it('queues one automatic provider check without claiming that the payer acknowledged payment', function (): void {
    Cache::clear();
    Queue::fake();
    config()->set('x-change.issuance_funding.on_demand.automatic_verification.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.automatic_verification.interval_seconds', 10);
    $user = actingAsTestUser(0);
    $order = issuanceFundingOrder($user, 'automatic-modal-verification');
    $intent = FundingIntent::query()->create([
        'account_reference' => $order->account_reference,
        'provider_code' => 'netbank',
        'purpose' => FundingIntentPurpose::OnDemandIssuance,
        'expected_amount_minor' => 5_000,
        'currency' => 'PHP',
        'status' => FundingIntentStatus::AwaitingFunds,
        'version' => 1,
        'idempotency_key_hash' => hash('sha256', 'automatic-modal-intent-key'),
        'idempotency_fingerprint' => hash('sha256', 'automatic-modal-intent-fingerprint'),
        'created_by_type' => $user::class,
        'created_by_id' => (string) $user->getAuthIdentifier(),
        'expires_at' => now()->addMinutes(30),
    ]);
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();

    $route = route(
        'x-change.cockpit.quick-generate.funding-orders.verification',
        $order,
    );
    $this->postJson($route)->assertAccepted()
        ->assertJsonPath('monitor.eligible', true);
    $this->postJson($route)->assertAccepted();

    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::AwaitingPayment)
        ->and($order->payer_acknowledged_at)->toBeNull();
    Queue::assertPushed(
        VerifyFundingIntentJob::class,
        1,
    );
    Queue::assertPushed(
        VerifyFundingIntentJob::class,
        fn (VerifyFundingIntentJob $job): bool => $job->fundingIntentId === $intent->getKey()
            && $job->trigger === FundingVerificationTrigger::Schedule
            && $job->actorId === 'funding-modal-monitor',
    );
});

it('returns an expired order outcome without queuing an ineligible payment check', function (): void {
    Cache::clear();
    Queue::fake();
    $user = actingAsTestUser(0);
    $order = issuanceFundingOrder($user, 'expired-modal-verification');
    $intent = FundingIntent::query()->create([
        'account_reference' => $order->account_reference,
        'provider_code' => 'netbank',
        'purpose' => FundingIntentPurpose::OnDemandIssuance,
        'expected_amount_minor' => 5_000,
        'currency' => 'PHP',
        'status' => FundingIntentStatus::Settled,
        'version' => 1,
        'idempotency_key_hash' => hash('sha256', 'expired-modal-intent-key'),
        'idempotency_fingerprint' => hash('sha256', 'expired-modal-intent-fingerprint'),
        'created_by_type' => $user::class,
        'created_by_id' => (string) $user->getAuthIdentifier(),
        'expires_at' => now()->subMinute(),
    ]);
    $order->forceFill([
        'funding_intent_id' => $intent->getKey(),
        'status' => PayCodeIssuanceFundingOrderStatus::Expired,
        'expires_at' => now()->subMinute(),
        'late_payment_detected_at' => now(),
        'late_payment_disposition' => 'client_funds',
    ])->saveQuietly();

    $this->postJson(route(
        'x-change.cockpit.quick-generate.funding-orders.verification',
        $order,
    ))->assertSuccessful()
        ->assertJsonPath('monitor.eligible', false)
        ->assertJsonPath('order.late_payment_disposition', 'client_funds')
        ->assertJsonPath(
            'lifecycle.message',
            'Your payment arrived after this order expired and was added to Client Funds. No Pay Code was issued.',
        );

    Queue::assertNothingPushed();
});

it('keeps write capacity available after repeated funding-order polling', function (): void {
    Queue::fake();
    $user = actingAsTestUser(0);
    $order = issuanceFundingOrder($user, 'polling-throttle-isolation');
    $intent = FundingIntent::query()->create([
        'account_reference' => $order->account_reference,
        'provider_code' => 'netbank',
        'purpose' => FundingIntentPurpose::OnDemandIssuance,
        'expected_amount_minor' => 5_000,
        'currency' => 'PHP',
        'status' => FundingIntentStatus::AwaitingFunds,
        'version' => 1,
        'idempotency_key_hash' => hash('sha256', 'polling-intent-key'),
        'idempotency_fingerprint' => hash('sha256', 'polling-intent-fingerprint'),
        'created_by_type' => $user::class,
        'created_by_id' => (string) $user->getAuthIdentifier(),
        'expires_at' => now()->addMinutes(30),
    ]);
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();

    foreach (range(1, 7) as $poll) {
        $this->getJson(route(
            'x-change.cockpit.quick-generate.funding-orders.show',
            $order,
        ))->assertSuccessful();
    }

    $this->postJson(route(
        'x-change.cockpit.quick-generate.funding-orders.acknowledge',
        $order,
    ))->assertAccepted()
        ->assertHeader('X-RateLimit-Limit', '6');

    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::PayerAcknowledged);
});

it('moves failed instruction preparation to operator attention and permits cancellation', function (): void {
    $user = User::query()->create([
        'name' => 'On-Demand Operator',
        'email' => 'on-demand-attention@example.test',
        'password' => 'password',
    ]);
    $order = issuanceFundingOrder($user);

    $attention = app(TransitionPayCodeIssuanceFundingOrder::class)->handle(
        order: $order,
        status: PayCodeIssuanceFundingOrderStatus::IssuanceAttention,
        eventType: 'funding_instructions_failed',
        actorType: 'system',
        actorId: $order->reference,
        metadata: ['failure_type' => 'ProviderUnavailable'],
    );

    expect($attention->status)->toBe(PayCodeIssuanceFundingOrderStatus::IssuanceAttention)
        ->and($attention->events->last()->event_type)->toBe('funding_instructions_failed')
        ->and($attention->events->last()->metadata)->toBe([
            'failure_type' => 'ProviderUnavailable',
        ]);

    $cancelled = app(TransitionPayCodeIssuanceFundingOrder::class)->handle(
        order: $attention,
        status: PayCodeIssuanceFundingOrderStatus::Cancelled,
        eventType: 'cancelled',
        actorType: $user::class,
        actorId: (string) $user->getKey(),
    );

    expect($cancelled->status)->toBe(PayCodeIssuanceFundingOrderStatus::Cancelled);
});

it('leases distinct identifying amounts for concurrent orders in the same provider scope', function (): void {
    $user = actingAsTestUser(0);
    $first = issuanceFundingOrder($user, 'lease-first');
    $second = issuanceFundingOrder($user, 'lease-second');
    $leases = app(ReserveOnDemandIssuanceAmountLease::class);

    $first = $leases->handle($first);
    $second = $leases->handle($second);

    expect($first->expected_payment_minor)->toBe(5_000)
        ->and($first->reconciliation_adjustment_minor)->toBe(0)
        ->and($second->expected_payment_minor)->toBe(5_001)
        ->and($second->reconciliation_adjustment_minor)->toBe(1)
        ->and($first->amount_lease_active_key)->not->toBe($second->amount_lease_active_key)
        ->and($first->events->last()->event_type)->toBe('transfer_amount_leased')
        ->and($second->events->last()->event_type)->toBe('transfer_amount_leased');
});

it('enforces active amount ownership with a database uniqueness boundary', function (): void {
    $user = actingAsTestUser(0);
    $first = app(ReserveOnDemandIssuanceAmountLease::class)->handle(
        issuanceFundingOrder($user, 'database-lease-owner'),
    );
    $second = issuanceFundingOrder($user, 'database-lease-collision');

    expect(function () use ($first, $second): void {
        $second->forceFill([
            'amount_lease_active_key' => $first->amount_lease_active_key,
        ])->saveQuietly();
    })->toThrow(QueryException::class);
});

it('reserves distinct transfer amounts across provider connections', function (): void {
    $user = actingAsTestUser(0);
    $first = issuanceFundingOrder($user, 'lease-connection-first');
    $second = issuanceFundingOrder($user, 'lease-connection-second');
    $second->forceFill(['connection_reference' => 'netbank-secondary'])->saveQuietly();

    $leases = app(ReserveOnDemandIssuanceAmountLease::class);
    $first = $leases->handle($first);
    $second = $leases->handle($second);

    expect($first->expected_payment_minor)->toBe(5_000)
        ->and($second->expected_payment_minor)->toBe(5_001);
});

it('serializes concurrent cross-connection amount reservations on a row-locking database', function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true) || ! function_exists('pcntl_fork')) {
        test()->markTestSkipped('Requires a dedicated MySQL or PostgreSQL database and pcntl.');
    }

    expect(DB::connection()->transactionLevel())->toBe(0);
    $user = actingAsTestUser(0);
    $orders = [issuanceFundingOrder($user, 'race-connection-first'), issuanceFundingOrder($user, 'race-connection-second')];
    $orders[1]->forceFill(['connection_reference' => 'netbank-secondary'])->saveQuietly();
    config()->set('cache.default', 'array');
    Cache::forgetDriver('array');
    $children = [];
    $channels = [];
    $paths = [];

    foreach ($orders as $order) {
        $channel = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $path = tempnam(sys_get_temp_dir(), 'xchange-lease-race-');
        if ($channel === false || $path === false) {
            throw new RuntimeException('Unable to prepare the amount reservation race.');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('Unable to start the amount reservation race.');
        }
        if ($pid === 0) {
            fclose($channel[0]);
            DB::purge();
            fread($channel[1], 1);
            try {
                $reserved = app(ReserveOnDemandIssuanceAmountLease::class)->handle($order);
                file_put_contents($path, (string) $reserved->expected_payment_minor);
                exit(0);
            } catch (Throwable $exception) {
                file_put_contents($path, get_class($exception).': '.$exception->getMessage());
                exit(1);
            }
        }

        fclose($channel[1]);
        $children[] = $pid;
        $channels[] = $channel[0];
        $paths[] = $path;
    }

    foreach ($channels as $channel) {
        fwrite($channel, '1');
        fclose($channel);
    }
    $exitCodes = [];
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        $exitCodes[] = pcntl_wexitstatus($status);
    }
    $results = array_map(static fn (string $path): string => (string) file_get_contents($path), $paths);
    foreach ($paths as $path) {
        unlink($path);
    }
    DB::purge();
    sort($results);

    expect($exitCodes)->toBe([0, 0], implode('; ', $results))
        ->and($results)->toBe(['5000', '5001']);
});

it('blocks a reservation while the attribution scope is locked on a row-locking database', function (): void {
    $driver = DB::connection()->getDriverName();
    if (! in_array($driver, ['mysql', 'pgsql'], true) || ! function_exists('pcntl_fork')) {
        test()->markTestSkipped('Requires a dedicated MySQL or PostgreSQL database and pcntl.');
    }

    $user = actingAsTestUser(0);
    $order = issuanceFundingOrder($user, 'scope-lock-race');
    $scopeKey = hash('sha256', 'netbank|PHP');
    DB::transaction(fn () => app(LockIssuanceFundingAttribution::class)->handle('netbank', 'PHP'));
    $configuration = config('database.connections.testing');
    $dsn = sprintf('%s:host=%s;port=%d;dbname=%s', $driver, $configuration['host'], $configuration['port'], $configuration['database']);
    $lock = new PDO($dsn, $configuration['username'], $configuration['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $lock->beginTransaction();
    $statement = $lock->prepare('select scope_key from x_change_issuance_funding_attribution_locks where scope_key = ? for update');
    $statement->execute([$scopeKey]);

    $channel = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($channel === false) {
        throw new RuntimeException('Unable to prepare the attribution lock test.');
    }
    $pid = pcntl_fork();
    if ($pid === -1) {
        throw new RuntimeException('Unable to start the attribution lock test.');
    }
    if ($pid === 0) {
        fclose($channel[0]);
        DB::purge();
        fwrite($channel[1], 'S');
        try {
            app(ReserveOnDemandIssuanceAmountLease::class)->handle($order);
            fwrite($channel[1], 'D');
            exit(0);
        } catch (Throwable $exception) {
            fwrite($channel[1], 'E'.$exception->getMessage());
            exit(1);
        }
    }

    fclose($channel[1]);
    $started = fread($channel[0], 1);
    $read = [$channel[0]];
    $write = null;
    $except = null;
    $completedWhileLocked = stream_select($read, $write, $except, 0, 500_000) > 0;
    $lock->commit();
    $result = stream_get_contents($channel[0]);
    fclose($channel[0]);
    pcntl_waitpid($pid, $status);
    DB::purge();

    expect($started)->toBe('S')
        ->and($completedWhileLocked)->toBeFalse()
        ->and(pcntl_wexitstatus($status))->toBe(0, $result)
        ->and($result)->toBe('D');
});

it('respects active leases created with the previous connection-scoped key', function (): void {
    $user = actingAsTestUser(0);
    $legacy = issuanceFundingOrder($user, 'lease-legacy');
    $legacy->forceFill([
        'amount_lease_active_key' => hash('sha256', 'legacy-connection-key'),
        'amount_lease_reserved_at' => now(),
    ])->saveQuietly();
    $next = issuanceFundingOrder($user, 'lease-after-legacy');
    $next->forceFill(['connection_reference' => 'netbank-secondary'])->saveQuietly();

    expect(app(ReserveOnDemandIssuanceAmountLease::class)->handle($next)->expected_payment_minor)->toBe(5_001);
});

it('keeps a cancelled amount leased until its cooling period ends and then permits reuse', function (): void {
    config()->set('x-change.issuance_funding.on_demand.amount_lease.reuse_delay_seconds', 60);
    $user = actingAsTestUser(0);
    $leases = app(ReserveOnDemandIssuanceAmountLease::class);
    $first = $leases->handle(issuanceFundingOrder($user, 'lease-cooling'));

    app(TransitionPayCodeIssuanceFundingOrder::class)->handle(
        order: $first,
        status: PayCodeIssuanceFundingOrderStatus::Cancelled,
        eventType: 'cancelled',
        actorType: 'test',
        actorId: 'operator',
        attributes: ['cancelled_at' => now()],
    );

    $duringCooling = $leases->handle(issuanceFundingOrder($user, 'lease-during-cooling'));
    expect($duringCooling->expected_payment_minor)->toBe(5_001);

    $this->travelTo($first->expires_at->addSeconds(61));
    $this->artisan('xchange:funding:expire-issuance-orders')->assertSuccessful();
    $afterCooling = $leases->handle(issuanceFundingOrder($user, 'lease-after-cooling'));

    expect($first->refresh()->amount_lease_active_key)->toBeNull()
        ->and($first->amount_lease_released_at)->not->toBeNull()
        ->and($afterCooling->expected_payment_minor)->toBe(5_000);
});

it('expires an unpaid order without releasing its identifying amount early', function (): void {
    $user = actingAsTestUser(0);
    $order = app(ReserveOnDemandIssuanceAmountLease::class)->handle(
        issuanceFundingOrder($user, 'expiry'),
    );
    $order->forceFill(['expires_at' => now()->subSecond()])->saveQuietly();

    $expired = app(ExpireOnDemandIssuanceFundingOrder::class)->handle($order);

    expect($expired->status)->toBe(PayCodeIssuanceFundingOrderStatus::Expired)
        ->and($expired->expired_at)->not->toBeNull()
        ->and($expired->amount_lease_active_key)->not->toBeNull()
        ->and($expired->events->last()->event_type)->toBe('funding_order_expired');
});

it('does not settle a verified payment when the issuance order has since expired', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->sole();
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    $order = app(ReserveOnDemandIssuanceAmountLease::class)->handle(
        issuanceFundingOrder($user, 'late-payment'),
    );
    $order->forceFill([
        'funding_intent_id' => $intent->getKey(),
        'status' => PayCodeIssuanceFundingOrderStatus::Expired,
        'expired_at' => now(),
    ])->saveQuietly();

    expect(fn () => app(SettleVerifiedFundingIntent::class)->handle($intent))
        ->toThrow(FundingSettlementDenied::class, 'closed funding order requires payment review');

    $order->refresh();
    expect($order->status)->toBe(PayCodeIssuanceFundingOrderStatus::Expired)
        ->and($order->late_payment_detected_at)->toBeNull()
        ->and($order->amount_lease_active_key)->not->toBeNull()
        ->and($order->events()->where(
            'event_type',
            'late_payment_credited_to_client_funds',
        )->exists())->toBeFalse()
        ->and(FundingSettlement::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(0);

    Queue::assertNotPushed(ResumeOnDemandPayCodeIssuanceJob::class);
});

it('creates a review case when an order expires between verification and settlement', function (): void {
    $owner = actingAsTestUser(0);
    $wallet = $owner->wallet()->where('slug', 'platform')->sole();
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    $order = issuanceFundingOrder($owner, 'closed-after-verification');
    $order->forceFill(['funding_intent_id' => $intent->getKey(), 'status' => PayCodeIssuanceFundingOrderStatus::Expired])->saveQuietly();

    $job = new VerifyFundingIntentJob((int) $intent->getKey(), 'netbank', FundingVerificationTrigger::Schedule, 'funding-scheduler');
    $job->handle(app(VerifyFundingIntent::class), app(SettleVerifiedFundingIntent::class));

    expect($intent->refresh()->status)->toBe(FundingIntentStatus::Suspense)
        ->and(FundingSuspenseCase::query()->where('funding_intent_id', $intent->getKey())->where('status', 'open')->exists())->toBeTrue()
        ->and(FundingSettlement::query()->count())->toBe(0);
});

it('moves a verified issuance payment with a missing order to review without crediting or retrying it', function (): void {
    $owner = actingAsTestUser(0);
    $wallet = $owner->wallet()->where('slug', 'platform')->sole();
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    $job = new VerifyFundingIntentJob((int) $intent->getKey(), 'netbank', FundingVerificationTrigger::Schedule, 'funding-scheduler');

    expect(fn () => app(SettleVerifiedFundingIntent::class)->handle($intent))
        ->toThrow(FundingSettlementDenied::class, 'issuance funding order is missing');
    $job->handle(app(VerifyFundingIntent::class), app(SettleVerifiedFundingIntent::class));
    $job->handle(app(VerifyFundingIntent::class), app(SettleVerifiedFundingIntent::class));

    expect($intent->refresh()->status)->toBe(FundingIntentStatus::Suspense)
        ->and(FundingSuspenseCase::query()->where('funding_intent_id', $intent->getKey())->where('reason_code', 'issuance_funding_order_missing')->count())->toBe(1)
        ->and(FundingSettlement::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(0);
});

it('opens a review case when new payment evidence arrives for an intent with no order', function (int $observedAmount): void {
    $owner = actingAsTestUser(0);
    $wallet = $owner->wallet()->where('slug', 'platform')->sole();
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    $intent->forceFill(['status' => FundingIntentStatus::AwaitingFunds, 'matched_observation_id' => null, 'provider_transaction_id' => null])->saveQuietly();
    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingObservation = new ProviderFundingObservationData(
        provider: 'netbank', providerTransactionId: 'orphan-payment-'.$observedAmount,
        grossAmountMinor: $observedAmount, feeAmountMinor: 0, netAmountMinor: $observedAmount,
        currency: 'PHP', providerStatus: 'settled', verificationSource: 'netbank-test',
        payloadHash: hash('sha256', 'orphan-payment-'.$observedAmount),
        occurredAt: now()->toDateTimeImmutable(), settledAt: now()->toDateTimeImmutable(),
        metadata: ['destination_verified' => true],
    );
    app()->instance(FakeFundingProviderAdapter::class, $adapter);
    app()->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    app()->forgetInstance(FundingProviderAdapterRegistry::class);

    $result = app(VerifyFundingIntent::class)->handle($intent, new FundingIntentVerificationData(
        trigger: FundingVerificationTrigger::Schedule, actorId: 'funding-scheduler',
    ));
    expect($result->status)->toBe(FundingIntentStatus::Suspense)
        ->and(FundingSuspenseCase::query()->where('funding_intent_id', $intent->id)->where('reason_code', 'issuance_funding_order_missing')->count())->toBe(1)
        ->and(FundingSettlement::query()->where('funding_intent_id', $intent->id)->count())->toBe(0);
})->with([5_000, 4_999]);

it('classifies an authoritative underpayment without issuing or offering cancellation', function (): void {
    $user = actingAsTestUser(0);
    $order = issuanceFundingOrder($user, 'underpayment-classification');
    $observation = onDemandFundingObservation(4_999);
    $intent = onDemandFundingIntent(
        $user->wallet()->where('slug', 'platform')->sole()->uuid,
        $observation,
        5_000,
    );
    $intent->forceFill(['status' => FundingIntentStatus::Verifying])->saveQuietly();
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();

    $classification = app(ClassifyOnDemandIssuanceFundingMismatch::class)->handle(
        $intent,
        $observation,
    );
    $projection = app(OnDemandIssuanceFundingOrderPresenter::class)->present($order->refresh());

    expect($classification->reasonCode)->toBe('on_demand_issuance_underpayment')
        ->and($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Underfunded)
        ->and($order->voucher_id)->toBeNull()
        ->and(data_get($projection, 'order.can_cancel'))->toBeFalse()
        ->and(data_get($projection, 'monitor.eligible'))->toBeFalse()
        ->and(data_get($projection, 'lifecycle.message'))
        ->toContain('below the exact amount');
});

it('classifies an authoritative excess payment for review without issuing', function (): void {
    $user = actingAsTestUser(0);
    $order = issuanceFundingOrder($user, 'excess-payment-classification');
    $observation = onDemandFundingObservation(5_001);
    $intent = onDemandFundingIntent(
        $user->wallet()->where('slug', 'platform')->sole()->uuid,
        $observation,
        5_000,
    );
    $intent->forceFill(['status' => FundingIntentStatus::Verifying])->saveQuietly();
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();

    $classification = app(ClassifyOnDemandIssuanceFundingMismatch::class)->handle(
        $intent,
        $observation,
    );

    expect($classification->reasonCode)->toBe('on_demand_issuance_excess_payment')
        ->and($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::PaymentAmbiguous)
        ->and($order->voucher_id)->toBeNull()
        ->and($order->events()->where('event_type', 'payment_excess_requires_review')->exists())
        ->toBeTrue();
});

it('claims provider evidence once and permits an idempotent same-intent replay', function (): void {
    $user = actingAsTestUser(0);
    $observation = onDemandFundingObservation(5_000);
    $firstIntent = onDemandFundingIntent(
        $user->wallet()->where('slug', 'platform')->sole()->uuid,
        $observation,
        5_000,
    );
    $secondIntent = onDemandFundingIntent(
        $user->wallet()->where('slug', 'platform')->sole()->uuid,
        $observation,
        5_000,
    );
    $claims = app(ClaimFundingEvidence::class);

    $first = $claims->handle($firstIntent, $observation);
    $replayed = $claims->handle($firstIntent, $observation);

    expect($replayed->is($first))->toBeTrue()
        ->and(FundingEvidenceClaim::query()->count())->toBe(1)
        ->and(fn () => $claims->handle($secondIntent, $observation))
        ->toThrow(FundingEvidenceAlreadyClaimed::class);
});

it('does not claim funding evidence already applied to a voucher collection', function (): void {
    $user = actingAsTestUser(0);
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($user->wallet()->where('slug', 'platform')->sole()->uuid, $observation, 5_000);
    $voucher = issueVoucher(validVoucherInstructions());
    VoucherCollection::query()->create([
        'voucher_id' => $voucher->getKey(), 'collection_number' => 1, 'status' => 'collected',
        'requested_amount_minor' => 5_000, 'collected_amount_minor' => 5_000, 'currency' => 'PHP',
        'provider' => $observation->provider_code, 'provider_transaction_id' => $observation->provider_transaction_id,
    ]);

    expect(fn () => app(ClaimFundingEvidence::class)->handle($intent, $observation))
        ->toThrow(FundingEvidenceAlreadyClaimed::class)
        ->and(FundingEvidenceClaim::query()->count())->toBe(0);
});

it('serializes a funding claim against a concurrent voucher collection for the same provider evidence', function (): void {
    $driver = DB::connection()->getDriverName();
    if (! in_array($driver, ['mysql', 'pgsql'], true) || ! function_exists('pcntl_fork')) {
        test()->markTestSkipped('Requires a dedicated MySQL or PostgreSQL database and pcntl.');
    }
    $user = actingAsTestUser(0);
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($user->wallet()->where('slug', 'platform')->sole()->uuid, $observation, 5_000);
    $voucher = issueVoucher(validVoucherInstructions());
    DB::transaction(fn () => app(ProviderEvidenceLock::class)->acquire($observation->provider_code, $observation->provider_transaction_id));
    $configuration = config('database.connections.testing');
    $dsn = sprintf('%s:host=%s;port=%d;dbname=%s', $driver, $configuration['host'], $configuration['port'], $configuration['database']);
    $lock = new PDO($dsn, $configuration['username'], $configuration['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $lock->beginTransaction();
    $key = hash('sha256', implode("\0", [strtolower($observation->provider_code), $observation->provider_transaction_id]));
    $statement = $lock->prepare('select evidence_key from x_change_provider_evidence_locks where evidence_key = ? for update');
    $statement->execute([$key]);
    $channel = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($channel === false) {
        throw new RuntimeException('Unable to prepare the evidence race.');
    }
    $pid = pcntl_fork();
    if ($pid === 0) {
        fclose($channel[0]);
        DB::purge();
        fwrite($channel[1], 's');
        try {
            app(ClaimFundingEvidence::class)->handle($intent, $observation);
            fwrite($channel[1], 'unexpected');
        } catch (FundingEvidenceAlreadyClaimed) {
            fwrite($channel[1], 'blocked');
        }
        fclose($channel[1]);
        exit(0);
    }
    if ($pid < 0) {
        throw new RuntimeException('Unable to start the evidence race.');
    }
    fclose($channel[1]);
    fread($channel[0], 1);
    usleep(250_000);
    expect(pcntl_waitpid($pid, $status, WNOHANG))->toBe(0);
    $insert = $lock->prepare('insert into voucher_collections (voucher_id, collection_number, status, requested_amount_minor, collected_amount_minor, currency, provider, provider_transaction_id) values (?, 1, ?, 5000, 5000, ?, ?, ?)');
    $insert->execute([$voucher->getKey(), 'collected', 'PHP', $observation->provider_code, $observation->provider_transaction_id]);
    $lock->commit();
    $result = stream_get_contents($channel[0]);
    fclose($channel[0]);
    pcntl_waitpid($pid, $status);
    DB::purge();
    expect($result)->toBe('blocked')->and(pcntl_wexitstatus($status))->toBe(0)
        ->and(FundingEvidenceClaim::query()->count())->toBe(0);
});

it('refuses queued issuance after a provider reversal marker is recorded', function (): void {
    $user = actingAsTestUser(0);
    $order = issuanceFundingOrder($user, 'provider-reversal-race');
    $order->forceFill([
        'status' => PayCodeIssuanceFundingOrderStatus::IssuanceAttention,
        'treasury_hold_reference' => 'issuance-hold:reversed',
        'metadata' => [
            'provider_reversal' => [
                'observation_id' => 999,
                'status' => 'reversed',
            ],
        ],
    ])->saveQuietly();

    $job = new ResumeOnDemandPayCodeIssuanceJob($order->getKey());

    expect(fn () => app()->call([$job, 'handle']))
        ->toThrow(RuntimeException::class, 'blocked by a provider reversal')
        ->and($order->refresh()->status)
        ->toBe(PayCodeIssuanceFundingOrderStatus::IssuanceAttention)
        ->and($order->voucher_id)->toBeNull();
});

it('records an authoritative provider reversal before issuance and blocks the queued job', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent(
        $user->wallet()->where('slug', 'platform')->sole()->uuid,
        $observation,
        5_000,
    );
    $order = app(ReserveOnDemandIssuanceAmountLease::class)->handle(
        issuanceFundingOrder($user, 'authoritative-provider-reversal'),
    );
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();
    app(SettleVerifiedFundingIntent::class)->handle($intent);
    $reversal = onDemandFundingReversalObservation($observation);

    app(ReverseSettledFundingIntent::class)->handle($intent->refresh(), $reversal);
    $projection = app(OnDemandIssuanceFundingOrderPresenter::class)->present($order->refresh());

    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::IssuanceAttention)
        ->and(data_get($order->metadata, 'provider_reversal.observation_id'))
        ->toBe($reversal->getKey())
        ->and($order->events()->where(
            'event_type',
            'provider_reversal_blocked_issuance',
        )->exists())->toBeTrue()
        ->and(data_get($projection, 'order.can_cancel'))->toBeFalse()
        ->and($order->voucher_id)->toBeNull()
        ->and(fn () => app()->call([
            new ResumeOnDemandPayCodeIssuanceJob($order->getKey()),
            'handle',
        ]))->toThrow(RuntimeException::class, 'blocked by a provider reversal');
});

it('preserves an issued Pay Code while recording a later provider reversal', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent(
        $user->wallet()->where('slug', 'platform')->sole()->uuid,
        $observation,
        5_000,
    );
    $order = app(ReserveOnDemandIssuanceAmountLease::class)->handle(
        issuanceFundingOrder($user, 'post-issuance-provider-reversal'),
    );
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();
    app(SettleVerifiedFundingIntent::class)->handle($intent);
    $voucher = Voucher::query()->create([
        'code' => 'ODIF-REV1',
        'metadata' => ['source' => 'provider_reversal_test'],
    ]);
    $order->forceFill([
        'status' => PayCodeIssuanceFundingOrderStatus::Issued,
        'voucher_id' => $voucher->getKey(),
        'issued_at' => now(),
    ])->saveQuietly();
    $reversal = onDemandFundingReversalObservation($observation);

    app(ReverseSettledFundingIntent::class)->handle($intent->refresh(), $reversal);

    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Issued)
        ->and($order->voucher_id)->toBe($voucher->getKey())
        ->and(data_get($order->metadata, 'provider_reversal.observation_id'))
        ->toBe($reversal->getKey())
        ->and($order->events()->where(
            'event_type',
            'provider_reversal_recorded',
        )->exists())->toBeTrue();
});

it('restores the signed-in owner active funding order on quick generate reload', function (): void {
    $owner = actingAsTestUser(0);
    $order = issuanceFundingOrder($owner);

    $this->withHeader('X-Inertia', 'true')
        ->get(route('x-change.cockpit.quick-generate'))
        ->assertOk()
        ->assertJsonPath(
            'props.active_on_demand_funding_order.schema',
            'x-change.cockpit.on-demand-issuance-funding.v1',
        )
        ->assertJsonPath('props.active_on_demand_funding_order.order.reference', $order->reference)
        ->assertJsonPath('props.active_on_demand_funding_order.order.status', 'awaiting_payment');
});

it('permits provider destination-history fallback for on-demand issuance', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-09-29T14:00:00+00:00'));
    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingVerificationResolver = static function ($verification): ProviderFundingObservationData {
        expect($verification->fundingAddress)->toBe('915008422914050308952')
            ->and($verification->allowDestinationHistoryFallback)->toBeTrue();

        return new ProviderFundingObservationData(
            provider: 'netbank',
            providerTransactionId: '433061247',
            grossAmountMinor: 6_650,
            feeAmountMinor: 0,
            netAmountMinor: 6_650,
            currency: 'PHP',
            providerStatus: 'settled',
            verificationSource: 'netbank-corporate-account-transaction-history',
            payloadHash: hash('sha256', '433061247'),
            fundingAddress: 'sha256:'.hash('sha256', '113001000019'),
            providerAccountReference: 'sha256:'.hash('sha256', '113001000019'),
            occurredAt: new DateTimeImmutable('2026-09-29T13:56:36+00:00'),
            settledAt: new DateTimeImmutable('2026-09-29T13:56:36+00:00'),
            metadata: ['destination_verified' => true, 'verification_path' => 'corporate_account'],
        );
    };
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);
    $intent = fundingIntentAwaitingOnDemandBankTransfer();
    $owner = actingAsTestUser(0);
    issuanceFundingOrder($owner, 'destination-history-order')->forceFill(['funding_intent_id' => $intent->id])->saveQuietly();

    $verified = app(VerifyFundingIntent::class)->handle(
        $intent,
        new FundingIntentVerificationData(
            trigger: FundingVerificationTrigger::Operator,
            actorId: 'operator-1',
        ),
    );

    expect($verified->status)->toBe(FundingIntentStatus::Verified)
        ->and($verified->provider_transaction_id)->toBe('433061247')
        ->and($adapter->fundingVerifications)->toHaveCount(1)
        ->and($adapter->fundingVerifications[0]->fundingAddress)
        ->toBe('915008422914050308952')
        ->and($adapter->fundingVerifications[0]->observedAfter?->format(DATE_ATOM))
        ->toBe('2026-09-29T13:53:00+00:00')
        ->and($adapter->fundingVerifications[0]->observedBefore?->format(DATE_ATOM))
        ->toBe('2026-09-29T14:02:00+00:00')
        ->and(ProviderFundingObservation::query()->sole()->verification_source)
        ->toBe('netbank-corporate-account-transaction-history')
        ->and(data_get(ProviderFundingObservation::query()->sole()->metadata, 'verification_path'))
        ->toBe('corporate_account');

    $this->travelBack();
});

it('routes authoritative amount mismatches to explicit review states', function (
    int $observedAmountMinor,
    PayCodeIssuanceFundingOrderStatus $expectedOrderStatus,
    string $expectedReason,
    string $expectedOrderEvent,
): void {
    $user = actingAsTestUser(0);
    $order = issuanceFundingOrder($user, 'verified-mismatch-'.$observedAmountMinor);
    $order->forceFill([
        'required_amount_minor' => 6_650,
        'on_demand_amount_minor' => 6_650,
        'expected_payment_minor' => 6_650,
    ])->saveQuietly();
    $intent = fundingIntentAwaitingOnDemandBankTransfer();
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();
    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingVerificationResolver = static fn (): ProviderFundingObservationData => new ProviderFundingObservationData(
        provider: 'netbank',
        providerTransactionId: 'MISMATCH-'.$observedAmountMinor,
        grossAmountMinor: $observedAmountMinor,
        feeAmountMinor: 0,
        netAmountMinor: $observedAmountMinor,
        currency: 'PHP',
        providerStatus: 'settled',
        verificationSource: 'mismatch-test',
        payloadHash: hash('sha256', 'mismatch-'.$observedAmountMinor),
        fundingAddress: 'sha256:'.hash('sha256', '113001000019'),
        providerAccountReference: 'sha256:'.hash('sha256', '113001000019'),
        occurredAt: now()->subMinute()->toDateTimeImmutable(),
        settledAt: now()->toDateTimeImmutable(),
        metadata: ['destination_verified' => true],
    );
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);

    $result = app(VerifyFundingIntent::class)->handle(
        $intent,
        new FundingIntentVerificationData(
            trigger: FundingVerificationTrigger::Operator,
            actorId: 'operator-1',
        ),
    );

    expect($result->status)->toBe(FundingIntentStatus::Suspense)
        ->and($result->events()->where('event_type', $expectedReason)->exists())->toBeTrue()
        ->and($order->refresh()->status)->toBe($expectedOrderStatus)
        ->and($order->events()->where('event_type', $expectedOrderEvent)->exists())->toBeTrue()
        ->and($order->voucher_id)->toBeNull()
        ->and(FundingEvidenceClaim::query()->count())->toBe(0);
})->with([
    'underpayment' => [
        6_000,
        PayCodeIssuanceFundingOrderStatus::Underfunded,
        'on_demand_issuance_underpayment',
        'payment_underfunded',
    ],
    'excess payment' => [
        7_000,
        PayCodeIssuanceFundingOrderStatus::PaymentAmbiguous,
        'on_demand_issuance_excess_payment',
        'payment_excess_requires_review',
    ],
]);

it('recovers a paid on-demand order after expiry through independent approval exactly once', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $owner = actingAsTestUser(0);
    $wallet = $owner->wallet()->where('slug', 'platform')->sole();
    $order = issuanceFundingOrder($owner, 'paid-recovery-after-expiry');

    $this->travel(2)->minutes();
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    $intent->forceFill([
        'status' => FundingIntentStatus::Suspense,
        'created_by_type' => $owner::class,
        'created_by_id' => (string) $owner->getKey(),
    ])->saveQuietly();
    $order->forceFill([
        'funding_intent_id' => $intent->getKey(),
        'funding_basis' => OnDemandIssuanceFundingBasis::Shortfall,
        'status' => PayCodeIssuanceFundingOrderStatus::PaymentAmbiguous,
        'attention_at' => now(),
    ])->saveQuietly();
    $case = app(OpenFundingSuspenseCase::class)->handle(
        provider: 'netbank',
        reasonCode: 'on_demand_issuance_provider_evidence_mismatch',
        intent: $intent,
        observation: $observation,
    );

    $this->travel(31)->minutes();
    app(ExpireOnDemandIssuanceFundingOrder::class)->handle($order);

    expect(app(AssessPaidOnDemandIssuanceRecovery::class)->eligible($case->refresh()))->toBeTrue();
    $credential = app(CreatePartnerApiClient::class)->handle(name: 'Released reservation test', issuer: $owner, scopes: ['funded-orders:create']);
    $partner = PartnerApiClient::query()->where('reference', $credential->reference)->sole();
    $reservation = app(PartnerIssuanceReservationService::class)->reserve($partner, 'late-release', 'late-release-key', [
        'cash' => ['amount' => 50, 'currency' => 'PHP', 'validation' => ['mobile' => '09171234567']],
    ], 5000, 'PHP');
    DB::table('x_change_partner_issuance_reservations')->where('id', $reservation['id'])->update(['funding_order_id' => $order->getKey(), 'status' => 'released']);
    expect(app(AssessPaidOnDemandIssuanceRecovery::class)->eligible($case->refresh()))->toBeFalse();
    DB::table('x_change_partner_issuance_reservations')->where('id', $reservation['id'])->update(['status' => 'pending']);
    expect(app(AssessPaidOnDemandIssuanceRecovery::class)->eligible($case->refresh()))->toBeTrue();
    $readModel = app(FundingCockpitReadModelProvider::class)->forOperator($owner);
    expect(collect($readModel->suspense_cases)->firstWhere('reference', $case->reference))
        ->toMatchArray([
            'order_reference' => $order->reference,
            'allowed_actions' => ['recover_paid_on_demand_issuance'],
        ]);

    actingAsTestUser(0);
    $this->post(route('x-change.cockpit.funding.suspense.reconciliation-requests.store', [
        'case' => $case->reference,
    ]), [
        'action' => FundingReconciliationAction::RecoverPaidOnDemandIssuance->value,
    ])->assertForbidden();
    $this->actingAs($owner);

    $request = app(RequestFundingReconciliation::class)->handle(
        case: $case,
        action: FundingReconciliationAction::RecoverPaidOnDemandIssuance,
        actorType: $owner::class,
        actorId: (string) $owner->getKey(),
    );
    $pendingCard = collect(app(FundingCockpitReadModelProvider::class)->forOperator($owner)->suspense_cases)
        ->firstWhere('reference', $case->reference);
    expect($pendingCard['pending_request_reference'])->toBe($request->reference);
    expect(fn () => app(ApproveFundingReconciliation::class)->handle(
        $request,
        'operator',
        'checker-2',
    ))->toThrow(InvalidArgumentException::class, 'Only the Pay Code issuer');
    actingAsTestUser(0);
    $this->post(route('x-change.cockpit.funding.reconciliations.approve', [
        'reconciliationRequest' => $request->reference,
    ]))->assertForbidden();
    $this->actingAs($owner);
    $this->post(route('x-change.cockpit.funding.reconciliations.approve', [
        'reconciliationRequest' => $request->reference,
    ]))->assertRedirect(route('x-change.cockpit.funding.index'));
    $request = $case->reconciliationRequests()->sole();
    $approved = $request->refresh();
    $replayed = app(ApproveFundingReconciliation::class)->handle(
        $approved,
        $owner::class,
        (string) $owner->getKey(),
    );

    expect($replayed->is($approved))->toBeTrue()
        ->and($approved->result['outcome'])->toBe('pay_code_recovery_queued')
        ->and($approved->status)->toBe('executed')
        ->and($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Funded)
        ->and($order->funded_at)->not->toBeNull()
        ->and($order->voucher_id)->toBeNull()
        ->and($intent->refresh()->status)->toBe(FundingIntentStatus::Settled)
        ->and($case->refresh()->status)->toBe('resolved')
        ->and(FundingSettlement::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(1)
        ->and(FundingEvidenceClaim::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(1);

    Queue::assertPushed(ResumeOnDemandPayCodeIssuanceJob::class, 1);
});

it('lets the issuer complete an eligible paid order recovery in one request', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $owner = actingAsTestUser(0);
    $wallet = $owner->wallet()->where('slug', 'platform')->sole();
    $order = issuanceFundingOrder($owner, 'paid-recovery-one-request');

    $this->travel(2)->minutes();
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    $intent->forceFill([
        'status' => FundingIntentStatus::Suspense,
        'created_by_type' => $owner::class,
        'created_by_id' => (string) $owner->getKey(),
    ])->saveQuietly();
    $order->forceFill([
        'funding_intent_id' => $intent->getKey(),
        'status' => PayCodeIssuanceFundingOrderStatus::PaymentAmbiguous,
    ])->saveQuietly();
    $case = app(OpenFundingSuspenseCase::class)->handle(
        provider: 'netbank',
        reasonCode: 'on_demand_issuance_provider_evidence_mismatch',
        intent: $intent,
        observation: $observation,
    );

    $this->post(route('x-change.cockpit.funding.suspense.reconciliation-requests.store', [
        'case' => $case->reference,
    ]), [
        'action' => FundingReconciliationAction::RecoverPaidOnDemandIssuance->value,
    ])->assertRedirect(route('x-change.cockpit.funding.index'));

    expect($case->reconciliationRequests()->sole()->status)->toBe('executed')
        ->and($case->refresh()->status)->toBe('resolved')
        ->and($intent->refresh()->status)->toBe(FundingIntentStatus::Settled)
        ->and($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Funded);
    Queue::assertPushed(ResumeOnDemandPayCodeIssuanceJob::class, 1);
});

it('holds ambiguous reused-amount provider evidence without claiming or settling it', function (): void {
    $owner = actingAsTestUser(0);
    $order = issuanceFundingOrder($owner, 'ambiguous-verification-first');
    issuanceFundingOrder($owner, 'ambiguous-verification-second');
    $intent = fundingIntentAwaitingOnDemandBankTransfer();
    $intent->forceFill(['expected_amount_minor' => 5_000])->saveQuietly();
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();

    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingVerificationResolver = static fn (): ProviderFundingObservationData => new ProviderFundingObservationData(
        provider: 'netbank',
        providerTransactionId: 'REUSED-AMOUNT-AMBIGUOUS',
        grossAmountMinor: 5_000,
        feeAmountMinor: 0,
        netAmountMinor: 5_000,
        currency: 'PHP',
        providerStatus: 'settled',
        verificationSource: 'reused-amount-test',
        payloadHash: hash('sha256', 'reused-amount-test'),
        occurredAt: now()->toDateTimeImmutable(),
        settledAt: now()->toDateTimeImmutable(),
        metadata: ['destination_verified' => true],
    );
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);

    $result = app(VerifyFundingIntent::class)->handle($intent, new FundingIntentVerificationData(
        trigger: FundingVerificationTrigger::Operator,
        actorId: 'operator-1',
    ));

    expect($result->status)->toBe(FundingIntentStatus::Suspense)
        ->and(FundingEvidenceClaim::query()->count())->toBe(0)
        ->and(FundingSettlement::query()->count())->toBe(0)
        ->and(FundingSuspenseCase::query()->where('reason_code', 'on_demand_issuance_ambiguous_amount_reuse')->exists())->toBeTrue();
});

it('detects a settled payment for an expired issuance intent without claiming or posting it', function (): void {
    $user = actingAsTestUser(0);
    $order = issuanceFundingOrder($user, 'late-discovery-review');
    $intent = fundingIntentAwaitingOnDemandBankTransfer();
    $intent->forceFill([
        'status' => FundingIntentStatus::Expired,
        'expected_amount_minor' => 5_000,
        'expires_at' => now()->subHour(),
    ])->saveQuietly();
    $order->forceFill([
        'funding_intent_id' => $intent->getKey(),
        'status' => PayCodeIssuanceFundingOrderStatus::Expired,
    ])->saveQuietly();
    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingVerificationResolver = static fn (): ProviderFundingObservationData => new ProviderFundingObservationData(
        provider: 'netbank',
        providerTransactionId: 'LATE-DISCOVERY-REVIEW-1',
        grossAmountMinor: 5_000,
        feeAmountMinor: 0,
        netAmountMinor: 5_000,
        currency: 'PHP',
        providerStatus: 'settled',
        verificationSource: 'late-discovery-test',
        payloadHash: hash('sha256', 'late-discovery-payload'),
        occurredAt: now()->subHours(2)->toDateTimeImmutable(),
        settledAt: now()->toDateTimeImmutable(),
        metadata: ['destination_verified' => true],
    );
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);

    $result = app(VerifyFundingIntent::class)->handle($intent, new FundingIntentVerificationData(
        trigger: FundingVerificationTrigger::Schedule,
        actorId: 'funding-scheduler',
    ));

    expect($result->status)->toBe(FundingIntentStatus::Suspense)
        ->and(FundingEvidenceClaim::query()->count())->toBe(0)
        ->and(FundingSettlement::query()->count())->toBe(0)
        ->and(FundingSuspenseCase::query()->where('funding_intent_id', $intent->getKey())->exists())->toBeTrue()
        ->and(DB::table('x_change_funding_reconciliation_checks')->where('funding_intent_id', $intent->getKey())->value('last_outcome'))->toBe('review');
});

it('automatically recovers a uniquely matched timely issuance payment discovered after expiry', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $owner = actingAsTestUser(0);
    $wallet = $owner->wallet()->where('slug', 'platform')->sole();
    $order = issuanceFundingOrder($owner, 'automatic-paid-recovery');
    $this->travel(1)->minute();
    $occurredAt = now()->toDateTimeImmutable();
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    $intent->forceFill([
        'status' => FundingIntentStatus::Expired,
        'created_by_type' => $owner::class,
        'created_by_id' => (string) $owner->getKey(),
        'instructions_created_at' => $order->created_at,
        'expires_at' => $order->expires_at,
    ])->saveQuietly();
    $order->forceFill([
        'funding_intent_id' => $intent->getKey(),
        'status' => PayCodeIssuanceFundingOrderStatus::Expired,
    ])->saveQuietly();
    $this->travel(31)->minutes();

    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingVerificationResolver = static fn (): ProviderFundingObservationData => new ProviderFundingObservationData(
        provider: 'netbank',
        providerTransactionId: 'AUTOMATIC-LATE-RECOVERY-1',
        grossAmountMinor: 5_000,
        feeAmountMinor: 0,
        netAmountMinor: 5_000,
        currency: 'PHP',
        providerStatus: 'settled',
        verificationSource: 'late-recovery-test',
        payloadHash: hash('sha256', 'automatic-late-recovery'),
        occurredAt: $occurredAt,
        settledAt: $occurredAt,
        metadata: ['destination_verified' => true],
    );
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);

    $result = app(VerifyFundingIntent::class)->handle($intent, new FundingIntentVerificationData(
        trigger: FundingVerificationTrigger::Schedule,
        actorId: 'funding-scheduler',
    ));

    expect($result->status)->toBe(FundingIntentStatus::Settled)
        ->and($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Funded)
        ->and(FundingSettlement::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(1)
        ->and(FundingEvidenceClaim::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(1)
        ->and(DB::table('x_change_funding_reconciliation_checks')->where('funding_intent_id', $intent->getKey())->value('last_outcome'))->toBe('recovered');
    $replayed = app(VerifyFundingIntent::class)->handle($result, new FundingIntentVerificationData(
        trigger: FundingVerificationTrigger::Schedule,
        actorId: 'funding-scheduler',
    ));
    expect($replayed->status)->toBe(FundingIntentStatus::Settled)
        ->and(FundingSettlement::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(1)
        ->and(FundingEvidenceClaim::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(1);
    Queue::assertPushed(ResumeOnDemandPayCodeIssuanceJob::class, 1);
});

it('does not automatically recover late-discovered payments with ambiguous or cancelled instructions', function (bool $isCancelled): void {
    $owner = actingAsTestUser(0);
    $wallet = $owner->wallet()->where('slug', 'platform')->sole();
    $order = issuanceFundingOrder($owner, 'automatic-ambiguous-first');
    if (! $isCancelled) {
        $other = issuanceFundingOrder($owner, 'automatic-ambiguous-second');
        $other->forceFill(['connection_reference' => 'netbank-secondary'])->saveQuietly();
    }
    $this->travel(1)->minute();
    $occurredAt = now()->toDateTimeImmutable();
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    $intent->forceFill([
        'status' => $isCancelled ? FundingIntentStatus::Cancelled : FundingIntentStatus::Expired,
        'created_by_type' => $owner::class,
        'created_by_id' => (string) $owner->getKey(),
        'instructions_created_at' => $order->created_at,
        'expires_at' => $order->expires_at,
    ])->saveQuietly();
    $order->forceFill(['funding_intent_id' => $intent->getKey(), 'status' => PayCodeIssuanceFundingOrderStatus::Expired])->saveQuietly();
    $this->travel(31)->minutes();
    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingVerificationResolver = static fn (): ProviderFundingObservationData => new ProviderFundingObservationData(
        provider: 'netbank', providerTransactionId: 'AUTOMATIC-AMBIGUOUS-1', grossAmountMinor: 5_000,
        feeAmountMinor: 0, netAmountMinor: 5_000, currency: 'PHP', providerStatus: 'settled',
        verificationSource: 'late-recovery-test', payloadHash: hash('sha256', 'automatic-ambiguous'),
        occurredAt: $occurredAt, settledAt: $occurredAt, metadata: ['destination_verified' => true],
    );
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);

    $result = app(VerifyFundingIntent::class)->handle($intent, new FundingIntentVerificationData(
        trigger: FundingVerificationTrigger::Schedule, actorId: 'funding-scheduler',
    ));

    expect($result->status)->toBe(FundingIntentStatus::Suspense)
        ->and(FundingEvidenceClaim::query()->count())->toBe(0)
        ->and(FundingSettlement::query()->count())->toBe(0)
        ->and(DB::table('x_change_funding_reconciliation_checks')->where('funding_intent_id', $intent->getKey())->value('last_outcome'))->toBe('review');
})->with(['overlapping amount' => [false], 'cancelled intent' => [true]]);

it('keeps a closed issuance intent eligible for another check when no payment is observed', function (FundingIntentStatus $closedStatus): void {
    $intent = fundingIntentAwaitingOnDemandBankTransfer();
    $intent->forceFill(['status' => $closedStatus, 'expires_at' => now()->subHour()])->saveQuietly();
    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingVerificationResolver = static function (): never {
        throw new ProviderFundingNotObserved('No payment was observed.');
    };
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);

    $result = app(VerifyFundingIntent::class)->handle($intent, new FundingIntentVerificationData(
        trigger: FundingVerificationTrigger::Schedule,
        actorId: 'funding-scheduler',
    ));

    expect($result->status)->toBe($closedStatus)
        ->and(FundingSuspenseCase::query()->count())->toBe(0)
        ->and(DB::table('x_change_funding_reconciliation_checks')->where('funding_intent_id', $intent->getKey())->value('last_outcome'))->toBe('not_observed');
})->with([FundingIntentStatus::Expired, FundingIntentStatus::Cancelled]);

it('allows an operator to recheck a closed issuance after the automatic reconciliation window', function (): void {
    $intent = fundingIntentAwaitingOnDemandBankTransfer();
    $intent->forceFill(['status' => FundingIntentStatus::Expired, 'expires_at' => now()->subDays(9)])->saveQuietly();
    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingVerificationResolver = static function (): never {
        throw new ProviderFundingNotObserved('No payment was observed.');
    };
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);

    app(VerifyFundingIntent::class)->handle($intent, new FundingIntentVerificationData(trigger: FundingVerificationTrigger::Schedule, actorId: 'scheduler'));
    expect(DB::table('x_change_funding_reconciliation_checks')->where('funding_intent_id', $intent->getKey())->exists())->toBeFalse();
    app(VerifyFundingIntent::class)->handle($intent, new FundingIntentVerificationData(trigger: FundingVerificationTrigger::Operator, actorId: 'reviewer'));
    expect(DB::table('x_change_funding_reconciliation_checks')->where('funding_intent_id', $intent->getKey())->value('last_outcome'))->toBe('not_observed');
});

it('sends late evidence found by an operator outside the automatic window to review', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $owner = actingAsTestUser(0);
    $wallet = $owner->wallet()->where('slug', 'platform')->sole();
    $order = issuanceFundingOrder($owner, 'operator-late-review');
    $this->travel(1)->minute();
    $occurredAt = now()->toDateTimeImmutable();
    $observation = onDemandFundingObservation(5000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5000);
    $intent->forceFill(['status' => FundingIntentStatus::Expired, 'created_by_type' => $owner::class, 'created_by_id' => (string) $owner->getKey(), 'instructions_created_at' => $order->created_at, 'expires_at' => $order->expires_at])->saveQuietly();
    $order->forceFill(['funding_intent_id' => $intent->getKey(), 'status' => PayCodeIssuanceFundingOrderStatus::Expired])->saveQuietly();
    $this->travel(9)->days();
    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingVerificationResolver = static fn (): ProviderFundingObservationData => new ProviderFundingObservationData(
        provider: 'netbank', providerTransactionId: 'OPERATOR-LATE-TEST', grossAmountMinor: 5000, feeAmountMinor: 0,
        netAmountMinor: 5000, currency: 'PHP', providerStatus: 'settled', verificationSource: 'test',
        payloadHash: hash('sha256', 'operator-late-test'), occurredAt: $occurredAt, settledAt: $occurredAt,
        metadata: ['destination_verified' => true],
    );
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);
    $result = app(VerifyFundingIntent::class)->handle($intent, new FundingIntentVerificationData(trigger: FundingVerificationTrigger::Operator, actorId: 'reviewer'));
    expect($result->status)->toBe(FundingIntentStatus::Suspense)
        ->and(FundingSettlement::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(0)
        ->and(DB::table('x_change_funding_reconciliation_checks')->where('funding_intent_id', $intent->getKey())->value('last_outcome'))->toBe('review');
});

it('rechecks reused-amount attribution before settling a previously verified intent', function (): void {
    $owner = actingAsTestUser(0);
    $wallet = $owner->wallet()->where('slug', 'platform')->sole();
    $order = issuanceFundingOrder($owner, 'attribution-settlement-first');
    $other = issuanceFundingOrder($owner, 'attribution-settlement-second');
    $other->forceFill(['connection_reference' => 'netbank-secondary'])->saveQuietly();
    $observation = onDemandFundingObservation(5_000);
    $observation->forceFill(['occurred_at' => now()])->saveQuietly();
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();

    expect(fn () => app(SettleVerifiedFundingIntent::class)->handle($intent))
        ->toThrow(FundingSettlementDenied::class, 'cannot be uniquely attributed')
        ->and(FundingSettlement::query()->count())->toBe(0)
        ->and(FundingEvidenceClaim::query()->count())->toBe(0);
});

it('requires review when a reused transfer amount has overlapping payment windows', function (): void {
    $owner = actingAsTestUser(0);
    $first = issuanceFundingOrder($owner, 'attribution-first');
    $second = issuanceFundingOrder($owner, 'attribution-second');
    $second->forceFill(['connection_reference' => 'netbank-secondary'])->saveQuietly();
    $observation = onDemandFundingObservation(5_000);
    $observation->forceFill(['occurred_at' => now()])->saveQuietly();

    $assessment = app(AssessIssuanceFundingAttribution::class);

    expect($assessment->isUnambiguous($first, $observation))->toBeFalse();

    $second->forceFill([
        'created_at' => now()->addHour(),
        'expires_at' => now()->addHours(2),
    ])->saveQuietly();

    expect($assessment->isUnambiguous($first, $observation))->toBeTrue();

    $observation->forceFill(['occurred_at' => null])->saveQuietly();

    expect($assessment->isUnambiguous($first, $observation))->toBeFalse();
});

it('does not recover payment evidence that arrived after the order deadline', function (): void {
    $owner = actingAsTestUser(0);
    $wallet = $owner->wallet()->where('slug', 'platform')->sole();
    $order = issuanceFundingOrder($owner, 'late-recovery-denied');
    $order->forceFill(['expires_at' => now()->subMinutes(2)])->saveQuietly();
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    $intent->forceFill([
        'status' => FundingIntentStatus::Suspense,
        'created_by_type' => $owner::class,
        'created_by_id' => (string) $owner->getKey(),
    ])->saveQuietly();
    $order->forceFill([
        'funding_intent_id' => $intent->getKey(),
        'status' => PayCodeIssuanceFundingOrderStatus::PaymentAmbiguous,
    ])->saveQuietly();
    $case = app(OpenFundingSuspenseCase::class)->handle(
        provider: 'netbank',
        reasonCode: 'on_demand_issuance_provider_evidence_mismatch',
        intent: $intent,
        observation: $observation,
    );

    expect(app(AssessPaidOnDemandIssuanceRecovery::class)->eligible($case))->toBeFalse()
        ->and(fn () => app(RequestFundingReconciliation::class)->handle(
            case: $case,
            action: FundingReconciliationAction::RecoverPaidOnDemandIssuance,
            actorType: 'operator',
            actorId: 'maker-1',
        ))->toThrow(InvalidArgumentException::class, 'not eligible');
});

it('keeps a recovery in suspense when another intent already claimed its provider payment', function (): void {
    enableNetbankTreasuryForTests();
    $owner = actingAsTestUser(0);
    $wallet = $owner->wallet()->where('slug', 'platform')->sole();
    $order = issuanceFundingOrder($owner, 'claimed-recovery-denied');
    $this->travel(2)->minutes();
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    $intent->forceFill([
        'status' => FundingIntentStatus::Suspense,
        'created_by_type' => $owner::class,
        'created_by_id' => (string) $owner->getKey(),
    ])->saveQuietly();
    $order->forceFill([
        'funding_intent_id' => $intent->getKey(),
        'status' => PayCodeIssuanceFundingOrderStatus::PaymentAmbiguous,
    ])->saveQuietly();
    $case = app(OpenFundingSuspenseCase::class)->handle(
        provider: 'netbank',
        reasonCode: 'on_demand_issuance_provider_evidence_mismatch',
        intent: $intent,
        observation: $observation,
    );
    $otherIntent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    app(ClaimFundingEvidence::class)->handle($otherIntent, $observation);
    $request = app(RequestFundingReconciliation::class)->handle(
        case: $case,
        action: FundingReconciliationAction::RecoverPaidOnDemandIssuance,
        actorType: $owner::class,
        actorId: (string) $owner->getKey(),
    );

    expect(fn () => app(ApproveFundingReconciliation::class)->handle(
        $request,
        $owner::class,
        (string) $owner->getKey(),
    ))->toThrow(InvalidArgumentException::class, 'already belongs to another funding order')
        ->and($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::PaymentAmbiguous)
        ->and($intent->refresh()->status)->toBe(FundingIntentStatus::Suspense)
        ->and($case->refresh()->status)->toBe('open')
        ->and(FundingSettlement::query()->count())->toBe(0);
});

it('does not let an expired mismatched intent claim evidence for an exact replacement intent', function (): void {
    $user = actingAsTestUser(0);
    $expiredOrder = issuanceFundingOrder($user, 'expired-mismatched-intent');
    $replacementOrder = issuanceFundingOrder($user, 'exact-replacement-intent');

    $expiredOrder->forceFill([
        'expected_payment_minor' => 4_000,
        'status' => PayCodeIssuanceFundingOrderStatus::Expired,
        'expired_at' => now(),
    ])->saveQuietly();
    $replacementOrder->forceFill([
        'expected_payment_minor' => 4_001,
    ])->saveQuietly();

    $expiredIntent = fundingIntentAwaitingOnDemandBankTransfer();
    $replacementIntent = fundingIntentAwaitingOnDemandBankTransfer();
    $expiredIntent->forceFill(['expected_amount_minor' => 4_000])->saveQuietly();
    $replacementIntent->forceFill(['expected_amount_minor' => 4_001])->saveQuietly();
    $expiredOrder->forceFill(['funding_intent_id' => $expiredIntent->getKey()])->saveQuietly();
    $replacementOrder->forceFill(['funding_intent_id' => $replacementIntent->getKey()])->saveQuietly();

    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingVerificationResolver = static fn (): ProviderFundingObservationData => new ProviderFundingObservationData(
        provider: 'netbank',
        providerTransactionId: 'REPLACEMENT-EXACT-TX-1',
        grossAmountMinor: 4_001,
        feeAmountMinor: 0,
        netAmountMinor: 4_001,
        currency: 'PHP',
        providerStatus: 'settled',
        verificationSource: 'expired-intent-isolation-test',
        payloadHash: hash('sha256', 'replacement-exact-payload'),
        fundingAddress: 'sha256:'.hash('sha256', '113001000019'),
        providerAccountReference: 'sha256:'.hash('sha256', '113001000019'),
        occurredAt: now()->subMinute()->toDateTimeImmutable(),
        settledAt: now()->toDateTimeImmutable(),
        metadata: ['destination_verified' => true],
    );
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);
    $verification = new FundingIntentVerificationData(
        trigger: FundingVerificationTrigger::Operator,
        actorId: 'operator-1',
    );

    $expiredResult = app(VerifyFundingIntent::class)->handle($expiredIntent, $verification);

    expect($expiredResult->status)->toBe(FundingIntentStatus::Suspense)
        ->and(FundingEvidenceClaim::query()->count())->toBe(0);

    $replacementResult = app(VerifyFundingIntent::class)->handle($replacementIntent, $verification);

    expect($replacementResult->status)->toBe(FundingIntentStatus::Verified)
        ->and(FundingEvidenceClaim::query()->count())->toBe(1)
        ->and(FundingEvidenceClaim::query()->sole()->funding_intent_id)
        ->toBe($replacementIntent->getKey())
        ->and($replacementOrder->refresh()->status)
        ->toBe(PayCodeIssuanceFundingOrderStatus::AwaitingPayment)
        ->and($replacementOrder->voucher_id)->toBeNull();
});

it('reconciles pre-repair evidence to an exact expired replacement without reviving issuance', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->sole();
    $observation = onDemandFundingObservation(4_001);
    $sourceIntent = onDemandFundingIntent($wallet->uuid, $observation, 4_000);
    $targetIntent = onDemandFundingIntent($wallet->uuid, $observation, 4_001);
    $sourceIntent->forceFill(['status' => FundingIntentStatus::Suspense])->saveQuietly();
    $targetIntent->forceFill(['status' => FundingIntentStatus::Suspense])->saveQuietly();
    $sourceOrder = issuanceFundingOrder($user, 'pre-repair-source');
    $targetOrder = issuanceFundingOrder($user, 'pre-repair-target');

    foreach ([[$sourceOrder, $sourceIntent, 4_000], [$targetOrder, $targetIntent, 4_001]] as [
        $order,
        $intent,
        $amountMinor,
    ]) {
        $order->forceFill([
            'funding_intent_id' => $intent->getKey(),
            'expected_payment_minor' => $amountMinor,
            'status' => PayCodeIssuanceFundingOrderStatus::Expired,
            'expired_at' => now(),
        ])->saveQuietly();
    }

    $claim = app(ClaimFundingEvidence::class)->handle($sourceIntent, $observation);
    $sourceCase = app(OpenFundingSuspenseCase::class)->handle(
        provider: 'netbank',
        reasonCode: 'on_demand_issuance_excess_payment',
        intent: $sourceIntent,
        observation: $observation,
    );
    $targetCase = app(OpenFundingSuspenseCase::class)->handle(
        provider: 'netbank',
        reasonCode: 'on_demand_issuance_duplicate_evidence',
        intent: $targetIntent,
        observation: $observation,
    );
    $request = app(RequestFundingReconciliation::class)->handle(
        case: $targetCase,
        action: FundingReconciliationAction::MatchVerifiedObservation,
        actorType: 'operator',
        actorId: 'maker-1',
    );

    $approved = app(ApproveFundingReconciliation::class)->handle(
        $request,
        'operator',
        'checker-2',
    );
    $replayed = app(ApproveFundingReconciliation::class)->handle(
        $approved,
        'operator',
        'checker-2',
    );
    $supersession = FundingEvidenceClaimSupersession::query()->sole();

    expect($replayed->is($approved))->toBeTrue()
        ->and($approved->result)->toMatchArray([
            'outcome' => 'observation_matched_and_settled',
            'funding_evidence_claim_supersession_id' => $supersession->getKey(),
        ])->and($claim->refresh()->funding_intent_id)->toBe($sourceIntent->getKey())
        ->and($supersession->from_funding_intent_id)->toBe($sourceIntent->getKey())
        ->and($supersession->to_funding_intent_id)->toBe($targetIntent->getKey())
        ->and($supersession->provider_funding_observation_id)->toBe($observation->getKey())
        ->and(FundingEvidenceClaimSupersession::query()->count())->toBe(1)
        ->and($sourceIntent->refresh()->status)->toBe(FundingIntentStatus::Suspense)
        ->and($targetIntent->refresh()->status)->toBe(FundingIntentStatus::Settled)
        ->and($sourceCase->refresh()->status)->toBe('resolved')
        ->and($targetCase->refresh()->status)->toBe('resolved')
        ->and(FundingSettlement::query()->sole()->funding_intent_id)->toBe($targetIntent->getKey())
        ->and($sourceOrder->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Expired)
        ->and($sourceOrder->voucher_id)->toBeNull()
        ->and($targetOrder->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Expired)
        ->and($targetOrder->late_payment_disposition)->toBe('client_funds')
        ->and($targetOrder->voucher_id)->toBeNull()
        ->and($targetOrder->treasury_hold_reference)->toBeNull()
        ->and(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(4_001);

    Queue::assertNotPushed(ResumeOnDemandPayCodeIssuanceJob::class);

    expect(fn () => $supersession->update(['reason_code' => 'tampered']))
        ->toThrow(LogicException::class, 'are immutable')
        ->and(fn () => $supersession->delete())
        ->toThrow(LogicException::class, 'cannot be deleted');
});

it('refuses to supersede evidence while either issuance order remains active', function (): void {
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->sole();
    $observation = onDemandFundingObservation(4_001);
    $sourceIntent = onDemandFundingIntent($wallet->uuid, $observation, 4_000);
    $targetIntent = onDemandFundingIntent($wallet->uuid, $observation, 4_001);
    $sourceIntent->forceFill(['status' => FundingIntentStatus::Suspense])->saveQuietly();
    $targetIntent->forceFill(['status' => FundingIntentStatus::Suspense])->saveQuietly();
    $sourceOrder = issuanceFundingOrder($user, 'active-guard-source');
    $targetOrder = issuanceFundingOrder($user, 'active-guard-target');
    $sourceOrder->forceFill([
        'funding_intent_id' => $sourceIntent->getKey(),
        'expected_payment_minor' => 4_000,
        'status' => PayCodeIssuanceFundingOrderStatus::Expired,
        'expired_at' => now(),
    ])->saveQuietly();
    $targetOrder->forceFill([
        'funding_intent_id' => $targetIntent->getKey(),
        'expected_payment_minor' => 4_001,
    ])->saveQuietly();
    app(ClaimFundingEvidence::class)->handle($sourceIntent, $observation);
    app(OpenFundingSuspenseCase::class)->handle(
        provider: 'netbank',
        reasonCode: 'on_demand_issuance_excess_payment',
        intent: $sourceIntent,
        observation: $observation,
    );
    $targetCase = app(OpenFundingSuspenseCase::class)->handle(
        provider: 'netbank',
        reasonCode: 'on_demand_issuance_duplicate_evidence',
        intent: $targetIntent,
        observation: $observation,
    );
    $request = app(RequestFundingReconciliation::class)->handle(
        case: $targetCase,
        action: FundingReconciliationAction::MatchVerifiedObservation,
        actorType: 'operator',
        actorId: 'maker-1',
    );

    expect(fn () => app(ApproveFundingReconciliation::class)->handle(
        $request,
        'operator',
        'checker-2',
    ))->toThrow(
        InvalidArgumentException::class,
        'does not satisfy the guarded supersession contract',
    )->and(FundingEvidenceClaimSupersession::query()->count())->toBe(0)
        ->and(FundingSettlement::query()->count())->toBe(0)
        ->and($targetIntent->refresh()->status)->toBe(FundingIntentStatus::Suspense);
});

it('rejects one provider transaction from funding two issuance orders', function (): void {
    $user = actingAsTestUser(0);
    $secondOrder = issuanceFundingOrder($user, 'exclusive-provider-evidence-second');

    $secondOrder->forceFill([
        'required_amount_minor' => 6_650,
        'on_demand_amount_minor' => 6_650,
        'expected_payment_minor' => 6_650,
    ])->saveQuietly();

    $firstIntent = fundingIntentAwaitingOnDemandBankTransfer();
    $secondIntent = fundingIntentAwaitingOnDemandBankTransfer();
    $secondOrder->forceFill(['funding_intent_id' => $secondIntent->getKey()])->saveQuietly();
    $adapter = new FakeFundingProviderAdapter;
    $observationData = new ProviderFundingObservationData(
        provider: 'netbank',
        providerTransactionId: 'EXCLUSIVE-TX-1',
        grossAmountMinor: 6_650,
        feeAmountMinor: 0,
        netAmountMinor: 6_650,
        currency: 'PHP',
        providerStatus: 'settled',
        verificationSource: 'exclusive-evidence-test',
        payloadHash: hash('sha256', 'exclusive-evidence-payload'),
        fundingAddress: 'sha256:'.hash('sha256', '113001000019'),
        providerAccountReference: 'sha256:'.hash('sha256', '113001000019'),
        occurredAt: now()->subMinute()->toDateTimeImmutable(),
        settledAt: now()->toDateTimeImmutable(),
        metadata: ['destination_verified' => true],
    );
    $adapter->fundingVerificationResolver = static fn (): ProviderFundingObservationData => $observationData;
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);
    $verification = new FundingIntentVerificationData(
        trigger: FundingVerificationTrigger::Operator,
        actorId: 'operator-1',
    );

    $observation = app(RecordProviderFundingObservation::class)->handle($observationData);
    app(ClaimFundingEvidence::class)->handle($firstIntent, $observation);
    $second = app(VerifyFundingIntent::class)->handle($secondIntent, $verification);

    expect($second->status)->toBe(FundingIntentStatus::Suspense)
        ->and($second->events()->where(
            'event_type',
            'on_demand_issuance_duplicate_evidence',
        )->exists())->toBeTrue()
        ->and($secondOrder->refresh()->status)
        ->toBe(PayCodeIssuanceFundingOrderStatus::PaymentAmbiguous)
        ->and($secondOrder->events()->where(
            'event_type',
            'duplicate_provider_evidence_rejected',
        )->exists())->toBeTrue()
        ->and(FundingEvidenceClaim::query()->count())->toBe(1);
});

it('does not use corporate account fallback outside on-demand issuance', function (): void {
    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingVerificationResolver = static function (): never {
        throw new ProviderFundingNotObserved('No incoming QR transaction was observed.');
    };
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);
    $intent = fundingIntentAwaitingOnDemandBankTransfer();
    $intent->forceFill(['purpose' => FundingIntentPurpose::AccountFunding])->saveQuietly();

    $pending = app(VerifyFundingIntent::class)->handle(
        $intent,
        new FundingIntentVerificationData(
            trigger: FundingVerificationTrigger::Operator,
            actorId: 'operator-1',
        ),
    );

    expect($pending->status)->toBe(FundingIntentStatus::AwaitingFunds)
        ->and($adapter->fundingVerifications)->toHaveCount(1)
        ->and($adapter->fundingVerifications[0]->fundingAddress)
        ->toBe('915008422914050308952')
        ->and($adapter->fundingVerifications[0]->allowDestinationHistoryFallback)->toBeFalse();
});

it('cancels a paid cockpit order and releases its hold to the issuing Account exactly once', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->sole();
    $observation = onDemandFundingObservation(800);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 800);
    $order = issuanceFundingOrder($user);
    $order->forceFill([
        'account_reference' => 'wallet:'.$wallet->uuid,
        'required_amount_minor' => 800,
        'on_demand_amount_minor' => 800,
        'expected_payment_minor' => 800,
        'metadata' => ['source' => 'cockpit.quick-generate'],
    ])->saveQuietly();
    $order = app(ReserveOnDemandIssuanceAmountLease::class)->handle($order);
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();
    app(SettleVerifiedFundingIntent::class)->handle($intent);
    (new ResumeOnDemandPayCodeIssuanceJob($order->getKey()))->failed(new RuntimeException('failed'));
    $action = app(CancelPaidCockpitIssuanceToClientFunds::class);
    $other = actingAsTestUser(0);
    expect(fn () => $action->handle($order, $other))->toThrow(RuntimeException::class, 'issuing Account');
    $order->refresh()->forceFill(['metadata' => ['source' => 'cockpit.quick-generate', 'issuance_retry' => ['pending' => true]]])->saveQuietly();
    expect(fn () => $action->handle($order, $user))->toThrow(RuntimeException::class, 'not eligible');
    $order->forceFill(['metadata' => ['source' => 'cockpit.quick-generate']])->saveQuietly();
    expect(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(0);
    expect(fn () => app(TransitionPayCodeIssuanceFundingOrder::class)->handle(
        order: $order,
        status: PayCodeIssuanceFundingOrderStatus::Cancelled,
        eventType: 'funded_order_cancelled_to_client_funds',
        actorType: $user::class,
        actorId: (string) $user->getKey(),
        approvedFundedCancellation: true,
    ))->toThrow(RuntimeException::class, 'governed recovery');

    expect(fn () => DB::transaction(function () use ($action, $order, $user): void {
        $action->handle($order, $user);
        throw new RuntimeException('simulate rollback');
    }))->toThrow(RuntimeException::class, 'simulate rollback');
    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::IssuanceAttention)
        ->and(treasuryClientFundsLedger($user)->fresh()->getBalanceIntAttribute())->toBe(0)
        ->and(TreasuryAllocation::query()->where('allocation_reference', $order->treasury_hold_reference)->sole()->balance_minor)->toBe(800);

    $cancelled = $action->handle($order, $user);
    $action->handle($order, $user);
    expect($cancelled->status)->toBe(PayCodeIssuanceFundingOrderStatus::Cancelled)
        ->and($cancelled->voucher_id)->toBeNull()
        ->and(treasuryClientFundsLedger($user)->fresh()->getBalanceIntAttribute())->toBe(800)
        ->and(TreasuryAllocation::query()->where('allocation_reference', $order->treasury_hold_reference)->sole()->status)->toBe('released')
        ->and($order->events()->where('event_type', 'funded_order_cancelled_to_client_funds')->count())->toBe(1)
        ->and(FundingSettlement::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(1);
    expect(fn () => app()->call([new ResumeOnDemandPayCodeIssuanceJob($order->getKey()), 'handle']))
        ->toThrow(RuntimeException::class, 'not ready');
});

it('settles simulated partner funding and completes the reserved issuance once', function (): void {
    Queue::fake();
    Http::preventStrayRequests();
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $credential = app(CreatePartnerApiClient::class)->handle(
        name: 'Funded lifecycle', issuer: $user, scopes: ['funded-orders:create', 'pay-codes:issue'],
    );
    $client = PartnerApiClient::query()->where('reference', $credential->reference)->sole();
    $instructions = [
        'cash' => ['amount' => 50, 'currency' => 'PHP', 'validation' => ['mobile' => '09171234567']],
        'metadata' => ['custom' => ['external_reference' => 'funded-worker-1']],
        '_meta' => [],
    ];
    $reservations = app(PartnerIssuanceReservationService::class);
    $reservation = $reservations->reserve($client, 'funded-worker-1', 'funded-worker-key', $instructions, 5000, 'PHP');
    data_set($instructions, '_meta.partner_issuance_reservation_id', $reservation['id']);
    $wallet = $user->wallet()->where('slug', 'platform')->sole();
    $observation = onDemandFundingObservation(5000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5000);
    $order = issuanceFundingOrder($user);
    $order->forceFill(['instructions_ciphertext' => $instructions])->saveQuietly();
    $reservations->bindToOrder($reservation['id'], $order->refresh());
    $order = app(ReserveOnDemandIssuanceAmountLease::class)->handle($order);
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();
    app(SettleVerifiedFundingIntent::class)->handle($intent);

    $voucher = new Voucher(['code' => 'PARTNER-WORKER', 'metadata' => ['instructions' => $instructions]]);
    $voucher->owner()->associate($user);
    $voucher->save();
    $result = new GeneratePayCodeResultData(
        voucher_id: $voucher->getKey(), code: $voucher->code, amount: 50, currency: 'PHP',
        issuer: new IssuerData(id: $user->getKey()),
        cost: new PricingEstimateData(currency: 'PHP', pay_code_value: 50, account_debit: 50),
        wallet: [], debit: new DebitData(id: 99, amount: 50),
        links: new PayCodeLinksData(redeem: 'https://example.test/x/claim/PARTNER-WORKER', redeem_path: '/x/claim/PARTNER-WORKER'),
    );
    $generate = Mockery::mock(GeneratePayCode::class);
    $generate->shouldReceive('handleFunded')->once()->andReturn($result);
    app()->instance(GeneratePayCode::class, $generate);
    $balances = Mockery::mock(AccountBalanceReadModelContract::class);
    $balances->shouldReceive('providerBalanceMinor')->andReturn(5000);
    app()->instance(AccountBalanceReadModelContract::class, $balances);
    Gate::define('x-change.manage-account-lifecycle', fn () => true);
    app(AccountLifecycle::class)->transition($user, $user, 'suspended', 'Test suspension after funding');
    $job = new ResumeOnDemandPayCodeIssuanceJob($order->getKey());
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);
    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Issued)
        ->and(DB::table('x_change_partner_issuance_reservations')->where('id', $reservation['id'])->value('status'))->toBe('completed')
        ->and(PartnerApiPayCodeReference::query()->where('external_reference', 'funded-worker-1')->count())->toBe(1)
        ->and(FundingSettlement::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(1);
});

it('recovers an underquoted paid settlement only after the missing principal is available', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->sole();
    $observation = onDemandFundingObservation(800);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 800);
    $order = issuanceFundingOrder($user);
    $order->forceFill([
        'instructions_ciphertext' => ['cash' => ['amount' => 50, 'currency' => 'PHP'], 'voucher_type' => 'settlement', 'target_amount' => 60, 'fee_bearer' => 'issuer'],
        'pricing_snapshot_ciphertext' => ['account_debit' => 8, 'customer_charge_minor' => 800],
        'required_amount_minor' => 800,
        'on_demand_amount_minor' => 800,
        'expected_payment_minor' => 800,
    ])->saveQuietly();
    $order = app(ReserveOnDemandIssuanceAmountLease::class)->handle($order);
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();
    app(SettleVerifiedFundingIntent::class)->handle($intent);
    (new ResumeOnDemandPayCodeIssuanceJob($order->getKey()))->failed(new RuntimeException('insufficient funds'));

    $available = 0;
    $balances = Mockery::mock(AccountBalanceReadModelContract::class);
    $balances->shouldReceive('providerBalanceMinor')->andReturnUsing(function () use (&$available): ?int {
        return $available;
    });
    app()->instance(AccountBalanceReadModelContract::class, $balances);
    $retry = app(RequestOnDemandPayCodeIssuanceRetry::class);
    $status = $retry->availability($order->refresh());
    expect($status['eligible'])->toBeFalse()
        ->and($status['additional_client_funds_minor'])->toBe(5000)
        ->and($status['attempts_remaining'])->toBe(2);
    expect(fn () => $retry->handle($order, 'issuer', (string) $user->getKey()))->toThrow(ConflictHttpException::class);
    expect(data_get($order->refresh()->metadata, 'issuance_retry.count', 0))->toBe(0);

    $available = null;
    expect($retry->availability($order->refresh()))->toMatchArray([
        'eligible' => false,
        'funding_balance_unavailable' => true,
        'additional_client_funds_minor' => null,
    ]);

    $available = 5000;
    expect($retry->availability($order->refresh())['eligible'])->toBeTrue();
    $retry->handle($order, 'issuer', (string) $user->getKey());
    expect(data_get($order->refresh()->metadata, 'issuance_retry.pending'))->toBeTrue()
        ->and($order->events()->where('event_type', 'manual_issuance_retry_requested')->count())->toBe(1)
        ->and(TreasuryAllocation::query()->where('allocation_reference', $order->treasury_hold_reference)->sole()->balance_minor)->toBe(800);
    expect(fn () => $retry->handle($order, 'issuer', (string) $user->getKey()))->toThrow(ConflictHttpException::class);

    $job = new ResumeOnDemandPayCodeIssuanceJob($order->getKey());
    $available = 800;
    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'required=5800');
    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::IssuanceAttention)
        ->and(TreasuryAllocation::query()->where('allocation_reference', $order->treasury_hold_reference)->sole()->balance_minor)->toBe(800);

    $voucher = Voucher::query()->create(['code' => 'RECOVERY-TEST', 'metadata' => ['instructions' => []]]);
    $result = new GeneratePayCodeResultData(
        voucher_id: $voucher->getKey(),
        code: $voucher->code,
        amount: 50,
        currency: 'PHP',
        issuer: new IssuerData(id: $user->getKey()),
        cost: new PricingEstimateData(currency: 'PHP', pay_code_value: 50, account_debit: 58),
        wallet: ['balance_before' => 58, 'balance_after' => 0],
        debit: new DebitData(id: 99, amount: 58),
        links: new PayCodeLinksData(redeem: 'https://example.test/x/claim/RECOVERY-TEST', redeem_path: '/x/claim/RECOVERY-TEST'),
    );
    $generate = Mockery::mock(GeneratePayCode::class);
    $generate->shouldReceive('handleFunded')->once()->andReturn($result);
    app()->instance(GeneratePayCode::class, $generate);
    $available = 5800;
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);
    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Issued)
        ->and($order->voucher_id)->toBe($voucher->getKey())
        ->and(FundingSettlement::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(1)
        ->and($order->events()->where('event_type', 'pay_code_issued')->count())->toBe(1);
});

it('admits one durable payer retry after terminal issuance failure and enforces the retry budget', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->sole();
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    $order = app(ReserveOnDemandIssuanceAmountLease::class)->handle(issuanceFundingOrder($user));
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();
    app(SettleVerifiedFundingIntent::class)->handle($intent);
    $order->refresh();
    $job = new ResumeOnDemandPayCodeIssuanceJob($order->getKey());

    $order->refresh()->forceFill(['metadata' => ['provider_reversal' => ['detected' => true]]])->saveQuietly();
    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'provider reversal');
    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Funded);
    $order->forceFill(['metadata' => []])->saveQuietly();
    $job->failed(new RuntimeException('Automatic issuance attempts exhausted'));
    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::IssuanceAttention);
    $retry = app(RequestOnDemandPayCodeIssuanceRetry::class);
    $hold = TreasuryAllocation::query()
        ->where('allocation_reference', $order->treasury_hold_reference)
        ->sole();
    $hold->update(['balance_minor' => 0]);
    expect($retry->availability($order->refresh())['eligible'])->toBeFalse();
    $hold->update(['balance_minor' => $order->required_amount_minor]);

    $blockedMetadata = (array) $order->metadata;
    $blockedMetadata['provider_reversal'] = ['detected' => true];
    $order->forceFill(['metadata' => $blockedMetadata])->saveQuietly();
    expect($retry->availability($order->refresh())['eligible'])->toBeFalse();
    $order->forceFill(['metadata' => []])->saveQuietly();

    $first = $retry->handle($order, 'public-issuance-guest', 'session-1');

    expect($retry->availability($first)['eligible'])->toBeFalse()
        ->and($retry->availability($first)['pending'])->toBeTrue()
        ->and(data_get($first->metadata, 'issuance_retry.count'))->toBe(1)
        ->and($first->events()->where('event_type', 'manual_issuance_retry_requested')->count())->toBe(1);

    expect(fn () => $retry->handle($first, 'public-issuance-guest', 'session-1'))
        ->toThrow(ConflictHttpException::class);

    $this->artisan('xchange:funding:dispatch-issuance-retries')->assertSuccessful();
    Queue::assertPushed(ResumeOnDemandPayCodeIssuanceJob::class);

    $job->failed(new RuntimeException('Temporary issuance failure'));
    $afterFailure = $order->refresh();
    expect(data_get($afterFailure->metadata, 'issuance_retry.pending'))->toBeFalse()
        ->and($afterFailure->status)->toBe(PayCodeIssuanceFundingOrderStatus::IssuanceAttention)
        ->and($retry->availability($afterFailure)['eligible'])->toBeFalse();

    $this->travel(61)->seconds();
    $second = $retry->handle($afterFailure, 'public-issuance-guest', 'session-1');
    expect(data_get($second->metadata, 'issuance_retry.count'))->toBe(2)
        ->and($retry->availability($second)['attempts_remaining'])->toBe(0);

    $job->failed(new RuntimeException('Persistent issuance failure'));
    expect($retry->availability($order->refresh())['eligible'])->toBeFalse();
    $this->travel(61)->seconds();
    expect(fn () => $retry->handle($order->refresh(), 'public-issuance-guest', 'session-1'))
        ->toThrow(ConflictHttpException::class);
});

it('resumes an expired issuance-attention order whose provider payment was already held', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->sole();
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    $order = app(ReserveOnDemandIssuanceAmountLease::class)->handle(
        issuanceFundingOrder($user),
    );
    $instructions = $order->instructions_ciphertext;
    $instructions['issuer_invoice_draft'] = 'test-invoice-draft';
    $instructions['issuer_invoice_drafts'] = ['test-draft-1', 'test-draft-2'];
    $instructions['payment_details'] = ['description' => 'Order', 'documents' => [['id' => 'doc-1'], ['id' => 'doc-2']]];
    $instructions['_meta']['idempotency_key'] = 'test-invoice-order';
    $order->forceFill([
        'funding_intent_id' => $intent->getKey(),
        'instructions_ciphertext' => $instructions,
    ])->saveQuietly();

    app(SettleVerifiedFundingIntent::class)->handle($intent);

    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Funded)
        ->and($order->treasury_hold_reference)->not->toBeNull()
        ->and($order->amount_lease_active_key)->toBeNull()
        ->and($order->amount_lease_released_at)->not->toBeNull()
        ->and(data_get($order->metadata, 'amount_lease_residual'))->toMatchArray([
            'hold_reference' => null,
            'amount_minor' => 0,
            'currency' => 'PHP',
            'status' => 'not_required',
        ])
        ->and(TreasuryAllocation::query()
            ->where('external_reference', 'issuance-funding-order:'.$order->reference)
            ->count())->toBe(1)
        ->and(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(0);

    Queue::assertPushed(
        ResumeOnDemandPayCodeIssuanceJob::class,
        fn (ResumeOnDemandPayCodeIssuanceJob $job): bool => $job->fundingOrderId === $order->getKey(),
    );

    $order->forceFill([
        'status' => PayCodeIssuanceFundingOrderStatus::IssuanceAttention,
        'attention_at' => now(),
        'expires_at' => now()->subMinute(),
    ])->saveQuietly();

    $afterExpiryCheck = app(ExpireOnDemandIssuanceFundingOrder::class)->handle($order);
    expect($afterExpiryCheck->status)->toBe(PayCodeIssuanceFundingOrderStatus::IssuanceAttention)
        ->and($afterExpiryCheck->expired_at)->toBeNull()
        ->and(TreasuryAllocation::query()
            ->where('allocation_reference', $order->treasury_hold_reference)
            ->sole()->balance_minor)->toBe(5_000);

    $voucher = Voucher::query()->create([
        'code' => 'ODIF-4242',
        'metadata' => ['source' => 'on_demand_issuance_test', 'instructions' => ['metadata' => ['custom' => ['stamp_provider' => 'netbank']]]],
    ]);
    $result = new GeneratePayCodeResultData(
        voucher_id: $voucher->getKey(),
        code: 'ODIF-4242',
        amount: 50,
        currency: 'PHP',
        issuer: new IssuerData(id: $user->getKey()),
        cost: new PricingEstimateData(currency: 'PHP', pay_code_value: 50, account_debit: 50),
        wallet: ['balance_before' => 50, 'balance_after' => 0],
        debit: new DebitData(id: 99, amount: 50),
        links: new PayCodeLinksData(
            redeem: 'https://example.test/x/claim/ODIF-4242',
            redeem_path: '/x/claim/ODIF-4242',
        ),
    );
    $generate = Mockery::mock(GeneratePayCode::class);
    $generate->shouldReceive('handleFunded')
        ->once()
        ->with(Mockery::on(
            fn (array $instructions): bool => data_get($instructions, '_meta.on_demand_funding_order') === $order->reference
                && data_get($instructions, 'metadata.issuer_id') === (string) $user->getKey()
                && data_get($instructions, 'issuer_invoice_draft') === 'test-invoice-draft'
                && data_get($instructions, 'issuer_invoice_drafts') === ['test-draft-1', 'test-draft-2']
                && data_get($instructions, 'payment_details.documents.1.id') === 'doc-2'
                && data_get($instructions, '_meta.idempotency_key') === 'test-invoice-order',
        ), Mockery::type(PayCodeIssuanceFundingOrder::class))
        ->andReturn($result);
    app()->instance(GeneratePayCode::class, $generate);

    $job = new ResumeOnDemandPayCodeIssuanceJob($order->getKey());
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Issued)
        ->and($order->voucher_id)->toBe($voucher->getKey())
        ->and($order->voucher->is($voucher))->toBeTrue()
        ->and($order->events()->pluck('event_type')->all())->toBe([
            'prepared',
            'transfer_amount_leased',
            'funding_verified_and_held',
            'issuance_started',
            'pay_code_issued',
        ]);

    $projection = app(OnDemandIssuanceFundingOrderPresenter::class)->present($order->refresh());
    expect(data_get($projection, 'lifecycle.current'))->toBe('pay_code_ready')
        ->and(data_get($projection, 'order.voucher.code'))->toBe('ODIF-4242')
        ->and(data_get($projection, 'order.voucher.stamp_provider'))->toBe('netbank')
        ->and(data_get($projection, 'order.voucher.amount'))->toBe(50.0)
        ->and(data_get($projection, 'order.voucher.currency'))->toBe('PHP')
        ->and(data_get($projection, 'order.voucher.claim_qr'))->toStartWith('data:image/png;base64,')
        ->and(data_get($projection, 'order.voucher.qr_artifacts.direct_claim.kind'))->toBe('pay_code')
        ->and(data_get($projection, 'order.voucher.qr_artifacts.claim_entry.kind'))->toBe('claim_entry')
        ->and(data_get($projection, 'order.voucher.qr_artifacts.claim_entry.identifier'))->toBe('ODIF-4242')
        ->and(data_get($projection, 'order.voucher.share_card_url'))->toBeString()
        ->and(data_get($projection, 'order.receipt.order_reference'))->toBe($order->reference)
        ->and(data_get($projection, 'order.receipt.issued_at'))->not->toBeNull();
});

it('contains a leased transfer amount adjustment outside spendable client funds', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->sole();
    app(ReserveOnDemandIssuanceAmountLease::class)->handle(
        issuanceFundingOrder($user, 'amount-lease-collision'),
    );
    $order = app(ReserveOnDemandIssuanceAmountLease::class)->handle(
        issuanceFundingOrder($user, 'amount-lease-residual'),
    );
    $observation = onDemandFundingObservation($order->expected_payment_minor);
    $intent = onDemandFundingIntent(
        $wallet->uuid,
        $observation,
        $order->expected_payment_minor,
    );
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();

    $settlement = app(SettleVerifiedFundingIntent::class)->handle($intent);
    $order->refresh();
    $residualHoldReference = 'issuance-amount-lease-residual:'.mb_strtolower($order->reference);
    $mainHold = TreasuryAllocation::query()
        ->where('allocation_reference', $order->treasury_hold_reference)
        ->sole();
    $residualHold = TreasuryAllocation::query()
        ->where('allocation_reference', $residualHoldReference)
        ->sole();
    $payCodeReserve = TreasuryPosition::query()
        ->whereMorphedTo('principal', $user)
        ->where('provider', 'netbank')
        ->where('purpose', TreasuryPositionPurpose::PayCodeReserve)
        ->sole();
    $payCodeReserveLedger = Wallet::query()
        ->findOrFail($payCodeReserve->internal_ledger_id);
    $externalReference = 'issuance-funding-order:'.$order->reference;
    $operationCount = TreasuryPositionOperation::query()
        ->where('external_reference', $externalReference)
        ->count();
    $fundingEvent = $order->events()
        ->where('event_type', 'funding_verified_and_held')
        ->sole();

    expect($order->reconciliation_adjustment_minor)->toBe(1)
        ->and($order->expected_payment_minor)->toBe(5_001)
        ->and($order->status)->toBe(PayCodeIssuanceFundingOrderStatus::Funded)
        ->and(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(0)
        ->and($payCodeReserveLedger->getBalanceIntAttribute())->toBe(5_001)
        ->and($mainHold->balance_minor)->toBe(5_000)
        ->and($residualHold->balance_minor)->toBe(1)
        ->and(data_get($order->metadata, 'amount_lease_residual'))->toMatchArray([
            'hold_reference' => $residualHoldReference,
            'amount_minor' => 1,
            'currency' => 'PHP',
            'status' => 'contained',
        ])->and(data_get($fundingEvent->metadata, 'residual_client_funds_minor'))->toBe(0)
        ->and(data_get($fundingEvent->metadata, 'contained_amount_lease_adjustment_minor'))->toBe(1)
        ->and(data_get($fundingEvent->metadata, 'amount_lease_residual_hold_reference'))
        ->toBe($residualHoldReference)
        ->and($operationCount)->toBe(2);

    $replayed = app(SettleVerifiedFundingIntent::class)->handle($intent->refresh());

    expect($replayed->is($settlement))->toBeTrue()
        ->and(FundingSettlement::query()->count())->toBe(1)
        ->and(TreasuryAllocation::query()->whereIn('allocation_reference', [
            $order->treasury_hold_reference,
            $residualHoldReference,
        ])->count())->toBe(2)
        ->and(TreasuryPositionOperation::query()
            ->where('external_reference', $externalReference)
            ->count())->toBe($operationCount)
        ->and(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(0)
        ->and($payCodeReserveLedger->refresh()->getBalanceIntAttribute())->toBe(5_001);

    $voucher = Voucher::query()->create([
        'code' => 'ODIF-RS01',
        'metadata' => ['source' => 'amount_lease_residual_test'],
    ]);
    $result = new GeneratePayCodeResultData(
        voucher_id: $voucher->getKey(),
        code: 'ODIF-RS01',
        amount: 50,
        currency: 'PHP',
        issuer: new IssuerData(id: $user->getKey()),
        cost: new PricingEstimateData(currency: 'PHP', pay_code_value: 50, account_debit: 50),
        wallet: ['balance_before' => 50, 'balance_after' => 0],
        debit: new DebitData(id: 100, amount: 50),
        links: new PayCodeLinksData(
            redeem: 'https://example.test/x/claim/ODIF-RS01',
            redeem_path: '/x/claim/ODIF-RS01',
        ),
    );
    $generate = Mockery::mock(GeneratePayCode::class);
    $generate->shouldReceive('handleFunded')->once()->andReturn($result);
    app()->instance(GeneratePayCode::class, $generate);
    $job = new ResumeOnDemandPayCodeIssuanceJob($order->getKey());

    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Issued)
        ->and($order->voucher_id)->toBe($voucher->getKey())
        ->and($mainHold->refresh()->balance_minor)->toBe(0)
        ->and($mainHold->status)->toBe('depleted')
        ->and($residualHold->refresh()->balance_minor)->toBe(1)
        ->and($residualHold->status)->toBe('active')
        ->and($payCodeReserveLedger->refresh()->getBalanceIntAttribute())->toBe(1);

    $entry = [
        'operation_id' => (int) $residualHold->backing_position_operation_id,
        'order' => $order->reference,
        'amount_minor' => 1,
        'evidence' => 'fixture-residual-disposition',
    ];
    $close = fn (array $approved) => app(\LBHurtado\XChange\Services\Treasury\CloseFundingResidualForCutover::class)->run(
        $approved, $order->connection_reference, str_repeat('f', 64),
    );
    expect(fn () => DB::transaction(fn () => $close([...$entry, 'amount_minor' => 2])))
        ->toThrow(DomainException::class, 'approved terminal order');
    expect(fn () => DB::transaction(function () use ($close, $entry): void {
        $close($entry);
        throw new RuntimeException('fixture residual rollback');
    }))->toThrow(RuntimeException::class, 'fixture residual rollback');
    expect($residualHold->refresh()->balance_minor)->toBe(1);
    DB::transaction(fn () => $close($entry));
    expect($residualHold->refresh()->balance_minor)->toBe(0)
        ->and($residualHold->status)->toBe('released')
        ->and($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Issued);
});


it('rolls back settlement when the leased transfer adjustment drifts', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->sole();
    app(ReserveOnDemandIssuanceAmountLease::class)->handle(
        issuanceFundingOrder($user, 'amount-lease-drift-collision'),
    );
    $order = app(ReserveOnDemandIssuanceAmountLease::class)->handle(
        issuanceFundingOrder($user, 'amount-lease-drift'),
    );
    $observation = onDemandFundingObservation(5_002);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_002);
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();

    expect(fn () => app(SettleVerifiedFundingIntent::class)->handle($intent))
        ->toThrow(
            RuntimeException::class,
            'settled amount does not match the leased issuance payment amount',
        );

    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::AwaitingPayment)
        ->and($order->treasury_hold_reference)->toBeNull()
        ->and($intent->refresh()->status)->toBe(FundingIntentStatus::Verified)
        ->and(FundingEvidenceClaim::query()->count())->toBe(0)
        ->and(FundingSettlement::query()->count())->toBe(0)
        ->and(TreasuryAllocation::query()->count())->toBe(0)
        ->and(TreasuryPositionOperation::query()->count())->toBe(0)
        ->and(TreasuryPosition::query()->whereMorphedTo('principal', $user)->count())->toBe(0);

    Queue::assertNothingPushed();
});

it('contains a shortfall lease adjustment in a separate bounded hold', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->sole();
    $positions = app(TreasuryAccountPortfolioProvisioningContract::class)
        ->provision($user, ['netbank-primary'])
        ->positions;
    $clientFunds = collect($positions)->first(
        static fn ($position): bool => $position->purpose === TreasuryPositionPurpose::ClientFunds,
    );
    $payCodeReserve = collect($positions)->first(
        static fn ($position): bool => $position->purpose === TreasuryPositionPurpose::PayCodeReserve,
    );
    $openingObservation = onDemandFundingObservation(3_000);
    $openingIntent = onDemandFundingIntent($wallet->uuid, $openingObservation, 3_000);
    $openingIntent->forceFill(['purpose' => FundingIntentPurpose::AccountFunding])->saveQuietly();
    app(SettleVerifiedFundingIntent::class)->handle($openingIntent);
    expect(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(3_000);
    $order = issuanceFundingOrder($user, 'shortfall-amount-lease-residual');
    $holdReference = 'issuance-hold:shortfall-amount-lease-residual';
    $order->forceFill([
        'funding_basis' => OnDemandIssuanceFundingBasis::Shortfall,
        'reserved_client_funds_minor' => 3_000,
        'on_demand_amount_minor' => 2_000,
        'reconciliation_adjustment_minor' => 1,
        'expected_payment_minor' => 2_001,
        'treasury_hold_reference' => $holdReference,
        'amount_lease_active_key' => hash('sha256', 'shortfall-amount-lease-residual'),
        'amount_lease_reserved_at' => now(),
    ])->saveQuietly();
    app(TreasuryHoldOperationContract::class)->place(new TreasuryHoldPlacementData(
        operationReference: 'issuance-hold-place:'.$order->reference,
        holdReference: $holdReference,
        sourcePositionReference: $clientFunds->positionReference,
        heldPositionReference: $payCodeReserve->positionReference,
        amountMinor: 3_000,
        currency: 'PHP',
        idempotencyKey: 'issuance-hold-place-key:'.$order->reference,
        externalReference: 'issuance-funding-order:'.$order->reference,
        maximumAmountMinor: 5_000,
        replenishable: true,
        metadata: ['funding_order_reference' => $order->reference],
    ));
    $observation = onDemandFundingObservation(2_001);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 2_001);
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();

    app(SettleVerifiedFundingIntent::class)->handle($intent);
    $order->refresh();
    $mainHold = TreasuryAllocation::query()
        ->where('allocation_reference', $order->treasury_hold_reference)
        ->sole();
    $residualHold = TreasuryAllocation::query()
        ->where('allocation_reference', data_get(
            $order->metadata,
            'amount_lease_residual.hold_reference',
        ))->sole();

    expect($order->status)->toBe(PayCodeIssuanceFundingOrderStatus::Funded)
        ->and(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe(0)
        ->and($mainHold->initial_amount_minor)->toBe(3_000)
        ->and($mainHold->maximum_amount_minor)->toBe(5_000)
        ->and($mainHold->balance_minor)->toBe(5_000)
        ->and($residualHold->initial_amount_minor)->toBe(1)
        ->and($residualHold->maximum_amount_minor)->toBe(1)
        ->and($residualHold->balance_minor)->toBe(1);
});

function issuanceFundingOrder(User $user, ?string $identity = null): PayCodeIssuanceFundingOrder
{
    $identity ??= (string) Str::uuid();
    $order = PayCodeIssuanceFundingOrder::query()->create([
        'account_reference' => 'wallet:test',
        'issuer_type' => $user::class,
        'issuer_id' => (string) $user->getKey(),
        'provider' => 'netbank',
        'connection_reference' => 'netbank-primary',
        'funding_basis' => OnDemandIssuanceFundingBasis::FullAmount,
        'instructions_ciphertext' => ['cash' => ['amount' => 50, 'currency' => 'PHP']],
        'instructions_fingerprint' => str_repeat('a', 64),
        'pricing_snapshot_ciphertext' => ['account_debit' => 50],
        'pricing_fingerprint' => str_repeat('b', 64),
        'required_amount_minor' => 5_000,
        'reserved_client_funds_minor' => 0,
        'on_demand_amount_minor' => 5_000,
        'reconciliation_adjustment_minor' => 0,
        'expected_payment_minor' => 5_000,
        'currency' => 'PHP',
        'status' => PayCodeIssuanceFundingOrderStatus::AwaitingPayment,
        'version' => 1,
        'idempotency_key_hash' => hash('sha256', 'key-'.$identity),
        'idempotency_fingerprint' => hash('sha256', 'fingerprint-'.$identity),
        'expires_at' => now()->addMinutes(30),
    ]);
    $order->events()->create([
        'sequence' => 1,
        'event_type' => 'prepared',
        'from_status' => null,
        'to_status' => PayCodeIssuanceFundingOrderStatus::AwaitingPayment,
        'actor_type' => $user::class,
        'actor_id' => (string) $user->getKey(),
        'occurred_at' => now(),
    ]);

    return $order;
}

function fundingIntentAwaitingOnDemandBankTransfer(): FundingIntent
{
    $identity = (string) Str::uuid();
    $destination = new FundingDestinationData(
        provider: 'netbank',
        mode: 'shared',
        destinationType: 'bank_account',
        accountReference: 'wallet:test',
        displayReference: '•••• 0019 · VCA 91500',
        fingerprint: hash('sha256', 'netbank|113001000019|91500'),
        verificationStatus: 'platform_configured',
        bankAccountNumber: '113-001-00001-9',
        bankAccountName: 'Test Treasury',
        routingAlias: '91500',
    );

    $intent = FundingIntent::query()->create([
        'account_reference' => 'wallet:test',
        'provider_code' => 'netbank',
        'purpose' => FundingIntentPurpose::OnDemandIssuance,
        'expected_amount_minor' => 6_650,
        'currency' => 'PHP',
        'status' => FundingIntentStatus::AwaitingFunds,
        'version' => 1,
        'idempotency_key_hash' => hash('sha256', 'key-'.$identity),
        'idempotency_fingerprint' => hash('sha256', 'fingerprint-'.$identity),
        'created_by_type' => 'test',
        'created_by_id' => 'operator-1',
        'provider_reference' => '915008422914050308952',
        'provider_request_id' => '915008422914050308952',
        'funding_address_ciphertext' => '915008422914050308952',
        'funding_address_hash' => hash('sha256', '915008422914050308952'),
        'instructions_created_at' => now()->subMinutes(5),
        'expires_at' => now()->addMinutes(25),
        'destination_snapshot_ciphertext' => FundingDestinationSnapshot::fromData($destination),
        'destination_fingerprint' => $destination->fingerprint,
        'metadata' => ['source' => 'on_demand_issuance_test'],
    ]);
    $intent->events()->create([
        'sequence' => 1,
        'event_type' => 'provider_instructions_created',
        'from_status' => FundingIntentStatus::PendingInstructions,
        'to_status' => FundingIntentStatus::AwaitingFunds,
        'actor_type' => 'test',
        'actor_id' => 'operator-1',
        'occurred_at' => now()->subMinutes(5),
    ]);

    return $intent;
}

function onDemandFundingObservation(int $amountMinor): ProviderFundingObservation
{
    $transactionId = 'NB-'.Str::upper(Str::random(12));

    return ProviderFundingObservation::query()->create([
        'observation_key' => hash('sha256', $transactionId),
        'provider_code' => 'netbank',
        'provider_transaction_id' => $transactionId,
        'provider_operation_id' => 'OP-'.$transactionId,
        'request_id' => 'REQ-'.$transactionId,
        'funding_address' => '001234567890',
        'provider_account_reference' => 'corporate-vca',
        'gross_amount_minor' => $amountMinor,
        'fee_amount_minor' => 0,
        'net_amount_minor' => $amountMinor,
        'currency' => 'PHP',
        'provider_status' => 'settled',
        'occurred_at' => now()->subMinute(),
        'settled_at' => now(),
        'verification_source' => 'transaction_history',
        'payload_hash' => hash('sha256', 'payload-'.$transactionId),
        'metadata' => ['destination_verified' => true],
    ]);
}

function onDemandFundingReversalObservation(
    ProviderFundingObservation $observation,
): ProviderFundingObservation {
    return ProviderFundingObservation::query()->create([
        'observation_key' => hash('sha256', 'reversal-'.$observation->observation_key),
        'provider_code' => $observation->provider_code,
        'provider_transaction_id' => $observation->provider_transaction_id,
        'provider_operation_id' => 'REV-'.$observation->provider_operation_id,
        'request_id' => $observation->request_id,
        'funding_address' => $observation->funding_address,
        'provider_account_reference' => $observation->provider_account_reference,
        'gross_amount_minor' => $observation->gross_amount_minor,
        'fee_amount_minor' => $observation->fee_amount_minor,
        'net_amount_minor' => $observation->net_amount_minor,
        'currency' => $observation->currency,
        'provider_status' => 'reversed',
        'occurred_at' => now(),
        'verification_source' => 'provider_reversal_test',
        'payload_hash' => hash('sha256', 'reversal-payload-'.$observation->getKey()),
        'metadata' => ['destination_verified' => true],
    ]);
}

function onDemandFundingIntent(
    string $walletUuid,
    ProviderFundingObservation $observation,
    int $amountMinor,
): FundingIntent {
    $idempotency = (string) Str::uuid();

    return FundingIntent::query()->create([
        'account_reference' => 'wallet:'.$walletUuid,
        'provider_code' => 'netbank',
        'purpose' => FundingIntentPurpose::OnDemandIssuance,
        'expected_amount_minor' => $amountMinor,
        'currency' => 'PHP',
        'status' => FundingIntentStatus::Verified,
        'version' => 4,
        'idempotency_key_hash' => hash('sha256', $idempotency),
        'idempotency_fingerprint' => hash('sha256', 'fingerprint-'.$idempotency),
        'created_by_type' => 'test',
        'created_by_id' => 'operator-1',
        'provider_reference' => 'VCA-'.$walletUuid,
        'provider_request_id' => $observation->request_id,
        'funding_address_ciphertext' => $observation->funding_address,
        'funding_address_hash' => hash('sha256', (string) $observation->funding_address),
        'matched_observation_id' => $observation->getKey(),
        'provider_transaction_id' => $observation->provider_transaction_id,
        'instructions_created_at' => now()->subMinutes(2),
        'evidence_received_at' => now()->subMinute(),
        'verified_at' => now(),
        'expires_at' => now()->addMinutes(30),
        'metadata' => ['source' => 'on_demand_issuance_test'],
    ]);
}

it('continues real issuance once after verified funding and account suspension', function (): void {
    Queue::fake();
    Http::preventStrayRequests();
    enableNetbankTreasuryForTests();
    config()->set('x-change.commercial.legal_trace.legal_entity_reference', 'legal-entity:x-change:test');
    config()->set('x-change.commercial.legal_trace.profile_version', 'test-v1');
    app(ProvisionCommercialBaselines::class)->provision('commissioning-manifest:suspension-funded-acceptance');
    $user = actingAsTestUser(100_000);
    $wallet = $user->wallet()->where('slug', 'platform')->sole();
    $observation = onDemandFundingObservation(5000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5000);
    $order = app(ReserveOnDemandIssuanceAmountLease::class)->handle(issuanceFundingOrder($user));
    $instructions = validPayCodePayload();
    data_set($instructions, 'cash.amount', 50);
    data_set($instructions, 'metadata.issuer_id', (string) $user->getKey());
    $order->forceFill(['funding_intent_id' => $intent->getKey(), 'instructions_ciphertext' => $instructions])->saveQuietly();
    app(SettleVerifiedFundingIntent::class)->handle($intent);
    Gate::define('x-change.manage-account-lifecycle', fn () => true);
    app(AccountLifecycle::class)->transition($user, $user, 'suspended', 'Acceptance test');
    $before = Voucher::query()->count();
    $job = new ResumeOnDemandPayCodeIssuanceJob($order->getKey());
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);
    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Issued)
        ->and($order->voucher_id)->not->toBeNull()
        ->and(Voucher::query()->count())->toBe($before + 1)
        ->and(FundingSettlement::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(1);
});

it('recovers an expired split-funded order against the frozen shared connection exactly once', function (bool $clientFundsStillAvailable): void {
    Queue::fake();
    Http::preventStrayRequests();
    enableNetbankTreasuryForTests();
    config()->set('payment-gateway.netbank.funding.corporate_account_number', '113-001-00001-9');
    config()->set('x-change.commercial.legal_trace.profile_version', 'test-v1');
    app(ProvisionCommercialBaselines::class)->provision('commissioning-manifest:split-funding-recovery');
    $owner = actingAsTestUser(100_000);
    $wallet = $owner->wallet()->where('slug', 'platform')->sole();
    $opening = onDemandFundingIntent($wallet->uuid, onDemandFundingObservation(3_000), 3_000);
    $opening->forceFill(['purpose' => FundingIntentPurpose::AccountFunding])->saveQuietly();
    app(SettleVerifiedFundingIntent::class)->handle($opening);
    $positions = app(TreasuryAccountPortfolioProvisioningContract::class)->provision($owner, ['netbank-primary'])->positions;
    $client = collect($positions)->firstWhere('purpose', TreasuryPositionPurpose::ClientFunds);
    $reserve = collect($positions)->firstWhere('purpose', TreasuryPositionPurpose::PayCodeReserve);
    $order = issuanceFundingOrder($owner, 'expired-split-recovery');
    $oldHold = 'issuance-hold:'.mb_strtolower($order->reference);
    $instructions = validPayCodePayload();
    data_set($instructions, 'cash.amount', 50);
    data_set($instructions, 'metadata.issuer_id', (string) $owner->getKey());
    $order->forceFill([
        'funding_basis' => OnDemandIssuanceFundingBasis::Shortfall,
        'required_amount_minor' => 7_270,
        'reserved_client_funds_minor' => 3_000,
        'on_demand_amount_minor' => 4_270,
        'expected_payment_minor' => 4_270,
        'treasury_hold_reference' => $oldHold,
        'instructions_ciphertext' => $instructions,
    ])->saveQuietly();
    app(TreasuryHoldOperationContract::class)->place(new TreasuryHoldPlacementData(
        operationReference: 'issuance-hold-place:'.$order->reference,
        holdReference: $oldHold,
        sourcePositionReference: $client->positionReference,
        heldPositionReference: $reserve->positionReference,
        amountMinor: 3_000,
        currency: 'PHP',
        idempotencyKey: 'issuance-hold-place-key:'.$order->reference,
        externalReference: 'issuance-funding-order:'.$order->reference,
        maximumAmountMinor: 7_270,
        replenishable: true,
    ));

    $this->travel(2)->minutes();
    $observation = onDemandFundingObservation(4_270);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 4_270);
    $intent->forceFill([
        'status' => FundingIntentStatus::Suspense,
        'created_by_type' => $owner::class,
        'created_by_id' => (string) $owner->getKey(),
        'destination_snapshot_ciphertext' => [
            'provider' => 'netbank',
            'mode' => 'shared',
            'bankAccountNumber' => '113-001-00001-9',
        ],
    ])->saveQuietly();
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();
    $case = app(OpenFundingSuspenseCase::class)->handle(
        provider: 'netbank',
        reasonCode: 'on_demand_issuance_provider_evidence_mismatch',
        intent: $intent,
        observation: $observation,
    );

    expect(app(AssessPaidOnDemandIssuanceRecovery::class)->eligible($case))->toBeFalse();
    $this->travel(31)->minutes();
    $order = app(ExpireOnDemandIssuanceFundingOrder::class)->handle($order);
    expect(app(AssessPaidOnDemandIssuanceRecovery::class)->eligible($case->refresh()))->toBeTrue();

    config()->set('x-change.treasury.connections.netbank-secondary', [
        ...config('x-change.treasury.connections.netbank-primary'),
        'inventory_reference' => 'inventory:netbank:secondary',
        'settlement_resource_reference' => 'resource:netbank:secondary',
    ]);
    $this->app->forgetInstance(TreasuryProviderConnectionCatalog::class);
    $this->app->forgetInstance(VerifiedTreasuryFundingAllocationContract::class);

    $recovery = app(ExecutePaidOnDemandIssuanceRecovery::class);
    if (! $clientFundsStillAvailable) {
        DB::transaction(fn () => treasuryClientFundsLedger($owner)->withdraw(3_000));

        expect(fn () => $recovery->handle($case, $intent, $observation->id, $owner::class, (string) $owner->id))
            ->toThrow(InsufficientFunds::class);
        expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Expired)
            ->and($case->refresh()->status)->toBe('open')
            ->and(FundingSettlement::query()->where('funding_intent_id', $intent->id)->count())->toBe(0);
        Queue::assertNotPushed(ResumeOnDemandPayCodeIssuanceJob::class);

        return;
    }

    $this->post(route('x-change.cockpit.funding.suspense.reconciliation-requests.store', ['case' => $case->reference]), [
        'action' => FundingReconciliationAction::RecoverPaidOnDemandIssuance->value,
    ])->assertRedirect(route('x-change.cockpit.funding.index'));
    $order->refresh();
    $replacement = TreasuryAllocation::query()->where('allocation_reference', $order->treasury_hold_reference)->sole();
    expect($order->status)->toBe(PayCodeIssuanceFundingOrderStatus::Funded)
        ->and($replacement->allocation_reference)->not->toBe($oldHold)
        ->and($replacement->balance_minor)->toBe(7_270)
        ->and(treasuryClientFundsLedger($owner)->getBalanceIntAttribute())->toBe(0);
    Queue::assertPushed(ResumeOnDemandPayCodeIssuanceJob::class, 1);

    $readiness = Mockery::mock(CheckProviderSourceAccountReadiness::class);
    $readiness->shouldReceive('handle')->once()->with(7_270, 'netbank')->andReturn([
        'enabled' => true, 'ready' => true, 'checked' => true,
    ]);
    app()->instance(CheckProviderSourceAccountReadiness::class, $readiness);

    $before = Voucher::query()->count();
    $job = new ResumeOnDemandPayCodeIssuanceJob($order->id);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Issued)
        ->and(Voucher::query()->count())->toBe($before + 1)
        ->and(FundingSettlement::query()->where('funding_intent_id', $intent->id)->count())->toBe(1)
        ->and(FundingEvidenceClaim::query()->where('funding_intent_id', $intent->id)->count())->toBe(1)
        ->and($case->refresh()->status)->toBe('resolved');
    Http::assertNothingSent();
})->with(['original client funds available' => [true], 'original client funds already spent' => [false]]);

it('defers Verify Now while its funding worker owns the intent lock', function (): void {
    config()->set('x-change.funding.verification_lock_wait_seconds', 0);
    $owner = actingAsTestUser(0);
    $order = issuanceFundingOrder($owner);
    $intent = fundingIntentAwaitingOnDemandBankTransfer();
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();
    $url = route('x-change.cockpit.quick-generate.funding-orders.verification', [
        'order' => $order->reference,
        'verify_now' => 1,
    ]);

    VerifyNowWorkerRace::prepare();
    $adapter = new FakeFundingProviderAdapter;
    $adapter->fundingVerificationResolver = function () use ($url): never {
        VerifyNowWorkerRace::check($url);

        throw new ProviderFundingNotObserved;
    };
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);

    app()->call([new VerifyFundingIntentJob(
        fundingIntentId: $intent->getKey(),
        providerCode: 'netbank',
        trigger: FundingVerificationTrigger::Schedule,
        actorId: 'test-worker',
    ), 'handle']);

    expect($adapter->fundingVerifications)->toHaveCount(1);
    expect(FundingSettlement::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(0);
});

it('settles an already verified Pay & Issue payment once across manual and worker checks', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $owner = actingAsTestUser(0);
    $wallet = $owner->wallet()->where('slug', 'platform')->sole();
    $order = issuanceFundingOrder($owner);
    $this->travel(2)->minutes();
    $observation = onDemandFundingObservation(5_000);
    $intent = onDemandFundingIntent($wallet->uuid, $observation, 5_000);
    $intent->forceFill(['created_by_type' => $owner::class, 'created_by_id' => (string) $owner->getKey()])->saveQuietly();
    $order->forceFill(['funding_intent_id' => $intent->getKey()])->saveQuietly();

    $this->postJson(route('x-change.cockpit.quick-generate.funding-orders.verification', [
        'order' => $order->reference,
        'verify_now' => 1,
    ]))->assertOk()->assertJsonPath('order.status', 'funded');

    app()->call([new VerifyFundingIntentJob(
        fundingIntentId: $intent->getKey(),
        providerCode: 'netbank',
        trigger: FundingVerificationTrigger::Schedule,
        actorId: 'test-worker',
    ), 'handle']);

    expect(FundingSettlement::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(1);
    Queue::assertPushed(ResumeOnDemandPayCodeIssuanceJob::class, 1);
});

it('shares a manual provider deadline across calls and restores worker timeouts', function (): void {
    $deadline = app(ManualFundingVerificationDeadline::class);
    $request = new Request('GET', 'https://provider.example/history');
    $next = static fn ($request, array $options): array => $options;
    $options = ['timeout' => 15, 'connect_timeout' => 5];

    $deadline->run(function () use ($deadline, $next, $request, $options): void {
        $first = $deadline->limit($next, $request, $options);
        $second = $deadline->limit($next, $request, $options);

        expect($first['timeout'])->toBeLessThanOrEqual(8)
            ->and($first['connect_timeout'])->toBe(5.0)
            ->and($second['timeout'])->toBeLessThanOrEqual($first['timeout']);
    });

    expect($deadline->limit($next, $request, $options))->toBe($options);
});

it('serves the local browser fixture through the real funding routes', function (): void {
    $dir = getenv('VERIFY_NOW_BROWSER_BRIDGE');
    if (! $dir) {
        $this->markTestSkipped('Opt-in local browser bridge.');
    }
    Http::preventStrayRequests();
    Queue::fake();
    enableNetbankTreasuryForTests();
    provisionTestCommercialOfferings();
    config()->set('x-change.commercial.enabled', false);
    config()->set('x-change.funding.verification_lock_wait_seconds', 0);
    config()->set('x-change.funding.providers.netbank.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.fixed_qr_ph.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.fixed_qr_ph.netbank_mode', 'direct_qr');
    $owner = actingAsTestUser(100_000);
    $adapter = new FakeFundingProviderAdapter;
    $this->app->instance(FakeFundingProviderAdapter::class, $adapter);
    $this->app->tag(FakeFundingProviderAdapter::class, 'emi.funding-provider-adapters');
    $this->app->forgetInstance(FundingProviderAdapterRegistry::class);
    $balances = Mockery::mock(AccountBalanceReadModelContract::class);
    $balances->shouldReceive('providerBalanceMinor')->andReturn(100_000);
    app()->instance(AccountBalanceReadModelContract::class, $balances);

    $sourceReadiness = Mockery::mock(CheckProviderSourceAccountReadiness::class);
    $sourceReadiness->shouldReceive('handle')->andReturn(['ready' => true, 'available_minor' => 100_000]);
    app()->instance(CheckProviderSourceAccountReadiness::class, $sourceReadiness);

    $next = static function () use ($dir): ?string {
        return glob($dir.'/*.request')[0] ?? null;
    };
    $respond = static function (string $file, int $status, array $body, ?string $retry = null): void {
        file_put_contents($file.'.tmp', json_encode(compact('status', 'body', 'retry'), JSON_THROW_ON_ERROR));
        rename($file.'.tmp', $file.'.response');
    };
    $deadline = microtime(true) + 75;
    $order = null;
    $workerObserved = false;
    while (microtime(true) < $deadline && ! file_exists($dir.'/done')) {
        $file = $next();
        if ($file === null) {
            usleep(15_000);

            continue;
        }
        [$method, $path] = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        unlink($file);
        if ($path === '/fixture-order' && $method === 'POST' && $order === null) {
            $instructions = validVoucherInstructions(50)->toArray();
            $instructions['feedback'] = ['email' => null, 'mobile' => null, 'webhook' => null];
            $order = app(PrepareOnDemandPayCodeIssuance::class)->handle(
                issuer: $owner,
                instructions: $instructions,
                pricing: new PricingEstimateData(currency: 'PHP', pay_code_value: 50, account_debit: 65),
                idempotencyKey: 'local-browser-pay-issue',
                fundingBasis: OnDemandIssuanceFundingBasis::FullAmount,
            );
            $intent = $order->fundingIntent;
            $show = route('x-change.cockpit.quick-generate.funding-orders.show', ['order' => $order->reference], false);
            $respond($file, 200, $this->getJson($show)->assertOk()->json());

            $adapter->fundingVerificationResolver = function ($verification) use ($next, $respond, $deadline, &$workerObserved): ProviderFundingObservationData {
                while (! $workerObserved && microtime(true) < $deadline) {
                    $overlap = $next();
                    if ($overlap === null) {
                        usleep(15_000);

                        continue;
                    }
                    [$verb, $url] = json_decode(file_get_contents($overlap), true, flags: JSON_THROW_ON_ERROR);
                    unlink($overlap);
                    $response = $verb === 'POST' ? $this->postJson($url) : $this->getJson($url);
                    $workerObserved = $verb === 'POST' && str_contains($url, 'verify_now=1');
                    if ($workerObserved) {
                        $response->assertTooManyRequests()->assertHeader('Retry-After', '5');
                    }
                    $respond($overlap, $response->status(), $response->json(), $response->headers->get('Retry-After'));
                }

                return new ProviderFundingObservationData(
                    provider: 'netbank',
                    providerTransactionId: 'LOCAL-BROWSER-FIXTURE',
                    grossAmountMinor: $verification->expectedAmountMinor,
                    feeAmountMinor: 0,
                    netAmountMinor: $verification->expectedAmountMinor,
                    currency: 'PHP',
                    providerStatus: 'settled',
                    verificationSource: 'local-browser-fixture',
                    payloadHash: hash('sha256', 'local-browser-fixture'),
                    occurredAt: now()->toDateTimeImmutable(),
                    settledAt: now()->toDateTimeImmutable(),
                    metadata: ['destination_verified' => true],
                );
            };
            app()->call([new VerifyFundingIntentJob($intent->getKey(), 'netbank', FundingVerificationTrigger::Schedule, 'browser-fixture'), 'handle']);
            expect($workerObserved)->toBeTrue();
            expect($intent->refresh()->status)->toBe(FundingIntentStatus::Settled);
            app()->call([new ResumeOnDemandPayCodeIssuanceJob($order->getKey()), 'handle']);

            continue;
        }
        $response = $method === 'POST' ? $this->postJson($path) : $this->getJson($path);
        $respond($file, $response->status(), $response->json(), $response->headers->get('Retry-After'));
    }
    expect(file_exists($dir.'/done'))->toBeTrue();
    expect($adapter->instructionCalls)->toBe(1);
    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Issued);
    expect(FundingSettlement::query()->where('funding_intent_id', $intent->getKey())->count())->toBe(1);
    expect($order->events()->where('event_type', 'pay_code_issued')->count())->toBe(1);
});

it('closes a failed public batch backed by an already credited depleted funding hold', function (): void {
    Queue::fake();
    enableNetbankTreasuryForTests();
    $user = actingAsTestUser(0);
    $wallet = $user->wallet()->where('slug', 'platform')->sole();
    $order = issuanceFundingOrder($user, 'depleted-batch-opening-cutover');
    $order->forceFill([
        'account_reference' => 'wallet:'.$wallet->uuid,
        'required_amount_minor' => 8500, 'on_demand_amount_minor' => 8500, 'expected_payment_minor' => 8500,
        'metadata' => ['source' => 'public.auto-generate.batch'],
    ])->saveQuietly();
    $intent = onDemandFundingIntent($wallet->uuid, onDemandFundingObservation(8500), 8500);
    $order->forceFill(['funding_intent_id' => $intent->id])->saveQuietly();
    app(SettleVerifiedFundingIntent::class)->handle($intent);
    $order->refresh();

    $hold = TreasuryAllocation::query()->with('releasePosition')->where('allocation_reference', $order->treasury_hold_reference)->sole();
    app(TreasuryHoldOperationContract::class)->consume(new \LBHurtado\Wallet\Treasury\Data\TreasuryHoldConsumptionData(
        'fixture-batch-order-draw', $hold->allocation_reference, $hold->releasePosition->position_reference,
        8500, 'PHP', 'fixture-batch-order-draw', 'issuance-funding-order:'.$order->reference,
    ));
    $draw = $hold->operations()->where('operation_type', 'draw')->sole();
    $order->forceFill(['status' => PayCodeIssuanceFundingOrderStatus::IssuanceAttention, 'version' => $order->version + 2])->saveQuietly();
    foreach (['issuance_batch_issued', 'batch_issuance_failure_reclassified'] as $offset => $event) {
        $order->events()->create([
            'event_type' => $event, 'sequence' => $order->version - 1 + $offset,
            'to_status' => $offset === 0 ? 'issued' : 'issuance_attention',
            'actor_type' => 'fixture', 'actor_id' => 'fixture', 'occurred_at' => now(),
        ]);
    }
    $batch = \LBHurtado\XChange\Models\IssuanceBatch::query()->create([
        'funding_order_id' => $order->id, 'source' => 'public.auto-generate.batch', 'status' => 'partially_issued',
        'currency' => 'PHP', 'normalized_fingerprint' => str_repeat('a', 64),
    ]);
    $batch->items()->create([
        'ordinal' => 1, 'source_row' => 1, 'status' => 'failed', 'currency' => 'PHP',
        'amount_minor' => 8500, 'row_fingerprint' => str_repeat('b', 64),
    ]);
    $checkout = \LBHurtado\XChange\Models\Checkout::query()->create([
        'funding_order_id' => $order->id, 'source' => 'public.auto-generate.batch', 'status' => 'attention',
        'owner_type' => $user::class, 'owner_id' => (string) $user->id,
    ]);

    $approved = [
        'id' => $order->id, 'batch_id' => $batch->id, 'draw_id' => $draw->id,
        'posting_id' => $draw->position_operation_id, 'amount_minor' => 8500, 'evidence' => 'fixture-existing-credit',
    ];
    $close = fn (array $entry) => app(\LBHurtado\XChange\Services\Treasury\CloseDepletedBatchOrderForCutover::class)->run(
        $entry, 'netbank-primary', str_repeat('f', 64), 'fixture-operator',
    );
    $positionOperations = TreasuryPositionOperation::query()->count();
    $balance = treasuryClientFundsLedger($user)->getBalanceIntAttribute();
    expect($balance)->toBe(8500);
    expect(fn () => DB::transaction(fn () => $close([...$approved, 'posting_id' => 99999])))
        ->toThrow(DomainException::class, 'exact, unreversed Client Funds posting');
    expect(fn () => DB::transaction(function () use ($close, $approved): void {
        $close($approved);
        throw new RuntimeException('fixture order rollback');
    }))->toThrow(RuntimeException::class, 'fixture order rollback');
    expect($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::IssuanceAttention)
        ->and($batch->refresh()->status->value)->toBe('partially_issued')
        ->and($checkout->refresh()->status)->toBe('attention');

    expect(DB::transaction(fn () => $close($approved)))->toBe($order->id)
        ->and($order->refresh()->status)->toBe(PayCodeIssuanceFundingOrderStatus::Cancelled)
        ->and($batch->refresh()->status->value)->toBe('cancelled')
        ->and($checkout->refresh()->status)->toBe('cancelled')
        ->and(data_get($order->metadata, 'opening_cutover.new_credit_minor'))->toBe(0);
    expect(fn () => DB::transaction(fn () => $close($approved)))->toThrow(DomainException::class, 'approved closure')
        ->and($order->events()->where('event_type', 'opening_cutover_depleted_batch_closed')->count())->toBe(1)
        ->and(TreasuryPositionOperation::query()->count())->toBe($positionOperations)
        ->and(treasuryClientFundsLedger($user)->getBalanceIntAttribute())->toBe($balance);
});
