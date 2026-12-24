<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use LBHurtado\XChange\Http\Controllers\PublicIssuance\PublicIssuanceDiscoveryController;
use LBHurtado\XChange\Http\Controllers\Web\BalancePageController;
use LBHurtado\XChange\Http\Controllers\Web\Checkout\CheckoutConsoleController;
use LBHurtado\XChange\Http\Controllers\Web\Checkout\OperationsEconomicsController;
use LBHurtado\XChange\Http\Controllers\Web\Checkout\OperationsPricingController;
use LBHurtado\XChange\Http\Controllers\Web\Claim\ClaimApprovalOtpController;
use LBHurtado\XChange\Http\Controllers\Web\Claim\ClaimApprovalPageController;
use LBHurtado\XChange\Http\Controllers\Web\Claim\ClaimAuthorizationRequiredController;
use LBHurtado\XChange\Http\Controllers\Web\Claim\ClaimCompleteController;
use LBHurtado\XChange\Http\Controllers\Web\Claim\ClaimExperienceController;
use LBHurtado\XChange\Http\Controllers\Web\Claim\ClaimPageController;
use LBHurtado\XChange\Http\Controllers\Web\Claim\ClaimRedirectController;
use LBHurtado\XChange\Http\Controllers\Web\Claim\ClaimSettlementReviewController;
use LBHurtado\XChange\Http\Controllers\Web\Claim\ClaimShareCardController;
use LBHurtado\XChange\Http\Controllers\Web\Claim\ClaimStampArtworkController;
use LBHurtado\XChange\Http\Controllers\Web\Claim\ClaimStartController;
use LBHurtado\XChange\Http\Controllers\Web\Claim\ClaimSubmitController;
use LBHurtado\XChange\Http\Controllers\Web\Claim\ClaimSuccessPageController;
use LBHurtado\XChange\Http\Controllers\Web\Claim\DemonstrationPolicySummaryController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitAccountLifecycleController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitAccountPageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitAccountScenarioController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitAuiDemonstrationPolicyOutcomeController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitAutomaticEscrowController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitBankAccountController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignApprovalDeliveryController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignDisplaySessionController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignEndpointController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignPolicyLifecyclePageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignVoucherBlueprintController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignWorkflowDraftController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignWorksheetAuthorizationController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignWorksheetBankTransferDispatchController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignWorksheetBankTransferReconciliationController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignWorksheetController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignWorksheetDeliveryController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignWorksheetDeliveryResendController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignWorksheetDeliveryRetryController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignWorksheetExportController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignWorksheetFallbackController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignWorksheetFulfillmentController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignWorksheetImportController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignWorksheetIntakeController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCampaignWorksheetResultsExportController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCommercialOfferingActivationController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCommercialOfferingApprovalController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCommercialOfferingController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCommercialOfferingPageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCommercialPartnerApprovalController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCommercialPartnerController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCommercialPartnerDestinationApprovalController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCommercialPartnerDestinationController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCommercialPayCodeScenarioRunnerController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitCommercialProviderCostBatchController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitContributionInvitationController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitDashboardPageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitDistributionWorkspacePageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitDocumentationPageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitEnrollmentOfferController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitEntryPageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitEnvelopeDocumentReviewController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitFundingDestinationController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitFundingInstructionController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitFundingIntentController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitFundingLiquidityRefreshController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitFundingPageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitFundingQrMerchantProfileController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitFundingReconciliationApprovalController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitFundingReconciliationRequestController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitFundingRequestApprovalController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitFundingRequestController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitFundingRequestEvidenceController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitFundingRequestReviewController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitFundingRequestTransferCheckController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitFundingVerificationCheckController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitInstanceKeepsakeDownloadController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitInstanceKeepsakeDownloadShowController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitIssuanceDiagnosticController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitIssuerInvoiceDraftController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitJetinnoKitDownloadController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitLeadCampaignScenarioRunnerController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitMachinesController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitNetbankStandingFundingAddressController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitOnDemandIssuanceFundingOrderController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPartnerApiClientConnectionController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPartnerApiClientController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPartnerApiClientStatusController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPartnerApiPageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPartnerApiProductionMandateController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPartnerCommissionPayoutApprovalController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPartnerCommissionPayoutBatchController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPartnerCommissionPayoutReconciliationController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPartnerCommissionPayoutRetryController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPartnerCommissionPayoutSubmissionController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPayCodeCollectionAttemptController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPayCodeEngineeringPreviewController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPayCodeEvidenceController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPayCodeExplorerPageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPayCodeFundingClaimController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPayCodeFundingInspectionController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPayCodePaymentAttemptCheckController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPayCodePaymentTransactionsController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPayCodePayoutCorrectionController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPayCodeStampController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPayCodeTemplateStoreController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPayCodeTemplateUpdateController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPayCodeTerminalStateController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPaymentRecoveryReportsController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitProvisioningActivationController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitProvisioningApprovalController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitProvisioningOfferController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitProvisioningOfferDeliveryController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitProvisioningPageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitProvisioningRejectionController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitProvisioningRequestController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitProvisioningRevocationController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitProvisioningSupersessionController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitProvisioningWithdrawalController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitPublicAutoGenerateScenarioRunnerController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitQrPhFundingSimulationController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitQuickGenerateClaimPreviewController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitQuickGenerateClaimPreviewExportController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitQuickGenerateClaimPreviewFrameController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitQuickGenerateClaimPreviewShowController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitQuickGenerateClaimPreviewStepController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitQuickGenerateFundingPreflightController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitQuickGenerateInterpretController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitQuickGenerateMutationRouteShellController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitQuickGeneratePageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitReserveEscrowCheckController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitReserveIssuanceIndexController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitReserveIssuanceRecoveryController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitReserveIssuanceStatusController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitReviewedFundingPayCodeClaimController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitRiderArtworkPreviewController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitRiderLibraryForgetController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitRiderLibraryPinController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitRiderLibraryStoreController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitRuntimeProfilePageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitSandboxEscrowController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitStandingFundingReceiptApprovalController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitTreasuryAccountGrantApprovalController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitTreasuryAccountGrantController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitTreasuryAccountGrantExecutionController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitTreasuryAccountGrantPageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitTreasuryEscrowConfirmationController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitTreasuryInstitutionFundClassificationApprovalController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitTreasuryInstitutionFundClassificationController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitTreasuryInstitutionFundClassificationExecutionController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitTreasuryPricingSubsidyCorrectionController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitTreasuryReconciliationRunApprovalController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitTreasuryReconciliationRunController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitTreasuryReconciliationRunExecutionController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitValueFlowPayoutRecoveryController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitVoucherDetailPageController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\CockpitWebhookConnectionController;
use LBHurtado\XChange\Http\Controllers\Web\Cockpit\OwnerPartnerApiClientController;
use LBHurtado\XChange\Http\Controllers\Web\CollectionPaymentClaimController;
use LBHurtado\XChange\Http\Controllers\Web\Contribution\ContributionContextController;
use LBHurtado\XChange\Http\Controllers\Web\Contribution\ContributionPageController;
use LBHurtado\XChange\Http\Controllers\Web\Contribution\UploadInvitedDocumentController;
use LBHurtado\XChange\Http\Controllers\Web\Contribution\UploadParticipantDocumentController;
use LBHurtado\XChange\Http\Controllers\Web\Contribution\VerifyContributionPasswordController;
use LBHurtado\XChange\Http\Controllers\Web\Contribution\ViewContributionDocumentController;
use LBHurtado\XChange\Http\Controllers\Web\DashboardPageController;
use LBHurtado\XChange\Http\Controllers\Web\DeveloperAccessPageController;
use LBHurtado\XChange\Http\Controllers\Web\EnrollmentController;
use LBHurtado\XChange\Http\Controllers\Web\Leads\LeadCampaignEndpointController;
use LBHurtado\XChange\Http\Controllers\Web\Legal\AcceptAgreementController;
use LBHurtado\XChange\Http\Controllers\Web\Legal\AgreementPageController;
use LBHurtado\XChange\Http\Controllers\Web\Legal\DeclineAgreementController;
use LBHurtado\XChange\Http\Controllers\Web\LinkPaynamicsWalletController;
use LBHurtado\XChange\Http\Controllers\Web\Onboarding\InitialPinSetupController;
use LBHurtado\XChange\Http\Controllers\Web\Onboarding\MobileVerificationChallengeController;
use LBHurtado\XChange\Http\Controllers\Web\Onboarding\MobileVerificationPageController;
use LBHurtado\XChange\Http\Controllers\Web\Onboarding\MobileVerificationSubmissionController;
use LBHurtado\XChange\Http\Controllers\Web\Operations\PaymentRecoveryController;
use LBHurtado\XChange\Http\Controllers\Web\PayCodeCreatePageController;
use LBHurtado\XChange\Http\Controllers\Web\PayCodeIndexPageController;
use LBHurtado\XChange\Http\Controllers\Web\PayCodeShowPageController;
use LBHurtado\XChange\Http\Controllers\Web\Payment\PaymentAttemptController;
use LBHurtado\XChange\Http\Controllers\Web\Payment\PaymentPageController;
use LBHurtado\XChange\Http\Controllers\Web\Payment\PaymentQrCodeDownloadController;
use LBHurtado\XChange\Http\Controllers\Web\Payment\PaymentRecoveryReportController;
use LBHurtado\XChange\Http\Controllers\Web\Payment\PaymentVerificationCheckController;
use LBHurtado\XChange\Http\Controllers\Web\Payment\SharedInvoiceController;
use LBHurtado\XChange\Http\Controllers\Web\Provisioning\ProvisioningInvitationAcceptanceController;
use LBHurtado\XChange\Http\Controllers\Web\Provisioning\ProvisioningInvitationPageController;
use LBHurtado\XChange\Http\Controllers\Web\PublicAnalyticsPageController;
use LBHurtado\XChange\Http\Controllers\Web\PublicAutoGeneratePageController;
use LBHurtado\XChange\Http\Controllers\Web\PublicIssuance\PublicCheckoutDraftController;
use LBHurtado\XChange\Http\Controllers\Web\PublicIssuance\PublicCheckoutFundingMethodController;
use LBHurtado\XChange\Http\Controllers\Web\PublicIssuance\PublicIssuanceBatchController;
use LBHurtado\XChange\Http\Controllers\Web\PublicIssuance\PublicIssuanceBatchPayCodeDetailController;
use LBHurtado\XChange\Http\Controllers\Web\PublicIssuance\PublicIssuanceBatchPayCodesPageController;
use LBHurtado\XChange\Http\Controllers\Web\PublicIssuance\PublicIssuanceBatchRecoveryController;
use LBHurtado\XChange\Http\Controllers\Web\PublicIssuance\PublicIssuanceBatchRecoveryDiscoveryController;
use LBHurtado\XChange\Http\Controllers\Web\PublicIssuance\PublicIssuanceVoucherActionController;
use LBHurtado\XChange\Http\Controllers\Web\PublicIssuanceReceiptController;
use LBHurtado\XChange\Http\Controllers\Web\PublicIssuanceRecoveryController;
use LBHurtado\XChange\Http\Controllers\Web\PublicOnboarding\AutoRegisterMutationController;
use LBHurtado\XChange\Http\Controllers\Web\PublicOnboarding\AutoRegisterPageController;
use LBHurtado\XChange\Http\Controllers\Web\PublicPricingPageController;
use LBHurtado\XChange\Http\Controllers\Web\StampPreviewController;
use LBHurtado\XChange\Http\Controllers\Web\StampRenderingComparisonController;
use LBHurtado\XChange\Http\Controllers\Web\StoredValueCollectionController;
use LBHurtado\XChange\Http\Controllers\Web\StoredValueInstrumentPageController;
use LBHurtado\XChange\Http\Middleware\AuthorizePublicIssuanceOrderAccess;
use LBHurtado\XChange\Http\Middleware\GuardPairedCampaignClaim;
use LBHurtado\XChange\Http\Middleware\JournalIssuanceAttempt;
use LBHurtado\XChange\Http\Middleware\RequireCurrentAgreementAcceptance;
use LBHurtado\XChange\Http\Middleware\RequireVerifiedMobile;
use LBHurtado\XChange\Http\Middleware\ShareCockpitHeaderReadModel;
use LBHurtado\XChange\Http\Middleware\ShareXChangeBranding;
use LBHurtado\XChange\Http\Middleware\UseCommercialPrincipalForPublicIssuance;

