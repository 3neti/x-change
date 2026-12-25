<?php

declare(strict_types=1);

use Bavix\Wallet\Models\Wallet;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use LBHurtado\EmiCore\Contracts\IdempotentAccountTransferProvider;
use LBHurtado\EmiCore\Data\Providers\AccountTransferEvidenceData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\EmiCore\Data\Providers\AccountTransferResultData;
use LBHurtado\EmiCore\Enums\AccountTransferStatus;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryInventoryOperationContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionProvisioningContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryData;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryRecognitionData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionAllocationData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionDefinitionData;
use LBHurtado\Wallet\Treasury\Enums\TreasuryCustodyMode;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose as Purpose;
use LBHurtado\Wallet\Treasury\Models\TreasuryInventory;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;
use LBHurtado\XChange\Actions\Commercial\RecoverIncompleteSweepRoute;
use LBHurtado\XChange\Actions\Commercial\ReverseCommercialSale;
use LBHurtado\XChange\Exceptions\CommercialSaleConflict;
use LBHurtado\XChange\Models\CommercialSale;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Models\RevenueSweep;
use LBHurtado\XChange\Models\RevenueSweepRequest;
use LBHurtado\XChange\Services\Commercial\AutomaticRevenueSweep;
use LBHurtado\XChange\Services\Commercial\SweepProductRevenue;
use LBHurtado\XJournal\Models\ExecutionJournalEntry;

