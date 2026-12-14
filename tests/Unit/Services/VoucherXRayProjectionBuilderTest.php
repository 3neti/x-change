<?php

declare(strict_types=1);

use LBHurtado\Voucher\Enums\VoucherInputField;
use LBHurtado\XChange\Models\DisbursementReconciliation;
use LBHurtado\XChange\Services\XRay\VoucherXRayProjectionBuilder;

it('projects voucher details into an x-ray disclosure payload', function (): void {
    $projection = app(VoucherXRayProjectionBuilder::class)->build((object) [
        'code' => 'XRAY-1234',
        'amount' => 1500.00,
        'currency' => 'PHP',
        'status' => 'issued',
        'issuer_id' => 7,
        'claimed' => false,
        'fully_claimed' => false,
        'instructions' => [
            'cash' => [
                'currency' => 'PHP',
                'validation' => [
                    'secret' => '1234',
                    'mobile' => '09171234567',
                ],
                'slices' => [
                    [
                        'id' => 'slice_1',
                        'amount' => 800,
                        'description' => 'Buy coffee',
                    ],
                ],
            ],
            'inputs' => [
                'fields' => ['mobile', 'bank_account', 'otp'],
            ],
            'rider' => [
                'message' => 'Read before claiming.',
                'url' => 'https://example.com/rider',
            ],
        ],
    ]);

    expect($projection['status'])->toBe('claimable')
        ->and($projection['requirements'])->toHaveCount(5)
        ->and(collect($projection['requirements'])->pluck('key')->all())->toContain('mobile', 'bank_account', 'otp', 'secret', 'assigned_mobile')
        ->and($projection['remaining_slices'])->toHaveCount(1)
        ->and($projection['remaining_slices'][0]['label'])->toBe('Buy coffee')
        ->and($projection['redirect_url'])->toBe('https://example.com/rider')
        ->and($projection['allow']['amount'])->toBeFalse()
        ->and($projection['allow']['rider_preclaim'])->toBeTrue();
});

it('projects enum-backed input fields as visible x-ray requirements', function (): void {
    $projection = app(VoucherXRayProjectionBuilder::class)->build((object) [
        'code' => 'XRAY-ONBD',
        'amount' => 0,
        'currency' => 'PHP',
        'status' => 'issued',
        'claimed' => false,
        'fully_claimed' => false,
        'instructions' => [
            'inputs' => [
                'fields' => [
                    VoucherInputField::NAME,
                    VoucherInputField::EMAIL,
                    VoucherInputField::MOBILE,
                ],
            ],
        ],
    ]);

    expect(collect($projection['requirements'])->pluck('key')->all())
        ->toBe(['name', 'email', 'mobile']);
});

it('projects onboarding vouchers with accept invitation claim presentation', function (): void {
    $projection = app(VoucherXRayProjectionBuilder::class)->build((object) [
        'code' => 'XRAY-ONBD',
        'amount' => 0,
        'currency' => 'PHP',
        'status' => 'issued',
        'claimed' => false,
        'fully_claimed' => false,
        'instructions' => [
            'onboarding' => true,
            'execution' => [
                'driver' => 'onboarding_account_provisioning',
            ],
        ],
    ]);

    expect($projection['presentation'])->toMatchArray([
        'title' => 'Accept Invitation',
        'primary_action_label' => 'Continue',
        'eyebrow' => 'Invitation code',
        'subject_label' => 'Invitation code',
        'confirmation_title' => 'Review your details',
        'confirmation_label' => 'Create my account',
        'intent' => 'commissioning_invitation',
        'source' => 'flow_default',
        'success' => [
            'schema' => 'x-change.onboarding-success-presentation.v1',
            'eyebrow' => 'Welcome',
            'title_template' => 'Welcome to {app_name}',
            'account_label' => 'account',
            'account_message' => 'Your account is ready.',
            'receipt_label' => 'Invitation accepted',
            'receipt_code' => 'XRAY-ONBD',
            'body' => 'You can now use your account workspace and manage account funding activity.',
            'primary_action_intent' => 'enter_workspace',
        ],
    ]);
});