$middleware = config('x-change.routes.web_middleware', ['web', 'auth']);

Route::get('.well-known/x-change-service', PublicIssuanceDiscoveryController::class)
    ->middleware('throttle:30,1,public-issuance-discovery:')
    ->name('x-change.public-issuance.discovery');

Route::get(
    'x/claim/{code}/share-card/{sha256}.png',
    ClaimShareCardController::class,
)->where('sha256', '[a-f0-9]{64}')
    ->middleware((array) config(
        'x-change.claim.share.public_image_middleware',
        ['throttle:60,1'],
    ))
    ->name('x-change.claim.share-card.artifact');

Route::get('x/claim/{code}/share-card.png', ClaimShareCardController::class)
    ->middleware((array) config(
        'x-change.claim.share.public_image_middleware',
        ['throttle:60,1'],
    ))
    ->name('x-change.claim.share-card');

Route::get('x/claim/{code}/stamp-artwork/{sha256}.png', ClaimStampArtworkController::class)
    ->where('sha256', '[a-f0-9]{64}')
    ->middleware((array) config(
        'x-change.claim.share.public_image_middleware',
        ['throttle:60,1'],
    ))
    ->name('x-change.claim.artwork.show');

Route::middleware(['web', ShareXChangeBranding::class])->group(function (): void {
    Route::get('docs/api', [DeveloperAccessPageController::class, 'legacy'])
        ->name('x-change.developer-access.legacy');
    Route::get('x/developers', DeveloperAccessPageController::class)
        ->middleware('throttle:60,1,developer-access:')
        ->name('x-change.developer-access.show');
    Route::get('x/pricing', PublicPricingPageController::class)
        ->middleware('throttle:60,1,public-pricing-page:')
        ->name('x-change.pricing.show');

    Route::get('x/analytics', PublicAnalyticsPageController::class)
        ->middleware('throttle:60,1,public-analytics-page:')
        ->name('x-change.analytics.show');

    Route::get('x/provisioning/{token}', ProvisioningInvitationPageController::class)
        ->middleware('throttle:30,1')
        ->where('token', '[A-Za-z0-9]{64}')
        ->name('x-change.provisioning.claim.show');
    Route::post('x/provisioning/{token}', ProvisioningInvitationAcceptanceController::class)
        ->middleware(['auth', 'throttle:6,1'])
        ->where('token', '[A-Za-z0-9]{64}')
        ->name('x-change.provisioning.claim.accept');
});

Route::prefix('x/operations')->middleware(['web', ShareXChangeBranding::class])->group(function (): void {
    Route::middleware(['auth', 'can:x-change.recovery.manage'])->group(function (): void {
        Route::get('recovery', [PaymentRecoveryController::class, 'index'])->name('x-change.operations.recovery.index');
        Route::get('recovery/partner-reservations', [PaymentRecoveryController::class, 'partnerReservations'])
            ->middleware('throttle:30,1')->name('x-change.operations.recovery.partner-reservation.index');
        Route::post('recovery/partner-reservations/{reservation}/release', [PaymentRecoveryController::class, 'releasePartnerReservation'])
            ->middleware('throttle:5,1')->name('x-change.operations.recovery.partner-reservation.release');
        Route::post('recovery/partner-reservations/{reservation}/verify', [PaymentRecoveryController::class, 'verifyPartnerReservation'])
            ->middleware('throttle:5,1')->name('x-change.operations.recovery.partner-reservation.verify');
        Route::post('recovery/treasury-payouts/{outbox}/review', [PaymentRecoveryController::class, 'reviewTreasuryPayout'])
            ->middleware('throttle:5,1')->name('x-change.operations.recovery.treasury-payout.review');
        Route::post('recovery/treasury-payouts/{outbox}/investigate', [PaymentRecoveryController::class, 'investigateTreasuryPayout'])
            ->middleware('throttle:5,1')->name('x-change.operations.recovery.treasury-payout.investigate');
        Route::post('recovery/payouts/{payout}/retry', [PaymentRecoveryController::class, 'retry'])
            ->middleware('throttle:5,1')->name('x-change.operations.recovery.payout.retry');
        Route::post('recovery/reports/{reference}/review', [PaymentRecoveryController::class, 'reviewReport'])
            ->middleware('throttle:10,1')->name('x-change.operations.recovery.report.review');
        Route::post('recovery/payments/{review}/accounted', [PaymentRecoveryController::class, 'markAccounted'])
            ->middleware('throttle:5,1')->name('x-change.operations.recovery.payment.accounted');
        Route::post('recovery/payments/{review}/credit-excess', [PaymentRecoveryController::class, 'creditExcess'])
            ->middleware('throttle:5,1')->name('x-change.operations.recovery.payment.credit-excess');
        Route::post('recovery/payments/{review}/apply', [PaymentRecoveryController::class, 'applyPayment'])
            ->middleware('throttle:5,1')->name('x-change.operations.recovery.payment.apply');
        Route::post('recovery/payments/{review}/split', [PaymentRecoveryController::class, 'splitPayment'])
            ->middleware('throttle:5,1')->name('x-change.operations.recovery.payment.split');
    });
    Route::prefix('stored-value-collections')->group(function (): void {
        Route::get('/', [StoredValueCollectionController::class, 'page'])->defaults('collection_channel', 'operations')->name('x-change.operations.stored-value-collections.index');
        Route::post('/', [StoredValueCollectionController::class, 'start'])->defaults('collection_channel', 'operations')->middleware('throttle:6,1')->name('x-change.operations.stored-value-collections.store');
        Route::get('{reference}', [StoredValueCollectionController::class, 'status'])->defaults('collection_channel', 'operations')->whereUlid('reference')->name('x-change.operations.stored-value-collections.show');
        Route::post('{reference}/verification', [StoredValueCollectionController::class, 'verify'])->defaults('collection_channel', 'operations')->middleware('throttle:6,1')->whereUlid('reference')->name('x-change.operations.stored-value-collections.verify');
        Route::post('{reference}/commit', [StoredValueCollectionController::class, 'commit'])->defaults('collection_channel', 'operations')->middleware('throttle:6,1')->whereUlid('reference')->name('x-change.operations.stored-value-collections.commit');
    });
    Route::get('/', [CheckoutConsoleController::class, 'show'])->name('x-change.operations.show');
    Route::get('economics', [OperationsEconomicsController::class, 'show'])
        ->name('x-change.operations.economics');
    Route::get('economics/report/{report}', [OperationsEconomicsController::class, 'report'])
        ->where('report', '[a-z-]+')
        ->name('x-change.operations.economics.report');
    Route::get('pricing', [OperationsPricingController::class, 'show'])
        ->name('x-change.operations.pricing');
    Route::get('pricing/template', [OperationsPricingController::class, 'template'])
        ->name('x-change.operations.pricing.template');
    Route::post('pricing', [OperationsPricingController::class, 'update'])
        ->middleware('throttle:12,1,checkout-console-pricing:')
        ->name('x-change.operations.pricing.update');
    Route::post('unlock', [CheckoutConsoleController::class, 'unlock'])
        ->middleware('throttle:5,1,checkout-console-unlock:')->name('x-change.operations.unlock');
    Route::post('lock', [CheckoutConsoleController::class, 'lock'])->name('x-change.operations.lock');
    Route::get('view/{token}', [CheckoutConsoleController::class, 'viewer'])
        ->middleware('throttle:60,1,checkout-console-viewer:')->name('x-change.operations.viewer');
    Route::post('{checkout:reference}/retry', [CheckoutConsoleController::class, 'retry'])
        ->middleware('throttle:3,1,checkout-console-retry:')->name('x-change.operations.retry');
    Route::post('{checkout:reference}/refund', [CheckoutConsoleController::class, 'openRefund'])
        ->middleware('throttle:3,1,checkout-console-refund:')->name('x-change.operations.refund.open');
    Route::post('{checkout:reference}/refund/record', [CheckoutConsoleController::class, 'recordRefund'])
        ->middleware('throttle:3,1,checkout-console-refund-record:')->name('x-change.operations.refund.record');
    Route::post('{checkout:reference}/refund/reconcile', [CheckoutConsoleController::class, 'reconcileRefund'])
        ->middleware('throttle:3,1,checkout-console-refund-reconcile:')->name('x-change.operations.refund.reconcile');
});

