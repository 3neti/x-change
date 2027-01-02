<?php

declare(strict_types=1);

use Bavix\Wallet\Exceptions\BalanceIsEmpty;
use Bavix\Wallet\Exceptions\InsufficientFunds;
use Bavix\Wallet\Models\Transaction;
use Bavix\Wallet\Models\Wallet;
use Bavix\Wallet\Services\BookkeeperServiceInterface;
use FrittenKeeZ\Vouchers\Exceptions\VoucherUnstartedException;
use FrittenKeeZ\Vouchers\Facades\Vouchers;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use LBHurtado\EmiCore\Contracts\AccountTransferDebitVerifier;
use LBHurtado\EmiCore\Contracts\AccountTransferProvider;
use LBHurtado\EmiCore\Contracts\IdempotentAccountTransferProvider;
use LBHurtado\EmiCore\Contracts\StructuredAccountTransferDebitVerifier;
use LBHurtado\EmiCore\Contracts\ZeroFeeAccountTransferDebitVerifier;
use LBHurtado\EmiCore\Data\Providers\AccountTransferEvidenceData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferResultData;
use LBHurtado\EmiCore\Enums\AccountTransferDebitVerification;
use LBHurtado\EmiCore\Enums\AccountTransferStatus;
use LBHurtado\EmiCore\Models\ProviderFundingObservation;
use LBHurtado\PaymentGateway\Adapters\NetbankAccountTransferProvider;
use LBHurtado\PaymentGateway\Data\NetbankAccountTransferCheckResult;
use LBHurtado\PaymentGateway\Funding\NetbankFundingApiClient;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryInventoryOperationContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionProvisioningContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionReadModelContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryData;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryRecognitionData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionDefinitionData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionReservationData;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose;
use LBHurtado\Wallet\Treasury\Exceptions\TreasuryInvariantViolation;
use LBHurtado\Wallet\Treasury\Models\TreasuryInventory;
use LBHurtado\Wallet\Treasury\Models\TreasuryInventoryOperation;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;
use LBHurtado\XChange\Actions\Banking\AssignNetbankAccount;
use LBHurtado\XChange\Actions\Claim\ValidateCompiledClaimVoucher;
use LBHurtado\XChange\Actions\Funding\SettleVerifiedFundingIntent;
use LBHurtado\XChange\Actions\PartnerApi\CreatePartnerApiClient;
use LBHurtado\XChange\Actions\PayCode\EstimatePayCodeCost;
use LBHurtado\XChange\Actions\Redemption\SubmitPayCodeClaim;
use LBHurtado\XChange\Actions\Treasury\ReleasePayCodeTerminalReserve;
use LBHurtado\XChange\Contracts\TreasuryAccountPortfolioProvisioningContract;
use LBHurtado\XChange\Contracts\TreasuryFreshStartFixtureWriter;
use LBHurtado\XChange\Contracts\TreasuryPrincipalReferenceResolverContract;
use LBHurtado\XChange\Contracts\WalletAccessContract;
use LBHurtado\XChange\Data\PricingEstimateData;
use LBHurtado\XChange\Enums\FundingIntentStatus;
use LBHurtado\XChange\Enums\TreasuryOperatorCapability;
use LBHurtado\XChange\Exceptions\CommercialPricingChanged;
use LBHurtado\XChange\Exceptions\FundingDestinationUnavailable;
use LBHurtado\XChange\Http\Controllers\SandboxEscrowController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitSandboxEscrowController;
use LBHurtado\XChange\Jobs\Reserve\AdvanceReserveIssuanceJob;
use LBHurtado\XChange\Jobs\Reserve\PrepareReserveReturnJob;
use LBHurtado\XChange\Models\CommercialSale;
use LBHurtado\XChange\Models\FundingDestinationPreference;
use LBHurtado\XChange\Models\FundingIntent;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Models\RevenueSweepRequest;
use LBHurtado\XChange\Models\TreasuryOperatorAuthorization;
use LBHurtado\XChange\Services\Banking\AssignedBankTreasuryConnection;
use LBHurtado\XChange\Services\Banking\VoucherBankSourceSnapshot;
use LBHurtado\XChange\Services\CheckProviderSourceAccountReadiness;
use LBHurtado\XChange\Services\Claim\ClaimShareCardAmountFormatter;
use LBHurtado\XChange\Services\Commercial\PayCodeCommercialSaleService;
use LBHurtado\XChange\Services\Configuration\InstructionCapabilityReadinessRegistry;
use LBHurtado\XChange\Services\PayCodeIssuanceService;
use LBHurtado\XChange\Services\Payment\ProviderVerificationBudget;
use LBHurtado\XChange\Services\Reserve\AdvanceReserveBackedIssuance;
use LBHurtado\XChange\Services\Reserve\AllocateSandboxEscrow;
use LBHurtado\XChange\Services\Reserve\BuildReserveReturnRequest;
use LBHurtado\XChange\Services\Reserve\BuildReserveTransferRequest;
use LBHurtado\XChange\Services\Reserve\CheckReserveEscrow;
use LBHurtado\XChange\Services\Reserve\ConfirmManualOutboundReserve;
use LBHurtado\XChange\Services\Reserve\ConfirmManualReserveReturn;
use LBHurtado\XChange\Services\Reserve\DurableReserveTransfer;
use LBHurtado\XChange\Services\Reserve\IssuanceEscrowStrategies;
use LBHurtado\XChange\Services\Reserve\IssueReserveBackedPayCode;
use LBHurtado\XChange\Services\Reserve\PrepareReserveBackedIssuance;
use LBHurtado\XChange\Services\Reserve\PrepareReserveReturn;
use LBHurtado\XChange\Services\Reserve\ReserveIssuanceSnapshot;
use LBHurtado\XChange\Services\Reserve\ReserveReturnTreasuryPosting;
use LBHurtado\XChange\Services\Reserve\ReserveTransferHold;
use LBHurtado\XChange\Services\Reserve\ReserveTransferJournal;
use LBHurtado\XChange\Services\Reserve\ReserveTransferRelease;
use LBHurtado\XChange\Services\Reserve\ReserveTransferTreasuryPosting;
use LBHurtado\XChange\Services\Reserve\SettledDebitEscrowPilot;
use LBHurtado\XChange\Services\Treasury\ApplyProductionTreasuryCutover;
use LBHurtado\XChange\Services\Treasury\CloseHeldReturnForCutover;
use LBHurtado\XChange\Services\Treasury\TreasuryAccountBalanceReadModel;
use LBHurtado\XChange\Services\Treasury\TreasuryConfigurationValidator;
use LBHurtado\XChange\Services\Treasury\TreasuryFreshStartApply;
use LBHurtado\XChange\Services\Treasury\TreasuryPayCodeAccountingService;
use LBHurtado\XChange\Services\Treasury\TreasuryPreflightService;
use LBHurtado\XChange\Services\Treasury\TreasuryProviderConnectionCatalog;
use LBHurtado\XChange\Services\Treasury\TreasuryProvisioningService;
use LBHurtado\XChange\Services\VoucherLifecycleService;
use LBHurtado\XChange\Tests\Support\ProductionCutoverObligations;
use LBHurtado\XChange\Tests\Support\TreasuryFreshStartFixturePostings;
use LBHurtado\XJournal\Models\ExecutionJournalEntry;
use LBHurtado\XJournal\Services\ExecutionJournalRecorder;
use Symfony\Component\Yaml\Yaml;

function reserveRequest(string $reference = 'reserve-1', int $amount = 1000): AccountTransferRequestData
{
    return new AccountTransferRequestData('netbank', $reference, 'stable-key', '111-111-11111-1', '1234', '222-222-22222-2', $amount, 'PHP', 'Source', 'Reserve', 'NETBANK');
}

it('persists frozen transfer details and rejects a conflicting replay', function (): void {
    $service = app(DurableReserveTransfer::class);
    $transfer = $service->prepare(reserveRequest(), 'source', 'reserve');
    expect($service->prepare(reserveRequest(), 'source', 'reserve')->id)->toBe($transfer->id)
        ->and($transfer->amount_minor)->toBe(1000)->and($transfer->status)->toBe('prepared')
        ->and($transfer->toArray())->not->toHaveKey('request_ciphertext');
    expect(fn () => $service->prepare(reserveRequest(amount: 1001), 'source', 'reserve'))->toThrow(RuntimeException::class);
    expect(ReserveTransfer::query()->count())->toBe(1);
});

it('submits once and requires an independent provider status check for settlement', function (): void {
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Settled, 'bank-1'));
    $provider->shouldReceive('checkStatus')->once()->with('bank-1')->andReturn(new AccountTransferResultData(AccountTransferStatus::Settled, 'bank-1', new AccountTransferEvidenceData('reserve-1', '111-111-11111-1', '222-222-22222-2', '1234', 1000, 'PHP', 'DIRECT', 0)));
    $service = app(DurableReserveTransfer::class);
    $transfer = readyReserveTransfer($service);
    expect($service->submit(bindReserveForTest($transfer), $provider)->status)->toBe('pending');
    expect($service->submit(bindReserveForTest($transfer), $provider)->status)->toBe('pending');
    expect($service->check($transfer, $provider)->status)->toBe('provider_settled');
    $entry = ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.bank_settled')->sole();
    expect(data_get($entry->payload, 'treasury_posted'))->toBeFalse()
        ->and(json_encode($entry->toArray()))->not->toContain('111-111-11111-1')->not->toContain('stable-key');
});

it('never automatically resubmits an uncertain outcome', function (): void {
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andThrow(new RuntimeException('network timeout'));
    $service = app(DurableReserveTransfer::class);
    $transfer = readyReserveTransfer($service);
    expect($service->submit(bindReserveForTest($transfer), $provider)->status)->toBe('uncertain')
        ->and($service->submit(bindReserveForTest($transfer), $provider)->status)->toBe('uncertain');
    expect(fn () => $service->check($transfer, $provider))->toThrow(RuntimeException::class);
});

it('rejects idempotency-key reuse for a different reference', function (): void {
    $service = app(DurableReserveTransfer::class);
    $service->prepare(reserveRequest(), 'source', 'reserve');
    expect(fn () => $service->prepare(reserveRequest('reserve-2'), 'source', 'reserve'))->toThrow(QueryException::class);
    expect(ReserveTransfer::query()->count())->toBe(1);
});

it('does not accept a status for another provider transaction', function (): void {
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1'));
    $provider->shouldReceive('checkStatus')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Settled, 'bank-2'));
    $service = app(DurableReserveTransfer::class);
    $transfer = readyReserveTransfer($service);
    $service->submit(bindReserveForTest($transfer), $provider);
    expect($service->check($transfer, $provider)->status)->toBe('pending');
});

it('retains the submitting state without resending after an interrupted worker', function (): void {
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldNotReceive('submit');
    $service = app(DurableReserveTransfer::class);
    $transfer = readyReserveTransfer($service);
    $transfer->forceFill(['status' => 'submitting', 'submitted_at' => now()])->save();
    expect($service->submit(bindReserveForTest($transfer), $provider)->status)->toBe('submitting');
});

it('puts an unexpected bank amount or fee into review without marking it settled', function (int $amount, int $fee): void {
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1'));
    $provider->shouldReceive('checkStatus')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Settled, 'bank-1', new AccountTransferEvidenceData('reserve-1', '111-111-11111-1', '222-222-22222-2', '1234', $amount, 'PHP', 'DIRECT', $fee)));
    $service = app(DurableReserveTransfer::class);
    $transfer = readyReserveTransfer($service);
    $service->submit(bindReserveForTest($transfer), $provider);
    $result = $service->check($transfer, $provider);
    expect($result->status)->toBe('review_required')->and($result->provider_settled_at)->toBeNull()
        ->and($result->toArray())->not->toHaveKey('bank_evidence_ciphertext');
})->with([[1001, 0], [1000, 1]]);

it('rolls back bank settlement if its journal cannot be recorded', function (): void {
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1'));
    $provider->shouldReceive('checkStatus')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Settled, 'bank-1', new AccountTransferEvidenceData('reserve-1', '111-111-11111-1', '222-222-22222-2', '1234', 1000, 'PHP', 'DIRECT', 0)));
    $service = app(DurableReserveTransfer::class);
    $transfer = readyReserveTransfer($service);
    $service->submit(bindReserveForTest($transfer), $provider);
    $journal = Mockery::mock(ExecutionJournalRecorder::class);
    $journal->shouldReceive('record')->once()->andThrow(new RuntimeException('Journal unavailable.'));
    app()->instance(ExecutionJournalRecorder::class, $journal);
    expect(fn () => $service->check($transfer, $provider))->toThrow(RuntimeException::class, 'Journal unavailable.');
    expect($transfer->refresh()->status)->toBe('pending')->and($transfer->provider_settled_at)->toBeNull();
});

it('never submits before the treasury hold exists', function (): void {
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldNotReceive('submit');
    $service = app(DurableReserveTransfer::class);
    $transfer = $service->prepare(reserveRequest(), 'source', 'reserve');
    expect($service->submit(bindReserveForTest($transfer), $provider)->status)->toBe('prepared');
});

function setupReserveHoldFixture(
    int $funds = 1000,
    string $source = '111-111-11111-1',
    string $destination = '222-222-22222-2',
): array {
    enableNetbankTreasuryForTests();
    $owner = actingAsTestUser(0);
    if ($funds > 0) {
        fundTestUserClientFunds($owner, $funds);
    }
    $connections = config('x-change.treasury.connections');
    $connections['netbank-reserve'] = [
        'provider' => 'netbank', 'mode' => 'required', 'currency' => 'PHP', 'decimal_places' => 2,
        'inventory_reference' => 'inventory:reserve', 'settlement_resource_reference' => 'resource:reserve',
        'settlement_resource_type' => 'cash_at_bank', 'custody_mode' => 'provider_projection',
    ];
    config()->set('x-change.treasury.connections', $connections);
    config()->set('x-change.funding.providers.netbank.treasury', ['inventory_reference' => 'inventory:reserve', 'settlement_resource_reference' => 'resource:reserve']);
    config()->set('payment-gateway.netbank.funding.corporate_account_number', $destination);
    config()->set('omnipay.gateways.netbank.options.sourceAccountNumber', $destination);
    config()->set('omnipay.gateways.netbank.options.senderCustomerId', '9876');
    foreach ([TreasuryProviderConnectionCatalog::class, TreasuryPreflightService::class, TreasuryProvisioningService::class, TreasuryAccountPortfolioProvisioningContract::class, TreasuryConfigurationValidator::class] as $abstract) {
        app()->forgetInstance($abstract);
    }
    $assignment = app(AssignNetbankAccount::class)->handle($owner, [
        'account_number' => $source, 'account_name' => 'Example', 'customer_id' => '1234', 'vca_alias' => '54321',
    ]);
    app(AssignedBankTreasuryConnection::class)->bind($owner, $assignment->id, 'netbank-primary');
    $assignment->providerAccountLink->forceFill(['status' => 'ready', 'ready_at' => now(), 'capabilities' => ['disbursement']])->save();
    $readiness = Mockery::mock(CheckProviderSourceAccountReadiness::class);
    $readiness->shouldReceive('handle')->andReturn(['ready' => true, 'checked' => true, 'currency' => 'PHP', 'available_balance_minor' => 100000]);
    app()->instance(CheckProviderSourceAccountReadiness::class, $readiness);

    return [$owner, $assignment];
}

it('holds only the assigned owner funds exactly once before bank submission', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $transfer = app(DurableReserveTransfer::class)->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $action = app(ReserveTransferHold::class);
    $held = $action->hold($transfer, $owner, $assignment->provider_account_link_id);
    expect($held->status)->toBe('held')->and($held->hold_operation_reference)->not->toBeNull();
    expect($action->hold($held, $owner, $assignment->provider_account_link_id)->hold_operation_reference)->toBe($held->hold_operation_reference);
    $balances = app(TreasuryAccountBalanceReadModel::class);
    expect($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(0);
    expect(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.hold_created')->count())->toBe(1);
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1'));
    expect(app(DurableReserveTransfer::class)->submit(bindReserveForTest($held), $provider)->status)->toBe('pending');
});

it('does not hold more than the account has and rejects another owner', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture(999);
    $transfer = app(DurableReserveTransfer::class)->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $action = app(ReserveTransferHold::class);
    $other = actingAsTestUser(0);
    expect(fn () => $action->hold($transfer, $other, $assignment->provider_account_link_id))->toThrow(FundingDestinationUnavailable::class);
    expect(fn () => $action->hold($transfer, $owner, $assignment->provider_account_link_id))->toThrow(InsufficientFunds::class);
    expect($transfer->refresh()->status)->toBe('prepared');
});

it('refuses a platform destination if the configured funding and payout accounts disagree', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    config()->set('payment-gateway.netbank.funding.corporate_account_number', '333-333-33333-3');
    $transfer = app(DurableReserveTransfer::class)->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    expect(fn () => app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id))
        ->toThrow(RuntimeException::class, 'does not match');
    expect($transfer->refresh()->status)->toBe('prepared');
});

function readyReserveTransfer(DurableReserveTransfer $service): ReserveTransfer
{
    [$owner, $assignment] = setupReserveHoldFixture();
    $transfer = $service->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');

    return app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id);
}

it('refuses to submit a forged or unrelated hold', function (): void {
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldNotReceive('submit');
    $service = app(DurableReserveTransfer::class);
    $transfer = $service->prepare(reserveRequest(), 'source', 'reserve');
    $transfer->forceFill(['status' => 'held', 'hold_operation_reference' => 'forged'])->save();
    expect(fn () => $service->submit(bindReserveForTest($transfer), $provider))->toThrow(RuntimeException::class, 'hold is invalid');
    expect($transfer->refresh()->status)->toBe('held');
});

it('moves confirmed bank backing and owner reserve exactly once between treasury connections', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $inventory = app(TreasuryInventoryOperationContract::class);
    $inventory->registerInventory(new TreasuryInventoryData(
        'inventory:netbank:vca-cash', 'cash_at_bank', 'PHP', 0, 'requested', 'test-source-inventory', 'resource:netbank:corporate-vca',
    ));
    $inventory->recognize(new TreasuryInventoryRecognitionData(
        'test-source-recognition', 'inventory:netbank:vca-cash', 'resource:netbank:corporate-vca', 1000, 'PHP', 'requested', 'test-source-recognition-key', externalReference: 'test-provider-deposit',
    ));
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1'));
    $provider->shouldReceive('checkStatus')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Settled, 'bank-1', new AccountTransferEvidenceData('reserve-1', '111-111-11111-1', '222-222-22222-2', '1234', 1000, 'PHP', 'DIRECT', 0)));
    $service = app(DurableReserveTransfer::class);
    $transfer = $service->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $held = app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id);
    $service->submit(bindReserveForTest($held), $provider);
    $settled = $service->check($held, $provider);
    $posting = app(ReserveTransferTreasuryPosting::class);
    $posted = $posting->post($settled);
    expect($posted->status)->toBe('treasury_posted')->and($posted->treasury_posted_at)->not->toBeNull();
    expect($posting->post($posted)->status)->toBe('treasury_posted');
    $inventories = TreasuryInventory::query()->whereIn('inventory_reference', ['inventory:netbank:vca-cash', 'inventory:reserve'])->pluck('balance_minor', 'inventory_reference');
    expect($inventories['inventory:netbank:vca-cash'])->toBe(0)->and($inventories['inventory:reserve'])->toBe(1000);
    $positions = app(TreasuryPositionReadModelContract::class)->forPrincipal(app(TreasuryPrincipalReferenceResolverContract::class)->resolve($owner));
    $destination = collect($positions)->first(fn ($p) => $p->connectionReference === 'netbank-reserve' && $p->purpose === TreasuryPositionPurpose::PayCodeReserve);
    $source = collect($positions)->first(fn ($p) => $p->connectionReference === 'netbank-primary' && $p->purpose === TreasuryPositionPurpose::PayCodeReserve);
    expect($source->balanceMinor)->toBe(0)->and($destination->balanceMinor)->toBe(1000);
    expect(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.treasury_posted')->count())->toBe(1);
});

it('retains the confirmed bank settlement and original hold if treasury posting cannot complete', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1'));
    $provider->shouldReceive('checkStatus')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Settled, 'bank-1', new AccountTransferEvidenceData('reserve-1', '111-111-11111-1', '222-222-22222-2', '1234', 1000, 'PHP', 'DIRECT', 0)));
    $service = app(DurableReserveTransfer::class);
    $transfer = $service->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $held = app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id);
    $service->submit(bindReserveForTest($held), $provider);
    $settled = $service->check($held, $provider);
    expect(fn () => app(ReserveTransferTreasuryPosting::class)->post($settled))
        ->toThrow(TreasuryInvariantViolation::class);
    expect($settled->refresh()->status)->toBe('provider_settled')->and($settled->treasury_posted_at)->toBeNull();
    $positions = app(TreasuryPositionReadModelContract::class)->forPrincipal(app(TreasuryPrincipalReferenceResolverContract::class)->resolve($owner));
    $source = collect($positions)->first(fn ($p) => $p->connectionReference === 'netbank-primary' && $p->purpose === TreasuryPositionPurpose::PayCodeReserve);
    expect($source->balanceMinor)->toBe(1000);
    expect(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.treasury_posted')->count())->toBe(0);
});

it('refuses a transfer when the bank cannot confirm the source balance', function (array $observation): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $readiness = Mockery::mock(CheckProviderSourceAccountReadiness::class);
    $readiness->shouldReceive('handle')->once()->andReturn($observation);
    app()->instance(CheckProviderSourceAccountReadiness::class, $readiness);
    $transfer = app(DurableReserveTransfer::class)->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    expect(fn () => app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id))->toThrow(RuntimeException::class, 'bank cannot confirm');
    expect($transfer->refresh()->status)->toBe('prepared');
})->with([
    [['ready' => true, 'checked' => true, 'currency' => 'PHP', 'available_balance_minor' => 999]],
    [['ready' => true, 'checked' => false, 'currency' => 'PHP', 'available_balance_minor' => 1000]],
    [['ready' => true, 'checked' => true, 'currency' => 'USD', 'available_balance_minor' => 1000]],
]);

it('refuses to submit if the frozen transfer amount has been changed', function (): void {
    $service = app(DurableReserveTransfer::class);
    $transfer = readyReserveTransfer($service);
    $transfer->forceFill(['amount_minor' => 1])->save();
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldNotReceive('submit');
    expect(fn () => $service->submit(bindReserveForTest($transfer), $provider))->toThrow(RuntimeException::class, 'frozen transfer request has changed');
    expect($transfer->refresh()->status)->toBe('held');
});

it('rolls all treasury movements back if posting the journal fails', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $inventory = app(TreasuryInventoryOperationContract::class);
    $inventory->registerInventory(new TreasuryInventoryData('inventory:netbank:vca-cash', 'cash_at_bank', 'PHP', 0, 'requested', 'test-source-inventory', 'resource:netbank:corporate-vca'));
    $inventory->recognize(new TreasuryInventoryRecognitionData('test-source-recognition', 'inventory:netbank:vca-cash', 'resource:netbank:corporate-vca', 1000, 'PHP', 'requested', 'test-source-recognition-key', externalReference: 'test-provider-deposit'));
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1'));
    $provider->shouldReceive('checkStatus')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Settled, 'bank-1', new AccountTransferEvidenceData('reserve-1', '111-111-11111-1', '222-222-22222-2', '1234', 1000, 'PHP', 'DIRECT', 0)));
    $service = app(DurableReserveTransfer::class);
    $transfer = $service->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $held = app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id);
    $service->submit(bindReserveForTest($held), $provider);
    $settled = $service->check($held, $provider);
    $recorder = Mockery::mock(ExecutionJournalRecorder::class);
    $recorder->shouldReceive('record')->once()->andThrow(new RuntimeException('Journal unavailable.'));
    app()->instance(ExecutionJournalRecorder::class, $recorder);
    expect(fn () => app(ReserveTransferTreasuryPosting::class)->post($settled))->toThrow(RuntimeException::class, 'Journal unavailable.');
    expect($settled->refresh()->status)->toBe('provider_settled');
    expect(TreasuryInventory::query()->where('inventory_reference', 'inventory:netbank:vca-cash')->value('balance_minor'))->toBe(1000);
    expect(TreasuryInventory::query()->where('inventory_reference', 'inventory:reserve')->exists())->toBeFalse();
    $positions = app(TreasuryPositionReadModelContract::class)->forPrincipal(app(TreasuryPrincipalReferenceResolverContract::class)->resolve($owner));
    $source = collect($positions)->first(fn ($p) => $p->connectionReference === 'netbank-primary' && $p->purpose === TreasuryPositionPurpose::PayCodeReserve);
    expect($source->balanceMinor)->toBe(1000);
});

it('releases an unsubmitted hold once back to the same owner', function (): void {
    $service = app(DurableReserveTransfer::class);
    [$owner, $assignment] = setupReserveHoldFixture();
    $held = app(ReserveTransferHold::class)->hold($service->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve'), $owner, $assignment->provider_account_link_id);
    $release = app(ReserveTransferRelease::class);
    expect($release->release($held)->status)->toBe('released')->and($release->release($held)->status)->toBe('released');
    expect(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(1000);
    expect(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.hold_released')->count())->toBe(1);
});

it('retains the hold for an uncertain bank result', function (): void {
    $service = app(DurableReserveTransfer::class);
    $held = readyReserveTransfer($service);
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Uncertain));
    $uncertain = $service->submit(bindReserveForTest($held), $provider);
    expect(fn () => app(ReserveTransferRelease::class)->release($uncertain))->toThrow(RuntimeException::class, 'pending or uncertain');
    expect($uncertain->refresh()->status)->toBe('uncertain');
});

it('releases a rejected transfer only after matching bank evidence is checked', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $service = app(DurableReserveTransfer::class);
    $held = app(ReserveTransferHold::class)->hold($service->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve'), $owner, $assignment->provider_account_link_id);
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Rejected, 'bank-1'));
    $provider->shouldReceive('checkStatus')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Rejected, 'bank-1', new AccountTransferEvidenceData('reserve-1', '111-111-11111-1', '222-222-22222-2', '1234', 1000, 'PHP', 'DIRECT', 0)));
    $pending = $service->submit(bindReserveForTest($held), $provider);
    expect($pending->status)->toBe('pending');
    expect(fn () => app(ReserveTransferRelease::class)->release($pending))->toThrow(RuntimeException::class);
    $rejected = $service->check($pending, $provider);
    expect($rejected->status)->toBe('rejected');
    expect(app(ReserveTransferRelease::class)->release($rejected)->status)->toBe('released');
    expect(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(1000);
});

it('retries an uncertain transfer only with its identical frozen request and idempotency key', function (): void {
    $this->freezeTime();
    $service = app(DurableReserveTransfer::class);
    $held = readyReserveTransfer($service);
    $seen = [];
    $provider = Mockery::mock(IdempotentAccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->twice()->andReturnUsing(function (AccountTransferRequestData $request) use (&$seen): AccountTransferResultData {
        $seen[] = $request->toArray();

        return count($seen) === 1 ? new AccountTransferResultData(AccountTransferStatus::Uncertain) : new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1');
    });
    $uncertain = $service->submit(bindReserveForTest($held), $provider);
    expect($uncertain->status)->toBe('uncertain');
    $pending = $service->retryUncertain($uncertain, $provider);
    expect($pending->status)->toBe('pending')->and($seen[1])->toBe($seen[0]);
    expect($service->retryUncertain($pending, $provider)->status)->toBe('pending');
    $observations = ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.direct_submitted')
        ->where('references->correlation_id', 'reserve-transfer:'.$pending->reference)->orderBy('id')->get();
    expect($observations->pluck('payload.status')->all())->toBe(['uncertain', 'pending'])
        ->and($observations->pluck('idempotency_key')->unique()->count())->toBe(2);
});

it('refuses uncertain replay when the provider does not declare idempotent transfers', function (): void {
    $service = app(DurableReserveTransfer::class);
    $held = readyReserveTransfer($service);
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Uncertain));
    $uncertain = $service->submit(bindReserveForTest($held), $provider);
    expect(fn () => $service->retryUncertain($uncertain, $provider))->toThrow(RuntimeException::class, 'does not guarantee safe transfer replay');
});

