<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\UniqueJobSkipped;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LBHurtado\XChange\Enums\FundingVerificationTrigger;
use LBHurtado\XChange\Enums\PaymentAttemptStatus;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Jobs\Funding\SyncStandingFundingAddressJob;
use LBHurtado\XChange\Jobs\Funding\VerifyFundingIntentJob;
use LBHurtado\XChange\Jobs\Funding\VerifyFundingWebhookReceiptJob;
use LBHurtado\XChange\Jobs\Payment\MonitorPaymentAttemptJob;
use LBHurtado\XChange\Jobs\Payment\ReconcileValueFlowPayoutJob;
use LBHurtado\XChange\Jobs\Payment\RecordMachinePaymentWorkerHeartbeatJob;
use LBHurtado\XChange\Jobs\Payment\VerifyAdditionalQrPaymentJob;
use LBHurtado\XChange\Jobs\Payment\VerifyPaymentAttemptJob;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Models\PartnerApiClient;
use LBHurtado\XChange\Models\PaymentAttempt;
use LBHurtado\XChange\Providers\XChangeServiceProvider;
use LBHurtado\XChange\Queue\Middleware\InstrumentedMachineProviderRateLimit;
use LBHurtado\XChange\Services\Payment\MachinePaymentWorkerReadiness;
use LBHurtado\XChange\Services\Payment\ProviderVerificationBudget;

beforeEach(function (): void {
    Queue::fake();
    config()->set('x-change.funding.providers.netbank.enabled', true);
    config()->set('x-change.payment.attempts.scheduled_verification_enabled', true);
    config()->set('x-change.payment.attempts.scheduled_batch_size', 100);
    config()->set('x-change.payment.monitoring.scheduled_enabled', false);
});

it('reserves machine capacity within the shared provider budget and replenishes it', function (): void {
    $this->freezeTime();
    config()->set('x-change.machine_sales.fast_verification.dedicated_enabled', true);
    config()->set('x-change.machine_sales.fast_verification.reserved_provider_checks_per_minute', 1);
    config()->set('x-change.funding.verification_provider_rate_limit_per_minute', 4);
    config()->set('x-change.payment.attempts.verification_provider_rate_limit_per_minute', 4);
    $budget = app(ProviderVerificationBudget::class);
    RateLimiter::clear(md5('x-change-provider-verificationnetbank'));
    RateLimiter::clear(md5('x-change-provider-verificationnetbank:background'));

    expect($budget->acquire('netbank')['allowed'])->toBeTrue()
        ->and($budget->acquire('netbank')['allowed'])->toBeTrue()
        ->and($budget->acquire('netbank')['allowed'])->toBeTrue()
        ->and($budget->acquire('netbank')['reason'])->toBe('reserved_capacity')
        ->and($budget->acquire('NETBANK', true)['allowed'])->toBeTrue()
        ->and($budget->acquire('netbank', true)['reason'])->toBe('provider_limit')
        ->and($budget->acquire('other')['allowed'])->toBeTrue();
    $this->travel(61)->seconds();
    expect($budget->acquire('netbank')['allowed'])->toBeTrue();
});

