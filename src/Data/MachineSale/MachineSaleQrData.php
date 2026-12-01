<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Data\MachineSale;

use Spatie\LaravelData\Data;

final class MachineSaleQrData extends Data
{
    public function __construct(
        public string $saleReference,
        public string $payCode,
        public string $paymentAttemptReference,
        public string $qrContent,
        public string $qrFormat,
        public bool $replayed,
    ) {}
}