beforeEach(function () {
    Http::preventStrayRequests();
    $system = actingAsTestUser(0);
    $inventory = app(TreasuryInventoryOperationContract::class);
    foreach (['0019', '0068'] as $account) {
        $inventory->registerInventory(new TreasuryInventoryData("inventory:$account", 'cash_at_bank', 'PHP', 0, 'requested', "register:$account", "resource:$account"));
    }
    $inventory->recognize(new TreasuryInventoryRecognitionData('opening-0068', 'inventory:0068', 'resource:0068', 950, 'PHP', 'requested', 'opening-0068', externalReference: 'fixture-opening'));
    foreach ([[7, '0019', Purpose::ProductRevenue], [39, '0068', Purpose::ProductRevenue], [40, '0068', Purpose::RevenueSweepReserve], [41, '0068', Purpose::CommercialClearing]] as [$id,$account,$purpose]) {
        $ref = "position:$id";
        app(TreasuryPositionProvisioningContract::class)->provision($system, new TreasuryPositionDefinitionData($ref, 'principal:system', "mandate:$id", "resource:$account", 'cash_at_bank', 'netbank', "connection:$account", 'PHP', 2, $purpose, TreasuryCustodyMode::ProviderProjection, 'fixture', '1', "register:$ref"));
        TreasuryPosition::where('position_reference', $ref)->update(['id' => $id]);
    }
    $this->balance = fn (int $id): int => Wallet::findOrFail(TreasuryPosition::findOrFail($id)->internal_ledger_id)->balanceInt;
    DB::transaction(fn () => Wallet::findOrFail(TreasuryPosition::findOrFail(41)->internal_ledger_id)->deposit(950));
    $this->sale = CommercialSale::create([
        'reference' => 'sale:WAJY',
        'acceptance_event_reference' => 'issuance:WAJY',
        'source_commercial_event_reference' => 'WAJY',
        'buyer_reference' => 'fixture',
        'quote_reference' => 'quote',
        'catalog_reference' => 'catalog',
        'catalog_version' => 1,
        'waterfall_policy_reference' => 'fees',
        'waterfall_policy_version' => 1,
        'attribution_reference' => 'fixture',
        'attribution_version' => 1,
        'currency' => 'PHP',
        'total_price_minor' => 950,
        'snapshot_hash' => str_repeat('0', 64),
        'snapshot' => [],
        'source_client_funds_position_reference' => 'fixture:client',
        'commercial_clearing_position_reference' => 'position:41',
        'status' => 'posted',
        'accepted_at' => now(),
        'posted_at' => now(),
    ]);
    foreach ([500, 300, 150] as $index => $amount) {
        $ref = "WAJY:allocation:$index";
        app(TreasuryPositionOperationContract::class)->allocate(new TreasuryPositionAllocationData($ref, 'position:41', 'position:39', $amount, 'PHP', $ref, 'sale:WAJY'));
        $this->sale->allocations()->create([
            'sequence' => $index + 1,
            'policy_rule_reference' => $ref,
            'line_type' => 'fee',
            'category' => 'product_revenue',
            'recipient_reference' => 'principal:system',
            'destination_position_reference' => 'position:39',
            'amount_minor' => $amount,
            'currency' => 'PHP',
            'status' => 'posted',
            'treasury_operation_reference' => $ref,
            'metadata' => [],
        ]);
    }
    config(['x-change.commercial.revenue_sweep.route' => [
        'source_position' => 'position:39',
        'held_position' => 'position:40',
        'destination_position' => 'position:7',
        'source_account' => '999-000-00006-8',
        'destination_account' => '999-000-00001-9',
        'customer' => 'fixture-customer',
        'source_name' => 'Synthetic dedicated',
        'destination_name' => 'Synthetic Treasury',
        'bank_code' => 'TESTBANK',
    ]]);
    $this->bank = new class implements IdempotentAccountTransferProvider
    {
        public array $accounts = ['999-000-00006-8' => 950, '999-000-00001-9' => 0];

        public array $transfers = [];

        public int $submissions = 0;

        public bool $loseResponse = false;

        public AccountTransferStatus $status = AccountTransferStatus::Settled;

        public int $reportedFee = 0;

        public function providerCode(): string
        {
            return 'netbank';
        }

        public function submit(AccountTransferRequestData $request): AccountTransferResultData
        {
            $this->submissions++;
            if (! isset($this->transfers[$request->idempotencyKey])) {
                if ($this->accounts[$request->sourceAccountNumber] < $request->amountMinor) {
                    throw new RuntimeException('Insufficient bank funds');
                }
                $this->accounts[$request->sourceAccountNumber] -= $request->amountMinor;
                $this->accounts[$request->destinationAccountNumber] += $request->amountMinor;
                $this->transfers[$request->idempotencyKey] = $request;
            } elseif ($this->transfers[$request->idempotencyKey]->toArray() !== $request->toArray()) {
                throw new RuntimeException('Changed bank terms');
            }
            if ($this->loseResponse) {
                $this->loseResponse = false;
                throw new RuntimeException('Response lost after bank commit');
            }

            return new AccountTransferResultData(AccountTransferStatus::Pending, 'fixture-bank-id');
        }

        public function checkStatus(string $providerTransactionId): AccountTransferResultData
        {
            $r = reset($this->transfers);

            return new AccountTransferResultData($this->status, $providerTransactionId, new AccountTransferEvidenceData($r->reference, $r->sourceAccountNumber, $r->destinationAccountNumber, $r->sourceCustomerId, $r->amountMinor, 'PHP', 'DIRECT', $this->reportedFee));
        }
    };
});

