<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LBHurtado\XChange\Actions\Banking\AssignNetbankAccount;
use LBHurtado\XChange\Actions\Banking\CommissionAssignedPayableQr;
use LBHurtado\XChange\Actions\Banking\ConfigureAssignedBankAccount;
use LBHurtado\XChange\Actions\Banking\SelectDefaultBankingAccount;
use LBHurtado\XChange\Contracts\CockpitTreasuryAccessContract;
use LBHurtado\XChange\Services\Banking\AssignedBankTreasuryConnection;
use LBHurtado\XChange\Services\CheckProviderSourceAccountReadiness;
use LBHurtado\XChange\Services\Treasury\TreasuryProviderConnectionCatalog;
use LBHurtado\XJournal\Models\ExecutionJournalEntry;
use LBHurtado\XJournal\Services\ExecutionJournalRecorder;

function configuredAssignedAccountFixture(): array
{
    $owner = actingAsTestUser();
    $assignment = app(AssignNetbankAccount::class)->handle($owner, [
        'account_number' => '991100001234', 'account_name' => 'Example', 'customer_id' => '1234', 'vca_alias' => '54321',
    ]);
    $catalog = new TreasuryProviderConnectionCatalog(['personal' => [
        'provider' => 'netbank', 'mode' => 'required', 'currency' => 'PHP',
        'inventory_reference' => 'inventory:personal', 'settlement_resource_reference' => 'resource:personal',
        'settlement_resource_type' => 'cash_at_bank', 'custody_mode' => 'provider_projection',
    ]]);

    app()->instance(TreasuryProviderConnectionCatalog::class, $catalog);

    return [$owner, $assignment, new AssignedBankTreasuryConnection($catalog)];
}

it('binds an administered account after checking its selected bank balance', function () {
    [$owner, $assignment, $binding] = configuredAssignedAccountFixture();
    $readiness = Mockery::mock(CheckProviderSourceAccountReadiness::class);
    $readiness->shouldReceive('handle')->once()->with(0, 'netbank', '991100001234')
        ->andReturn(['ready' => true, 'checked' => true, 'currency' => 'PHP', 'available_balance_minor' => 0]);
    (new ConfigureAssignedBankAccount($binding, $readiness))->handle($assignment, 'personal', $owner);
    $link = $assignment->fresh()->providerAccountLink;
    expect($assignment->fresh()->treasury_connection_reference)->toBe('personal')
        ->and($link->isReady())->toBeTrue()
        ->and($link->capabilities)->toContain('disbursement')->not->toContain('funding')
        ->and($link->verification_status)->toBe('routing_configured');
    $preference = app(SelectDefaultBankingAccount::class)->handle($owner, $assignment->id);
    expect($preference->provider_account_link_id)->toBe($link->id);
});

it('does not bind or activate an account when the bank balance check fails', function () {
    [$owner, $assignment, $binding] = configuredAssignedAccountFixture();
    $readiness = Mockery::mock(CheckProviderSourceAccountReadiness::class);
    $readiness->shouldReceive('handle')->once()->andReturn(['ready' => false, 'checked' => true]);
    expect(fn () => (new ConfigureAssignedBankAccount($binding, $readiness))->handle($assignment, 'personal', $owner))
        ->toThrow(ValidationException::class);
    expect($assignment->fresh()->treasury_connection_reference)->toBeNull()
        ->and($assignment->fresh()->providerAccountLink->isReady())->toBeFalse();
});

it('enables funding separately after historical references are reviewed', function () {
    [$owner, $assignment, $binding] = configuredAssignedAccountFixture();
    $binding->bind($owner, $assignment->id, 'personal');
    config()->set('x-change.funding.dedicated_netbank_vca_enabled', true);
    $readiness = Mockery::mock(CheckProviderSourceAccountReadiness::class);
    $readiness->shouldNotReceive('handle');

    $action = new ConfigureAssignedBankAccount($binding, $readiness);
    $action->enableFunding($assignment, $owner, true);
    $action->enableFunding($assignment, $owner, true);

    expect($this->fakeAuditLogger()->events('funding.assigned_account.enabled'))->toHaveCount(1);
    $link = $assignment->fresh()->providerAccountLink;
    expect($link->isReady())->toBeTrue()
        ->and($link->capabilities)->toContain('funding')->not->toContain('disbursement')
        ->and(data_get($link->metadata, 'funding_assignment.actor_id'))->toBe((string) $owner->getKey());
});

