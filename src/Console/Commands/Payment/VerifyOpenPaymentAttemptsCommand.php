<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Payment;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LBHurtado\XChange\Enums\MachineSaleStatus;
use LBHurtado\XChange\Enums\PaymentAttemptStatus;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Jobs\Payment\VerifyPaymentAttemptJob;
use LBHurtado\XChange\Models\PaymentAttempt;

class VerifyOpenPaymentAttemptsCommand extends Command
{
    protected $signature = 'xchange:payments:verify-open
        {--provider=netbank : Payment provider code}
        {--limit= : Maximum attempts to inspect in this run}
        {--machine-active : Restrict to recent, unpaid machine sales}
        {--machine-fast : Dispatch active machine checks to the dedicated queue}
        {--created-since= : Restrict to attempts created at or after this UTC timestamp}';

    protected $description = 'Queue authoritative provider verification for open Payment Attempts';

    public function handle(): int
    {
        if ($this->option('machine-fast') && ! $this->option('machine-active')) {
            $this->components->error('Fast machine checks require the active machine filter.');

            return self::INVALID;
        }
        $provider = strtolower(trim((string) $this->option('provider')));

        if ($provider === '' || ! config()->has("x-change.funding.providers.{$provider}")) {
            $this->components->error('The requested payment provider is not configured.');

            return self::INVALID;
        }

        if (! (bool) config("x-change.funding.providers.{$provider}.enabled", false)) {
            $this->components->info("Payment provider [{$provider}] is disabled; no checks were queued.");

            return self::SUCCESS;
        }

        $configuredLimit = max(
            1,
            (int) config('x-change.payment.attempts.scheduled_batch_size', 100),
        );
        $requestedLimit = $this->option('limit');
        $limit = $requestedLimit === null
            ? $configuredLimit
            : min($configuredLimit, max(1, (int) $requestedLimit));
        $since = $this->option('created-since');
        $createdSince = null;
        if ($since !== null) {
            try {
                if (! is_string($since) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $since) !== 1) {
                    throw new \InvalidArgumentException;
                }
                $createdSince = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $since, 'UTC');
                if ($createdSince === false || $createdSince->format('Y-m-d\TH:i:s\Z') !== $since) {
                    throw new \InvalidArgumentException;
                }
            } catch (\Throwable) {
                $this->components->error('The creation cutoff must be a valid UTC timestamp.');

                return self::INVALID;
            }
        }

        $queued = 0;
        $leaseLost = false;

        PaymentAttempt::query()
            ->where('provider_code', $provider)
            ->when($this->option('machine-active'), function ($query): void {
                $activeSeconds = max(10, min(900, (int) config('x-change.machine_sales.fast_verification.active_seconds', 180)));
                $query->where('instructions_created_at', '>=', now()->subSeconds($activeSeconds))
                    ->where('expires_at', '>', now())
                    ->whereIn('status', [PaymentAttemptStatus::AwaitingPayment, PaymentAttemptStatus::Verifying, PaymentAttemptStatus::Verified])
                    ->whereExists(function ($sale): void {
                        $sale->select(DB::raw('1'))->from('x_change_machine_sales')
                            ->whereColumn('x_change_machine_sales.payment_attempt_id', 'x_change_payment_attempts.id')
                            ->where('x_change_machine_sales.status', MachineSaleStatus::AwaitingPayment->value);
                    });
            })
            ->when($createdSince !== null, fn ($query) => $query->where('created_at', '>=', $createdSince))
            ->where(function ($query): void {
                $query->whereIn('status', [
                    PaymentAttemptStatus::AwaitingPayment,
                    PaymentAttemptStatus::Verifying,
                    PaymentAttemptStatus::Verified,
                ])->orWhere(function ($late): void {
                    $late->where('status', PaymentAttemptStatus::Expired)
                        ->whereNotNull('instructions_created_at')
                        ->where('expires_at', '>=', now()->subDays(max(1, (int) config('x-change.payment.attempts.late_reconciliation_days', 7))))
                        ->where(function ($checked): void {
                            $checked->whereNull('last_checked_at')
                                ->orWhere('last_checked_at', '<=', now()->subMinutes(max(1, (int) config('x-change.payment.attempts.late_reconciliation_interval_minutes', 15))));
                        });
                });
            })
            ->orderByRaw('case when last_checked_at is null then 0 else 1 end')
            ->oldest('last_checked_at')
            ->oldest('expires_at')
            ->oldest('id')
            ->limit($limit)
            ->each(function (PaymentAttempt $attempt) use ($provider, &$queued, &$leaseLost): bool {
                if ($this->option('machine-fast') && app()->bound('x-change.machine-verifier.lease')
                    && ! app('x-change.machine-verifier.lease')->isOwnedByCurrentProcess()) {
                    $leaseLost = true;

                    return false;
                }
                VerifyPaymentAttemptJob::dispatch(
                    paymentAttemptId: (int) $attempt->getKey(),
                    providerCode: $provider,
                    trigger: $this->option('machine-fast') ? PaymentVerificationTrigger::MachineFast : PaymentVerificationTrigger::Schedule,
                );
                if ($this->option('machine-fast')) {
                    Cache::put('x-change:machine-payment-verifier:last-dispatch-requested', now()->toIso8601String(), 3600);
                    Log::info('Machine payment verification dispatch requested.', [
                        'payment_attempt_id' => (int) $attempt->getKey(),
                        'trigger' => PaymentVerificationTrigger::MachineFast->value,
                    ]);
                }
                $queued++;

                return true;
            });

        if ($leaseLost) {
            $this->components->error('The machine verifier lost its lease before completing the batch.');

            return self::FAILURE;
        }

        $this->components->info($this->option('machine-fast')
            ? "Requested verification for {$queued} active machine payment(s)."
            : "Queued {$queued} payment verification check(s).");

        return self::SUCCESS;
    }
}