it('shares the verification ceiling across concurrent worker processes', function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Process control is required to test shared cache contention.');
    }

    $directory = sys_get_temp_dir().'/xchange-budget-'.Str::uuid();
    config()->set([
        'cache.limiter' => 'provider_budget_test',
        'cache.stores.provider_budget_test' => ['driver' => 'file', 'path' => $directory],
        'x-change.machine_sales.fast_verification.dedicated_enabled' => true,
        'x-change.machine_sales.fast_verification.reserved_provider_checks_per_minute' => 1,
        'x-change.funding.verification_provider_rate_limit_per_minute' => 3,
        'x-change.payment.attempts.verification_provider_rate_limit_per_minute' => 3,
    ]);
    $this->app->forgetInstance(Illuminate\Cache\RateLimiter::class);
    RateLimiter::clearResolvedInstance(Illuminate\Cache\RateLimiter::class);
    mkdir($directory);
    $workers = [];

    try {
        foreach ([false, false, false, true, true, true] as $index => $priority) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $result = app(ProviderVerificationBudget::class)->acquire('netbank', $priority);
                file_put_contents($directory.'/result-'.$index, $result['reason']);
                exit(0);
            }
            expect($pid)->toBeGreaterThan(0);
            $workers[] = $pid;
        }

        foreach ($workers as $pid) {
            pcntl_waitpid($pid, $status);
            expect(pcntl_wexitstatus($status))->toBe(0);
        }

        $reasons = array_map(file_get_contents(...), glob($directory.'/result-*'));
        expect(array_count_values($reasons)['available'] ?? 0)->toBe(3)
            ->and($reasons)->not->toContain('budget_busy');
    } finally {
        app(Filesystem::class)->deleteDirectory($directory);
    }
});

it('keeps the original budget when the dedicated verifier is disabled', function (): void {
    config()->set('x-change.machine_sales.fast_verification.dedicated_enabled', false);
    config()->set('x-change.funding.verification_provider_rate_limit_per_minute', 2);
    config()->set('x-change.payment.attempts.verification_provider_rate_limit_per_minute', 2);
    RateLimiter::clear(md5('x-change-provider-verificationnetbank'));
    $budget = app(ProviderVerificationBudget::class);
    expect($budget->acquire('netbank')['allowed'])->toBeTrue()
        ->and($budget->acquire('netbank')['allowed'])->toBeTrue()
        ->and($budget->acquire('netbank')['allowed'])->toBeFalse();
});

it('queues only eligible enabled-provider Payment Attempts within the configured batch', function (): void {
    scheduledPaymentAttempt(expiresAt: now()->addMinutes(20));
    scheduledPaymentAttempt(expiresAt: now()->addMinutes(10));
    scheduledPaymentAttempt(expiresAt: now()->addMinutes(30));
    scheduledPaymentAttempt(status: PaymentAttemptStatus::Settled);
    config()->set('x-change.payment.attempts.scheduled_batch_size', 2);

    $this->artisan('xchange:payments:verify-open', [
        '--provider' => 'netbank',
        '--limit' => 99,
    ])->assertSuccessful();

    Queue::assertPushed(VerifyPaymentAttemptJob::class, 2);
    Queue::assertPushed(
        VerifyPaymentAttemptJob::class,
        fn (VerifyPaymentAttemptJob $job): bool => $job->trigger === PaymentVerificationTrigger::Schedule
            && $job->providerCode === 'netbank',
    );
});

it('does not queue Payment Attempts for a disabled provider', function (): void {
    scheduledPaymentAttempt();
    config()->set('x-change.funding.providers.netbank.enabled', false);

    $this->artisan('xchange:payments:verify-open')
        ->expectsOutputToContain('disabled')
        ->assertSuccessful();

    Queue::assertNotPushed(VerifyPaymentAttemptJob::class);
});

it('does not start the dedicated verifier without explicit configuration', function (): void {
    config()->set('x-change.machine_sales.fast_verification.dedicated_enabled', false);

    $this->artisan('xchange:payments:machine-verifier', ['--once' => true])->assertFailed();
    Queue::assertNotPushed(VerifyPaymentAttemptJob::class);
});

it('does not dispatch when another dedicated verifier holds the lease', function (): void {
    config()->set('x-change.machine_sales.fast_verification.dedicated_enabled', true);
    $lock = Cache::lock('x-change:machine-payment-verifier:leader', 120);
    expect($lock->get())->toBeTrue();

    try {
        $this->artisan('xchange:payments:machine-verifier', ['--once' => true])->assertSuccessful();
        Queue::assertNotPushed(VerifyPaymentAttemptJob::class);
    } finally {
        $lock->release();
    }
});

