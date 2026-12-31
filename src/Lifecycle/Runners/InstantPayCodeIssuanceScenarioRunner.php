<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Lifecycle\Runners;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use LBHurtado\EmiCore\Contracts\AccountTransferProvider;
use LBHurtado\EmiCore\Data\Providers\AccountTransferEvidenceData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferResultData;
use LBHurtado\EmiCore\Enums\AccountTransferStatus;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryInventoryOperationContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryData;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryRecognitionData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionAllocationData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionRecognitionData;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\XChange\Actions\Banking\AssignNetbankAccount;
use LBHurtado\XChange\Actions\Claim\ValidateCompiledClaimVoucher;
use LBHurtado\XChange\Contracts\TreasuryAccountPortfolioProvisioningContract;
use LBHurtado\XChange\Models\FundingDestinationPreference;
use LBHurtado\XChange\Services\Banking\AssignedBankTreasuryConnection;
use LBHurtado\XChange\Services\CheckProviderSourceAccountReadiness;
use LBHurtado\XChange\Services\Commercial\ProvisionCommercialBaselines;
use LBHurtado\XChange\Services\Reserve\AdvanceReserveBackedIssuance;
use LBHurtado\XChange\Services\Reserve\DedicatedIssuanceEscrow;
use LBHurtado\XChange\Services\Reserve\ReserveIssuanceStatusPresenter;
use LBHurtado\XChange\Services\Treasury\TreasuryPreflightService;
use LBHurtado\XChange\Services\Treasury\TreasuryProviderConnectionCatalog;
use LBHurtado\XChange\Services\Treasury\TreasuryProvisioningService;

