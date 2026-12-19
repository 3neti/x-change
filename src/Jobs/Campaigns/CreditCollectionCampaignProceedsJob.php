<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Jobs\Campaigns;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use LBHurtado\XChange\Actions\Funding\CreditCampaignProceeds;
use LBHurtado\XChange\Jobs\Funding\SyncStandingFundingAddressJob;
use LBHurtado\XChange\Models\CampaignPaymentRecognition;
use LBHurtado\XChange\Queue\Concerns\HasSafeQueueTags;
use Throwable;

final class CreditCollectionCampaignProceedsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use HasSafeQueueTags;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 3600;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public readonly string $recognitionReference)
    {
        $this->onQueue(SyncStandingFundingAddressJob::Queue);
    }

    public function uniqueId(): string
    {
        return 'collection-campaign-proceeds:'.$this->recognitionReference;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->uniqueId()))->releaseAfter(10)->expireAfter(120)];
    }

    public static function eligible(CampaignPaymentRecognition $recognition): bool
    {
        return $recognition->provider_code === 'netbank'
            && $recognition->currency === 'PHP'
            && $recognition->provider_status === 'settled'
            && ! is_array(data_get($recognition->binding?->permitted_payment_rules, 'settlement_pay_code'))
            && $recognition->canonical_provider_funding_observation_id !== null
            && data_get($recognition->campaignRecord()->settings, 'collection_amount_minor') !== null;
    }

    public function handle(CreditCampaignProceeds $credit): void
    {
        $recognition = CampaignPaymentRecognition::query()
            ->where('reference', $this->recognitionReference)
            ->whereNotNull('campaign_payment_qr_binding_id')
            ->firstOrFail();

        if (self::eligible($recognition)) {
            $credit->handle(
                $recognition->reference,
                $recognition->canonicalObservation->provider_transaction_id,
                $recognition->net_amount_minor,
            );
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Collection campaign proceeds credit retries exhausted.', [
            'recognition_reference' => $this->recognitionReference,
            'failure_class' => $exception === null ? null : $exception::class,
        ]);
    }
}
