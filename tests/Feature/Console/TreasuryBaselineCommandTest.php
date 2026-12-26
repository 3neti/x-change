<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LBHurtado\PaymentGateway\Funding\NetbankFundingApiClient;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionPayoutRecoveryData;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\XChange\Models\DisbursementReconciliation;
use LBHurtado\XChange\Models\VoucherBankSource;
use LBHurtado\XChange\Services\Treasury\TreasuryPayCodeAccountingService;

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

    $this->mock(NetbankFundingApiClient::class)->shouldReceive('balance')->once()->with('113-001-00001-9')
        ->andReturn([
            'balance' => 10000,
            'available_balance' => 9000,
            'currency' => 'PHP',
            'fetched_at' => '2026-12-26T01:01:12+00:00',
            'as_of' => null,
        ]);

    $path = sys_get_temp_dir().'/treasury-baseline-'.Str::uuid().'.json';
    try {
        $this->artisan('x-change:treasury:baseline:capture', ['path' => $path])->assertSuccessful();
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
            ->and($snapshot['historical_checkpoint']['gqcc']['opening_cash_minor'])->toBe(0)
            ->and($snapshot['historical_checkpoint']['gqcc']['recovery_paused'])->toBeTrue();
        $this->artisan('x-change:treasury:baseline:verify', ['path' => $path])
            ->expectsOutputToContain('"snapshot_integrity":true')
            ->expectsOutputToContain('"protected_obligations_shortfall_minor":2000')
            ->expectsOutputToContain('"historical_shortfall_open_minor":642773')
            ->assertSuccessful();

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
        if (is_file($path)) {
            unlink($path);
        }
    }
});

it('refuses to write a snapshot if Treasury changes during the bank observation', function () {
    enableNetbankTreasuryForTests();
    config()->set('payment-gateway.netbank.funding.corporate_account_number', '113-001-00001-9');
    fundTestUserClientFunds(actingAsTestUser(), 1000);
    registerBaselineInventory(1000);
    $this->mock(NetbankFundingApiClient::class)->shouldReceive('balance')->once()->andReturnUsing(function (): array {
        DB::table('treasury_inventories')->increment('version');

        return [];
    });

    $path = sys_get_temp_dir().'/treasury-baseline-'.Str::uuid().'.json';
    $this->artisan('x-change:treasury:baseline:capture', ['path' => $path])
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