it('takes over after the previous verifier lease expires', function (): void {
    config()->set('x-change.machine_sales.fast_verification.dedicated_enabled', true);
    $this->freezeTime();
    $lock = Cache::lock('x-change:machine-payment-verifier:leader', 1);
    expect($lock->get())->toBeTrue();
    $this->travel(2)->seconds();

    $this->artisan('xchange:payments:machine-verifier', ['--once' => true])->assertSuccessful();
    expect(Cache::get('x-change:machine-payment-verifier:heartbeat'))->not->toBeNull();
});

it('coordinates a leader with a verifier in a separate process using shared cache', function (): void {
    if (! function_exists('pcntl_fork')) {
        test()->markTestSkipped('Requires pcntl for a separate verifier process.');
    }

    $database = tempnam(sys_get_temp_dir(), 'machine-verifier-cache-');
    $resultFile = tempnam(sys_get_temp_dir(), 'machine-verifier-result-');
    if ($database === false || $resultFile === false) {
        throw new RuntimeException('Unable to prepare the shared-cache fixture.');
    }
    $previousDriver = Cache::getDefaultDriver();
    config()->set('database.connections.machine_verifier_cache', ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => true]);
    config()->set('cache.stores.machine_verifier_cache', ['driver' => 'database', 'connection' => 'machine_verifier_cache', 'table' => 'cache', 'lock_table' => 'cache_locks', 'lock_lottery' => [0, 100]]);
    Schema::connection('machine_verifier_cache')->create('cache', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
    });
    Schema::connection('machine_verifier_cache')->create('cache_locks', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->string('owner');
        $table->integer('expiration');
    });
    Cache::setDefaultDriver('machine_verifier_cache');
    config()->set('x-change.machine_sales.fast_verification.dedicated_enabled', true);
    $leader = Cache::lock('x-change:machine-payment-verifier:leader', 120);

    try {
        expect($leader->get())->toBeTrue();
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('Unable to start the verifier fixture process.');
        }
        if ($pid === 0) {
            try {
                DB::purge('machine_verifier_cache');
                Cache::forgetDriver('machine_verifier_cache');
                $exitCode = Artisan::call('xchange:payments:machine-verifier', ['--once' => true]);
                file_put_contents($resultFile, json_encode(['exit' => $exitCode, 'output' => Artisan::output()], JSON_THROW_ON_ERROR));
                exit(0);
            } catch (Throwable $exception) {
                file_put_contents($resultFile, $exception::class);
                exit(1);
            }
        }
        pcntl_waitpid($pid, $status);
        expect(pcntl_wexitstatus($status))->toBe(0);
        $child = json_decode((string) file_get_contents($resultFile), true, flags: JSON_THROW_ON_ERROR);
        expect($child['exit'])->toBe(0)->and($child['output'])->toContain('Another verifier holds the leader lease.');

        $leader->release();
        $orphan = pcntl_fork();
        if ($orphan === -1) {
            throw new RuntimeException('Unable to start the orphaned-lease fixture process.');
        }
        if ($orphan === 0) {
            DB::purge('machine_verifier_cache');
            Cache::forgetDriver('machine_verifier_cache');
            exit(Cache::lock('x-change:machine-payment-verifier:leader', 1)->get() ? 0 : 1);
        }
        pcntl_waitpid($orphan, $status);
        expect(pcntl_wexitstatus($status))->toBe(0);
        sleep(2);
        $this->artisan('xchange:payments:machine-verifier', ['--once' => true])->assertSuccessful();
        expect(Cache::get('x-change:machine-payment-verifier:heartbeat'))->not->toBeNull();
    } finally {
        $leader->release();
        Cache::setDefaultDriver($previousDriver);
        Cache::forgetDriver('machine_verifier_cache');
        DB::purge('machine_verifier_cache');
        @unlink($database);
        @unlink($resultFile);
    }
});

it('does not report a current heartbeat when the verifier has not run', function (): void {
    config()->set('x-change.machine_sales.fast_verification.dedicated_enabled', true);
    Cache::forget('x-change:machine-payment-verifier:heartbeat');

    $this->artisan('xchange:payments:machine-verifier-health', ['--json' => true])
        ->expectsOutputToContain('"heartbeat_healthy":false')
        ->assertFailed();
});

