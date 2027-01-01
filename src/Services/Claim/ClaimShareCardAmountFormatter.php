<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Claim;

use Brick\Money\Money;
use LBHurtado\Voucher\Enums\VoucherType;
use LBHurtado\Voucher\Models\Voucher;

final class ClaimShareCardAmountFormatter
{
    public function format(Voucher $voucher): string
    {
        $instructions = $voucher->instructions;
        $usesInstructionCash = ! $voucher->exists
            || ($voucher->isLocked() && filled(data_get($voucher->metadata, 'treasury.pending_escrow_reference')));
        $amount = data_get($instructions, 'voucher_type') === VoucherType::PAYABLE
            ? data_get($instructions, 'target_amount')
            : ($usesInstructionCash ? data_get($instructions, 'cash.amount') : data_get($voucher, 'cash.amount'));
        $currency = strtoupper((string) ($usesInstructionCash
            ? data_get($instructions, 'cash.currency', 'PHP')
            : data_get($voucher, 'cash.currency', 'PHP')));
        $value = $amount instanceof Money
            ? $amount->getAmount()->toFloat()
            : (is_numeric($amount) ? (float) $amount : 0.0);
        $symbol = $currency === 'PHP' ? '₱' : $currency.' ';

        return $symbol.number_format($value, 2);
    }
}
