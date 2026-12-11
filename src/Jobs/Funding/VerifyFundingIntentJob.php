<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Jobs\Funding;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use LBHurtado\XChange\Actions\Funding\MonitorDirectFundingExceptions;
use LBHurtado\XChange\Actions\Funding\SettleVerifiedFundingIntent;
use LBHurtado\XChange\Actions\Funding\VerifyFundingIntent;
use LBHurtado\XChange\Actions\Operations\RecordExternalJobFailure;
use LBHurtado\XChange\Data\Funding\FundingIntentVerificationData;
use LBHurtado\XChange\Enums\FundingIntentStatus;
use LBHurtado\XChange\Enums\FundingVerificationTrigger;
use LBHurtado\XChange\Exceptions\FundingSettlementDenied;
use LBHurtado\XChange\Models\FundingIntent;
use LBHurtado\XChange\Queue\Concerns\HasSafeQueueTags;
use LBHurtado\XChange\Queue\Concerns\ProviderVerificationRetryPolicy;
use LBHurtado\XChange\Queue\Middleware\ProviderVerificationRateLimit;
use Throwable;

class VerifyFundingIntentJob implements ShouldBeUnique, ShouldQueue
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

    public int $uniqueFor;

    /** @var list<int> */
    public array $backoff = [30, 120, 300, 900];

    public function __construct(
        public readonly int $fundingIntentId,
        public readonly string $providerCode,
        public readonly FundingVerificationTrigger $trigger,
        public readonly string $actorId,
        public readonly ?int $webhookReceiptId = null,
    ) {
        $this->uniqueFor = (int) config('x-change.funding.verification_lock_seconds', 120);
        $this->onQueue(self::Queue);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->uniqueId()))
                ->releaseAfter(5)
                ->expireAfter($this->uniqueFor)
                ->shared(),
            new ProviderVerificationRateLimit('x-change-provider-verification'),
        ];
    }

    public function uniqueId(): string
    {
        return 'funding-intent:'.$this->fundingIntentId;
    }

    public function handle(
        VerifyFundingIntent $verify,
        SettleVerifiedFundingIntent $settle,
    ): void {
        $intent = FundingIntent::query()->findOrFail($this->fundingIntentId);

        if ($intent->provider_code !== $this->providerCode) {
            return;
        }

        if (data_get($intent->metadata, 'direct_qr_monitor') === true
            && in_array($intent->status, [FundingIntentStatus::Expired, FundingIntentStatus::Cancelled, FundingIntentStatus::Settled, FundingIntentStatus::Suspense, FundingIntentStatus::Reversed], true)) {
            if ($intent->status === FundingIntentStatus::Settled) {
                $intent = $verify->handle($intent, new FundingIntentVerificationData(
                    trigger: $this->trigger, actorId: $this->actorId, webhookReceiptId: $this->webhookReceiptId,
                ));
            }
            app(MonitorDirectFundingExceptions::class)->handle($intent);

            return;
        }

        $intent = $verify->handle($intent, new FundingIntentVerificationData(
            trigger: $this->trigger,
            actorId: $this->actorId,
            webhookReceiptId: $this->webhookReceiptId,
        ));

        if ($intent->status === FundingIntentStatus::Verified) {
            try {
                $settle->handle($intent);
            } catch (FundingSettlementDenied $exception) {
                $recovered = $verify->recoverClosedVerified($intent, new FundingIntentVerificationData(
                    trigger: $this->trigger,
                    actorId: $this->actorId,
                    webhookReceiptId: $this->webhookReceiptId,
                ));
                if ($recovered === null) {
                    throw $exception;
                }
            }
        }
    }

    public function failed(Throwable $exception): void
    {
        app(RecordExternalJobFailure::class)->handle(
            jobType: class_basename(self::class),
            subjectType: 'funding_intent',
            subjectId: $this->fundingIntentId,
            failure: $exception,
            providerCode: $this->providerCode,
            trigger: $this->trigger->value,
        );
    }
}