it('does not enable funding without reviewed history or when dedicated funding is disabled', function () {
    [$owner, $assignment, $binding] = configuredAssignedAccountFixture();
    $binding->bind($owner, $assignment->id, 'personal');
    $readiness = Mockery::mock(CheckProviderSourceAccountReadiness::class);
    $action = new ConfigureAssignedBankAccount($binding, $readiness);
    config()->set('x-change.funding.dedicated_netbank_vca_enabled', true);
    expect(fn () => $action->enableFunding($assignment, $owner, false))->toThrow(ValidationException::class);
    config()->set('x-change.funding.dedicated_netbank_vca_enabled', false);
    expect(fn () => $action->enableFunding($assignment, $owner, true))->toThrow(ValidationException::class);
    expect($assignment->fresh()->providerAccountLink->capabilities)->not->toContain('funding');
});

it('refuses funding setup when the account routing does not match', function () {
    [$owner, $assignment, $binding] = configuredAssignedAccountFixture();
    $binding->bind($owner, $assignment->id, 'personal');
    config()->set('x-change.funding.dedicated_netbank_vca_enabled', true);
    $link = $assignment->providerAccountLink;
    $routing = $link->routing_profile_ciphertext;
    $routing['vca_alias'] = '54322';
    $link->forceFill(['routing_profile_ciphertext' => $routing])->save();
    $readiness = Mockery::mock(CheckProviderSourceAccountReadiness::class);

    expect(fn () => (new ConfigureAssignedBankAccount($binding, $readiness))->enableFunding($assignment, $owner, true))
        ->toThrow(ValidationException::class);
    expect($link->fresh()->capabilities)->not->toContain('funding');
});

it('requires a dedicated treasury binding before enabling funding', function () {
    [$owner, $assignment, $binding] = configuredAssignedAccountFixture();
    config()->set('x-change.funding.dedicated_netbank_vca_enabled', true);
    $readiness = Mockery::mock(CheckProviderSourceAccountReadiness::class);

    expect(fn () => (new ConfigureAssignedBankAccount($binding, $readiness))->enableFunding($assignment, $owner, true))
        ->toThrow(ValidationException::class, 'separate Treasury connection');
    expect($assignment->fresh()->providerAccountLink->capabilities)->not->toContain('funding');
});

it('checks the bank balance using the account number in its provider format', function () {
    $owner = actingAsTestUser();
    $assignment = app(AssignNetbankAccount::class)->handle($owner, [
        'account_number' => '991-100-00123-4', 'account_name' => 'Example', 'customer_id' => '1234', 'vca_alias' => '54321',
    ]);
    $catalog = new TreasuryProviderConnectionCatalog(['personal' => [
        'provider' => 'netbank', 'mode' => 'required', 'currency' => 'PHP',
        'inventory_reference' => 'inventory:personal', 'settlement_resource_reference' => 'resource:personal',
        'settlement_resource_type' => 'cash_at_bank', 'custody_mode' => 'provider_projection',
    ]]);
    $readiness = Mockery::mock(CheckProviderSourceAccountReadiness::class);
    $readiness->shouldReceive('handle')->once()->with(0, 'netbank', '991-100-00123-4')
        ->andReturn(['ready' => true, 'checked' => true, 'currency' => 'PHP', 'available_balance_minor' => 0]);

    (new ConfigureAssignedBankAccount(new AssignedBankTreasuryConnection($catalog), $readiness))->handle($assignment, 'personal', $owner);

    expect($assignment->fresh()->providerAccountLink->capabilities)->toContain('disbursement');
});

