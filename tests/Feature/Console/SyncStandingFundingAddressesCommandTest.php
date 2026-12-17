<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Bus;
use LBHurtado\EmiCore\Enums\FundingAddressPurpose;
use LBHurtado\XChange\Enums\FundingAddressStatus;
use LBHurtado\XChange\Enums\FundingRecognitionMode;
use LBHurtado\XChange\Enums\StandingFundingRuntimeMode;
use LBHurtado\XChange\Jobs\Funding\SyncStandingFundingAddressJob;
use LBHurtado\XChange\Models\StandingFundingAddress;
use LBHurtado\XChange\Models\StandingFundingRuntimeControl;
use LBHurtado\XChange\Models\StandingFundingSyncRun;
use LBHurtado\XChange\Services\Funding\StandingFundingAddressRecovery;
use LBHurtado\XChange\Services\Funding\StandingFundingSyncRuntime;

it('queues only active provider addresses within the configured batch', function () {
    Bus::fake();
    config([
        'x-change.funding.standing_addresses.enabled' => true,
        'x-change.funding.standing_addresses.scheduled_batch_size' => 1,
        'x-change.funding.providers.netbank.enabled' => true,
    ]);
    $active = standingAddressForCommand();
    enableStandingFundingRuntimeForCommand(10);
    standingAddressForCommand([
        'provider_code' => 'netbank',
        'status' => FundingAddressStatus::Suspended,
        'funding_address_hash' => hash('sha256', 'suspended-address'),
        'binding_key' => hash('sha256', 'suspended-binding'),
    ]);
    standingAddressForCommand([
        'provider_code' => 'paynamics_constellation',
        'funding_address_hash' => hash('sha256', 'other-provider-address'),
        'binding_key' => hash('sha256', 'other-provider-binding'),
    ]);

    $this->artisan('xchange:funding:sync-standing', [
        '--provider' => 'netbank',
        '--limit' => 10,
    ])->assertSuccessful()
        ->expectsOutputToContain('Queued 1 Standing Funding Address synchronization check(s).');

    Bus::assertDispatchedTimes(SyncStandingFundingAddressJob::class, 1);
    Bus::assertDispatched(
        SyncStandingFundingAddressJob::class,
        fn (SyncStandingFundingAddressJob $job): bool => $job->standingFundingAddressId === $active->getKey()
            && $job->providerCode === 'netbank'
            && $job->trigger === 'schedule',
    );
});

it('queues only addresses whose scheduled polling cadence is due', function () {
    Bus::fake();
    $this->travelTo('2026-09-23 12:00:00');
    config([
        'x-change.funding.standing_addresses.enabled' => true,
        'x-change.funding.standing_addresses.scheduled_batch_size' => 10,
        'x-change.funding.standing_addresses.scheduled_minimum_interval_seconds' => 120,
        'x-change.funding.providers.netbank.enabled' => true,
    ]);

    $neverChecked = standingAddressForCommand([
        'binding_key' => hash('sha256', 'never-checked-binding'),
        'funding_address_hash' => hash('sha256', 'never-checked-address'),
        'last_checked_at' => null,
    ]);
    enableStandingFundingRuntimeForCommand(10);
    $stale = standingAddressForCommand([
        'binding_key' => hash('sha256', 'stale-binding'),
        'funding_address_hash' => hash('sha256', 'stale-address'),
        'last_checked_at' => now()->subSeconds(121),
    ]);
    $notDue = standingAddressForCommand([
        'binding_key' => hash('sha256', 'not-due-binding'),
        'funding_address_hash' => hash('sha256', 'not-due-address'),
        'last_checked_at' => now()->subSeconds(119),
    ]);

    $this->artisan('xchange:funding:sync-standing', [
        '--provider' => 'netbank',
    ])->assertSuccessful()
        ->expectsOutputToContain('Queued 2 Standing Funding Address synchronization check(s).');

    Bus::assertDispatchedTimes(SyncStandingFundingAddressJob::class, 2);
    Bus::assertDispatched(
        SyncStandingFundingAddressJob::class,
        fn (SyncStandingFundingAddressJob $job): bool => $job->standingFundingAddressId === $neverChecked->getKey(),
    );
    Bus::assertDispatched(
        SyncStandingFundingAddressJob::class,
        fn (SyncStandingFundingAddressJob $job): bool => $job->standingFundingAddressId === $stale->getKey(),
    );
    Bus::assertNotDispatched(
        SyncStandingFundingAddressJob::class,
        fn (SyncStandingFundingAddressJob $job): bool => $job->standingFundingAddressId === $notDue->getKey(),
    );
});

