<?php

declare(strict_types=1);
use Dedoc\Scramble\ScrambleServiceProvider;
use Illuminate\Support\Facades\Artisan;

it('publishes safe standards-based discovery even before runtime activation', function () {
    config()->set('x-change.partner_api.enabled', false);

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertSuccessful()
        ->assertJsonPath('grant_types_supported.0', 'client_credentials')
        ->assertJsonPath('token_endpoint', url('/oauth/token'));

    $this->getJson('/.well-known/oauth-protected-resource')
        ->assertSuccessful()
        ->assertJsonPath('bearer_methods_supported.0', 'header');

    $this->getJson('/.well-known/x-change-partner-api')
        ->assertSuccessful()
        ->assertJsonPath('status', 'not_enabled')
        ->assertJsonPath('access.self_service_registration', false)
        ->assertJsonPath('safety.issuer_identity', 'bound_to_oauth_client')
        ->assertJsonMissingPath('credentials');

    $this->get('/llms.txt')
        ->assertSuccessful()
        ->assertHeader('content-type', 'text/plain; charset=UTF-8')
        ->assertSee('Do not use legacy /api/x/v1 lifecycle endpoints.');
});

it('serves a valid curated OpenAPI contract without unsafe lifecycle operations', function () {
    $response = $this->get('/api/partner/openapi.json')->assertSuccessful();
    $document = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);

    expect(data_get($document, 'openapi'))->toBe('3.1.0')
        ->and(data_get($document, 'info.title'))->toBe('X-Change Partner API')
        ->and(data_get($document, 'components.securitySchemes.partnerOAuth.flows.clientCredentials.tokenUrl'))
        ->toBe('/oauth/token')
        ->and(array_keys((array) data_get($document, 'paths')))->toContain(
            '/capabilities',
            '/pay-code-estimates',
            '/pay-codes',
            '/pay-codes/by-reference/{externalReference}',
            '/pay-codes/{code}',
            '/pay-codes/{code}/payment-attempts',
            '/pay-codes/{code}/payment-attempts/{reference}',
            '/machine-sales/{device}/{order}/payment-check',
            '/pay-codes/{code}/cancellation',
            '/stored-value-instruments/{instrument}/spend-challenges',
            '/stored-value-instruments/{instrument}/spend-challenges/{challenge}/verification',
            '/stored-value-instruments/{instrument}/spends',
            '/stored-value-instruments/{instrument}/transactions',
            '/stored-value-collections',
            '/stored-value-collections/{reference}',
            '/stored-value-collections/{reference}/verification',
            '/stored-value-collections/{reference}/commit',
            '/funded-orders',
            '/account-funded-orders',
            '/funded-orders/{reference}',
        )
        ->and(data_get($document, 'paths./funded-orders.post.security.0.partnerOAuth'))
        ->toBe(['funded-orders:create'])
        ->and(data_get($document, 'paths./account-funded-orders.post.security.0.partnerOAuth'))
        ->toBe(['funded-orders:create', 'pay-codes:issue'])
        ->and(data_get($document, 'paths./funded-orders/{reference}.get.security.0.partnerOAuth'))
        ->toBe(['funded-orders:read'])
        ->and(data_get($document, 'paths./stored-value-collections.post.security.0.partnerOAuth'))
        ->toBe(['stored-value:spend'])
        ->and(collect(data_get($document, 'paths./pay-codes/{code}/cancellation.post.parameters'))
            ->firstWhere('name', 'Idempotency-Key'))
        ->toMatchArray(['in' => 'header', 'required' => true])
        ->and(data_get($document, 'paths./pay-codes/{code}/payment-attempts.post.security.0.partnerOAuth'))
        ->toBe(['pay-codes:pay'])
        ->and(data_get($document, 'paths./machine-sales/{device}/{order}/payment-check.post.security.0.partnerOAuth'))
        ->toBe(['pay-codes:pay'])
        ->and(data_get($document, 'paths./pay-codes/{code}/payment-attempts/{reference}.get.security.0.partnerOAuth'))
        ->toBe(['pay-codes:read'])
        ->and(data_get($document, 'paths./pay-codes.post.requestBody.content.application/json.schema.$ref'))
        ->toBe('#/components/schemas/PayCodeIssuanceRequest')
        ->and(data_get($document, 'paths./pay-code-estimates.post.requestBody.content.application/json.schema.$ref'))
        ->toBe('#/components/schemas/PayCodeInstructions')
        ->and(data_get($document, 'components.schemas.PaymentAttemptSuccessEnvelope.allOf.1.properties.data.properties.attempt.$ref'))
        ->toBe('#/components/schemas/PaymentAttempt')
        ->and(data_get($document, 'components.parameters.StoredValueInstrument.schema.pattern'))
        ->toBe('^[0-9A-HJKMNP-TV-Z]{26}$')
        ->and(data_get($document, 'components.parameters.StoredValueSpendChallenge.schema.pattern'))
        ->toBe('^[0-9A-HJKMNP-TV-Z]{26}$')
        ->and($response->getContent())->not->toContain('/api/x/v1')
        ->not->toContain('issuer_id');
});

it('keeps the generated Partner OpenAPI artifact current', function (): void {
    $this->app->register(ScrambleServiceProvider::class);

    $exit = Artisan::call('x-change:partner-api:export-openapi', ['--check' => true]);
    expect($exit)->toBe(0, Artisan::output());
});
