<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Jobs\Funding;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use LBHurtado\EmiCore\Models\ProviderFundingObservation;
use LBHurtado\EmiCore\Models\WebhookReceipt;
use LBHurtado\XChange\Actions\Funding\FinalizeFundingSuspenseMonitoring;
use LBHurtado\XChange\Actions\Funding\SettleVerifiedFundingIntent;
use LBHurtado\XChange\Actions\Funding\VerifyFundingWebhookReceipt;
use LBHurtado\XChange\Actions\Operations\RecordExternalJobFailure;
use LBHurtado\XChange\Enums\FundingAddressStatus;
use LBHurtado\XChange\Enums\FundingIntentStatus;
use LBHurtado\XChange\Models\FundingIntent;
use LBHurtado\XChange\Models\StandingFundingAddress;
use LBHurtado\XChange\Queue\Concerns\HasSafeQueueTags;
use LBHurtado\XChange\Queue\Concerns\ProviderVerificationRetryPolicy;
use LBHurtado\XChange\Queue\Middleware\ProviderVerificationRateLimit;
use LBHurtado\XChange\Services\Funding\StandingFundingSyncAdmission;
use Throwable;

class VerifyFundingWebhookReceiptJob implements ShouldQueue
{
    use Dispatchable;
    use HasSafeQueueTags;
    use InteractsWithQueue;
    use ProviderVerificationRetryPolicy;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public const string Queue = 'x-change-funding';

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public ?string $providerCode = null;

    /** @var list<int> */
    public array $backoff = [30, 120, 300, 900];

    public function __construct(
        public readonly int $webhookReceiptId,
    ) {
        $this->onQueue(self::Queue);
    }

    /** @return list<RateLimited> */
    public function middleware(): array
    {
        $this->providerCode = WebhookReceipt::query()
            ->whereKey($this->webhookReceiptId)
            ->value('provider_code');

        return [new ProviderVerificationRateLimit('x-change-provider-verification')];
    }

    public function handle(
        VerifyFundingWebhookReceipt $verify,
        SettleVerifiedFundingIntent $settle,
        FinalizeFundingSuspenseMonitoring $finalizeMonitoring,
        StandingFundingSyncAdmission $admission,
    ): void {
        $receipt = WebhookReceipt::query()->findOrFail($this->webhookReceiptId);

        $verify->handle($receipt);

        $observationIds = ProviderFundingObservation::query()
            ->where('webhook_receipt_id', $receipt->getKey())
            ->pluck('id');

        if ($observationIds->isNotEmpty()) {
            FundingIntent::query()
                ->where('status', FundingIntentStatus::Verified)
                ->whereIn('matched_observation_id', $observationIds)
                ->eachById(fn (FundingIntent $intent) => $settle->handle($intent));
        }

        StandingFundingAddress::query()
            ->where('provider_code', $receipt->provider_code)
            ->where('status', FundingAddressStatus::Active)
            ->oldest('last_checked_at')
            ->limit(max(
                1,
                (int) config('x-change.funding.standing_addresses.webhook_batch_size', 100),
            ))
            ->eachById(function (StandingFundingAddress $address) use ($admission, $receipt): void {
                $decision = $admission->admit($address, 'webhook', (int) $receipt->getKey());

                if (! $decision->admitted) {
                    return;
                }

                SyncStandingFundingAddressJob::dispatch(
                    standingFundingAddressId: (int) $address->getKey(),
                    providerCode: $receipt->provider_code,
                    trigger: 'webhook',
                    webhookReceiptId: (int) $receipt->getKey(),
                    runtimeGeneration: $decision->generation,
                    runReference: $decision->runReference,
                    leaseToken: $decision->leaseToken,
                )->afterCommit();
            });

        $finalizeMonitoring->handle($receipt->getKey());
    }

    public function failed(Throwable $exception): void
    {
        app(RecordExternalJobFailure::class)->handle(
            jobType: class_basename(self::class),
            subjectType: 'webhook_receipt',
            subjectId: $this->webhookReceiptId,
            failure: $exception,
            trigger: 'webhook',
        );
    }
}