it('requires a dedicated worker heartbeat independently of the verifier heartbeat', function (): void {
    config()->set('x-change.machine_sales.fast_verification.dedicated_enabled', true);
    config()->set('queue.default', 'redis');
    Cache::put('x-change:machine-payment-verifier:heartbeat', now()->toIso8601String(), 120);
    Cache::forget(MachinePaymentWorkerReadiness::heartbeatKey());
    $this->artisan('xchange:payments:machine-verifier-health', ['--json' => true])
        ->expectsOutputToContain('"worker_heartbeat_healthy":false')
        ->assertFailed();

    (new RecordMachinePaymentWorkerHeartbeatJob)->handle();
    $this->artisan('xchange:payments:machine-verifier-health', ['--json' => true])
        ->expectsOutputToContain('"worker_heartbeat_healthy":true');
    config()->set('x-change.machine_sales.fast_verification.queue', 'another-machine-queue');
    expect(app(MachinePaymentWorkerReadiness::class)->isReady())->toBeFalse();
    config()->set('queue.default', 'sync');
    Cache::put(MachinePaymentWorkerReadiness::heartbeatKey(), now()->toIso8601String(), 120);
    expect(app(MachinePaymentWorkerReadiness::class)->isReady())->toBeFalse();
});

it('rejects an unbounded fast-machine dispatch', function (): void {
    $this->artisan('xchange:payments:verify-open', ['--machine-fast' => true])->assertFailed();
    Queue::assertNotPushed(VerifyPaymentAttemptJob::class);
});

it('records queue acceptance and uniqueness skips without logging payment evidence', function (): void {
    Log::spy();
    $job = new VerifyPaymentAttemptJob(42, 'netbank', PaymentVerificationTrigger::MachineFast);
    Event::dispatch(new JobQueued('redis', 'x-change-machine-payments', 'job-id', $job, '{}', null));
    Event::dispatch(new UniqueJobSkipped($job));

    Log::shouldHaveReceived('info')->with('Machine payment verification queued.', ['payment_attempt_id' => 42, 'trigger' => 'machine_fast'])->once();
    Log::shouldHaveReceived('info')->with('Machine payment verification skipped as duplicate.', ['payment_attempt_id' => 42, 'trigger' => 'machine_fast'])->once();
});

it('defers a fast check at the existing provider rate limit and records the reason', function (): void {
    Log::spy();
    Cache::forget('x-change:machine-payment-verifier:provider-deferrals');
    RateLimiter::for('machine-test-provider', fn (): Limit => Limit::perMinute(1)->by('netbank'));
    RateLimiter::clear(md5('machine-test-providernetbank'));
    $first = (new VerifyPaymentAttemptJob(41, 'netbank', PaymentVerificationTrigger::MachineFast))->withFakeQueueInteractions();
    $second = (new VerifyPaymentAttemptJob(42, 'netbank', PaymentVerificationTrigger::MachineFast))->withFakeQueueInteractions();
    $middleware = new InstrumentedMachineProviderRateLimit('machine-test-provider');
    $runs = 0;
    $next = function () use (&$runs): void {
        $runs++;
    };

    $middleware->handle($first, $next);
    $middleware->handle($second, $next);

    expect($runs)->toBe(1);
    $second->assertReleased();
    Log::shouldHaveReceived('info')->with('Machine payment verification deferred by provider rate limit.', ['payment_attempt_id' => 42, 'trigger' => 'machine_fast'])->once();
    $this->artisan('xchange:payments:machine-verifier-health', ['--json' => true])
        ->expectsOutputToContain('"provider_deferrals_in_window":1')
        ->expectsOutputToContain('"last_provider_deferral_reason":"provider_limit"')
        ->assertSuccessful();
});

