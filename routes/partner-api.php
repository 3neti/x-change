<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LBHurtado\XChange\Http\Controllers\PartnerApi\CancelPartnerPayCodeController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\CheckPartnerMachineSalePaymentController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\CreatePartnerAccountFundedOrderController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\CreatePartnerFundedOrderController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\CreatePartnerPayCodePaymentAttemptController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\CreateStoredValueSpendChallengeController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\EstimatePartnerPayCodeController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\IssuePartnerPayCodeController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\ListStoredValueInstrumentTransactionsController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\ShowPartnerCapabilitiesController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\ShowPartnerFundedOrderController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\ShowPartnerPayCodeByReferenceController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\ShowPartnerPayCodeController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\ShowPartnerPaymentAttemptController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\SpendStoredValueInstrumentController;
use LBHurtado\XChange\Http\Controllers\PartnerApi\VerifyStoredValueSpendChallengeController;
use LBHurtado\XChange\Http\Controllers\Web\StoredValueCollectionController;
use LBHurtado\XChange\Http\Middleware\EnsurePartnerApiClient;
use LBHurtado\XChange\Http\Middleware\EnsurePartnerFundedOrderCreationEnabled;

$prefix = trim((string) config('x-change.partner_api.prefix', 'api/partner/v1'), '/');

Route::prefix($prefix)
    ->as('x-change.partner-api.')
    ->middleware('throttle:x-change-partner-api')
    ->group(function (): void {
        Route::prefix('stored-value-collections')
            ->middleware(EnsurePartnerApiClient::using('stored-value:spend'))
            ->group(function (): void {
                Route::post('/', [StoredValueCollectionController::class, 'start'])->defaults('collection_channel', 'partner')->name('stored-value-collections.store');
                Route::get('{reference}', [StoredValueCollectionController::class, 'status'])->defaults('collection_channel', 'partner')->whereUlid('reference')->name('stored-value-collections.show');
                Route::post('{reference}/verification', [StoredValueCollectionController::class, 'verify'])->defaults('collection_channel', 'partner')->whereUlid('reference')->name('stored-value-collections.verify');
                Route::post('{reference}/commit', [StoredValueCollectionController::class, 'commit'])->defaults('collection_channel', 'partner')->whereUlid('reference')->name('stored-value-collections.commit');
            });
        Route::middleware(EnsurePartnerApiClient::using('funded-orders:create'))
            ->post('/funded-orders', CreatePartnerFundedOrderController::class)
            ->middleware(EnsurePartnerFundedOrderCreationEnabled::class)
            ->name('funded-orders.store');

        Route::middleware(EnsurePartnerApiClient::using('funded-orders:create', 'pay-codes:issue'))
            ->post('/account-funded-orders', CreatePartnerAccountFundedOrderController::class)
            ->name('account-funded-orders.store');

        Route::middleware(EnsurePartnerApiClient::using('funded-orders:read'))
            ->get('/funded-orders/{reference}', ShowPartnerFundedOrderController::class)
            ->whereUlid('reference')
            ->name('funded-orders.show');

        Route::middleware(EnsurePartnerApiClient::using('capabilities:read'))
            ->get('/capabilities', ShowPartnerCapabilitiesController::class)
            ->name('capabilities.show');

        Route::middleware(EnsurePartnerApiClient::using('pay-codes:estimate'))
            ->post('/pay-code-estimates', EstimatePartnerPayCodeController::class)
            ->name('pay-code-estimates.store');

        Route::middleware(EnsurePartnerApiClient::using('pay-codes:issue'))
            ->post('/pay-codes', IssuePartnerPayCodeController::class)
            ->name('pay-codes.store');

        Route::middleware(EnsurePartnerApiClient::using('pay-codes:read'))
            ->get('/pay-codes/by-reference/{externalReference}', ShowPartnerPayCodeByReferenceController::class)
            ->where('externalReference', '[A-Za-z0-9_.:-]{1,190}')
            ->name('pay-codes.by-reference.show');

        Route::middleware(EnsurePartnerApiClient::using('pay-codes:read'))
            ->get('/pay-codes/{code}', ShowPartnerPayCodeController::class)
            ->name('pay-codes.show');

        Route::middleware(EnsurePartnerApiClient::using('pay-codes:pay'))
            ->post('/pay-codes/{code}/payment-attempts', CreatePartnerPayCodePaymentAttemptController::class)
            ->name('pay-codes.payment-attempts.store');

        Route::middleware([EnsurePartnerApiClient::using('pay-codes:pay'), 'throttle:x-change-payment-check'])
            ->post('/machine-sales/{device}/{order}/payment-check', CheckPartnerMachineSalePaymentController::class)
            ->name('machine-sales.payment-check');

        Route::middleware(EnsurePartnerApiClient::using('pay-codes:read'))
            ->get('/pay-codes/{code}/payment-attempts/{reference}', ShowPartnerPaymentAttemptController::class)
            ->name('pay-codes.payment-attempts.show');

        Route::middleware(EnsurePartnerApiClient::using('pay-codes:cancel'))
            ->post('/pay-codes/{code}/cancellation', CancelPartnerPayCodeController::class)
            ->name('pay-codes.cancellation.store');

        Route::middleware(EnsurePartnerApiClient::using('stored-value:spend'))
            ->post(
                '/stored-value-instruments/{instrument}/spend-challenges',
                CreateStoredValueSpendChallengeController::class,
            )
            ->middleware('throttle:x-change-partner-stored-value-challenge')
            ->whereUlid('instrument')
            ->name('stored-value-instruments.spend-challenges.store');

        Route::middleware(EnsurePartnerApiClient::using('stored-value:spend'))
            ->post(
                '/stored-value-instruments/{instrument}/spend-challenges/{challenge}/verification',
                VerifyStoredValueSpendChallengeController::class,
            )
            ->middleware('throttle:x-change-partner-stored-value-verification')
            ->whereUlid('instrument')
            ->whereUlid('challenge')
            ->name('stored-value-instruments.spend-challenges.verification.store');

        Route::middleware(EnsurePartnerApiClient::using('stored-value:spend'))
            ->post('/stored-value-instruments/{instrument}/spends', SpendStoredValueInstrumentController::class)
            ->whereUlid('instrument')
            ->name('stored-value-instruments.spends.store');

        Route::middleware(EnsurePartnerApiClient::using('stored-value:read'))
            ->get('/stored-value-instruments/{instrument}/transactions', ListStoredValueInstrumentTransactionsController::class)
            ->whereUlid('instrument')
            ->name('stored-value-instruments.transactions.index');
    });