it('projects maker onboarding success with client funds vocabulary when funded', function (): void {
    $projection = app(VoucherXRayProjectionBuilder::class)->build((object) [
        'code' => 'MAKE-1000',
        'amount' => 1000,
        'currency' => 'PHP',
        'status' => 'issued',
        'claimed' => false,
        'fully_claimed' => false,
        'instructions' => [
            'onboarding' => true,
            'cash' => [
                'amount' => 1000,
                'currency' => 'PHP',
            ],
            'execution' => [
                'driver' => 'onboarding_account_provisioning',
            ],
            'metadata' => [
                'custom' => [
                    'x_payout_commissioning' => [
                        'role' => 'maker',
                    ],
                ],
            ],
        ],
    ]);

    expect($projection['presentation']['success'])->toMatchArray([
        'account_label' => 'Maker account',
        'account_message' => 'Your Maker account is ready.',
        'body' => 'You can now prepare Pay Codes and submit payout work for checker approval.',
        'funds' => [
            'label' => 'Client Funds',
            'amount' => '₱1,000.00',
            'text' => '₱1,000.00 available for instructions',
        ],
        'primary_action_role' => 'Maker',
    ]);
});

it('projects checker onboarding success without funded copy when unfunded', function (): void {
    $projection = app(VoucherXRayProjectionBuilder::class)->build((object) [
        'code' => 'CHKR-0000',
        'amount' => 0,
        'currency' => 'PHP',
        'status' => 'issued',
        'claimed' => false,
        'fully_claimed' => false,
        'instructions' => [
            'onboarding' => true,
            'cash' => [
                'amount' => 0,
                'currency' => 'PHP',
            ],
            'execution' => [
                'driver' => 'onboarding_account_provisioning',
            ],
            'metadata' => [
                'custom' => [
                    'x_payout_commissioning' => [
                        'role' => 'checker',
                    ],
                ],
            ],
        ],
    ]);

    expect($projection['presentation']['success'])->toMatchArray([
        'account_label' => 'Checker account',
        'account_message' => 'Your Checker account is ready.',
        'body' => 'You can now review payout work and monitor completed instructions.',
        'primary_action_role' => 'Checker',
    ]);
    expect($projection['presentation']['success'])->not->toHaveKey('funds');
});

it('lets voucher instruction presentation override x-ray claim copy', function (): void {
    $projection = app(VoucherXRayProjectionBuilder::class)->build((object) [
        'code' => 'XRAY-COPY',
        'amount' => 25,
        'currency' => 'PHP',
        'status' => 'issued',
        'claimed' => false,
        'fully_claimed' => false,
        'instructions' => [
            'metadata' => [
                'presentation' => [
                    'claim' => [
                        'title' => 'Join Payroll',
                        'primary_action_label' => 'Accept Payroll Invite',
                        'intent' => 'payroll_invitation',
                    ],
                ],
            ],
        ],
    ]);

    expect($projection['presentation'])->toMatchArray([
        'title' => 'Join Payroll',
        'primary_action_label' => 'Accept Payroll Invite',
        'intent' => 'payroll_invitation',
        'source' => 'instructions',
    ]);
});

it('keeps ordinary x-ray claim presentation backward compatible', function (): void {
    $projection = app(VoucherXRayProjectionBuilder::class)->build((object) [
        'code' => 'XRAY-CASH',
        'amount' => 200,
        'currency' => 'PHP',
        'status' => 'issued',
        'claimed' => false,
        'fully_claimed' => false,
        'instructions' => [],
    ]);

    expect($projection['presentation'])->toMatchArray([
        'title' => 'Claim Pay Code',
        'primary_action_label' => 'Start Claim',
        'intent' => 'claim',
        'source' => 'fallback',
    ]);
});

it('projects partially claimed vouchers as partially claimable', function (): void {
    $projection = app(VoucherXRayProjectionBuilder::class)->build((object) [
        'code' => 'XRAY-SLICE',
        'amount' => 200,
        'currency' => 'PHP',
        'status' => 'issued',
        'claimed' => true,
        'fully_claimed' => false,
        'instructions' => [],
    ]);

    expect($projection['status'])->toBe('partially_claimable');
});

