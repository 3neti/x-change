<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\MachineSale;

use Illuminate\Support\Facades\DB;
use LBHurtado\XChange\Enums\MachineSaleStatus;
use LBHurtado\XChange\Jobs\MachineSale\DeliverMachineSaleAuthorizationJob;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Models\MachineSaleAuthorizationOutbox;
use LBHurtado\XChange\Models\PaymentAttempt;

final class QueueMachineSaleAuthorization
{
    public function handle(PaymentAttempt $attempt): void
    {
        $outbox = DB::transaction(function () use ($attempt): ?MachineSaleAuthorizationOutbox {
            $sale = MachineSale::query()
                ->where('payment_attempt_id', $attempt->getKey())
                ->lockForUpdate()
                ->first();

            if (! $sale instanceof MachineSale || in_array($sale->status, [
                MachineSaleStatus::Refunded,
                MachineSaleStatus::RefundPending,
                MachineSaleStatus::Dispensed,
                MachineSaleStatus::DispenseFailed,
                MachineSaleStatus::Expired,
                MachineSaleStatus::ReviewRequired,
            ], true)) {
                return null;
            }

            if ($sale->status === MachineSaleStatus::AwaitingPayment) {
                $sale->forceFill(['status' => MachineSaleStatus::PaymentConfirmed])->save();
            }

            return MachineSaleAuthorizationOutbox::query()->firstOrCreate(
                ['machine_sale_id' => $sale->getKey()],
                ['status' => 'pending'],
            );
        }, 3);

        if ($outbox instanceof MachineSaleAuthorizationOutbox && $outbox->delivered_at === null) {
            DeliverMachineSaleAuthorizationJob::dispatch((int) $outbox->getKey())->afterCommit();
        }
    }
}
