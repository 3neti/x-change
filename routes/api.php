<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LBHurtado\XChange\Http\Controllers\Onboarding\OnboardIssuerController;
use LBHurtado\XChange\Http\Controllers\Onboarding\OpenIssuerWalletController;
use LBHurtado\XChange\Http\Controllers\PayCode\EstimatePayCodeController;
use LBHurtado\XChange\Http\Controllers\PayCode\GeneratePayCodeController;
use LBHurtado\XChange\Http\Controllers\PayCode\InspectPayCodeXRayController;
use LBHurtado\XChange\Http\Controllers\PublicIssuance\PublicIssuanceDiscoveryController;
use LBHurtado\XChange\Http\Controllers\PublicIssuance\PublicIssuanceEstimateController;
use LBHurtado\XChange\Http\Controllers\PublicIssuance\PublicIssuanceHandoffController;
use LBHurtado\XChange\Http\Controllers\Redemption\LoadPayCodeRedemptionCompletionContextController;
use LBHurtado\XChange\Http\Controllers\Redemption\PreparePayCodeRedemptionFlowController;
use LBHurtado\XChange\Http\Controllers\Redemption\RedeemPayCodeController;
use LBHurtado\XChange\Http\Controllers\Redemption\SubmitPayCodeClaimController;
use LBHurtado\XChange\Http\Controllers\SandboxEscrowController;
use LBHurtado\XChange\Http\Controllers\SandboxEscrowIssueController;

$prefix = trim((string) config('x-change.routes.api_prefix', 'api/x'), '/');
$version = trim((string) config('x-change.routes.api_version', 'v1'), '/');

Route::prefix($prefix.'/'.$version)->group(function (): void {
    Route::post('sandbox-escrow/automatic/{operation}', SandboxEscrowIssueController::class)
        ->whereIn('operation', ['quote', 'issue'])->middleware('throttle:30,1,sandbox-escrow:')
        ->name('x-change.api.sandbox-escrow.automatic');
    Route::post('sandbox-escrow/{reference}/{operation}', SandboxEscrowController::class)
        ->where('reference', 'rsv-[a-f0-9]{32}')->whereIn('operation', ['claim', 'submit', 'status', 'check-escrow'])
        ->middleware('throttle:30,1,sandbox-escrow:')
        ->name('x-change.api.sandbox-escrow');

    Route::prefix('public-issuance')->middleware('throttle:30,1,public-issuance-api:')->group(function (): void {
        Route::get('/', PublicIssuanceDiscoveryController::class)
            ->name('x-change.api.public-issuance.discovery');
        Route::post('estimate', PublicIssuanceEstimateController::class)
            ->name('x-change.api.public-issuance.estimate');
        Route::post('handoff', PublicIssuanceHandoffController::class)
            ->name('x-change.api.public-issuance.handoff');
    });

    Route::post('/pay-codes/x-ray', InspectPayCodeXRayController::class)
        ->middleware('throttle:60,1,pay-code-x-ray:')
        ->name('x-change.api.pay-codes.x-ray');

    Route::post('/pay-codes/estimate', EstimatePayCodeController::class)
        ->name('x-change.api.pay-codes.estimate');

    Route::middleware(['web', 'auth'])->group(function () {
        Route::post('/pay-codes', GeneratePayCodeController::class)
            ->name('x-change.api.pay-codes.generate');
    });

    Route::post('/onboarding/issuers', OnboardIssuerController::class)
        ->name('x-change.api.onboarding.issuers');

    Route::post('/onboarding/wallets', OpenIssuerWalletController::class)
        ->name('x-change.api.onboarding.wallets');

    Route::post('/pay-codes/{code}/claim/start', PreparePayCodeRedemptionFlowController::class)
        ->name('xchange.api.pay-codes.claim.start');

    Route::post('/pay-codes/{code}/claim/complete', LoadPayCodeRedemptionCompletionContextController::class)
        ->name('xchange.api.pay-codes.claim.complete');

    Route::post('/pay-codes/{code}/claim/submit', SubmitPayCodeClaimController::class)
        ->name('xchange.api.pay-codes.claim.submit');

    Route::post('/pay-codes/{code}/redeem', RedeemPayCodeController::class)
        ->name('xchange.api.pay-codes.redeem');
});
