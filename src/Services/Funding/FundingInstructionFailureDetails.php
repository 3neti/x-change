<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Funding;

use LBHurtado\EmiCore\Contracts\ProviderFundingConfigurationFailure;
use LBHurtado\EmiCore\Contracts\ProviderFundingRequestFailure;
use Throwable;

final readonly class FundingInstructionFailureDetails
{
    private function __construct(
        public string $operation,
        public ?int $httpStatus,
        public string $classification,
    ) {}

    public static function from(Throwable $exception): self
    {
        if ($exception instanceof ProviderFundingRequestFailure
            || (property_exists($exception, 'operation') && property_exists($exception, 'invalidResponse'))) {
            return new self(
                operation: method_exists($exception, 'operation')
                    ? (string) $exception->operation()
                    : (string) ($exception->operation ?? 'provider-request'),
                httpStatus: is_int($exception->status ?? null) ? $exception->status : null,
                classification: $exception->invalidResponse
                    ? 'invalid_response'
                    : self::classificationForStatus($exception->status ?? null),
            );
        }

        if ($exception instanceof ProviderFundingConfigurationFailure) {
            return new self('configuration', null, 'provider_unavailable');
        }

        return new self('provider-request', null, self::classificationForException($exception));
    }

    public static function isProviderFailure(Throwable $exception): bool
    {
        return $exception instanceof ProviderFundingRequestFailure
            || $exception instanceof ProviderFundingConfigurationFailure
            || (property_exists($exception, 'operation') && property_exists($exception, 'invalidResponse'));
    }

    /** @return array{operation: string, http_status: int|null, classification: string, retryable: bool} */
    public function safeDiagnostics(): array
    {
        return [
            'operation' => $this->operation,
            'http_status' => $this->httpStatus,
            'classification' => $this->classification,
            'retryable' => true,
        ];
    }

    private static function classificationForStatus(?int $status): string
    {
        return match ($status) {
            401 => 'authentication_failed',
            403 => 'authorization_failed',
            408, 504 => 'timeout',
            429, 500, 502, 503 => 'provider_unavailable',
            default => 'provider_unavailable',
        };
    }

    private static function classificationForException(Throwable $exception): string
    {
        $message = mb_strtolower($exception->getMessage());

        return str_contains($message, 'timeout') || str_contains($message, 'timed out')
            ? 'timeout'
            : (str_contains($message, 'invalid response') || str_contains($message, 'malformed')
                ? 'invalid_response'
                : 'provider_unavailable');
    }
}
