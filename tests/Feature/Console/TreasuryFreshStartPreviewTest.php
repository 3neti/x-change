<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryInventoryPositionReadModelContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionReadModelContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryPositionData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionData;
use LBHurtado\Wallet\Treasury\Enums\TreasuryCustodyMode;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose;
use LBHurtado\XChange\Services\CheckProviderSourceAccountReadiness;
use LBHurtado\XChange\Services\Treasury\TreasuryBaselineBank;
use LBHurtado\XChange\Services\Treasury\TreasuryProviderConnectionCatalog;
use Symfony\Component\Yaml\Yaml;

it('validates both fresh-start targets without posting and leaves unavailable bank targets blank', function (bool $bankAvailable) {
    enableNetbankTreasuryForTests();
    $base = config('x-change.treasury.connections.netbank-primary');
    app()->instance(TreasuryProviderConnectionCatalog::class, new TreasuryProviderConnectionCatalog([
        'netbank-primary' => $base,
        'netbank-dedicated-000068' => array_replace($base, [
            'inventory_reference' => 'inventory:dedicated',
            'settlement_resource_reference' => 'resource:dedicated',
        ]),
    ]));
    config()->set('payment-gateway.netbank.funding.treasury_connection_accounts', [
        'netbank-primary' => ['account_number' => '113-001-00001-9'],
        'netbank-dedicated-000068' => ['account_number' => '113-001-00006-8'],
    ]);
    $manifest = [
        'mode' => 'fresh_start_preview',
        'currency' => 'PHP',
        'accounts' => [
            [
                'account' => '113-001-00001-9',
                'role' => 'shared',
                'connection' => 'netbank-primary',
                'retain' => [['principal' => 'principal:fixture:retained', 'amount' => '20.60']],
                'residual_holder' => 'principal:fixture:shared',
            ],
            [
                'account' => '113-001-00006-8',
                'role' => 'dedicated',
                'connection' => 'netbank-dedicated-000068',
                'retain' => [],
                'residual_holder' => 'principal:fixture:dedicated',
            ],
        ],
    ];
    $s = $manifest['accounts'][0];
    $d = $manifest['accounts'][1];
    $position = fn (string $key, string $resource, string $who, string $ref, TreasuryPositionPurpose $purpose, int $minor) => new TreasuryPositionData(
        $ref, $who, 'mandate', $resource, 'netbank', $key, 'PHP', 2, $purpose,
        TreasuryCustodyMode::ProviderProjection, 'test', '1', $minor, 'active',
    );
    $read = $this->mock(TreasuryPositionReadModelContract::class);
    $read->shouldReceive('forConnection')->twice()->with('netbank', $s['connection'], 'PHP')->andReturn([
        $position($s['connection'], $base['settlement_resource_reference'], $s['retain'][0]['principal'], 'arnel', TreasuryPositionPurpose::ClientFunds, 2060),
        $position($s['connection'], $base['settlement_resource_reference'], $s['residual_holder'], 'lester', TreasuryPositionPurpose::ClientFunds, 510287),
        $position($s['connection'], $base['settlement_resource_reference'], 'system', 'escrow', TreasuryPositionPurpose::PayCodeReserve, 67250),
        $position($s['connection'], $base['settlement_resource_reference'], 'system', 'other', TreasuryPositionPurpose::ProductRevenue, 735467),
    ]);
    $read->shouldReceive('forConnection')->twice()->with('netbank', $d['connection'], 'PHP')->andReturn([
        $position($d['connection'], 'resource:dedicated', $d['residual_holder'], 'francesca', TreasuryPositionPurpose::ClientFunds, 599),
        $position($d['connection'], 'resource:dedicated', 'system', 'product', TreasuryPositionPurpose::ProductRevenue, 28250),
    ]);
    $inventory = $this->mock(TreasuryInventoryPositionReadModelContract::class);
    $inventory->shouldReceive('find')->twice()->with($base['inventory_reference'])->andReturn(new TreasuryInventoryPositionData(
        $base['inventory_reference'], $base['settlement_resource_reference'], 'cash_at_bank', 'PHP', 'active', 1315064, 1, null, true,
    ));
    $inventory->shouldReceive('find')->twice()->with('inventory:dedicated')->andReturn(new TreasuryInventoryPositionData(
        'inventory:dedicated', 'resource:dedicated', 'cash_at_bank', 'PHP', 'active', 28849, 1, null, true,
    ));
    $balance = fn (int $minor) => [
        'ready' => true, 'checked' => true, 'freshness_source' => 'authenticated_response_fetch_time', 'available_balance_minor' => $minor,
        'currency' => 'PHP',
        'fetched_at' => now()->toIso8601String(),
        'raw' => ['available_balance' => ['num' => (string) $minor]],
    ];
    $bank = $this->mock(CheckProviderSourceAccountReadiness::class);
    $bank->shouldReceive('handle')->once()->with(null, 'netbank', $s['account'])->andReturn($balance(672291));
    $dedicated = $bank->shouldReceive('handle')->once()->with(null, 'netbank', $d['account']);
    if ($bankAvailable) {
        $dedicated->andReturn($balance(117750));
    } else {
        $dedicated->andThrow(new RuntimeException('Provider unavailable'));
    }

    $path = sys_get_temp_dir().'/fresh-start-test-'.Str::uuid().'.yaml';
    file_put_contents($path, Yaml::dump($manifest, 8));
    try {
        $status = Artisan::call('x-change:treasury:baseline:validate', ['path' => $path, '--fresh-start-preview' => true]);
        $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        [$shared, $dedicated] = $result['accounts'];
        $rows = array_column($shared['positions'], null, 'position');
        expect($status)->toBe($bankAvailable ? 0 : 1)
            ->and($rows['lester']['target_minor'])->toBe(670231)
            ->and($rows['arnel']['target_minor'])->toBe(2060)
            ->and($rows['escrow']['requires_disposition'])->toBeTrue()
            ->and($shared['current_gap_minor'])->toBe(642773)
            ->and($dedicated['target_total_minor'])->toBe($bankAvailable ? 117750 : null)
            ->and($dedicated['bank_status'])->toBe($bankAvailable ? 'observed' : 'provider_unavailable')
            ->and($result['apply'])->toBe('disabled');
    } finally {
        unlink($path);
    }
})->with([true, false]);

it('requires the preview flag before reading any account', function () {
    $this->mock(CheckProviderSourceAccountReadiness::class)->shouldNotReceive('handle');
    $this->artisan('x-change:treasury:baseline:validate', ['path' => 'unused.yaml'])
        ->expectsOutputToContain('Specify --fresh-start-preview')->assertFailed();
});

it('does not treat a booked balance fallback as verified bank cash', function (): void {
    $this->mock(CheckProviderSourceAccountReadiness::class)->shouldReceive('handle')->once()
        ->with(null, 'netbank', '113-001-00001-9')->andReturn([
            'ready' => true, 'checked' => true, 'available_balance_minor' => 672291,
            'freshness_source' => 'provider_balance_timestamp',
        ]);

    expect(fn () => app(TreasuryBaselineBank::class)->read('113-001-00001-9'))
        ->toThrow(DomainException::class, 'explicitly reported available balance');
});
