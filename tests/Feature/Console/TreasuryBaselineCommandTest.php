<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryAllocationOperationContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryAllocationActivationData;
use LBHurtado\Wallet\Treasury\Data\TreasuryAllocationMovementData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionPayoutRecoveryData;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\XChange\Models\DisbursementReconciliation;
use LBHurtado\XChange\Models\StoredValueHolderBinding;
use LBHurtado\XChange\Models\VoucherBankSource;
use LBHurtado\XChange\Services\CheckProviderSourceAccountReadiness;
use LBHurtado\XChange\Services\Treasury\TreasuryBaseline;
use LBHurtado\XChange\Services\Treasury\TreasuryBaselineBank;
use LBHurtado\XChange\Services\Treasury\TreasuryBaselineManifest;
use LBHurtado\XChange\Services\Treasury\TreasuryPayCodeAccountingService;
use LBHurtado\XChange\Services\Treasury\TreasuryProviderConnectionCatalog;
use Symfony\Component\Yaml\Yaml;

it('carries each owner and each Pay Code forward without posting money or clearing the opening gap', function () {
    enableNetbankTreasuryForTests();
    config()->set('payment-gateway.netbank.funding.corporate_account_number', '113-001-00001-9');
    $owner = actingAsTestUser();
    $code = issueVoucher();
    fundTestUserClientFunds($owner, 8000);
    $accounting = app(TreasuryPayCodeAccountingService::class);
    $accounting->reserve($owner, $code, 'netbank-primary', 2000, 'PHP');

    $positions = TreasuryPosition::query()->whereMorphedTo('principal', $owner)->get()->keyBy('purpose');
    app(TreasuryPositionOperationContract::class)->holdPayoutRecovery(new TreasuryPositionPayoutRecoveryData(
        operationReference: 'fixture-payout-hold',
        sourcePositionReference: $positions['pay_code_reserve']->position_reference,
        destinationPositionReference: $positions['beneficiary_payout_payable']->position_reference,
        amountMinor: 500,
        currency: 'PHP',
        idempotencyKey: 'fixture-payout-hold-key',
        externalReference: 'netbank:fixture-hold',
        metadata: ['pay_code_id' => $code->getKey()],
    ));

    $secondOwner = actingAsTestUser();
    fundTestUserClientFunds($secondOwner, 3000);
    $second = issueVoucher();
    $accounting->reserve($secondOwner, $second, 'netbank-primary', 1000, 'PHP');

    VoucherBankSource::query()->create([
        'voucher_id' => $code->getKey(),
        'source_ciphertext' => [
            'provider' => 'netbank',
            'account_number' => '113-001-00001-9',
            'customer_id' => 'fixture-customer',
            'treasury_connection_reference' => 'netbank-primary',
            'treasury_resource_reference' => 'resource:netbank:corporate-vca',
        ],
    ]);
    DisbursementReconciliation::query()->create([
        'voucher_id' => $code->getKey(),
        'voucher_code' => $code->code,
        'provider' => 'netbank',
        'provider_transaction_id' => 'fixture-provider-payout',
        'status' => 'unknown',
        'amount' => '5.00',
        'currency' => 'PHP',
    ]);
    registerBaselineInventory(11000);
    $mutations = [];
    DB::listen(function ($query) use (&$mutations): void {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
            $mutations[] = $query->sql;
        }
    });

    $this->mock(CheckProviderSourceAccountReadiness::class)->shouldReceive('handle')->once()->with(null, 'netbank', '113-001-00001-9')
        ->andReturn([
            'ready' => true, 'checked' => true, 'freshness_source' => 'authenticated_response_fetch_time', 'balance_minor' => 10000,
            'available_balance_minor' => 9000,
            'currency' => 'PHP',
            'fetched_at' => '2026-12-26T01:01:12+00:00',
            'as_of' => null,
        ]);

    $path = sys_get_temp_dir().'/treasury-baseline-'.Str::uuid().'.json';
    try {
        $this->artisan('x-change:treasury:baseline:capture', ['path' => $path, '--manifest' => baselineManifestPath()])->assertSuccessful();
        $artifact = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $snapshot = $artifact['snapshot'];
        $funds = collect($snapshot['positions'])->where('purpose', 'client_funds')->where('balance_minor', '>', 0);
        $codes = collect($snapshot['pay_codes'])->keyBy('code');

        expect(fileperms($path) & 0777)->toBe(0600)
            ->and($funds->pluck('balance_minor')->sort()->values()->all())->toBe([2000, 6000])
            ->and($funds->pluck('owner_reference')->unique())->toHaveCount(2)
            ->and($codes)->toHaveCount(2)
            ->and(array_column($codes[$code->code]['positions'], 'balance_minor'))->toBe([1500, 500])
            ->and(array_column($codes[$second->code]['positions'], 'balance_minor'))->toBe([1000])
            ->and($codes[$code->code]['frozen_payout_source']['account_suffix'])->toBe('0019')
            ->and($snapshot['payout_attempts_requiring_review'][0]['provider_transaction_id'])->toBe('fixture-provider-payout')
            ->and($snapshot['payout_attempts_requiring_review'][0]['affects_bank_available'])->toBe('unverified')
            ->and(file_get_contents($path))->not->toContain('fixture-customer')
            ->and($snapshot['manifest']['historical_checkpoint']['recovery_exceptions'][0]['opening_cash_minor'])->toBe(0)
            ->and($snapshot['manifest']['historical_checkpoint']['recovery_exceptions'][0]['recovery_paused'])->toBeTrue();
        $this->artisan('x-change:treasury:baseline:verify', ['path' => $path])
            ->expectsOutputToContain('"snapshot_integrity":true')
            ->expectsOutputToContain('"protected_obligations_shortfall_minor":2000')
            ->expectsOutputToContain('"historical_shortfall_open_minor":642773')
            ->assertSuccessful();

        $this->artisan('x-change:treasury:baseline:verify', ['path' => $path, '--manifest' => baselineManifestPath()])
            ->assertSuccessful();
        $other = $artifact['snapshot']['manifest'];
        $other['scope']['account'] = '113-001-00006-8';
        $otherPath = $path.'.yaml';
        file_put_contents($otherPath, Yaml::dump($other, 8));
        $this->artisan('x-change:treasury:baseline:verify', ['path' => $path, '--manifest' => $otherPath])
            ->expectsOutputToContain('does not match the supplied baseline manifest')->assertFailed();

        $artifact['snapshot']['positions'][0]['balance_minor']++;
        file_put_contents($path, json_encode($artifact, JSON_THROW_ON_ERROR));
        $this->artisan('x-change:treasury:baseline:verify', ['path' => $path])
            ->expectsOutputToContain('checksum does not match')->assertFailed();

        $artifact['sha256'] = hash('sha256', json_encode($artifact['snapshot'], JSON_THROW_ON_ERROR));
        file_put_contents($path, json_encode($artifact, JSON_THROW_ON_ERROR));
        $this->artisan('x-change:treasury:baseline:verify', ['path' => $path])
            ->expectsOutputToContain('"snapshot_integrity":false')->assertFailed();
        expect($mutations)->toBe([]);
    } finally {
        foreach ([$path, $path.'.yaml'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
});

it('refuses to write a snapshot if Treasury changes during the bank observation', function () {
    enableNetbankTreasuryForTests();
    config()->set('payment-gateway.netbank.funding.corporate_account_number', '113-001-00001-9');
    fundTestUserClientFunds(actingAsTestUser(), 1000);
    registerBaselineInventory(1000);
    $this->mock(CheckProviderSourceAccountReadiness::class)->shouldReceive('handle')->once()->andReturnUsing(function (): array {
        DB::table('treasury_inventories')->increment('version');

        return [];
    });

    $path = sys_get_temp_dir().'/treasury-baseline-'.Str::uuid().'.json';
    $this->artisan('x-change:treasury:baseline:capture', ['path' => $path, '--manifest' => baselineManifestPath()])
        ->expectsOutputToContain('Treasury changed')->assertFailed();
    expect(file_exists($path))->toBeFalse();
});

function registerBaselineInventory(int $minor): void
{
    DB::table('treasury_inventories')->insert([
        'settlement_resource_id' => DB::table('treasury_settlement_resources')
            ->where('resource_reference', 'resource:netbank:corporate-vca')->value('id'),
        'inventory_reference' => 'inventory:netbank:vca-cash',
        'registration_idempotency_key' => 'test-baseline-inventory-key',
        'registration_hash' => str_repeat('a', 64),
        'currency' => 'PHP',
        'balance_minor' => $minor,
    ]);
}

it('rejects a different account, a cleared gap, or an unpaused recovery before requesting a balance', function (
    string $field,
    mixed $value,
    string $message,
) {
    enableNetbankTreasuryForTests();
    config()->set('payment-gateway.netbank.funding.corporate_account_number', '113-001-00001-9');
    $this->mock(CheckProviderSourceAccountReadiness::class)->shouldNotReceive('handle');
    $manifest = Yaml::parseFile(baselineManifestPath());
    data_set($manifest, $field, $value);
    $path = sys_get_temp_dir().'/treasury-baseline-'.Str::uuid().'.json';
    $manifestPath = $path.'.yaml';
    file_put_contents($manifestPath, Yaml::dump($manifest, 8));

    try {
        $this->artisan('x-change:treasury:baseline:capture', ['path' => $path, '--manifest' => $manifestPath])
            ->expectsOutputToContain($message)->assertFailed();
        expect(file_exists($path))->toBeFalse();
    } finally {
        unlink($manifestPath);
    }
})->with([
    ['scope.account', '113-001-00006-8', 'does not match the configured NetBank account'],
    ['scope.resource', 'resource:wrong', 'does not match the configured NetBank Treasury connection'],
    ['historical_checkpoint.open_shortfall_minor', 0, 'historical shortfall does not match'],
    ['historical_checkpoint.recovery_exceptions.0.recovery_paused', false, 'must remain paused'],
    ['historical_checkpoint.recovery_exceptions.0.opening_cash_minor', 950, 'Invalid baseline manifest fields'],
]);

function baselineManifestPath(): string
{
    return dirname(__DIR__, 3).'/commissioning/baselines/netbank-0019.yaml';
}

it('captures a different configured NetBank account and uses its own checkpoint', function () {
    enableNetbankTreasuryForTests();
    config()->set('payment-gateway.netbank.funding.corporate_account_number', '113-001-00006-8');
    fundTestUserClientFunds(actingAsTestUser(), 1000);
    registerBaselineInventory(1000);
    $this->mock(CheckProviderSourceAccountReadiness::class)->shouldReceive('handle')->once()->with(null, 'netbank', '113-001-00006-8')
        ->andReturn([
            'ready' => true, 'checked' => true, 'freshness_source' => 'authenticated_response_fetch_time', 'balance_minor' => 1000,
            'available_balance_minor' => 1000,
            'currency' => 'PHP',
            'fetched_at' => '2026-12-27T01:01:12+00:00',
            'raw' => ['available_balance' => ['num' => '1000']],
        ]);
    $manifest = Yaml::parseFile(baselineManifestPath());
    $manifest['scope']['account'] = '113-001-00006-8';
    $manifest['historical_checkpoint'] = [
        'cutoff' => '2026-12-27T09:01:12+08:00',
        'bank_available_minor' => 1000,
        'treasury_minor' => 1000,
        'open_shortfall_minor' => 0,
        'recovery_exceptions' => [],
    ];
    $manifest['authority_note'] = 'Fixture account';
    $path = sys_get_temp_dir().'/treasury-baseline-'.Str::uuid().'.json';
    $manifestPath = $path.'.yaml';
    file_put_contents($manifestPath, Yaml::dump($manifest, 8));

    try {
        $this->artisan('x-change:treasury:baseline:capture', ['path' => $path, '--manifest' => $manifestPath])
            ->expectsOutputToContain('"bank_coverage":"covered"')->assertSuccessful();
        $snapshot = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)['snapshot'];
        expect($snapshot['account'])->toBe('113-001-00006-8')
            ->and($snapshot['manifest']['historical_checkpoint'])->toBe($manifest['historical_checkpoint']);
        $this->artisan('x-change:treasury:baseline:verify', ['path' => $path, '--manifest' => $manifestPath])
            ->expectsOutputToContain('"historical_shortfall_open_minor":0')->assertSuccessful();
    } finally {
        foreach ([$path, $manifestPath] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
});

it('attributes a stored value spend without voucher metadata to its backing Pay Code', function (): void {
    enableNetbankTreasuryForTests();
    config()->set('payment-gateway.netbank.funding.corporate_account_number', '113-001-00001-9');
    $owner = actingAsTestUser();
    $voucher = issueVoucher();
    fundTestUserClientFunds($owner, 20000);
    registerBaselineInventory(20000);
    $reservation = app(TreasuryPayCodeAccountingService::class)->reserve($owner, $voucher, 'netbank-primary', 20000, 'PHP');
    $client = TreasuryPosition::query()->whereMorphedTo('principal', $owner)->where('purpose', 'client_funds')->sole();
    $allocations = app(TreasuryAllocationOperationContract::class);
    $allocations->activate(new TreasuryAllocationActivationData(
        'fixture-stored-activation', 'fixture-stored-allocation', $reservation->operationReference,
        20000, 20000, 'PHP', false, 'fixture-stored-activation', 'fixture-stored-voucher',
    ));
    StoredValueHolderBinding::query()->create([
        'voucher_id' => $voucher->id, 'allocation_reference' => 'fixture-stored-allocation',
        'reservation_operation_reference' => $reservation->operationReference,
        'activation_operation_reference' => 'fixture-stored-activation',
        'holder_type' => $owner->getMorphClass(), 'holder_id' => $owner->id,
        'holder_principal_reference' => $client->principal_reference, 'holder_authority_reference' => 'fixture-holder',
        'currency' => 'PHP', 'activated_at' => now(),
    ]);
    $draw = $allocations->draw(new TreasuryAllocationMovementData(
        'fixture-stored-draw', 'fixture-stored-allocation', $client->position_reference,
        3500, 'PHP', 'fixture-stored-draw', 'stored-value-execution:fixture',
    ));
    expect($draw->balanceAfterMinor)->toBe(16500);
    $this->mock(CheckProviderSourceAccountReadiness::class)->shouldReceive('handle')->once()->andReturn([
        'ready' => true, 'checked' => true, 'freshness_source' => 'authenticated_response_fetch_time',
        'balance_minor' => 20000, 'available_balance_minor' => 20000, 'currency' => 'PHP',
        'fetched_at' => now()->toIso8601String(),
    ]);
    $snapshot = app(TreasuryBaseline::class)->capture(
        TreasuryBaselineManifest::fromFile(baselineManifestPath()),
        app(TreasuryProviderConnectionCatalog::class),
        app(TreasuryBaselineBank::class),
    );

    expect(array_column($snapshot['pay_codes'][0]['positions'], 'balance_minor'))->toBe([16500])
        ->and(array_filter($snapshot['unattributed_obligation_minor']))->toBe([]);

    $allocation = \LBHurtado\Wallet\Treasury\Models\TreasuryAllocation::query()->sole();
    $entry = [
        'id' => $allocation->id,
        'code' => $voucher->code,
        'amount_minor' => 16500,
        'principal' => $client->principal_reference,
        'evidence' => 'fixture-holder-disposition',
    ];
    $close = fn (array $row) => app(\LBHurtado\XChange\Services\Treasury\CloseStoredValueForCutover::class)->run(
        $row, 'netbank-primary', str_repeat('d', 64),
    );
    expect(fn () => DB::transaction(fn () => $close([...$entry, 'amount_minor' => 20000])))
        ->toThrow(DomainException::class, 'approved cutover record');
    expect(fn () => DB::transaction(function () use ($close, $entry): void {
        $close($entry);
        throw new RuntimeException('fixture opening rollback');
    }))->toThrow(RuntimeException::class, 'fixture opening rollback');
    expect($allocation->refresh()->balance_minor)->toBe(16500)
        ->and(StoredValueHolderBinding::query()->sole()->status)->toBe('active')
        ->and($voucher->refresh()->closed_at)->toBeNull();

    DB::transaction(fn () => $close($entry));
    expect($allocation->refresh()->balance_minor)->toBe(0)
        ->and($allocation->status)->toBe('released')
        ->and(StoredValueHolderBinding::query()->sole()->status)->toBe('released')
        ->and($voucher->refresh()->closed_at)->not->toBeNull();
});
