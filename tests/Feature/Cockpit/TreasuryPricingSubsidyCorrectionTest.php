<?php

declare(strict_types=1);

use Bavix\Wallet\Models\Transaction;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LBHurtado\Wallet\Treasury\Adapters\Bavix\BavixTreasuryPositionOperationRuntime;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionProvisioningContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionAllocationData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionDefinitionData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionDerecognitionData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionRecognitionData;
use LBHurtado\Wallet\Treasury\Enums\TreasuryCustodyMode;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;
use LBHurtado\XChange\Enums\TreasuryOperatorCapability;
use LBHurtado\XChange\Models\TreasuryOperatorAuthorization;
use LBHurtado\XChange\Services\Treasury\TreasuryOperatorAuthority;
use LBHurtado\XChange\Tests\Fakes\User;

interface PricingSubsidyTestRuntime extends TreasuryPositionOperationContract
{
    public function correctPricingSubsidy(string $source, int $recognition, int $allocation, string $authorization): TreasuryPositionDerecognitionData;
}

it('requires distinct, current Treasury grants scoped to the exact correction before posting', function (): void {
    enableNetbankTreasuryForTests();

    $executor = User::query()->create(['name' => 'Executor', 'email' => 'executor@example.test', 'password' => 'password']);
    $approver = User::query()->create(['name' => 'Approver', 'email' => 'approver@example.test', 'password' => 'password']);
    $uri = route('x-change.cockpit.funding.treasury.pricing-subsidy-corrections.store');
    $input = ['source_position_reference' => 'product-revenue:test', 'recognition_id' => 6696, 'allocation_id' => 6697];
    $scope = 'pricing-subsidy:'.hash('sha256', json_encode(array_values($input), JSON_THROW_ON_ERROR));

    $post = function (array $payload) use ($uri) {
        $this->app->forgetInstance(TreasuryOperatorAuthority::class);

        return $this->postJson($uri, $payload);
    };

    $post($input)->assertUnauthorized();
    $this->actingAs($executor);
    $post($input)->assertForbidden();

    $grant = fn (User $actor, TreasuryOperatorCapability $capability): TreasuryOperatorAuthorization => TreasuryOperatorAuthorization::query()->create([
        'operator_type' => $actor->getMorphClass(),
        'operator_id' => $actor->getKey(),
        'capability' => $capability->value,
        'authorization_reference' => $scope.':'.$capability->value,
        'valid_from' => now()->subMinute(),
    ]);

    $grant($executor, TreasuryOperatorCapability::ExecuteReconciliation);
    $post($input)->assertForbidden();
    $approval = $grant($executor, TreasuryOperatorCapability::ApproveReconciliation);
    $post($input)->assertForbidden();
    $approval->update(['operator_id' => $approver->getKey(), 'revoked_at' => now()]);
    $post($input)->assertForbidden();
    $approval->update(['revoked_at' => null]);
    $post([...$input, 'allocation_id' => 6698])->assertForbidden();
    $this->actingAs($approver);
    $post($input)->assertForbidden();

    $this->instance(TreasuryPositionOperationContract::class, Mockery::mock(TreasuryPositionOperationContract::class));
    $this->actingAs($executor);
    $post($input)->assertServiceUnavailable();

    $runtime = Mockery::mock(PricingSubsidyTestRuntime::class);
    $runtime->shouldReceive('correctPricingSubsidy')->twice()
        ->with($input['source_position_reference'], 6696, 6697, $scope)
        ->andReturn(new TreasuryPositionDerecognitionData(
            operationReference: 'reset:test:pricing-subsidy:6696:450',
            sourcePositionReference: $input['source_position_reference'],
            amountMinor: 450,
            currency: 'PHP',
            idempotencyKey: 'reset:test:pricing-subsidy:6696:450',
            externalReference: 'fixture',
        ));
    $this->instance(TreasuryPositionOperationContract::class, $runtime);

    foreach ([1, 2] as $attempt) {
        $post([...$input, 'amount_minor' => 10000, 'operator_id' => $approver->getKey()])
            ->assertOk()
            ->assertExactJson([
                'operation_reference' => 'reset:test:pricing-subsidy:6696:450',
                'amount_minor' => 450,
                'currency' => 'PHP',
            ]);
    }
});