it('sweeps WAJY once across bank accounts, inventories and product revenue positions', function (bool $loseResponse) {
    $service = app(SweepProductRevenue::class);
    expect(($this->balance)(39))->toBe(950)->and(($this->balance)(7))->toBe(0);
    $row = $service->prepare($this->sale);
    expect($service->prepare($this->sale)->id)->toBe($row->id);
    $this->bank->loseResponse = $loseResponse;
    if ($loseResponse) {
        expect(fn () => $service->advance($row, $this->bank))->toThrow(RuntimeException::class, 'Response lost after bank commit');
        expect(($this->balance)(40))->toBe(950)->and(($this->balance)(7))->toBe(0);
    }
    $this->bank->status = AccountTransferStatus::Pending;
    $service = app(SweepProductRevenue::class);
    expect($service->advance(RevenueSweep::findOrFail($row->id), $this->bank)->status)->toBe('pending');
    expect(($this->balance)(40))->toBe(950)->and(($this->balance)(7))->toBe(0);
    $this->bank->status = AccountTransferStatus::Settled;
    expect($service->advance($row, $this->bank)->status)->toBe('posted');
    expect($service->advance($service->prepare($this->sale), $this->bank)->status)->toBe('posted');
    expect($this->bank->accounts)->toBe(['999-000-00006-8' => 0, '999-000-00001-9' => 950])
        ->and($this->bank->transfers)->toHaveCount(1)->and($this->bank->submissions)->toBe($loseResponse ? 2 : 1)
        ->and(($this->balance)(39))->toBe(0)->and(($this->balance)(40))->toBe(0)->and(($this->balance)(7))->toBe(950)
        ->and(TreasuryInventory::where('inventory_reference', 'inventory:0068')->sole()->balance_minor)->toBe(0)
        ->and(TreasuryInventory::where('inventory_reference', 'inventory:0019')->sole()->balance_minor)->toBe(950)
        ->and(TreasuryPositionOperation::where('external_reference', $row->reference)->count())->toBe(2)
        ->and(DB::table('treasury_inventory_operations')->where('external_reference', $row->reference)->count())->toBe(1)
        ->and(RevenueSweep::count())->toBe(1);
})->with(['normal response' => false, 'lost response' => true]);

it('preserves the hold for review if the bank deducts a fee under separate invoicing', function () {
    $service = app(SweepProductRevenue::class);
    $row = $service->prepare($this->sale);
    $this->bank->reportedFee = 200;
    expect($service->advance($row, $this->bank)->status)->toBe('review_required')
        ->and($service->advance($row, $this->bank)->status)->toBe('review_required')
        ->and($this->bank->submissions)->toBe(1)->and(($this->balance)(40))->toBe(950)->and(($this->balance)(7))->toBe(0);
});

it('recovers a failed local posting from the saved bank ID without submitting again', function (): void {
    $service = app(SweepProductRevenue::class);
    $row = $service->prepare($this->sale);
    $failOnce = true;
    RevenueSweep::updating(function (RevenueSweep $sweep) use (&$failOnce): void {
        if ($sweep->status === 'posted' && $failOnce) {
            $failOnce = false;
            throw new RuntimeException('Fixture interruption before local commit');
        }
    });

    expect(fn () => $service->advance($row, $this->bank))->toThrow(RuntimeException::class, 'Fixture interruption before local commit');
    expect($row->refresh()->status)->toBe('pending')
        ->and($row->provider_transaction_id)->toBe('fixture-bank-id')
        ->and(DB::table('treasury_inventory_operations')->where('external_reference', $row->reference)->count())->toBe(0)
        ->and(TreasuryPositionOperation::where('external_reference', $row->reference)->count())->toBe(1)
        ->and(TreasuryInventory::where('inventory_reference', 'inventory:0068')->sole()->balance_minor)->toBe(950);
    expect(app(SweepProductRevenue::class)->advance($row, $this->bank)->status)->toBe('posted')
        ->and(($this->balance)(7))->toBe(950)
        ->and(($this->balance)(40))->toBe(0)
        ->and($this->bank->submissions)->toBe(1)
        ->and($this->bank->transfers)->toHaveCount(1)
        ->and(DB::table('treasury_inventory_operations')->where('external_reference', $row->reference)->count())->toBe(1);
});