it('refuses a provider format that identifies a different account before contacting the bank', function () {
    [$owner, $assignment, $binding] = configuredAssignedAccountFixture();
    $details = $assignment->details_ciphertext;
    $details['provider_account_number'] = '991-100-00999-9';
    $assignment->forceFill(['details_ciphertext' => $details])->save();
    $readiness = Mockery::mock(CheckProviderSourceAccountReadiness::class);
    $readiness->shouldNotReceive('handle');

    expect(fn () => (new ConfigureAssignedBankAccount($binding, $readiness))->handle($assignment, 'personal', $owner))
        ->toThrow(ValidationException::class, 'assigned account is unavailable');
});

it('commissions only fresh funding for an assigned account without claiming historical settlement was reviewed', function () {
    [$owner, $assignment, $binding] = configuredAssignedAccountFixture();
    $binding->bind($owner, $assignment->id, 'personal');
    config()->set('x-change.funding.dedicated_netbank_vca_enabled', true);
    $readiness = Mockery::mock(CheckProviderSourceAccountReadiness::class);
    $readiness->shouldNotReceive('handle');
    $action = new ConfigureAssignedBankAccount($binding, $readiness);

    $action->enableFreshFunding($assignment, $owner, ['543210000001'], true);
    $action->enableFreshFunding($assignment, $owner, ['543210000001'], true);

    $link = $assignment->fresh()->providerAccountLink;
    expect($link->capabilities)->toContain('funding')
        ->and(data_get($link->metadata, 'funding_assignment.scope'))->toBe('fresh_intents_only')
        ->and(data_get($link->metadata, 'funding_assignment.historical_references_reviewed'))->toBeFalse()
        ->and(data_get($link->metadata, 'funding_assignment.fresh_since'))->toBeString()
        ->and(DB::table('xchange_funding_vca_reservations')->count())->toBe(1)
        ->and($this->fakeAuditLogger()->events('funding.assigned_account.enabled'))->toHaveCount(1);
});

it('requires an explicit production switch before commissioning fresh funding', function () {
    [$owner, $assignment, $binding] = configuredAssignedAccountFixture();
    $binding->bind($owner, $assignment->id, 'personal');
    config()->set('x-change.funding.dedicated_netbank_vca_enabled', true);
    $action = new ConfigureAssignedBankAccount($binding, Mockery::mock(CheckProviderSourceAccountReadiness::class));
    $originalEnvironment = app()->environment();

    try {
        app()->detectEnvironment(static fn (): string => 'production');

        expect(fn () => $action->enableFreshFunding($assignment, $owner, ['543210000001'], true))
            ->toThrow(ValidationException::class, 'Fresh funding commissioning is unavailable.');

        config()->set('x-change.funding.dedicated_netbank_production_fresh_commissioning_enabled', true);
        $action->enableFreshFunding($assignment, $owner, ['543210000001'], true);
    } finally {
        app()->detectEnvironment(static fn (): string => $originalEnvironment);
    }

    expect($assignment->fresh()->providerAccountLink->capabilities)->toContain('funding')
        ->and(data_get($assignment->fresh()->providerAccountLink->metadata, 'funding_assignment.scope'))->toBe('fresh_intents_only');
});

it('does not commission fresh funding without sole-writer confirmation or with a different alias', function () {
    [$owner, $assignment, $binding] = configuredAssignedAccountFixture();
    $binding->bind($owner, $assignment->id, 'personal');
    config()->set('x-change.funding.dedicated_netbank_vca_enabled', true);
    $action = new ConfigureAssignedBankAccount($binding, Mockery::mock(CheckProviderSourceAccountReadiness::class));

    expect(fn () => $action->enableFreshFunding($assignment, $owner, ['543210000001'], false))->toThrow(ValidationException::class);
    expect(fn () => $action->enableFreshFunding($assignment, $owner, ['543220000001'], true))->toThrow(ValidationException::class);
    expect($assignment->fresh()->providerAccountLink->capabilities)->not->toContain('funding')
        ->and(DB::table('xchange_funding_vca_reservations')->count())->toBe(0);
});