it('does not lock client funds when the hold journal cannot be written', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $transfer = app(DurableReserveTransfer::class)->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $recorder = Mockery::mock(ExecutionJournalRecorder::class);
    $recorder->shouldReceive('record')->once()->andThrow(new RuntimeException('Journal unavailable.'));
    app()->instance(ExecutionJournalRecorder::class, $recorder);
    expect(fn () => app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id))->toThrow(RuntimeException::class, 'Journal unavailable.');
    expect($transfer->refresh()->status)->toBe('prepared');
    expect(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(1000);
});

it('uses the frozen source after the owner changes the default account', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $preference = FundingDestinationPreference::query()->create([
        'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'provider_code' => 'netbank',
        'mode' => 'dedicated', 'provider_account_link_id' => $assignment->provider_account_link_id,
    ]);
    $service = app(DurableReserveTransfer::class);
    $held = app(ReserveTransferHold::class)->hold($service->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve'), $owner, $assignment->provider_account_link_id);
    $preference->forceFill(['mode' => 'shared', 'provider_account_link_id' => null])->save();
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->with(Mockery::on(fn ($request) => $request->sourceAccountNumber === '111-111-11111-1' && $request->destinationAccountNumber === '222-222-22222-2'))
        ->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1'));
    expect($service->submit(bindReserveForTest($held), $provider)->status)->toBe('pending');
});

function bindReserveForTest(ReserveTransfer $transfer): ReserveTransfer
{
    $transfer->refresh();
    if ($transfer->status !== 'held' || $transfer->owner === null) {
        return $transfer;
    }
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 0, customer_charge_minor: 0));
    app()->instance(EstimatePayCodeCost::class, $estimate);

    return app(ReserveIssuanceSnapshot::class)->bind($transfer, $transfer->owner, validPayCodePayload($transfer->amount_minor / 100));
}

it('requires a frozen issuance before submitting the transfer', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $service = app(DurableReserveTransfer::class);
    $transfer = $service->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $held = app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id);
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldNotReceive('submit');
    expect(fn () => $service->submit($held, $provider))->toThrow(RuntimeException::class, 'matching frozen issuance');
    expect($held->refresh()->status)->toBe('held');
});

it('binds one owner and price to the intended issuance and rejects changes', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $service = app(DurableReserveTransfer::class);
    $transfer = $service->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $held = app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id);
    $bound = bindReserveForTest($held);
    $snapshot = app(ReserveIssuanceSnapshot::class);
    expect($bound->toArray())->not->toHaveKey('issuance_snapshot_ciphertext');
    expect(data_get($bound->issuance_snapshot_ciphertext, 'instructions.metadata.custom.claim_evidence.requirements'))
        ->toContain('selfie', 'signature');
    expect($snapshot->bind($bound, $owner, validPayCodePayload(10))->id)->toBe($bound->id);
    expect(fn () => $snapshot->bind($bound, $owner, validPayCodePayload(11)))->toThrow(RuntimeException::class, 'does not match');
    expect(fn () => $snapshot->bind($bound, $owner, validPayCodePayload(10, overrides: ['rider' => ['message' => 'changed']])))->toThrow(RuntimeException::class, 'already bound');
    $other = actingAsTestUser(0);
    expect(fn () => $snapshot->bind($bound, $other, validPayCodePayload(10)))->toThrow(RuntimeException::class, 'owner');
});

it('rejects changed pricing and tampered frozen instructions', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $service = app(DurableReserveTransfer::class);
    $held = app(ReserveTransferHold::class)->hold(
        $service->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve'),
        $owner,
        $assignment->provider_account_link_id,
    );
    $bound = bindReserveForTest($held);
    $estimator = Mockery::mock(EstimatePayCodeCost::class);
    $estimator->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 6, customer_charge_minor: 600));
    app()->instance(EstimatePayCodeCost::class, $estimator);
    $snapshotter = app(ReserveIssuanceSnapshot::class);
    expect(fn () => $snapshotter->bind($bound, $owner, validPayCodePayload(10)))->toThrow(RuntimeException::class, 'already bound');
    $snapshot = $bound->issuance_snapshot_ciphertext;
    $snapshot['instructions']['cash']['amount'] = 20;
    $bound->forceFill(['issuance_snapshot_ciphertext' => $snapshot])->save();
    expect(fn () => $snapshotter->assertFrozen($bound->fresh()))->toThrow(RuntimeException::class, 'matching frozen issuance');
});

it('holds the issuance fee alongside the principal and releases both after cancellation', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture(1500);
    $transfer = app(DurableReserveTransfer::class)->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $held = app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id);
    $estimator = Mockery::mock(EstimatePayCodeCost::class);
    $estimator->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 5, customer_charge_minor: 500));
    app()->instance(EstimatePayCodeCost::class, $estimator);
    $snapshotter = app(ReserveIssuanceSnapshot::class);
    $bound = $snapshotter->bind($held, $owner, validPayCodePayload(10));
    $snapshotter->assertFeeHold($bound);
    expect($bound->fee_minor)->toBe(500)->and($bound->fee_hold_operation_reference)->not->toBeNull();
    $balances = app(TreasuryAccountBalanceReadModel::class);
    expect($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(0);
    expect(app(ReserveTransferRelease::class)->release($bound)->status)->toBe('released');
    expect($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(1500);
    expect(app(ReserveTransferRelease::class)->release($bound)->status)->toBe('released');
    expect($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(1500);
});

it('cannot bind an issuance when the selected account lacks the fee', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture(1499);
    $transfer = app(DurableReserveTransfer::class)->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $held = app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id);
    $estimator = Mockery::mock(EstimatePayCodeCost::class);
    $estimator->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 5, customer_charge_minor: 500));
    app()->instance(EstimatePayCodeCost::class, $estimator);
    expect(fn () => app(ReserveIssuanceSnapshot::class)->bind($held, $owner, validPayCodePayload(10)))->toThrow(InsufficientFunds::class);
    expect($held->refresh()->issuance_snapshot_fingerprint)->toBeNull()->and($held->fee_hold_operation_reference)->toBeNull();
});

it('freezes the platform payout account and customer when the hold is created', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $transfer = app(DurableReserveTransfer::class)->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $held = app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id);
    config()->set('omnipay.gateways.netbank.options.sourceAccountNumber', '999-999-99999-9');
    config()->set('omnipay.gateways.netbank.options.senderCustomerId', 'other');
    $binding = $held->refresh()->treasury_binding_ciphertext;
    expect($binding['reserve_payout_provider'])->toBe('netbank')
        ->and($binding['reserve_payout_account'])->toBe('222-222-22222-2')
        ->and($binding['reserve_payout_customer'])->toBe('9876');
});

it('keeps both principal and fee reserved when the bank outcome is uncertain', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture(1500);
    $service = app(DurableReserveTransfer::class);
    $held = app(ReserveTransferHold::class)->hold($service->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve'), $owner, $assignment->provider_account_link_id);
    $estimator = Mockery::mock(EstimatePayCodeCost::class);
    $estimator->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 5, customer_charge_minor: 500));
    app()->instance(EstimatePayCodeCost::class, $estimator);
    $bound = app(ReserveIssuanceSnapshot::class)->bind($held, $owner, validPayCodePayload(10));
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Uncertain));
    expect($service->submit($bound, $provider)->status)->toBe('uncertain');
    expect(fn () => app(ReserveTransferRelease::class)->release($bound))->toThrow(RuntimeException::class, 'pending or uncertain');
    expect(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(0);
});

it('accepts the canonical redeemable voucher type and rejects payable instructions', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $transfer = app(DurableReserveTransfer::class)->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $held = app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id);
    $estimator = Mockery::mock(EstimatePayCodeCost::class);
    $estimator->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP'));
    app()->instance(EstimatePayCodeCost::class, $estimator);
    $snapshotter = app(ReserveIssuanceSnapshot::class);
    expect(fn () => $snapshotter->bind($held, $owner, validPayCodePayload(10, overrides: ['voucher_type' => 'payable'])))
        ->toThrow(RuntimeException::class, 'does not match');
    expect($snapshotter->bind($held, $owner, validPayCodePayload(10, overrides: ['voucher_type' => 'redeemable']))->issuance_snapshot_fingerprint)
        ->not->toBeNull();
});

it('cannot confirm bank settlement if the frozen issuance is changed', function (): void {
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1'));
    $provider->shouldReceive('checkStatus')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Settled, 'bank-1', new AccountTransferEvidenceData('reserve-1', '111-111-11111-1', '222-222-22222-2', '1234', 1000, 'PHP', 'DIRECT', 0)));
    $service = app(DurableReserveTransfer::class);
    $transfer = bindReserveForTest(readyReserveTransfer($service));
    $service->submit($transfer, $provider);
    $snapshot = $transfer->refresh()->issuance_snapshot_ciphertext;
    $snapshot['instructions']['cash']['amount'] = 20;
    $transfer->forceFill(['issuance_snapshot_ciphertext' => $snapshot])->save();
    expect(fn () => $service->check($transfer, $provider))->toThrow(RuntimeException::class, 'matching frozen issuance');
    expect($transfer->refresh()->status)->toBe('pending')->and($transfer->provider_settled_at)->toBeNull();
});

it('refuses treasury posting if the frozen platform payout account differs from the bank destination', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1'));
    $provider->shouldReceive('checkStatus')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Settled, 'bank-1', new AccountTransferEvidenceData('reserve-1', '111-111-11111-1', '222-222-22222-2', '1234', 1000, 'PHP', 'DIRECT', 0)));
    $service = app(DurableReserveTransfer::class);
    $transfer = $service->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $held = bindReserveForTest(app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id));
    $service->submit($held, $provider);
    $settled = $service->check($held, $provider);
    $binding = $settled->treasury_binding_ciphertext;
    $binding['reserve_payout_account'] = '333-333-33333-3';
    $settled->forceFill(['treasury_binding_ciphertext' => $binding])->save();
    expect(fn () => app(ReserveTransferTreasuryPosting::class)->post($settled))->toThrow(RuntimeException::class, 'binding has changed');
    expect($settled->refresh()->status)->toBe('provider_settled')->and($settled->treasury_posted_at)->toBeNull();
});

it('does not bind an issuance for a suspended account', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $transfer = app(DurableReserveTransfer::class)->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $held = app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id);
    DB::table('x_change_account_lifecycles')->insert([
        'owner_type' => $owner->getMorphClass(), 'owner_id' => (string) $owner->getKey(), 'status' => 'suspended',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $estimator = Mockery::mock(EstimatePayCodeCost::class);
    $estimator->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP'));
    app()->instance(EstimatePayCodeCost::class, $estimator);
    expect(fn () => app(ReserveIssuanceSnapshot::class)->bind($held, $owner, validPayCodePayload(10)))
        ->toThrow(RuntimeException::class, 'account is suspended');
    expect($held->refresh()->issuance_snapshot_fingerprint)->toBeNull();
});

it('rejects a stale accepted price before bank submission', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $transfer = app(DurableReserveTransfer::class)->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $held = app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id);
    $estimator = Mockery::mock(EstimatePayCodeCost::class);
    $estimator->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', commercial_offering_reference: 'current', commercial_offering_version: 2, commercial_offering_snapshot_hash: 'current-hash'));
    app()->instance(EstimatePayCodeCost::class, $estimator);
    $input = validPayCodePayload(10, overrides: ['_pricing' => ['offering_reference' => 'old', 'offering_version' => 1, 'offering_snapshot_hash' => 'old-hash']]);
    expect(fn () => app(ReserveIssuanceSnapshot::class)->bind($held, $owner, $input))
        ->toThrow(CommercialPricingChanged::class);
    expect($held->refresh()->issuance_snapshot_fingerprint)->toBeNull();
});

it('rejects unavailable claim capabilities before bank submission', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $transfer = app(DurableReserveTransfer::class)->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve');
    $held = app(ReserveTransferHold::class)->hold($transfer, $owner, $assignment->provider_account_link_id);
    app()->instance(InstructionCapabilityReadinessRegistry::class,
        new InstructionCapabilityReadinessRegistry([]));
    expect(fn () => app(ReserveIssuanceSnapshot::class)->bind($held, $owner, validPayCodePayload(10)))
        ->toThrow(ValidationException::class);
    expect($held->refresh()->issuance_snapshot_fingerprint)->toBeNull();
});

function postedReserveForIssuance(bool $billable = false, bool $plain = false, bool $pendingManual = false, bool $immediatePilot = false, int $amount = 1000, string $source = '111-111-11111-1', string $destination = '222-222-22222-2', ?string $transactionId = null): array
{
    [$owner, $assignment] = setupReserveHoldFixture($billable ? 10000 : $amount, $source, $destination);
    if (! $billable) {
        config()->set('x-change.commercial.billing.mode', 'informational');
    } else {
        config()->set('x-change.commercial.enabled', true);
        config()->set('x-change.commercial.billing.mode', 'billable');
        provisionTestCommercialOfferings();
    }
    $inventory = app(TreasuryInventoryOperationContract::class);
    $inventory->registerInventory(new TreasuryInventoryData('inventory:netbank:vca-cash', 'cash_at_bank', 'PHP', 0, 'requested', 'test-source-inventory', 'resource:netbank:corporate-vca'));
    $inventory->recognize(new TreasuryInventoryRecognitionData('test-source-recognition', 'inventory:netbank:vca-cash', 'resource:netbank:corporate-vca', $billable ? 10000 : $amount, 'PHP', 'requested', 'test-source-recognition-key', externalReference: 'test-provider-deposit'));
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $transactionId ??= $pendingManual ? '123456789' : 'bank-1';
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, $transactionId));
    if (! $pendingManual) {
        $provider->shouldReceive('checkStatus')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Settled, 'bank-1', new AccountTransferEvidenceData('reserve-1', $source, $destination, '1234', $amount, 'PHP', 'DIRECT', 0)));
    }
    $transfers = app(DurableReserveTransfer::class);
    $held = app(ReserveTransferHold::class)->hold($transfers->prepare(new AccountTransferRequestData('netbank', 'reserve-1', 'stable-key', $source, '1234', $destination, $amount, 'PHP', 'Source', 'Reserve', 'NETBANK'), 'netbank-primary', 'netbank-reserve'), $owner, $assignment->provider_account_link_id);
    if ($pendingManual) {
        $held->forceFill(['manual_return' => true])->save();
    }
    $input = validPayCodePayload(intdiv($amount, 100));
    if ($plain) {
        $input['inputs']['fields'] = [];
    }
    if (! $billable) {
        $estimate = Mockery::mock(EstimatePayCodeCost::class);
        $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 0, customer_charge_minor: 0));
        app()->instance(EstimatePayCodeCost::class, $estimate);
    }
    $bound = app(ReserveIssuanceSnapshot::class)->bind($held, $owner, $input);
    if ($immediatePilot) {
        config()->set([
            'x-change.reserve_transfer.enabled' => true,
            'x-change.reserve_transfer.live_submission_enabled' => false,
            'x-change.reserve_transfer.returns_enabled' => false,
            'x-change.reserve_transfer.manual_return_account_links' => [(string) $bound->bank_account_link_id],
            'x-change.reserve_transfer.immediate_submission' => [
                'enabled' => true,
                'owner_id' => (string) $bound->owner_id,
                'account_link_id' => (string) $bound->bank_account_link_id,
                'source_account' => '111-111-11111-1',
                'destination_account' => '222-222-22222-2',
            ],
            'x-change.reserve_transfer.provider_class' => AccountTransferProvider::class,
        ]);
        app()->instance(AccountTransferProvider::class, $provider);
        (new AdvanceReserveIssuanceJob($bound->id))->handle(app(AdvanceReserveBackedIssuance::class));

        return [$owner, $bound->refresh()];
    }
    $submitted = $transfers->submit($bound, $provider);
    if ($pendingManual) {
        return [$owner, $submitted];
    }

    return [$owner, app(ReserveTransferTreasuryPosting::class)->post($transfers->check($held, $provider))];
}

it('confirms a manual outbound Collect credit and issues the frozen Pay Code exactly once', function (): void {
    [, $pending] = postedReserveForIssuance(pendingManual: true);
    config()->set('x-change.reserve_transfer.manual_return_account_links', [(string) $pending->bank_account_link_id]);
    config()->set('x-change.reserve_transfer.manual_return_operator_ids', ['treasury-fixture']);
    config()->set('x-change.reserve_transfer.live_submission_enabled', false);
    config()->set('x-change.reserve_transfer.returns_enabled', false);
    config()->set('x-change.reserve_transfer.provider_class', AccountTransferDebitVerifier::class);

    $bank = Mockery::mock(AccountTransferDebitVerifier::class);
    $bank->shouldReceive('providerCode')->andReturn('netbank');
    $bank->shouldNotReceive('submit');
    $bank->shouldReceive('verifySettledDebit')->twice()->with(Mockery::on(
        fn (AccountTransferRequestData $request): bool => $request->reference === $pending->reference
            && $request->sourceAccountNumber === '111-111-11111-1'
            && $request->destinationAccountNumber === '222-222-22222-2'
            && $request->amountMinor === 1000,
    ), '123456789')->andReturn(false, true);
    app()->instance(AccountTransferDebitVerifier::class, $bank);

    $action = app(ConfirmManualOutboundReserve::class);
    expect(fn () => $action->confirm($pending->reference, '123456789', 'unauthorized'))->toThrow(RuntimeException::class, 'authorized Treasury operator')
        ->and(fn () => $action->confirm($pending->reference, '987654321', 'treasury-fixture'))->toThrow(RuntimeException::class, 'unavailable')
        ->and(fn () => $action->confirm($pending->reference, '123456789', 'treasury-fixture'))->toThrow(RuntimeException::class, 'source debit')
        ->and($pending->refresh()->status)->toBe('pending')
        ->and($pending->voucher_id)->toBeNull();

    $args = ['reserve' => $pending->reference, 'transaction' => '123456789', '--operator' => 'treasury-fixture'];
    $this->artisan('xchange:reserve:confirm-manual-outbound', $args)->assertExitCode(2);
    $this->artisan('xchange:reserve:confirm-manual-outbound', [...$args, '--confirm-collect' => true])->assertExitCode(0);
    $voucherId = $pending->refresh()->voucher_id;
    $voucher = $action->confirm($pending->reference, '123456789', 'treasury-fixture');

    expect($pending->status)->toBe('issued')
        ->and($voucherId)->not->toBeNull()
        ->and($voucher->id)->toBe($voucherId)
        ->and(data_get($voucher->metadata, 'treasury.pay_code_reservation.amount_minor'))->toBe(1000)
        ->and(app(VoucherBankSourceSnapshot::class)->forVoucher($voucher)['account_number'])->toBe('222-222-22222-2')
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.manual_outbound_confirmed')->count())->toBe(1)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.treasury_posted')->count())->toBe(1)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.pay_code_issued')->count())->toBe(1);
});

