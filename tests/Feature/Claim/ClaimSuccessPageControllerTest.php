<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Data\Redemption\SubmitPayCodeClaimResultData;
use LBHurtado\XChange\Http\Controllers\Web\Claim\ClaimSuccessPageController;
use LBHurtado\XChange\Models\VoucherClaim;
use LBHurtado\XChange\Models\VoucherCollection;
use LBHurtado\XChange\Services\Execution\CampaignCoverageCompletionExecutionDriver;
use LBHurtado\XChange\Services\Execution\CollectionPaymentCompletionExecutionDriver;
use LBHurtado\XChange\Support\Claim\ClaimDestinationReceipt;
use LBHurtado\XChange\Support\Claim\ClaimExperiencePayload;
use LBHurtado\XChange\Support\Claim\CompiledClaimResultSession;
use LBHurtado\XRider\Contracts\RiderExperienceResolverContract;
use LBHurtado\XRider\Data\RiderExperienceData;
use LBHurtado\XRider\Data\RiderStageCollectionData;
use LBHurtado\XRider\Data\RiderSubjectData;
use LBHurtado\XRider\Enums\RiderOutcomeState;

beforeEach(function () {
    $viewsPath = __DIR__.'/../../Fixtures/views';

    if (! is_dir($viewsPath)) {
        mkdir($viewsPath, 0777, true);
    }

    file_put_contents($viewsPath.'/app.blade.php', <<<'BLADE'
<div id="app" data-page="{{ json_encode($page) }}"></div>
BLADE);

    app('view')->addLocation($viewsPath);

    config()->set('inertia.testing.ensure_pages_exist', false);

    app()->instance(
        RiderExperienceResolverContract::class,
        new class implements RiderExperienceResolverContract
        {
            public function resolve(RiderSubjectData $subject, array $context = []): RiderExperienceData
            {
                return new RiderExperienceData(
                    state: RiderOutcomeState::AcceptedSuccess,
                    subject: $subject,
                    stages: new RiderStageCollectionData(
                        stages: [],
                    ),
                );
            }
        }
    );

    Route::get('/x/claim/{code}/success', ClaimSuccessPageController::class)
        ->name('x-change.claim.success');
    Route::get('/x/cockpit', fn () => response('cockpit'))
        ->name('x-change.cockpit.entry');
    Route::get('/x/cockpit/overview', fn () => response('overview'))
        ->name('x-change.cockpit.dashboard');
    Route::get('/x/cockpit/quick-generate', fn () => response('quick-generate'))
        ->name('x-change.cockpit.quick-generate');
    Route::get('/x/pay/{code}', fn (string $code) => response('pay '.$code))
        ->name('x-change.pay.show');
});

