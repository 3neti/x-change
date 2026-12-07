<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Models\VoucherCollection;
use LBHurtado\XChange\Models\WebhookConnection;
use LBHurtado\XChange\Services\Execution\ExecutionEventSubscriptionGuard;
use LBHurtado\XChange\Services\Execution\VoucherEventDelivery;
use LBHurtado\XChange\Services\Execution\VoucherEventOutbox;
use LBHurtado\XChange\Services\Execution\WebhookConnectionUrlPolicy;
use LBHurtado\XChange\Tests\Fakes\User;

function executionEventFixture(): array
{
    $owner = User::query()->create([
        'name' => 'Webhook owner',
        'email' => 'webhook-owner@example.test',
        'password' => 'fake',
    ]);
    $connection = WebhookConnection::query()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => (string) $owner->getKey(),
        'key' => 'unosure-prod',
        'name' => 'UnoSure Production',
        'base_url' => 'https://receiver.example.invalid',
        'status' => 'active',
        'auth_type' => 'hmac_sha256',
        'secret' => str_repeat('s', 32),
        'supported_events' => ['payment.collected'],
        'supported_methods' => ['POST', 'GET', 'PUT', 'PATCH'],
        'default_headers' => [],
        'configuration_version' => 3,
    ]);
    $voucher = new Voucher([
        'code' => 'EVT2',
        'state' => 'active',
        'metadata' => ['custom' => ['external_reference' => 'UNOSURE-001'], 'instructions' => [
            'execution' => [
                'schema' => 'voucher.execution.v2',
                'events' => [
                    'subscriptions' => [[
                        'event' => 'payment.collected',
                        'delivery' => [
                            'method' => 'POST',
                            'connection' => 'unosure-prod',
                            'connection_version' => 3,
                            'path' => '/x-change/payment-events',
                            'payload' => [
                                'external_reference' => '{{external_reference}}',
                                'pay_code' => '{{pay_code}}',
                                'amount_minor' => '{{amount_minor}}',
                                'currency' => '{{currency}}',
                                'occurred_at' => '{{occurred_at}}',
                            ],
                        ],
                    ]],
                ],
            ],
        ]],
    ]);
    $voucher->owner()->associate($owner);
    $voucher->save();
    $collection = VoucherCollection::query()->create([
        'voucher_id' => $voucher->getKey(),
        'collection_number' => 1,
        'status' => 'collected',
        'requested_amount_minor' => 1000,
        'collected_amount_minor' => 1000,
        'currency' => 'PHP',
        'provider' => 'fake',
        'completed_at' => now(),
    ]);

    return [$owner, $connection, $voucher, $collection];
}

it('creates one durable delivery from a v2 payment subscription', function (): void {
    [, $connection, , $collection] = executionEventFixture();

    expect(app(VoucherEventOutbox::class)->record($collection))->toBe(1);

    $delivery = $collection->getConnection()->table('x_change_voucher_event_deliveries')->first();
    expect($delivery->webhook_connection_id)->toBe($connection->getKey())
        ->and(json_decode($delivery->body, true))->toMatchArray([
            'type' => 'payment.collected',
            'external_reference' => 'UNOSURE-001',
            'pay_code' => 'EVT2',
            'amount_minor' => '1000',
            'currency' => 'PHP',
        ]);
});

it('delivers a signed post request and keeps replay idempotent', function (): void {
    Http::fake(['receiver.example.invalid/*' => Http::response('', 202)]);
    [, , , $collection] = executionEventFixture();
    app(VoucherEventOutbox::class)->record($collection);
    $delivery = $collection->getConnection()->table('x_change_voucher_event_deliveries')->first();

    expect(app(VoucherEventDelivery::class)->deliver((int) $delivery->id))->toBeTrue()
        ->and(app(VoucherEventDelivery::class)->deliver((int) $delivery->id))->toBeFalse();
    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request->url() === 'https://receiver.example.invalid/x-change/payment-events'
        && str_starts_with((string) ($request->header('X-XChange-Signature')[0] ?? ''), 'sha256='));
});

it('signs the exact bytes sent when a notification contains a slash', function (): void {
    Http::fake(['receiver.example.invalid/*' => Http::response('', 200)]);
    [, , , $collection] = executionEventFixture();
    app(VoucherEventOutbox::class)->record($collection);
    $delivery = LBHurtado\XChange\Models\VoucherEventDelivery::query()->sole();
    $delivery->update(['body' => '{"type":"payment.collected","value":"sale/1"}']);

    expect(app(VoucherEventDelivery::class)->deliver($delivery->id))->toBeTrue();
    Http::assertSent(function ($request): bool {
        $timestamp = $request->header('X-XChange-Timestamp')[0];

        return $request->header('X-XChange-Signature')[0] === 'sha256='.hash_hmac('sha256', $timestamp.'.'.$request->body(), str_repeat('s', 32));
    });
});

it('signs the exact query sent with a get notification', function (): void {
    Http::fake(['receiver.example.invalid/*' => Http::response('', 200)]);
    [, , , $collection] = executionEventFixture();
    app(VoucherEventOutbox::class)->record($collection);
    $delivery = LBHurtado\XChange\Models\VoucherEventDelivery::query()->sole();
    $delivery->update([
        'method' => 'GET',
        'path' => '/x-change/payment-events?source=partner',
        'body' => '{"type":"payment.collected","value":"sale/1 & café"}',
    ]);

    expect(app(VoucherEventDelivery::class)->deliver($delivery->id))->toBeTrue();
    Http::assertSent(function ($request): bool {
        $timestamp = $request->header('X-XChange-Timestamp')[0];
        $query = parse_url($request->url(), PHP_URL_QUERY);

        return $request->method() === 'GET'
            && str_contains($query, 'source=partner')
            && str_contains($query, 'sale%2F1%20%26%20caf%C3%A9')
            && $request->body() === ''
            && $request->header('X-XChange-Signature')[0] === 'sha256='.hash_hmac('sha256', $timestamp.'.'.$query, str_repeat('s', 32));
    });
});

it('does not create a delivery for a suspended connection', function (): void {
    [, $connection, , $collection] = executionEventFixture();
    $connection->update(['status' => 'suspended']);

    expect(app(VoucherEventOutbox::class)->record($collection))->toBe(0)
        ->and($collection->getConnection()->table('x_change_voucher_event_deliveries')->count())->toBe(0);
});

it('rejects unsafe destinations and sensitive GET payloads', function (): void {
    expect(fn (): string => app(WebhookConnectionUrlPolicy::class)->validateBaseUrl('http://127.0.0.1'))
        ->toThrow(ValidationException::class);

    [$owner] = executionEventFixture();

    expect(fn (): array => app(ExecutionEventSubscriptionGuard::class)->prepare(
        ['execution' => ['events' => ['subscriptions' => [[
            'event' => 'payment.collected',
            'delivery' => [
                'method' => 'GET',
                'connection' => 'unosure-prod',
                'payload' => ['amount_minor' => '{{amount_minor}}'],
            ],
        ]]]]],
        $owner,
    ))->toThrow(ValidationException::class);
});
