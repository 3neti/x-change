<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Execution;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use LBHurtado\XChange\Enums\WebhookConnectionStatus;
use LBHurtado\XChange\Models\WebhookConnection;

final readonly class ExecutionEventSubscriptionGuard
{
    private const AllowedVariables = [
        'event_id',
        'event_type',
        'external_reference',
        'pay_code',
        'amount_minor',
        'currency',
        'occurred_at',
    ];

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function prepare(array $input, Model $owner): array
    {
        $subscriptions = data_get($input, 'execution.events.subscriptions');

        if (! is_array($subscriptions) || $subscriptions === []) {
            return $input;
        }

        foreach ($subscriptions as $index => $subscription) {
            $event = (string) data_get($subscription, 'event');
            $delivery = (array) data_get($subscription, 'delivery', []);
            $connectionKey = trim((string) data_get($delivery, 'connection'));
            $method = strtoupper(trim((string) data_get($delivery, 'method', 'POST')));

            if ($event !== 'payment.collected') {
                $this->fail("execution.events.subscriptions.{$index}.event", 'The event is not supported yet.');
            }

            if (! in_array($method, ['POST', 'GET', 'PUT', 'PATCH'], true)) {
                $this->fail("execution.events.subscriptions.{$index}.delivery.method", 'The delivery method is not supported.');
            }

            $connection = WebhookConnection::query()
                ->forOwner($owner)
                ->where('key', $connectionKey)
                ->first();

            if (! $connection instanceof WebhookConnection) {
                $this->fail("execution.events.subscriptions.{$index}.delivery.connection", 'The integration connection is unavailable for this account.');
            }

            app(WebhookConnectionUrlPolicy::class)->validateBaseUrl($connection->base_url);

            if ($connection->status !== WebhookConnectionStatus::Active) {
                $this->fail("execution.events.subscriptions.{$index}.delivery.connection", 'The integration connection is not active.');
            }

            if (! $connection->supports($event, $method)) {
                $this->fail("execution.events.subscriptions.{$index}.delivery", 'The connection does not allow this event and method.');
            }

            $path = data_get($delivery, 'path');
            if ($path !== null && (! is_string($path) || $path === '' || $path[0] !== '/')) {
                $this->fail("execution.events.subscriptions.{$index}.delivery.path", 'The delivery path must begin with /.');
            }

            if ($path !== null) {
                app(WebhookConnectionUrlPolicy::class)->validatePath($path);
            }

            foreach ((array) data_get($delivery, 'headers', []) as $header => $value) {
                if (strtolower((string) $header) === 'authorization') {
                    $this->fail("execution.events.subscriptions.{$index}.delivery.headers", 'Authorization is managed by the integration connection.');
                }
            }

            $payload = (array) data_get($delivery, 'payload', []);
            if ($method === 'GET' && array_key_exists('amount_minor', $payload)) {
                $this->fail("execution.events.subscriptions.{$index}.delivery.payload.amount_minor", 'GET notifications cannot include payment amounts.');
            }

            foreach ($payload as $value) {
                if (! is_string($value)) {
                    $this->fail("execution.events.subscriptions.{$index}.delivery.payload", 'Event payload values must be strings.');
                }

                preg_match_all('/\{\{([a-z0-9_]+)\}\}/', $value, $matches);
                foreach ($matches[1] ?? [] as $variable) {
                    if (! in_array($variable, self::AllowedVariables, true)) {
                        $this->fail("execution.events.subscriptions.{$index}.delivery.payload", 'The event payload contains an unsupported runtime variable.');
                    }
                }
            }

            data_set($input, "execution.events.subscriptions.{$index}.delivery.connection_version", $connection->configuration_version);
        }

        return $input;
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => [$message]]);
    }
}
