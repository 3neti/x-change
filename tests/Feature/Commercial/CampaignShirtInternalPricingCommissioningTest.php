<?php

declare(strict_types=1);

use LBHurtado\XChange\Contracts\CommercialComponentEconomicsResolverContract;
use LBHurtado\XChange\Enums\CommercialOperatorCapability;
use LBHurtado\XChange\Models\CommercialOperatorAuthorization;
use LBHurtado\XChange\Services\Commercial\ProvisionCommercialBaselines;

it('commissions internal-owner shirt tariffs without an external designation', function (): void {
    config()->set('x-change.commercial.legal_trace.legal_entity_reference', 'legal-entity:x-change:test');
    config()->set('x-change.commercial.legal_trace.profile_version', 'test-v1');
    config()->set('x-change.commercial.component_economics.bootstrap.destination_kind', 'internal_owner');
    config()->set('x-change.commercial.component_economics.bootstrap.recipient_reference', 'product:pay-code');
    app(ProvisionCommercialBaselines::class)->provision('commissioning-manifest:shirt-internal');

    $operator = actingAsTestUser();
    CommercialOperatorAuthorization::query()->create([
        'operator_type' => $operator->getMorphClass(), 'operator_id' => $operator->getKey(),
        'capability' => CommercialOperatorCapability::CommissionCampaignShirtPricing->value,
        'authorization_reference' => 'owner-request:internal-shirt', 'valid_from' => now()->subMinute(),
    ]);
    $this->artisan('x-change:commercial:commission-campaign-shirt-pricing', [
        'operator' => $operator->getKey(), '--authorization-reference' => 'owner-request:internal-shirt',
    ])->assertSuccessful();

    $economics = app(CommercialComponentEconomicsResolverContract::class)->resolve('pay_code');
    $rule = collect($economics->components)->firstWhere('componentReference', 'inputs.fields.color')->allocationSchedule->rules[0];
    expect($rule->destinationKind->value)->toBe('internal_owner')
        ->and($rule->recipientReference)->toBe('product:pay-code')
        ->and($rule->designationReference)->toBeNull();
});
