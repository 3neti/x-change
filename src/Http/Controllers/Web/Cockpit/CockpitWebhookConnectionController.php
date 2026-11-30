<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use LBHurtado\XChange\Enums\WebhookConnectionAuthType;
use LBHurtado\XChange\Enums\WebhookConnectionStatus;
use LBHurtado\XChange\Http\Requests\WebhookConnectionRequest;
use LBHurtado\XChange\Models\WebhookConnection;
use LBHurtado\XChange\Services\Execution\WebhookConnectionUrlPolicy;

final class CockpitWebhookConnectionController extends Controller
{
    public function index(Request $request): Response
    {
        $owner = $this->owner($request);

        return Inertia::render('x-change/cockpit/Integrations', [
            'connections' => WebhookConnection::query()->forOwner($owner)->latest('id')->get()->map(fn (WebhookConnection $connection): array => $this->present($connection))->values(),
            'store_url' => route('x-change.cockpit.integrations.store'),
            'csrf_token' => csrf_token(),
            'events' => ['payment.collected'],
            'methods' => ['POST', 'GET', 'PUT', 'PATCH'],
            'auth_types' => array_map(static fn (WebhookConnectionAuthType $type): string => $type->value, WebhookConnectionAuthType::cases()),
        ]);
    }

    public function store(WebhookConnectionRequest $request): JsonResponse
    {
        $owner = $this->owner($request);
        $data = $request->validated();
        $data['owner_type'] = $owner->getMorphClass();
        $data['owner_id'] = (string) $owner->getKey();
        $data['status'] = WebhookConnectionStatus::Active;
        $data['configuration_version'] = 1;
        $data['default_headers'] ??= [];

        $connection = WebhookConnection::query()->create($data);

        return response()->json(['connection' => $this->present($connection)], 201);
    }

    public function suspend(Request $request, WebhookConnection $webhookConnection): JsonResponse
    {
        $connection = $this->owned($request, $webhookConnection);
        $connection->update(['status' => WebhookConnectionStatus::Suspended]);

        return response()->json(['connection' => $this->present($connection->refresh())]);
    }

    public function revoke(Request $request, WebhookConnection $webhookConnection): JsonResponse
    {
        $connection = $this->owned($request, $webhookConnection);
        $connection->update(['status' => WebhookConnectionStatus::Revoked]);

        return response()->json(['connection' => $this->present($connection->refresh())]);
    }

    public function test(Request $request, WebhookConnection $webhookConnection): JsonResponse
    {
        $connection = $this->owned($request, $webhookConnection);
        abort_unless($connection->isUsable(), 422, 'The connection is not active.');
        app(WebhookConnectionUrlPolicy::class)->validateBaseUrl($connection->base_url);

        $eventId = (string) Str::uuid();
        $timestamp = (string) now()->timestamp;
        $body = json_encode([
            'type' => 'connection.test',
            'event_id' => $eventId,
            'occurred_at' => now()->toISOString(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $headers = array_filter($connection->default_headers ?? [], static fn (mixed $value, string|int $key): bool => strtolower((string) $key) !== 'authorization');
        $headers = array_merge($headers, [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'X-XChange-Event' => 'connection.test',
            'X-XChange-Event-ID' => $eventId,
            'X-XChange-Timestamp' => $timestamp,
        ]);
        if ($connection->secret !== null && $connection->auth_type === WebhookConnectionAuthType::HmacSha256) {
            $headers['X-XChange-Signature'] = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $connection->secret);
        } elseif ($connection->secret !== null && $connection->auth_type === WebhookConnectionAuthType::Bearer) {
            $headers['Authorization'] = 'Bearer '.$connection->secret;
        }

        $response = Http::withoutRedirecting()->connectTimeout(3)->timeout(10)->withHeaders($headers)->post(rtrim($connection->base_url, '/'), json_decode($body, true, 512, JSON_THROW_ON_ERROR));

        return response()->json(['ok' => $response->successful(), 'status' => $response->status()]);
    }

    public function rotate(WebhookConnectionRequest $request, WebhookConnection $webhookConnection): JsonResponse
    {
        $connection = $this->owned($request, $webhookConnection);
        $data = $request->validated();
        $connection->update([
            'name' => $data['name'],
            'base_url' => $data['base_url'],
            'auth_type' => $data['auth_type'],
            'secret' => $data['secret'] ?? null,
            'supported_events' => $data['supported_events'],
            'supported_methods' => $data['supported_methods'],
            'default_headers' => $data['default_headers'] ?? [],
            'configuration_version' => $connection->configuration_version + 1,
            'rotated_at' => now(),
        ]);

        return response()->json(['connection' => $this->present($connection->refresh())]);
    }

    private function owner(Request $request): Model
    {
        $owner = $request->user();
        abort_unless($owner instanceof Model, 403);

        return $owner;
    }

    private function owned(Request $request, WebhookConnection $connection): WebhookConnection
    {
        $owner = $this->owner($request);
        abort_unless($connection->owner_type === $owner->getMorphClass() && (string) $connection->owner_id === (string) $owner->getKey(), 404);

        return $connection;
    }

    private function present(WebhookConnection $connection): array
    {
        return [
            'id' => $connection->getKey(),
            'key' => $connection->key,
            'name' => $connection->name,
            'base_url' => preg_replace('/(?<=https:\/\/).+?(?=\/|$)/', '••••', $connection->base_url),
            'status' => $connection->status->value,
            'auth_type' => $connection->auth_type->value,
            'supported_events' => $connection->supported_events,
            'supported_methods' => $connection->supported_methods,
            'configuration_version' => $connection->configuration_version,
            'rotated_at' => $connection->rotated_at?->toIso8601String(),
            'actions' => [
                'suspend' => route('x-change.cockpit.integrations.suspend', $connection),
                'revoke' => route('x-change.cockpit.integrations.revoke', $connection),
                'test' => route('x-change.cockpit.integrations.test', $connection),
                'rotate' => route('x-change.cockpit.integrations.rotate', $connection),
            ],
        ];
    }
}
