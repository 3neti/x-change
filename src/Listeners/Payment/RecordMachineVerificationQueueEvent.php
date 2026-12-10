<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Listeners\Payment;

use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\UniqueJobSkipped;
use Illuminate\Support\Facades\Log;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Jobs\Payment\VerifyPaymentAttemptJob;

final class RecordMachineVerificationQueueEvent
{
    public function queued(JobQueued $event): void
    {
        $this->record($event->job, 'Machine payment verification queued.');
    }

    public function skipped(UniqueJobSkipped $event): void
    {
        $this->record($event->job, 'Machine payment verification skipped as duplicate.');
    }

    private function record(mixed $job, string $message): void
    {
        if (! $job instanceof VerifyPaymentAttemptJob || $job->trigger !== PaymentVerificationTrigger::MachineFast) {
            return;
        }

        Log::info($message, ['payment_attempt_id' => $job->paymentAttemptId, 'trigger' => $job->trigger->value]);
    }
}