it('returns a delayed treasury approval only to the claim session that initiated it', function (): void {
    config()->set('x-change.payout_locality.submission_guard_enabled', true);
    $voucher = issueVoucher();
    DB::table('x_change_treasury_payout_outbox')->insert([
        'voucher_id' => $voucher->id, 'status' => 'approval_required',
        'claim_key_ciphertext' => Crypt::encryptString('matching-claim'),
        'approval_ciphertext' => Crypt::encryptString(json_encode([
            'provider' => 'paynamics', 'reference_id' => 'challenge-ref',
            'metadata' => ['provider' => 'paynamics', 'reference_id' => 'challenge-ref', 'otp_required' => true],
        ], JSON_THROW_ON_ERROR)),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $sessionKey = 'claim_approval_resume_payload:'.$voucher->code;
    $this->get(route('x-change.claim.approval', ['code' => $voucher->code]))->assertForbidden();
    $this->post(route('x-change.claim.approval.otp', ['code' => $voucher->code]), ['otp' => '123456'])->assertForbidden();
    $this->withSession([$sessionKey => ['_meta' => ['idempotency_key' => 'another-claim']]])
        ->get(route('x-change.claim.success', ['code' => $voucher->code]))->assertOk();
    $this->withSession([$sessionKey => ['_meta' => ['idempotency_key' => 'matching-claim']]])
        ->get(route('x-change.claim.success', ['code' => $voucher->code]))
        ->assertRedirect(route('x-change.claim.approval', ['code' => $voucher->code]));
});

it('does not present an unfulfilled settlement as a successful disbursement', function (): void {
    $user = actingAsTestUser();
    $voucher = issueVoucher(validVoucherInstructions(overrides: [
        'voucher_type' => 'settlement',
        'target_amount' => 75,
        'metadata' => ['flow_type' => 'settlement', 'issuer_id' => (string) $user->id, 'collection_wallet_id' => $user->wallet->id],
    ]));

    $this->withoutMiddleware()->getJson(route('x-change.claim.success', ['code' => $voucher->code]))
        ->assertOk()
        ->assertJsonPath('claimOutcome', 'accepted_pending')
        ->assertJsonPath('success_presentation.title', 'Settlement not completed')
        ->assertJsonPath('success_action', null)
        ->assertJsonPath('rider', null);
});

it('shows a blocked settlement outcome only for the matching voucher session', function (): void {
    $user = actingAsTestUser();
    $voucher = issueVoucher(validVoucherInstructions(overrides: [
        'voucher_type' => 'settlement', 'target_amount' => 75,
        'metadata' => ['flow_type' => 'settlement', 'issuer_id' => (string) $user->id, 'collection_wallet_id' => $user->wallet->id],
    ]));

    $this->withoutMiddleware()->withSession(['compiled_claim_result' => [
        'voucher_code' => $voucher->code, 'status' => 'blocked', 'claim_type' => 'settlement',
    ]])->getJson(route('x-change.claim.success', ['code' => $voucher->code]))
        ->assertOk()->assertJsonPath('success_presentation.title', 'Settlement needs attention')
        ->assertJsonPath('success_action', null);

    $this->withSession(['compiled_claim_result' => [
        'voucher_code' => 'OTHER', 'status' => 'blocked', 'claim_type' => 'settlement',
    ]])->getJson(route('x-change.claim.success', ['code' => $voucher->code]))
        ->assertOk()->assertJsonPath('success_presentation.title', 'Settlement not completed');
});

it('reveals the submitted destination only in the matching unexpired claim session', function (): void {
    $voucher = issueVoucher(validVoucherInstructions(amount: 50));
    $claim = VoucherClaim::query()->create([
        'voucher_id' => $voucher->getKey(),
        'claim_number' => 1,
        'claim_type' => 'withdraw',
        'status' => 'pending_review',
        'requested_amount_minor' => 5_000,
        'currency' => 'PHP',
        'bank_code' => 'GXCHPHM2XXX',
        'account_number_masked' => '*******1987',
        'idempotency_key' => 'session-receipt-test',
        'completed_at' => now(),
        'meta' => ['destination' => ['bank_code' => 'GXCHPHM2XXX', 'bank_label' => 'GCash', 'account_number_masked' => '*******1987', 'settlement_rail' => 'INSTAPAY']],
    ]);
    $this->getJson(route('x-change.claim.success', ['code' => $voucher->code]))
        ->assertOk()->assertJsonMissingPath('destination.account_number_full')
        ->assertJsonMissingPath('destination.claim_amount_minor');
    $failed = new SubmitPayCodeClaimResultData(voucher_code: $voucher->code, claim_type: 'withdraw', claimed: false, status: 'failed');
    app(ClaimDestinationReceipt::class)->remember($voucher, $failed, ['bank_code' => 'GXCHPHM2XXX', 'account_number' => '09173011987'], 'session-receipt-test');
    expect(session()->get('x-change.claim-destination-receipt'))->toBeNull();
    $result = new SubmitPayCodeClaimResultData(voucher_code: $voucher->code, claim_type: 'withdraw', claimed: true, status: 'pending_review');
    app(ClaimDestinationReceipt::class)->remember($voucher, $result, ['bank_code' => 'OTHER', 'account_number' => '09173011987'], 'session-receipt-test');
    expect(session()->get('x-change.claim-destination-receipt'))->toBeNull();
    app(ClaimDestinationReceipt::class)->remember($voucher, $result, ['bank_code' => 'GXCHPHM2XXX', 'account_number' => '09173010000'], 'session-receipt-test');
    expect(session()->get('x-change.claim-destination-receipt'))->toBeNull();
    app(ClaimDestinationReceipt::class)->remember($voucher, $result, ['bank_code' => 'GXCHPHM2XXX', 'account_number' => '09173011987'], 'session-receipt-test');
    $stored = session()->all();

    expect(json_encode($stored))->not->toContain('09173011987');
    $otherClaim = new VoucherClaim;
    $otherClaim->id = (int) $claim->getKey() + 1;
    expect(app(ClaimDestinationReceipt::class)->forClaim($voucher, $otherClaim))->toBeNull();
    $this->withSession($stored)->getJson(route('x-change.claim.success', ['code' => $voucher->code]))
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('destination.account_number_full', '09173011987')
        ->assertJsonPath('destination.claim_amount_minor', 5_000);

    $otherSession = $stored;
    data_set($otherSession, 'x-change.claim-destination-receipt.session_id', 'different-session');
    $this->withSession($otherSession)->getJson(route('x-change.claim.success', ['code' => $voucher->code]))
        ->assertOk()->assertJsonMissingPath('destination.account_number_full');
    $this->withSession($stored);

    $this->travel(11)->minutes();
    $expired = $this->getJson(route('x-change.claim.success', ['code' => $voucher->code]))->assertOk();
    $expired->assertJsonPath('destination.account_number_masked', '*******1987')
        ->assertJsonMissingPath('destination.account_number_full');

    expect($claim->refresh()->account_number_masked)->toBe('*******1987');
});

it('shows success copy for the details collected by a campaign claim', function (bool $shirtClaim, string $title, string $body): void {
    $voucher = issueVoucher();
    $metadata = $voucher->metadata;
    data_set($metadata, 'instructions.execution.driver', CollectionPaymentCompletionExecutionDriver::Key);
    if ($shirtClaim) {
        data_set($metadata, 'instructions.metadata.custom.collection_payment.shirt_claim', [
            'colors' => ['Blue'],
            'sizes' => ['XL'],
        ]);
    }
    $voucher->forceFill(['metadata' => $metadata, 'redeemed_at' => now()])->save();

    $this->withoutMiddleware()->getJson(route('x-change.claim.success', ['code' => $voucher->code]))
        ->assertOk()
        ->assertJsonPath('success_presentation.state', 'claimed')
        ->assertJsonPath('success_presentation.title', $title)
        ->assertJsonPath('success_presentation.body', $body);
})->with([
    'shirt preferences' => [true, 'Details recorded', 'We saved the name and shirt preferences for this confirmed payment.'],
    'name only' => [false, 'Name recorded', 'We saved the name for this confirmed payment.'],
]);

it('suppresses legacy rider payment instructions for an unlinked completion claim without asserting payment', function (): void {
    $voucher = issueVoucher(validVoucherInstructions(overrides: [
        'rider' => ['message' => 'Continue to payment', 'url' => 'https://example.test/pay-again'],
    ]));
    $metadata = $voucher->metadata;
    data_set($metadata, 'instructions.execution.driver', CampaignCoverageCompletionExecutionDriver::Key);
    $voucher->forceFill(['metadata' => $metadata])->save();
    $this->withoutMiddleware()->getJson(route('x-change.claim.success', ['code' => $voucher->code]))
        ->assertOk()
        ->assertJsonPath('success_presentation.intent', 'campaign.coverage-completion.v1')
        ->assertJsonPath('success_presentation.state', 'payment_unverified')
        ->assertJsonPath('success_presentation.suppress_legacy_rider', true)
        ->assertJsonPath('success_presentation.title', 'Payment verification unavailable')
        ->assertJsonPath('rider', null)
        ->assertJsonPath('success_action', null)
        ->assertJsonPath('redirect.show_countdown', false)
        ->assertJsonPath('paired_payment', false);
});

it('renders unsupported historical claim instructions as read-only attention without actions or rider resolution', function (): void {
    $resolver = Mockery::mock(RiderExperienceResolverContract::class);
    $resolver->shouldNotReceive('resolve');
    $this->app->instance(RiderExperienceResolverContract::class, $resolver);

    $voucher = issueVoucher(validVoucherInstructions(overrides: [
        'rider' => [
            'message' => 'Continue to payment immediately.',
            'url' => 'https://example.test/unsafe-next-step',
        ],
    ]));
    $metadata = $voucher->getAttribute('metadata');
    data_set($metadata, 'instructions.execution.driver', 'unsupported_historical_driver');
    $voucher->forceFill(['metadata' => $metadata])->save();

    $response = $this->getJson(route('x-change.claim.success', [
        'code' => $voucher->code,
    ]))
        ->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertJsonPath('claimWorkflowKey', null)
        ->assertJsonPath('claim_workflow.state', 'needs_attention')
        ->assertJsonPath('claim_workflow.attention.key', 'unsupported_claim_journey')
        ->assertJsonPath('paired_payment', false)
        ->assertJsonPath('rider', null)
        ->assertJsonPath('redirectEndpoint', null)
        ->assertJsonPath('claim_experience', null)
        ->assertJsonPath('redirect.show_countdown', false)
        ->assertJsonPath('compiled_claim_result', null)
        ->assertJsonPath('success_action', null)
        ->assertJsonPath('success_presentation.state', 'needs_attention')
        ->assertJsonPath('success_presentation.suppress_legacy_rider', true)
        ->assertJsonPath('success_presentation.title', 'Claim journey needs attention');

    expect($response->headers->get('Cache-Control'))
        ->toContain('private')
        ->toContain('no-store')
        ->and($response->getContent())
        ->not->toContain('unsupported_historical_driver')
        ->not->toContain('Continue to payment immediately')
        ->not->toContain('unsafe-next-step');
});

it('exposes claim experience redirect countdown metadata to the success page', function () {
    $this->withoutMiddleware();

    $voucher = issueVoucher(validVoucherInstructions(
        overrides: [
            'rider' => [
                'message' => 'SUCCESS DEMO: Thank you for claiming.',
                'url' => 'https://example.com/after-claim',
            ],
        ],
    ));

    $response = $this->getJson(route('x-change.claim.success', [
        'code' => $voucher->code,
    ], false).'?'.http_build_query([
        'state' => [
            'status' => 'completed',
        ],
        'subject' => [
            'type' => 'voucher',
            'id' => $voucher->getKey(),
            'code' => $voucher->code,
        ],
    ]))
        ->assertOk()
        ->assertJsonPath('sender_content_source', 'message')
        ->assertJsonPath('claim_experience.options.show_redirect_countdown', false)
        ->assertJsonPath('claim_experience.diagnostics.redirect_owner', 'claim-widget')
        ->assertJsonPath('redirect.show_countdown', false)
        ->assertJsonPath('redirect.owner', 'claim-widget')
        ->assertJsonPath('redirect.delay_seconds', 0);

    $claimExperience = $response->json('claim_experience');

    expect(ClaimExperiencePayload::isClaimWidgetRedirect($claimExperience))->toBeTrue();
});

it('identifies the absence of an issuer rider message for the success page', function (): void {
    $voucher = issueVoucher(validVoucherInstructions(overrides: ['rider' => ['message' => null]]));

    $this->getJson(route('x-change.claim.success', ['code' => $voucher->code]))
        ->assertOk()
        ->assertJsonPath('sender_content_source', 'none');
});

it('passes claim widget redirect ownership metadata to success page', function () {
    $voucher = issueVoucher(validVoucherInstructions(
        overrides: [
            'rider' => [
                'message' => 'Thank you for claiming.',
                'url' => 'https://example.com/success',
            ],
        ],
    ));

    $this
        ->getJson(route('x-change.claim.success', [
            'code' => $voucher->code,
        ]))
        ->assertOk()
        ->assertJsonPath('redirect.owner', 'claim-widget')
        ->assertJsonPath('redirect.show_countdown', false)
        ->assertJsonPath('redirect.delay_seconds', 0)
        ->assertJsonPath('redirectEndpoint', null);
});

it('does not enable success countdown when redirect owner is not claim widget', function () {
    $voucher = issueVoucher(validVoucherInstructions(
        overrides: [
            'rider' => [
                'message' => 'Thank you for claiming.',
            ],
        ],
    ));

    $this
        ->getJson(route('x-change.claim.success', [
            'code' => $voucher->code,
        ]))
        ->assertOk()
        ->assertJsonPath('redirect.owner', null)
        ->assertJsonPath('redirect.show_countdown', false)
        ->assertJsonPath('redirect.delay_seconds', null);
});

it('passes claim experience to success page payload', function () {
    $this->withoutMiddleware();

    $voucher = issueVoucher();

    $this->getJson(route('x-change.claim.success', [
        'code' => $voucher->code,
    ]))->assertOk()
        ->assertJsonStructure([
            'voucher' => [
                'code',
                'amount',
                'currency',
            ],
            'claimOutcome',
            'rider',
            'redirectEndpoint',
            'claim_experience',
            'redirect',
        ]);
});

it('exposes lead intake workflow to the success page payload', function (): void {
    $voucher = issueVoucher(validVoucherInstructions(
        overrides: [
            'cash' => [
                'amount' => 0,
                'currency' => 'PHP',
            ],
            'claim' => [
                'outcomes' => [
                    ['key' => 'lead_intake'],
                ],
                'default_outcome' => 'lead_intake',
            ],
            'inputs' => [
                'fields' => [
                    'name',
                    'mobile',
                    'email',
                ],
            ],
        ],
    ));

    $this->getJson(route('x-change.claim.success', [
        'code' => $voucher->code,
    ]))->assertOk()
        ->assertJsonPath('claimWorkflowKey', 'lead-intake.v1');
});

it('offers payment as the next action after a settlement claim with an unpaid collection target', function (): void {
    $user = actingAsTestUser();
    $voucher = issueVoucher(validVoucherInstructions(
        amount: 0.00,
        settlementRail: 'INSTAPAY',
        overrides: [
            'target_amount' => 105.13,
            'claim' => [
                'outcomes' => [
                    ['key' => 'lead_intake'],
                ],
                'default_outcome' => 'lead_intake',
            ],
            'metadata' => [
                'flow_type' => 'settlement',
                'issuer_id' => (string) $user->id,
                'collection_wallet_id' => $user->wallet->id,
            ],
        ],
    ));

    $this->getJson(route('x-change.claim.success', [
        'code' => $voucher->code,
    ]))->assertOk()
        ->assertJsonPath('success_action.key', 'x-change.claim-success.continue-to-payment')
        ->assertJsonPath('success_action.label', 'Continue to payment')
        ->assertJsonPath('success_action.intent', 'pay_code_payment')
        ->assertJsonPath('success_action.target.url', route('x-change.pay.show', ['code' => $voucher->code]));
});

it('does not offer payment after a fully paid settlement claim success', function (): void {
    $user = actingAsTestUser();
    $voucher = issueVoucher(validVoucherInstructions(
        amount: 0.00,
        settlementRail: 'INSTAPAY',
        overrides: [
            'target_amount' => 105.13,
            'metadata' => [
                'flow_type' => 'settlement',
                'issuer_id' => (string) $user->id,
                'collection_wallet_id' => $user->wallet->id,
            ],
        ],
    ));

    claimSuccessPageCollection($voucher, 105.13);

    $this->getJson(route('x-change.claim.success', [
        'code' => $voucher->code,
    ]))->assertOk()
        ->assertJsonPath('success_action', null);
});

function claimSuccessPageCollection(Voucher $voucher, float $amount): VoucherCollection
{
    return VoucherCollection::query()->create([
        'voucher_id' => $voucher->getKey(),
        'collection_number' => VoucherCollection::query()
            ->where('voucher_id', $voucher->getKey())
            ->count() + 1,
        'status' => 'collected',
        'requested_amount_minor' => (int) round($amount * 100),
        'collected_amount_minor' => (int) round($amount * 100),
        'currency' => 'PHP',
        'provider' => 'test',
        'provider_reference' => 'claim-success-payment-handoff',
        'provider_transaction_id' => 'claim-success-payment-handoff-'.str()->uuid(),
        'idempotency_key' => 'claim-success-payment-handoff:'.str()->uuid(),
        'completed_at' => now(),
    ]);
}

it('does not apply a default Rider after an onboarding claim without authored Rider content', function (): void {
    $resolver = Mockery::mock(RiderExperienceResolverContract::class);
    $resolver->shouldNotReceive('resolve');
    $this->app->instance(RiderExperienceResolverContract::class, $resolver);

    $voucher = issueVoucher(validVoucherInstructions(
        overrides: [
            'onboarding' => true,
            'execution' => [
                'driver' => 'onboarding_account_provisioning',
            ],
            'rider' => [
                'message' => null,
                'url' => null,
                'splash' => null,
            ],
        ],
    ));

    $this->getJson(route('x-change.claim.success', [
        'code' => $voucher->code,
    ]))
        ->assertOk()
        ->assertJsonPath('rider', null)
        ->assertJsonPath('success_presentation.intent', 'commissioning_invitation')
        ->assertJsonPath('success_presentation.source', 'x-ray')
        ->assertJsonPath('success_presentation.eyebrow', 'Welcome')
        ->assertJsonPath('success_presentation.title', 'Welcome to Laravel')
        ->assertJsonPath('success_presentation.account_message', 'Your account is ready.')
        ->assertJsonPath('success_presentation.receipt_label', 'Invitation accepted')
        ->assertJsonPath('success_action.key', 'x-change.onboarding-success.enter-workspace')
        ->assertJsonPath('success_action.label', 'Continue')
        ->assertJsonPath('success_action.intent', 'enter_workspace')
        ->assertJsonPath('success_action.target.url', route('x-change.cockpit.entry'));
});

it('uses the commissioning role in onboarding success presentation and action routing', function (): void {
    config()->set('app.name', 'x-PayOut');

    $voucher = issueVoucher(validVoucherInstructions(
        overrides: [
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
            'rider' => [
                'message' => 'x-PayOut Maker onboarding invitation',
                'url' => null,
                'splash' => null,
            ],
        ],
    ));

    $this->getJson(route('x-change.claim.success', [
        'code' => $voucher->code,
    ]))
        ->assertOk()
        ->assertJsonPath('success_presentation.title', 'Welcome to x-PayOut')
        ->assertJsonPath('success_presentation.account_message', 'Your Maker account is ready.')
        ->assertJsonPath('success_presentation.funds.label', 'Client Funds')
        ->assertJsonPath('success_presentation.funds.text', '₱1,000.00 available for instructions')
        ->assertJsonPath('success_action.label', 'Go to my workspace')
        ->assertJsonPath('success_action.target.url', route('x-change.cockpit.quick-generate'));
});

it('passes compiled claim result to success page payload when present in session', function () {
    $voucher = issueVoucher();

    session()->put(CompiledClaimResultSession::KEY, [
        'status' => 'success',
        'claim_type' => 'withdraw',
        'voucher_code' => $voucher->code,
        'claimed' => true,
        'requested_amount' => null,
        'disbursed_amount' => null,
        'currency' => null,
        'remaining_balance' => null,
        'fully_claimed' => true,
        'messages' => ['Claim successful.'],
    ]);

    $this
        ->getJson(route('x-change.claim.success', [
            'code' => $voucher->code,
        ]))
        ->assertOk()
        ->assertJsonPath('compiled_claim_result.status', 'success')
        ->assertJsonPath('compiled_claim_result.claim_type', 'withdraw')
        ->assertJsonPath('compiled_claim_result.voucher_code', $voucher->code)
        ->assertJsonPath('compiled_claim_result.claimed', true)
        ->assertJsonPath('compiled_claim_result.fully_claimed', true)
        ->assertJsonPath('compiled_claim_result.messages.0', 'Claim successful.');
});

it('pulls compiled claim result after success page payload is rendered', function () {
    $voucher = issueVoucher();

    session()->put(CompiledClaimResultSession::KEY, [
        'status' => 'success',
        'voucher_code' => $voucher->code,
        'messages' => [],
    ]);

    $this
        ->getJson(route('x-change.claim.success', [
            'code' => $voucher->code,
        ]))
        ->assertOk()
        ->assertJsonPath('compiled_claim_result.status', 'success');

    expect(session()->has(CompiledClaimResultSession::KEY))->toBeFalse();

    $this
        ->getJson(route('x-change.claim.success', [
            'code' => $voucher->code,
        ]))
        ->assertOk()
        ->assertJsonPath('compiled_claim_result', null);
});