it('issues exactly one Pay Code from a posted reserve using the real issuance service', function (): void {
    [$owner, $posted] = postedReserveForIssuance();
    $action = app(IssueReserveBackedPayCode::class);
    $voucher = $action->issue($posted, $owner);
    expect($action->issue($posted, $owner)->id)->toBe($voucher->id);
    expect($posted->refresh()->status)->toBe('issued')->and($posted->voucher_id)->toBe($voucher->id);
    expect(data_get($voucher->metadata, 'treasury.pay_code_reservation.connection_reference'))->toBe('netbank-reserve')
        ->and(data_get($voucher->metadata, 'treasury.pay_code_reservation.amount_minor'))->toBe(1000);
    $source = app(VoucherBankSourceSnapshot::class)->forVoucher($voucher);
    expect($source['account_number'])->toBe('222-222-22222-2')->and($source['customer_id'])->toBe('9876');
    expect(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(0);
});

it('returns cancelled dedicated-account escrow to its frozen originating account exactly once', function (): void {
    config()->set('x-change.reserve_transfer.returns_enabled', false);
    [$owner, $posted] = postedReserveForIssuance();
    $voucher = app(IssueReserveBackedPayCode::class)->issue($posted, $owner);
    config()->set('payment-gateway.netbank.funding.corporate_account_name', 'Platform Reserve');
    config()->set('x-change.reserve_transfer.destination_bank_code', 'NETBANK');
    $request = app(BuildReserveReturnRequest::class)->build($posted->refresh(), 'cancelled')['request'];

    expect($request->sourceAccountNumber)->toBe('222-222-22222-2')
        ->and($request->sourceCustomerId)->toBe('9876')
        ->and($request->destinationAccountNumber)->toBe('111-111-11111-1')
        ->and($request->amountMinor)->toBe(1000)
        ->and($request->reference)->toStartWith('rrn-')
        ->and(mb_strlen($request->idempotencyKey))->toBeLessThanOrEqual(36);

    app(ReleasePayCodeTerminalReserve::class)->handle($voucher, 'cancelled');
    $return = app(PrepareReserveReturn::class)->prepare($voucher->fresh(), 'cancelled');
    expect($return)->not->toBeNull()->and($return->transfer_kind)->toBe('return')->and($return->status)->toBe('held');

    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->with(Mockery::on(
        fn (AccountTransferRequestData $submitted): bool => $submitted->reference === $return->reference
            && $submitted->sourceAccountNumber === '222-222-22222-2'
            && $submitted->destinationAccountNumber === '111-111-11111-1',
    ))->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-return-1'));
    $provider->shouldReceive('checkStatus')->once()->with('bank-return-1')->andReturn(
        new AccountTransferResultData(
            AccountTransferStatus::Settled,
            'bank-return-1',
            new AccountTransferEvidenceData(
                $return->reference,
                '222-222-22222-2',
                '111-111-11111-1',
                '9876',
                1000,
                'PHP',
                'DIRECT',
                0,
            ),
        ),
    );
    $transfers = app(DurableReserveTransfer::class);
    $pending = $transfers->submit($return, $provider);
    $settled = $transfers->check($pending, $provider);
    $returned = app(ReserveReturnTreasuryPosting::class)->post($settled);

    expect($returned->status)->toBe('returned')
        ->and(app(PrepareReserveReturn::class)->prepare($voucher->fresh(), 'cancelled')->id)->toBe($returned->id)
        ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(1000)
        ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-reserve', 'PHP'))->toBe(0)
        ->and(TreasuryInventory::query()->where('inventory_reference', 'inventory:netbank:vca-cash')->value('balance_minor'))->toBe(1000)
        ->and(TreasuryInventory::query()->where('inventory_reference', 'inventory:reserve')->value('balance_minor'))->toBe(0);
});

it('holds a terminal manual return and restores verified funds exactly once', function (string $terminalReason): void {
    Queue::fake();
    config()->set('x-change.reserve_transfer.returns_enabled', false);
    config()->set('x-change.reserve_transfer.manual_return_operator_ids', ['treasury-fixture']);
    [$owner, $posted] = postedReserveForIssuance();
    $voucher = app(IssueReserveBackedPayCode::class)->issue($posted, $owner);
    if ($terminalReason === 'expired') {
        $posted->refresh()->forceFill(['manual_return' => true])->save();
    } else {
        config()->set('x-change.reserve_transfer.manual_return_account_links', [(string) $posted->bank_account_link_id]);
    }
    config()->set('payment-gateway.netbank.funding.corporate_account_name', 'Platform Reserve');
    config()->set('x-change.reserve_transfer.destination_bank_code', 'NETBANK');
    if ($terminalReason === 'expired') {
        $voucher->forceFill(['expires_at' => now()->subMinute()])->save();
    }
    $lifecycle = app(VoucherLifecycleService::class);
    $outcome = $terminalReason === 'expired' ? $lifecycle->expire($voucher->code) : $lifecycle->cancel($voucher->code);

    $return = ReserveTransfer::query()->where('origin_reserve_transfer_id', $posted->id)->sole();
    $balances = app(TreasuryAccountBalanceReadModel::class);
    expect($outcome['status'])->toBe($terminalReason)
        ->and($outcome['messages'][0])->toContain('awaiting operator confirmation')
        ->and($return->manual_return)->toBeTrue()
        ->and($return->status)->toBe('held')
        ->and($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(0)
        ->and($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-reserve', 'PHP'))->toBe(0);
    Queue::assertNotPushed(PrepareReserveReturnJob::class);

    $bank = Mockery::mock(AccountTransferDebitVerifier::class);
    $bank->shouldReceive('providerCode')->andReturn('netbank');
    $bank->shouldReceive('verifySettledDebit')->twice()->with(Mockery::on(
        fn (AccountTransferRequestData $request): bool => $request->reference === $return->reference
            && $request->sourceAccountNumber === '222-222-22222-2'
            && $request->destinationAccountNumber === '111-111-11111-1'
            && $request->amountMinor === 1000,
    ), '123456789')->andReturn(false, true);
    $bank->shouldNotReceive('submit');
    app()->instance(AccountTransferDebitVerifier::class, $bank);
    config()->set('x-change.reserve_transfer.provider_class', AccountTransferDebitVerifier::class);
    $action = app(ConfirmManualReserveReturn::class);

    expect(fn () => $action->confirm($return->reference, '123456789', 'unauthorized'))->toThrow(RuntimeException::class, 'authorized Treasury operator')
        ->and(fn () => $action->confirm($return->reference, '123456789', 'treasury-fixture'))->toThrow(RuntimeException::class, 'source debit')
        ->and($return->refresh()->status)->toBe('held');
    $args = ['return' => $return->reference, 'transaction' => '123456789', '--operator' => 'treasury-fixture'];
    $this->artisan('xchange:reserve:confirm-manual-return', [
        'return' => $return->reference, '--operator' => 'treasury-fixture',
    ])->expectsOutputToContain('Awaiting operator confirmation')->assertExitCode(0);
    $this->artisan('xchange:reserve:confirm-manual-return', $args)->assertExitCode(2);
    $this->artisan('xchange:reserve:confirm-manual-return', [...$args, '--confirm-collect' => true])->assertExitCode(0);
    $this->artisan('xchange:reserve:confirm-manual-return', [...$args, '--confirm-collect' => true])->assertExitCode(0);

    $replayed = $terminalReason === 'expired' ? $lifecycle->expire($voucher->code) : $lifecycle->cancel($voucher->code);
    expect($replayed['messages'][0])->toContain('returned to the originating Client Funds');
    expect($return->refresh()->status)->toBe('returned')
        ->and($return->provider_transaction_id)->toBe('123456789')
        ->and($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(1000)
        ->and($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-reserve', 'PHP'))->toBe(0)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.manual_return_confirmed')->count())->toBe(1)
        ->and(TreasuryInventory::query()->where('inventory_reference', 'inventory:netbank:vca-cash')->value('balance_minor'))->toBe(1000)
        ->and(TreasuryInventory::query()->where('inventory_reference', 'inventory:reserve')->value('balance_minor'))->toBe(0);
})->with(['cancelled', 'expired']);

it('queues a terminal return only for a reserve-backed Pay Code when the feature is enabled', function (): void {
    Queue::fake();
    config()->set('x-change.reserve_transfer.returns_enabled', true);
    [$owner, $posted] = postedReserveForIssuance();
    $voucher = app(IssueReserveBackedPayCode::class)->issue($posted, $owner);

    app(ReleasePayCodeTerminalReserve::class)->handle($voucher, 'cancelled');

    Queue::assertPushed(PrepareReserveReturnJob::class, fn (PrepareReserveReturnJob $job): bool => $job->voucherId === $voucher->id
        && $job->terminalReason === 'cancelled');
});

it('rolls back issuance and the wallet projection if the issuance journal fails', function (): void {
    [$owner, $posted] = postedReserveForIssuance();
    $wallet = app(WalletAccessContract::class)->resolveForUser($owner);
    $walletBefore = (int) app(WalletAccessContract::class)->getBalance($wallet);
    $voucherCount = Voucher::query()->count();
    $journal = Mockery::mock(ExecutionJournalRecorder::class);
    $journal->shouldReceive('record')->once()->andThrow(new RuntimeException('Journal unavailable.'));
    app()->instance(ExecutionJournalRecorder::class, $journal);
    expect(fn () => app(IssueReserveBackedPayCode::class)->issue($posted, $owner))
        ->toThrow(RuntimeException::class, 'Journal unavailable.');
    expect($posted->refresh()->status)->toBe('treasury_posted')->and($posted->voucher_id)->toBeNull()
        ->and(Voucher::query()->count())->toBe($voucherCount);
    expect((int) app(WalletAccessContract::class)->getBalance($wallet->fresh()))->toBe($walletBefore);
});

it('does not issue another account owner\'s reserve', function (): void {
    [$owner, $posted] = postedReserveForIssuance();
    $other = actingAsTestUser(0);
    expect(fn () => app(IssueReserveBackedPayCode::class)->issue($posted, $other))
        ->toThrow(RuntimeException::class, 'belongs to another account');
    expect($posted->refresh()->status)->toBe('treasury_posted');
});

it('posts the held issuance fee through the real commercial service', function (): void {
    [$owner, $posted] = postedReserveForIssuance(billable: true);
    expect($posted->fee_minor)->toBeGreaterThan(0);
    $voucher = app(IssueReserveBackedPayCode::class)->issue($posted, $owner);
    $sale = CommercialSale::query()->where('acceptance_event_reference', 'pay-code-issued:voucher:'.$voucher->id)->sole();
    expect($sale->status)->toBe('posted')->and($sale->total_price_minor)->toBe($posted->fee_minor);
    expect(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))
        ->toBe(10000 - 1000 - $posted->fee_minor);
});

it('rolls back Pay Code issuance and the fee release if commercial posting fails', function (): void {
    [$owner, $posted] = postedReserveForIssuance(billable: true);
    $voucherCount = Voucher::query()->count();
    $before = app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP');
    $sale = Mockery::mock(PayCodeCommercialSaleService::class);
    $sale->shouldReceive('post')->once()->andThrow(new RuntimeException('Commercial posting unavailable.'));
    app()->instance(PayCodeCommercialSaleService::class, $sale);
    expect(fn () => app(IssueReserveBackedPayCode::class)->issue($posted, $owner))
        ->toThrow(RuntimeException::class, 'Commercial posting unavailable.');
    expect($posted->refresh()->status)->toBe('treasury_posted')->and($posted->voucher_id)->toBeNull()
        ->and(Voucher::query()->count())->toBe($voucherCount)
        ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe($before);
});

it('uses the frozen platform source when the reserve-backed Pay Code is claimed', function (): void {
    config()->set('x-change.provider_runtime.default_provider', 'netbank');
    config()->set('x-change.provider_runtime.providers.netbank.enabled', true);
    config()->set('omnipay.gateways.netbank.options.rails.INSTAPAY', ['enabled' => true, 'min_amount' => 1, 'max_amount' => 5000000, 'fee' => 0]);
    [$owner, $posted] = postedReserveForIssuance(plain: true);
    config()->set('omnipay.gateways.netbank.options.sourceAccountNumber', '999-999-99999-9');
    config()->set('omnipay.gateways.netbank.options.senderCustomerId', 'different');
    $voucher = app(IssueReserveBackedPayCode::class)->issue($posted, $owner);
    $provider = fakePayoutProvider()->willReturnSuccessfulResult(transactionId: 'RESERVE-PAYOUT-1', provider: 'netbank');
    $result = app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09173011987', 'recipient_country' => 'PH',
        'bank_account' => ['bank_code' => 'GXCHPHM2XXX', 'account_number' => '09173011987'],
        '_meta' => ['idempotency_key' => 'reserve-claim-1'],
    ]);
    expect($result->status)->toBe('succeeded')
        ->and($provider->lastRequest?->source_account?->account_number)->toBe('222-222-22222-2')
        ->and($provider->lastRequest?->source_account?->customer_id)->toBe('9876');
    expect(TreasuryInventory::query()->where('inventory_reference', 'inventory:reserve')->value('balance_minor'))->toBe(0);
    expect(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.pay_code_issued')->count())->toBe(1)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'pay_code.disbursement.settled')->count())->toBe(1);
});

it('refuses reserve-backed issuance inside an existing transaction', function (): void {
    [$owner, $posted] = postedReserveForIssuance();
    DB::transaction(function () use ($posted, $owner): void {
        expect(fn () => app(IssueReserveBackedPayCode::class)->issue($posted, $owner))
            ->toThrow(RuntimeException::class, 'must own its database transaction');
    });
    expect($posted->refresh()->status)->toBe('treasury_posted');
});

it('leaves another owner client funds unchanged during reserve-backed issuance', function (): void {
    [$owner, $posted] = postedReserveForIssuance();
    $other = actingAsTestUser(0);
    fundTestUserClientFunds($other, 700);
    $balances = app(TreasuryAccountBalanceReadModel::class);
    expect($balances->connectionBalanceMinor($other, 'netbank', 'netbank-primary', 'PHP'))->toBe(700);
    app(IssueReserveBackedPayCode::class)->issue($posted, $owner);
    expect($balances->connectionBalanceMinor($other, 'netbank', 'netbank-primary', 'PHP'))->toBe(700);
});

it('settles fixture funding and carries it through reserve, issuance and claim exactly once', function (bool $partner): void {
    config()->set('x-change.provider_runtime.default_provider', 'netbank');
    config()->set('x-change.provider_runtime.providers.netbank.enabled', true);
    config()->set('omnipay.gateways.netbank.options.rails.INSTAPAY', ['enabled' => true, 'min_amount' => 1, 'max_amount' => 5000000, 'fee' => 0]);
    [$owner, $assignment] = setupReserveHoldFixture(0);
    config()->set('x-change.commercial.enabled', true);
    config()->set('x-change.commercial.billing.mode', 'informational');
    $wallet = $owner->wallet()->where('slug', 'platform')->firstOrFail();
    $address = '543217654321';
    $observation = ProviderFundingObservation::query()->create([
        'observation_key' => hash('sha256', 'lifecycle-funding'), 'provider_code' => 'netbank',
        'provider_transaction_id' => 'lifecycle-funding', 'provider_operation_id' => 'lifecycle-operation', 'request_id' => 'lifecycle-request',
        'funding_address' => $address, 'provider_account_reference' => 'fixture-personal',
        'gross_amount_minor' => 1500, 'fee_amount_minor' => 0, 'net_amount_minor' => 1500, 'currency' => 'PHP',
        'provider_status' => 'settled', 'occurred_at' => now()->subMinute(), 'settled_at' => now(),
        'verification_source' => 'fixture', 'payload_hash' => hash('sha256', 'lifecycle-evidence'),
        'metadata' => ['destination_verified' => true, 'exact_vca_verified' => true],
    ]);
    $snapshot = [
        'provider' => 'netbank', 'mode' => 'dedicated', 'bankAccountNumber' => '111-111-11111-1', 'routingAlias' => '54321',
        'fingerprint' => hash('sha256', 'fixture-destination'), 'metadata' => [
            'assigned_bank_account_link_id' => $assignment->provider_account_link_id,
            'treasury_connection_reference' => 'netbank-primary', 'treasury_inventory_reference' => 'inventory:netbank:vca-cash',
            'treasury_resource_reference' => 'resource:netbank:corporate-vca',
        ],
    ];
    $intent = FundingIntent::query()->create([
        'account_reference' => 'wallet:'.$wallet->uuid, 'provider_code' => 'netbank', 'expected_amount_minor' => 1500,
        'currency' => 'PHP', 'status' => FundingIntentStatus::Verified, 'version' => 4,
        'idempotency_key_hash' => hash('sha256', 'lifecycle-funding-key'), 'idempotency_fingerprint' => hash('sha256', 'lifecycle-fingerprint'),
        'created_by_type' => 'test', 'created_by_id' => 'operator', 'provider_reference' => 'lifecycle-vca',
        'provider_request_id' => 'lifecycle-request', 'funding_address_ciphertext' => $address, 'funding_address_hash' => hash('sha256', $address),
        'matched_observation_id' => $observation->id, 'provider_transaction_id' => 'lifecycle-funding',
        'destination_snapshot_ciphertext' => $snapshot, 'instructions_created_at' => now()->subMinutes(2),
        'evidence_received_at' => now()->subMinute(), 'verified_at' => now(), 'expires_at' => now()->addMinutes(30), 'metadata' => ['source' => 'test'],
    ]);
    $settler = app(SettleVerifiedFundingIntent::class);
    $settledFunding = $settler->handle($intent);
    expect($settler->handle($intent->refresh())->id)->toBe($settledFunding->id);
    $balances = app(TreasuryAccountBalanceReadModel::class);
    expect($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(1500);
    config()->set('payment-gateway.netbank.funding.corporate_account_name', 'Platform Reserve');
    config()->set('x-change.reserve_transfer.destination_bank_code', 'NETBANK');
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 0, customer_charge_minor: 0));
    app()->instance(EstimatePayCodeCost::class, $estimate);
    $input = validPayCodePayload(10);
    $input['inputs']['fields'] = [];
    Http::preventStrayRequests();
    Queue::fake();
    config()->set('x-change.reserve_transfer.enabled', true);
    FundingDestinationPreference::query()->create([
        'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->id, 'provider_code' => 'netbank',
        'mode' => 'dedicated', 'provider_account_link_id' => $assignment->provider_account_link_id,
    ]);
    if ($partner) {
        $scopes = ['pay-codes:issue', 'pay-codes:read'];
        $credential = app(CreatePartnerApiClient::class)->handle(name: 'Escrow fixture', issuer: $owner, scopes: $scopes, mandate: ['unbound_pay_codes' => true]);
        Passport::actingAsClient(Client::query()->findOrFail($credential->client_id), $scopes);
        $input['external_reference'] = 'escrow-test';
        $url = '/api/partner/v1/pay-codes';
        $headers = ['Idempotency-Key' => 'partner-escrow-test'];
        $response = $this->postJson($url, $input, $headers)->assertStatus(202);
        $this->postJson($url, $input, $headers)->assertStatus(202)->assertJsonPath('data.reserve_reference', $response->json('data.reserve_reference'));
        $this->getJson($response->json('data.status_url'))->assertOk()->assertJsonPath('data.status', 'held');
        $other = app(CreatePartnerApiClient::class)->handle(name: 'Independent fixture client', issuer: $owner, scopes: $scopes);
        Passport::actingAsClient(Client::query()->findOrFail($other->client_id), $scopes);
        $this->getJson($response->json('data.status_url'))->assertNotFound();
        Passport::actingAsClient(Client::query()->findOrFail($credential->client_id), $scopes);
        $changed = $input;
        $changed['cash']['amount'] = 9;
        $this->postJson($url, $changed, $headers)->assertConflict();
        $bound = ReserveTransfer::query()->sole();
    } else {
        $bound = app(IssuanceEscrowStrategies::class)->forIssuer($owner, $input)->issue($owner, $input, 'lifecycle-issuance');
    }
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1'));
    $provider->shouldReceive('checkStatus')->twice()->andReturn(
        new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1'),
        new AccountTransferResultData(AccountTransferStatus::Settled, 'bank-1', new AccountTransferEvidenceData($bound->reference, '111-111-11111-1', '222-222-22222-2', '1234', 1000, 'PHP', 'DIRECT', 0)),
    );
    app()->instance(get_class($provider), $provider);
    config()->set('x-change.reserve_transfer.provider_class', get_class($provider));
    config()->set('x-change.reserve_transfer.enabled', true);
    config()->set('x-change.reserve_transfer.live_submission_enabled', true);
    $job = new AdvanceReserveIssuanceJob($bound->id);
    $advance = app(AdvanceReserveBackedIssuance::class);
    $job->handle($advance);
    expect($bound->refresh()->status)->toBe('pending');
    $job->handle($advance);
    expect($bound->refresh()->status)->toBe('pending');
    $this->travel(10)->seconds();
    $job->handle($advance);
    $completed = $bound->refresh();
    expect($completed->status)->toBe('issued');
    $voucher = Voucher::query()->findOrFail($completed->voucher_id);
    $job->handle($advance);
    expect($bound->refresh()->voucher_id)->toBe($voucher->id);
    if ($partner) {
        $this->postJson($url, $input, $headers)->assertOk()->assertJsonPath('data.code', $voucher->code);
        expect(DB::table('x_change_partner_issuance_reservations')->where('status', 'completed')->count())->toBe(1);
        expect(DB::table('x_change_partner_api_pay_code_references')->where('voucher_id', $voucher->getKey())->count())->toBe(1);
    }
    $payout = fakePayoutProvider()->willReturnSuccessfulResult(transactionId: 'lifecycle-payout', provider: 'netbank');
    $result = app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09173011987', 'recipient_country' => 'PH',
        'bank_account' => ['bank_code' => 'GXCHPHM2XXX', 'account_number' => '09173011987'],
        '_meta' => ['idempotency_key' => 'lifecycle-claim'],
    ]);
    expect($result->status)->toBe('succeeded')->and($payout->lastRequest?->source_account?->account_number)->toBe('222-222-22222-2')
        ->and($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(500)
        ->and(TreasuryInventory::query()->where('inventory_reference', 'inventory:netbank:vca-cash')->value('balance_minor'))->toBe(500)
        ->and(TreasuryInventory::query()->where('inventory_reference', 'inventory:reserve')->value('balance_minor'))->toBe(0);
})->with(['account issuance' => false, 'Partner API' => true]);

it('does not resubmit an uncertain transfer during advancement', function (): void {
    $transfers = app(DurableReserveTransfer::class);
    $transfer = bindReserveForTest(readyReserveTransfer($transfers));
    $owner = $transfer->owner;
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Uncertain));
    $provider->shouldNotReceive('checkStatus');
    $advance = app(AdvanceReserveBackedIssuance::class);
    expect($advance->advance($transfer, $owner, $provider)->status)->toBe('uncertain')
        ->and($advance->advance($transfer, $owner, $provider)->status)->toBe('uncertain');
});

it('returns an issued transfer on a stale treasury posting retry', function (): void {
    [$owner, $posted] = postedReserveForIssuance();
    $stale = $posted->fresh();
    $voucher = app(IssueReserveBackedPayCode::class)->issue($posted, $owner);
    $replayed = app(ReserveTransferTreasuryPosting::class)->post($stale);
    expect($replayed->status)->toBe('issued')->and($replayed->voucher_id)->toBe($voucher->id);
});

it('reconciles a pending reserve-backed claim without paying twice', function (): void {
    config()->set('x-change.provider_runtime.default_provider', 'netbank');
    config()->set('x-change.provider_runtime.providers.netbank.enabled', true);
    config()->set('omnipay.gateways.netbank.options.rails.INSTAPAY', ['enabled' => true, 'min_amount' => 1, 'max_amount' => 5000000, 'fee' => 0]);
    [$owner, $posted] = postedReserveForIssuance(plain: true);
    $voucher = app(IssueReserveBackedPayCode::class)->issue($posted, $owner);
    $provider = fakePayoutProvider()->willReturnPendingResult(transactionId: 'reserve-pending', provider: 'netbank')
        ->willResolveCheckStatusAsSuccessful(transactionId: 'reserve-pending', provider: 'netbank');
    $result = app(SubmitPayCodeClaim::class)->handle($voucher, [
        'mobile' => '09173011987', 'recipient_country' => 'PH',
        'bank_account' => ['bank_code' => 'GXCHPHM2XXX', 'account_number' => '09173011987'],
        '_meta' => ['idempotency_key' => 'reserve-pending-claim'],
    ]);
    expect($result->status)->toBe('pending_review')
        ->and(TreasuryInventory::query()->where('inventory_reference', 'inventory:reserve')->value('balance_minor'))->toBe(1000);
    $this->artisan('xchange:reconcile:pending', ['--json' => true])->assertSuccessful();
    $this->artisan('xchange:reconcile:pending', ['--json' => true])->assertSuccessful();
    expect(data_get($voucher->refresh()->metadata, 'treasury.pay_code_reservation.status'))->toBe('settled')
        ->and(TreasuryInventory::query()->where('inventory_reference', 'inventory:reserve')->value('balance_minor'))->toBe(0)
        ->and($provider->disburseCallCount)->toBe(1)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'pay_code.disbursement.settled')->where('subject_id', (string) $voucher->id)->count())->toBe(1);
});

it('never submits a bank transfer inside an enclosing transaction', function (): void {
    $transfers = app(DurableReserveTransfer::class);
    $held = bindReserveForTest(readyReserveTransfer($transfers));
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldNotReceive('submit');
    DB::transaction(function () use ($transfers, $held, $provider): void {
        expect(fn () => $transfers->submit($held, $provider))->toThrow(RuntimeException::class, 'must own its database transaction');
    });
    expect($held->refresh()->status)->toBe('held')->and($held->submitted_at)->toBeNull();
});

it('atomically prepares the held transfer and issuance and replays it once', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 0, customer_charge_minor: 0));
    app()->instance(EstimatePayCodeCost::class, $estimate);
    $prepare = app(PrepareReserveBackedIssuance::class);
    $transfer = $prepare->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve', $owner, $assignment->provider_account_link_id, validPayCodePayload(10));
    $replayed = $prepare->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve', $owner, $assignment->provider_account_link_id, validPayCodePayload(10));
    expect($transfer->status)->toBe('held')->and($transfer->issuance_snapshot_fingerprint)->not->toBeNull()
        ->and($replayed->id)->toBe($transfer->id)->and(ReserveTransfer::query()->count())->toBe(1);
});

it('rolls back a newly prepared transfer and principal hold when issuance instructions fail', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $prepare = app(PrepareReserveBackedIssuance::class);
    expect(fn () => $prepare->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve', $owner, $assignment->provider_account_link_id, validPayCodePayload(11)))
        ->toThrow(RuntimeException::class, 'issuance does not match');
    expect(ReserveTransfer::query()->count())->toBe(0);
    expect(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(1000);
});

it('rolls back the principal hold if the selected account cannot cover the issuance fee', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 5, customer_charge_minor: 500));
    app()->instance(EstimatePayCodeCost::class, $estimate);
    $prepare = app(PrepareReserveBackedIssuance::class);
    expect(fn () => $prepare->prepare(reserveRequest(), 'netbank-primary', 'netbank-reserve', $owner, $assignment->provider_account_link_id, validPayCodePayload(10)))
        ->toThrow(BalanceIsEmpty::class);
    expect(ReserveTransfer::query()->count())->toBe(0)
        ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(1000);
});

it('marks an interrupted submission uncertain without repeating the transfer', function (): void {
    $service = app(DurableReserveTransfer::class);
    $transfer = bindReserveForTest(readyReserveTransfer($service));
    $transfer->forceFill(['status' => 'submitting', 'submitted_at' => now()->subMinutes(11)])->save();
    $result = $service->markInterruptedUncertain($transfer);
    expect($result->status)->toBe('uncertain')
        ->and($service->markInterruptedUncertain($transfer)->status)->toBe('uncertain')
        ->and($result->hold_operation_reference)->not->toBeNull()
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.submission_uncertain')->count())->toBe(1);
});

it('does not mark a recent submission uncertain while it may still be in progress', function (): void {
    $service = app(DurableReserveTransfer::class);
    $transfer = bindReserveForTest(readyReserveTransfer($service));
    $transfer->forceFill(['status' => 'submitting', 'submitted_at' => now()])->save();
    expect(fn () => $service->markInterruptedUncertain($transfer))->toThrow(RuntimeException::class, 'may still be in progress');
    expect($transfer->refresh()->status)->toBe('submitting');
});

it('allows only the transfer owner to recover an interrupted submission', function (): void {
    $service = app(DurableReserveTransfer::class);
    $transfer = bindReserveForTest(readyReserveTransfer($service));
    $owner = $transfer->owner;
    $other = actingAsTestUser(0);
    $transfer->forceFill(['status' => 'submitting', 'submitted_at' => now()->subMinutes(11)])->save();
    $advance = app(AdvanceReserveBackedIssuance::class);
    expect(fn () => $advance->recoverInterrupted($transfer, $other))->toThrow(RuntimeException::class, 'unavailable');
    expect($transfer->refresh()->status)->toBe('submitting')
        ->and($advance->recoverInterrupted($transfer, $owner)->status)->toBe('uncertain');
});

it('keeps the interrupted submission unchanged when its recovery journal fails', function (): void {
    $service = app(DurableReserveTransfer::class);
    $transfer = bindReserveForTest(readyReserveTransfer($service));
    $transfer->forceFill(['status' => 'submitting', 'submitted_at' => now()->subMinutes(11)])->save();
    $recorder = Mockery::mock(ExecutionJournalRecorder::class);
    $recorder->shouldReceive('record')->once()->andThrow(new RuntimeException('Journal unavailable.'));
    app()->instance(ExecutionJournalRecorder::class, $recorder);
    expect(fn () => $service->markInterruptedUncertain($transfer))->toThrow(RuntimeException::class, 'Journal unavailable.');
    expect($transfer->refresh()->status)->toBe('submitting');
});

it('exposes only safe reserve issuance status to its owner', function (): void {
    $transfer = bindReserveForTest(readyReserveTransfer(app(DurableReserveTransfer::class)));
    $response = $this->getJson(route('x-change.cockpit.quick-generate.reserve-issuances.show', ['reference' => $transfer->reference]));
    $response->assertOk()->assertJsonPath('status', 'processing')->assertJsonPath('amount_minor', 1000)
        ->assertJsonPath('pay_code', null)->assertHeader('Cache-Control', 'no-store, private');
    expect($response->getContent())->not->toContain('stable-key')->not->toContain('111-111-11111-1');
    actingAsTestUser(0);
    $this->getJson(route('x-change.cockpit.quick-generate.reserve-issuances.show', ['reference' => $transfer->reference]))->assertNotFound();
});

it('shows review instead of claiming issuance for uncertain or inconsistent transfers', function (): void {
    $transfer = bindReserveForTest(readyReserveTransfer(app(DurableReserveTransfer::class)));
    $url = route('x-change.cockpit.quick-generate.reserve-issuances.show', ['reference' => $transfer->reference]);
    $transfer->forceFill(['status' => 'uncertain'])->save();
    $this->getJson($url)->assertOk()->assertJsonPath('status', 'needs_review')->assertJsonPath('pay_code', null);
    $transfer->forceFill(['status' => 'issued', 'voucher_id' => null])->save();
    $this->getJson($url)->assertOk()->assertJsonPath('status', 'needs_review')->assertJsonPath('pay_code', null);
});

it('shows the issued Pay Code after reserve-backed issuance completes', function (): void {
    [$owner, $posted] = postedReserveForIssuance();
    $voucher = app(IssueReserveBackedPayCode::class)->issue($posted, $owner);
    $this->getJson(route('x-change.cockpit.quick-generate.reserve-issuances.show', ['reference' => $posted->reference]))
        ->assertOk()->assertJsonPath('status', 'issued')->assertJsonPath('pay_code', $voucher->code)
        ->assertJsonPath('voucher.code', $voucher->code)
        ->assertJsonPath('voucher.amount', 10)
        ->assertJsonPath('voucher.currency', 'PHP')
        ->assertJsonPath('voucher.claim_url', route('x-change.claim.show', ['code' => $voucher->code]))
        ->assertJsonStructure(['voucher' => ['stamp_provider', 'stamp_presentation', 'claim_qr', 'qr_artifacts', 'share_card_url']]);
});

it('records a late provider response for the same interrupted attempt without resending', function (): void {
    $service = app(DurableReserveTransfer::class);
    $transfer = bindReserveForTest(readyReserveTransfer($service));
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturnUsing(function () use ($service, $transfer): AccountTransferResultData {
        $this->travel(11)->minutes();
        expect($service->markInterruptedUncertain($transfer)->status)->toBe('uncertain');

        return new AccountTransferResultData(AccountTransferStatus::Pending, 'late-bank-reference');
    });
    $result = $service->submit($transfer, $provider);
    expect($result->status)->toBe('pending')->and($result->provider_transaction_id)->toBe('late-bank-reference');
});

it('does not apply an old provider response to a newer submission attempt', function (): void {
    $service = app(DurableReserveTransfer::class);
    $transfer = bindReserveForTest(readyReserveTransfer($service));
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturnUsing(function () use ($transfer): AccountTransferResultData {
        $transfer->fresh()->forceFill(['status' => 'submitting', 'submitted_at' => now()->addMinute()])->save();

        return new AccountTransferResultData(AccountTransferStatus::Pending, 'old-bank-reference');
    });
    $result = $service->submit($transfer, $provider);
    expect($result->status)->toBe('submitting')->and($result->provider_transaction_id)->toBeNull();
});

it('builds a stable reserve request from the selected account and platform configuration', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    config()->set('payment-gateway.netbank.funding.corporate_account_name', 'Platform Reserve');
    config()->set('x-change.reserve_transfer.destination_bank_code', 'NETBANK');
    $builder = app(BuildReserveTransferRequest::class);
    $built = $builder->build($owner, $assignment->provider_account_link_id, 1000, 'PHP', 'issuance-key');
    $again = $builder->build($owner, $assignment->provider_account_link_id, 1000, 'PHP', 'issuance-key');
    expect($built['request']->toArray())->toBe($again['request']->toArray())
        ->and(strlen($built['request']->idempotencyKey))->toBe(36)
        ->and($builder->build($owner, $assignment->provider_account_link_id, 1000, 'PHP', 'other-issuance-key')['request']->idempotencyKey)->not->toBe($built['request']->idempotencyKey)
        ->and($built['request']->sourceAccountNumber)->toBe('111-111-11111-1')
        ->and($built['request']->sourceCustomerId)->toBe('1234')
        ->and($built['request']->destinationAccountNumber)->toBe('222-222-22222-2')
        ->and($built['request']->destinationName)->toBe('Platform Reserve')
        ->and($built['source_connection'])->toBe('netbank-primary')
        ->and($built['reserve_connection'])->toBe('netbank-reserve');
});

it('refuses a reserve request when platform routing details are missing', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    config()->set('x-change.reserve_transfer.destination_bank_code', null);
    expect(fn () => app(BuildReserveTransferRequest::class)->build($owner, $assignment->provider_account_link_id, 1000, 'PHP', 'issuance-key'))
        ->toThrow(RuntimeException::class, 'details are incomplete');
    expect(ReserveTransfer::query()->count())->toBe(0);
});

it('refuses to build a reserve request for a different account owner', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    $other = actingAsTestUser(0);
    expect(fn () => app(BuildReserveTransferRequest::class)->build($other, $assignment->provider_account_link_id, 1000, 'PHP', 'issuance-key'))
        ->toThrow(FundingDestinationUnavailable::class);
});

it('prepares one frozen issuance from the selected bank account without contacting the bank', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    config()->set('payment-gateway.netbank.funding.corporate_account_name', 'Platform Reserve');
    config()->set('x-change.reserve_transfer.destination_bank_code', 'NETBANK');
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 0, customer_charge_minor: 0));
    app()->instance(EstimatePayCodeCost::class, $estimate);
    $prepare = app(PrepareReserveBackedIssuance::class);
    $transfer = $prepare->prepareSelected($owner, $assignment->provider_account_link_id, 1000, 'PHP', 'issuance-key', validPayCodePayload(10));
    $again = $prepare->prepareSelected($owner, $assignment->provider_account_link_id, 1000, 'PHP', 'issuance-key', validPayCodePayload(10));
    expect($transfer->status)->toBe('held')->and($transfer->bank_account_link_id)->toBe($assignment->provider_account_link_id)
        ->and($transfer->request_ciphertext['sourceAccountNumber'])->toBe('111-111-11111-1')
        ->and($transfer->request_ciphertext['destinationAccountNumber'])->toBe('222-222-22222-2')
        ->and($again->id)->toBe($transfer->id)->and(ReserveTransfer::query()->count())->toBe(1);
});