it('registers the package-owned standing address schedule', function () {
    config([
        'x-change.funding.standing_addresses.enabled' => true,
        'x-change.funding.standing_addresses.scheduled_sync_enabled' => true,
    ]);

    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => $event->description === 'xchange:funding:sync-standing:netbank');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->expiresAt)->toBe(5)
        ->and($event->command)->toContain(
            'xchange:funding:sync-standing --provider=netbank --limit=100',
        );
});

it('keeps an uncertain queue submission on the original lease', function () {
    Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('private transport detail'));
    config([
        'x-change.funding.standing_addresses.enabled' => true,
        'x-change.funding.providers.netbank.enabled' => true,
    ]);
    $address = standingAddressForCommand();
    enableStandingFundingRuntimeForCommand(1);

    $this->artisan('xchange:funding:sync-standing')->assertSuccessful();
    $this->artisan('xchange:funding:sync-standing')->assertSuccessful();

    $run = StandingFundingSyncRun::query()->sole();
    expect($run->status->value)->toBe('queued')
        ->and($run->getRawOriginal('queue_submission_uncertain_at'))->not->toBeNull()
        ->and($run->getRawOriginal('queue_acknowledged_at'))->toBeNull()
        ->and($run->getRawOriginal('worker_picked_up_at'))->toBeNull();

    $this->travel(181)->seconds();
    app(StandingFundingAddressRecovery::class)->apply((int) $address->getKey(), 'release-stale-lease', 1, 'test-operator', 'test expired queue lease');

    expect($run->refresh()->status->value)->toBe('stale')
        ->and(app(StandingFundingSyncRuntime::class)->start($run->reference, $run->lease_token, $run->generation))->toBeFalse();
    Bus::fake();
    $this->artisan('xchange:funding:sync-standing')->assertSuccessful();
    Bus::assertDispatchedTimes(SyncStandingFundingAddressJob::class, 1);
});

function standingAddressForCommand(array $overrides = []): StandingFundingAddress
{
    return StandingFundingAddress::query()->create(array_replace([
        'binding_key' => hash('sha256', 'command-binding'),
        'account_reference' => 'wallet:command-account',
        'provider_code' => 'netbank',
        'purpose' => FundingAddressPurpose::AccountFunding,
        'recognition_mode' => FundingRecognitionMode::ObserveOnly,
        'status' => FundingAddressStatus::Active,
        'version' => 1,
        'provider_reference' => 'standing:netbank:command',
        'funding_address_ciphertext' => '915001234567890123456',
        'funding_address_hash' => hash('sha256', '915001234567890123456'),
        'currency' => 'PHP',
        'activated_at' => now(),
    ], $overrides));
}

function enableStandingFundingRuntimeForCommand(int $batchLimit): StandingFundingRuntimeControl
{
    return StandingFundingRuntimeControl::query()->create([
        'provider_code' => 'netbank',
        'mode' => StandingFundingRuntimeMode::Scheduled,
        'generation' => 1,
        'batch_limit' => $batchLimit,
        'backlog_ceiling' => $batchLimit,
        'last_transition' => 'test_fixture',
        'transitioned_at' => now(),
    ]);
}
