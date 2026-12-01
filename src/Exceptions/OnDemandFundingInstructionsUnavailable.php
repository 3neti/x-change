<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Exceptions;

use RuntimeException;

final class OnDemandFundingInstructionsUnavailable extends RuntimeException
{
    public function __construct(
        public readonly string $orderReference,
        public readonly string $fundingIntentReference,
        public readonly string $operation,
        public readonly ?int $httpStatus,
        public readonly string $classification,
    ) {
        parent::__construct('Payment QR temporarily unavailable. Do not pay yet.');
    }

    /**
     * @return array{operation: string, http_status: int|null, classification: string, retryable: bool}
     */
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