it('keeps the original source position protected from a sale reversal during and after a revenue sweep', function (): void {
    $service = app(SweepProductRevenue::class);
    $row = $service->prepare($this->sale);
    $reverse = fn () => app(ReverseCommercialSale::class)->execute($this->sale->reference, 'fixture:reversal');
    expect($reverse)->toThrow(CommercialSaleConflict::class, 'revenue sweep must be resolved');
    expect($service->advance($row, $this->bank)->status)->toBe('posted');
    expect($reverse)->toThrow(CommercialSaleConflict::class, 'revenue sweep must be resolved');
    expect(($this->balance)(7))->toBe(950)->and($this->bank->transfers)->toHaveCount(1);
});

function commissionFixtureSweep(string $mode = 'active', int $limit = 2000): void
{
    $route = config('x-change.commercial.revenue_sweep.route');
    config(['x-change.commercial.automatic_revenue_sweep' => [
        'mode' => $mode, 'version' => 'fixture-v1', 'effective_at' => now()->subDay()->toIso8601String(),
        'operator_reference' => 'fixture:operator', 'per_sweep_minor' => $limit, 'daily_minor' => 3000,
        'route' => [...$route, 'source_account' => '113-001-00006-8', 'destination_account' => '113-001-00001-9'],
    ]]);
    CommercialSale::query()->update(['acceptance_event_reference' => 'pay-code-issued:voucher:1']);
}

it('keeps uncommissioned, historical, observed and over-limit issuances out of submission', function () {
    $service = app(AutomaticRevenueSweep::class);
    commissionFixtureSweep('observe');
    $sale = $this->sale->fresh();
    config(['x-change.commercial.automatic_revenue_sweep.effective_at' => now()->addDay()->toIso8601String()]);
    $service->capture($sale);
    expect(RevenueSweepRequest::count())->toBe(0);
    commissionFixtureSweep('observe');
    $service->capture($sale);
    $service->capture($sale);
    $row = RevenueSweepRequest::sole();
    expect($row->status)->toBe('observed')->and($row->amount_minor)->toBe(950);
    $service->process($row->id);
    expect(RevenueSweep::count())->toBe(0);
});

it('records a limit exception without reserving or calling the bank', function () {
    commissionFixtureSweep('active', 949);
    $service = app(AutomaticRevenueSweep::class);
    $service->capture($this->sale->fresh());
    $row = RevenueSweepRequest::sole();
    $service->process($row->id);
    expect($row->status)->toBe('limit_review')->and(RevenueSweep::count())->toBe(0);
});

it('retains uncertain automatic submissions for review without invoking the bank again', function () {
    commissionFixtureSweep();
    $this->bank->accounts = ['113-001-00006-8' => 950, '113-001-00001-9' => 0];
    $this->bank->loseResponse = true;
    app()->instance('emi.account-transfer.two-ledger.netbank', $this->bank);
    $service = app(AutomaticRevenueSweep::class);
    $service->capture($this->sale->fresh());
    $row = RevenueSweepRequest::sole();
    $service->process($row->id);
    $service->process($row->id);
    app(SweepProductRevenue::class)->advance(RevenueSweep::sole(), $this->bank);
    expect($row->fresh()->status)->toBe('review_required')->and($this->bank->submissions)->toBe(1)
        ->and(($this->balance)(40))->toBe(950);
});

it('reconciles delayed evidence during a pause but does not submit a paused request', function () {
    commissionFixtureSweep();
    $this->bank->accounts = ['113-001-00006-8' => 950, '113-001-00001-9' => 0];
    app()->instance('emi.account-transfer.two-ledger.netbank', $this->bank);
    $this->bank->status = AccountTransferStatus::Uncertain;
    $service = app(AutomaticRevenueSweep::class);
    $service->capture($this->sale->fresh());
    $row = RevenueSweepRequest::sole();
    config(['x-change.commercial.automatic_revenue_sweep.mode' => 'off']);
    $service->process($row->id);
    expect($this->bank->submissions)->toBe(0);
    $this->travel(6)->minutes();
    config(['x-change.commercial.automatic_revenue_sweep.mode' => 'active']);
    $service->process($row->id);
    expect($row->fresh()->status)->toBe('checking')->and(($this->balance)(40))->toBe(950);
    config(['x-change.commercial.automatic_revenue_sweep.mode' => 'off']);
    $this->bank->status = AccountTransferStatus::Settled;
    $this->travel(6)->minutes();
    $service->process($row->id);
    $service->process($row->id);
    expect($row->fresh()->status)->toBe('posted')->and(($this->balance)(7))->toBe(950)
        ->and($this->bank->submissions)->toBe(1);
});