it('shares the same unique payment lock across fast and ordinary queues', function (): void {
    $fast = new VerifyPaymentAttemptJob(42, 'netbank', PaymentVerificationTrigger::MachineFast);
    $ordinary = new VerifyPaymentAttemptJob(42, 'netbank', PaymentVerificationTrigger::Schedule);

    expect($fast->uniqueId())->toBe($ordinary->uniqueId())
        ->and($fast->queue)->toBe('x-change-machine-payments')
        ->and($ordinary->queue)->toBe('x-change-funding');
});

it('queues verified Payment Attempts for provider-free settlement retry', function (): void {
    $attempt = scheduledPaymentAttempt(status: PaymentAttemptStatus::Verified);

    $this->artisan('xchange:payments:verify-open')->assertSuccessful();

    Queue::assertPushed(
        VerifyPaymentAttemptJob::class,
        fn (VerifyPaymentAttemptJob $job): bool => $job->paymentAttemptId === $attempt->getKey(),
    );
});

it('prioritizes the least recently checked payment attempts', function (): void {
    $recent = scheduledPaymentAttempt(expiresAt: now()->addMinute());
    $older = scheduledPaymentAttempt(expiresAt: now()->addMinutes(10));
    $unverified = scheduledPaymentAttempt(expiresAt: now()->addMinutes(15));
    PaymentAttempt::query()->whereKey($recent->getKey())->update(['last_checked_at' => now()->subMinute()]);
    PaymentAttempt::query()->whereKey($older->getKey())->update(['last_checked_at' => now()->subMinutes(5)]);
    config()->set('x-change.payment.attempts.scheduled_batch_size', 2);

    $this->artisan('xchange:payments:verify-open')->assertSuccessful();

    Queue::assertPushed(VerifyPaymentAttemptJob::class, 2);
    Queue::assertPushed(VerifyPaymentAttemptJob::class, fn (VerifyPaymentAttemptJob $job): bool => $job->paymentAttemptId === $older->getKey());
    Queue::assertPushed(VerifyPaymentAttemptJob::class, fn (VerifyPaymentAttemptJob $job): bool => $job->paymentAttemptId === $unverified->getKey());
    Queue::assertNotPushed(VerifyPaymentAttemptJob::class, fn (VerifyPaymentAttemptJob $job): bool => $job->paymentAttemptId === $recent->getKey());
});

it('schedules bounded late reconciliation without repeatedly checking recent attempts', function (): void {
    $eligible = scheduledPaymentAttempt(status: PaymentAttemptStatus::Expired, expiresAt: now()->subDay());
    $recent = scheduledPaymentAttempt(status: PaymentAttemptStatus::Expired, expiresAt: now()->subDay());
    $old = scheduledPaymentAttempt(status: PaymentAttemptStatus::Expired, expiresAt: now()->subDays(8));
    PaymentAttempt::query()->whereKey($eligible->getKey())->update(['instructions_created_at' => now()->subDays(2)]);
    PaymentAttempt::query()->whereKey($recent->getKey())->update(['instructions_created_at' => now()->subDays(2), 'last_checked_at' => now()->subMinute()]);
    PaymentAttempt::query()->whereKey($old->getKey())->update(['instructions_created_at' => now()->subDays(9)]);

    $this->artisan('xchange:payments:verify-open')->assertSuccessful();

    Queue::assertPushed(VerifyPaymentAttemptJob::class, 1);
    Queue::assertPushed(VerifyPaymentAttemptJob::class, fn (VerifyPaymentAttemptJob $job): bool => $job->paymentAttemptId === $eligible->getKey());
});

it('registers the package-owned non-overlapping payment verification schedule', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => $event->description === 'xchange:payments:verify-open:netbank');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->expiresAt)->toBe(5)
        ->and($event->command)->toContain(
            'xchange:payments:verify-open --provider=netbank --limit=100',
        );
});