Route::prefix('x/checkout')->middleware(['web', ShareXChangeBranding::class])->group(function (): void {
    Route::get('/', [CheckoutConsoleController::class, 'show'])->name('x-change.checkout.show');
    Route::post('unlock', [CheckoutConsoleController::class, 'unlock'])
        ->middleware('throttle:5,1,checkout-console-unlock:')->name('x-change.checkout.unlock');
    Route::post('lock', [CheckoutConsoleController::class, 'lock'])->name('x-change.checkout.lock');
    Route::get('view/{token}', [CheckoutConsoleController::class, 'viewer'])
        ->middleware('throttle:60,1,checkout-console-viewer:')->name('x-change.checkout.viewer');
    Route::post('{checkout:reference}/retry', [CheckoutConsoleController::class, 'retry'])
        ->middleware('throttle:3,1,checkout-console-retry:')->name('x-change.checkout.retry');
    Route::post('{checkout:reference}/refund', [CheckoutConsoleController::class, 'openRefund'])
        ->middleware('throttle:3,1,checkout-console-refund:')->name('x-change.checkout.refund.open');
    Route::post('{checkout:reference}/refund/record', [CheckoutConsoleController::class, 'recordRefund'])
        ->middleware('throttle:3,1,checkout-console-refund-record:')->name('x-change.checkout.refund.record');
    Route::post('{checkout:reference}/refund/reconcile', [CheckoutConsoleController::class, 'reconcileRefund'])
        ->middleware('throttle:3,1,checkout-console-refund-reconcile:')->name('x-change.checkout.refund.reconcile');
});

Route::prefix('x/auto-register')->middleware(['web', ShareXChangeBranding::class, UseCommercialPrincipalForPublicIssuance::class])->group(function (): void {
    Route::get('/', AutoRegisterPageController::class)->name('x-change.public-auto-register.show');
    Route::post('start', [AutoRegisterMutationController::class, 'start'])->middleware('throttle:3,1,public-auto-register-start:')->name('x-change.public-auto-register.start');
    Route::get('{registration:reference}', [AutoRegisterMutationController::class, 'status'])->middleware('throttle:30,1,public-auto-register-status:')->name('x-change.public-auto-register.status');
    Route::post('{registration:reference}/complete', [AutoRegisterMutationController::class, 'complete'])->middleware('throttle:6,1,public-auto-register-complete:')->name('x-change.public-auto-register.complete');
});

Route::get('x/stamps/rendering-comparison', StampRenderingComparisonController::class)
    ->middleware(['web'])->name('x-change.stamps.rendering-comparison');

Route::post('x/stamps/preview', StampPreviewController::class)
    ->middleware(['web', 'throttle:60,1,stamp-preview:'])
    ->name('x-change.stamps.preview');

Route::prefix('x/auto-generate')->middleware([
    'web',
    ShareXChangeBranding::class,
    UseCommercialPrincipalForPublicIssuance::class,
])->group(function (): void {
    Route::post(
        'claim-previews',
        CockpitQuickGenerateClaimPreviewController::class,
    )->middleware('throttle:public-claim-preview-create')->name('x-change.public-auto-generate.claim-previews.store');
    Route::get(
        'claim-previews/{claimPreviewArtifact:reference}',
        CockpitQuickGenerateClaimPreviewShowController::class,
    )->middleware('throttle:public-claim-preview-read')->name('x-change.public-auto-generate.claim-previews.show');
    Route::get(
        'claim-previews/{claimPreviewArtifact:reference}/frames/{step}',
        CockpitQuickGenerateClaimPreviewFrameController::class,
    )->where('step', '[a-z0-9][a-z0-9-]*')
        ->middleware('throttle:public-claim-preview-read')->name('x-change.public-auto-generate.claim-previews.frames.show');
    Route::get(
        'claim-previews/{claimPreviewArtifact:reference}/steps/{step}',
        CockpitQuickGenerateClaimPreviewStepController::class,
    )->where('step', '[a-z0-9][a-z0-9-]*')
        ->middleware('throttle:public-claim-preview-read')->name('x-change.public-auto-generate.claim-previews.steps.show');
    Route::get(
        'claim-previews/{claimPreviewArtifact:reference}/exports/{format}',
        CockpitQuickGenerateClaimPreviewExportController::class,
    )->whereIn('format', ['pdf', 'html'])
        ->middleware('throttle:public-claim-preview-read')->name('x-change.public-auto-generate.claim-previews.exports.show');

    Route::post('batches/recovery/discover', [PublicIssuanceBatchRecoveryDiscoveryController::class, 'request'])
        ->middleware('throttle:3,10,public-auto-generate-batch-discovery-request:')
        ->name('x-change.public-auto-generate.batches.recovery.discovery.request');
    Route::post('batches/recovery/discover/verify', [PublicIssuanceBatchRecoveryDiscoveryController::class, 'verify'])
        ->middleware('throttle:5,10,public-auto-generate-batch-discovery-verify:')
        ->name('x-change.public-auto-generate.batches.recovery.discovery.verify');
    Route::post('batches/recovery/discover/select', [PublicIssuanceBatchRecoveryDiscoveryController::class, 'select'])
        ->middleware('throttle:10,10,public-auto-generate-batch-discovery-select:')
        ->name('x-change.public-auto-generate.batches.recovery.discovery.select');
    Route::post('batches/preview', [PublicIssuanceBatchController::class, 'preview'])
        ->middleware('throttle:6,1,public-auto-generate-batch-preview:')
        ->name('x-change.public-auto-generate.batches.preview');
    Route::post('batches', [PublicIssuanceBatchController::class, 'store'])
        ->middleware('throttle:3,1,public-auto-generate-batch-create:')
        ->name('x-change.public-auto-generate.batches.store');
    Route::get('batches/{batch:reference}/pay-codes', PublicIssuanceBatchPayCodesPageController::class)
        ->middleware('throttle:30,1,public-auto-generate-batch-page:')
        ->name('x-change.public-auto-generate.batches.pay-codes');
    Route::post('batches/{batch:reference}/recover', [PublicIssuanceBatchRecoveryController::class, 'request'])
        ->middleware('throttle:3,10,public-auto-generate-batch-recovery-request:')
        ->name('x-change.public-auto-generate.batches.recovery.request');
    Route::post('batches/{batch:reference}/recover/verify', [PublicIssuanceBatchRecoveryController::class, 'verify'])
        ->middleware('throttle:5,10,public-auto-generate-batch-recovery-verify:')
        ->name('x-change.public-auto-generate.batches.recovery.verify');
    Route::get('batches/{batch:reference}/pay-codes/{code}', [PublicIssuanceBatchPayCodeDetailController::class, 'page'])
        ->middleware('throttle:30,1,public-auto-generate-batch-detail-page:')
        ->name('x-change.public-auto-generate.batches.pay-codes.detail');
    Route::get('batches/{batch:reference}/pay-codes/{code}/data', [PublicIssuanceBatchPayCodeDetailController::class, 'data'])
        ->middleware('throttle:30,1,public-auto-generate-batch-detail-read:')
        ->name('x-change.public-auto-generate.batches.pay-codes.data');
    Route::post('batches/{batch:reference}/pay-codes/{code}/action', [PublicIssuanceBatchPayCodeDetailController::class, 'action'])
        ->middleware('throttle:6,10,public-auto-generate-batch-action:')
        ->name('x-change.public-auto-generate.batches.pay-codes.action');
    Route::get('batches/{batch:reference}/pay-codes/{code}/evidence/{source}/{evidence}', [PublicIssuanceBatchPayCodeDetailController::class, 'evidence'])
        ->middleware('throttle:30,1,public-auto-generate-batch-evidence:')
        ->name('x-change.public-auto-generate.batches.pay-codes.evidence');
    Route::get('batches/template', [PublicIssuanceBatchController::class, 'template'])
        ->middleware('throttle:30,1,public-auto-generate-batch-template:')
        ->name('x-change.public-auto-generate.batches.template');
    Route::get('batches/{batch:reference}', [PublicIssuanceBatchController::class, 'show'])
        ->middleware('throttle:30,1,public-auto-generate-batch-read:')
        ->name('x-change.public-auto-generate.batches.show');
    Route::post('batches/{batch:reference}/fund', [PublicIssuanceBatchController::class, 'fund'])
        ->middleware('throttle:3,1,public-auto-generate-batch-fund:')
        ->name('x-change.public-auto-generate.batches.fund');
    Route::get('batches/{batch:reference}/download', [PublicIssuanceBatchController::class, 'download'])
        ->middleware('throttle:10,1,public-auto-generate-batch-download:')
        ->name('x-change.public-auto-generate.batches.download');
    Route::post('interpret', CockpitQuickGenerateInterpretController::class)
        ->middleware('throttle:30,1,public-auto-generate-interpret:')
        ->name('x-change.public-auto-generate.interpret');
    Route::get('/', PublicAutoGeneratePageController::class)
        ->middleware('throttle:60,1,public-auto-generate-page:')
        ->name('x-change.public-auto-generate.show');
    Route::post('/', CockpitQuickGenerateMutationRouteShellController::class)
        ->middleware('throttle:6,1,public-auto-generate-issue:')
        ->name('x-change.public-auto-generate.store');
    Route::post('checkouts', [PublicCheckoutDraftController::class, 'store'])
        ->middleware('throttle:10,1,public-checkout-draft:')
        ->name('x-change.public-auto-generate.checkouts.store');
    Route::get('checkouts/draft', [PublicCheckoutDraftController::class, 'show'])
        ->middleware('throttle:30,1,public-checkout-draft-read:')
        ->name('x-change.public-auto-generate.checkouts.show');
    Route::get('recover/{order:reference}', PublicIssuanceRecoveryController::class)
        ->middleware('throttle:6,1,public-auto-generate-recover:')
        ->name('x-change.public-auto-generate.recover');
    Route::get('receipts/{order:reference}', PublicIssuanceReceiptController::class)
        ->middleware('throttle:30,1,public-auto-generate-receipt:')
        ->name('x-change.public-auto-generate.receipt');
    Route::post('issuances/{order:reference}/action', PublicIssuanceVoucherActionController::class)
        ->middleware([
            AuthorizePublicIssuanceOrderAccess::class,
            'throttle:6,10,public-auto-generate-voucher-action:',
        ])
        ->name('x-change.public-auto-generate.issuances.action');

    Route::prefix('funding-orders/{order:reference}')
        ->middleware(AuthorizePublicIssuanceOrderAccess::class)
        ->group(function (): void {
            Route::get('/', [CockpitOnDemandIssuanceFundingOrderController::class, 'show'])
                ->middleware('throttle:60,1,public-auto-generate-read:')
                ->name('x-change.public-auto-generate.funding-orders.show');
            Route::post('funding-method', PublicCheckoutFundingMethodController::class)
                ->middleware('throttle:6,1,public-auto-generate-method:')
                ->name('x-change.public-auto-generate.funding-orders.funding-method');
            Route::post('acknowledge', [CockpitOnDemandIssuanceFundingOrderController::class, 'acknowledge'])
                ->middleware('throttle:6,1,public-auto-generate-check:')
                ->name('x-change.public-auto-generate.funding-orders.acknowledge');
            Route::post('verification', [CockpitOnDemandIssuanceFundingOrderController::class, 'verifyAutomatically'])
                ->middleware('throttle:15,1,public-auto-generate-monitor:')
                ->name('x-change.public-auto-generate.funding-orders.verification');
            Route::post('retry-issuance', [CockpitOnDemandIssuanceFundingOrderController::class, 'retryIssuance'])
                ->middleware('throttle:6,1,public-auto-generate-retry:')
                ->name('x-change.public-auto-generate.funding-orders.retry-issuance');
            Route::delete('/', [CockpitOnDemandIssuanceFundingOrderController::class, 'cancel'])
                ->middleware('throttle:6,1,public-auto-generate-cancel:')
                ->name('x-change.public-auto-generate.funding-orders.cancel');
        });
});

