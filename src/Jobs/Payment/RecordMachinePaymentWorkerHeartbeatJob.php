<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Jobs\Payment;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use LBHurtado\XChange\Queue\Concerns\HasSafeQueueTags;
use LBHurtado\XChange\Services\Payment\MachinePaymentWorkerReadiness;

class RecordMachinePaymentWorkerHeartbeatJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use HasSafeQueueTags;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $uniqueFor = 120;

    public function __construct()
    {
        $this->onQueue((string) config('x-change.machine_sales.fast_verification.queue', 'x-change-machine-payments'));
    }

    public function uniqueId(): string
    {
        return 'x-change-machine-payment-worker-heartbeat';
    }

    public function handle(): void
    {
        Cache::put(MachinePaymentWorkerReadiness::heartbeatKey(), now()->toIso8601String(), 180);
    }
}
