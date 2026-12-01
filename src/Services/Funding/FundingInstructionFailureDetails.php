<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Funding;

use LBHurtado\PaymentGateway\Exceptions\NetbankFundingConfigurationException;
use LBHurtado\PaymentGateway\Exceptions\NetbankFundingRequestFailed;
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
        if ($exception instanceof NetbankFundingRequestFailed
            || (property_exists($exception, 'operation') && property_exists($exception, 'invalidResponse'))) {
            return new self(
                operation: (string) $exception->operation,
                httpStatus: is_int($exception->status ?? null) ? $exception->status : null,
                classification: $exception->invalidResponse
                    ? 'invalid_provider_response'
                    : 'provider_http_failure',
            );
        }

        if ($exception instanceof NetbankFundingConfigurationException) {
            return new self('configuration', null, 'provider_configuration');
        }

        return new self('unknown', null, 'provider_unavailable');
    }

    public static function isProviderFailure(Throwable $exception): bool
    {
        return $exception instanceof NetbankFundingRequestFailed
            || $exception instanceof NetbankFundingConfigurationException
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
}
