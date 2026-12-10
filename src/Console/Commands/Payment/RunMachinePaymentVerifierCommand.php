<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Payment;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use LBHurtado\XChange\Jobs\Payment\RecordMachinePaymentWorkerHeartbeatJob;
use LBHurtado\XChange\Services\Payment\MachinePaymentWorkerReadiness;
use Throwable;

class RunMachinePaymentVerifierCommand extends Command
{
    protected $signature = 'xchange:payments:machine-verifier {--once : Run one verifier cycle}';

    protected $description = 'Continuously queue bounded verification checks for active machine sales';

    public function handle(): int
    {
        if (! config('x-change.machine_sales.fast_verification.dedicated_enabled', false)) {
            $this->components->error('The dedicated machine verifier is disabled.');

            return self::FAILURE;
        }

        if (! config('x-change.funding.providers.netbank.enabled', false)) {
            $this->components->error('The NetBank funding provider is disabled.');

            return self::FAILURE;
        }

        $interval = max(5, min(60, (int) config('x-change.machine_sales.fast_verification.interval_seconds', 10)));
        $lease = max(60, min(600, (int) config('x-change.machine_sales.fast_verification.lease_seconds', 120)));
        $batch = max(1, min(100, (int) config('x-change.machine_sales.fast_verification.batch_size', 20)));
        $lock = Cache::lock('x-change:machine-payment-verifier:leader', $lease);
        $stopping = false;
        $standbyReported = false;

        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, static function () use (&$stopping): void {
                $stopping = true;
            });
            pcntl_signal(SIGINT, static function () use (&$stopping): void {
                $stopping = true;
            });
        }

        do {
            if (! $lock->get()) {
                if (! $standbyReported) {
                    Log::info('Machine payment verifier is on standby.');
                    $standbyReported = true;
                }
                if ($this->option('once')) {
                    $this->components->info('Another verifier holds the leader lease.');

                    return self::SUCCESS;
                }
                sleep($interval);

                continue;
            }

            try {
                $standbyReported = false;
                Log::info('Machine payment verifier acquired the leader lease.');
                do {
                    if (! $lock->refresh()) {
                        Log::warning('Machine payment verifier lost its leader lease.');

                        if ($this->option('once')) {
                            return self::FAILURE;
                        }

                        break;
                    }

                    RecordMachinePaymentWorkerHeartbeatJob::dispatch();
                    $result = self::SUCCESS;
                    if (app(MachinePaymentWorkerReadiness::class)->isReady()) {
                        app()->instance('x-change.machine-verifier.lease', $lock);
                        $result = $this->call('xchange:payments:verify-open', [
                            '--provider' => 'netbank',
                            '--machine-active' => true,
                            '--machine-fast' => true,
                            '--limit' => $batch,
                        ]);
                    } else {
                        Log::warning('Machine payment worker heartbeat is unavailable; fast checks are paused.');
                    }
                    if (! $lock->refresh()) {
                        Log::warning('Machine payment verifier lost its leader lease after a cycle.');

                        if ($this->option('once')) {
                            return self::FAILURE;
                        }

                        break;
                    }
                    if ($result !== self::SUCCESS) {
                        Log::warning('Machine payment verifier cycle failed.', ['exit_code' => $result]);
                    } else {
                        Cache::put('x-change:machine-payment-verifier:heartbeat', now()->toIso8601String(), $lease);
                    }
                    if ($this->option('once')) {
                        return $result;
                    }
                    if (! $stopping) {
                        sleep($interval);
                    }
                } while (! $stopping);
            } catch (Throwable $exception) {
                Log::error('Machine payment verifier stopped.', ['exception' => $exception::class]);
                throw $exception;
            } finally {
                app()->forgetInstance('x-change.machine-verifier.lease');
                $lock->release();
            }
        } while (! $stopping && ! $this->option('once'));

        return self::SUCCESS;
    }
}