it('does not call a failed reusable balance activation partially claimable', function (): void {
    $voucher = issueVoucher(validVoucherInstructions(100, 'INSTAPAY', [
        'execution' => ['driver' => 'stored_value'],
        'inputs' => ['fields' => ['mobile', 'otp']],
    ]));
    $projection = app(VoucherXRayProjectionBuilder::class)->build((object) [
        'code' => $voucher->code,
        'amount' => 100,
        'currency' => 'PHP',
        'status' => 'issued',
        'claimed' => true,
        'fully_claimed' => false,
        'instructions' => data_get($voucher->metadata, 'instructions'),
    ], $voucher);

    expect($projection['status'])->toBe('claimable');
});

it('shows the disbursement claim before a loan repayment and payment after it is finalized', function (): void {
    $user = actingAsTestUser();
    $voucher = issueVoucher(validVoucherInstructions(amount: 50, overrides: [
        'voucher_type' => 'settlement',
        'target_amount' => 60,
        'rules' => ['settlement_mode' => 'disburse_then_repay', 'min_payment' => 30, 'max_payment' => 30],
        'metadata' => ['flow_type' => 'settlement', 'issuer_id' => (string) $user->id, 'collection_wallet_id' => $user->wallet->id],
    ]));
    $builder = app(VoucherXRayProjectionBuilder::class);
    $before = $builder->build($voucher);
    expect($before['status'])->toBe('claimable')
        ->and(data_get($before, 'next_actions.0.key'))->toBe('claim')
        ->and(data_get($before, 'presentation.intent'))->not->toBe('payable_collection');
    $this->postJson('/api/x/v1/pay-codes/x-ray', ['code' => $voucher->code, 'channel' => 'claim'])
        ->assertOk()->assertJsonPath('data.xray.status', 'claimable')
        ->assertJsonPath('data.xray.next_actions.0.key', 'claim');

    $reconciliation = DisbursementReconciliation::query()->create([
        'voucher_id' => $voucher->id, 'voucher_code' => $voucher->code, 'claim_type' => 'withdraw',
        'provider' => 'netbank', 'provider_reference' => 'loan-xray-stage',
        'status' => 'pending', 'internal_status' => 'pending', 'amount' => 50, 'currency' => 'PHP',
    ]);
    expect($builder->build($voucher)['status'])->not->toBe('payable')
        ->and(data_get($builder->build($voucher), 'next_actions.0.key'))->not->toBe('pay');

    $reconciliation->update(['status' => 'succeeded', 'internal_status' => 'finalized']);
    $after = $builder->build($voucher->fresh());
    expect($after['status'])->toBe('payable')
        ->and(data_get($after, 'next_actions.0.key'))->toBe('pay')
        ->and(data_get($after, 'presentation.intent'))->toBe('payable_collection');
    $this->postJson('/api/x/v1/pay-codes/x-ray', ['code' => $voucher->code, 'channel' => 'claim'])
        ->assertOk()->assertJsonPath('data.xray.status', 'payable')
        ->assertJsonPath('data.xray.next_actions.0.key', 'pay');
    $this->get(route('x-change.claim.show', ['code' => $voucher->code]))
        ->assertRedirect(route('x-change.pay.show', ['code' => $voucher->code]));
});

it('offers patient attestation before payment on a zero-value PhilHealth settlement claim', function (): void {
    $user = actingAsTestUser();
    $voucher = issueVoucher(validVoucherInstructions(
        amount: 0.00,
        settlementRail: 'INSTAPAY',
        overrides: [
            'voucher_type' => 'settlement',
            'target_amount' => 20.00,
            'inputs' => ['fields' => ['signature']],
            'metadata' => [
                'flow_type' => 'settlement',
                'collection_wallet_id' => $user->wallet->id,
            ],
        ],
    ));
    $metadata = $voucher->metadata;
    data_set($metadata, 'instructions.execution', [
        'schema' => 'voucher.execution.v2',
        'driver' => 'settlement_envelope',
        'settlement' => ['driver' => 'philhealth-bst'],
        'events' => [
            'attest' => ['actor' => 'beneficiary'],
            'review' => ['actor' => 'hospital_reviewer'],
        ],
    ]);
    $voucher->forceFill(['metadata' => $metadata])->save();

    $this->postJson('/api/x/v1/pay-codes/x-ray', ['code' => $voucher->code, 'channel' => 'claim'])
        ->assertOk()
        ->assertJsonPath('data.xray.status', 'claimable')
        ->assertJsonPath('data.xray.presentation.primary_action_label', 'Start attestation')
        ->assertJsonPath('data.xray.presentation.intent', 'claim')
        ->assertJsonCount(1, 'data.xray.next_actions')
        ->assertJsonPath('data.xray.next_actions.0.key', 'claim');
});