it('rejects a changed issuance amount on the same selected-account key', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture(2000);
    config()->set('payment-gateway.netbank.funding.corporate_account_name', 'Platform Reserve');
    config()->set('x-change.reserve_transfer.destination_bank_code', 'NETBANK');
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 0, customer_charge_minor: 0));
    app()->instance(EstimatePayCodeCost::class, $estimate);
    $prepare = app(PrepareReserveBackedIssuance::class);
    $transfer = $prepare->prepareSelected($owner, $assignment->provider_account_link_id, 1000, 'PHP', 'issuance-key', validPayCodePayload(10));
    expect(fn () => $prepare->prepareSelected($owner, $assignment->provider_account_link_id, 1100, 'PHP', 'issuance-key', validPayCodePayload(11)))
        ->toThrow(RuntimeException::class, 'bound to different instructions');
    expect($transfer->refresh()->status)->toBe('held')->and(ReserveTransfer::query()->count())->toBe(1)
        ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(1000);
});

it('rejects changed voucher instructions on the same selected-account key', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    config()->set('payment-gateway.netbank.funding.corporate_account_name', 'Platform Reserve');
    config()->set('x-change.reserve_transfer.destination_bank_code', 'NETBANK');
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 0, customer_charge_minor: 0));
    app()->instance(EstimatePayCodeCost::class, $estimate);
    $prepare = app(PrepareReserveBackedIssuance::class);
    $payload = validPayCodePayload(10);
    $transfer = $prepare->prepareSelected($owner, $assignment->provider_account_link_id, 1000, 'PHP', 'issuance-key', $payload);
    data_set($payload, 'rider.message', 'Changed after submission');
    expect(fn () => $prepare->prepareSelected($owner, $assignment->provider_account_link_id, 1000, 'PHP', 'issuance-key', $payload))
        ->toThrow(RuntimeException::class, 'different instructions');
    expect($transfer->refresh()->status)->toBe('held')->and(ReserveTransfer::query()->count())->toBe(1);
});

it('lists only the signed-in owner reserve issuances for refresh recovery', function (): void {
    $transfer = bindReserveForTest(readyReserveTransfer(app(DurableReserveTransfer::class)));
    $url = route('x-change.cockpit.quick-generate.reserve-issuances.index');
    $this->getJson($url)->assertOk()->assertJsonCount(1, 'issuances')->assertJsonPath('issuances.0.reference', $transfer->reference);
    actingAsTestUser(0);
    $this->getJson($url)->assertOk()->assertJsonCount(0, 'issuances');
});

it('recovers a stalled submission only for its owner without calling the bank', function (): void {
    $transfer = bindReserveForTest(readyReserveTransfer(app(DurableReserveTransfer::class)));
    $owner = $transfer->owner;
    $transfer->forceFill(['status' => 'submitting', 'submitted_at' => now()->subMinutes(11)])->save();
    $url = route('x-change.cockpit.quick-generate.reserve-issuances.recover', ['reference' => $transfer->reference]);
    actingAsTestUser(0);
    $this->postJson($url)->assertNotFound();
    expect($transfer->refresh()->status)->toBe('submitting');
    $this->actingAs($owner)->postJson($url)->assertOk()->assertJsonPath('status', 'needs_review');
    expect($transfer->refresh()->status)->toBe('uncertain');
});

it('reports a conflict when recovery is requested before the submission timeout', function (): void {
    $transfer = bindReserveForTest(readyReserveTransfer(app(DurableReserveTransfer::class)));
    $transfer->forceFill(['status' => 'submitting', 'submitted_at' => now()])->save();
    $this->postJson(route('x-change.cockpit.quick-generate.reserve-issuances.recover', ['reference' => $transfer->reference]))
        ->assertStatus(409);
    expect($transfer->refresh()->status)->toBe('submitting');
});

it('requires sign-in to list or recover reserve issuances', function (): void {
    auth()->logout();
    $this->getJson(route('x-change.cockpit.quick-generate.reserve-issuances.index'))->assertUnauthorized();
    $this->postJson(route('x-change.cockpit.quick-generate.reserve-issuances.recover', ['reference' => 'rsv-example']))->assertUnauthorized();
});

it('replays a pending selected-account issuance without using changed account settings or resubmitting', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    config()->set('payment-gateway.netbank.funding.corporate_account_name', 'Platform Reserve');
    config()->set('x-change.reserve_transfer.destination_bank_code', 'NETBANK');
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->once()->andReturn(new PricingEstimateData(currency: 'PHP', total: 0, customer_charge_minor: 0));
    app()->instance(EstimatePayCodeCost::class, $estimate);
    $prepare = app(PrepareReserveBackedIssuance::class);
    $payload = validPayCodePayload(10);
    $transfer = $prepare->prepareSelected($owner, $assignment->provider_account_link_id, 1000, 'PHP', 'issuance-key', $payload);
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1'));
    app(DurableReserveTransfer::class)->submit($transfer, $provider);
    config()->set('x-change.reserve_transfer.destination_bank_code', null);
    $replayed = $prepare->prepareSelected($owner, $assignment->provider_account_link_id, 1000, 'PHP', 'issuance-key', $payload);
    expect($replayed->id)->toBe($transfer->id)->and($replayed->status)->toBe('pending')
        ->and($replayed->provider_transaction_id)->toBe('bank-1')->and(ReserveTransfer::query()->count())->toBe(1);
});

it('does not dispatch reserve issuance work while the feature is disabled', function (): void {
    Bus::fake();
    readyReserveTransfer(app(DurableReserveTransfer::class));
    config()->set('x-change.reserve_transfer.enabled', false);
    $this->artisan('xchange:reserve:dispatch-issuances')->assertSuccessful();
    Bus::assertNotDispatched(AdvanceReserveIssuanceJob::class);
});

it('dispatches pending reserve work but never automatically retries an uncertain transfer', function (): void {
    Bus::fake();
    $transfer = bindReserveForTest(readyReserveTransfer(app(DurableReserveTransfer::class)));
    config()->set('x-change.reserve_transfer.enabled', true);
    $this->artisan('xchange:reserve:dispatch-issuances')->assertSuccessful();
    Bus::assertDispatched(AdvanceReserveIssuanceJob::class, fn ($job) => $job->transferId === $transfer->id);
    Bus::fake();
    $transfer->forceFill(['status' => 'uncertain'])->save();
    $this->artisan('xchange:reserve:dispatch-issuances')->assertSuccessful();
    Bus::assertNotDispatched(AdvanceReserveIssuanceJob::class);
});

it('advances a reserve issuance job using the registered provider only when enabled', function (): void {
    $transfer = bindReserveForTest(readyReserveTransfer(app(DurableReserveTransfer::class)));
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'job-bank-1'));
    app()->instance(get_class($provider), $provider);
    config()->set('x-change.reserve_transfer.provider_class', null);
    config()->set('emi.account_transfer_providers.netbank', get_class($provider));
    $job = new AdvanceReserveIssuanceJob($transfer->id);
    config()->set('x-change.reserve_transfer.enabled', false);
    $job->handle(app(AdvanceReserveBackedIssuance::class));
    expect($transfer->refresh()->status)->toBe('held');
    config()->set('x-change.reserve_transfer.enabled', true);
    $job->handle(app(AdvanceReserveBackedIssuance::class));
    expect($transfer->refresh()->status)->toBe('held');
    config()->set('x-change.reserve_transfer.live_submission_enabled', true);
    $job->handle(app(AdvanceReserveBackedIssuance::class));
    expect($transfer->refresh()->status)->toBe('pending')->and($transfer->provider_transaction_id)->toBe('job-bank-1');
});

it('rechecks the immediate submission pilot in the worker and leaves an uncertain transfer for recovery', function (): void {
    $transfer = bindReserveForTest(readyReserveTransfer(app(DurableReserveTransfer::class)));
    $transfer->forceFill(['manual_return' => true])->save();
    $key = 'x-change.reserve_transfer.';
    config()->set([
        $key.'enabled' => true,
        $key.'live_submission_enabled' => false,
        $key.'returns_enabled' => true,
        $key.'manual_return_account_links' => [(string) $transfer->bank_account_link_id],
        $key.'immediate_submission' => [
            'enabled' => true,
            'owner_id' => (string) $transfer->owner_id,
            'account_link_id' => (string) $transfer->bank_account_link_id,
            'source_account' => '111-111-11111-1',
            'destination_account' => '222-222-22222-2',
        ],
        $key.'provider_class' => AccountTransferProvider::class,
    ]);
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andThrow(new RuntimeException('network timeout'));
    app()->instance(AccountTransferProvider::class, $provider);

    $job = new AdvanceReserveIssuanceJob($transfer->id);
    $advance = app(AdvanceReserveBackedIssuance::class);
    $job->handle($advance);
    expect($transfer->refresh()->status)->toBe('held');
    config()->set($key.'returns_enabled', false);
    config()->set($key.'immediate_submission.enabled', false);
    $job->handle($advance);
    expect($transfer->refresh()->status)->toBe('held');

    config()->set($key.'immediate_submission.enabled', true);
    $job->handle($advance);
    $job->handle($advance);
    expect($transfer->refresh()->status)->toBe('uncertain')
        ->and($transfer->voucher_id)->toBeNull()
        ->and(config($key.'live_submission_enabled'))->toBeFalse()
        ->and(config($key.'returns_enabled'))->toBeFalse();
});

it('hands a dedicated quick-generate issuance to the reserve flow and immediately queues only the commissioned route', function (string $scenario): void {
    Queue::fake();
    $instant = str_starts_with($scenario, 'instant ');
    $source = $instant ? '113-001-00006-8' : '111-111-11111-1';
    $destination = $instant ? '113-001-00001-9' : '222-222-22222-2';
    [$owner, $assignment] = setupReserveHoldFixture(source: $source, destination: $destination);
    FundingDestinationPreference::query()->create([
        'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->id, 'provider_code' => 'netbank',
        'mode' => 'dedicated', 'provider_account_link_id' => $assignment->provider_account_link_id,
    ]);
    if ($instant) {
        config()->set('x-change.commercial.billing.mode', 'informational');
    }
    config()->set('x-change.reserve_transfer.enabled', true);
    config()->set('x-change.reserve_transfer.instant_cockpit_issuance_enabled', $instant);
    config()->set('payment-gateway.netbank.funding.corporate_account_name', 'Platform Reserve');
    config()->set('x-change.reserve_transfer.destination_bank_code', 'NETBANK');
    config()->set('x-change.issuance_funding.on_demand.enabled', false);
    config()->set('x-change.provider_runtime.default_provider', 'netbank');
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 0, customer_charge_minor: 0));
    app()->instance(EstimatePayCodeCost::class, $estimate);
    config()->set([
        'x-change.reserve_transfer.live_submission_enabled' => false,
        'x-change.reserve_transfer.returns_enabled' => false,
        'x-change.reserve_transfer.manual_return_account_links' => [(string) $assignment->provider_account_link_id],
        'x-change.reserve_transfer.immediate_submission' => [
            'enabled' => $scenario !== 'disabled',
            'owner_id' => (string) ($scenario === 'different owner' ? $owner->id + 1 : $owner->id),
            'account_link_id' => (string) ($scenario === 'different link' ? $assignment->provider_account_link_id + 1 : $assignment->provider_account_link_id),
            'source_account' => $scenario === 'different source' ? '333-333-33333-3' : $source,
            'destination_account' => $scenario === 'different destination' ? '333-333-33333-3' : $destination,
        ],
    ]);
    $payload = validPayCodePayload(10);
    $response = $this->withHeader('Idempotency-Key', 'quick-reserve-fixture')->postJson(route('x-change.cockpit.quick-generate.store'), $payload);
    $response->assertStatus(202)->assertJsonPath('schema', 'x-change.cockpit.reserve-issuance.v1')->assertJsonPath('status', 'processing');
    FundingDestinationPreference::query()->whereMorphedTo('owner', $owner)->update(['mode' => 'shared', 'provider_account_link_id' => null]);
    $this->withHeader('Idempotency-Key', 'quick-reserve-fixture')->postJson(route('x-change.cockpit.quick-generate.store'), $payload)
        ->assertStatus(202)->assertJsonPath('reference', $response->json('reference'));
    $transfer = ReserveTransfer::query()->sole();
    expect($transfer->status)->toBe('held');
    if ($scenario === 'enabled' || $instant) {
        Queue::assertPushedOn('x-change-issuance', AdvanceReserveIssuanceJob::class, fn ($job) => $job->transferId === $transfer->id);
        Queue::assertPushed(AdvanceReserveIssuanceJob::class, 1);
    } else {
        Queue::assertNotPushed(AdvanceReserveIssuanceJob::class);
    }
    if (! $instant) {
        return;
    }

    $code = $response->json('voucher.code');
    expect($code)->toBeString()->not->toBeEmpty();
    $voucher = Voucher::query()->findOrFail($transfer->voucher_id);
    expect($voucher->code)->toBe($code)->and($voucher->canRedeem())->toBeFalse()
        ->and($voucher->processed)->toBeFalse()->and($voucher->starts_at->isFuture())->toBeTrue();
    expect(fn () => Vouchers::redeem($code, $owner))
        ->toThrow(VoucherUnstartedException::class);
    expect(app(ClaimShareCardAmountFormatter::class)->format($voucher))->toBe('₱10.00');
    expect(app(ValidateCompiledClaimVoucher::class)->handle($voucher))
        ->toContain('Funds are being prepared');

    $inventory = app(TreasuryInventoryOperationContract::class);
    $inventory->registerInventory(new TreasuryInventoryData(
        'inventory:netbank:vca-cash', 'cash_at_bank', 'PHP', 0, 'requested', 'instant-source-inventory', 'resource:netbank:corporate-vca',
    ));
    $inventory->recognize(new TreasuryInventoryRecognitionData(
        'instant-source-recognition', 'inventory:netbank:vca-cash', 'resource:netbank:corporate-vca', 1000,
        'PHP', 'requested', 'instant-source-recognition-key', externalReference: 'instant-deposit',
    ));
    $this->freezeTime();
    $evidence = new AccountTransferEvidenceData($transfer->reference, $source, $destination, '1234', 1000, 'PHP', 'DIRECT', 0);
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, '534878549'));
    $provider->shouldReceive('checkStatus')->twice()->with('534878549')->andReturn(
        new NetbankAccountTransferCheckResult(AccountTransferStatus::Uncertain, '534878549', null, 'credit_missing'),
        new AccountTransferResultData($scenario === 'instant rejection' ? AccountTransferStatus::Rejected : AccountTransferStatus::Settled, '534878549', $evidence),
    );
    $advance = app(AdvanceReserveBackedIssuance::class);
    expect($advance->advance($transfer, $owner, $provider)->status)->toBe('pending');
    expect($advance->advance($transfer, $owner, $provider)->status)->toBe('pending');
    expect($voucher->refresh()->canRedeem())->toBeFalse();
    $this->travel(1)->minute();
    $result = $advance->advance($transfer, $owner, $provider);
    expect($voucher->refresh()->code)->toBe($code)->and($result->voucher_id)->toBe($voucher->id);
    if ($scenario === 'instant rejection') {
        expect($result->status)->toBe('released')->and($voucher->isCancelled())->toBeTrue();
    } else {
        expect($result->status)->toBe('issued')->and($voucher->canRedeem())->toBeTrue();
        expect(app(ClaimShareCardAmountFormatter::class)->format($voucher))->toBe('₱10.00');
        expect($advance->advance($result, $owner, $provider)->voucher_id)->toBe($voucher->id);
    }
    expect(Voucher::query()->count())->toBe(1);
})->with(['enabled', 'disabled', 'different owner', 'different link', 'different source', 'different destination', 'instant activation', 'instant rejection']);

it('does not bypass reserve-backed issuance for a dedicated account batch', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture(2000);
    FundingDestinationPreference::query()->create([
        'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->id, 'provider_code' => 'netbank',
        'mode' => 'dedicated', 'provider_account_link_id' => $assignment->provider_account_link_id,
    ]);
    config()->set('x-change.reserve_transfer.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.enabled', false);
    config()->set('x-change.provider_runtime.default_provider', 'netbank');
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 0, customer_charge_minor: 0));
    app()->instance(EstimatePayCodeCost::class, $estimate);
    $payload = validPayCodePayload(10);
    $payload['count'] = 2;
    $this->withHeader('Idempotency-Key', 'quick-reserve-batch')->postJson(route('x-change.cockpit.quick-generate.store'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('count');
    expect(ReserveTransfer::query()->count())->toBe(0);
});

it('requires dedicated account funding before reserve-backed on-demand issuance', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture(0);
    FundingDestinationPreference::query()->create([
        'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->id, 'provider_code' => 'netbank',
        'mode' => 'dedicated', 'provider_account_link_id' => $assignment->provider_account_link_id,
    ]);
    config()->set('x-change.reserve_transfer.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.enabled', true);
    config()->set('x-change.issuance_funding.on_demand.basis', 'full_amount');
    config()->set('x-change.provider_runtime.default_provider', 'netbank');
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 10, customer_charge_minor: 1000));
    app()->instance(EstimatePayCodeCost::class, $estimate);
    $this->withHeader('Idempotency-Key', 'quick-reserve-shortfall')->postJson(route('x-change.cockpit.quick-generate.store'), validPayCodePayload(10))
        ->assertUnprocessable()->assertJsonValidationErrors('submission');
    expect(ReserveTransfer::query()->count())->toBe(0);
});

it('releases the selected account reservation after independently verified rejection', function (): void {
    $service = app(DurableReserveTransfer::class);
    $transfer = bindReserveForTest(readyReserveTransfer($service));
    $owner = $transfer->owner;
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'bank-1'));
    $provider->shouldReceive('checkStatus')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Rejected, 'bank-1', new AccountTransferEvidenceData('reserve-1', '111-111-11111-1', '222-222-22222-2', '1234', 1000, 'PHP', 'DIRECT', 0)));
    $advance = app(AdvanceReserveBackedIssuance::class);
    expect($advance->advance($transfer, $owner, $provider)->status)->toBe('pending');
    expect($advance->advance($transfer, $owner, $provider)->status)->toBe('released')
        ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(1000)
        ->and($advance->advance($transfer, $owner, $provider)->status)->toBe('released');
});

it('blocks dedicated-account disbursement while reserve issuance is disabled before creating funding orders', function (): void {
    [$owner, $assignment] = setupReserveHoldFixture();
    FundingDestinationPreference::query()->create([
        'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->id, 'provider_code' => 'netbank',
        'mode' => 'dedicated', 'provider_account_link_id' => $assignment->provider_account_link_id,
    ]);
    config()->set('x-change.reserve_transfer.enabled', false);
    config()->set('x-change.issuance_funding.on_demand.enabled', true);
    config()->set('x-change.provider_runtime.default_provider', 'netbank');

    $this->withHeader('Idempotency-Key', 'disabled-reserve-fixture')
        ->postJson(route('x-change.cockpit.quick-generate.store'), validPayCodePayload(10))
        ->assertUnprocessable()->assertJsonValidationErrors('submission');
    expect(ReserveTransfer::query()->count())->toBe(0);
});

it('checks only the existing submitted escrow and issues once when matching evidence arrives', function (): void {
    [$owner, $pending] = postedReserveForIssuance(pendingManual: true);
    config()->set('x-change.reserve_transfer.enabled', true);
    config()->set('x-change.reserve_transfer.live_submission_enabled', false);
    config()->set('x-change.reserve_transfer.returns_enabled', false);

    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldNotReceive('submit');
    $provider->shouldReceive('checkStatus')->with('123456789')->twice()->andReturn(
        new AccountTransferResultData(AccountTransferStatus::Uncertain, '123456789'),
        new AccountTransferResultData(AccountTransferStatus::Settled, '123456789', new AccountTransferEvidenceData(
            $pending->reference, '111-111-11111-1', '222-222-22222-2', '1234', 1000, 'PHP', 'DIRECT', 0,
        )),
    );
    app()->instance(AccountTransferProvider::class, $provider);
    config()->set('x-change.reserve_transfer.provider_class', AccountTransferProvider::class);

    $parameters = ['reference' => $pending->reference];
    $url = route('x-change.cockpit.quick-generate.reserve-issuances.check-escrow', $parameters);
    $status = route('x-change.cockpit.quick-generate.reserve-issuances.show', $parameters);
    $this->getJson($status)->assertOk()->assertJsonPath('escrow_check', null)
        ->assertJsonPath('submitted_at', $pending->submitted_at->toIso8601String())
        ->assertJsonStructure(['last_checked_at'])->assertJsonPath('last_checked_at', null);

    actingAsTestUser(0);
    $this->postJson($url)->assertNotFound();
    $this->actingAs($owner);
    $lock = Cache::lock('x-change:reserve-escrow-check:'.$pending->id.':lock', 120);
    $lock->get(function () use ($url): void {
        $this->postJson($url)->assertOk()->assertJsonPath('escrow_check', null);
    });

    $job = new AdvanceReserveIssuanceJob($pending->id);
    $this->travel(2)->seconds();
    $job->handle(app(AdvanceReserveBackedIssuance::class));
    $this->postJson($url)->assertOk()->assertJsonPath('status', 'processing')
        ->assertJsonPath('escrow_check.outcome', 'awaiting_evidence')
        ->assertJsonPath('escrow_check.trigger', 'worker')
        ->assertJsonPath('escrow_check.queue_delay_ms', 2000);
    $progress = $this->getJson($status)->assertOk();
    expect($progress->json('last_checked_at'))->toBeString()->toBe($progress->json('escrow_check.last_checked_at'));
    expect($pending->refresh()->voucher_id)->toBeNull();

    $this->travel(10)->seconds();
    $response = $this->postJson($url)->assertOk()->assertJsonPath('status', 'issued')
        ->assertJsonPath('escrow_check.outcome', 'verified')
        ->assertJsonPath('escrow_check.trigger', 'operator')
        ->assertJsonPath('check_url', null);
    $code = $response->json('voucher.code');
    expect($code)->toBeString();
    $this->postJson($url)->assertOk()->assertJsonPath('voucher.code', $code);
    expect(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.pay_code_issued')->count())->toBe(1);
});

it('issues before a worker tick when a second escrow check arrives during the provider lookup', function (): void {
    [, $pending] = postedReserveForIssuance(pendingManual: true);
    config()->set('x-change.reserve_transfer.enabled', true);
    $url = route('x-change.cockpit.quick-generate.reserve-issuances.check-escrow', ['reference' => $pending->reference]);
    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldNotReceive('submit');
    $provider->shouldReceive('checkStatus')->once()->with('123456789')->andReturnUsing(function () use ($pending, $url) {
        $this->postJson($url)->assertOk()->assertJsonPath('status', 'processing')->assertJsonPath('pay_code', null);

        return new AccountTransferResultData(AccountTransferStatus::Settled, '123456789', new AccountTransferEvidenceData(
            $pending->reference, '111-111-11111-1', '222-222-22222-2', '1234', 1000, 'PHP', 'DIRECT', 0,
        ));
    });
    app()->instance(AccountTransferProvider::class, $provider);
    config()->set('x-change.reserve_transfer.provider_class', AccountTransferProvider::class);

    $issued = $this->postJson($url)->assertOk()->assertJsonPath('status', 'issued');
    (new AdvanceReserveIssuanceJob($pending->id))->handle(app(AdvanceReserveBackedIssuance::class));
    $this->postJson($url)->assertOk()->assertJsonPath('voucher.code', $issued->json('voucher.code'));
    expect(ReserveTransfer::query()->count())->toBe(1)
        ->and(Voucher::query()->count())->toBe(1)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.treasury_posted')->count())->toBe(1)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.pay_code_issued')->count())->toBe(1);
});

