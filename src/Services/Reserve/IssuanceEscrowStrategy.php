<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use Illuminate\Database\Eloquent\Model;
use LBHurtado\XChange\Data\PayCode\GeneratePayCodeResultData;
use LBHurtado\XChange\Models\PayCodeIssuanceFundingOrder;
use LBHurtado\XChange\Models\ReserveTransfer;

interface IssuanceEscrowStrategy
{
    /** @param array<string, mixed> $instructions */
    public function issue(Model $issuer, array $instructions, ?string $key, ?PayCodeIssuanceFundingOrder $order = null): GeneratePayCodeResultData|ReserveTransfer;
}