it('allows only the worker claiming a held automatic sweep to reach the provider', function () {
    commissionFixtureSweep();
    $this->bank->accounts = ['113-001-00006-8' => 950, '113-001-00001-9' => 0];
    $this->bank->status = AccountTransferStatus::Pending;
    app()->instance('emi.account-transfer.two-ledger.netbank', $this->bank);
    $service = app(SweepProductRevenue::class);
    $row = $service->prepare($this->sale, config('x-change.commercial.automatic_revenue_sweep.route'), 950);
    // A competing worker has won the submission claim and is still waiting for the bank.
    RevenueSweep::whereKey($row->id)->where('status', 'held')->update(['status' => 'submitting']);
    expect($service->advance($row, $this->bank)->status)->toBe('submitting')
        ->and($this->bank->submissions)->toBe(0)->and(($this->balance)(40))->toBe(950);
});

it('checks the submission day limit before making a held transfer', function () {
    commissionFixtureSweep();
    $service = app(AutomaticRevenueSweep::class);
    $service->capture($this->sale->fresh());
    config(['x-change.commercial.automatic_revenue_sweep.daily_minor' => 949]);
    $row = RevenueSweepRequest::sole();
    $service->process($row->id);
    expect($row->fresh()->status)->toBe('limit_review')->and($row->fresh()->reason)->toBe('submission_day_limit')
        ->and(RevenueSweep::count())->toBe(0);
});

it('stops for a confirmed bank deduction even when the two-ledger reader returns uncertain', function () {
    commissionFixtureSweep();
    $this->bank->accounts = ['113-001-00006-8' => 950, '113-001-00001-9' => 0];
    $this->bank->status = AccountTransferStatus::Uncertain;
    app()->instance('emi.account-transfer.two-ledger.netbank', $this->bank);
    $detail = Mockery::mock(IdempotentAccountTransferProvider::class);
    $detail->shouldReceive('providerCode')->andReturn('netbank');
    $detail->shouldReceive('checkStatus')->once()->with('fixture-bank-id')->andReturnUsing(function () {
        $request = reset($this->bank->transfers);

        return new AccountTransferResultData(AccountTransferStatus::Settled, 'fixture-bank-id',
            new AccountTransferEvidenceData($request->reference, $request->sourceAccountNumber, $request->destinationAccountNumber,
                $request->sourceCustomerId, 950, 'PHP', 'DIRECT', 50));
    });
    config(['emi.account_transfer_providers.netbank' => 'fixture.detail']);
    app()->instance('fixture.detail', $detail);
    $service = app(AutomaticRevenueSweep::class);
    $service->capture($this->sale->fresh());
    $row = RevenueSweepRequest::sole();
    $service->process($row->id);
    expect($row->fresh()->status)->toBe('review_required')->and(RevenueSweep::sole()->status)->toBe('review_required')
        ->and(($this->balance)(40))->toBe(950)->and(($this->balance)(7))->toBe(0)->and($this->bank->submissions)->toBe(1);
});

