<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\MachineSale;

use Illuminate\Support\Facades\DB;
use LogicException;
use LBHurtado\XChange\Enums\MachineSaleStatus;
use LBHurtado\XChange\Models\MachineSale;

final class RequestMachineSaleRefundReview
{
    /** @param array<string, mixed> $payload */
    public function handle(MachineSale $sale, string $reason, array $payload = []): MachineSale
    {
        return DB::transaction(function () use ($sale, $reason, $payload): MachineSale {
            $locked = MachineSale::query()->lockForUpdate()->findOrFail($sale->getKey());
            $reason = trim($reason);

            if ($reason === '') {
                throw new LogicException('A refund review reason is required.');
            }

            if ($locked->status === MachineSaleStatus::RefundPending) {
                return $locked;
            }

            if (! in_array($locked->status, [MachineSaleStatus::DispenseFailed, MachineSaleStatus::AuthorizationDelivered], true)) {
                throw new LogicException('This machine sale is not eligible for refund review.');
            }

            $locked->forceFill([
                'status' => MachineSaleStatus::RefundPending,
                'metadata' => [...($locked->metadata ?? []), 'refund_review' => ['reason' => $reason, 'payload' => $payload, 'requested_at' => now()->toIso8601String()]],
            ])->save();

            return $locked->refresh();
        }, 3);
    }
}
