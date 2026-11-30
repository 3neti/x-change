<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Execution;

use Illuminate\Validation\ValidationException;

final class WebhookConnectionUrlPolicy
{
    public function validateBaseUrl(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])) {
            throw ValidationException::withMessages(['base_url' => 'The connection URL must use HTTPS.']);
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw ValidationException::withMessages(['base_url' => 'The connection URL cannot contain credentials, query parameters, or fragments.']);
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            throw ValidationException::withMessages(['base_url' => 'The connection URL must use port 443.']);
        }

        $host = strtolower((string) $parts['host']);
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            throw ValidationException::withMessages(['base_url' => 'Private or literal IP destinations are not allowed.']);
        }

        foreach (gethostbynamel($host) ?: [] as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw ValidationException::withMessages(['base_url' => 'The connection host resolves to an unsafe network.']);
            }
        }

        return rtrim($url, '/');
    }

    public function validatePath(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        if (! str_starts_with($path, '/') || str_contains($path, '..') || preg_match('/[\r\n]/', $path) === 1) {
            throw ValidationException::withMessages(['path' => 'The connection path is invalid.']);
        }

        return $path;
    }
}
