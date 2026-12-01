<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Jobs\Execution;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use LBHurtado\XChange\Models\VoucherEventDelivery;
use LBHurtado\XChange\Services\Execution\VoucherEventDelivery as DeliveryService;
use Throwable;

final class DeliverVoucherEvent implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;
    public int $timeout = 30;
    public int $uniqueFor = 120;

    public function __construct(public readonly int $deliveryId)
    {
        $connection = (string) config('x-change.execution_events.connection', 'database');
        $store = (string) config('x-change.execution_events.lock_store', 'database');
        $this->onConnection($connection);
        $this->onQueue((string) config('x-change.execution_events.queue', 'voucher-events'));
    }

    public function uniqueId(): string
    {
        return 'voucher-event-delivery:'.$this->deliveryId;
    }

    public function uniqueVia(): Repository
    {
        return Cache::store((string) config('x-change.execution_events.lock_store', 'database'));
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return [
            'package:x-change',
            'lane:'.app(\LBHurtado\XChange\Queue\QueueTopologyManifest::class)->laneFor(self::class),
            'job:'.class_basename(self::class),
        ];
    }

    public function handle(DeliveryService $delivery): void
    {
        $delivery->deliver($this->deliveryId);
    }

    public function failed(?Throwable $exception): void
    {
        VoucherEventDelivery::query()->whereKey($this->deliveryId)->whereIn('status', ['pending', 'sending'])
            ->update(['last_error' => 'notification_worker_failed']);
    }
}
