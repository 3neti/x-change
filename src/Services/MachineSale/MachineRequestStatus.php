<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\MachineSale;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

final class MachineRequestStatus
{
    public function record(string $clientId, string $environment, string $deviceId, string $order, string $outcome, DateTimeInterface $receivedAt): void
    {
        try {
            DB::table('x_change_machine_request_statuses')->upsert([[
                'partner_api_client_id' => $clientId,
                'environment' => $environment,
                'device_id' => $deviceId,
                'order_reference' => $order,
                'outcome' => $outcome,
                'received_at' => $receivedAt,
            ]], ['partner_api_client_id', 'environment', 'device_id'], ['order_reference', 'outcome', 'received_at']);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