it('defers escrow checks under the shared budget without contacting the provider', function (): void {
    [, $pending] = postedReserveForIssuance(pendingManual: true);
    config()->set('x-change.reserve_transfer.enabled', true);
    config()->set('x-change.funding.verification_provider_rate_limit_per_minute', 3);
    $budget = app(ProviderVerificationBudget::class);
    expect($budget->acquire('netbank')['allowed'])->toBeTrue();

    $provider = Mockery::mock(AccountTransferProvider::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldNotReceive('checkStatus');
    $provider->shouldNotReceive('submit');
    app()->instance(AccountTransferProvider::class, $provider);
    config()->set('x-change.reserve_transfer.provider_class', AccountTransferProvider::class);

    $url = route('x-change.cockpit.quick-generate.reserve-issuances.check-escrow', ['reference' => $pending->reference]);
    $this->postJson($url)->assertOk()->assertJsonPath('status', 'processing')
        ->assertJsonPath('escrow_check.outcome', 'deferred')
        ->assertJsonPath('escrow_check.reason', 'provider_limit')
        ->assertJsonPath('escrow_check.last_checked_at', null);
    expect($pending->refresh()->voucher_id)->toBeNull();
});

it('never uses Check escrow now to submit a held transfer', function (): void {
    $held = bindReserveForTest(readyReserveTransfer(app(DurableReserveTransfer::class)));
    config()->set('x-change.reserve_transfer.enabled', true);
    config()->set('x-change.reserve_transfer.live_submission_enabled', true);
    $this->postJson(route('x-change.cockpit.quick-generate.reserve-issuances.check-escrow', ['reference' => $held->reference]))->assertConflict();
    expect($held->refresh()->status)->toBe('held')->and($held->provider_transaction_id)->toBeNull();
});

it('dispatches fast checks only for recent submitted issuance reserves', function (): void {
    [, $pending] = postedReserveForIssuance(pendingManual: true);
    config()->set('x-change.reserve_transfer.enabled', true);
    Bus::fake();
    $this->artisan('xchange:reserve:dispatch-issuances', ['--fast' => true])->assertSuccessful();
    Bus::assertDispatchedTimes(AdvanceReserveIssuanceJob::class, 1);
    Bus::assertDispatched(AdvanceReserveIssuanceJob::class, fn ($job) => $job->transferId === $pending->id);
    $this->travel(121)->seconds();
    Bus::fake();
    $this->artisan('xchange:reserve:dispatch-issuances', ['--fast' => true])->assertSuccessful();
    Bus::assertNotDispatched(AdvanceReserveIssuanceJob::class);
    $this->artisan('xchange:reserve:dispatch-issuances')->assertSuccessful();
    Bus::assertDispatchedTimes(AdvanceReserveIssuanceJob::class, 1);
});

it('keeps the commissioned escrow eligible for fast dispatch until its retry window ends', function (): void {
    $this->freezeTime();
    [, $pending] = postedReserveForIssuance(pendingManual: true, immediatePilot: true);
    $this->travel(179)->seconds();

    Bus::fake();
    $this->artisan('xchange:reserve:dispatch-issuances', ['--fast' => true])->assertSuccessful();
    Bus::assertDispatchedTimes(AdvanceReserveIssuanceJob::class, 1);
    Bus::assertDispatched(AdvanceReserveIssuanceJob::class, fn ($job) => $job->transferId === $pending->id);

    config()->set('x-change.reserve_transfer.immediate_submission.destination_account', '333-333-33333-3');
    Bus::fake();
    $this->artisan('xchange:reserve:dispatch-issuances', ['--fast' => true])->assertSuccessful();
    Bus::assertNotDispatched(AdvanceReserveIssuanceJob::class);

    config()->set('x-change.reserve_transfer.immediate_submission.destination_account', '222-222-22222-2');
    $this->travel(1)->seconds();
    $this->artisan('xchange:reserve:dispatch-issuances', ['--fast' => true])->assertSuccessful();
    Bus::assertNotDispatched(AdvanceReserveIssuanceJob::class);
    $this->travel(120)->seconds(); // Let the first faked job's unique lock expire.
    $this->artisan('xchange:reserve:dispatch-issuances')->assertSuccessful();
    Bus::assertDispatchedTimes(AdvanceReserveIssuanceJob::class, 1);
});

it('requires Treasury authority and matching Collect evidence to confirm the original escrow once', function (): void {
    [$owner, $pending] = postedReserveForIssuance(pendingManual: true, immediatePilot: true);
    expect($pending->status)->toBe('pending')->and($pending->provider_transaction_id)->toBe('123456789');
    config()->set([
        'x-change.reserve_transfer.enabled' => true,
        'x-change.reserve_transfer.manual_return_account_links' => [(string) $pending->bank_account_link_id],
        'x-change.reserve_transfer.live_submission_enabled' => false,
        'x-change.reserve_transfer.returns_enabled' => false,
        'x-change.reserve_transfer.provider_class' => AccountTransferDebitVerifier::class,
    ]);
    $bank = Mockery::mock(AccountTransferDebitVerifier::class);
    $bank->shouldReceive('providerCode')->andReturn('netbank');
    $bank->shouldReceive('checkStatus')->twice()->with('123456789')
        ->andReturn(new AccountTransferResultData(AccountTransferStatus::Uncertain, '123456789'));
    $bank->shouldReceive('verifySettledDebit')->times(4)->with(Mockery::on(
        fn (AccountTransferRequestData $request): bool => $request->reference === $pending->reference
            && $request->sourceAccountNumber === '111-111-11111-1'
            && $request->destinationAccountNumber === '222-222-22222-2'
            && $request->amountMinor === 1000,
    ), '123456789')->andReturn(false, true, false, true);
    $bank->shouldNotReceive('submit');
    app()->instance(AccountTransferDebitVerifier::class, $bank);

    $url = route('x-change.cockpit.treasury.escrow.confirm-collect', ['reference' => $pending->reference]);
    $page = route('x-change.cockpit.treasury.account-grants.index');
    $evidence = ['transaction_id' => '123456789', 'amount' => '10.00', 'destination' => '222-222-22222-2', 'collect_confirmed' => true];
    $this->actingAs($owner)->postJson($url, $evidence)->assertForbidden();
    $operator = actingAsTestUser(0);
    foreach ([
        TreasuryOperatorCapability::ViewReconciliation,
        TreasuryOperatorCapability::ConfirmOutboundEscrow,
    ] as $capability) {
        TreasuryOperatorAuthorization::query()->create([
            'operator_type' => $operator->getMorphClass(), 'operator_id' => $operator->getKey(),
            'capability' => $capability->value, 'authorization_reference' => 'escrow-fixture:'.$capability->value,
            'valid_from' => now()->subMinute(),
        ]);
    }
    $job = new AdvanceReserveIssuanceJob($pending->id);
    $advance = app(AdvanceReserveBackedIssuance::class);
    $job->handle($advance);
    $this->getJson($page, ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.treasury_escrow.transfers.0.debit_verified', false);

    $this->travel(61)->seconds();
    $job->handle($advance);
    $this->getJson($page, ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.treasury_escrow.transfers.0.transaction_id', '123456789')
        ->assertJsonPath('props.treasury_escrow.transfers.0.debit_verified', true)
        ->assertJsonPath('props.treasury_escrow.transfers.0.collect_url', 'https://virtual.netbank.ph/transactions/channel/live/collect/detail/123456789');
    expect($pending->refresh()->status)->toBe('pending')->and($pending->voucher_id)->toBeNull();
    $this->postJson($url, [...$evidence, 'collect_confirmed' => false])->assertUnprocessable();
    $this->postJson($url, [...$evidence, 'amount' => '9.99'])->assertUnprocessable();
    $this->postJson($url, [...$evidence, 'destination' => '111-111-11111-1'])->assertUnprocessable();
    config()->set('x-change.reserve_transfer.returns_enabled', true);
    $this->postJson($url, $evidence)->assertUnprocessable();
    config()->set('x-change.reserve_transfer.returns_enabled', false);
    config()->set('x-change.reserve_transfer.live_submission_enabled', true);
    $this->postJson($url, $evidence)->assertUnprocessable();
    config()->set('x-change.reserve_transfer.live_submission_enabled', false);
    $this->postJson($url, $evidence)->assertUnprocessable();
    expect($pending->refresh()->status)->toBe('pending')->and($pending->voucher_id)->toBeNull();

    $this->travel(61)->seconds();
    $this->post($url, $evidence)->assertRedirect($page);
    $voucherId = $pending->refresh()->voucher_id;
    (new AdvanceReserveIssuanceJob($pending->id))->handle(app(AdvanceReserveBackedIssuance::class));
    $this->travel(61)->seconds();
    $this->post($url, $evidence)->assertRedirect($page);

    expect($pending->refresh()->status)->toBe('issued')->and($pending->voucher_id)->toBe($voucherId);
    $journal = ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.manual_outbound_confirmed')->sole();
    expect($journal->actor_id)->toBe('cockpit:'.$operator->getMorphClass().':'.$operator->getKey())
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.pay_code_issued')->count())->toBe(1);
});

it('recovers an audited Collect confirmation without another submission', function (string $scenario): void {
    [, $transfer] = postedReserveForIssuance(pendingManual: true);
    config()->set([
        'x-change.reserve_transfer.enabled' => true,
        'x-change.reserve_transfer.manual_return_account_links' => [(string) $transfer->bank_account_link_id],
        'x-change.reserve_transfer.live_submission_enabled' => false,
        'x-change.reserve_transfer.returns_enabled' => false,
        'x-change.reserve_transfer.provider_class' => StructuredAccountTransferDebitVerifier::class,
    ]);
    $operator = actingAsTestUser(0);
    foreach ([TreasuryOperatorCapability::ViewReconciliation, TreasuryOperatorCapability::ConfirmOutboundEscrow] as $capability) {
        TreasuryOperatorAuthorization::query()->create([
            'operator_type' => $operator->getMorphClass(), 'operator_id' => $operator->getKey(),
            'capability' => $capability->value, 'authorization_reference' => 'collect-recovery:'.$capability->value,
            'valid_from' => now()->subMinute(),
        ]);
    }

    $bank = Mockery::mock(StructuredAccountTransferDebitVerifier::class);
    $bank->shouldReceive('providerCode')->andReturn('netbank');
    $bank->shouldNotReceive('submit');
    $bank->shouldNotReceive('checkStatus');
    $bank->shouldNotReceive('verifySettledDebit');
    $outcomes = match ($scenario) {
        'recovers' => [AccountTransferDebitVerification::DebitMissing, AccountTransferDebitVerification::ProviderUnavailable, AccountTransferDebitVerification::Verified],
        'conflicting' => [AccountTransferDebitVerification::ConflictingEvidence],
        default => array_fill(0, 4, AccountTransferDebitVerification::DebitMissing),
    };
    $bank->shouldReceive('inspectAccountTransferDebit')->times(count($outcomes))->with(Mockery::on(
        fn (AccountTransferRequestData $request): bool => $request->reference === $transfer->reference
            && $request->amountMinor === 1000 && $request->destinationAccountNumber === '222-222-22222-2',
    ), '123456789')->andReturn(...$outcomes);
    app()->instance(StructuredAccountTransferDebitVerifier::class, $bank);

    $url = route('x-change.cockpit.treasury.escrow.confirm-collect', ['reference' => $transfer->reference]);
    $page = route('x-change.cockpit.treasury.account-grants.index');
    $evidence = ['transaction_id' => '123456789', 'amount' => '10.00', 'destination' => '222-222-22222-2', 'collect_confirmed' => true];
    $this->post($url, $evidence)->assertRedirect($page);
    $this->getJson($page, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath(
        'props.treasury_escrow.transfers.0.collect_confirmation_state',
        $scenario === 'conflicting' ? 'review_required' : 'awaiting_debit',
    );
    $this->post($url, $evidence)->assertRedirect($page);
    expect($transfer->refresh()->status)->toBe('pending')->and($transfer->voucher_id)->toBeNull()
        ->and($transfer->collect_confirmation['attempts'])->toBe(1);
    expect(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.collect_attested')->count())->toBe(1);

    $job = new AdvanceReserveIssuanceJob($transfer->id);
    $advance = app(AdvanceReserveBackedIssuance::class);
    $job->handle($advance);
    $this->travel(10)->seconds();
    foreach (['live_submission_enabled', 'returns_enabled'] as $switch) {
        config()->set('x-change.reserve_transfer.'.$switch, true);
        $job->handle($advance);
        expect($transfer->refresh()->collect_confirmation['attempts'])->toBe(1);
        config()->set('x-change.reserve_transfer.'.$switch, false);
    }
    foreach ([0, 30, 60, 120] as $delay) {
        $this->travel($delay)->seconds();
        $job->handle($advance);
    }

    $transfer->refresh();
    expect($transfer->collect_confirmation['attempts'])->toBe(count($outcomes));
    if ($scenario === 'recovers') {
        expect($transfer->status)->toBe('issued')
            ->and($transfer->voucher_id)->not->toBeNull()
            ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.manual_outbound_confirmed')->sole()->actor_id)
            ->toBe('cockpit:'.$operator->getMorphClass().':'.$operator->getKey())
            ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.pay_code_issued')->count())->toBe(1);
    } else {
        expect($transfer->status)->toBe('pending')->and($transfer->voucher_id)->toBeNull()
            ->and($transfer->collect_confirmation['state'])->toBe('review_required')
            ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.treasury_posted')->count())->toBe(0);
    }
})->with(['recovers', 'conflicting', 'exhausted']);

it('applies the instance DIRECT activation policy to the original QDZB code', function (string $scenario): void {
    [$owner, $transfer] = postedReserveForIssuance(
        pendingManual: true, amount: 1900, source: '113-001-00006-8', destination: '113-001-00001-9', transactionId: '536636873',
    );
    $voucher = app(PayCodeIssuanceService::class)->prepareLockedReserveVoucher(
        $owner, $transfer->issuance_snapshot_ciphertext['instructions'], $transfer->reference,
    );
    $voucher->forceFill(['code' => 'QDZB'])->saveQuietly();
    $transfer->forceFill(['voucher_id' => $voucher->id])->save();
    app(ReserveTransferJournal::class)->recordLockedCode($transfer);
    expect($voucher->canRedeem())->toBeFalse();

    $policyPath = tempnam(sys_get_temp_dir(), 'direct-policy-');
    $savedReview = $scenario === 'saved Collect review';
    $mode = $scenario === 'stringent pending' || $savedReview ? 'stringent' : 'lenient';
    file_put_contents($policyPath, "schema: x-change.direct-escrow-activation.v1\nescrow_issuance:\n  direct:\n    activation_policy: {$mode}\n");
    config()->set([
        'x-change.reserve_transfer.enabled' => true,
        'x-change.reserve_transfer.manual_return_account_links' => [(string) $transfer->bank_account_link_id],
        'x-change.reserve_transfer.live_submission_enabled' => false,
        'x-change.reserve_transfer.returns_enabled' => false,
        'x-change.reserve_transfer.pending_direct_advance_cap_minor' => 0,
        'x-change.reserve_transfer.direct_escrow_policy_file' => $policyPath,
        'x-change.reserve_transfer.provider_class' => StructuredAccountTransferDebitVerifier::class,
    ]);
    $operator = actingAsTestUser(0);
    foreach ([TreasuryOperatorCapability::ViewReconciliation, TreasuryOperatorCapability::ConfirmOutboundEscrow] as $capability) {
        TreasuryOperatorAuthorization::query()->create([
            'operator_type' => $operator->getMorphClass(), 'operator_id' => $operator->id,
            'capability' => $capability->value, 'authorization_reference' => 'qdzb:'.$capability->value,
            'valid_from' => now()->subMinute(),
        ]);
    }
    $bank = Mockery::mock(StructuredAccountTransferDebitVerifier::class);
    $bank->shouldReceive('providerCode')->andReturn('netbank');
    $bank->shouldNotReceive('submit');
    $bank->shouldNotReceive('verifySettledDebit');
    $bank->shouldReceive('inspectAccountTransferDebit')->times($savedReview ? 2 : 1)->with(Mockery::on(
        fn (AccountTransferRequestData $request): bool => $request->reference === $transfer->reference
            && $request->amountMinor === 1900 && $request->currency === 'PHP'
            && $request->sourceAccountNumber === '113-001-00006-8'
            && $request->destinationAccountNumber === '113-001-00001-9',
    ), '536636873')->andReturn(match ($scenario) {
        'conflict' => AccountTransferDebitVerification::ConflictingEvidence,
        'lenient settled' => AccountTransferDebitVerification::Verified,
        default => AccountTransferDebitVerification::SettlementPending,
    });
    app()->instance(StructuredAccountTransferDebitVerifier::class, $bank);

    try {
        $url = route('x-change.cockpit.treasury.escrow.confirm-collect', ['reference' => $transfer->reference]);
        $evidence = ['transaction_id' => '536636873', 'amount' => '19.00', 'destination' => '113-001-00001-9', 'collect_confirmed' => true];
        $this->artisan('xchange:reserve:preview-direct-policy')
            ->expectsOutputToContain('"activation_policy":"'.$mode.'"')->assertSuccessful();
        $this->post($url, $evidence)->assertRedirect();
        if ($savedReview) {
            $transfer->refresh()->forceFill(['collect_confirmation' => [
                ...$transfer->collect_confirmation, 'state' => 'review_required', 'expires_at' => now()->subMinute()->timestamp,
            ]])->save();
            file_put_contents($policyPath, str_replace('stringent', 'lenient', file_get_contents($policyPath)));
            $this->getJson(route('x-change.cockpit.treasury.account-grants.index'), ['X-Inertia' => 'true'])
                ->assertOk()->assertJsonPath('props.treasury_escrow.transfers.0.may_review_saved_credit', true);
            $this->post($url, $evidence)->assertRedirect();
        }
        $this->post($url, $evidence)->assertRedirect();
        $accepted = in_array($scenario, ['lenient pending', 'lenient settled', 'saved Collect review'], true);
        expect($voucher->refresh()->canRedeem())->toBe($accepted)
            ->and($transfer->refresh()->voucher_id)->toBe($voucher->id)
            ->and($voucher->code)->toBe('QDZB')
            ->and(Voucher::query()->count())->toBe(1)
            ->and($transfer->provider_settled_at !== null)->toBe($scenario === 'lenient settled')
            ->and($transfer->early_escrow_resource_id)->toBeNull();
        $timeline = ExecutionJournalEntry::query()
            ->where('references->correlation_id', 'reserve-transfer:'.$transfer->reference)
            ->orderBy('id')->get();
        $gate = $timeline->where('event_type', 'reserve_transfer.activation_gate_evaluated')->last();
        expect($gate->payload)->toMatchArray([
            'policy' => $savedReview ? 'lenient' : $mode,
            'credit_evidence' => 'audited_collect_confirmation',
            'decision' => $accepted ? 'accepted' : 'held',
        ]);
        $events = $timeline->pluck('event_type');
        expect($events->filter(fn ($event) => $event === 'reserve_transfer.collect_attested')->count())->toBe(1)
            ->and($events->filter(fn ($event) => $event === 'reserve_transfer.activation_gate_evaluated')->count())->toBe($savedReview ? 2 : 1)
            ->and($events->filter(fn ($event) => $event === 'reserve_transfer.treasury_posted')->count())->toBe((int) $accepted)
            ->and($events->filter(fn ($event) => $event === 'reserve_transfer.pay_code_issued')->count())->toBe((int) $accepted);
    } finally {
        unlink($policyPath);
    }
})->with(['lenient pending', 'lenient settled', 'stringent pending', 'conflict', 'saved Collect review']);

it('defaults to lenient and rejects invalid configured DIRECT escrow YAML', function (): void {
    $this->artisan('xchange:reserve:preview-direct-policy')
        ->expectsOutputToContain('"activation_policy":"lenient"')->assertSuccessful();

    $path = tempnam(sys_get_temp_dir(), 'invalid-direct-policy-');
    try {
        file_put_contents($path, "schema: x-change.direct-escrow-activation.v1\nescrow_issuance:\n  direct:\n    activation_policy: typo\n");
        config()->set('x-change.reserve_transfer.direct_escrow_policy_file', $path);
        $this->artisan('xchange:reserve:preview-direct-policy')
            ->expectsOutputToContain('must explicitly select lenient or stringent')->assertFailed();
    } finally {
        unlink($path);
    }
});

it('runs the isolated 0068 to 0019 escrow lifecycle', function (string $scenario): void {
    expect(app()->environment('testing'))->toBeTrue()
        ->and(DB::connection()->getDatabaseName())->toBe(':memory:');

    $splitStatus = str_starts_with($scenario, '5BAQ ');
    $amountMinor = $splitStatus ? 10000 : 15000;
    if ($splitStatus) {
        app()->singleton('emi.account-transfer.paired-escrow.netbank', fn () => new NetbankAccountTransferProvider(
            app(NetbankFundingApiClient::class), usePairedEscrowLedgers: true,
        ));
    }
    Http::preventStrayRequests();
    Queue::fake();
    $source = '113-001-00006-8';
    $escrow = '113-001-00001-9';
    [$owner, $assignment] = setupReserveHoldFixture($amountMinor, $source, $escrow);
    FundingDestinationPreference::query()->create([
        'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->id, 'provider_code' => 'netbank',
        'mode' => 'dedicated', 'provider_account_link_id' => $assignment->provider_account_link_id,
    ]);
    config()->set([
        'x-change.commercial.billing.mode' => 'informational',
        'x-change.reserve_transfer.enabled' => true,
        'x-change.reserve_transfer.live_submission_enabled' => false,
        'x-change.reserve_transfer.returns_enabled' => false,
        'x-change.reserve_transfer.paired_ledger_verification_enabled' => $splitStatus,
        'x-change.reserve_transfer.provider_class' => NetbankAccountTransferProvider::class,
        'x-change.reserve_transfer.manual_return_account_links' => [(string) $assignment->provider_account_link_id],
        'x-change.reserve_transfer.immediate_submission' => [
            'enabled' => true, 'owner_id' => (string) $owner->id,
            'account_link_id' => (string) $assignment->provider_account_link_id,
            'source_account' => $source, 'destination_account' => $escrow,
        ],
        'x-change.reserve_transfer.destination_bank_code' => 'NETBANK',
        'x-change.issuance_funding.on_demand.enabled' => false,
        'x-change.provider_runtime.default_provider' => 'netbank',
        'payment-gateway.netbank.funding.corporate_account_name' => 'Fixture Shared Escrow',
        'payment-gateway.netbank.funding.api_url' => 'https://netbank-escrow.test',
        'payment-gateway.netbank.funding.token_url' => 'https://netbank-escrow.test/token',
        'payment-gateway.netbank.funding.client_id' => 'fixture-0068',
        'payment-gateway.netbank.funding.client_secret' => 'fixture-only-credentials',
        'payment-gateway.netbank.funding.account_transactions_endpoint' => '/v1/accounts/{account_number}/transactions',
    ]);
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 0, customer_charge_minor: 0));
    app()->instance(EstimatePayCodeCost::class, $estimate);

    $inventory = app(TreasuryInventoryOperationContract::class);
    $inventory->registerInventory(new TreasuryInventoryData(
        'inventory:netbank:vca-cash', 'cash_at_bank', 'PHP', 0, 'requested', 'fixture-inventory-0068', 'resource:netbank:corporate-vca',
    ));
    $inventory->recognize(new TreasuryInventoryRecognitionData(
        'fixture-funds-0068', 'inventory:netbank:vca-cash', 'resource:netbank:corporate-vca',
        $amountMinor, 'PHP', 'requested', 'fixture-funds-0068', externalReference: 'fixture-deposit-0068',
    ));

    $url = route('x-change.cockpit.quick-generate.store');
    $payload = validPayCodePayload(intdiv($amountMinor, 100));
    $response = $this->withHeader('Idempotency-Key', 'sandbox-0068-0019')->postJson($url, $payload)->assertAccepted();
    $this->withHeader('Idempotency-Key', 'sandbox-0068-0019')->postJson($url, $payload)
        ->assertAccepted()->assertJsonPath('reference', $response->json('reference'));
    $transfer = ReserveTransfer::query()->sole();
    Queue::assertPushed(AdvanceReserveIssuanceJob::class, 1);

    $transaction = $splitStatus ? '534778168' : '90000680019';
    $detail = [
        'transaction_id' => $transaction, 'status' => 'Settled', 'reference_id' => $transfer->reference,
        'source_account' => ['account_number' => $source], 'customer_id' => '1234',
        'destination_account' => ['account_number' => $escrow], 'settlement_rail' => 'DIRECT',
        'amount' => ['cur' => 'PHP', 'num' => (string) $amountMinor],
        'fees' => [['amount' => ['cur' => 'PHP', 'num' => (string) $amountMinor]]],
    ];
    $recovered = false;
    Http::fake([
        'https://netbank-escrow.test/token' => Http::response(['access_token' => 'fixture-access-token']),
        'https://netbank-escrow.test/v1/transactions' => Http::response(['status' => 'Pending', 'transaction_id' => $transaction]),
        'https://netbank-escrow.test/v1/transactions/'.$transaction => fn () => Http::response($splitStatus ? [...$detail, 'type' => 'Credit', 'status' => 'Pending'] : $detail),
        'https://netbank-escrow.test/v1/accounts/'.$source.'/transactions?*' => Http::response(['result' => [[...$detail, 'type' => 'Debit']]]),
        'https://netbank-escrow.test/v1/accounts/'.$escrow.'/transactions?*' => function () use ($scenario, &$recovered, $detail) {
            $credit = [...$detail, 'type' => 'Credit'];

            return match (true) {
                in_array($scenario, ['5BAQ pending credit', '5BAQ other owner'], true) && ! $recovered => Http::response(['result' => [[...$credit, 'status' => 'Pending']]]),
                $scenario === '5BAQ Collect fallback' => Http::response(['result' => [$detail]]),
                $scenario === '5BAQ wrong route' => Http::response(['result' => [[...$credit, 'destination_account' => ['account_number' => '113-001-00007-3']]]]),
                $scenario === '5BAQ duplicate credit' => Http::response(['result' => [$credit, $credit]]),
                $scenario === 'outage' && ! $recovered => Http::response([], 503),
                $scenario === 'debit only' || ($scenario === 'delayed credit' && ! $recovered) => Http::response(['result' => []]),
                $scenario === 'conflicting credit' => Http::response(['result' => [[...$credit, 'amount' => ['cur' => 'PHP', 'num' => '14999']]]]),
                $scenario === 'duplicate credit' => Http::response(['result' => [$credit, $credit]]),
                default => Http::response(['result' => [$credit]]),
            };
        },
    ]);

    $job = new AdvanceReserveIssuanceJob($transfer->id);
    $advance = app(AdvanceReserveBackedIssuance::class);
    $job->handle($advance);
    expect($transfer->refresh()->status)->toBe('pending')->and($transfer->voucher_id)->toBeNull();
    if ($scenario === '5BAQ other owner') {
        config()->set('x-change.reserve_transfer.immediate_submission.owner_id', '999999');
    }
    $job->handle($advance);
    if ($scenario !== 'exact settlement') {
        expect($transfer->refresh()->status)->toBe('pending')
            ->and($transfer->treasury_posted_at)->toBeNull()->and($transfer->voucher_id)->toBeNull();
    }
    if ($scenario === '5BAQ pending credit') {
        $escrowCheck = app(CheckReserveEscrow::class);
        expect($escrowCheck->latest($transfer)['evidence_outcome'])->toBe('credit_pending')
            ->and($escrowCheck->debitVerifiedForCollect($transfer))->toBeTrue();

        $lock = Cache::lock('x-change:reserve-escrow-check:'.$transfer->id.':lock', 30);
        expect($lock->get())->toBeTrue();
        try {
            $this->travel(15)->seconds();
            $job->handle($advance);
            expect($transfer->refresh()->status)->toBe('pending');
        } finally {
            $lock->release();
        }
    }
    if ($scenario === '5BAQ Collect fallback') {
        $operator = actingAsTestUser(0);
        foreach ([TreasuryOperatorCapability::ViewReconciliation, TreasuryOperatorCapability::ConfirmOutboundEscrow] as $capability) {
            TreasuryOperatorAuthorization::query()->create([
                'operator_type' => $operator->getMorphClass(), 'operator_id' => $operator->getKey(),
                'capability' => $capability->value, 'authorization_reference' => 'fixture-5baq:'.$capability->value,
                'valid_from' => now()->subMinute(),
            ]);
        }
        $this->postJson(route('x-change.cockpit.treasury.escrow.confirm-collect', ['reference' => $transfer->reference]), [
            'transaction_id' => $transaction, 'amount' => '100.00', 'destination' => $escrow, 'collect_confirmed' => true,
        ])->assertRedirect();
    }
    $recovered = true;
    $this->travel(61)->seconds();
    $job->handle($advance);
    $job->handle($advance);

    $issued = in_array($scenario, ['exact settlement', 'delayed credit', 'outage', '5BAQ pending credit', '5BAQ Collect fallback'], true);
    expect($transfer->refresh()->status)->toBe($issued ? 'issued' : 'pending')
        ->and($transfer->collect_confirmation['state'] ?? null)->toBe($scenario === '5BAQ Collect fallback' ? 'verified' : null)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.treasury_posted')->count())->toBe((int) $issued)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.pay_code_issued')->count())->toBe((int) $issued);
    if ($issued) {
        expect(app(VoucherBankSourceSnapshot::class)->forVoucher(Voucher::query()->findOrFail($transfer->voucher_id))['account_number'])->toBe($escrow);
    }
    $submissions = Http::recorded(fn ($request) => $request->method() === 'POST' && $request->url() === 'https://netbank-escrow.test/v1/transactions');
    expect($submissions)->toHaveCount(1)
        ->and($submissions->first()[0]['source_account_number'])->toBe($source)
        ->and($submissions->first()[0]['destination_account']['account_number'])->toBe($escrow)
        ->and(config('x-change.reserve_transfer.live_submission_enabled'))->toBeFalse()
        ->and(config('x-change.reserve_transfer.returns_enabled'))->toBeFalse();
})->with(['exact settlement', 'delayed credit', 'debit only', 'conflicting credit', 'duplicate credit', 'outage', '5BAQ pending credit', '5BAQ wrong route', '5BAQ duplicate credit', '5BAQ other owner', '5BAQ Collect fallback']);

it('proxies only a check for the commissioned owner and current sandbox allocation', function (): void {
    Http::preventStrayRequests();
    $owner = actingAsTestUser();
    $reference = 'rsv-'.str_repeat('a', 32);
    $endpoint = 'https://payout-escrow.test/api/x/v1/sandbox-escrow';
    $path = '/x/cockpit/quick-generate/sandbox-escrow';
    $check = $path.'/'.$reference.'/check-escrow';
    $upstream = $endpoint.'/'.$reference.'/check-escrow';
    config()->set('x-change.reserve_transfer.sandbox_client', [
        'owner_id' => (string) $owner->id, 'reference' => $reference, 'endpoint' => $endpoint,
        'credential' => str_repeat('b', 64), 'capability' => str_repeat('c', 64),
    ]);
    Http::fake([$upstream => Http::response([
        'reference' => $reference, 'status' => 'processing', 'can_check_escrow' => true,
    ])]);

    $this->postJson(str_replace($reference, 'rsv-'.str_repeat('d', 32), $check))->assertNotFound();
    $this->actingAs(actingAsTestUser())->postJson($check)->assertNotFound();
    Http::assertNothingSent();

    $this->actingAs($owner)->postJson($check)->assertOk()
        ->assertJsonPath('check_url', $check)->assertJsonPath('status_url', $path)
        ->assertJsonMissingPath('can_check_escrow');
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->url() === $upstream);
});

