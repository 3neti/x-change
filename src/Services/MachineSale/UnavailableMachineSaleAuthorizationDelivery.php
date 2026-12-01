<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\MachineSale;

use LogicException;
use LBHurtado\XChange\Contracts\MachineSaleAuthorizationDeliveryContract;
use LBHurtado\XChange\Models\MachineSale;

final class UnavailableMachineSaleAuthorizationDelivery implements MachineSaleAuthorizationDeliveryContract
{
    public function deliver(MachineSale $sale): void
    {
        throw new LogicException('No machine-sale authorization delivery transport is configured.');
    }
}
