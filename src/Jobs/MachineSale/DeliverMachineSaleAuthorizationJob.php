<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Jobs\MachineSale;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LBHurtado\XApi\ConnectionResolver;
use LBHurtado\XApi\Contracts\AuthorizationDelivery;
use LBHurtado\XChange\Contracts\MachineSaleAuthorizationDeliveryContract;
use LBHurtado\XChange\Contracts\MachineSaleAuthorizationDeliveryWithReferenceContract;
use LBHurtado\XChange\Data\MachineSale\MachineSaleAuthorizationDeliveryData;
use LBHurtado\XChange\Enums\MachineSaleStatus;
use LBHurtado\XChange\Models\MachineSaleAuthorizationOutbox;
use LBHurtado\XChange\Queue\Concerns\HasSafeQueueTags;
use Throwable;

final class DeliverMachineSaleAuthorizationJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use HasSafeQueueTags;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 0;

    public int $timeout = 30;

    /** @var list<int> */
    public array $backoff = [30, 120, 300, 900];

    public function __construct(public readonly int $outboxId)
    {
        $this->onQueue('x-change-machine-sales');
    }

    public function uniqueId(): string
    {
        return 'machine-sale-authorization:'.$this->outboxId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->uniqueId()))->releaseAfter(5)->expireAfter(120)->shared()];
    }

    public function handle(MachineSaleAuthorizationDeliveryContract $delivery, ?Container $container = null): void
    {
        $container ??= app(Container::class);
        $outbox = MachineSaleAuthorizationOutbox::query()->with('sale')->findOrFail($this->outboxId);
        if ($outbox->delivered_at !== null || $outbox->sale === null) {
            return;
        }

        $startedAt = microtime(true);
        Log::info('Machine authorization delivery started.', ['machine_sale_id' => $outbox->machine_sale_id, 'outbox_id' => $outbox->getKey()]);
        try {
            $connection = data_get($outbox->sale->metadata, 'x_api_connection');
            if (is_string($connection) && $connection !== '') {
                if (! class_exists(ConnectionResolver::class)) {
                    throw new \RuntimeException('The frozen API connection is unavailable.');
                }
                $resolver = $container->make(ConnectionResolver::class);
                $driver = $resolver->driver($connection);
                if (! $driver instanceof AuthorizationDelivery) {
                    throw new \RuntimeException('The frozen API connection cannot deliver authorization.');
                }
                if ($driver->key() !== $outbox->sale->callback_profile) {
                    throw new \RuntimeException('The frozen API connection no longer matches the sale driver.');
                }
                $driver->deliver($outbox->sale->device_no, $outbox->sale->order_no, [...($outbox->sale->metadata ?? []), 'x_api_amount_minor' => (int) $outbox->sale->amount_minor], $resolver->settings($connection));
            } elseif ($container->bound(MachineSaleAuthorizationDeliveryWithReferenceContract::class)) {
                $candidate = $container->make(MachineSaleAuthorizationDeliveryWithReferenceContract::class);
                if ($candidate instanceof MachineSaleAuthorizationDeliveryWithReferenceContract) {
                    $candidate->deliver(new MachineSaleAuthorizationDeliveryData(
                        deliveryReference: $outbox->reference,
                        sale: $outbox->sale,
                    ));
                } else {
                    $delivery->deliver($outbox->sale);
                }
            } else {
                $delivery->deliver($outbox->sale);
            }
        } catch (Throwable $exception) {
            Log::warning('Machine authorization delivery failed.', [
                'machine_sale_id' => $outbox->machine_sale_id,
                'outbox_id' => $outbox->getKey(),
                'failure_type' => $exception::class,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);
            DB::transaction(function () use ($outbox, $exception): void {
                $locked = MachineSaleAuthorizationOutbox::query()->lockForUpdate()->findOrFail($outbox->getKey());
                $locked->forceFill([
                    'status' => 'pending',
                    'attempts' => $locked->attempts + 1,
                    'last_error_class' => $exception::class,
                ])->save();
            }, 3);

            throw $exception;
        }

        DB::transaction(function () use ($outbox): void {
            $locked = MachineSaleAuthorizationOutbox::query()->with('sale')->lockForUpdate()->findOrFail($outbox->getKey());
            if ($locked->delivered_at !== null || $locked->sale === null) {
                return;
            }
            $locked->forceFill(['status' => 'delivered', 'attempts' => $locked->attempts + 1, 'delivered_at' => now(), 'last_error_class' => null])->save();
            $locked->sale->forceFill(['status' => MachineSaleStatus::AuthorizationDelivered])->save();
        }, 3);
        Log::info('Machine authorization delivery completed.', [
            'machine_sale_id' => $outbox->machine_sale_id,
            'outbox_id' => $outbox->getKey(),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);
    }
}
