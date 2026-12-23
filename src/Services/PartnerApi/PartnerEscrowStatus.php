<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\PartnerApi;

use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Models\ReserveTransfer;

final class PartnerEscrowStatus
{
    public function present(ReserveTransfer $transfer, string $externalReference): array
    {
        $issued = $transfer->status === 'issued' && $transfer->voucher_id !== null;

        return [
            'external_reference' => $externalReference,
            'reserve_reference' => $transfer->reference,
            'status' => $transfer->status,
            'voucher_id' => $transfer->voucher_id,
            'code' => $issued ? Voucher::query()->whereKey($transfer->voucher_id)->value('code') : null,
            'status_url' => route('x-change.partner-api.pay-codes.by-reference.show', ['externalReference' => $externalReference], false),
        ];
    }
}