it('schedules fast machine checks before the ordinary funding maintenance tasks', function (): void {
    config()->set('x-change.machine_sales.fast_verification.enabled', true);
    $schedule = app(Schedule::class);
    $before = count($schedule->events());
    (new XChangeServiceProvider($this->app))->boot();
    $events = collect(array_slice($schedule->events(), $before));
    $fast = $events->first(fn ($event): bool => $event->description === 'xchange:payments:verify-active-machines:netbank');
    $fastIndex = $events->search(fn ($event): bool => $event === $fast);
    $expiryIndex = $events->search(fn ($event): bool => $event->description === 'xchange:funding:expire-issuance-orders');

    expect($fast)->not->toBeNull()
        ->and($fastIndex)->not->toBeFalse()
        ->and($expiryIndex)->not->toBeFalse()
        ->and($fastIndex)->toBeLessThan($expiryIndex)
        ->and($fast->repeatSeconds)->toBe(10)
        ->and($fast->runInBackground)->toBeTrue()
        ->and($fast->onOneServer)->toBeTrue()
        ->and($fast->withoutOverlapping)->toBeTrue();
});

it('queues only QR attempts inside the bounded monitoring window including settled attempts', function (): void {
    $live = scheduledPaymentAttempt(status: PaymentAttemptStatus::Settled);
    $expired = scheduledPaymentAttempt(expiresAt: now()->subDays(8));
    scheduledPaymentAttempt();
    PaymentAttempt::query()->whereKey($live->getKey())->update(['instructions_created_at' => now()]);
    PaymentAttempt::query()->whereKey($expired->getKey())->update(['instructions_created_at' => now()->subDays(9)]);

    $this->artisan('xchange:payments:monitor-open', ['--limit' => 50])->assertSuccessful();

    Queue::assertPushed(MonitorPaymentAttemptJob::class, 1);
    Queue::assertPushed(
        MonitorPaymentAttemptJob::class,
        fn (MonitorPaymentAttemptJob $job): bool => $job->paymentAttemptId === $live->getKey(),
    );
});

it('defers duplicate monitoring of active machine attempts only while the verifier is healthy', function (): void {
    config()->set('queue.default', 'database');
    config()->set('x-change.machine_sales.fast_verification.dedicated_enabled', true);
    Cache::put(MachinePaymentWorkerReadiness::heartbeatKey(), now()->toIso8601String(), 120);
    Cache::put('x-change:machine-payment-verifier:heartbeat', now()->toIso8601String(), 120);
    $active = scheduledPaymentAttempt();
    $other = scheduledPaymentAttempt(status: PaymentAttemptStatus::Settled);
    PaymentAttempt::query()->whereKey([$active->id, $other->id])->update(['instructions_created_at' => now()]);
    $issuer = actingAsTestUser();
    $client = PartnerApiClient::query()->create([
        'reference' => (string) Str::ulid(), 'oauth_client_id' => (string) Str::uuid(), 'name' => 'Fixture',
        'issuer_type' => $issuer->getMorphClass(), 'issuer_id' => (string) $issuer->getKey(),
    ]);
    MachineSale::query()->create([
        'partner_api_client_id' => $client->id, 'environment' => 'sandbox', 'device_no' => 'TEST', 'order_no' => 'TEST',
        'merchant_no' => 'TEST', 'product_id' => 'TEST', 'product_name' => 'Test', 'amount_minor' => 10000,
        'currency' => 'PHP', 'purpose' => 'Test', 'request_fingerprint' => str_repeat('a', 64),
        'callback_profile' => 'jetinno', 'voucher_id' => $active->voucher_id, 'payment_attempt_id' => $active->id,
        'status' => 'awaiting_payment',
    ]);
    $this->artisan('xchange:payments:monitor-open')->assertSuccessful();
    Queue::assertNotPushed(MonitorPaymentAttemptJob::class, fn ($job) => $job->paymentAttemptId === $active->id);
    Queue::assertPushed(MonitorPaymentAttemptJob::class, fn ($job) => $job->paymentAttemptId === $other->id);
    Queue::fake();
    Cache::forget('x-change:machine-payment-verifier:heartbeat');
    $this->artisan('xchange:payments:monitor-open')->assertSuccessful();
    Queue::assertPushed(MonitorPaymentAttemptJob::class, fn ($job) => $job->paymentAttemptId === $active->id);
});