it('runs the authenticated two-ledger sandbox escrow lifecycle', function (string $scenario): void {
    expect(app()->environment('testing'))->toBeTrue()
        ->and(DB::connection()->getDatabaseName())->toBe(':memory:');

    app()->singleton('emi.account-transfer.two-ledger.netbank', fn () => new NetbankAccountTransferProvider(
        app(NetbankFundingApiClient::class), requireBothLedgers: true,
    ));
    $disburseOnly = str_starts_with($scenario, 'disburse ');
    if ($disburseOnly) {
        app()->singleton('emi.account-transfer.sandbox-disburse-detail.netbank', fn () => new NetbankAccountTransferProvider(
            app(NetbankFundingApiClient::class), useSandboxDisburseDetail: true,
        ));
    }
    Http::preventStrayRequests();
    Queue::fake();
    $source = '113-001-00006-8';
    $escrow = '113-001-00001-9';
    [$owner, $assignment] = setupReserveHoldFixture(0, $source, $escrow);
    FundingDestinationPreference::query()->create([
        'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->id, 'provider_code' => 'netbank',
        'mode' => 'dedicated', 'provider_account_link_id' => $assignment->provider_account_link_id,
    ]);
    config()->set([
        'x-change.commercial.enabled' => true,
        'x-change.commercial.billing.mode' => 'billable',
        'x-change.reserve_transfer.enabled' => true,
        'x-change.reserve_transfer.live_submission_enabled' => false,
        'x-change.reserve_transfer.returns_enabled' => false,
        'x-change.reserve_transfer.provider_class' => NetbankAccountTransferProvider::class,
        'x-change.reserve_transfer.manual_return_account_links' => [(string) $assignment->provider_account_link_id],
        'x-change.reserve_transfer.immediate_submission' => [
            'enabled' => true, 'owner_id' => (string) $owner->id,
            'account_link_id' => (string) $assignment->provider_account_link_id,
            'source_account' => $source, 'destination_account' => $escrow,
        ],
        'x-change.reserve_transfer.destination_bank_code' => 'NETBANK',
        'x-change.issuance_funding.on_demand.enabled' => false,
        'x-change.provider_runtime.default_provider' => 'netbank',
        'payment-gateway.netbank.funding.corporate_account_name' => 'Fixture Shared Escrow',
        'payment-gateway.netbank.funding.api_url' => 'https://netbank-escrow.test',
        'payment-gateway.netbank.funding.token_url' => 'https://netbank-escrow.test/token',
        'payment-gateway.netbank.funding.client_id' => 'fixture-0068',
        'payment-gateway.netbank.funding.client_secret' => 'fixture-only-credentials',
        'payment-gateway.netbank.funding.account_transactions_endpoint' => '/v1/accounts/{account_number}/transactions',
    ]);
    provisionTestCommercialOfferings();
    $principal = $scenario === 'disburse approved 35' ? 3500 : 2500;
    $payload = validPayCodePayload($principal / 100);
    $fee = app(EstimatePayCodeCost::class)->handle($payload)->customer_charge_minor;
    expect($fee)->toBeGreaterThan(0);
    $required = $principal + $fee;
    fundTestUserClientFunds($owner, $required);
    $credential = str_repeat('b', 64);
    $capability = str_repeat('c', 64);
    config()->set([
        'x-change.reserve_transfer.sandbox_peer' => [
            'identity' => 'isolated-sandbox',
            'credential_digest' => hash('sha256', $credential),
        ],
        'database.connections.sandbox_fixture' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    ]);
    $sandbox = DB::connection('sandbox_fixture');
    $sandbox->statement('create table client_funds (amount_minor integer not null)');
    $sandbox->statement('create table allocation_receipts (reference varchar(80) primary key, claimed_at integer not null)');

    $inventory = app(TreasuryInventoryOperationContract::class);
    $inventory->registerInventory(new TreasuryInventoryData(
        'inventory:netbank:vca-cash', 'cash_at_bank', 'PHP', 0, 'requested', 'fixture-inventory-0068', 'resource:netbank:corporate-vca',
    ));
    $inventory->recognize(new TreasuryInventoryRecognitionData(
        'fixture-funds-0068', 'inventory:netbank:vca-cash', 'resource:netbank:corporate-vca',
        $required, 'PHP', 'requested', 'fixture-funds-0068', externalReference: 'fixture-deposit-0068',
    ));

    $service = app(AllocateSandboxEscrow::class);
    if ($scenario === 'disburse approved 35') {
        // A PHP 35 instruction alone cannot enlarge a PHP 25 approval.
        expect(fn () => $service->hold($owner, $assignment->provider_account_link_id, 'isolated-sandbox', $capability, $fee, $payload, acceptedPrincipalMinor: 2500))
            ->toThrow(RuntimeException::class, 'does not match the reserved transfer');
        expect(ReserveTransfer::query()->count())->toBe(0)
            ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe($required);
    }
    $transfer = $service->hold($owner, $assignment->provider_account_link_id, 'isolated-sandbox', $capability, $fee, $payload, operatorReference: 'fixture-operator:7', acceptedPrincipalMinor: $principal);
    if ($scenario === 'zero fee') {
        $legacyAllocation = $transfer->sandbox_allocation;
        unset($legacyAllocation['principal_minor']);
        $transfer->forceFill(['sandbox_allocation' => $legacyAllocation])->save();
    }
    expect($service->hold($owner, $assignment->provider_account_link_id, 'isolated-sandbox', $capability, $fee, $payload, acceptedPrincipalMinor: $principal)->id)->toBe($transfer->id);
    if ($scenario === 'disburse approved 35') {
        expect($transfer->sandbox_allocation['principal_minor'])->toBe(3500);
        expect(fn () => $service->hold($owner, $assignment->provider_account_link_id, 'isolated-sandbox', $capability, $fee, validPayCodePayload(25)))
            ->toThrow(RuntimeException::class, 'different instructions');
    }
    expect(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(0);
    expect(fn () => app(PrepareReserveBackedIssuance::class)->prepareSelected(
        $owner, $assignment->provider_account_link_id, $principal, 'PHP', 'another-payout-issuance', $payload,
    ))->toThrow(BalanceIsEmpty::class);
    $url = 'https://payout-escrow.test'.route('x-change.api.sandbox-escrow', [
        'reference' => $transfer->reference, 'operation' => 'claim',
    ], false);
    $headers = ['Authorization' => 'Bearer '.$credential, 'X-Escrow-Allocation' => $capability];
    $submit = substr($url, 0, -strlen('claim')).'submit';
    $status = substr($url, 0, -strlen('claim')).'status';
    $this->postJson($url)->assertNotFound();
    $this->postJson($url, [], [...$headers, 'X-Escrow-Allocation' => str_repeat('a', 64)])->assertNotFound();
    $this->postJson($submit, [], $headers)->assertNotFound();
    $check = substr($url, 0, -strlen('claim')).'check-escrow';
    $this->postJson($check, [], $headers)->assertNotFound();
    if ($scenario === 'disburse approved 35') {
        $approved = $transfer->sandbox_allocation;
        $transfer->forceFill(['sandbox_allocation' => [...$approved, 'principal_minor' => 2500]])->save();
        $this->postJson($url, [], $headers)->assertNotFound();
        $transfer->forceFill(['sandbox_allocation' => $approved])->save();
    }
    $claim = $this->postJson($url, [], $headers)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
    $this->postJson($check, [], $headers)->assertConflict();
    expect($claim['amount_minor'])->toBe($principal)->and($claim['fee_minor'])->toBe($fee);
    $sandbox->table('allocation_receipts')->insert(['reference' => $transfer->reference, 'claimed_at' => $claim['claimed_at']]);
    $this->postJson($url, [], $headers)->assertOk()->assertExactJson($claim);
    $this->artisan('xchange:reserve:dispatch-issuances')->assertSuccessful();
    Queue::assertNotPushed(AdvanceReserveIssuanceJob::class);
    config()->set('x-change.reserve_transfer.sandbox_client', [
        'owner_id' => (string) $owner->getKey(), 'endpoint' => substr($url, 0, -strlen('/'.$transfer->reference.'/claim')),
        'reference' => $transfer->reference, 'credential' => $credential, 'capability' => $capability,
    ]);
    $payoutConnection = DB::getDefaultConnection();
    Http::fake(['https://payout-escrow.test/*' => function ($outbound) use ($headers, $transfer, $payoutConnection) {
        expect($outbound->header('Authorization'))->toBe([$headers['Authorization']])
            ->and($outbound->header('X-Escrow-Allocation'))->toBe([$headers['X-Escrow-Allocation']]);
        $request = Request::create($outbound->url(), 'POST', server: [
            'HTTP_AUTHORIZATION' => $headers['Authorization'],
            'HTTP_X_ESCROW_ALLOCATION' => $headers['X-Escrow-Allocation'],
        ]);
        DB::setDefaultConnection($payoutConnection);
        try {
            $response = app()->call(app(SandboxEscrowController::class), [
                'request' => $request, 'reference' => $transfer->reference,
                'operation' => basename($request->path()),
            ]);

            return Http::response($response->getContent(), $response->getStatusCode(), ['Content-Type' => 'application/json']);
        } finally {
            DB::setDefaultConnection('sandbox_fixture');
        }
    }]);
    $sandboxRequest = Request::create('/x/cockpit/quick-generate/sandbox-escrow', 'POST');
    $sandboxRequest->setUserResolver(fn () => $owner);
    DB::setDefaultConnection('sandbox_fixture');
    try {
        $projected = app(CockpitSandboxEscrowController::class)($sandboxRequest);
    } finally {
        DB::setDefaultConnection($payoutConnection);
    }
    expect($projected->getData(true)['status'])->toBe('processing')
        ->and($projected->getData(true)['status_url'])->toBe('/x/cockpit/quick-generate/sandbox-escrow')
        ->and($projected->getContent())->not->toContain($capability, $credential);

    $this->postJson($submit, [], $headers)->assertOk()->assertJsonPath('reference', $transfer->reference);
    $this->artisan('xchange:reserve:dispatch-issuances')->assertSuccessful();
    Queue::assertPushed(AdvanceReserveIssuanceJob::class, 1);

    $transaction = $disburseOnly ? '527670806' : '90000680019';
    $detail = [
        'transaction_id' => $transaction, 'status' => 'Settled', 'reference_id' => $transfer->reference,
        'source_account' => ['account_number' => $source], 'customer_id' => '1234',
        'destination_account' => ['account_number' => $escrow], 'settlement_rail' => 'DIRECT',
        'amount' => ['cur' => 'PHP', 'num' => (string) $principal],
        'fees' => [['amount' => ['cur' => 'PHP', 'num' => in_array($scenario, ['principal echo', 'disburse echo'], true) ? (string) $principal : '0']]],
    ];
    $mismatch = str_starts_with($scenario, 'disburse wrong');
    $detail = match ($scenario) {
        'disburse wrong reference' => [...$detail, 'reference_id' => 'another-reserve'],
        'disburse wrong amount' => [...$detail, 'amount' => ['cur' => 'PHP', 'num' => '2499']],
        'disburse wrong customer' => [...$detail, 'customer_id' => 'another-customer'],
        default => $detail,
    };
    $recovered = false;
    $executed = [];
    $attempts = 0;
    Http::fake([
        'https://netbank-escrow.test/token' => Http::response(['access_token' => 'fixture-access-token']),
        'https://netbank-escrow.test/v1/transactions' => function ($request) use (&$executed, &$attempts, $transaction, $scenario) {
            $key = $request->header('Idempotency-Key')[0] ?? null;
            expect($key)->not->toBeNull();
            $executed[$key] = $request['reference_id'];
            $attempts++;

            return in_array($scenario, ['lost bank response', 'worker interrupted'], true) && $attempts === 1
                ? Http::response([], 503)
                : Http::response(['status' => 'Pending', 'transaction_id' => $transaction]);
        },
        'https://netbank-escrow.test/v1/transactions/'.$transaction => fn () => Http::response($detail),
        'https://netbank-escrow.test/v1/accounts/'.$source.'/transactions?*' => Http::response(['result' => [[...$detail, 'type' => 'Debit']]]),
        'https://netbank-escrow.test/v1/accounts/'.$escrow.'/transactions?*' => function () use ($scenario, &$recovered, $detail) {
            $credit = [...$detail, 'type' => 'Credit'];

            return match (true) {
                $scenario === 'outage' && ! $recovered => Http::response([], 503),
                $scenario === 'debit only' || ($scenario === 'delayed credit' && ! $recovered) => Http::response(['result' => []]),
                $scenario === 'conflicting credit' => Http::response(['result' => [[...$credit, 'amount' => ['cur' => 'PHP', 'num' => '2499']]]]),
                $scenario === 'duplicate credit' => Http::response(['result' => [$credit, $credit]]),
                default => Http::response(['result' => [$credit]]),
            };
        },
    ]);

    $job = new AdvanceReserveIssuanceJob($transfer->id);
    $advance = app(AdvanceReserveBackedIssuance::class);
    $job->handle($advance);
    if ($scenario === 'worker interrupted') {
        // Emulate the last persisted state if the process stopped before saving the lost response.
        $transfer->refresh()->forceFill(['status' => 'submitting'])->save();
        $this->travel(10)->minutes();
        (new AdvanceReserveIssuanceJob($transfer->id))->handle($advance);
    }
    if (in_array($scenario, ['lost bank response', 'worker interrupted'], true)) {
        expect($transfer->refresh()->status)->toBe('uncertain');
        $this->postJson($submit, [], $headers)->assertOk()->assertJsonPath('status', 'processing');
        (new AdvanceReserveIssuanceJob($transfer->id))->handle($advance);
    }
    expect($transfer->refresh()->status)->toBe('pending')->and($transfer->voucher_id)->toBeNull();
    $this->postJson($status, [], $headers)->assertOk()->assertJsonPath('can_check_escrow', true)->assertJsonMissingPath('check_url');
    $this->postJson($check, [], [...$headers, 'X-Escrow-Allocation' => str_repeat('a', 64)])->assertNotFound();
    $this->postJson($check, [], $headers)->assertOk();

    if ($disburseOnly) {
        expect($transfer->refresh()->status)->toBe($mismatch ? 'review_required' : 'issued');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/accounts/'));
    }
    if (in_array($scenario, ['delayed credit', 'debit only', 'conflicting credit', 'duplicate credit', 'outage'], true)) {
        expect($transfer->refresh()->status)->toBe('pending')
            ->and($transfer->treasury_posted_at)->toBeNull()->and($transfer->voucher_id)->toBeNull();
    }
    $recovered = true;
    $this->travel(61)->seconds();
    $job->handle($advance);
    $job->handle($advance);

    $issued = in_array($scenario, ['disburse approved 35', 'disburse settled', 'disburse echo', 'zero fee', 'principal echo', 'delayed credit', 'outage', 'lost bank response', 'worker interrupted'], true);
    expect($transfer->refresh()->status)->toBe($issued ? 'issued' : ($mismatch ? 'review_required' : 'pending'))
        ->and($transfer->collect_confirmation)->toBeNull()
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.treasury_posted')->count())->toBe((int) $issued)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.pay_code_issued')->count())->toBe((int) $issued);
    expect(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.hold_created')->count())->toBe(1)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.sandbox_claimed')->sole()->actor_id)->toBe('isolated-sandbox')
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.sandbox_submission_authorized')->sole()->payload['operator_id'])->toBe('fixture-operator:7');
    expect($sandbox->table('client_funds')->count())->toBe(0)
        ->and($sandbox->table('allocation_receipts')->count())->toBe(1)
        ->and($executed)->toHaveCount(1);
    $this->postJson($status, [], $headers)->assertOk()->assertJsonPath('reference', $transfer->reference);
    if ($issued) {
        $code = Voucher::query()->findOrFail($transfer->voucher_id)->code;
        $this->postJson($submit, [], $headers)->assertOk()->assertJsonPath('pay_code', $code)->assertJsonPath('voucher.code', $code);
        expect(Voucher::query()->count())->toBe(1);
        expect(app(VoucherBankSourceSnapshot::class)->forVoucher(Voucher::query()->findOrFail($transfer->voucher_id))['account_number'])->toBe($escrow);
    }
    if ($disburseOnly) {
        $posting = TreasuryPositionOperation::query()->where('operation_reference', 'reserve-transfer-in:'.hash('sha256', $transfer->reference));
        expect($posting->count())->toBe((int) $issued);
        if ($issued) {
            expect($posting->sole()->amount_minor)->toBe($principal);
        }
    }
    if ($disburseOnly && $issued) {
        expect($transfer->bank_evidence_ciphertext['settlement_basis'])->toBe('settled_disburse_detail');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/accounts/'));
    }
    $submissions = Http::recorded(fn ($request) => $request->method() === 'POST' && $request->url() === 'https://netbank-escrow.test/v1/transactions');
    expect($submissions)->toHaveCount(in_array($scenario, ['lost bank response', 'worker interrupted'], true) ? 2 : 1)
        ->and($submissions->first()[0]['amount']['num'])->toBe((string) $principal)
        ->and($submissions->first()[0]['source_account_number'])->toBe($source)
        ->and($submissions->first()[0]['destination_account']['account_number'])->toBe($escrow)
        ->and(config('x-change.reserve_transfer.live_submission_enabled'))->toBeFalse()
        ->and(config('x-change.reserve_transfer.returns_enabled'))->toBeFalse();
})->with(['disburse approved 35', 'disburse settled', 'disburse echo', 'disburse wrong reference', 'disburse wrong amount', 'disburse wrong customer', 'zero fee', 'principal echo', 'delayed credit', 'debit only', 'conflicting credit', 'duplicate credit', 'outage', 'lost bank response', 'worker interrupted']);

it('allocates one 0068 sandbox authorization across two isolated ledgers', function (string $scenario): void {
    Http::preventStrayRequests();
    Queue::fake();
    [$owner, $assignment] = setupReserveHoldFixture($scenario === 'insufficient fee' ? 2999 : 3000, '113-001-00006-8', '113-001-00001-9');
    FundingDestinationPreference::query()->create([
        'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->id, 'provider_code' => 'netbank',
        'mode' => 'dedicated', 'provider_account_link_id' => $assignment->provider_account_link_id,
    ]);
    config()->set([
        'x-change.reserve_transfer.enabled' => true,
        'x-change.reserve_transfer.live_submission_enabled' => false,
        'x-change.reserve_transfer.returns_enabled' => false,
        'x-change.reserve_transfer.manual_return_account_links' => [(string) $assignment->provider_account_link_id],
        'x-change.reserve_transfer.immediate_submission' => [
            'enabled' => true, 'owner_id' => (string) $owner->id,
            'account_link_id' => (string) $assignment->provider_account_link_id,
            'source_account' => '113-001-00006-8', 'destination_account' => '113-001-00001-9',
        ],
        'x-change.reserve_transfer.destination_bank_code' => 'NETBANK',
        'payment-gateway.netbank.funding.corporate_account_name' => 'Fixture Shared Escrow',
        'database.connections.sandbox_fixture' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ],
    ]);
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 30, customer_charge_minor: 500));
    app()->instance(EstimatePayCodeCost::class, $estimate);
    $sandbox = DB::connection('sandbox_fixture');
    $sandbox->statement('create table client_funds (amount_minor integer not null)');
    $sandbox->statement('create table allocation_receipts (reference varchar(80) primary key, claimed_at integer not null)');

    $action = app(AllocateSandboxEscrow::class);
    $capability = str_repeat('a', 64);
    $allocate = fn () => $action->hold($owner, $assignment->provider_account_link_id, 'isolated-sandbox', $capability, 500, validPayCodePayload(25));
    $balances = app(TreasuryAccountBalanceReadModel::class);
    $payoutFunds = fn () => $balances->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP');

    if ($scenario === 'insufficient fee') {
        expect($allocate)->toThrow(InsufficientFunds::class);
        expect($payoutFunds())->toBe(2999)->and(ReserveTransfer::query()->count())->toBe(0);
        Http::assertNothingSent();

        return;
    }

    expect(fn () => $action->hold($owner, $assignment->provider_account_link_id, 'isolated-sandbox', $capability, 499, validPayCodePayload(25)))
        ->toThrow(RuntimeException::class, 'fee has changed');
    expect($payoutFunds())->toBe(3000)->and(ReserveTransfer::query()->count())->toBe(0);

    $reserve = $allocate();
    expect(fn () => app(PrepareReserveBackedIssuance::class)->prepareSelected(
        $owner, $assignment->provider_account_link_id, 2500, 'PHP', 'competing-payout-issuance', validPayCodePayload(25),
    ))->toThrow(BalanceIsEmpty::class);
    expect($allocate()->id)->toBe($reserve->id)
        ->and($reserve->status)->toBe('sandbox_allocated')
        ->and($reserve->amount_minor)->toBe(2500)
        ->and($reserve->fee_minor)->toBe(500)
        ->and($payoutFunds())->toBe(0);
    $this->artisan('xchange:reserve:dispatch-issuances')->assertSuccessful();
    Queue::assertNotPushed(AdvanceReserveIssuanceJob::class);
    $bank = Mockery::mock(AccountTransferProvider::class);
    $bank->shouldNotReceive('submit');
    (new AdvanceReserveIssuanceJob($reserve->id))->handle(app(AdvanceReserveBackedIssuance::class));

    if ($scenario === 'expired unclaimed') {
        $this->travel(11)->minutes();
        expect(fn () => $action->claim($reserve->reference, 'isolated-sandbox', $capability))->toThrow(RuntimeException::class);
        expect($action->releaseExpiredUnclaimed($reserve->reference)->status)->toBe('released')
            ->and($action->releaseExpiredUnclaimed($reserve->reference)->status)->toBe('released')
            ->and($payoutFunds())->toBe(3000);
    } else {
        expect(fn () => $action->claim($reserve->reference, 'different-sandbox', $capability))->toThrow(RuntimeException::class);
        expect(fn () => $action->claim($reserve->reference, 'isolated-sandbox', str_repeat('b', 64)))->toThrow(RuntimeException::class);
        $receipt = $action->claim($reserve->reference, 'isolated-sandbox', $capability);
        $sandbox->table('allocation_receipts')->insertOrIgnore(['reference' => $receipt['reference'], 'claimed_at' => $receipt['claimed_at']]);
        $this->travel(11)->minutes();
        $replay = $action->claim($reserve->reference, 'isolated-sandbox', $capability);
        $sandbox->table('allocation_receipts')->insertOrIgnore(['reference' => $replay['reference'], 'claimed_at' => $replay['claimed_at']]);
        expect($replay)->toBe($receipt)->and($sandbox->table('allocation_receipts')->count())->toBe(1)
            ->and($payoutFunds())->toBe(0);
        expect(fn () => $action->releaseExpiredUnclaimed($reserve->reference))->toThrow(RuntimeException::class);
    }
    expect($sandbox->table('client_funds')->sum('amount_minor'))->toBe(0)
        ->and($reserve->refresh()->submitted_at)->toBeNull()
        ->and($reserve->voucher_id)->toBeNull()
        ->and(config('x-change.reserve_transfer.live_submission_enabled'))->toBeFalse()
        ->and(config('x-change.reserve_transfer.returns_enabled'))->toBeFalse();
    Http::assertNothingSent();
})->with(['claimed', 'expired unclaimed', 'insufficient fee']);

it('fences concurrent payout spending while the sandbox allocation commits', function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true) || ! function_exists('pcntl_fork')) {
        test()->markTestSkipped('Requires a dedicated row-locking fixture database and pcntl.');
    }

    Http::preventStrayRequests();
    Queue::fake();
    [$owner, $assignment] = setupReserveHoldFixture(3000, '113-001-00006-8', '113-001-00001-9');
    FundingDestinationPreference::query()->create([
        'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->id, 'provider_code' => 'netbank',
        'mode' => 'dedicated', 'provider_account_link_id' => $assignment->provider_account_link_id,
    ]);
    config()->set([
        'x-change.reserve_transfer.enabled' => true,
        'x-change.reserve_transfer.live_submission_enabled' => false,
        'x-change.reserve_transfer.returns_enabled' => false,
        'x-change.reserve_transfer.destination_bank_code' => 'NETBANK',
        'x-change.reserve_transfer.manual_return_account_links' => [(string) $assignment->provider_account_link_id],
        'x-change.reserve_transfer.immediate_submission' => [
            'enabled' => true, 'owner_id' => (string) $owner->id,
            'account_link_id' => (string) $assignment->provider_account_link_id,
            'source_account' => '113-001-00006-8', 'destination_account' => '113-001-00001-9',
        ],
        'payment-gateway.netbank.funding.corporate_account_name' => 'Fixture Shared Escrow',
    ]);
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 30, customer_charge_minor: 500));
    app()->instance(EstimatePayCodeCost::class, $estimate);
    $positions = app(TreasuryAccountPortfolioProvisioningContract::class)->provision($owner, ['netbank-primary'])->positions;
    $client = collect($positions)->first(fn ($position) => $position->purpose === TreasuryPositionPurpose::ClientFunds);
    $reserve = collect($positions)->first(fn ($position) => $position->purpose === TreasuryPositionPurpose::PayCodeReserve);
    // A fresh worker has no inherited bookkeeper balances. Preserve the wallet lock ownership markers.
    $ledgerIds = TreasuryPosition::query()->whereIn('position_reference', [$client->positionReference, $reserve->positionReference])
        ->pluck('internal_ledger_id');
    foreach (Wallet::query()->findMany($ledgerIds) as $wallet) {
        app(BookkeeperServiceInterface::class)->forget($wallet);
    }
    DB::disconnect();
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($pair)->not->toBeFalse();
    [$parent, $child] = $pair;
    $pid = pcntl_fork();
    expect($pid)->not->toBe(-1);
    if ($pid === 0) {
        fclose($parent);
        DB::purge();
        fread($child, 1);
        fwrite($child, '1');
        try {
            app(TreasuryPositionOperationContract::class)->reserve(new TreasuryPositionReservationData(
                operationReference: 'competing-payout-hold',
                sourcePositionReference: $client->positionReference,
                destinationPositionReference: $reserve->positionReference,
                amountMinor: 2500,
                currency: 'PHP',
                idempotencyKey: 'competing-payout-hold',
                externalReference: 'competing-payout',
            ));
            fwrite($child, 'unexpectedly_spent');
        } catch (BalanceIsEmpty|InsufficientFunds) {
            fwrite($child, 'held');
        } catch (Throwable $failure) {
            fwrite($child, get_class($failure).': '.$failure->getMessage());
        }
        fclose($child);
        exit(0);
    }

    fclose($child);
    stream_set_timeout($parent, 10);
    try {
        DB::transaction(function () use ($owner, $assignment, $parent): void {
            app(AllocateSandboxEscrow::class)->hold(
                $owner, $assignment->provider_account_link_id, 'isolated-sandbox', str_repeat('f', 64), 500, validPayCodePayload(25),
            );
            fwrite($parent, '1');
            expect(fread($parent, 1))->toBe('1');
        });
        expect(stream_get_contents($parent))->toBe('held');
    } finally {
        fclose($parent);
        pcntl_waitpid($pid, $status);
    }
    expect(ReserveTransfer::query()->sole()->status)->toBe('sandbox_allocated')
        ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(0);
    Http::assertNothingSent();
});

