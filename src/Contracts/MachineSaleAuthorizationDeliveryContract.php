<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Contracts;

use LBHurtado\XChange\Models\MachineSale;

interface MachineSaleAuthorizationDeliveryContract
{
    public function deliver(MachineSale $sale): void;
}