it('posts one authorized 450-centavo correction using the real wallet runtime', function (bool $singleOperator): void {
    Http::preventStrayRequests();
    $system = enableNetbankTreasuryForTests();
    $executor = User::query()->create(['name' => 'Executor', 'email' => 'executor@example.test', 'password' => 'password']);
    $approver = User::query()->create(['name' => 'Approver', 'email' => 'approver@example.test', 'password' => 'password']);
    $provision = function (User $principal, TreasuryPositionPurpose $purpose): TreasuryPosition {
        $reference = 'subsidy-fixture:'.$purpose->value;
        app(TreasuryPositionProvisioningContract::class)->provision($principal, new TreasuryPositionDefinitionData(
            positionReference: $reference,
            principalReference: 'principal:user:'.$principal->getKey(),
            mandateReference: 'mandate:'.$reference,
            settlementResourceReference: 'resource:netbank:subsidy-fixture:php',
            settlementResourceType: 'provider_deposit_account',
            provider: 'netbank',
            connectionReference: 'netbank-primary',
            currency: 'PHP',
            decimalPlaces: 2,
            purpose: $purpose,
            custodyMode: TreasuryCustodyMode::ProviderProjection,
            legalProfile: 'treasury-settlement-ph-v1',
            legalProfileVersion: '2026-07-24.1',
            idempotencyKey: 'register:'.$reference,
            reconciliationReference: 'reconciliation:subsidy-fixture',
        ));

        return TreasuryPosition::query()->where('position_reference', $reference)->sole();
    };
    $clearing = $provision($system, TreasuryPositionPurpose::TreasuryClearing);
    $revenue = $provision($system, TreasuryPositionPurpose::ProductRevenue);
    $client = $provision($executor, TreasuryPositionPurpose::ClientFunds);
    $revenueLedger = Wallet::query()->findOrFail($revenue->internal_ledger_id);
    DB::transaction(fn () => $revenueLedger->deposit(1115_60));

    $runtime = app(TreasuryPositionOperationContract::class);
    expect($runtime)->toBeInstanceOf(BavixTreasuryPositionOperationRuntime::class);
    $evidence = ['funding_order_reference' => 'subsidy-fixture', 'approved_by' => 'historical-fixture-operator'];
    $runtime->recognize(new TreasuryPositionRecognitionData(
        operationReference: 'recognize:subsidy-fixture',
        destinationPositionReference: $clearing->position_reference,
        amountMinor: 450,
        currency: 'PHP',
        idempotencyKey: 'recognize:subsidy-fixture',
        externalReference: 'virtual-loss:public-auto-generate:subsidy-fixture',
        metadata: $evidence,
    ));
    $runtime->allocate(new TreasuryPositionAllocationData(
        operationReference: 'allocate:subsidy-fixture',
        sourcePositionReference: $clearing->position_reference,
        destinationPositionReference: $client->position_reference,
        amountMinor: 450,
        currency: 'PHP',
        idempotencyKey: 'allocate:subsidy-fixture',
        externalReference: 'recognize:subsidy-fixture',
        metadata: $evidence,
    ));

    $recognition = TreasuryPositionOperation::query()->where('operation_reference', 'recognize:subsidy-fixture')->sole();
    $allocation = TreasuryPositionOperation::query()->where('operation_reference', 'allocate:subsidy-fixture')->sole();
    $input = [
        'source_position_reference' => $revenue->position_reference,
        'recognition_id' => $recognition->id,
        'allocation_id' => $allocation->id,
    ];
    $scope = 'pricing-subsidy:'.hash('sha256', json_encode(array_values($input), JSON_THROW_ON_ERROR));

    $capability = $singleOperator
        ? TreasuryOperatorCapability::ExecuteSingleOperatorPricingSubsidy
        : TreasuryOperatorCapability::ExecuteReconciliation;
    $operators = [$capability->value => $executor];
    if (! $singleOperator) {
        $operators[TreasuryOperatorCapability::ApproveReconciliation->value] = $approver;
    }

    foreach ($operators as $capability => $operator) {
        $this->artisan('x-change:treasury:authorize-operator', [
            'operator' => $operator->email,
            '--column' => 'email',
            '--capability' => [$capability],
            '--authorization-reference' => $scope,
        ])->assertSuccessful();
    }

    $transactionCount = Transaction::query()->count();
    $inventoryCount = DB::table('treasury_inventory_operations')->count();
    $uri = route('x-change.cockpit.funding.treasury.pricing-subsidy-corrections.store');
    $authorizationReference = $scope;
    if ($singleOperator) {
        $this->actingAs($executor)->postJson($uri, $input)->assertForbidden();
        config()->set('x-change.treasury.single_operator_pricing_subsidy_scope', $scope);
        $this->postJson($uri, [...$input, 'allocation_id' => $allocation->id + 1])->assertForbidden();
        $this->actingAs($approver)->postJson($uri, $input)->assertForbidden();
        $grant = TreasuryOperatorAuthorization::query()->sole();
        $grant->update(['revoked_at' => now()]);
        $this->actingAs($executor)->postJson($uri, $input)->assertForbidden();
        $grant->update(['revoked_at' => null]);
        $authorizationReference = $grant->authorization_reference.':grant:'.$grant->getKey()
            .':operator:'.$executor->getKey();
        expect(Transaction::query()->count())->toBe($transactionCount);
    }

    $reference = "reset:netbank-primary:pricing-subsidy:{$recognition->id}:450";
    expect($revenueLedger->fresh()->getRawOriginal('balance'))->toEqual(1115_60);
    $first = $this->actingAs($executor)->postJson($uri, $input)->assertOk()->assertExactJson([
        'operation_reference' => $reference,
        'amount_minor' => 450,
        'currency' => 'PHP',
    ]);
    $this->postJson($uri, $input)->assertOk()->assertExactJson($first->json());

    $correction = TreasuryPositionOperation::query()->where('operation_reference', $reference)->sole();
    expect($revenueLedger->refresh()->getRawOriginal('balance'))->toEqual(1111_10)
        ->and(Wallet::query()->findOrFail($client->internal_ledger_id)->getRawOriginal('balance'))->toEqual(450)
        ->and($correction->source_position_id)->toBe($revenue->id)
        ->and($correction->metadata['authorization_reference'])->toBe($authorizationReference)
        ->and($correction->metadata['provider_inventory_changed'])->toBeFalse()
        ->and(Transaction::query()->count())->toBe($transactionCount + 1)
        ->and(DB::table('treasury_inventory_operations')->count())->toBe($inventoryCount);
    Http::assertNothingSent();
})->with(['two operators' => [false], 'single scoped operator' => [true]]);
