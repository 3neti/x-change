<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use Illuminate\Database\Eloquent\Model;
use LBHurtado\XChange\Actions\PayCode\GeneratePayCode;
use LBHurtado\XChange\Data\PayCode\GeneratePayCodeResultData;
use LBHurtado\XChange\Models\PayCodeIssuanceFundingOrder;

final readonly class SharedIssuanceEscrow implements IssuanceEscrowStrategy
{
    public function __construct(private GeneratePayCode $generate) {}

    public function issue(Model $issuer, array $instructions, ?string $key, ?PayCodeIssuanceFundingOrder $order = null): GeneratePayCodeResultData
    {
        data_set($instructions, 'metadata.issuer_id', (string) $issuer->getKey());
        if ($order === null) {
            return $this->generate->handle($instructions);
        }
        if ($order->issuer_type !== $issuer::class || (string) $order->issuer_id !== (string) $issuer->getKey()) {
            throw new \RuntimeException('The paid order belongs to another issuer.');
        }
        data_set($instructions, '_meta.issuer_type', $issuer::class);
        data_set($instructions, '_meta.on_demand_funding_order', $order->reference);

        return $this->generate->handleFunded($instructions, $order);
    }
}
