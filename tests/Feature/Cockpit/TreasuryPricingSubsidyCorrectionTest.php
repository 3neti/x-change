<?php

declare(strict_types=1);

use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionDerecognitionData;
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
