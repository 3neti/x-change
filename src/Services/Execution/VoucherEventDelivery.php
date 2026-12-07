<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Execution;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LBHurtado\XChange\Models\VoucherEventDelivery as Delivery;
use LBHurtado\XChange\Models\WebhookConnection;
use Throwable;

final readonly class VoucherEventDelivery
{
    public function deliver(int $id): bool
    {
        $delivery = DB::transaction(function () use ($id): ?Delivery {
            $delivery = Delivery::query()->lockForUpdate()->find($id);
            if (! $delivery || in_array($delivery->status, ['delivered', 'failed'], true) || $delivery->available_at->isFuture()
                || ($delivery->status === 'sending' && $delivery->lease_expires_at?->isFuture())) {
                return null;
            }
            if ($delivery->attempts >= 8) {
                $delivery->update(['status' => 'failed', 'last_error' => 'attempts_exhausted']);

                return null;
            }
            $delivery->update(['status' => 'sending', 'attempts' => $delivery->attempts + 1, 'lease_token' => (string) Str::uuid(), 'lease_expires_at' => now()->addMinutes(2)]);

            return $delivery;
        });

        if (! $delivery) {
            return false;
        }

        $success = false;
        $status = null;
        $error = 'delivery_unavailable';

        try {
            $connection = WebhookConnection::query()->find($delivery->webhook_connection_id);
            if ($connection instanceof WebhookConnection && $connection->isUsable() && $connection->configuration_version >= $delivery->connection_version) {
                app(WebhookConnectionUrlPolicy::class)->validateBaseUrl($connection->base_url);
                app(WebhookConnectionUrlPolicy::class)->validatePath($delivery->path);
                $url = rtrim($connection->base_url, '/').($delivery->path ?? '');
                $timestamp = (string) now()->timestamp;
                $signedPayload = $delivery->body;
                if ($delivery->method === 'GET') {
                    $url = explode('#', $url, 2)[0];
                    $query = http_build_query(json_decode($delivery->body, true, 512, JSON_THROW_ON_ERROR), '', '&', PHP_QUERY_RFC3986);
                    if ($query !== '') {
                        $url .= (str_contains($url, '?') ? '&' : '?').$query;
                    }
                    $signedPayload = parse_url($url, PHP_URL_QUERY) ?? '';
                }
                $headers = array_filter($connection->default_headers ?? [], static fn (mixed $value, string|int $key): bool => strtolower((string) $key) !== 'authorization');
                $headers = array_merge($headers, [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'X-XChange-Event' => $delivery->event_type,
                    'X-XChange-Event-ID' => $delivery->event_id,
                    'X-XChange-Timestamp' => $timestamp,
                ]);
                if ($connection->secret !== null && $connection->auth_type->value === 'hmac_sha256') {
                    $headers['X-XChange-Signature'] = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$signedPayload, $connection->secret);
                } elseif ($connection->secret !== null && $connection->auth_type->value === 'bearer') {
                    $headers['Authorization'] = 'Bearer '.$connection->secret;
                }

                $request = Http::withoutRedirecting()->connectTimeout(3)->timeout(10)->withHeaders($headers);
                $response = match ($delivery->method) {
                    'GET' => $request->get($url),
                    'PUT' => $request->withBody($delivery->body, 'application/json')->put($url),
                    'PATCH' => $request->withBody($delivery->body, 'application/json')->patch($url),
                    default => $request->withBody($delivery->body, 'application/json')->post($url),
                };
                $status = $response->status();
                $success = in_array($status, [200, 202, 204], true);
                $error = $success ? null : 'receiver_http_error';
            } else {
                $error = 'connection_unavailable';
            }
        } catch (Throwable) {
            $error = 'delivery_exception';
        }

        Delivery::query()->whereKey($delivery->getKey())->where('lease_token', $delivery->lease_token)->update([
            'status' => $success ? 'delivered' : ($delivery->attempts >= 8 ? 'failed' : 'pending'),
            'available_at' => now()->addSeconds(min(3600, 30 * (2 ** ($delivery->attempts - 1)))),
            'lease_token' => null,
            'lease_expires_at' => null,
            'delivered_at' => $success ? now() : null,
            'last_http_status' => $status,
            'last_error' => $error,
        ]);

        return $success;
    }
}