it('reserves and authorizes a commissioned sandbox Issue click exactly once', function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    [$owner, $assignment] = setupReserveHoldFixture(4450, '113-001-00006-8', '113-001-00001-9');
    $link = (string) $assignment->provider_account_link_id;
    FundingDestinationPreference::query()->create([
        'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->id, 'provider_code' => 'netbank',
        'mode' => 'dedicated', 'provider_account_link_id' => $link,
    ]);
    $credential = str_repeat('b', 64);
    $headers = ['Authorization' => 'Bearer '.$credential, 'X-Sandbox-Owner' => '17', 'X-Escrow-Allocation' => str_repeat('a', 64)];
    config()->set([
        'x-change.reserve_transfer.enabled' => true, 'x-change.reserve_transfer.live_submission_enabled' => false,
        'x-change.reserve_transfer.returns_enabled' => false, 'x-change.reserve_transfer.destination_bank_code' => 'NETBANK',
        'x-change.reserve_transfer.manual_return_account_links' => [$link],
        'x-change.reserve_transfer.immediate_submission' => ['enabled' => true, 'owner_id' => (string) $owner->id,
            'account_link_id' => $link, 'source_account' => '113-001-00006-8', 'destination_account' => '113-001-00001-9'],
        'x-change.reserve_transfer.sandbox_peer' => ['identity' => 'fixture', 'credential_digest' => hash('sha256', $credential),
            'auto_account_link_id' => $link],
        'payment-gateway.netbank.funding.corporate_account_name' => 'Fixture Escrow',
    ]);
    $url = 'https://payout-escrow.test'.route('x-change.api.sandbox-escrow.automatic', ['operation' => 'issue'], false);
    $terms = ['order' => '00d76ab4-ee03-4060-a951-942e05b7aa2c', 'principal_minor' => 3500, 'fee_minor' => 950];
    $this->postJson($url, $terms, $headers)->assertNotFound();
    config()->set('x-change.reserve_transfer.sandbox_peer.auto_actor_id', '17');
    $this->postJson($url, $terms, [...$headers, 'X-Sandbox-Owner' => '18'])->assertNotFound();
    $this->postJson($url, $terms, [...$headers, 'Authorization' => 'Bearer invalid'])->assertNotFound();
    app()->singleton('emi.account-transfer.two-ledger.netbank', fn () => Mockery::mock(AccountTransferProvider::class));
    $estimate = Mockery::mock(EstimatePayCodeCost::class);
    $estimate->shouldReceive('handle')->andReturn(new PricingEstimateData(currency: 'PHP', total: 9.5, customer_charge_minor: 950));
    app()->instance(EstimatePayCodeCost::class, $estimate);

    $this->postJson(str_replace('/issue', '/quote', $url), ['principal_minor' => 3500], $headers)
        ->assertOk()->assertExactJson(['principal_minor' => 3500, 'fee_minor' => 950]);
    $this->postJson($url, [...$terms, 'fee_minor' => 0], $headers)->assertUnprocessable();
    $this->postJson($url, [...$terms, 'principal_minor' => 3501], $headers)->assertUnprocessable();
    expect(ReserveTransfer::query()->count())->toBe(0);
    $balance = fn () => app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP');
    expect($balance())->toBe(4450);

    $reference = $this->postJson($url, $terms, $headers)->assertOk()->json('reference');
    $this->postJson($url, $terms, $headers)->assertOk()->assertJsonPath('reference', $reference);
    $this->postJson($url, [...$terms, 'principal_minor' => 2500], $headers)->assertConflict();
    $reserve = ReserveTransfer::query()->sole();
    expect($reserve->reference)->toBe($reference)->and($reserve->status)->toBe(AllocateSandboxEscrow::SUBMISSION_READY)
        ->and($reserve->fee_minor)->toBe(950)->and($reserve->amount_minor)->toBe(3500)
        ->and($reserve->sandbox_allocation['operator_type'])->toBe('sandbox_actor')
        ->and($reserve->sandbox_allocation['operator_id'])->toBe('peer:fixture:owner:17')
        ->and($reserve->submitted_at)->toBeNull()->and($balance())->toBe(0);
    Queue::assertPushedOn('x-change-issuance', AdvanceReserveIssuanceJob::class, fn ($job) => $job->transferId === $reserve->id);
    Queue::assertPushed(AdvanceReserveIssuanceJob::class, 1);
    $bank = app('emi.account-transfer.two-ledger.netbank');
    $bank->shouldReceive('providerCode')->andReturn('netbank');
    $bank->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, 'immediate-fixture'));
    Queue::pushed(AdvanceReserveIssuanceJob::class)->sole()->handle(app(AdvanceReserveBackedIssuance::class));
    expect($reserve->refresh()->status)->toBe('pending')->and($reserve->provider_transaction_id)->toBe('immediate-fixture');
    Http::assertNothingSent();
});

function prepareGqccOpeningFixture(bool $full): array
{
    $shared = '113-001-00001-9';
    $dedicated = '113-001-00006-8';
    [$owner, $posted] = postedReserveForIssuance(amount: 1700, source: $dedicated, destination: $shared);
    $voucher = app(IssueReserveBackedPayCode::class)->issue($posted, $owner);
    $voucher->forceFill(['code' => 'GQCC'])->save();
    config()->set([
        'payment-gateway.netbank.funding.corporate_account_name' => 'Fixture Shared',
        'x-change.reserve_transfer.destination_bank_code' => 'NETBANK',
        'x-change.reserve_transfer.returns_enabled' => false,
        'payment-gateway.netbank.funding.treasury_connection_accounts' => [
            'netbank-primary' => ['account_number' => $dedicated],
            'netbank-reserve' => ['account_number' => $shared],
        ],
    ]);
    $terminalReason = $full ? 'expired' : 'cancelled';
    if ($full) {
        $voucher->forceFill(['expires_at' => now()->subMinute()])->save();
    }
    app(ReleasePayCodeTerminalReserve::class)->handle($voucher, $terminalReason);
    $return = app(PrepareReserveReturn::class)->prepare($voucher->fresh(), $terminalReason, manual: true);
    $sale = CommercialSale::query()->create([
        'reference' => 'fixture-sale', 'acceptance_event_reference' => 'pay-code-issued:voucher:'.$voucher->id,
        'source_commercial_event_reference' => 'fixture-event', 'buyer_reference' => 'fixture-buyer',
        'quote_reference' => 'fixture-quote', 'catalog_reference' => 'fixture-catalog', 'catalog_version' => 1,
        'waterfall_policy_reference' => 'fixture-policy', 'waterfall_policy_version' => 1,
        'attribution_reference' => 'fixture-attribution', 'attribution_version' => 1,
        'currency' => 'PHP', 'total_price_minor' => 950, 'snapshot_hash' => str_repeat('a', 64), 'snapshot' => [],
        'source_client_funds_position_reference' => 'fixture-source', 'commercial_clearing_position_reference' => 'fixture-clearing',
        'status' => 'posted', 'accepted_at' => now(),
    ]);
    $fee = RevenueSweepRequest::query()->create([
        'commercial_sale_id' => $sale->id, 'policy_version' => 'fixture', 'route' => [],
        'amount_minor' => 950, 'budget_date' => today(), 'status' => 'review_required',
        'submission_day' => $full ? '2026-12-25' : null, 'reason' => $full ? 'ErrorException' : null,
    ]);
    $recipient = actingAsTestUser(0);
    $portfolios = app(TreasuryAccountPortfolioProvisioningContract::class);
    $target = collect($portfolios->provision($recipient, ['netbank-reserve'])->positions)->firstWhere('purpose', TreasuryPositionPurpose::ClientFunds);
    $dedicatedTarget = collect($portfolios->provision($owner, ['netbank-primary'])->positions)->firstWhere('purpose', TreasuryPositionPurpose::ClientFunds);
    $manifest = ['mode' => 'fresh_start_preview', 'currency' => 'PHP', 'accounts' => [
        ['account' => $shared, 'role' => 'shared', 'connection' => 'netbank-reserve', 'retain' => [], 'residual_holder' => $target->principalReference],
        ['account' => $dedicated, 'role' => 'dedicated', 'connection' => 'netbank-primary', 'retain' => [], 'residual_holder' => $dedicatedTarget->principalReference],
    ]];

    return [$shared, $dedicated, $owner, $voucher, $return, $fee, $recipient, $portfolios, $target, $dedicatedTarget, $manifest];
}

it('previews the two-account cutover and closes the GQCC return and fee once', function (bool $full): void {
    app()->bind(TreasuryFreshStartFixtureWriter::class, TreasuryFreshStartFixturePostings::class);
    [$shared, $dedicated, $owner, $voucher, $return, $fee, $recipient, $portfolios, $target, $dedicatedTarget, $manifest] = prepareGqccOpeningFixture($full);
    $seedRows = [];
    if ($full) {
        $arnel = actingAsTestUser(0);
        $arnelPosition = collect($portfolios->provision($arnel, ['netbank-reserve'])->positions)->firstWhere('purpose', TreasuryPositionPurpose::ClientFunds);
        $manifest['accounts'][0]['retain'] = [['principal' => $arnelPosition->principalReference, 'amount' => '20.60']];
        $seed = function ($position, int $amount) use (&$seedRows): void {
            $row = TreasuryPosition::query()->where('position_reference', $position->positionReference)->sole();
            $wallet = Wallet::query()->findOrFail($row->internal_ledger_id);
            Wallet::query()->whereKey($wallet->id)->update(['balance' => $amount]);
            app(BookkeeperServiceInterface::class)->forget($wallet);
            $seedRows[$position->positionReference] = $amount;
        };
        $create = function ($principal, $template, TreasuryPositionPurpose $purpose, string $name) {
            $ref = 'fixture-cutover:'.$name;

            return app(TreasuryPositionProvisioningContract::class)->provision(
                $principal,
                new TreasuryPositionDefinitionData(
                    $ref, $template->principalReference, $ref, $template->settlementResourceReference,
                    'cash_at_bank', 'netbank', $template->connectionReference, 'PHP', 2,
                    $purpose, $template->custodyMode, $template->legalProfile, $template->legalProfileVersion, $ref,
                ),
            );
        };
        $seed($target, 510287);
        $seed($arnelPosition, 2060);
        $seed($dedicatedTarget, 599);
        $dedicatedRevenue = $create($owner, $dedicatedTarget, TreasuryPositionPurpose::ProductRevenue, 'dedicated-product');
        $seed($dedicatedRevenue, 28250);
        foreach ([9390, 70480, 20000] as $amount) {
            $other = actingAsTestUser(0);
            $otherPosition = collect($portfolios->provision($other, ['netbank-reserve'])->positions)->firstWhere('purpose', TreasuryPositionPurpose::ClientFunds);
            $seed($otherPosition, $amount);
        }
        foreach ([
            [TreasuryPositionPurpose::PayCodeReserve, 65550],
            [TreasuryPositionPurpose::BeneficiaryPayoutPayable, 15537],
            [TreasuryPositionPurpose::AccountFundingReserve, 408370],
            [TreasuryPositionPurpose::ProductRevenue, 155570],
            [TreasuryPositionPurpose::RoyaltyPayable, 56120],
        ] as [$purpose, $amount]) {
            $principal = actingAsTestUser(0);
            $template = collect($portfolios->provision($principal, ['netbank-reserve'])->positions)->firstWhere('purpose', TreasuryPositionPurpose::ClientFunds);
            $position = match ($purpose) {
                TreasuryPositionPurpose::PayCodeReserve, TreasuryPositionPurpose::BeneficiaryPayoutPayable => collect($portfolios->provision($principal, ['netbank-reserve'])->positions)->firstWhere('purpose', $purpose),
                default => $create($principal, $template, $purpose, $purpose->value),
            };
            $seed($position, $amount);
        }
        $inventory = app(TreasuryInventoryOperationContract::class);
        $inventory->recognize(new TreasuryInventoryRecognitionData('fixture-shared-opening', 'inventory:reserve', 'resource:reserve', 1315064 - 1700, 'PHP', 'requested', 'fixture-shared-opening', externalReference: 'fixture-seed'));
        $inventory->recognize(new TreasuryInventoryRecognitionData('fixture-dedicated-opening', 'inventory:netbank:vca-cash', 'resource:netbank:corporate-vca', 28849, 'PHP', 'requested', 'fixture-dedicated-opening', externalReference: 'fixture-seed'));

        unset($seedRows[$arnelPosition->positionReference]);
        $seedRows[$target->positionReference] += 1700;
        $entries = [];
        foreach ($seedRows as $ref => $amount) {
            $entries[] = [
                'position' => $ref, 'opening_minor' => $amount,
                'closing_minor' => match ($ref) {
                    $target->positionReference => 670231,
                    $dedicatedTarget->positionReference => 117750,
                    default => 0,
                },
                'disposition' => 'fixture-approved-opening',
            ];
        }
        $manifest['opening_entries'] = ['bank' => ['shared' => 672291, 'dedicated' => 117750], 'positions' => $entries];
    }
    $bank = $this->mock(CheckProviderSourceAccountReadiness::class);
    $balance = fn (int $minor): array => [
        'ready' => true, 'checked' => true, 'freshness_source' => 'authenticated_response_fetch_time', 'available_balance_minor' => $minor, 'currency' => 'PHP', 'fetched_at' => now()->toIso8601String(),
        'raw' => ['available_balance' => ['num' => (string) $minor]],
    ];
    $bank->shouldReceive('handle')->with(null, 'netbank', $shared)->andReturn($balance($full ? 672291 : 1700));
    $bank->shouldReceive('handle')->with(null, 'netbank', $dedicated)->andReturn($balance(1), $balance($full ? 117750 : 0));
    $this->actingAs($owner);
    $path = tempnam(sys_get_temp_dir(), 'cutover-');
    file_put_contents($path, Yaml::dump($manifest));
    try {
        $run = function (bool $execute, string $evidence = 'fixture-review', ?string $feeEvidence = null) use ($path, $return): array {
            $exit = Artisan::call('x-change:treasury:baseline:apply', [
                'path' => $path, '--return' => $return->reference, '--evidence' => $evidence,
                '--execute-fixture' => $execute, '--fee-no-submission-evidence' => $feeEvidence,
            ]);

            return [$exit, json_decode(Artisan::output(), true)];
        };
        $feeEvidence = $full ? 'fixture-budget-claimed-no-bank-submission' : null;
        if ($full) {
            expect(fn () => app(TreasuryFreshStartApply::class)
                ->run($manifest, $return->reference, 'fixture-review', true))
                ->toThrow(DomainException::class, 'requires evidence that it stopped before bank submission');
            expect($return->refresh()->status)->toBe('held')
                ->and($fee->refresh()->status)->toBe('review_required');
        }
        $apply = fn (bool $execute): array => $run($execute, 'fixture-review', $feeEvidence);
        expect($apply(true)[1]['apply'])->toBe('blocked')
            ->and($return->refresh()->status)->toBe('held')->and($fee->refresh()->status)->toBe('review_required');
        [$exit, $preview] = $apply(false);
        expect($exit)->toBe(0)->and($preview['apply'])->toBe('fixture_ready')
            ->and($return->refresh()->status)->toBe('held');
        if ($full) {
            expect($preview['inventory_postings'])->toBe(['shared' => -642773, 'dedicated' => 88901])
                ->and($preview['position_postings_after_gqcc'])->toHaveCount(11);
            $fail = true;
            TreasuryInventoryOperation::creating(function ($operation) use (&$fail): void {
                if ($fail && str_starts_with($operation->operation_reference, 'fresh-start-inventory:')
                    && $operation->amount_minor === 88901) {
                    throw new RuntimeException('Fixture failure after shared inventory posting.');
                }
            });
            expect($run(true)[0])->toBe(1)
                ->and($return->refresh()->status)->toBe('held')
                ->and($fee->refresh()->status)->toBe('review_required')
                ->and($voucher->refresh()->closed_at)->toBeNull()
                ->and(TreasuryPositionOperation::query()->where('operation_reference', 'like', 'fresh-start-%')->count())->toBe(0)
                ->and(TreasuryInventoryOperation::query()->where('operation_reference', 'like', 'fresh-start-%')->count())->toBe(0);
            $fail = false;
            $afterRollback = $apply(false)[1];
            expect($afterRollback['apply'])->toBe('fixture_ready')
                ->and($afterRollback['position_postings_after_gqcc'])->toBe($preview['position_postings_after_gqcc'])
                ->and($afterRollback['inventory_postings'])->toBe($preview['inventory_postings']);

            $retire = fn (): array => app(TreasuryFreshStartApply::class)->run(
                array_diff_key($manifest, ['opening_entries' => true]),
                $return->reference, 'fixture-review', false, $feeEvidence, retireOnly: true,
            );
            expect($retire()['apply'])->toBe('gqcc_retired')
                ->and($retire()['apply'])->toBe('replayed')
                ->and($voucher->refresh()->state->value)->toBe('expired')
                ->and($fee->refresh()->status)->toBe('closed_without_sweep')
                ->and($return->refresh()->provider_transaction_id)->toBeNull()
                ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($recipient, 'netbank', 'netbank-reserve', 'PHP'))->toBe(511987)
                ->and(TreasuryInventoryOperation::query()->where('operation_reference', 'like', 'fresh-start-%')->count())->toBe(0);
        }
        expect($apply(true)[1]['apply'])->toBe('applied');
        $replay = $apply(true)[1];
        expect($replay['apply'])->toBe('replayed')
            ->and($replay['position_postings_after_gqcc'])->toBe([])
            ->and($replay['inventory_postings'])->toBe(['shared' => 0, 'dedicated' => 0])
            ->and($fee->refresh()->status)->toBe('closed_without_sweep')
            ->and($fee->submission_day)->toBe($full ? '2026-12-25' : null)
            ->and($voucher->refresh()->state->value)->toBe($full ? 'expired' : 'cancelled')
            ->and($voucher->closed_at)->not->toBeNull()
            ->and($return->refresh()->status)->toBe('released')->and($return->submitted_at)->toBeNull()
            ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($recipient, 'netbank', 'netbank-reserve', 'PHP'))->toBe($full ? 670231 : 1700)
            ->and(TreasuryPositionOperation::query()->where('operation_reference', $preview['gqcc']['reference'])->count())->toBe(1);
        if ($full) {
            $balances = app(TreasuryAccountBalanceReadModel::class);
            expect($balances->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(117750)
                ->and($balances->connectionBalanceMinor($arnel, 'netbank', 'netbank-reserve', 'PHP'))->toBe(2060)
                ->and(TreasuryPositionOperation::query()->where('operation_reference', 'like', 'fresh-start-%')->count())->toBe(12)
                ->and(TreasuryInventoryOperation::query()->where('operation_reference', 'like', 'fresh-start-%')->count())->toBe(2);
        }
        expect($run(true, 'different-review', $feeEvidence)[0])->toBe(1);
        if ($full) {
            expect($replay['gqcc']['fee_no_submission_evidence'])->toBe($feeEvidence)
                ->and($run(true, 'fixture-review', 'different-fee-evidence')[0])->toBe(1);
        }
    } finally {
        unlink($path);
    }
})->with([false, true]);

it('applies the 27-obligation production cutover in one transaction with rollback and replay', function (): void {
    [$shared, $dedicated, $owner, $gqcc, $return, $fee, $recipient, $portfolios, $target, $dedicatedTarget, $opening] = prepareGqccOpeningFixture(true);
    $mockBank = function (int $sharedCash, int $dedicatedCash) use ($shared, $dedicated): void {
        $bank = $this->mock(CheckProviderSourceAccountReadiness::class);
        $balance = fn (int $amount): array => [
            'ready' => true, 'checked' => true, 'freshness_source' => 'authenticated_response_fetch_time',
            'available_balance_minor' => $amount, 'currency' => 'PHP', 'fetched_at' => now()->toIso8601String(),
        ];
        $bank->shouldReceive('handle')->with(null, 'netbank', $shared)->andReturn($balance($sharedCash));
        $bank->shouldReceive('handle')->with(null, 'netbank', $dedicated)->andReturn($balance($dedicatedCash));
    };
    $arnel = actingAsTestUser(0);
    $arnelPosition = collect($portfolios->provision($arnel, ['netbank-reserve'])->positions)->firstWhere('purpose', TreasuryPositionPurpose::ClientFunds);
    $opening['accounts'][0]['retain'] = [['principal' => $arnelPosition->principalReference, 'amount' => '20.60']];
    $this->actingAs($owner);
    $mockBank(1700, 0);
    $proof = ['return' => $return->reference, 'evidence' => 'fixture-retirement', 'fee_evidence' => 'fixture-no-fee-submission'];
    expect(app(TreasuryFreshStartApply::class)->run(
        $opening, $proof['return'], $proof['evidence'], false, $proof['fee_evidence'], retireOnly: true,
    )['apply'])->toBe('gqcc_retired');

    app(TreasuryProvisioningService::class)->provision(['netbank-reserve']);
    $system = TreasuryPosition::query()->where('connection_reference', 'netbank-reserve')
        ->where('purpose', TreasuryPositionPurpose::AccountFundingReserve)->sole()->principal;
    $this->actingAs($system);
    app(TreasuryAccountPortfolioProvisioningContract::class)->provision($system, ['netbank-reserve']);
    $systemPositions = TreasuryPosition::query()->whereMorphedTo('principal', $system)->where('connection_reference', 'netbank-reserve')->get()->keyBy('purpose');
    $fundingReserve = $systemPositions['account_funding_reserve']->position_reference;
    $royalty = $systemPositions['royalty_payable'];
    $royaltyLedger = Wallet::query()->findOrFail($royalty->internal_ledger_id);
    $royaltyLedger->deposit(56120);
    $fixture = app(ProductionCutoverObligations::class);
    $fundingLedger = Wallet::query()->findOrFail($systemPositions['account_funding_reserve']->internal_ledger_id);
    $fixture->seed($systemPositions['account_funding_reserve'], 428370);
    $sharedRevenue = $systemPositions['product_revenue'];
    $fixture->seed($sharedRevenue, 156270);

    app(TreasuryProvisioningService::class)->provision(['netbank-primary']);
    $dedicatedRevenue = TreasuryPosition::query()->where('connection_reference', 'netbank-primary')
        ->where('purpose', TreasuryPositionPurpose::ProductRevenue)->sole();
    $fixture->seed($dedicatedRevenue, 28250);
    $position = fn ($data) => TreasuryPosition::query()->where('position_reference', $data->positionReference)->sole();
    $fixture->seed($position($target), 9587);
    $fixture->seed($position($dedicatedTarget), 599);
    $seedOpening = function ($data, int $amount) use ($position): void {
        $wallet = Wallet::query()->findOrFail($position($data)->internal_ledger_id);
        Wallet::query()->whereKey($wallet->id)->update(['balance' => $amount]);
        app(BookkeeperServiceInterface::class)->forget($wallet);
    };
    $seedOpening($arnelPosition, 2060);

    $ownerShared = TreasuryPosition::query()->whereMorphedTo('principal', $owner)->where('connection_reference', 'netbank-reserve')->get()->keyBy('purpose');
    $client = $ownerShared['client_funds'];
    $reserve = $ownerShared['pay_code_reserve'];
    $payable = $ownerShared['beneficiary_payout_payable'];
    $fixture->seed($client, 9390);
    $otherAdjustments = [];
    foreach ([70480, 20000] as $amount) {
        $other = actingAsTestUser(0);
        $otherPosition = collect($portfolios->provision($other, ['netbank-reserve'])->positions)->firstWhere('purpose', TreasuryPositionPurpose::ClientFunds);
        $seedOpening($otherPosition, $amount);
        $otherAdjustments[] = ['position' => $otherPosition->positionReference, 'opening_minor' => $amount, 'closing_minor' => 0, 'evidence' => 'fixture-approved-holder-disposition'];
    }

    $this->actingAs($owner);
    $origin = $return->originReserveTransfer()->sole();
    $heldReturns = [];
    foreach (['NJBH' => 1000, '7Z9F' => 15000, 'CDEX' => 4500, '5FMA' => 2500, 'MUXK' => 2500, 'JTAV' => 3500] as $code => $amount) {
        $voucher = issueVoucher();
        $voucher->forceFill(['code' => $code])->saveQuietly();
        $heldReturns[] = $fixture->heldReturn($owner, $origin, $voucher, $client, $reserve, $amount);
    }
    $storedCode = issueVoucher();
    $storedCode->forceFill(['code' => '2GH8'])->saveQuietly();
    $stored = $fixture->storedValue($owner, $storedCode, $client, $reserve);
    $payouts = [];
    foreach (['D3MK' => 537, '9DM4' => 10000, 'ZXX6' => 5000] as $code => $amount) {
        $voucher = issueVoucher();
        $voucher->forceFill(['code' => $code])->saveQuietly();
        $payouts[] = $fixture->rejectedPayout($voucher, $client, $reserve, $payable, $amount);
    }
    $residuals = [];
    foreach ([3, 1, 1, 14, 5, 16, 5, 5] as $index => $amount) {
        $fixture->seed($client, $amount);
        $residuals[] = $fixture->residual($owner, $client, $reserve, $amount, $index);
    }

    $inventory = app(TreasuryInventoryOperationContract::class);
    $inventory->recognize(new TreasuryInventoryRecognitionData(
        'fixture-shared-existing-cash', 'inventory:reserve', 'resource:reserve', 813364, 'PHP', 'requested',
        'fixture-shared-existing-cash', externalReference: 'fixture-bank-cash',
    ));
    $inventory->recognize(new TreasuryInventoryRecognitionData(
        'fixture-dedicated-existing-cash', 'inventory:netbank:vca-cash', 'resource:netbank:corporate-vca', 28849, 'PHP', 'requested',
        'fixture-dedicated-existing-cash', externalReference: 'fixture-bank-cash',
    ));

    $this->actingAs($system);
    $codes = [];
    foreach (['MAKE-Q33Y', 'CHKR-WHR8'] as $index => $value) {
        $voucher = issueVoucher();
        $voucher->forceFill(['code' => $value])->save();
        $fundingLedger->refresh();
        expect((int) $fundingLedger->getOriginalBalanceAttribute())->toBe(428370 - $index * 10000);
        app(BookkeeperServiceInterface::class)->forget($fundingLedger);
        $hold = app(TreasuryPayCodeAccountingService::class)
            ->reserveAccountFunding($system, $voucher, 'netbank-reserve', 10000, 'PHP');
        $codes[] = ['voucher_id' => $voucher->id, 'code' => $value, 'reservation' => $hold->operationReference, 'amount_minor' => 10000];
    }

    auth()->logout();
    $mockBank(172291, 117750);
    $manifest = [
        'opening' => $opening,
        'gqcc' => $proof,
        'operator' => 'fixture-treasury',
        'checkpoints' => [
            'shared' => ['bank_minor' => 172291, 'inventory_minor' => 815064],
            'dedicated' => ['bank_minor' => 117750, 'inventory_minor' => 28849],
        ],
        'system_pay_codes' => $codes,
        'held_returns' => $heldReturns,
        'stored_value' => [$stored],
        'rejected_payouts' => $payouts,
        'funding_residuals' => $residuals,
        'adjustments' => [
            ...$otherAdjustments,
            ['position' => $client->position_reference, 'opening_minor' => 25940, 'closing_minor' => 0, 'evidence' => 'fixture-approved-holder-disposition'],
            ['position' => $sharedRevenue->position_reference, 'opening_minor' => 156270, 'closing_minor' => 0, 'evidence' => 'fixture-shared-revenue'],
            ['position' => $dedicatedRevenue->position_reference, 'opening_minor' => 28250, 'closing_minor' => 0, 'evidence' => 'fixture-dedicated-revenue'],
            ['position' => $royalty->position_reference, 'opening_minor' => 56120, 'closing_minor' => 0, 'evidence' => 'fixture-royalty-closure', 'royalty_principal' => $royalty->principal_reference],
            ['position' => $fundingReserve, 'opening_minor' => 428370, 'closing_minor' => 0, 'evidence' => 'fixture-platform-capital-disposition'],
            ['position' => $target->positionReference, 'opening_minor' => 55824, 'closing_minor' => 170231, 'evidence' => 'fixture-shared-opening'],
            ['position' => $dedicatedTarget->positionReference, 'opening_minor' => 599, 'closing_minor' => 117750, 'evidence' => 'fixture-dedicated-opening'],
        ],
    ];
    $adjustedObligations = array_filter($manifest['adjustments'], fn (array $row): bool => $row['closing_minor'] === 0);
    expect(count($codes) + count($heldReturns) + 1 + count($payouts) + count($residuals) + count($adjustedObligations))->toBe(27);

    $tables = [
        'treasury_inventories', 'treasury_inventory_operations', 'treasury_positions', 'treasury_position_operations',
        'treasury_allocations', 'treasury_allocation_operations', 'vouchers', 'x_change_reserve_transfers',
        'x_change_stored_value_holder_bindings', 'disbursement_reconciliations', 'x_change_pay_code_issuance_funding_orders',
        'x_change_revenue_sweep_requests', (new Wallet)->getTable(), (new Transaction)->getTable(),
        (new ExecutionJournalEntry)->getTable(),
    ];
    $snapshot = fn (): array => collect($tables)->mapWithKeys(
        fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->toJson()],
    )->all();
    $before = $snapshot();
    $digest = hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR));
    $apply = app(ApplyProductionTreasuryCutover::class);
    expect(fn () => $apply->run($manifest, str_repeat('0', 64)))->toThrow(DomainException::class, 'reviewed SHA-256');
    $incomplete = $manifest;
    array_pop($incomplete['system_pay_codes']);
    expect(fn () => $apply->run($incomplete, hash('sha256', json_encode($incomplete, JSON_THROW_ON_ERROR))))
        ->toThrow(DomainException::class, 'An obligation remains open')
        ->and(Voucher::query()->whereIn('id', array_column($codes, 'voucher_id'))->where('state', 'active')->count())->toBe(2)
        ->and(TreasuryPositionOperation::query()->where('operation_reference', 'like', 'opening-funding-return:%')->count())->toBe(0);
    $fail = true;
    TreasuryInventoryOperation::creating(function ($operation) use (&$fail): void {
        if ($fail && str_starts_with($operation->operation_reference, 'production-opening-inventory:')
            && $operation->amount_minor === 88901) {
            throw new RuntimeException('Dedicated inventory write failed.');
        }
    });
    expect(fn () => $apply->run($manifest, $digest))->toThrow(RuntimeException::class, 'Dedicated inventory write failed');
    expect(Voucher::query()->whereIn('id', array_column($codes, 'voucher_id'))->where('state', 'active')->count())->toBe(2)
        ->and(TreasuryPositionOperation::query()->where('operation_reference', 'like', 'opening-funding-return:%')->count())->toBe(0)
        ->and(TreasuryInventoryOperation::query()->where('operation_reference', 'like', 'production-opening-inventory:%')->count())->toBe(0);
    expect((int) $royaltyLedger->getAvailableBalanceAttribute())->toBe(56120)
        ->and($snapshot())->toBe($before);
    $fail = false;
    $applied = $apply->run($manifest, $digest);
    $after = $snapshot();
    expect($applied['status'])->toBe('applied')
        ->and($applied['closed_returns'])->toHaveCount(6)
        ->and($applied['closed_stored_value'])->toHaveCount(1)
        ->and($applied['closed_payouts'])->toHaveCount(3)
        ->and($applied['closed_residuals'])->toHaveCount(8)
        ->and($apply->run($manifest, $digest))->toBe([...$applied, 'status' => 'replayed'])
        ->and($snapshot())->toBe($after)
        ->and(ReserveTransfer::query()->whereIn('id', array_column($heldReturns, 'id'))->where('status', 'released')->whereNull('submitted_at')->count())->toBe(6)
        ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($arnel, 'netbank', 'netbank-reserve', 'PHP'))->toBe(2060)
        ->and(Voucher::query()->whereIn('id', array_column($codes, 'voucher_id'))->where('state', 'cancelled')->count())->toBe(2)
        ->and(TreasuryPositionOperation::query()->where('operation_reference', 'like', 'opening-funding-return:%')->count())->toBe(2)
        ->and(TreasuryInventoryOperation::query()->where('operation_reference', 'like', 'production-opening-inventory:%')->count())->toBe(2)
        ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($recipient, 'netbank', 'netbank-reserve', 'PHP'))->toBe(170231)
        ->and(app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor($owner, 'netbank', 'netbank-primary', 'PHP'))->toBe(117750)
        ->and($gqcc->refresh()->state->value)->toBe('expired')
        ->and($fee->refresh()->status)->toBe('closed_without_sweep');
    expect((int) $royaltyLedger->getAvailableBalanceAttribute())->toBe(0);
    $changed = $manifest;
    $changed['operator'] = 'different-review';
    expect(fn () => $apply->run($changed, hash('sha256', json_encode($changed, JSON_THROW_ON_ERROR))))
        ->toThrow(DomainException::class, 'already completed under a different approval');
});