it('registers monitoring by default and respects the host setting', function (): void {
    $schedule = app(Schedule::class);
    $count = fn (): int => collect($schedule->events())
        ->filter(fn ($event): bool => $event->description === 'xchange:payments:monitor-open:netbank')->count();
    expect($count())->toBe(1);
    config()->set('x-change.payment.monitoring.scheduled_enabled', false);
    (new XChangeServiceProvider($this->app))->boot();
    expect($count())->toBe(1);
    config()->set('x-change.payment.monitoring.scheduled_enabled', true);
    $provider = new XChangeServiceProvider($this->app);
    $provider->boot();
    $enabled = collect($schedule->events())
        ->first(fn ($event): bool => $event->description === 'xchange:payments:monitor-open:netbank');

    expect($enabled)->not->toBeNull()
        ->and($count())->toBe(2)
        ->and($enabled->withoutOverlapping)->toBeTrue()
        ->and($enabled->onOneServer)->toBeTrue();
});

it('gives unpolled QR attempts priority within a bounded monitoring batch', function (): void {
    $polled = scheduledPaymentAttempt();
    $unpolled = scheduledPaymentAttempt();
    PaymentAttempt::query()->whereKey($polled->getKey())->update([
        'instructions_created_at' => now(),
        'last_monitored_at' => now()->subMinute(),
    ]);
    PaymentAttempt::query()->whereKey($unpolled->getKey())->update(['instructions_created_at' => now()]);

    $this->artisan('xchange:payments:monitor-open', ['--limit' => 1])->assertSuccessful();

    Queue::assertPushed(MonitorPaymentAttemptJob::class, 1);
    Queue::assertPushed(
        MonitorPaymentAttemptJob::class,
        fn (MonitorPaymentAttemptJob $job): bool => $job->paymentAttemptId === $unpolled->getKey(),
    );
});

function scheduledPaymentAttempt(
    PaymentAttemptStatus $status = PaymentAttemptStatus::AwaitingPayment,
    ?DateTimeInterface $expiresAt = null,
): PaymentAttempt {
    $user = actingAsTestUser();
    $voucher = issueVoucher(validVoucherInstructions(
        amount: 0.00,
        settlementRail: 'INSTAPAY',
        overrides: [
            'target_amount' => 100.00,
            'metadata' => [
                'flow_type' => 'collectible',
                'issuer_id' => (string) $user->id,
                'collection_wallet_id' => $user->wallet->id,
            ],
        ],
    ));

    return PaymentAttempt::query()->create([
        'voucher_id' => $voucher->getKey(),
        'provider_code' => 'netbank',
        'expected_amount_minor' => 10_000,
        'currency' => 'PHP',
        'status' => $status,
        'version' => 1,
        'session_key_hash' => hash('sha256', (string) Str::uuid()),
        'idempotency_key_hash' => hash('sha256', (string) Str::uuid()),
        'idempotency_fingerprint' => hash('sha256', (string) Str::uuid()),
        'expires_at' => $expiresAt ?? now()->addMinutes(15),
    ]);
}
it('shares a provider rate limit between funding and payment verification jobs', function (): void {
    config()->set('x-change.funding.verification_provider_rate_limit_per_minute', 1);
    config()->set('x-change.payment.attempts.verification_provider_rate_limit_per_minute', 2);
    $key = md5('x-change-provider-verificationnetbank');
    RateLimiter::clear($key);

    $funding = (new VerifyFundingIntentJob(
        1, 'netbank', FundingVerificationTrigger::Schedule, 'test',
    ))->withFakeQueueInteractions();
    $payment = (new VerifyPaymentAttemptJob(
        1, 'NETBANK', PaymentVerificationTrigger::Schedule,
    ))->withFakeQueueInteractions();
    $fundingRan = false;
    $paymentRan = false;
    $additional = (new VerifyAdditionalQrPaymentJob(1, 'netbank'))->withFakeQueueInteractions();
    $payout = (new ReconcileValueFlowPayoutJob(1, 'netbank'))->withFakeQueueInteractions();
    $additionalRan = false;
    $payoutRan = false;
    $funding->middleware()[1]->handle($funding, function () use (&$fundingRan): void {
        $fundingRan = true;
    });
    $payment->middleware()[1]->handle($payment, function () use (&$paymentRan): void {
        $paymentRan = true;
    });
    $additional->middleware()[1]->handle($additional, function () use (&$additionalRan): void {
        $additionalRan = true;
    });
    $payout->middleware()[1]->handle($payout, function () use (&$payoutRan): void {
        $payoutRan = true;
    });

    expect($fundingRan)->toBeTrue()->and($paymentRan)->toBeFalse()->and($additionalRan)->toBeFalse()->and($payoutRan)->toBeFalse();
    $payment->assertReleased();
    $additional->assertReleased();
    $payout->assertReleased();
    RateLimiter::clear($key);
});