it('projects payable vouchers with collection progress and pay action', function (): void {
    $user = actingAsTestUser();
    $voucher = issueVoucher(validVoucherInstructions(
        amount: 0.00,
        settlementRail: 'INSTAPAY',
        overrides: [
            'voucher_type' => 'payable',
            'target_amount' => 100.00,
            'metadata' => [
                'flow_type' => 'collectible',
                'issuer_id' => (string) $user->id,
                'collection_wallet_id' => $user->wallet->id,
            ],
        ],
    ));

    $projection = app(VoucherXRayProjectionBuilder::class)->build($voucher);

    expect($projection['status'])->toBe('payable')
        ->and(data_get($projection, 'collection_progress.target_amount_minor'))->toBe(10000)
        ->and(data_get($projection, 'collection_progress.remaining_to_collect_minor'))->toBe(10000)
        ->and($projection['next_actions'][0])->toMatchArray([
            'key' => 'pay',
            'label' => 'Pay now',
        ])
        ->and($projection['next_actions'][0]['url'])->toContain($voucher->code);
});

it('uses the shared workflow descriptor for a persisted claimable voucher', function (): void {
    $voucher = issueVoucher();

    $projection = app(VoucherXRayProjectionBuilder::class)->build($voucher);

    expect(data_get($projection, 'claim_workflow.state'))->toBe('resolved')
        ->and(data_get($projection, 'claim_workflow.key'))->toBe('disbursement.v1')
        ->and(data_get($projection, 'presentation.title'))->toBe('Disbursement Details')
        ->and(data_get($projection, 'presentation.intent'))->toBe('disbursement.v1')
        ->and(data_get($projection, 'presentation.source'))->toBe('workflow');
});

it('projects conflicting historical claim intent as attention without actions or rider redirects', function (): void {
    $voucher = issueVoucher(validVoucherInstructions(overrides: [
        'rider' => [
            'message' => 'Continue immediately.',
            'url' => 'https://example.test/unsafe-next-step',
        ],
    ]));
    $metadata = $voucher->getAttribute('metadata');
    data_set($metadata, 'instructions.execution.driver', 'unsupported_historical_driver');
    $voucher->forceFill(['metadata' => $metadata])->save();

    $projection = app(VoucherXRayProjectionBuilder::class)->build($voucher->refresh());

    expect($projection['status'])->toBe('needs_attention')
        ->and(data_get($projection, 'claim_workflow.state'))->toBe('needs_attention')
        ->and(data_get($projection, 'claim_workflow.key'))->toBeNull()
        ->and(data_get($projection, 'claim_workflow.attention.key'))->toBe('unsupported_claim_journey')
        ->and(data_get($projection, 'presentation.intent'))->toBe('claim.journey-attention')
        ->and(data_get($projection, 'presentation.source'))->toBe('workflow')
        ->and($projection['next_actions'])->toBe([])
        ->and($projection['redirect_url'])->toBeNull()
        ->and($projection['stages'])->toBe([])
        ->and(data_get($projection, 'allow.rider_preclaim'))->toBeFalse();

    $this->postJson('/api/x/v1/pay-codes/x-ray', [
        'code' => $voucher->code,
        'channel' => 'claim',
    ])->assertOk()
        ->assertJsonPath('data.xray.status', 'needs_attention')
        ->assertJsonPath('data.xray.claim_workflow.state', 'needs_attention')
        ->assertJsonPath('data.xray.claim_workflow.attention.key', 'unsupported_claim_journey')
        ->assertJsonPath('data.xray.next_actions', []);
});
