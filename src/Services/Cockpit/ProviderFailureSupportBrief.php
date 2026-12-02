<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Cockpit;

use Carbon\CarbonImmutable;

final class ProviderFailureSupportBrief
{
    /** @param array<string, mixed> $failure */
    public function make(array $failure, string $reference, ?string $lastSuccessfulCheck = null): string
    {
        $classification = (string) ($failure['classification'] ?? 'provider_unavailable');
        $label = match ($classification) {
            'authentication_failed' => 'NetBank authentication is unavailable.',
            'authorization_failed' => 'NetBank authorization was rejected.',
            'timeout' => 'NetBank did not respond in time.',
            'invalid_response' => 'NetBank returned an invalid response.',
            'matching_failure' => 'Payment evidence could not be matched safely.',
            default => 'NetBank is temporarily unavailable.',
        };

        $lines = [
            'X-Change support request',
            $label,
            'Do not pay again until support confirms the next step.',
            'Reference: '.$reference,
            'Operation: '.((string) ($failure['operation'] ?? 'provider-request')),
            'Classification: '.$classification,
        ];
        if (isset($failure['http_status']) && is_int($failure['http_status'])) {
            $lines[] = 'HTTP status: '.$failure['http_status'];
        }
        if (is_string($failure['failed_at'] ?? null)) {
            $lines[] = 'Occurred: '.$failure['failed_at'];
        } else {
            $lines[] = 'Occurred: '.CarbonImmutable::now()->toIso8601String();
        }
        if (is_string($failure['order_reference'] ?? null)) {
            $lines[] = 'Order: '.$failure['order_reference'];
        }
        if (is_string($failure['funding_intent_reference'] ?? null)) {
            $lines[] = 'Funding intent: '.$failure['funding_intent_reference'];
        }
        if ($lastSuccessfulCheck !== null) {
            $lines[] = 'Last successful provider check: '.$lastSuccessfulCheck;
        }

        return implode("\n", $lines);
    }
}
