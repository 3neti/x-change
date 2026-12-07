<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Execution;

use Illuminate\Support\Str;
use LBHurtado\XChange\Models\VoucherCollection;
use LBHurtado\XChange\Models\VoucherEventDelivery;
use LBHurtado\XChange\Models\WebhookConnection;

final readonly class VoucherEventOutbox
{
    public function record(VoucherCollection $collection): int
    {
        if (! $collection->isSucceeded() || $collection->collected_amount_minor <= 0) {
            return 0;
        }

        $voucher = $collection->voucher()->first();
        if ($voucher === null) {
            return 0;
        }

        $rawInstructions = $voucher->getRawOriginal('instructions');
        $instructionPayload = is_string($rawInstructions)
            ? (json_decode($rawInstructions, true) ?: [])
            : (is_array($rawInstructions) ? $rawInstructions : []);
        $subscriptions = data_get($instructionPayload, 'execution.events.subscriptions', data_get($voucher->metadata, 'instructions.execution.events.subscriptions', []));
        $created = 0;

        foreach ($subscriptions as $subscription) {
            $event = is_object($subscription) ? $subscription->event : (string) data_get($subscription, 'event');
            $delivery = is_object($subscription) ? $subscription->delivery : data_get($subscription, 'delivery');
            if ($event !== 'payment.collected' || $delivery === null) {
                continue;
            }

            $connectionKey = is_object($delivery) ? $delivery->connection : (string) data_get($delivery, 'connection');
            $connection = WebhookConnection::query()->find($this->connectionId($connectionKey, $voucher));
            if (! $connection instanceof WebhookConnection || ! $connection->isUsable()) {
                continue;
            }

            $eventId = (string) Str::uuid();
            $payload = is_object($delivery) ? $delivery->payload : (array) data_get($delivery, 'payload', []);
            $method = is_object($delivery) ? $delivery->method : (string) data_get($delivery, 'method', 'POST');
            $path = is_object($delivery) ? $delivery->path : data_get($delivery, 'path');
            $version = is_object($delivery) ? $delivery->connection_version : data_get($delivery, 'connection_version');
            $body = $this->body($eventId, $event, $payload, $collection, $voucher);

            $delivery = VoucherEventDelivery::query()->firstOrCreate([
                'collection_id' => $collection->getKey(),
                'webhook_connection_id' => $connection->getKey(),
                'event_type' => $event,
            ], [
                'event_id' => $eventId,
                'voucher_id' => $voucher->getKey(),
                'method' => $method,
                'path' => $path,
                'body' => $body,
                'connection_version' => $version ?? $connection->configuration_version,
                'status' => 'pending',
                'available_at' => now(),
            ]);

            $created += $delivery->wasRecentlyCreated ? 1 : 0;
        }

        return $created;
    }

    private function connectionId(string $key, object $voucher): int
    {
        return (int) WebhookConnection::query()
            ->where('key', $key)
            ->where('owner_type', $voucher->owner_type)
            ->where('owner_id', (string) $voucher->owner_id)
            ->value('id');
    }

    /** @param array<string, string> $template */
    private function body(string $eventId, string $event, array $template, VoucherCollection $collection, object $voucher): string
    {
        $values = [
            'event_id' => $eventId,
            'event_type' => $event,
            'external_reference' => (string) data_get($voucher->metadata, 'instructions.metadata.custom.external_reference', data_get($voucher->metadata, 'custom.external_reference', '')),
            'pay_code' => (string) $voucher->code,
            'amount_minor' => (string) $collection->collected_amount_minor,
            'currency' => strtoupper((string) $collection->currency),
            'occurred_at' => ($collection->completed_at ?? now())->toISOString(),
        ];

        $payload = [];
        foreach ($template as $key => $value) {
            $payload[$key] = preg_replace_callback('/\{\{([a-z0-9_]+)\}\}/', static fn (array $match): string => $values[$match[1]] ?? '', (string) $value);
        }

        return json_encode(array_merge(['type' => $event, 'event_id' => $eventId], $payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