it('closes an exact unsubmitted held return without a provider call and restores it on rollback', function (): void {
    [, , $owner, $voucher, $return, , , , $recipient] = prepareGqccOpeningFixture(true);
    $this->actingAs($owner);
    $voucher->forceFill(['code' => 'FIXTURE-RETURN'])->save();
    $approved = [
        'id' => $return->id,
        'code' => $voucher->code,
        'amount_minor' => 1700,
        'hold' => $return->hold_operation_reference,
        'evidence' => 'fixture-approved-closure',
    ];
    $close = fn (array $row) => app(CloseHeldReturnForCutover::class)->run(
        $row, 'netbank-reserve', 'netbank-primary', $recipient->positionReference, str_repeat('c', 64),
    );
    expect(fn () => DB::transaction(fn () => $close([...$approved, 'amount_minor' => 1699])))
        ->toThrow(DomainException::class, 'approved, unsubmitted');
    $return->forceFill(['submitted_at' => now()])->save();
    expect(fn () => DB::transaction(fn () => $close($approved)))
        ->toThrow(DomainException::class, 'approved, unsubmitted');
    $return->forceFill(['submitted_at' => null])->save();

    expect(fn () => DB::transaction(function () use ($close, $approved): void {
        $close($approved);
        throw new RuntimeException('fixture cutover rollback');
    }))->toThrow(RuntimeException::class, 'fixture cutover rollback');
    expect($return->refresh()->status)->toBe('held')
        ->and(TreasuryPositionOperation::query()->where('operation_reference', 'like', 'opening-held-return:%')->count())->toBe(0);

    DB::transaction(fn () => $close($approved));
    expect($return->refresh()->status)->toBe('released')
        ->and($return->provider_transaction_id)->toBeNull()
        ->and($voucher->refresh()->state->value)->toBe('expired');
    expect(fn () => DB::transaction(fn () => $close($approved)))
        ->toThrow(DomainException::class, 'approved, unsubmitted')
        ->and(TreasuryPositionOperation::query()->where('operation_reference', 'like', 'opening-held-return:%')->count())->toBe(1);
});

it('issues the PPDW-shaped escrow once when the exact destination credit becomes available', function (string $mode, array $creditDelays): void {
    $this->freezeTime();
    $source = '113-001-00006-8';
    $destination = '113-001-00001-9';
    [$owner, $pending] = postedReserveForIssuance(
        pendingManual: true, amount: 50000, source: $source, destination: $destination,
    );
    $transaction = $pending->provider_transaction_id;
    $details = [
        'transaction_id' => $transaction,
        'reference_id' => $pending->reference,
        'source_account' => ['account_number' => $source],
        'destination_account' => ['account_number' => $destination],
        'customer_id' => '1234',
        'amount' => ['cur' => 'PHP', 'num' => '50000'],
        'fees' => [],
        'status' => 'Settled',
        'settlement_rail' => 'DIRECT',
    ];
    $entry = [
        'transaction_id' => $transaction,
        'reference_id' => $pending->reference,
        'type' => 'Debit',
        'status' => 'Settled',
        'settlement_rail' => 'DIRECT',
        'amount' => $details['amount'],
    ];
    $credit = [...$entry, 'type' => 'Credit'];
    $client = Mockery::mock(NetbankFundingApiClient::class);
    $client->shouldNotReceive('submitAccountTransfer');
    $client->shouldReceive('accountTransferStatus')->with($transaction)->times(7)->andReturn($details);
    $client->shouldReceive('accountTransactionsByReference')->with($source, $pending->reference)->times(7)
        ->andReturn([], ...array_fill(0, 6, [$entry]));
    $client->shouldReceive('accountTransactionsByReference')->with($destination, $pending->reference)->times(6)
        ->andReturn([], [], [], [], [[...$credit, 'amount' => ['cur' => 'PHP', 'num' => '49999']]], [$credit]);
    app()->instance(AccountTransferProvider::class, new NetbankAccountTransferProvider($client, requireBothLedgers: true));
    config()->set([
        'x-change.reserve_transfer.enabled' => true,
        'x-change.reserve_transfer.live_submission_enabled' => false,
        'x-change.reserve_transfer.returns_enabled' => false,
        'x-change.reserve_transfer.provider_class' => AccountTransferProvider::class,
        'x-change.reserve_transfer.manual_return_account_links' => [],
    ]);

    if ($mode !== 'uncommissioned') {
        config()->set([
            'x-change.reserve_transfer.manual_return_account_links' => [(string) $pending->bank_account_link_id],
            'x-change.reserve_transfer.immediate_submission' => [
                'enabled' => true,
                'owner_id' => $mode === 'other owner' ? 'another-owner' : (string) $owner->id,
                'account_link_id' => (string) $pending->bank_account_link_id,
                'source_account' => $source,
                'destination_account' => $destination,
            ],
        ]);
        // Keep the independent Collect preflight out of this automatic verification fixture.
        $collectDebitKey = 'x-change:reserve-escrow-check:'.$pending->id.':collect-debit:'
            .hash('sha256', $transaction.':'.$pending->request_fingerprint);
        Cache::put($collectDebitKey, true, now()->addDay());
        if ($mode === 'U7QR window ends') {
            $this->travel(145)->seconds();
        }
    }

    $this->actingAs($owner);
    $status = route('x-change.cockpit.quick-generate.reserve-issuances.show', ['reference' => $pending->reference]);
    $job = new AdvanceReserveIssuanceJob($pending->id);
    $advance = app(AdvanceReserveBackedIssuance::class);
    Log::spy();
    foreach ([
        ['debit_missing', 10, 0],
        ['credit_missing', $creditDelays[0], 1],
        ['credit_missing', $creditDelays[1], 2],
        ['credit_missing', $creditDelays[2], 3],
        ['credit_missing', $creditDelays[3], 4],
        ['credit_conflicting', 10, 4],
    ] as [$evidenceOutcome, $delay, $misses]) {
        $job->handle($advance);
        $this->getJson($status)->assertOk()->assertJsonPath('status', 'processing')
            ->assertJsonPath('pay_code', null)->assertJsonPath('escrow_check.outcome', 'awaiting_evidence')
            ->assertJsonPath('escrow_check.evidence_outcome', $evidenceOutcome)
            ->assertJsonPath('escrow_check.credit_missing_checks', $misses)
            ->assertJsonPath('escrow_check.retry_at', now()->timestamp + $delay);
        Log::shouldHaveReceived('info')->withArgs(
            fn (string $message, array $context): bool => $message === 'Reserve escrow verification'
                && $context['provider_transaction_id'] === $transaction
                && $context['evidence_outcome'] === $evidenceOutcome
                && $context['credit_missing_checks'] === $misses
                && $context['retry_at'] === now()->timestamp + $delay,
        )->once();
        expect($pending->refresh()->treasury_posted_at)->toBeNull();
        $this->travel($delay - 1)->seconds();
        $job->handle($advance);
        $this->travel(1)->seconds();
    }

    $job->handle($advance);
    $issued = $this->getJson($status)->assertOk()->assertJsonPath('status', 'issued')
        ->assertJsonPath('voucher.amount', 500)->assertJsonPath('escrow_check.outcome', 'verified')
        ->assertJsonPath('escrow_check.trigger', 'worker')
        ->assertJsonPath('escrow_check.evidence_outcome', 'both_ledgers_verified')
        ->assertJsonStructure(['voucher' => ['stamp_presentation', 'claim_qr', 'share_card_url']]);
    $code = $issued->json('voucher.code');
    expect($code)->toBeString();
    $job->handle($advance);
    $this->getJson($status)->assertOk()->assertJsonPath('voucher.code', $code);
    expect($pending->refresh()->provider_transaction_id)->toBe($transaction)
        ->and(ReserveTransfer::query()->count())->toBe(1)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.treasury_posted')->count())->toBe(1)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.pay_code_issued')->count())->toBe(1)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.collect_attested')->count())->toBe(0);
})->with([
    'PPDW uncommissioned' => ['uncommissioned', [10, 20, 40, 60]],
    'U7QR commissioned pilot' => ['U7QR', [10, 15, 15, 15]],
    'U7QR crossing the three-minute boundary' => ['U7QR window ends', [10, 15, 40, 60]],
    'different owner' => ['other owner', [10, 20, 40, 60]],
]);

it('issues through the settled debit pilot only with fresh shared liquidity and reconciles credit once', function (string $scenario): void {
    if ($scenario === 'concurrent cap' && (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork'))) {
        test()->markTestSkipped('Requires the isolated PostgreSQL fixture database and pcntl.');
    }
    $this->freezeTime();
    $tk75 = str_starts_with($scenario, 'TK75');
    $strict = $scenario === 'TK75 stringent';
    $policyPath = __DIR__.'/../../../commissioning/manifests/direct-escrow-activation.yaml';
    if ($strict) {
        $policyPath = tempnam(sys_get_temp_dir(), 'tk75-policy-');
        file_put_contents($policyPath, "schema: x-change.direct-escrow-activation.v1\nescrow_issuance:\n  direct:\n    activation_policy: stringent\n");
    }
    $pendingDirect = $tk75 || str_starts_with($scenario, 'pending DIRECT');
    $settledDirect = str_starts_with($scenario, 'settled DIRECT');
    $cappedDirect = $pendingDirect || $settledDirect;
    $lockedDirect = $tk75 || str_starts_with($scenario, 'pending DIRECT locked') || str_starts_with($scenario, 'settled DIRECT locked');
    $amount = $tk75 ? 22500 : ($lockedDirect ? 1700 : ($cappedDirect ? 5000 : 2700));
    $source = '113-001-00006-8';
    $destination = '113-001-00001-9';
    [$owner, $pending] = postedReserveForIssuance(pendingManual: true, amount: $amount, source: $source, destination: $destination,
        transactionId: $tk75 ? '537065541' : ($lockedDirect ? '535702593' : ($cappedDirect ? '534878549' : null)));
    $prepared = null;
    if ($lockedDirect) {
        $prepared = app(PayCodeIssuanceService::class)->prepareLockedReserveVoucher(
            $owner, $pending->issuance_snapshot_ciphertext['instructions'], $pending->reference,
        );
        $prepared->forceFill(['code' => $tk75 ? 'TK75' : 'CJDE'])->saveQuietly();
        $pending->forceFill(['voucher_id' => $prepared->id])->save();
        expect($prepared->canRedeem())->toBeFalse();
    }
    $transaction = $pending->provider_transaction_id;
    config()->set([
        'x-change.reserve_transfer.enabled' => true,
        'x-change.reserve_transfer.live_submission_enabled' => false,
        'x-change.reserve_transfer.returns_enabled' => false,
        'x-change.reserve_transfer.settled_debit_cap_minor' => $tk75 ? 0 : 2700,
        'x-change.reserve_transfer.direct_escrow_policy_file' => $tk75 ? $policyPath : null,
        'x-change.reserve_transfer.paired_ledger_verification_enabled' => $cappedDirect,
        'x-change.reserve_transfer.pending_direct_advance_cap_minor' => $tk75 ? 0 : ($scenario === 'pending DIRECT over cap' ? 4999 : 5000),
        'x-change.reserve_transfer.pending_direct_advance_transaction_id' => in_array($scenario, ['pending DIRECT unauthorized', 'pending DIRECT locked unauthorized', 'settled DIRECT unauthorized'], true) ? 'other-id' : $transaction,
        'x-change.reserve_transfer.manual_return_account_links' => [(string) $pending->bank_account_link_id],
        'x-change.reserve_transfer.immediate_submission' => [
            'enabled' => true,
            'owner_id' => (string) $owner->id,
            'account_link_id' => (string) $pending->bank_account_link_id,
            'source_account' => $source,
            'destination_account' => $destination,
        ],
        'payment-gateway.netbank.funding.treasury_connection_accounts' => [
            'netbank-reserve' => ['account_number' => $destination],
        ],
    ]);

    app(TreasuryProvisioningService::class)->provision(['netbank-reserve']);
    app(TreasuryInventoryOperationContract::class)->registerInventory(new TreasuryInventoryData(
        'inventory:reserve', 'cash_at_bank', 'PHP', 0, 'requested', 'pilot-shared-inventory', 'resource:reserve',
    ));
    $readiness = Mockery::mock(CheckProviderSourceAccountReadiness::class);
    if (! $tk75) {
        $readiness->shouldReceive('handle')->with(null, 'netbank', $destination)->andReturn([
            'checked' => true, 'ready' => true, 'freshness_source' => 'authenticated_response_fetch_time',
            'available_balance_minor' => match ($scenario) {
                'pending DIRECT locked insufficient' => 1699, 'insufficient' => 5399, 'pending DIRECT insufficient', 'settled DIRECT insufficient' => 9999, default => 20000
            }, 'currency' => 'PHP',
            'fetched_at' => ($scenario === 'stale' ? now()->subMinute() : now())->toIso8601String(),
        ]);
    } else {
        $readiness->shouldNotReceive('handle')->with(null, 'netbank', $destination);
    }
    app()->instance(CheckProviderSourceAccountReadiness::class, $readiness);

    $provider = Mockery::mock(ZeroFeeAccountTransferDebitVerifier::class);
    $provider->shouldReceive('providerCode')->andReturn('netbank');
    $provider->shouldNotReceive('submit');
    $provider->shouldReceive('verifySettledDebit')->andReturnFalse();
    if ($cappedDirect) {
        app()->instance('emi.account-transfer.paired-escrow.netbank', $provider);
    }
    $provider->shouldReceive('checkStatus')->times($scenario === 'concurrent cap' ? 0 : 1)->with($transaction)->andReturn(
        $pendingDirect
            ? new NetbankAccountTransferCheckResult(AccountTransferStatus::Pending,
                in_array($scenario, ['pending DIRECT mismatched ID', 'pending DIRECT locked mismatched ID'], true) ? 'different-bank-id' : $transaction, null, 'transfer_pending')
            : new NetbankAccountTransferCheckResult(AccountTransferStatus::Uncertain, $transaction, null,
                $scenario === 'settled DIRECT credit conflict' ? 'credit_conflicting' : 'credit_missing'),
    );
    $provider->shouldReceive(($tk75 || $settledDirect) ? 'inspectAccountTransferDebit' : 'inspectZeroFeeAccountTransferDebit')->times($tk75 ? (int) ! $strict : ($pendingDirect || in_array($scenario, ['settled DIRECT unauthorized', 'settled DIRECT credit conflict'], true) ? 0 : 1))->with(Mockery::on(
        fn (AccountTransferRequestData $request): bool => $request->reference === $pending->reference
            && $request->sourceAccountNumber === $source && $request->destinationAccountNumber === $destination
            && $request->amountMinor === $amount && $request->currency === 'PHP',
    ), $transaction)->andReturn(in_array($scenario, ['debit conflict', 'settled DIRECT debit conflict', 'settled DIRECT locked debit conflict'], true) || $scenario === 'TK75 conflicting debit'
        ? AccountTransferDebitVerification::ConflictingEvidence
        : ($tk75 ? AccountTransferDebitVerification::SettlementPending : AccountTransferDebitVerification::Verified));

    if (in_array($scenario, ['cap exhausted', 'pending DIRECT existing exposure', 'pending DIRECT locked cap exhausted'], true)) {
        $resourceId = DB::table('treasury_settlement_resources')->where('resource_reference', 'resource:reserve')->value('id');
        expect($resourceId)->not->toBeNull();
        // An earlier issued transfer consumes the cap even if its Pay Code has since been redeemed.
        $previous = $pending->replicate();
        $previous->forceFill([
            'reference' => 'prior-early-exposure', 'idempotency_hash' => hash('sha256', 'prior-early-exposure'), 'amount_minor' => $lockedDirect ? 3301 : ($pendingDirect ? 1 : $amount),
            'provider_transaction_id' => 'earlier-transaction', 'status' => 'issued', 'voucher_id' => null,
            'hold_operation_reference' => null, 'fee_hold_operation_reference' => null,
            'early_escrow_resource_id' => $resourceId, 'early_escrow_credit_state' => 'pending',
        ])->save();
    }

    $advance = app(AdvanceReserveBackedIssuance::class);
    if ($scenario === 'posting rollback') {
        $pending->forceFill(['treasury_binding_ciphertext' => [
            ...$pending->treasury_binding_ciphertext, 'reserve_inventory' => 'wrong-inventory',
        ]])->save();
        expect(fn () => $advance->advanceSubmitted($pending, $owner, $provider))
            ->toThrow(RuntimeException::class, 'The frozen Treasury binding has changed.');
        expect($pending->refresh()->status)->toBe('pending')
            ->and($pending->early_escrow_credit_state)->toBeNull()
            ->and($pending->early_escrow_resource_id)->toBeNull();
        expect(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.bank_settled')->count())->toBe(0);

        return;
    }

    if ($scenario === 'concurrent cap') {
        $readiness->shouldReceive('handle')->with(2700, 'netbank', $source)->andReturn([
            'checked' => true, 'ready' => true, 'currency' => 'PHP', 'available_balance_minor' => 20000,
        ]);
        fundTestUserClientFunds($owner, 2700);
        app(TreasuryInventoryOperationContract::class)->recognize(new TreasuryInventoryRecognitionData(
            'pilot-competing-source', 'inventory:netbank:vca-cash', 'resource:netbank:corporate-vca', 2700,
            'PHP', 'requested', 'pilot-competing-source-key', externalReference: 'pilot-competing-deposit',
        ));
        $transfers = app(DurableReserveTransfer::class);
        $second = $transfers->prepare(new AccountTransferRequestData(
            'netbank', 'pilot-competitor', 'pilot-competitor-key', $source, '1234', $destination, 2700, 'PHP', 'Source', 'Reserve', 'NETBANK',
        ), 'netbank-primary', 'netbank-reserve');
        $second = app(ReserveTransferHold::class)->hold($second, $owner, $pending->bank_account_link_id);
        $second->forceFill(['manual_return' => true])->save();
        $second = app(ReserveIssuanceSnapshot::class)->bind($second, $owner, validPayCodePayload(27));
        $fixtureSubmit = Mockery::mock(AccountTransferProvider::class);
        $fixtureSubmit->shouldReceive('providerCode')->andReturn('netbank');
        $fixtureSubmit->shouldReceive('submit')->once()->andReturn(new AccountTransferResultData(AccountTransferStatus::Pending, '533572681'));
        $second = $transfers->submit($second, $fixtureSubmit);

        DB::disconnect();
        [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        expect($pid)->not->toBe(-1);
        if ($pid === 0) {
            fclose($parent);
            DB::purge();
            stream_set_timeout($child, 10);
            try {
                if (fread($child, 1) !== '1') {
                    throw new RuntimeException('The first admission did not start.');
                }
                DB::statement("SET application_name = 'xchange-escrow-cap-competitor'");
                DB::statement("SET lock_timeout = '8s'");
                $competingProvider = Mockery::mock(ZeroFeeAccountTransferDebitVerifier::class);
                $competingProvider->shouldReceive('inspectZeroFeeAccountTransferDebit')->andReturn(AccountTransferDebitVerification::Verified);
                $competingProvider->shouldNotReceive('submit');
                $result = app(SettledDebitEscrowPilot::class)->tryPost($second, $competingProvider);
                fwrite($child, $result->status);
            } catch (Throwable $failure) {
                fwrite($child, get_class($failure).': '.$failure->getMessage());
            }
            fclose($child);
            exit(0);
        }

        fclose($child);
        stream_set_timeout($parent, 12);
        try {
            DB::transaction(function () use ($pending, $provider, $parent): void {
                expect(app(SettledDebitEscrowPilot::class)->tryPost($pending, $provider)->status)->toBe('treasury_posted');
                fwrite($parent, '1');
                $deadline = microtime(true) + 5;
                do {
                    DB::select('select pg_stat_clear_snapshot()');
                    $blocked = DB::table('pg_stat_activity')->where('application_name', 'xchange-escrow-cap-competitor')
                        ->where('wait_event_type', 'Lock')->exists();
                    if ($blocked) {
                        break;
                    }
                    usleep(25000);
                } while (microtime(true) < $deadline);
                expect($blocked)->toBeTrue();
            });
            expect(stream_get_contents($parent))->toBe('pending');
        } finally {
            fclose($parent);
            pcntl_waitpid($pid, $status);
        }

        expect($advance->advanceSubmitted($pending->refresh(), $owner, $provider)->status)->toBe('issued');
        expect($second->refresh()->treasury_posted_at)->toBeNull()
            ->and(ReserveTransfer::query()->where('early_escrow_credit_state', 'pending')->count())->toBe(1)
            ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.pay_code_issued')->count())->toBe(1);

        return;
    }

    try {
        $result = $advance->advanceSubmitted($pending, $owner, $provider);
    } finally {
        if ($strict) {
            unlink($policyPath);
        }
    }
    if (! in_array($scenario, ['TK75 exact pending debit', 'issued', 'credit conflict', 'pending DIRECT issued', 'pending DIRECT locked issued', 'settled DIRECT issued', 'settled DIRECT locked issued'], true)) {
        expect($result->status)->toBe('pending')->and($result->treasury_posted_at)->toBeNull();
        if ($prepared !== null) {
            expect($result->voucher_id)->toBe($prepared->id)->and($prepared->refresh()->canRedeem())->toBeFalse();
        }
        expect(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.pay_code_issued')->count())->toBe(0);

        return;
    }

    expect($result->status)->toBe('issued')->and($result->early_escrow_credit_state)->toBe('pending')
        ->and($result->bank_evidence_ciphertext['settlement_basis'])->toBe(match (true) {
            $tk75 => 'lenient_pending_direct',
            $pendingDirect => 'pending_direct_and_shared_liquidity',
            $settledDirect => 'settled_direct_and_shared_liquidity',
            default => 'settled_debit_and_shared_liquidity',
        });
    if ($cappedDirect) {
        expect($result->provider_settled_at)->toBeNull();
        expect(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.bank_settled')->count())->toBe(0);
    }
    expect($advance->advanceSubmitted($result, $owner, $provider)->voucher_id)->toBe($result->voucher_id);
    if ($prepared !== null) {
        expect($result->voucher_id)->toBe($prepared->id)
            ->and($prepared->refresh()->code)->toBe($tk75 ? 'TK75' : 'CJDE')
            ->and($prepared->canRedeem())->toBeTrue()
            ->and(Voucher::query()->count())->toBe(1)
            ->and(config('x-change.reserve_transfer.live_submission_enabled'))->toBeFalse()
            ->and(config('x-change.reserve_transfer.returns_enabled'))->toBeFalse();
    }

    if ($tk75) {
        $gate = ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.activation_gate_evaluated')->sole();
        expect($gate->payload['policy'])->toBe('lenient')
            ->and($gate->payload['decision'])->toBe('accepted')
            ->and($gate->payload['credit_evidence'])->toBe('pending_background_reconciliation')
            ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.collect_attested')->count())->toBe(0);
    }

    $bothLedgers = Mockery::mock(AccountTransferProvider::class);
    $bothLedgers->shouldReceive('providerCode')->andReturn('netbank');
    $bothLedgers->shouldNotReceive('submit');
    $bothLedgers->shouldReceive('checkStatus')->twice()->with($transaction)->andReturn(
        new NetbankAccountTransferCheckResult(AccountTransferStatus::Uncertain, $transaction, null, 'credit_missing'),
        $scenario === 'credit conflict'
            ? new NetbankAccountTransferCheckResult(AccountTransferStatus::Uncertain, $transaction, null, 'credit_conflicting')
            : new NetbankAccountTransferCheckResult(AccountTransferStatus::Settled, $transaction,
                new AccountTransferEvidenceData($pending->reference, $source, $destination, '1234', $amount, 'PHP', 'DIRECT', 0), 'both_ledgers_verified'),
    );
    app()->instance('emi.account-transfer.two-ledger.netbank', $bothLedgers);
    $job = new AdvanceReserveIssuanceJob($result->id);
    Bus::fake();
    $this->artisan('xchange:reserve:dispatch-issuances')->assertSuccessful();
    Bus::assertDispatched(AdvanceReserveIssuanceJob::class, fn ($queued) => $queued->transferId === $result->id);
    $job->handle($advance);
    expect($result->refresh()->early_escrow_credit_state)->toBe('pending');
    $job->handle($advance);
    $job->handle($advance);

    expect($result->refresh()->early_escrow_credit_state)->toBe($scenario === 'credit conflict' ? 'review_required' : 'reconciled')
        ->and($result->status)->toBe('issued');
    expect(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.treasury_posted')->count())->toBe(1)
        ->and(ExecutionJournalEntry::query()->where('event_type', 'reserve_transfer.pay_code_issued')->count())->toBe(1);
})->with(['TK75 exact pending debit', 'TK75 conflicting debit', 'TK75 stringent', 'issued', 'credit conflict', 'stale', 'insufficient', 'debit conflict', 'cap exhausted', 'posting rollback', 'concurrent cap',
    'pending DIRECT issued', 'pending DIRECT unauthorized', 'pending DIRECT insufficient',
    'pending DIRECT over cap', 'pending DIRECT mismatched ID', 'pending DIRECT existing exposure',
    'pending DIRECT locked issued', 'pending DIRECT locked unauthorized', 'pending DIRECT locked insufficient',
    'pending DIRECT locked mismatched ID', 'pending DIRECT locked cap exhausted',
    'settled DIRECT issued', 'settled DIRECT insufficient', 'settled DIRECT unauthorized',
    'settled DIRECT debit conflict', 'settled DIRECT credit conflict',
    'settled DIRECT locked issued', 'settled DIRECT locked debit conflict']);