it('rolls back historical reservations if the fresh account has no treasury binding', function () {
    [$owner, $assignment, $binding] = configuredAssignedAccountFixture();
    config()->set('x-change.funding.dedicated_netbank_vca_enabled', true);
    $action = new ConfigureAssignedBankAccount($binding, Mockery::mock(CheckProviderSourceAccountReadiness::class));

    expect(fn () => $action->enableFreshFunding($assignment, $owner, ['543210000001'], true))->toThrow(ValidationException::class);
    expect(DB::table('xchange_funding_vca_reservations')->count())->toBe(0)
        ->and($assignment->fresh()->providerAccountLink->capabilities)->not->toContain('funding');
});

it('commissions payable QR separately from funding and audits it once', function (): void {
    [$owner, $assignment, $binding] = configuredAssignedAccountFixture();
    $other = app(AssignNetbankAccount::class)->handle($owner, [
        'account_number' => '991100001235', 'account_name' => 'Other', 'customer_id' => '1235', 'vca_alias' => '54322',
    ]);
    $binding->bind($owner, $assignment->id, 'personal');
    config()->set('x-change.funding.dedicated_netbank_vca_enabled', true);
    config()->set('x-change.funding.dedicated_netbank_direct_qr_enabled', true);
    config()->set('x-change.payment.attempts.assigned_netbank_payables_enabled', true);
    (new ConfigureAssignedBankAccount($binding, Mockery::mock(CheckProviderSourceAccountReadiness::class)))
        ->enableFreshFunding($assignment, $owner, ['543210000001'], true);
    $access = Mockery::mock(CockpitTreasuryAccessContract::class);
    $access->shouldReceive('canManageTreasuryReconciliation')->andReturnTrue();
    app()->instance(CockpitTreasuryAccessContract::class, $access);

    $this->artisan('xchange:banking:commission-payable-qr', [
        'assignment' => $assignment->id,
        '--actor' => $owner->id,
        '--monitoring-confirmed' => true,
    ])->assertSuccessful();
    app(CommissionAssignedPayableQr::class)->handle($assignment, $owner, true);
    $metadata = $assignment->fresh()->providerAccountLink->metadata;
    $journal = ExecutionJournalEntry::query()->where('event_type', 'bank_account.payable_qr.commissioned')->sole();
    expect(data_get($metadata, 'payable_qr_assignment.instruction_mode'))->toBe('direct_qr')
        ->and(data_get($metadata, 'funding_assignment.instruction_mode'))->toBeNull()
        ->and(data_get($metadata, 'funding_assignment.scope'))->toBe('fresh_intents_only')
        ->and(data_get($other->fresh()->providerAccountLink->metadata, 'payable_qr_assignment'))->toBeNull()
        ->and($this->fakeAuditLogger()->events('funding.assigned_account.payable_qr_commissioned'))->toHaveCount(1)
        ->and(data_get($journal->actor, 'id'))->toBe((string) $owner->getKey())
        ->and(data_get($journal->payload, 'treasury_connection'))->toBe('personal');
});

it('rejects payable QR commissioning until monitoring and switches are confirmed', function (): void {
    [$owner, $assignment] = configuredAssignedAccountFixture();
    $access = Mockery::mock(CockpitTreasuryAccessContract::class);
    $access->shouldReceive('canManageTreasuryReconciliation')->andReturnTrue();
    app()->instance(CockpitTreasuryAccessContract::class, $access);
    $action = app(CommissionAssignedPayableQr::class);
    expect(fn () => $action->handle($assignment, $owner, false))->toThrow(ValidationException::class);
    config()->set('x-change.funding.dedicated_netbank_direct_qr_enabled', true);
    config()->set('x-change.payment.attempts.assigned_netbank_payables_enabled', true);
    expect(fn () => $action->handle($assignment, $owner, true))->toThrow(ValidationException::class);
    expect(data_get($assignment->fresh()->providerAccountLink->metadata, 'payable_qr_assignment'))->toBeNull();
});