it('completes the commissioned sweep route from the same settled issuance only', function (bool $wrongPair, bool $legacyReview) {
    commissionFixtureSweep();
    $policy = 'x-change.commercial.automatic_revenue_sweep.route';
    $route = config($policy);
    foreach (['customer', 'source_name', 'destination_name', 'bank_code'] as $field) {
        unset($route[$field]);
    }
    config([$policy => $route]);
    $wire = new AccountTransferRequestData('netbank', 'fixture-issue', 'fixture-key', $route['source_account'], 'fixture-customer',
        $wrongPair ? '113-001-00007-3' : $route['destination_account'], 1700, 'PHP', 'Fixture source', 'Fixture escrow', 'TESTBANK');
    $payload = $wire->toArray();
    ReserveTransfer::create([
        'reference' => $wire->reference, 'idempotency_hash' => hash('sha256', $wire->idempotencyKey),
        'request_fingerprint' => hash('sha256', json_encode([$payload, 'connection:0068', 'connection:0019'], JSON_THROW_ON_ERROR)),
        'provider' => 'netbank', 'request_ciphertext' => $payload, 'amount_minor' => 1700, 'currency' => 'PHP',
        'source_treasury_connection' => 'connection:0068', 'reserve_treasury_connection' => 'connection:0019',
        'status' => 'issued', 'transfer_kind' => 'issuance', 'voucher_id' => 1,
        'provider_settled_at' => now(), 'treasury_posted_at' => now(), 'issued_at' => now(),
    ]);
    $this->bank->accounts = [$route['source_account'] => 950, $route['destination_account'] => 0];
    app()->instance('emi.account-transfer.two-ledger.netbank', $this->bank);
    $service = app(AutomaticRevenueSweep::class);
    $service->capture($this->sale->fresh());
    $request = RevenueSweepRequest::sole();
    if ($legacyReview) {
        $request->update(['status' => 'review_required', 'reason' => 'ErrorException', 'next_check_at' => null, 'checks' => 1, 'submission_day' => now()->toDateString()]);
        $operator = actingAsTestUser(0);
        $approve = fn (int $amount) => app(RecoverIncompleteSweepRoute::class)->approve($operator, $request->id, $this->sale->id, $amount, 'fixture-approval');
        Gate::define('x-change.recovery.manage', fn () => false);
        expect(fn () => $approve(950))->toThrow(AuthorizationException::class);
        Gate::define('x-change.recovery.manage', fn () => true);
        expect(fn () => $approve(951))->toThrow(RuntimeException::class);
        $request->update(['reason' => 'unknown_submission']);
        expect(fn () => $approve(950))->toThrow(RuntimeException::class);
        $request->update(['reason' => 'ErrorException']);
        DB::beginTransaction();
        try {
            RevenueSweep::create(['commercial_sale_id' => $this->sale->id, 'reference' => 'fixture-existing-sweep', 'terms' => [], 'status' => 'submitting']);
            expect(fn () => $approve(950))->toThrow(RuntimeException::class, 'pre-submission failure');
        } finally {
            DB::rollBack();
        }
        $approve(950);
        expect(fn () => $approve(950))->toThrow(RuntimeException::class);
        $audit = ExecutionJournalEntry::where('event_type', 'revenue_sweep.route_recovery_approved')->sole();
        expect($audit->payload['approval_reference'])->toBe('fixture-approval')
            ->and($audit->payload['previous_reason'])->toBe('ErrorException')
            ->and($request->fresh()->checks)->toEqual(1)->and($this->bank->submissions)->toBe(0);
    }
    $service->process($request->id);
    $service->process($request->id);
    if ($wrongPair) {
        expect($request->fresh()->status)->toBe('review_required')->and(RevenueSweep::count())->toBe(0)
            ->and($this->bank->submissions)->toBe(0);

        return;
    }
    expect($request->fresh()->status)->toBe('posted')->and($this->bank->submissions)->toBe(1)
        ->and(RevenueSweep::sole()->terms['request'])->toMatchArray([
            'sourceCustomerId' => 'fixture-customer', 'sourceName' => 'Fixture source',
            'destinationName' => 'Fixture escrow', 'destinationBankCode' => 'TESTBANK', 'amountMinor' => 950,
        ]);
})->with(['matching issued reserve' => [false, false], 'another destination' => [true, false], 'approved existing request' => [false, true]]);
