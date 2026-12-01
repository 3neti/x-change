import { defineConfig } from "vitest/config";
import vue from "@vitejs/plugin-vue";
import path from "node:path";

export default defineConfig({
  plugins: [vue()],
  resolve: {
    alias: {
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitIssuanceDiagnosticController": path.resolve(import.meta.dirname, "tests/frontend/stubs/issuance-diagnostic-route.ts"),
      "@/routes/x-change/cockpit/account-lifecycle": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/account-lifecycle-routes.ts",
      ),
      "@/routes/x-change/operations/recovery/treasury-payout": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/treasury-payout-review-route.ts",
      ),
      "@/routes/x-change/cockpit/pay-codes/value-flow-payouts": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/value-flow-payout-routes.ts",
      ),
      "@/routes/x-change/stamps": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/stamp-preview-route.ts",
      ),
      "@/routes/x-change/public-auto-generate/checkouts": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/public-checkout-draft-route.ts",
      ),
      "@/routes/x-change/cockpit/pay-codes/payment-attempts/checks": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/cockpit-payment-attempt-check-route.ts",
      ),
      "@/routes/x-change/checkout/refund": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/checkout-refund-route.ts",
      ),
      "@/routes/x-change/checkout": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/checkout-console-route.ts",
      ),
      "@/routes/x-change/cockpit/display-sessions": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/display-session-routes.ts",
      ),
      "@laravel/echo-vue": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/echo-vue.ts",
      ),
      "@/components/AppLogoIcon.vue": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/AppLogoIcon.ts",
      ),

      "@/components/ui/card": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/ui-card.ts",
      ),
      "@/components/ui/button": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/ui-button.ts",
      ),
      "@/components/ui/dialog": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/ui-dialog.ts",
      ),
      "@/components/ui/sidebar": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/ui-sidebar.ts",
      ),
      "@/components/ui/badge": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/ui-badge.ts",
      ),
      "@/components/ui/checkbox": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/ui-checkbox.ts",
      ),
      "@/components/ui/input": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/ui-input.ts",
      ),
      "@/components/ui/label": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/ui-label.ts",
      ),
      "@/components/ui/textarea": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/ui-textarea.ts",
      ),
      "@/components/ui/alert": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/ui-alert.ts",
      ),
      "@/components/ui/separator": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/ui-separator.ts",
      ),
      "@/components/ui/tabs": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/ui-tabs.ts",
      ),
      "@/components/ui/spinner": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/ui-spinner.ts",
      ),
      "@/components/ui/select": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/ui-select.ts",
      ),
      "@/components/financial/ValueFlowDestination.vue": path.resolve(
        import.meta.dirname,
        "resources/js/components/x-change-shared-financial/ValueFlowDestination.vue",
      ),
      "@/components/financial/BankEMISelect.vue": path.resolve(
        import.meta.dirname,
        "resources/js/components/x-change-shared-financial/BankEMISelect.vue",
      ),

      "@/components/x-rider/RiderCountdown.vue": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/RiderCountdown.ts",
      ),
      "@/components/x-rider/RiderStagePresenter.vue": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/RiderStagePresenter.ts",
      ),
      "@/components/x-rider/RiderRuntimeSequencer.vue": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/RiderRuntimeSequencer.ts",
      ),
      "@/components/x-rider/useRiderStagePhase": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/useRiderStagePhase.ts",
      ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitPayCodeExplorerPageController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/cockpit-pay-code-explorer-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitLeadCampaignScenarioRunnerController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/lead-campaign-scenario-runner-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitCommercialPayCodeScenarioRunnerController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/commercial-pay-code-scenario-runner-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitPublicAutoGenerateScenarioRunnerController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/public-auto-generate-scenario-runner-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitAuiDemonstrationPolicyOutcomeController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/aui-demonstration-policy-outcome-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitCampaignPolicyLifecyclePageController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/campaign-policy-lifecycle-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/StoredValueInstrumentPageController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/stored-value-instrument-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitPayCodeEngineeringPreviewController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/pay-code-engineering-preview-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitPayCodePayoutCorrectionController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/pay-code-payout-correction-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitPayCodeTerminalStateController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/pay-code-terminal-state-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitPayCodeTemplateStoreController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/pay-code-template-store-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitPayCodeTemplateUpdateController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/pay-code-template-update-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitRiderLibraryStoreController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/rider-library-store-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitRiderLibraryPinController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/rider-library-pin-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitRiderLibraryForgetController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/rider-library-forget-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitRiderArtworkPreviewController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/rider-artwork-preview-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/PayCode/EstimatePayCodeController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/estimate-pay-code-route.ts",
        ),
      "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitQuickGenerateFundingPreflightController":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/cockpit-quick-generate-funding-preflight-route.ts",
        ),
      "@/routes/x-change/cockpit/funding/intents/instructions": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/funding-instruction-route.ts",
      ),
      "@/routes/x-change/cockpit/commercial/offerings/approvals": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/commercial-offering-approval-route.ts",
      ),
      "@/routes/x-change/cockpit/commercial/offerings/activations":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/commercial-offering-activation-route.ts",
        ),
      "@/routes/x-change/cockpit/commercial/offerings": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/commercial-offering-route.ts",
      ),
      "@/routes/x-change/cockpit/commercial/partner_revisions/approvals":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/commercial-operation-route.ts",
        ),
      "@/routes/x-change/cockpit/commercial/partner_destination_revisions/approvals":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/commercial-operation-route.ts",
        ),
      "@/routes/x-change/cockpit/commercial/partners/destinations":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/commercial-operation-route.ts",
        ),
      "@/routes/x-change/cockpit/commercial/partners": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/commercial-operation-route.ts",
      ),
      "@/routes/x-change/cockpit/commercial/provider_cost_batches":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/commercial-operation-route.ts",
        ),
      "@/routes/x-change/cockpit/commercial/commission_payout_batches/approvals":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/commercial-operation-route.ts",
        ),
      "@/routes/x-change/cockpit/commercial/commission_payout_batches/submissions":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/commercial-operation-route.ts",
        ),
      "@/routes/x-change/cockpit/commercial/commission_payout_batches/reconciliations":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/commercial-operation-route.ts",
        ),
      "@/routes/x-change/cockpit/commercial/commission_payout_batches/retries":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/commercial-operation-route.ts",
        ),
      "@/routes/x-change/cockpit/commercial/commission_payout_batches":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/commercial-operation-route.ts",
        ),
      "@/routes/x-change/cockpit/funding/intents/verification-checks":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/funding-verification-check-route.ts",
        ),
      "@/routes/x-change/cockpit/funding/intents": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/funding-intent-route.ts",
      ),
      "@/routes/x-change/cockpit/funding/liquidity-refreshes": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/funding-liquidity-refresh-route.ts",
      ),
      "@/routes/x-change/cockpit/funding/requests/approvals": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/funding-request-approval-route.ts",
      ),
      "@/routes/x-change/cockpit/funding/requests/reviews": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/funding-request-review-route.ts",
      ),
      "@/routes/x-change/cockpit/funding/requests/pay-code-claims":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/reviewed-funding-pay-code-claim-route.ts",
        ),
      "@/routes/x-change/cockpit/funding/requests/transfer-checks":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/funding-transfer-check-route.ts",
        ),
      "@/routes/x-change/cockpit/funding/requests": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/funding-request-route.ts",
      ),
      "@/routes/x-change/cockpit/funding/pay-code-inspections": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/pay-code-funding-inspection-route.ts",
      ),
      "@/routes/x-change/cockpit/funding/pay-code-claims": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/pay-code-funding-claim-route.ts",
      ),
      "@/routes/x-change/cockpit/funding/standing-addresses/netbank/history-checks":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/netbank-standing-funding-history-route.ts",
        ),
      "@/routes/x-change/cockpit/funding/standing-addresses/netbank/receipts":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/netbank-standing-funding-receipt-routes.ts",
        ),
      "@/routes/x-change/cockpit/funding/standing-addresses/netbank":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/netbank-standing-funding-address-route.ts",
        ),
      "@/routes/x-change/cockpit/funding/scenarios/qrph": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/qrph-funding-simulation-route.ts",
      ),
      "@/routes/x-change/cockpit/funding/reconciliations": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/funding-reconciliation-routes.ts",
      ),
      "@/routes/x-change/cockpit/funding/suspense/reconciliation-requests":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/funding-reconciliation-request-route.ts",
        ),
      "@/routes/x-change/cockpit/funding": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/funding-index-route.ts",
      ),
      "@/routes/x-change/cockpit/campaigns/intakes": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/campaign-intake-route.ts",
      ),
      "@/routes/x-change/cockpit/campaigns/authorizations": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/campaign-authorization-route.ts",
      ),
      "@/routes/x-change/cockpit/campaigns/voucher-blueprint": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/campaign-voucher-blueprint-route.ts",
      ),
      "@/routes/x-change/cockpit/campaigns": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/campaign-worksheet-route.ts",
      ),
      "@/routes/x-change/cockpit/pay-codes/payment-recovery-reports":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/cockpit-payment-recovery-report-route.ts",
        ),
      "@/routes/x-change/cockpit/pay-codes": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/pay-code-detail-route.ts",
      ),
      "@/routes/x-change/claim/flows": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/claim-flow-route.ts",
      ),
      "@/routes/x-change/claim/settlement-review": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/claim-settlement-review-route.ts",
      ),
      "@/routes/x-change/pay/attempts/checks": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/payment-verification-check-route.ts",
      ),
      "@/routes/x-change/pay/recovery-reports": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/payment-recovery-report-route.ts",
      ),
      "@/routes/x-change/pay/attempts/qr": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/payment-qr-download-route.ts",
      ),
      "@/routes/x-change/pay/attempts": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/payment-attempt-route.ts",
      ),
      "@/routes/x-change/cockpit/accounts/providers/funding-destination":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/funding-destination-route.ts",
        ),
      "@/routes/x-change/cockpit/accounts/bank-accounts": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/bank-account-routes.ts",
      ),
      "@/routes/x-change/cockpit/accounts/funding-qr-merchant-profile":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/funding-qr-merchant-profile-route.ts",
        ),
      "@/routes/x-change/cockpit/accounts/scenarios/funding-destinations":
        path.resolve(
          import.meta.dirname,
          "tests/frontend/stubs/account-scenario-route.ts",
        ),
      "@/routes/x-change/cockpit/accounts": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/accounts-route.ts",
      ),
      "@/routes/x-change/cockpit": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/cockpit-route.ts",
      ),
      "@/routes/x-change/onboarding/mobile-verification": path.resolve(
        import.meta.dirname,
        "tests/frontend/stubs/mobile-verification-routes.ts",
      ),

      "@": path.resolve(import.meta.dirname, "resources/js"),
    },
  },
  test: {
    environment: "jsdom",
    globals: true,
    include: ["tests/frontend/**/*.test.ts"],
    exclude: ["vendor/**", "node_modules/**"],
  },
});