it('rejects payable QR commissioning without account configuration authority', function (): void {
    [$owner, $assignment] = configuredAssignedAccountFixture();
    config()->set('x-change.funding.dedicated_netbank_direct_qr_enabled', true);
    config()->set('x-change.payment.attempts.assigned_netbank_payables_enabled', true);
    $access = Mockery::mock(CockpitTreasuryAccessContract::class);
    $access->shouldReceive('canManageTreasuryReconciliation')->andReturnFalse();
    app()->instance(CockpitTreasuryAccessContract::class, $access);

    expect(fn () => app(CommissionAssignedPayableQr::class)->handle($assignment, $owner, true))
        ->toThrow(ValidationException::class, 'configuration authority');
    expect(data_get($assignment->fresh()->providerAccountLink->metadata, 'payable_qr_assignment'))->toBeNull();
});

it('does not commission payable QR when the selected account routing has changed', function (): void {
    [$owner, $assignment, $binding] = configuredAssignedAccountFixture();
    $binding->bind($owner, $assignment->id, 'personal');
    config()->set('x-change.funding.dedicated_netbank_vca_enabled', true);
    config()->set('x-change.funding.dedicated_netbank_direct_qr_enabled', true);
    config()->set('x-change.payment.attempts.assigned_netbank_payables_enabled', true);
    (new ConfigureAssignedBankAccount($binding, Mockery::mock(CheckProviderSourceAccountReadiness::class)))
        ->enableFreshFunding($assignment, $owner, ['543210000001'], true);
    $link = $assignment->fresh()->providerAccountLink;
    $routing = $link->routing_profile_ciphertext;
    $routing['vca_alias'] = '54322';
    $link->forceFill(['routing_profile_ciphertext' => $routing])->save();
    $access = Mockery::mock(CockpitTreasuryAccessContract::class);
    $access->shouldReceive('canManageTreasuryReconciliation')->andReturnTrue();
    app()->instance(CockpitTreasuryAccessContract::class, $access);

    expect(fn () => app(CommissionAssignedPayableQr::class)->handle($assignment, $owner, true))
        ->toThrow(ValidationException::class, 'not ready');
    expect(data_get($link->fresh()->metadata, 'payable_qr_assignment'))->toBeNull();
});

it('rolls back QR commissioning if the journal cannot record it', function (): void {
    [$owner, $assignment, $binding] = configuredAssignedAccountFixture();
    $binding->bind($owner, $assignment->id, 'personal');
    config()->set('x-change.funding.dedicated_netbank_vca_enabled', true);
    config()->set('x-change.funding.dedicated_netbank_direct_qr_enabled', true);
    config()->set('x-change.payment.attempts.assigned_netbank_payables_enabled', true);
    (new ConfigureAssignedBankAccount($binding, Mockery::mock(CheckProviderSourceAccountReadiness::class)))
        ->enableFreshFunding($assignment, $owner, ['543210000001'], true);
    $access = Mockery::mock(CockpitTreasuryAccessContract::class);
    $access->shouldReceive('canManageTreasuryReconciliation')->andReturnTrue();
    app()->instance(CockpitTreasuryAccessContract::class, $access);
    $journal = Mockery::mock(ExecutionJournalRecorder::class);
    $journal->shouldReceive('record')->once()->andThrow(new RuntimeException('Journal unavailable'));
    app()->instance(ExecutionJournalRecorder::class, $journal);

    expect(fn () => app(CommissionAssignedPayableQr::class)->handle($assignment, $owner, true))
        ->toThrow(RuntimeException::class, 'Journal unavailable');
    expect(data_get($assignment->fresh()->providerAccountLink->metadata, 'payable_qr_assignment'))->toBeNull()
        ->and($this->fakeAuditLogger()->events('funding.assigned_account.payable_qr_commissioned'))->toHaveCount(0);
});