final class InstantPayCodeIssuanceScenarioRunner implements ScenarioRunnerContract
{
    public function run(ScenarioRunContext $context): ScenarioRunResult
    {
        $db = DB::connection();
        if (! app()->environment('testing') || $db->getDriverName() !== 'sqlite'
            || ! preg_match('/\Axchange_instant_issuance_fixture_[a-zA-Z0-9]+\.sqlite\z/', basename($db->getDatabaseName()))
            || data_get($context->scenario, '_runtime.live_provider') || data_get($context->scenario, '_runtime.live_feedback')
            || config('x-change.reserve_transfer.live_submission_enabled') || config('x-change.reserve_transfer.returns_enabled')) {
            return new ScenarioRunResult(Command::FAILURE, ['success' => false, 'message' => 'Use an isolated instant issuance fixture SQLite database with live operations disabled.']);
        }

        Queue::fake();
        config()->set('x-change.commercial.enabled', true);
        foreach ([
            'api_url' => 'https://netbank-fixture.invalid', 'token_url' => 'https://netbank-fixture.invalid/token',
            'client_id' => 'fixture', 'client_secret' => 'fixture', 'corporate_account_number' => '113-001-00001-9',
            'balance_endpoint' => '/fixture/balance', 'vca_alias' => '54321', 'qr_endpoint' => '/fixture/qr',
            'qr_merchant_name' => 'Fixture', 'qr_merchant_city' => 'Manila',
        ] as $name => $value) {
            config()->set("payment-gateway.netbank.funding.{$name}", $value);
        }
        config()->set([
            'disbursement.server.end-point' => 'https://netbank-fixture.invalid/send',
            'disbursement.server.token-end-point' => 'https://netbank-fixture.invalid/token',
            'disbursement.server.status-endpoint' => 'https://netbank-fixture.invalid/status',
            'disbursement.client.id' => 'fixture',
            'disbursement.client.secret' => 'fixture',
            'disbursement.source.account_number' => '113-001-00001-9',
            'omnipay.gateways.netbank.options.senderCustomerId' => '9876',
        ]);
        $preflight = app(TreasuryPreflightService::class)->run(['netbank-primary']);
        if (! $preflight->passes()) {
            return new ScenarioRunResult(Command::FAILURE, ['success' => false, 'preflight' => $preflight]);
        }
        app(ProvisionCommercialBaselines::class)->provision('fixture:instant-pay-code-issuance');
        $shared = app(TreasuryBasicCashScenarioRunner::class)->run($context);
        if ($shared->exitCode !== Command::SUCCESS || ! data_get($shared->payload, 'basic_cash.redeemable')) {
            return $shared;
        }

        $owner = $context->issuer;
        $source = '113-001-00006-8';
        $destination = '113-001-00001-9';
        $connection = 'netbank-instant-fixture';
        $inventory = 'inventory:instant-fixture-dedicated';
        $resource = 'resource:instant-fixture-dedicated';
        config()->set([
            "x-change.treasury.connections.{$connection}" => [
                'provider' => 'netbank', 'mode' => 'required', 'currency' => 'PHP',
                'inventory_reference' => $inventory, 'settlement_resource_reference' => $resource,
                'settlement_resource_type' => 'cash_at_bank', 'custody_mode' => 'provider_projection',
            ],
            'payment-gateway.netbank.funding.corporate_account_number' => $destination,
            'payment-gateway.netbank.funding.corporate_account_name' => 'Fixture shared escrow',
            'omnipay.gateways.netbank.options.sourceAccountNumber' => $destination,
            'omnipay.gateways.netbank.options.senderCustomerId' => '9876',
            'x-change.reserve_transfer.destination_bank_code' => 'NETBANK',
            'x-change.reserve_transfer.enabled' => true,
            'x-change.reserve_transfer.instant_cockpit_issuance_enabled' => true,
            'x-change.reserve_transfer.paired_ledger_verification_enabled' => false,
            'x-change.commercial.billing.mode' => 'informational',
        ]);
        foreach ([TreasuryProviderConnectionCatalog::class, TreasuryPreflightService::class, TreasuryProvisioningService::class, TreasuryAccountPortfolioProvisioningContract::class] as $binding) {
            app()->forgetInstance($binding);
        }

        $assignment = app(AssignNetbankAccount::class)->handle($owner, [
            'account_number' => $source, 'account_name' => 'Fixture dedicated funds', 'customer_id' => '1234', 'vca_alias' => '67890',
        ]);
        $link = $assignment->provider_account_link_id;
        app(AssignedBankTreasuryConnection::class)->bind($owner, $assignment->id, $connection);
        $assignment->providerAccountLink->forceFill(['status' => 'ready', 'ready_at' => now(), 'capabilities' => ['disbursement']])->save();
        FundingDestinationPreference::query()->updateOrCreate(
            ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'provider_code' => 'netbank'],
            ['mode' => 'dedicated', 'provider_account_link_id' => $link],
        );
        config()->set([
            'x-change.reserve_transfer.manual_return_account_links' => [(string) $link],
            'x-change.reserve_transfer.immediate_submission' => [
                'enabled' => true, 'owner_id' => (string) $owner->getKey(), 'account_link_id' => (string) $link,
                'source_account' => $source, 'destination_account' => $destination,
            ],
        ]);
        app()->instance(CheckProviderSourceAccountReadiness::class, new class extends CheckProviderSourceAccountReadiness
        {
            public function handle(?int $requiredMinor = null, string $provider = 'netbank', ?string $sourceAccountNumber = null): array
            {
                return ['ready' => true, 'checked' => true, 'currency' => 'PHP', 'available_balance_minor' => 10000];
            }
        });

