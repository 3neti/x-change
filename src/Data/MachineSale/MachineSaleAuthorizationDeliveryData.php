<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Data\MachineSale;

use LBHurtado\XChange\Models\MachineSale;

final class MachineSaleAuthorizationDeliveryData
{
    public function __construct(
        public readonly string $deliveryReference,
        public readonly MachineSale $sale,
    ) {}
}
