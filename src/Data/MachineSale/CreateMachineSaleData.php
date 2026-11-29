<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Data\MachineSale;

use Spatie\LaravelData\Data;

final class CreateMachineSaleData extends Data
{
    /**
     * @param  array<string, scalar|null>  $metadata
     */
    public function __construct(
        public string $environment,
        public string $deviceNo,
        public string $orderNo,
        public string $merchantNo,
        public string $productId,
        public string $productName,
        public int $amountMinor,
        public string $currency,
        public string $purpose,
        public string $callbackProfile,
        public ?string $attach,
        public array $metadata = [],
        public string $provider = 'netbank',
    ) {}
}