        app(TreasuryProvisioningService::class)->provision([$connection, 'netbank-primary']);
        $portfolio = app(TreasuryAccountPortfolioProvisioningContract::class)->provision($owner, [$connection]);
        $client = collect($portfolio->positions)->firstWhere('purpose', TreasuryPositionPurpose::ClientFunds);
        $key = $context->idempotencyKey;
        app(TreasuryInventoryOperationContract::class)->registerInventory(
            new TreasuryInventoryData($inventory, 'cash_at_bank', 'PHP', 0, 'requested', 'register:'.$inventory, $resource),
        );
        app(TreasuryInventoryOperationContract::class)->recognize(new TreasuryInventoryRecognitionData(
            'inventory:'.$key, $inventory, $resource, 10000, 'PHP', 'requested', 'inventory-key:'.$key, externalReference: $key,
        ));
        $clearing = TreasuryPosition::query()->where('connection_reference', $connection)
            ->where('purpose', TreasuryPositionPurpose::TreasuryClearing)->sole();
        $positions = app(TreasuryPositionOperationContract::class);
        $recognition = $positions->recognize(new TreasuryPositionRecognitionData(
            operationReference: 'funds:'.$key, destinationPositionReference: $clearing->position_reference,
            amountMinor: 10000, currency: 'PHP', idempotencyKey: 'funds-key:'.$key, externalReference: $key,
        ));
        $positions->allocate(new TreasuryPositionAllocationData(
            operationReference: 'allocate:'.$key, sourcePositionReference: $clearing->position_reference,
            destinationPositionReference: $client->positionReference, amountMinor: 10000, currency: 'PHP',
            idempotencyKey: 'allocate-key:'.$key, externalReference: $recognition->operationReference,
        ));
        $instructions = [
            'cash' => ['amount' => 50, 'currency' => 'PHP', 'validation' => ['country' => 'PH']],
            'count' => 1, 'voucher_type' => 'redeemable', 'inputs' => ['fields' => []], 'feedback' => [], 'rider' => [],
        ];
        $escrow = app(DedicatedIssuanceEscrow::class);
        $transfer = $escrow->issue($owner, $instructions, $key);
        $voucher = Voucher::query()->findOrFail($transfer->voucher_id);
        $before = app(ReserveIssuanceStatusPresenter::class)->present($transfer, includeVoucher: true);
        $claimBlocked = app(ValidateCompiledClaimVoucher::class)->handle($voucher) !== null;
        $provider = new class implements AccountTransferProvider
        {
            public int $submissions = 0;

            public ?AccountTransferRequestData $request = null;

            public bool $verified = false;

            public function providerCode(): string
            {
                return 'netbank';
            }

            public function submit(AccountTransferRequestData $request): AccountTransferResultData
            {
                $this->submissions++;
                $this->request = $request;

                return new AccountTransferResultData(AccountTransferStatus::Pending, 'instant-fixture-direct');
            }

            public function checkStatus(string $providerTransactionId): AccountTransferResultData
            {
                if (! $this->verified) {
                    return new AccountTransferResultData(AccountTransferStatus::Pending, $providerTransactionId);
                }
                $request = $this->request;

                return new AccountTransferResultData(AccountTransferStatus::Settled, $providerTransactionId, new AccountTransferEvidenceData(
                    $request->reference, $request->sourceAccountNumber, $request->destinationAccountNumber,
                    $request->sourceCustomerId, $request->amountMinor, $request->currency, 'DIRECT', 0,
                ));
            }
        };
        $advance = app(AdvanceReserveBackedIssuance::class);
        $advance->advance($transfer, $owner, $provider);
        $pending = $advance->advance($transfer, $owner, $provider);
        $heldUntilVerification = $pending->status === 'pending' && ! $voucher->refresh()->canRedeem();

        $provider->verified = true;
        Carbon::setTestNow(now()->addMinute());
        try {
            $active = $advance->advance($transfer, $owner, $provider);
            $replay = $escrow->issue($owner, $instructions, $key);
            $after = app(ReserveIssuanceStatusPresenter::class)->present($active, includeVoucher: true);
        } finally {
            Carbon::setTestNow();
        }

        $success = $claimBlocked && $heldUntilVerification && $provider->submissions === 1
            && $active->status === 'issued' && $active->provider_settled_at !== null
            && $voucher->refresh()->canRedeem() && $replay->voucher_id === $voucher->id
            && data_get($before, 'voucher.code') === $voucher->code && data_get($after, 'voucher.code') === $voucher->code;

        return new ScenarioRunResult($success ? Command::SUCCESS : Command::FAILURE, [
            'success' => $success, 'scenario' => $context->scenarioKey, 'live_transfers' => 0,
            'shared' => ['code' => data_get($shared->payload, 'basic_cash.code'), 'ready_immediately' => true],
            'dedicated' => [
                'code' => $voucher->code, 'stamp_available_before_transfer' => data_get($before, 'voucher.code') === $voucher->code,
                'claim_blocked_until_verification' => $claimBlocked && $heldUntilVerification,
                'activated_after_verification' => $active->status === 'issued' && $voucher->canRedeem(),
                'replay_same_voucher' => $replay->voucher_id === $voucher->id, 'simulated_submissions' => $provider->submissions,
            ],
        ]);
    }
}
