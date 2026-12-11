<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Jobs\Payment;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use LBHurtado\XChange\Actions\Operations\RecordExternalJobFailure;
use LBHurtado\XChange\Actions\Payment\VerifyPaymentAttempt;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Models\PaymentAttempt;
use LBHurtado\XChange\Queue\Concerns\HasSafeQueueTags;
use LBHurtado\XChange\Queue\Concerns\ProviderVerificationRetryPolicy;
use LBHurtado\XChange\Queue\Middleware\InstrumentedMachineProviderRateLimit;
use LBHurtado\XChange\Queue\Middleware\ProviderVerificationRateLimit;
use Throwable;

class VerifyPaymentAttemptJob implements ShouldBeUnique, ShouldQueue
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

    public ?float $dispatchRequestedAt = null;

    /** @var list<int> */
    public array $backoff = [30, 120, 300, 900];

    public function __construct(
        public readonly int $paymentAttemptId,
        public readonly string $providerCode,
        public readonly PaymentVerificationTrigger $trigger,
    ) {
        $this->uniqueFor = (int) config('x-change.payment.attempts.verification_lock_seconds', 120);
        $this->dispatchRequestedAt = microtime(true);
        $this->onQueue($trigger === PaymentVerificationTrigger::MachineFast
            ? (string) config('x-change.machine_sales.fast_verification.queue', 'x-change-machine-payments')
            : self::Queue);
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
            $this->trigger === PaymentVerificationTrigger::MachineFast
                ? new InstrumentedMachineProviderRateLimit('x-change-provider-verification')
                : new ProviderVerificationRateLimit('x-change-provider-verification'),
        ];
    }

    public function uniqueId(): string
    {
        return 'payment-attempt:'.$this->paymentAttemptId;
    }

    public function handle(VerifyPaymentAttempt $verify): void
    {
        $attempt = PaymentAttempt::query()->findOrFail($this->paymentAttemptId);

        if ($attempt->provider_code !== $this->providerCode) {
            return;
        }

        if ($this->trigger !== PaymentVerificationTrigger::MachineFast) {
            $verify->handle($attempt, $this->trigger);

            return;
        }

        $startedAt = microtime(true);
        $elapsedSinceDispatch = $this->dispatchRequestedAt === null ? null : max(0, (int) round(($startedAt - $this->dispatchRequestedAt) * 1000));
        Log::info('Machine payment verification started.', [
            'payment_attempt_id' => $this->paymentAttemptId,
            'trigger' => $this->trigger->value,
            'job_attempt' => $this->attempts(),
            'queue_wait_ms' => $this->attempts() <= 1 ? $elapsedSinceDispatch : null,
            'elapsed_since_dispatch_ms' => $elapsedSinceDispatch,
        ]);

        try {
            $result = $verify->handle($attempt, $this->trigger);
            Log::info('Machine payment verification completed.', [
                'payment_attempt_id' => $this->paymentAttemptId,
                'trigger' => $this->trigger->value,
                'status' => $result->status->value,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Machine payment verification failed.', [
                'payment_attempt_id' => $this->paymentAttemptId,
                'trigger' => $this->trigger->value,
                'exception' => $exception::class,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);
            throw $exception;
        }
    }

    public function failed(Throwable $exception): void
    {
        app(RecordExternalJobFailure::class)->handle(
            jobType: class_basename(self::class),
            subjectType: 'payment_attempt',
            subjectId: $this->paymentAttemptId,
            failure: $exception,
            providerCode: $this->providerCode,
            trigger: $this->trigger->value,
        );
    }
}