it('keeps rate-limited provider checks retryable without hiding repeated exceptions', function (): void {
    $queue = new class extends SyncQueue
    {
        public function payload(object $job): array
        {
            return $this->createPayloadArray($job, 'test');
        }
    };
    $jobs = [
        new VerifyFundingIntentJob(1, 'netbank', FundingVerificationTrigger::Schedule, 'test'),
        new SyncStandingFundingAddressJob(1, 'netbank', 'schedule'),
        new VerifyFundingWebhookReceiptJob(1),
        new VerifyPaymentAttemptJob(1, 'netbank', PaymentVerificationTrigger::Schedule),
        new MonitorPaymentAttemptJob(1, 'netbank'),
        new VerifyAdditionalQrPaymentJob(1, 'netbank'),
        new ReconcileValueFlowPayoutJob(1, 'netbank'),
    ];

    foreach ($jobs as $job) {
        $payload = $queue->payload($job);
        expect($payload['retryUntil'])->toBeGreaterThan(now()->addHours(23)->timestamp)
            ->and($payload['maxExceptions'])->toBe(5);
    }
});

it('restricts both payment monitors to attempts created after the commissioning cutoff', function (): void {
    $old = scheduledPaymentAttempt();
    $fresh = scheduledPaymentAttempt();
    PaymentAttempt::query()->whereKey($old->getKey())->update(['created_at' => now()->subDay(), 'instructions_created_at' => now()->subDay()]);
    PaymentAttempt::query()->whereKey($fresh->getKey())->update(['instructions_created_at' => now()]);
    $options = ['--created-since' => now()->subHour()->utc()->format('Y-m-d\TH:i:s\Z')];

    $this->artisan('xchange:payments:verify-open', $options)->assertSuccessful();
    $this->artisan('xchange:payments:monitor-open', $options)->assertSuccessful();

    Queue::assertPushed(VerifyPaymentAttemptJob::class, 1);
    Queue::assertPushed(VerifyPaymentAttemptJob::class, fn (VerifyPaymentAttemptJob $job): bool => $job->paymentAttemptId === $fresh->getKey());
    Queue::assertPushed(MonitorPaymentAttemptJob::class, 1);
    Queue::assertPushed(MonitorPaymentAttemptJob::class, fn (MonitorPaymentAttemptJob $job): bool => $job->paymentAttemptId === $fresh->getKey());
});

it('rejects an invalid commissioning cutoff without dispatching payment jobs', function (): void {
    scheduledPaymentAttempt();
    $this->artisan('xchange:payments:verify-open', ['--created-since' => 'invalid'])->assertExitCode(2);
    $this->artisan('xchange:payments:monitor-open', ['--created-since' => 'invalid'])->assertExitCode(2);
    Queue::assertNotPushed(VerifyPaymentAttemptJob::class);
    Queue::assertNotPushed(MonitorPaymentAttemptJob::class);
});
