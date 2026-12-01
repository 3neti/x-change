<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Contracts;

use LBHurtado\XChange\Data\MachineSale\MachineSaleAuthorizationDeliveryData;

interface MachineSaleAuthorizationDeliveryWithReferenceContract
{
    public function deliver(MachineSaleAuthorizationDeliveryData $delivery): void;
}