Route::prefix('x/legal')->middleware([...$middleware, ShareXChangeBranding::class])->group(function (): void {
    Route::get('eula', AgreementPageController::class)
        ->name('x-change.legal.eula.show');
    Route::post('eula/accept', AcceptAgreementController::class)
        ->middleware('throttle:6,1')
        ->name('x-change.legal.eula.accept');
    Route::post('eula/decline', DeclineAgreementController::class)
        ->middleware('throttle:6,1')
        ->name('x-change.legal.eula.decline');
});

// Authenticated operator routes
Route::prefix('x')->middleware([
    ...$middleware,
    ShareXChangeBranding::class,
    RequireCurrentAgreementAcceptance::class,
])->group(function (): void {
    Route::get('onboarding/pin', [InitialPinSetupController::class, 'show'])
        ->name('x-change.onboarding.pin.show');
    Route::put('onboarding/pin', [InitialPinSetupController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('x-change.onboarding.pin.store');
    Route::get('onboarding/mobile/verify', MobileVerificationPageController::class)
        ->name('x-change.onboarding.mobile-verification.show');
    Route::post('onboarding/mobile/challenge', MobileVerificationChallengeController::class)
        ->middleware('throttle:3,1')
        ->name('x-change.onboarding.mobile-verification.challenge');
    Route::post('onboarding/mobile/verify', MobileVerificationSubmissionController::class)
        ->middleware('throttle:6,1')
        ->name('x-change.onboarding.mobile-verification.verify');

    Route::get('dashboard', DashboardPageController::class)->name('x-change.dashboard');

    Route::prefix('cockpit')->middleware(ShareCockpitHeaderReadModel::class)->group(function (): void {
        Route::get('enrollments', [CockpitEnrollmentOfferController::class, 'index'])
            ->name('x-change.cockpit.enrollments.index');
        Route::post('enrollments', [CockpitEnrollmentOfferController::class, 'store'])
            ->name('x-change.cockpit.enrollments.store');
        Route::prefix('stored-value-collections')->group(function (): void {
            Route::get('/', [StoredValueCollectionController::class, 'page'])->defaults('collection_channel', 'cockpit')->name('x-change.cockpit.stored-value-collections.index');
            Route::post('/', [StoredValueCollectionController::class, 'start'])->defaults('collection_channel', 'cockpit')->middleware('throttle:6,1')->name('x-change.cockpit.stored-value-collections.store');
            Route::get('{reference}', [StoredValueCollectionController::class, 'status'])->defaults('collection_channel', 'cockpit')->whereUlid('reference')->name('x-change.cockpit.stored-value-collections.show');
            Route::post('{reference}/verification', [StoredValueCollectionController::class, 'verify'])->defaults('collection_channel', 'cockpit')->middleware('throttle:6,1')->whereUlid('reference')->name('x-change.cockpit.stored-value-collections.verify');
            Route::post('{reference}/commit', [StoredValueCollectionController::class, 'commit'])->defaults('collection_channel', 'cockpit')->middleware('throttle:6,1')->whereUlid('reference')->name('x-change.cockpit.stored-value-collections.commit');
        });
        Route::get('/', CockpitEntryPageController::class)->name('x-change.cockpit.entry');
        Route::get('overview', CockpitDashboardPageController::class)->name('x-change.cockpit.dashboard');
        Route::get('operations-economics', [OperationsEconomicsController::class, 'cockpit'])
            ->name('x-change.cockpit.operations-economics');
        Route::get('operations-economics/report/{report}', [OperationsEconomicsController::class, 'cockpitReport'])
            ->where('report', '[a-z-]+')
            ->name('x-change.cockpit.operations-economics.report');
        Route::get('documentation', CockpitDocumentationPageController::class)
            ->name('x-change.cockpit.documentation');
        Route::get('documentation/jetinno-kit/{file}', CockpitJetinnoKitDownloadController::class)
            ->whereIn('file', ['collection', 'environment', 'guide', 'license'])
            ->name('x-change.cockpit.documentation.jetinno-kit');
        Route::get('commercial', CockpitCommercialOfferingPageController::class)
            ->name('x-change.cockpit.commercial.index');
        Route::get('api-partners', CockpitPartnerApiPageController::class)
            ->name('x-change.cockpit.api-partners.index');
        Route::get('integrations', [CockpitWebhookConnectionController::class, 'index'])
            ->name('x-change.cockpit.integrations.index');
        Route::post('integrations', [CockpitWebhookConnectionController::class, 'store'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.integrations.store');
        Route::post('integrations/{webhookConnection}/suspend', [CockpitWebhookConnectionController::class, 'suspend'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.integrations.suspend');
        Route::post('integrations/{webhookConnection}/revoke', [CockpitWebhookConnectionController::class, 'revoke'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.integrations.revoke');
        Route::post('integrations/{webhookConnection}/test', [CockpitWebhookConnectionController::class, 'test'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.integrations.test');
        Route::post('integrations/{webhookConnection}/rotate', [CockpitWebhookConnectionController::class, 'rotate'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.integrations.rotate');
        Route::get('account-lifecycle', [CockpitAccountLifecycleController::class, 'index'])->name('x-change.cockpit.account-lifecycle.index');
        Route::post('account-lifecycle/{accountId}', [CockpitAccountLifecycleController::class, 'update'])->middleware('throttle:6,1')->name('x-change.cockpit.account-lifecycle.update');
        Route::get('machines', [CockpitMachinesController::class, 'index'])->name('x-change.cockpit.machines.index');
        Route::post('machines', [CockpitMachinesController::class, 'store'])->middleware('throttle:6,1')->name('x-change.cockpit.machines.store');
        Route::post('machines/connections', [CockpitMachinesController::class, 'storeConnection'])->middleware('throttle:6,1')->name('x-change.cockpit.machines.connections.store');
        Route::post('machines/connections/{connection}/commission', [CockpitMachinesController::class, 'commissionConnection'])->whereNumber('connection')->middleware('throttle:6,1')->name('x-change.cockpit.machines.connections.commission');
        Route::post('machines/{device}/disable', [CockpitMachinesController::class, 'disable'])->whereNumber('device')->middleware('throttle:6,1')->name('x-change.cockpit.machines.disable');
        Route::get('api-clients', [OwnerPartnerApiClientController::class, 'index'])->name('x-change.cockpit.owner-api-clients.index');
        Route::post('api-clients', [OwnerPartnerApiClientController::class, 'store'])->middleware('throttle:6,1')->name('x-change.cockpit.owner-api-clients.store');
        Route::post('api-clients/{client}/suspend', [OwnerPartnerApiClientController::class, 'suspend'])->middleware('throttle:6,1')->name('x-change.cockpit.owner-api-clients.suspend');
        Route::post('api-clients/{client}/revoke', [OwnerPartnerApiClientController::class, 'revoke'])->middleware('throttle:6,1')->name('x-change.cockpit.owner-api-clients.revoke');
        Route::get('provisioning', CockpitProvisioningPageController::class)
            ->name('x-change.cockpit.provisioning.index');
        Route::post('provisioning/requests', [CockpitProvisioningRequestController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.provisioning.requests.store');
        Route::post(
            'provisioning/requests/{provisioningRequest}/approvals',
            [CockpitProvisioningApprovalController::class, 'store'],
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.provisioning.requests.approvals.store');
        Route::post(
            'provisioning/requests/{provisioningRequest}/rejections',
            [CockpitProvisioningRejectionController::class, 'store'],
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.provisioning.requests.rejections.store');
        Route::post(
            'provisioning/requests/{provisioningRequest}/withdrawals',
            [CockpitProvisioningWithdrawalController::class, 'store'],
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.provisioning.requests.withdrawals.store');
        Route::post(
            'provisioning/requests/{provisioningRequest}/offers',
            [CockpitProvisioningOfferController::class, 'store'],
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.provisioning.requests.offers.store');
        Route::post(
            'provisioning/offers/{provisioningOffer}/activations',
            [CockpitProvisioningActivationController::class, 'store'],
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.provisioning.offers.activations.store');
        Route::post(
            'provisioning/offers/{provisioningOffer}/revocations',
            [CockpitProvisioningRevocationController::class, 'store'],
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.provisioning.offers.revocations.store');
        Route::post(
            'provisioning/offers/{provisioningOffer}/supersessions',
            [CockpitProvisioningSupersessionController::class, 'store'],
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.provisioning.offers.supersessions.store');
        Route::post(
            'provisioning/offers/{provisioningOffer}/deliveries',
            CockpitProvisioningOfferDeliveryController::class,
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.provisioning.offers.deliveries.store');
        Route::get('treasury-operations', CockpitTreasuryAccountGrantPageController::class)
            ->name('x-change.cockpit.treasury.account-grants.index');
        Route::post('treasury-operations/escrow/{reference}/confirm-collect', CockpitTreasuryEscrowConfirmationController::class)
            ->middleware('throttle:6,1,treasury-escrow-collect:')
            ->name('x-change.cockpit.treasury.escrow.confirm-collect');
        Route::post('treasury-operations/account-grants', [CockpitTreasuryAccountGrantController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.treasury.account-grants.store');
        Route::post('treasury-operations/account-grants/{treasuryAccountGrant}/approvals', [CockpitTreasuryAccountGrantApprovalController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.treasury.account-grants.approvals.store');
        Route::post('treasury-operations/account-grants/{treasuryAccountGrant}/executions', [CockpitTreasuryAccountGrantExecutionController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.treasury.account-grants.executions.store');
        Route::post('treasury-operations/institution-funds', [CockpitTreasuryInstitutionFundClassificationController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.treasury.institution-funds.store');
        Route::post(
            'treasury-operations/institution-funds/{classification}/approvals',
            [CockpitTreasuryInstitutionFundClassificationApprovalController::class, 'store'],
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.treasury.institution-funds.approvals.store');
        Route::post(
            'treasury-operations/institution-funds/{classification}/executions',
            [CockpitTreasuryInstitutionFundClassificationExecutionController::class, 'store'],
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.treasury.institution-funds.executions.store');
        Route::post('treasury-operations/reconciliation-runs', [CockpitTreasuryReconciliationRunController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.treasury.reconciliation.store');
        Route::post(
            'treasury-operations/reconciliation-runs/{treasuryReconciliationRun}/approvals',
            [CockpitTreasuryReconciliationRunApprovalController::class, 'store'],
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.treasury.reconciliation.approvals.store');
        Route::post(
            'treasury-operations/reconciliation-runs/{treasuryReconciliationRun}/executions',
            [CockpitTreasuryReconciliationRunExecutionController::class, 'store'],
        )->middleware('throttle:3,1')
            ->name('x-change.cockpit.treasury.reconciliation.executions.store');
        Route::post('api-partners/clients', [CockpitPartnerApiClientController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.api-partners.clients.store');
        Route::post('api-partners/clients/{partnerApiClient}/checks', CockpitPartnerApiClientConnectionController::class)
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.api-partners.clients.checks.store');
        Route::post('api-partners/clients/{partnerApiClient}/suspensions', [CockpitPartnerApiClientStatusController::class, 'suspend'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.api-partners.clients.suspensions.store');
        Route::post('api-partners/clients/{partnerApiClient}/revocations', [CockpitPartnerApiClientStatusController::class, 'revoke'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.api-partners.clients.revocations.store');
        Route::post('api-partners/production-mandates', [CockpitPartnerApiProductionMandateController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.api-partners.production-mandates.store');
        Route::post('api-partners/production-mandates/{partnerApiProductionMandate}/approvals', [CockpitPartnerApiProductionMandateController::class, 'approve'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.api-partners.production-mandates.approvals.store');
        Route::post('api-partners/production-mandates/{partnerApiProductionMandate}/activations', [CockpitPartnerApiProductionMandateController::class, 'activate'])
            ->middleware('throttle:3,1')
            ->name('x-change.cockpit.api-partners.production-mandates.activations.store');
        Route::post('commercial/offerings', [CockpitCommercialOfferingController::class, 'store'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.commercial.offerings.store');
        Route::post(
            'commercial/offerings/{offering}/approvals',
            [CockpitCommercialOfferingApprovalController::class, 'store'],
        )->middleware('throttle:12,1')
            ->name('x-change.cockpit.commercial.offerings.approvals.store');
        Route::post(
            'commercial/offerings/{offering}/activations',
            [CockpitCommercialOfferingActivationController::class, 'store'],
        )->middleware('throttle:12,1')
            ->name('x-change.cockpit.commercial.offerings.activations.store');
        Route::post('commercial/partners', [CockpitCommercialPartnerController::class, 'store'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.commercial.partners.store');
        Route::post(
            'commercial/partner-revisions/{partnerRevision}/approvals',
            [CockpitCommercialPartnerApprovalController::class, 'store'],
        )->middleware('throttle:12,1')
            ->name('x-change.cockpit.commercial.partner_revisions.approvals.store');
        Route::post(
            'commercial/partners/{partner}/destinations',
            [CockpitCommercialPartnerDestinationController::class, 'store'],
        )->middleware('throttle:12,1')
            ->name('x-change.cockpit.commercial.partners.destinations.store');
        Route::post(
            'commercial/partner-destination-revisions/{destinationRevision}/approvals',
            [CockpitCommercialPartnerDestinationApprovalController::class, 'store'],
        )->middleware('throttle:12,1')
            ->name('x-change.cockpit.commercial.partner_destination_revisions.approvals.store');
        Route::post(
            'commercial/provider-cost-batches',
            [CockpitCommercialProviderCostBatchController::class, 'store'],
        )->middleware('throttle:12,1')
            ->name('x-change.cockpit.commercial.provider_cost_batches.store');
        Route::post(
            'commercial/commission-payout-batches',
            [CockpitPartnerCommissionPayoutBatchController::class, 'store'],
        )->middleware('throttle:12,1')
            ->name('x-change.cockpit.commercial.commission_payout_batches.store');
        Route::post(
            'commercial/commission-payout-batches/{commissionPayoutBatch}/approvals',
            [CockpitPartnerCommissionPayoutApprovalController::class, 'store'],
        )->middleware('throttle:12,1')
            ->name('x-change.cockpit.commercial.commission_payout_batches.approvals.store');
        Route::post(
            'commercial/commission-payout-batches/{commissionPayoutBatch}/submissions',
            [CockpitPartnerCommissionPayoutSubmissionController::class, 'store'],
        )->middleware('throttle:x-change-commercial-settlement')
            ->name('x-change.cockpit.commercial.commission_payout_batches.submissions.store');
        Route::post(
            'commercial/commission-payout-batches/{commissionPayoutBatch}/reconciliations',
            [CockpitPartnerCommissionPayoutReconciliationController::class, 'store'],
        )->middleware('throttle:x-change-commercial-settlement')
            ->name('x-change.cockpit.commercial.commission_payout_batches.reconciliations.store');
        Route::post(
            'commercial/commission-payout-batches/{commissionPayoutBatch}/retries',
            [CockpitPartnerCommissionPayoutRetryController::class, 'store'],
        )->middleware('throttle:12,1')
            ->name('x-change.cockpit.commercial.commission_payout_batches.retries.store');
        Route::get('campaigns', [CockpitCampaignWorksheetController::class, 'index'])
            ->name('x-change.cockpit.campaigns.index');
        Route::get('campaigns/policy-lifecycle', CockpitCampaignPolicyLifecyclePageController::class)
            ->name('x-change.cockpit.campaigns.policy-lifecycle.index');
        Route::get(
            'campaigns/commercial-pay-code-scenario-runner',
            [CockpitCommercialPayCodeScenarioRunnerController::class, 'show'],
        )->name('x-change.cockpit.campaigns.commercial-pay-code-scenario-runner.show');
        Route::post(
            'campaigns/commercial-pay-code-scenario-runner',
            [CockpitCommercialPayCodeScenarioRunnerController::class, 'store'],
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.campaigns.commercial-pay-code-scenario-runner.store');
        Route::get(
            'campaigns/public-auto-generate-scenario-runner',
            [CockpitPublicAutoGenerateScenarioRunnerController::class, 'show'],
        )->name('x-change.cockpit.campaigns.public-auto-generate-scenario-runner.show');
        Route::post(
            'campaigns/public-auto-generate-scenario-runner',
            [CockpitPublicAutoGenerateScenarioRunnerController::class, 'store'],
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.campaigns.public-auto-generate-scenario-runner.store');
        Route::post('campaigns', [CockpitCampaignWorksheetController::class, 'store'])
            ->middleware('throttle:20,1')
            ->name('x-change.cockpit.campaigns.store');
        Route::post('campaigns/endpoints', [CockpitCampaignEndpointController::class, 'store'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.endpoints.store');
        Route::post('campaigns/workflow-drafts', [CockpitCampaignWorkflowDraftController::class, 'store'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.workflow-drafts.store');
        Route::post('campaigns/workflow-drafts/{draft}/publish', [CockpitCampaignWorkflowDraftController::class, 'publish'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.campaigns.workflow-drafts.publish');
        Route::post('campaigns/endpoints/{campaign}/payment-qr', [CockpitCampaignEndpointController::class, 'provisionPaymentQr'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.campaigns.endpoints.payment-qr.store');
        Route::patch('campaigns/endpoints/{campaign}/payments/{payment}', [CockpitCampaignEndpointController::class, 'assignPayment'])
            ->middleware('throttle:30,1')
            ->name('x-change.cockpit.campaigns.endpoints.payments.assign');
        Route::patch('campaigns/endpoints/{campaign}/payment-monitoring', [CockpitCampaignEndpointController::class, 'updatePaymentMonitoring'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.campaigns.endpoints.payment-monitoring.update');
        Route::patch('campaigns/endpoints/{campaign}/template', [CockpitCampaignEndpointController::class, 'updateTemplate'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.endpoints.template.update');
        Route::patch('campaigns/endpoints/{campaign}/pause', [CockpitCampaignEndpointController::class, 'pause'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.endpoints.pause');
        Route::patch('campaigns/endpoints/{campaign}/resume', [CockpitCampaignEndpointController::class, 'resume'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.endpoints.resume');
        Route::get(
            'campaigns/lead-scenario-runner',
            [CockpitLeadCampaignScenarioRunnerController::class, 'show'],
        )->name('x-change.cockpit.campaigns.lead-scenario-runner.show');
        Route::post(
            'campaigns/lead-scenario-runner',
            [CockpitLeadCampaignScenarioRunnerController::class, 'store'],
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.campaigns.lead-scenario-runner.store');
        Route::get(
            'campaigns/lead-scenario-runner/runs/{campaign}',
            [CockpitLeadCampaignScenarioRunnerController::class, 'run'],
        )->name('x-change.cockpit.campaigns.lead-scenario-runner.runs.show');
        Route::post(
            'campaigns/lead-scenario-runner/runs/{campaign}/demonstration-policy-outcome',
            CockpitAuiDemonstrationPolicyOutcomeController::class,
        )->middleware('throttle:6,1')
            ->name('x-change.cockpit.campaigns.lead-scenario-runner.runs.demonstration-policy-outcome.store');
        Route::post('campaigns/intakes', [CockpitCampaignWorksheetIntakeController::class, 'store'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.intakes.store');
        Route::patch('campaigns/intakes/{intake}', [CockpitCampaignWorksheetIntakeController::class, 'update'])
            ->middleware('throttle:20,1')
            ->name('x-change.cockpit.campaigns.intakes.update');
        Route::post('campaigns/intakes/{intake}/conversion', [CockpitCampaignWorksheetIntakeController::class, 'convert'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.intakes.convert');
        Route::delete('campaigns/intakes/{intake}', [CockpitCampaignWorksheetIntakeController::class, 'destroy'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.intakes.destroy');
        Route::get('campaigns/{worksheet}', [CockpitCampaignWorksheetController::class, 'show'])
            ->name('x-change.cockpit.campaigns.show');
        Route::delete('campaigns/{worksheet}', [CockpitCampaignWorksheetController::class, 'destroy'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.destroy');
        Route::post('campaigns/{worksheet}/rows', [CockpitCampaignWorksheetController::class, 'addRow'])
            ->middleware('throttle:60,1')
            ->name('x-change.cockpit.campaigns.rows.store');
        Route::put('campaigns/{worksheet}/voucher-blueprint', CockpitCampaignVoucherBlueprintController::class)
            ->middleware('throttle:30,1')
            ->name('x-change.cockpit.campaigns.voucher-blueprint.update');
        Route::post('campaigns/{worksheet}/authorizations', [CockpitCampaignWorksheetAuthorizationController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.campaigns.authorizations.store');
        Route::post('campaigns/{worksheet}/authorizations/{authorization}/deliveries/{channel}', [CockpitCampaignApprovalDeliveryController::class, 'store'])
            ->whereIn('channel', ['sms', 'email'])
            ->middleware('throttle:3,1')
            ->name('x-change.cockpit.campaigns.authorizations.deliveries.store');
        Route::post('campaigns/{worksheet}/fulfillments/pay-codes', [CockpitCampaignWorksheetFulfillmentController::class, 'store'])
            ->middleware('throttle:3,1')
            ->name('x-change.cockpit.campaigns.fulfillments.pay-codes.store');
        Route::get('campaigns/{worksheet}/exports/pay-codes.csv', CockpitCampaignWorksheetExportController::class)
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.exports.pay-codes');
        Route::get('campaigns/{worksheet}/exports/results.csv', CockpitCampaignWorksheetResultsExportController::class)
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.exports.results');
        Route::post('campaigns/{worksheet}/deliveries/{channel}', [CockpitCampaignWorksheetDeliveryController::class, 'store'])
            ->whereIn('channel', ['sms', 'email'])
            ->middleware('throttle:3,1')
            ->name('x-change.cockpit.campaigns.deliveries.store');
        Route::post('campaigns/{worksheet}/deliveries/{attempt}/retries', [CockpitCampaignWorksheetDeliveryRetryController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.campaigns.deliveries.retries.store');
        Route::post('campaigns/{worksheet}/deliveries/{attempt}/resends', [CockpitCampaignWorksheetDeliveryResendController::class, 'store'])
            ->middleware('throttle:3,1')
            ->name('x-change.cockpit.campaigns.deliveries.resends.store');
        Route::post('campaigns/{worksheet}/fulfillments/bank-transfers', [CockpitCampaignWorksheetBankTransferDispatchController::class, 'store'])
            ->middleware('throttle:2,1')
            ->name('x-change.cockpit.campaigns.fulfillments.bank-transfers.store');
        Route::post('campaigns/{worksheet}/fulfillments/bank-transfers/reconciliations', [CockpitCampaignWorksheetBankTransferReconciliationController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.campaigns.fulfillments.bank-transfers.reconciliations.store');
        Route::post('campaigns/{worksheet}/fulfillments/fallbacks', [CockpitCampaignWorksheetFallbackController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.campaigns.fulfillments.fallbacks.store');
        Route::post('campaigns/{worksheet}/imports', [CockpitCampaignWorksheetImportController::class, 'stage'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.imports.store');
        Route::post('campaigns/{worksheet}/imports/{import}/apply', [CockpitCampaignWorksheetImportController::class, 'apply'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.imports.apply');
        Route::patch('campaigns/{worksheet}/imports/{import}/mapping', [CockpitCampaignWorksheetImportController::class, 'updateMapping'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.imports.mapping.update');
        Route::delete('campaigns/{worksheet}/imports/{import}', [CockpitCampaignWorksheetImportController::class, 'discard'])
            ->middleware('throttle:12,1')
            ->name('x-change.cockpit.campaigns.imports.destroy');
        Route::get('accounts', CockpitAccountPageController::class)
            ->middleware('verified')
            ->name('x-change.cockpit.accounts.index');
        Route::post(
            'accounts/scenarios/funding-destinations',
            CockpitAccountScenarioController::class,
        )->middleware((array) config('x-change.cockpit.account_scenario.middleware', []))
            ->name('x-change.cockpit.accounts.scenarios.funding-destinations.store');
        Route::middleware((array) config('x-change.cockpit.account_mutation_middleware', []))->group(function (): void {
            Route::post('accounts/bank-accounts', [CockpitBankAccountController::class, 'store'])
                ->name('x-change.cockpit.accounts.bank-accounts.store');
            Route::patch('accounts/bank-accounts/{assignment}', [CockpitBankAccountController::class, 'update'])
                ->whereNumber('assignment')->name('x-change.cockpit.accounts.bank-accounts.update');
            Route::patch(
                'accounts/providers/{provider}/funding-destination',
                CockpitFundingDestinationController::class,
            )->whereIn('provider', ['netbank', 'paynamics'])
                ->name('x-change.cockpit.accounts.providers.funding-destination.update');
            Route::patch(
                'accounts/funding-qr-merchant-profile',
                CockpitFundingQrMerchantProfileController::class,
            )->name('x-change.cockpit.accounts.funding-qr-merchant-profile.update');
        });
        Route::get('funding', CockpitFundingPageController::class)->name('x-change.cockpit.funding.index');
        Route::post(
            'funding/liquidity-refreshes',
            CockpitFundingLiquidityRefreshController::class,
        )->middleware((array) config('x-change.funding.liquidity_refresh.middleware', []))
            ->name('x-change.cockpit.funding.liquidity-refreshes.store');
        Route::post(
            'funding/requests',
            CockpitFundingRequestController::class,
        )->middleware((array) config('x-change.funding.requests.create_middleware', []))
            ->name('x-change.cockpit.funding.requests.store');
        Route::post(
            'funding/requests/{fundingRequest:reference}/transfer-checks',
            CockpitFundingRequestTransferCheckController::class,
        )->middleware((array) config(
            'x-change.funding.requests.bank_transfer.check_middleware',
            ['throttle:6,1'],
        ))->name(
            'x-change.cockpit.funding.requests.transfer-checks.store',
        );
        Route::get(
            'funding/requests/{fundingRequest:reference}/evidence/{attachment}',
            CockpitFundingRequestEvidenceController::class,
        )->middleware((array) config('x-change.funding.requests.review_middleware', []))
            ->name('x-change.cockpit.funding.requests.evidence.show');
        Route::post(
            'funding/requests/{fundingRequest:reference}/reviews',
            CockpitFundingRequestReviewController::class,
        )->middleware((array) config('x-change.funding.requests.review_middleware', []))
            ->name('x-change.cockpit.funding.requests.reviews.store');
        Route::post(
            'funding/requests/{fundingRequest:reference}/approvals',
            CockpitFundingRequestApprovalController::class,
        )->middleware((array) config('x-change.funding.requests.approval_middleware', []))
            ->name('x-change.cockpit.funding.requests.approvals.store');
        Route::post(
            'funding/requests/{fundingRequest:reference}/pay-code-claims',
            CockpitReviewedFundingPayCodeClaimController::class,
        )->middleware((array) config('x-change.funding.requests.claim_middleware', []))
            ->name('x-change.cockpit.funding.requests.pay-code-claims.store');
        Route::post(
            'funding/pay-code-inspections',
            CockpitPayCodeFundingInspectionController::class,
        )->middleware((array) config('x-change.funding.pay_code_claims.inspect_middleware', []))
            ->name('x-change.cockpit.funding.pay-code-inspections.store');
        Route::post(
            'funding/pay-code-claims',
            CockpitPayCodeFundingClaimController::class,
        )->middleware((array) config('x-change.funding.pay_code_claims.claim_middleware', []))
            ->name('x-change.cockpit.funding.pay-code-claims.store');
        Route::post('funding/intents', CockpitFundingIntentController::class)->name('x-change.cockpit.funding.intents.store');
        Route::get(
            'funding/intents/{intent:reference}/instructions',
            CockpitFundingInstructionController::class,
        )->middleware((array) config('x-change.funding.instruction_access_middleware', []))
            ->name('x-change.cockpit.funding.intents.instructions.show');
        Route::post(
            'funding/intents/{intent:reference}/verification-checks',
            CockpitFundingVerificationCheckController::class,
        )->middleware((array) config('x-change.funding.manual_check_middleware', []))
            ->name('x-change.cockpit.funding.intents.verification-checks.store');
        Route::controller(CockpitNetbankStandingFundingAddressController::class)
            ->prefix('funding/standing-addresses/netbank')
            ->group(function (): void {
                Route::post('/', 'store')
                    ->middleware((array) config(
                        'x-change.funding.standing_addresses.instruction_middleware',
                        [],
                    ))
                    ->name('x-change.cockpit.funding.standing-addresses.netbank.store');
                Route::post('history-checks', 'history')
                    ->middleware((array) config(
                        'x-change.funding.standing_addresses.middleware',
                        [],
                    ))
                    ->name('x-change.cockpit.funding.standing-addresses.netbank.history-checks.store');
            });
        Route::post(
            'funding/standing-addresses/netbank/receipts/{receipt:reference}/approve',
            CockpitStandingFundingReceiptApprovalController::class,
        )->middleware((array) config('x-change.funding.standing_addresses.middleware', []))
            ->name('x-change.cockpit.funding.standing-addresses.netbank.receipts.approve');
        Route::post(
            'funding/scenarios/qrph',
            CockpitQrPhFundingSimulationController::class,
        )->middleware([
            ...(array) config('x-change.cockpit.qrph_funding_simulation.middleware', []),
            RequireVerifiedMobile::class,
        ])
            ->name('x-change.cockpit.funding.scenarios.qrph.store');
        Route::post(
            'funding/suspense/{case:reference}/reconciliation-requests',
            CockpitFundingReconciliationRequestController::class,
        )->name('x-change.cockpit.funding.suspense.reconciliation-requests.store');
        Route::post(
            'funding/reconciliations/{reconciliationRequest:reference}/approve',
            CockpitFundingReconciliationApprovalController::class,
        )->name('x-change.cockpit.funding.reconciliations.approve');
        Route::post(
            'funding/treasury/pricing-subsidy-corrections',
            CockpitTreasuryPricingSubsidyCorrectionController::class,
        )->name('x-change.cockpit.funding.treasury.pricing-subsidy-corrections.store');
        Route::post('quick-generate/diagnostics', CockpitIssuanceDiagnosticController::class)->middleware('throttle:12,1,issuance-diagnostics:')->name('x-change.cockpit.quick-generate.diagnostics');
        Route::get('quick-generate', CockpitQuickGeneratePageController::class)->name('x-change.cockpit.quick-generate');
        Route::post('quick-generate/interpret', CockpitQuickGenerateInterpretController::class)
            ->middleware('throttle:30,1,quick-generate-interpret:')
            ->name('x-change.cockpit.quick-generate.interpret');
        Route::post('quick-generate/funding-preflight', CockpitQuickGenerateFundingPreflightController::class)
            ->middleware('throttle:30,1,quick-generate-funding-preflight:')
            ->name('x-change.cockpit.quick-generate.funding-preflight');
        Route::post('display-sessions', [CockpitCampaignDisplaySessionController::class, 'store'])
            ->middleware('throttle:12,1,display-write:')->name('x-change.cockpit.display-sessions.store');
        Route::get('display-sessions/{displaySession:reference}', [CockpitCampaignDisplaySessionController::class, 'show'])
            ->middleware('throttle:30,1,display-read:')->name('x-change.cockpit.display-sessions.show');
        Route::post('display-sessions/{displaySession:reference}/end', [CockpitCampaignDisplaySessionController::class, 'end'])
            ->middleware('throttle:12,1,display-write:')->name('x-change.cockpit.display-sessions.end');
        Route::post('display-sessions/{displaySession:reference}/reset', [CockpitCampaignDisplaySessionController::class, 'reset'])
            ->middleware('throttle:12,1,display-write:')->name('x-change.cockpit.display-sessions.reset');
        Route::get(
            'instance-keepsakes/{reference}/download',
            CockpitInstanceKeepsakeDownloadShowController::class,
        )->where('reference', '[A-Za-z0-9][A-Za-z0-9._-]{5,95}')
            ->middleware('throttle:6,1')
            ->name('x-change.cockpit.instance-keepsakes.download.show');
        Route::post(
            'instance-keepsakes/{reference}/download',
            CockpitInstanceKeepsakeDownloadController::class,
        )->where('reference', '[A-Za-z0-9][A-Za-z0-9._-]{5,95}')
            ->middleware('throttle:3,1')
            ->name('x-change.cockpit.instance-keepsakes.download');
        Route::post('quick-generate', CockpitQuickGenerateMutationRouteShellController::class)->middleware(JournalIssuanceAttempt::class)->name('x-change.cockpit.quick-generate.store');
        Route::match(['GET', 'POST'], 'quick-generate/automatic-escrow/{operation}', CockpitAutomaticEscrowController::class)
            ->whereIn('operation', ['quote', 'issue', 'status', 'check'])->middleware('throttle:30,1,quick-generate-automatic-escrow:')
            ->name('x-change.cockpit.quick-generate.automatic-escrow');
        Route::match(['GET', 'POST'], 'quick-generate/sandbox-escrow', CockpitSandboxEscrowController::class)
            ->middleware('throttle:30,1,quick-generate-sandbox-escrow:')
            ->name('x-change.cockpit.quick-generate.sandbox-escrow');
        Route::post('quick-generate/sandbox-escrow/{reference}/check-escrow', CockpitSandboxEscrowController::class)
            ->where('reference', 'rsv-[a-f0-9]{32}')->middleware('throttle:6,1,quick-generate-sandbox-check:')
            ->name('x-change.cockpit.quick-generate.sandbox-escrow.check');
        Route::get('quick-generate/reserve-issuances', CockpitReserveIssuanceIndexController::class)
            ->middleware('throttle:60,1,quick-generate-reserve-index:')
            ->name('x-change.cockpit.quick-generate.reserve-issuances.index');
        Route::post('quick-generate/reserve-issuances/{reference}/recover', CockpitReserveIssuanceRecoveryController::class)
            ->middleware('throttle:6,1,quick-generate-reserve-recovery:')
            ->name('x-change.cockpit.quick-generate.reserve-issuances.recover');
        Route::post('quick-generate/reserve-issuances/{reference}/check-escrow', CockpitReserveEscrowCheckController::class)
            ->middleware('throttle:6,1,quick-generate-reserve-escrow:')
            ->name('x-change.cockpit.quick-generate.reserve-issuances.check-escrow');
        Route::get('quick-generate/reserve-issuances/{reference}', CockpitReserveIssuanceStatusController::class)
            ->middleware('throttle:60,1,quick-generate-reserve-status:')
            ->name('x-change.cockpit.quick-generate.reserve-issuances.show');
        Route::post('quick-generate/invoice-drafts', CockpitIssuerInvoiceDraftController::class)
            ->middleware('throttle:12,1')->name('x-change.cockpit.quick-generate.invoice-drafts.store');
        Route::get(
            'quick-generate/funding-orders/{order:reference}',
            [CockpitOnDemandIssuanceFundingOrderController::class, 'show'],
        )->middleware('throttle:60,1,quick-generate-funding-order-read:')
            ->name('x-change.cockpit.quick-generate.funding-orders.show');
        Route::post(
            'quick-generate/funding-orders/{order:reference}/acknowledge',
            [CockpitOnDemandIssuanceFundingOrderController::class, 'acknowledge'],
        )->middleware('throttle:6,1,quick-generate-funding-order-check:')
            ->name('x-change.cockpit.quick-generate.funding-orders.acknowledge');
        Route::post(
            'quick-generate/funding-orders/{order:reference}/verification',
            [CockpitOnDemandIssuanceFundingOrderController::class, 'verifyAutomatically'],
        )->middleware('throttle:15,1,quick-generate-funding-order-monitor:')
            ->name('x-change.cockpit.quick-generate.funding-orders.verification');
        Route::post(
            'quick-generate/funding-orders/{order:reference}/retry-issuance',
            [CockpitOnDemandIssuanceFundingOrderController::class, 'retryIssuance'],
        )->middleware('throttle:6,1,quick-generate-funding-order-retry:')
            ->name('x-change.cockpit.quick-generate.funding-orders.retry-issuance');
        Route::post(
            'quick-generate/funding-orders/{order:reference}/retry-funding-instructions',
            [CockpitOnDemandIssuanceFundingOrderController::class, 'retryFundingInstructions'],
        )->middleware('throttle:3,1,quick-generate-funding-order-retry:')
            ->name('x-change.cockpit.quick-generate.funding-orders.retry-funding-instructions');
        Route::delete(
            'quick-generate/funding-orders/{order:reference}',
            [CockpitOnDemandIssuanceFundingOrderController::class, 'cancel'],
        )->middleware('throttle:6,1,quick-generate-funding-order-cancel:')
            ->name('x-change.cockpit.quick-generate.funding-orders.cancel');
        Route::post(
            'quick-generate/claim-previews',
            CockpitQuickGenerateClaimPreviewController::class,
        )->middleware('throttle:6,1')->name('x-change.cockpit.quick-generate.claim-previews.store');
        Route::get(
            'quick-generate/claim-previews/{claimPreviewArtifact:reference}',
            CockpitQuickGenerateClaimPreviewShowController::class,
        )->name('x-change.cockpit.quick-generate.claim-previews.show');
        Route::get(
            'quick-generate/claim-previews/{claimPreviewArtifact:reference}/frames/{step}',
            CockpitQuickGenerateClaimPreviewFrameController::class,
        )->where('step', '[a-z0-9][a-z0-9-]*')
            ->name('x-change.cockpit.quick-generate.claim-previews.frames.show');
        Route::get(
            'quick-generate/claim-previews/{claimPreviewArtifact:reference}/steps/{step}',
            CockpitQuickGenerateClaimPreviewStepController::class,
        )->where('step', '[a-z0-9][a-z0-9-]*')
            ->name('x-change.cockpit.quick-generate.claim-previews.steps.show');
        Route::get(
            'quick-generate/claim-previews/{claimPreviewArtifact:reference}/exports/{format}',
            CockpitQuickGenerateClaimPreviewExportController::class,
        )->whereIn('format', ['pdf', 'html'])
            ->name('x-change.cockpit.quick-generate.claim-previews.exports.show');
        Route::post(
            'quick-generate/artwork-previews',
            CockpitRiderArtworkPreviewController::class,
        )->middleware((array) config(
            'x-change.cockpit.quick_generate.url_artwork.middleware',
            ['throttle:12,1'],
        ))->name('x-change.cockpit.quick-generate.artwork-previews.store');
        Route::post('pay-code-templates', CockpitPayCodeTemplateStoreController::class)
            ->middleware('throttle:20,1')
            ->name('x-change.cockpit.pay-code-templates.store');
        Route::patch(
            'pay-code-templates/{template:reference}',
            CockpitPayCodeTemplateUpdateController::class,
        )->middleware('throttle:20,1')
            ->name('x-change.cockpit.pay-code-templates.update');
        Route::post('rider-library', CockpitRiderLibraryStoreController::class)
            ->middleware('throttle:20,1')
            ->name('x-change.cockpit.rider-library.store');
        Route::patch(
            'rider-library/{riderLibraryEntry:reference}/pin',
            CockpitRiderLibraryPinController::class,
        )->middleware('throttle:30,1')
            ->name('x-change.cockpit.rider-library.pin');
        Route::delete(
            'rider-library/{riderLibraryEntry:reference}',
            CockpitRiderLibraryForgetController::class,
        )->middleware('throttle:20,1')
            ->name('x-change.cockpit.rider-library.forget');
        Route::get('diagnostics/runtime-profile', CockpitRuntimeProfilePageController::class)->name('x-change.cockpit.diagnostics.runtime-profile');
        Route::prefix('pay-codes')->group(function (): void {
            Route::get('/', CockpitPayCodeExplorerPageController::class)->name('x-change.cockpit.pay-codes.index');
            Route::post('{code}/documents/{attachment}/review', CockpitEnvelopeDocumentReviewController::class)
                ->whereNumber('attachment')->middleware('throttle:20,1,contribution-review:')->name('x-change.cockpit.documents.review');
            Route::post('{code}/contribution-invitations', [CockpitContributionInvitationController::class, 'store'])
                ->middleware('throttle:20,1,contribution-invite:')->name('x-change.cockpit.contribution-invitations.store');
            Route::delete('{code}/contribution-invitations/{invitation}', [CockpitContributionInvitationController::class, 'destroy'])
                ->whereNumber('invitation')->middleware('throttle:20,1,contribution-revoke:')->name('x-change.cockpit.contribution-invitations.destroy');
            Route::get('{code}/stamp/{size}/{sha256}.png', CockpitPayCodeStampController::class)
                ->whereIn('size', ['full', 'thumbnail'])
                ->where('sha256', '(?:[a-f0-9]{64}|current)')
                ->middleware('throttle:240,1')
                ->name('x-change.cockpit.pay-codes.stamp.show');
            Route::get('{code}/distribution', CockpitDistributionWorkspacePageController::class)->name('x-change.cockpit.pay-codes.distribution');
            Route::get(
                '{code}/evidence/{source}/{evidence}',
                CockpitPayCodeEvidenceController::class,
            )->whereIn('source', ['claim', 'input', 'envelope', 'kyc'])
                ->middleware('throttle:30,1')
                ->name('x-change.cockpit.pay-codes.evidence.show');
            Route::get(
                '{code}/engineering-preview',
                CockpitPayCodeEngineeringPreviewController::class,
            )->middleware('throttle:30,1')
                ->name('x-change.cockpit.pay-codes.engineering-preview.show');
            Route::post(
                '{code}/collection-attempts',
                CockpitPayCodeCollectionAttemptController::class,
            )->middleware('throttle:6,1')
                ->name('x-change.cockpit.pay-codes.collection-attempts.store');
            Route::post(
                '{code}/payment-attempts/{attempt:reference}/checks',
                CockpitPayCodePaymentAttemptCheckController::class,
            )->middleware((array) config('x-change.payment.attempts.public_check_middleware', []))
                ->name('x-change.cockpit.pay-codes.payment-attempts.checks.store');
            Route::get(
                '{code}/payment-attempts/{attempt:reference}/transactions',
                CockpitPayCodePaymentTransactionsController::class,
            )->middleware('throttle:30,1')
                ->name('x-change.cockpit.pay-codes.payment-transactions.index');
            Route::get('{code}/payment-recovery-reports', [CockpitPaymentRecoveryReportsController::class, 'index'])
                ->middleware('throttle:30,1')->name('x-change.cockpit.pay-codes.payment-recovery-reports.index');
            Route::post('{code}/payment-recovery-reports/{reference}/review', [CockpitPaymentRecoveryReportsController::class, 'review'])
                ->whereUlid('reference')->middleware('throttle:10,1')->name('x-change.cockpit.pay-codes.payment-recovery-reports.review');
            Route::get('{code}/value-flow-payouts', [CockpitValueFlowPayoutRecoveryController::class, 'index'])
                ->middleware('throttle:30,1')->name('x-change.cockpit.pay-codes.value-flow-payouts.index');
            Route::post('{code}/value-flow-payouts/check', [CockpitValueFlowPayoutRecoveryController::class, 'check'])
                ->middleware('throttle:5,1')->name('x-change.cockpit.pay-codes.value-flow-payouts.check');
            Route::post('{code}/value-flow-payouts/{payout}/retry', CockpitValueFlowPayoutRecoveryController::class)
                ->whereNumber('payout')->middleware('throttle:5,1')->name('x-change.cockpit.pay-codes.value-flow-payouts.retry');
            Route::post(
                '{code}/payout-corrections',
                CockpitPayCodePayoutCorrectionController::class,
            )->middleware('throttle:5,1')
                ->name('x-change.cockpit.pay-codes.payout-corrections.store');
            Route::post(
                '{code}/terminal-actions',
                CockpitPayCodeTerminalStateController::class,
            )->middleware('throttle:6,1')
                ->name('x-change.cockpit.pay-codes.terminal-actions.store');
            Route::get('{code}', CockpitVoucherDetailPageController::class)->name('x-change.cockpit.pay-codes.show');
        });
    });

    Route::prefix('pay-codes')->group(function (): void {
        Route::get('/', PayCodeIndexPageController::class)->name('x-change.pay-codes.index');
        Route::get('create', PayCodeCreatePageController::class)->name('x-change.pay-codes.create');
        Route::get('{code}/approval', ClaimApprovalPageController::class)->name('x-change.pay-codes.approval');
        Route::get('{code}', PayCodeShowPageController::class)->name('x-change.pay-codes.show');
    });

    Route::get('balances', BalancePageController::class)->name('x-change.balances.index');
    Route::get(
        'balances/reusable/{instrument}',
        StoredValueInstrumentPageController::class,
    )->whereUlid('instrument')->name('x-change.balances.reusable.show');
    Route::post('provider-wallets/paynamics', LinkPaynamicsWalletController::class)
        ->name('x-change.provider-wallets.paynamics.store');
});

Route::get('x/demo/policies/{outcome:reference}', DemonstrationPolicySummaryController::class)
    ->middleware(['web', 'signed', 'throttle:30,1'])
    ->name('x-change.demo-policy.show');

Route::prefix('x/collection-payment')->middleware(['web', 'signed', 'throttle:20,1'])->group(function (): void {
    Route::get('{payment}', [CollectionPaymentClaimController::class, 'show'])
        ->whereUlid('payment')->name('x-change.collection-payment-claim.show');
    Route::post('{payment}', [CollectionPaymentClaimController::class, 'store'])
        ->whereUlid('payment')->name('x-change.collection-payment-claim.store');
});

// Public claim routes (no auth required)
Route::prefix('x')->middleware(['web', ShareXChangeBranding::class, GuardPairedCampaignClaim::class])->group(function (): void {
    Route::get('contribute', ContributionPageController::class)
        ->name('x-change.contributions.show');
    Route::post('contributions/context', ContributionContextController::class)
        ->middleware('throttle:30,1,contribution-context:')->name('x-change.contributions.context');
    Route::post('contributions/password', VerifyContributionPasswordController::class)
        ->middleware('throttle:6,1,contribution-password:')
        ->name('x-change.contributions.password.verify');
    Route::post('contributions/documents', UploadInvitedDocumentController::class)
        ->middleware('throttle:12,1,contribution-upload:')->name('x-change.contributions.documents.store');
    Route::post('contributions/documents/{attachment}', ViewContributionDocumentController::class)
        ->whereNumber('attachment')
        ->middleware('throttle:30,1,contribution-view:')
        ->name('x-change.contributions.documents.show');
    Route::get('enroll/{reference}', [EnrollmentController::class, 'show'])
        ->whereUlid('reference')
        ->name('x-change.enrollment.show');
    Route::post('enroll/{reference}', [EnrollmentController::class, 'store'])
        ->whereUlid('reference')
        ->middleware('throttle:6,1')
        ->name('x-change.enrollment.store');
    Route::get('pay/{code}', PaymentPageController::class)
        ->middleware((array) config('x-change.payment.attempts.public_read_middleware', []))
        ->name('x-change.pay.show');
    Route::post('pay/{code}/recovery-reports', PaymentRecoveryReportController::class)
        ->middleware('throttle:5,10')->name('x-change.pay.recovery-reports.store');
    Route::post('pay/{code}/documents', UploadParticipantDocumentController::class)
        ->defaults('participant_role', 'payer')->middleware('throttle:12,1,participant-payer-upload:')->name('x-change.pay.documents.store');
    Route::get('pay/{code}/invoice/{attachment}', SharedInvoiceController::class)
        ->whereNumber('attachment')->middleware('throttle:30,1')->name('x-change.pay.invoice.show');
    Route::post('claim/{code}/documents', UploadParticipantDocumentController::class)
        ->defaults('participant_role', 'claimant')->middleware('throttle:12,1,participant-claimant-upload:')->name('x-change.claim.documents.store');
    Route::post('pay/{code}/attempts', PaymentAttemptController::class)
        ->middleware((array) config('x-change.payment.attempts.public_start_middleware', []))
        ->name('x-change.pay.attempts.store');
    Route::get(
        'pay/{code}/attempts/{attempt:reference}/qr',
        PaymentQrCodeDownloadController::class,
    )->middleware((array) config('x-change.payment.attempts.public_download_middleware', []))
        ->name('x-change.pay.attempts.qr.download');
    Route::post(
        'pay/{code}/attempts/{attempt:reference}/checks',
        PaymentVerificationCheckController::class,
    )->middleware((array) config('x-change.payment.attempts.public_check_middleware', []))
        ->name('x-change.pay.attempts.checks.store');
    Route::get('claim', ClaimStartController::class)->name('x-change.claim.start');
    Route::post('claim', ClaimStartController::class)->name('x-change.claim.start.submit');
    Route::get('o/{merchant_slug}/{endpoint_slug}', [LeadCampaignEndpointController::class, 'show'])
        ->where('merchant_slug', '[a-z0-9][a-z0-9-]{0,119}')
        ->where('endpoint_slug', '[a-z0-9][a-z0-9-]{0,119}')
        ->middleware((array) config('x-change.leads.public_view_middleware', ['throttle:x-change-leads-view']))
        ->name('x-change.leads.start');
    Route::post('o/{merchant_slug}/{endpoint_slug}', [LeadCampaignEndpointController::class, 'start'])
        ->where('merchant_slug', '[a-z0-9][a-z0-9-]{0,119}')
        ->where('endpoint_slug', '[a-z0-9][a-z0-9-]{0,119}')
        ->middleware((array) config('x-change.leads.public_start_middleware', ['throttle:x-change-leads-start']))
        ->name('x-change.leads.start.submit');
    Route::get('claim/{code}', ClaimPageController::class)
        ->middleware((array) config('x-change.claim.public_read_middleware', []))
        ->name('x-change.claim.show');
    Route::get('claim/{code}/settlement-review', [ClaimSettlementReviewController::class, 'show'])
        ->middleware('auth')->name('x-change.claim.settlement-review.show');
    Route::post('claim/{code}/settlement-review', [ClaimSettlementReviewController::class, 'store'])
        ->middleware('auth')->name('x-change.claim.settlement-review.store');
    Route::get('claim/{code}/authorization-required', ClaimAuthorizationRequiredController::class)
        ->middleware((array) config('x-change.claim.public_read_middleware', []))
        ->name('x-change.claim.authorization-required');
    Route::get('claim/{code}/experience', ClaimExperienceController::class)
        ->middleware((array) config('x-change.claim.public_read_middleware', []))
        ->name('x-change.claim.experience');
    Route::post('claim/{code}/flows', ClaimStartController::class)
        ->middleware((array) config('x-change.claim.public_start_middleware', []))
        ->name('x-change.claim.flows.store');
    Route::post('claim/{code}/complete', ClaimCompleteController::class)
        ->withoutMiddleware([VerifyCsrfToken::class])
        ->middleware((array) config('x-change.claim.public_callback_middleware', []))
        ->name('x-change.claim.complete');
    Route::post('claim/{code}/submit', ClaimSubmitController::class)
        ->middleware((array) config('x-change.claim.public_submit_middleware', []))
        ->name('x-change.claim.submit');
    Route::get('claim/{code}/success', ClaimSuccessPageController::class)->name('x-change.claim.success');
    Route::get('claim/{code}/redirect', ClaimRedirectController::class)->name('x-change.claim.redirect');
    Route::get('claim/{code}/approval', ClaimApprovalPageController::class)
        ->name('x-change.claim.approval');
    Route::post('claim/{code}/approval/otp', ClaimApprovalOtpController::class)
        ->name('x-change.claim.approval.otp');
});
