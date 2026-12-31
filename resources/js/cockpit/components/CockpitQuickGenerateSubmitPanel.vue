<script setup lang="ts">
import { inject } from "vue";
import { balanceVisibilityKey } from "../balanceVisibility";
import CockpitIssuanceDiagnosticController from '@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitIssuanceDiagnosticController';
import { issuanceFailure, riderUrlError, urlEvidence, type IssuanceFieldError, type RiderUrlPolicy } from '../issuanceErrors';
import type { PayCodeStampPreviewState } from "../payCodeStampPreview";
import CockpitAutomaticEscrowIssue from './CockpitAutomaticEscrowIssue.vue';
import CockpitStampDesigner from './CockpitStampDesigner.vue';
import CockpitDocumentEditor from './CockpitDocumentEditor.vue';
import CockpitRiderEditor from './CockpitRiderEditor.vue';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { defaultStampPresentation, changeStampPresentation } from '../stampQrPresentation';
import type { StampDesignOption, StampPresentation, StampOptions } from '../stampQrPresentation';
import CockpitPayCodeTemplateStoreController from "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitPayCodeTemplateStoreController";
import CockpitPayCodeTemplateUpdateController from "@/actions/LBHurtado/XChange/Http/Controllers/Web/Cockpit/CockpitPayCodeTemplateUpdateController";
import { store as savePublicCheckoutDraft } from "@/routes/x-change/public-auto-generate/checkouts";
import type { RequestPayload } from "@inertiajs/core";
import { Link, router, usePage } from "@inertiajs/vue3";
import type {
  XChangePayCodeQrArtifacts,
  XChangeQrArtifactData,
  XChangeQrArtifactKind,
} from "@/components/x-change/qrArtifacts";
import {
  Check,
  ChevronDown,
  Clock3,
  FilePlus2,
  LayoutTemplate,
  Link2,
  LoaderCircle,
  MessageSquareText,
  Palette,
  Pencil,
  RotateCcw,
  Save,
  Sparkles,
  TicketCheck,
  Type,
  X,
} from "lucide-vue-next";
import {
  computed,
  nextTick,
  onBeforeMount,
  onMounted,
  ref,
  watch,
} from "vue";
import type {
  CockpitQuickGenerateCampaignAttribution,
  CockpitQuickGenerateCampaignContext,
  CockpitClaimExperiencePreviewManifest,
  CockpitCollectionDestination,
  CockpitInstructionCapabilityReadiness,
  CockpitInstructionCapabilityReadinessMap,
  CockpitQuickGenerateClaimPreviewContract,
  CockpitQuickGenerateDraftContract,
  CockpitQuickGenerateFeedbackDefaults,
  CockpitQuickGenerateLastInstructions,
  CockpitQuickGenerateMutationContract,
  CockpitOnDemandIssuanceFundingProjection,
  CockpitQuickGeneratePostIssuanceNavigation,
  CockpitQuickGeneratePostIssuanceNavigationItem,
  CockpitQuickGenerateRuntimeActivity,
  CockpitQuickGenerateRuntimeDraft,
  CockpitQuickGenerateRuntimeFundingPreflight,
  CockpitQuickGenerateRuntimePricingPreflight,
  CockpitQuickGenerateTemplate,
  CockpitRiderLibraryEntry,
  CockpitSavedPayCodeTemplate,
  CockpitSettlementRailCapabilities,
  CockpitSettlementRailCapability,
} from "../types";
import { usePayCodeCostEstimate } from "../../composables/usePayCodeCostEstimate";
import { useIssuanceFundingPreflight } from "../../composables/useIssuanceFundingPreflight";
import { useTheme } from "../../composables/useTheme";
import type { PayCodeCostEstimate } from "../../composables/usePayCodeCostEstimate";
import { useRiderUrlArtworkPreview } from "../composables/useRiderUrlArtworkPreview";
import {
  buildRiderStampPreviewDocument,
  buildRiderSplashContent,
  buildSandboxedPreviewDocument,
  firstRiderArtworkImageUrl,
  resolveRiderStampPreview,
} from "../riderStampPreview";
import type {
  RiderStampArtworkSource,
  RiderStampArtworkTreatment,
  RiderStampClaimMarker,
  RiderStampClaimMarkerPosition,
  RiderStampCopySource,
  RiderStampFit,
  RiderStampPosition,
  RiderStampPreview,
  RiderStampTheme,
} from "../riderStampPreview";
import type { RiderContentFormat } from "../riderContent";
import { classifyCockpitPayee, type CockpitPayeeKind } from "../payeePolicy";
import {
  type FeedbackChannel,
  type FeedbackDestinations,
  normalizePhilippineFeedbackMobile,
} from "../feedbackDestinations";
import { resolvePayCodeIndicator } from "../payCodeIndicators";
import CockpitAmountPicker from "./CockpitAmountPicker.vue";
import CockpitClaimExperiencePreview from "./CockpitClaimExperiencePreview.vue";
import CockpitClaimRequirementsControl from "./CockpitClaimRequirementsControl.vue";
import type {
  CockpitClaimRequirementCategory,
  CockpitClaimRequirementOption,
  CockpitClaimRequirementPreset,
} from "./CockpitClaimRequirementsControl.vue";
import CockpitFeedbackDestinationInput from "./CockpitFeedbackDestinationInput.vue";
import CockpitFieldHelp from "./CockpitFieldHelp.vue";
import CockpitIssuedPayCodeDialog from "./CockpitIssuedPayCodeDialog.vue";
import CockpitOnDemandIssuanceFundingDialog from "./CockpitOnDemandIssuanceFundingDialog.vue";
import { useIssuanceProgress } from "../composables/useIssuanceProgress";
import CockpitIssuanceProgressCard from "./CockpitIssuanceProgressCard.vue";
import { useClipboard } from "@/composables/useClipboard";
import CockpitManualCopyButton from "./CockpitManualCopyButton.vue";
import CockpitPayCodeCanvas from "./CockpitPayCodeCanvas.vue";
import CockpitPhoneInput from "./CockpitPhoneInput.vue";
import CockpitRiderArtworkInspector from "./CockpitRiderArtworkInspector.vue";
import CockpitRiderArtworkThumbnail from "./CockpitRiderArtworkThumbnail.vue";
import CockpitRiderEditorDisclosure from "./CockpitRiderEditorDisclosure.vue";
import CockpitRiderMessageEditor from "./CockpitRiderMessageEditor.vue";
import CockpitRiderLibrary from "./CockpitRiderLibrary.vue";
import CockpitRiderPreviewFrame from "./CockpitRiderPreviewFrame.vue";
import CockpitQuickGenerateSurfaceSwitch from "./CockpitQuickGenerateSurfaceSwitch.vue";
import type { CockpitQuickGenerateSurface } from "./CockpitQuickGenerateSurfaceSwitch.vue";
import type { CockpitScheduledPortion } from "./CockpitScheduledPortionsEditor.vue";
import ValueFlowDestination from "@/components/financial/ValueFlowDestination.vue";
import { BANKS } from "@/data/banks";
import { isValidValueFlowDestination } from "../valueFlowValidation";
import CockpitOrderFlowSummary from "./CockpitOrderFlowSummary.vue";
import CockpitValueUseControl from "./CockpitValueUseControl.vue";
import type { CockpitValueUseMode } from "./CockpitValueUseControl.vue";

import { useReserveIssuanceProgress, type ReserveIssuance, type ReserveIssuedVoucher } from "../composables/useReserveIssuanceProgress";

const props = withDefaults(
  defineProps<{
    clientFundsMinor?: number | null;
    collectionDestination?: CockpitCollectionDestination | null;
    mutationContract?: CockpitQuickGenerateMutationContract;
    invoiceDraftUrl?: string | null;
    claimPreviewContract?: CockpitQuickGenerateClaimPreviewContract;
    draftContract?: CockpitQuickGenerateDraftContract;
    campaignContext?: CockpitQuickGenerateCampaignContext;
    applicationJourney?: { key: string; label: string; kind: string } | null;
    feedbackDefaults?: CockpitQuickGenerateFeedbackDefaults;
    v2EventCatalog?: Record<string, { label: string; stage: string; workflows: string[]; requires_destination?: boolean }>;
    onboardingOtpRequired?: boolean;
    onboardingPreset?: boolean;
    issuanceSurface?: CockpitQuickGenerateSurface;
    startupMode?: "blank" | "repeat_last";
    lastInstructions?: CockpitQuickGenerateLastInstructions | null;
    savedTemplates?: CockpitSavedPayCodeTemplate[];
    riderLibrary?: CockpitRiderLibraryEntry[];
    instructionCapabilities?: CockpitInstructionCapabilityReadinessMap;
    settlementRailCapabilities?: CockpitSettlementRailCapabilities;
    activeOnDemandFundingOrder?: CockpitOnDemandIssuanceFundingProjection | null;
    automaticEscrowUrl?: string | null;
    sandboxEscrowUrl?: string | null;
    reserveIssuanceIndexUrl?: string | null;
    onDemandIssuancePolicy?: {
      enabled: boolean;
      basis: "full_amount" | "shortfall";
    };
    publicMode?: boolean;
    publicPrefill?: {
      amount: string;
      currency: string;
    } | null;
    checkoutDraft?: {
      reference: string;
      guest_token: string;
      instructions: Record<string, unknown> | null;
    } | null;
    publicAccountUrl?: string | null;
    turnstile?: { enabled: boolean; site_key: string | null };
    turnstileToken?: string;
    showEngineeringPreview?: boolean;
    showWorkspaceSwitcher?: boolean;
    allowTemplateManagement?: boolean;
    composerView?: "prompt" | "standard";
    promptComposerEndpoint?: string;
    availableSurfaces?: CockpitQuickGenerateSurface[];
    templates: CockpitQuickGenerateTemplate[];
  }>(),
  {
    onboardingOtpRequired: true,
    onboardingPreset: false,
    issuanceSurface: "composer",
    startupMode: "blank",
    instructionCapabilities: () => ({}),
    riderLibrary: () => [],
    publicMode: false,
    publicAccountUrl: null,
    showEngineeringPreview: true,
    showWorkspaceSwitcher: true,
    allowTemplateManagement: true,
    composerView: "standard",
    availableSurfaces: () => ["composer", "llm", "pos", "qr"],
  },
);

const { currentTheme } = useTheme();

const specializedJourney = computed(() => {
  const key = props.applicationJourney?.key;
  return key === 'loan_disbursement' || key === 'exchange_payout' ||
    key === 'send_local_remittance' || key === 'send_offshore_remittance'
    ? key
    : null;
});
const journeyReference = ref('');
const journeyOriginCountry = ref('');
const journeySourceCurrency = ref('');
const journeySourceAmount = ref('');
const specializedJourneyReady = computed(() => {
  if (specializedJourney.value === null) return true;
  if (journeyReference.value.trim() === '') return false;
  if (specializedJourney.value === 'send_offshore_remittance' && journeyOriginCountry.value.trim() === '') return false;
  if (specializedJourney.value === 'exchange_payout' &&
      (!/^[A-Z]{3}$/.test(journeySourceCurrency.value.trim().toUpperCase()) ||
        !Number.isFinite(Number(journeySourceAmount.value)) || Number(journeySourceAmount.value) <= 0)) return false;
  return true;
});

function capabilityReadiness(
  key: string,
): CockpitInstructionCapabilityReadiness | null {
  return props.instructionCapabilities[key] ?? null;
}

function capabilityUnavailable(key: string): boolean {
  return capabilityReadiness(key)?.issuance_allowed === false;
}

function capabilitySelectionDisabled(key: string, selected: boolean): boolean {
  return processing.value || (capabilityUnavailable(key) && !selected);
}

function capabilityReason(key: string, fallback: string): string {
  return capabilityReadiness(key)?.reason ?? fallback;
}

function inputFieldCapability(field: string): string | null {
  return ["location", "kyc", "otp", "selfie", "signature"].includes(field)
    ? field
    : null;
}

function claimRequirementCategory(
  field: string,
): CockpitClaimRequirementCategory {
  if (["selfie", "signature", "location", "documents"].includes(field)) {
    return "evidence";
  }

  if (["kyc", "otp"].includes(field)) {
    return "verification";
  }

  return "details";
}

const emit = defineEmits<{
  "update:issuanceSurface": [value: CockpitQuickGenerateSurface];
  submitStart: [payload: Record<string, unknown>];
  submitSuccess: [response: Record<string, unknown>];
  submitError: [error: Record<string, unknown>];
  resetTurnstile: [];
  costPreviewClosed: [];
  fundingFlowClosed: [];
  stampPreview: [value: PayCodeStampPreviewState];
  reviewIssue: [];
}>();

type VoucherInputFieldOption = {
  value: string;
  label: string;
  helper: string;
};

type CashTypeOption = {
  value: string;
  label: string;
  helper: string;
};

const voucherTypeOptions = [
  { value: "redeemable", label: "Disburse", compactLabel: "Send" },
  { value: "payable", label: "Collect" },
  { value: "settlement", label: "Settle" },
] as const;

type MandateOption = {
  value: string;
  label: string;
  helper: string;
};

type RiderUrlPreset = {
  value: string;
  label: string;
  url: string;
  helper: string;
};

type RiderArtworkSourceOption = {
  value: RiderStampArtworkSource;
  label: string;
  imageUrl: string | null;
  title: string;
  description: string;
  resolving: boolean;
};

type SliceMode = "whole" | "fixed" | "open" | "named";
type ClaimOutcomeMode = "provider_disbursement" | "account_funding";
type RiderDesignEditor = "appearance" | "message" | "link" | "splash";

type NamedClaimSlice = CockpitScheduledPortion;

type NormalizedNamedClaimSlice = {
  id: string;
  amount: number;
  description: string;
  tag: string | null;
  claim_on: string | null;
  claim_by: string | null;
};

type EffectiveExpiry = {
  source: string;
  label: string;
  payload: Record<string, string>;
};

const wholeSliceDescription = "Whole Amount";
const openSliceDescription = "Open Slice";
const issuerDefaultMinimumWithdrawal = 25;
const providerMinimumWithdrawalByCurrency: Record<
  string,
  Record<string, number>
> = {
  netbank: { PHP: 5 },
  paynamics: { PHP: 50 },
};

type QuickGenerateTemplateDefaults = {
  amount: string;
  currency: string;
  count: string;
  payee: string;
  purpose: string;
  inputFields: string[];
  expiryPreset: "none" | "P12H" | "P1D" | "P3D" | "P7D" | "custom";
  requireMobileValidation: boolean;
  requirePayableValidation: boolean;
  requireCountryValidation: boolean;
  verificationKyc: boolean;
  verificationOtp: boolean;
  verificationSelfie: boolean;
  feedbackMobile: string;
  feedbackEmail: string;
  feedbackWebhook: string;
  riderUrl: string;
  riderSplash: string;
  riderSplashTimeout: string;
  sliceMode: SliceMode;
  maxSlices: string;
  minWithdrawal: string;
  provider: string;
  voucherType: "redeemable" | "payable" | "settlement";
  targetAmount: string;
  includeExecutionInstruction: boolean;
  executionDriver: string;
  claimOutcome: ClaimOutcomeMode;
  onboarding?: boolean;
};

const voucherInputFieldOptions: VoucherInputFieldOption[] = [
  {
    value: "documents",
    label: "Documents",
    helper: "Ask the recipient to upload documents.",
  },
  {
    value: "signature",
    label: "Signature",
    helper: "Require the recipient to provide a signature.",
  },
  {
    value: "selfie",
    label: "Selfie Photo",
    helper: "Require the recipient to provide a selfie.",
  },
  {
    value: "location",
    label: "Location",
    helper: "Record the recipient’s location during the claim.",
  },
  {
    value: "otp",
    label: "OTP",
    helper: "Require a one-time passcode.",
  },
  {
    value: "kyc",
    label: "KYC",
    helper: "Require identity verification.",
  },
  {
    value: "reference_code",
    label: "Reference Code",
    helper: "Require a branch or external reference.",
  },
  {
    value: "name",
    label: "Full Name",
    helper: "Collect the recipient’s legal or display name.",
  },
  {
    value: "address",
    label: "Address",
    helper: "Collect the recipient’s address.",
  },
  {
    value: "birth_date",
    label: "Birthdate",
    helper: "Collect the recipient’s birth date.",
  },
  {
    value: "gross_monthly_income",
    label: "Gross Monthly Income",
    helper: "Collect monthly income when required.",
  },
  {
    value: "mobile",
    label: "Mobile Number",
    helper: "Collect the recipient’s Philippine mobile number.",
  },
  {
    value: "email",
    label: "Email Address",
    helper: "Collect the recipient’s email address.",
  },
];

const voucherInputFieldPayloadOrder = [
  "mobile",
  "email",
  "reference_code",
  "signature",
  "kyc",
  "name",
  "address",
  "birth_date",
  "gross_monthly_income",
  "location",
  "otp",
  "selfie",
  "documents",
];

const cashTypeOptions: CashTypeOption[] = [
  {
    value: "default",
    label: "Default",
    helper: "Use the standard Pay Code behavior.",
  },
  {
    value: "cash",
    label: "Cash",
    helper: "Create a standard claimable cash Pay Code.",
  },
  {
    value: "disbursement",
    label: "Disbursement",
    helper: "Create a payout for a known recipient or route.",
  },
  {
    value: "claimable_cash",
    label: "Claimable Cash",
    helper: "Require a claim before value is released.",
  },
  {
    value: "settlement_cash",
    label: "Settlement Cash",
    helper: "Use the Pay Code for a settlement flow.",
  },
  {
    value: "custom",
    label: "Custom",
    helper: "Use a purpose defined by an approved integration.",
  },
];

const mandateOptions: MandateOption[] = [
  {
    value: "branch-release",
    label: "Branch Release",
    helper: "Require release by an operator or branch counter.",
  },
  {
    value: "counter-check",
    label: "Counter Check",
    helper: "Require counter staff to verify the Pay Code.",
  },
  {
    value: "kyc-required",
    label: "KYC Required",
    helper: "Require identity verification before completion.",
  },
  {
    value: "otp-required",
    label: "OTP Required",
    helper: "Require one-time passcode verification.",
  },
  {
    value: "manual-review",
    label: "Manual Review",
    helper: "Require a human review before completion.",
  },
  {
    value: "recipient-match",
    label: "Recipient Match",
    helper: "Require claim details to match the intended recipient.",
  },
  {
    value: "settlement-readiness",
    label: "Settlement Readiness",
    helper: "Require settlement readiness before completion.",
  },
];

const riderUrlPresets: RiderUrlPreset[] = [
  {
    value: "",
    label: "None",
    url: "",
    helper: "Do not show an action link.",
  },
  {
    value: "branch-instructions",
    label: "Branch Instructions",
    url: "https://example.com/branch-instructions",
    helper: "Send the recipient to branch or release instructions.",
  },
  {
    value: "promo-page",
    label: "Promotion Page",
    url: "https://example.com/promo",
    helper: "Send the recipient to a promotion or campaign page.",
  },
  {
    value: "support-page",
    label: "Help Page",
    url: "https://example.com/support",
    helper: "Send the recipient to support instructions.",
  },
  {
    value: "kyc-instructions",
    label: "KYC Instructions",
    url: "https://example.com/kyc-instructions",
    helper: "Send the recipient to identity verification instructions.",
  },
  {
    value: "remittance-status",
    label: "Remittance Status",
    url: "https://example.com/remittance-status",
    helper: "Send the recipient to a remittance status page.",
  },
  {
    value: "custom",
    label: "Custom URL",
    url: "",
    helper: "Type a custom destination URL below.",
  },
];

const quickGenerateTemplateDefaults: Record<
  string,
  QuickGenerateTemplateDefaults
> = {
  "blank-pay-code": {
    amount: "",
    currency: "PHP",
    count: "1",
    payee: "",
    purpose: "",
    inputFields: [],
    expiryPreset: "none",
    requireMobileValidation: false,
    requirePayableValidation: false,
    requireCountryValidation: false,
    verificationKyc: false,
    verificationOtp: false,
    verificationSelfie: false,
    feedbackMobile: "",
    feedbackEmail: "",
    feedbackWebhook: "",
    riderUrl: "",
    riderSplash: "",
    riderSplashTimeout: "3",
    sliceMode: "whole",
    maxSlices: "1",
    minWithdrawal: "25",
    provider: "netbank",
    voucherType: "redeemable",
    targetAmount: "",
    includeExecutionInstruction: false,
    executionDriver: "default",
    claimOutcome: "provider_disbursement",
    onboarding: false,
  },
  "money-changer": {
    amount: "25",
    currency: "PHP",
    count: "1",
    payee: "CASH",
    purpose: "Branch counter cash-out",
    inputFields: ["reference_code"],
    expiryPreset: "P1D",
    requireMobileValidation: false,
    requirePayableValidation: false,
    requireCountryValidation: true,
    verificationKyc: false,
    verificationOtp: false,
    verificationSelfie: false,
    feedbackMobile: "",
    feedbackEmail: "",
    feedbackWebhook: "",
    riderUrl: "",
    riderSplash: "Present this Pay Code at the counter.",
    riderSplashTimeout: "3",
    sliceMode: "whole",
    maxSlices: "1",
    minWithdrawal: "25",
    provider: "netbank",
    voucherType: "redeemable",
    targetAmount: "",
    includeExecutionInstruction: false,
    executionDriver: "default",
    claimOutcome: "provider_disbursement",
    onboarding: false,
  },
  "ofw-remittance": {
    amount: "500",
    currency: "PHP",
    count: "1",
    payee: "09170000000",
    purpose: "OFW remittance payout",
    inputFields: ["mobile", "name", "reference_code"],
    expiryPreset: "P3D",
    requireMobileValidation: true,
    requirePayableValidation: false,
    requireCountryValidation: true,
    verificationKyc: true,
    verificationOtp: true,
    verificationSelfie: false,
    feedbackMobile: "",
    feedbackEmail: "",
    feedbackWebhook: "",
    riderUrl: "",
    riderSplash: "Your remittance Pay Code is ready.",
    riderSplashTimeout: "5",
    sliceMode: "whole",
    maxSlices: "1",
    minWithdrawal: "25",
    provider: "paynamics",
    voucherType: "redeemable",
    targetAmount: "",
    includeExecutionInstruction: false,
    executionDriver: "default",
    claimOutcome: "provider_disbursement",
    onboarding: false,
  },
  "settlement-envelope": {
    amount: "1000",
    currency: "PHP",
    count: "1",
    payee: "CASH",
    purpose: "Settlement envelope readiness check",
    inputFields: ["name", "signature", "kyc"],
    expiryPreset: "P7D",
    requireMobileValidation: false,
    requirePayableValidation: false,
    requireCountryValidation: true,
    verificationKyc: true,
    verificationOtp: false,
    verificationSelfie: true,
    feedbackMobile: "",
    feedbackEmail: "",
    feedbackWebhook: "",
    riderUrl: "",
    riderSplash: "Settlement envelope requires readiness approval.",
    riderSplashTimeout: "5",
    sliceMode: "open",
    maxSlices: "3",
    minWithdrawal: "100",
    provider: "manual",
    voucherType: "settlement",
    targetAmount: "1000",
    includeExecutionInstruction: true,
    executionDriver: "settlement_envelope",
    claimOutcome: "provider_disbursement",
    onboarding: false,
  },
};

quickGenerateTemplateDefaults.loan = {
  ...quickGenerateTemplateDefaults['blank-pay-code'],
  voucherType: 'settlement',
  includeExecutionInstruction: true,
};

const selectedTemplate = ref(
  stringValue(props.campaignContext?.draft?.template_key) ??
    stringValue(props.draftContract?.template_key) ??
    props.templates[0]?.key ??
    "money-changer",
);
const amount = ref(
  stringValue(props.campaignContext?.draft?.amount) ??
    stringValue(props.draftContract?.amount) ??
    "25",
);
const currency = ref(
  stringValue(props.campaignContext?.draft?.currency) ??
    stringValue(props.draftContract?.currency) ??
    "PHP",
);
const recipientReference = ref(
  stringValue(props.campaignContext?.draft?.recipient_reference) ??
    stringValue(props.draftContract?.recipient_reference) ??
    "",
);
const payeeInputFocused = ref(false);
const payeePolicy = computed(() =>
  classifyCockpitPayee(recipientReference.value),
);
const normalizedPayee = computed<string>(
  () => payeePolicy.value.normalizedValue ?? "",
);
const payeeType = computed<"anyone" | Exclude<CockpitPayeeKind, "open">>(() =>
  payeePolicy.value.kind === "open" ? "anyone" : payeePolicy.value.kind,
);
const payeeRequiresMobile = computed<boolean>(
  () => payeePolicy.value.kind === "mobile",
);
const payeeRequiresEmail = computed<boolean>(
  () => payeePolicy.value.kind === "email",
);
const payeeRequiresVendor = computed<boolean>(
  () => payeePolicy.value.kind === "vendor",
);
const payeeRequiresSecret = computed<boolean>(
  () => payeePolicy.value.kind === "secret",
);
const payeeDisplayReference = computed<string>(() => {
  if (payeeRequiresSecret.value) {
    return "Release Code Required";
  }

  return payeePolicy.value.displayValue;
});
const purpose = ref(
  stringValue(props.campaignContext?.draft?.purpose) ??
    stringValue(props.draftContract?.purpose) ??
    "",
);
const riderMessageFormat = ref<RiderContentFormat>("plain");
const count = ref("1");
const selectedInputFieldValues = ref<string[]>(["mobile"]);
type ClaimDocument = { key: string; label: string; accept: string[]; required: boolean };
const claimDocuments = ref<ClaimDocument[]>([]);
const documentEditorOpen = ref(false);
const claimDocumentFormats = [
  { label: "PDF", types: ["application/pdf"] },
  { label: "Images", types: ["image/jpeg", "image/png"] },
  { label: "Word", types: ["application/msword", "application/vnd.openxmlformats-officedocument.wordprocessingml.document"] },
  { label: "Excel", types: ["application/vnd.ms-excel", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"] },
  { label: "CSV", types: ["text/csv"] },
];
function addClaimDocument(): void {
  let sequence = 1;
  while (claimDocuments.value.some((document) => document.key === `document_${sequence}`)) sequence++;
  claimDocuments.value.push({
    key: `document_${sequence}`,
    label: sequence === 1 ? 'Document' : `Document ${sequence}`,
    accept: claimDocumentFormats.flatMap((format) => format.types),
    required: true,
  });
}
function showClaimDocumentSetup(): void {
  documentEditorOpen.value = true;
}
const claimDocumentsValid = computed(() => !selectedInputFields.value.includes("documents") ||
  (claimDocuments.value.length > 0 && claimDocuments.value.length <= 5 && claimDocuments.value.every((document) => document.label.trim().length > 0 && document.label.trim().length <= 100 && document.accept.length > 0)));
const onboardingEnabled = ref(props.onboardingPreset);
const validationSecret = ref("");
const requireMobileValidation = ref(true);
const requirePayableValidation = ref(false);
const requireCountryValidation = ref(false);
const requireLocationValidation = ref(false);
const locationLatitude = ref("");
const locationLongitude = ref("");
const locationRadiusMeters = ref("100");
const locationLookupError = ref<string | null>(null);
const locationTestLatitude = ref("");
const locationTestLongitude = ref("");
const verificationKyc = ref(false);
const verificationOtp = ref(false);
const verificationSelfie = ref(false);
const signatureRequired = ref(false);
const signatureFailure = ref<"block" | "warn">("block");
const selfieFailure = ref<"block" | "warn">("block");
const otpFailure = ref<"block" | "warn">("block");
const faceMatchRequired = ref(false);
const faceMatchFailure = ref<"block" | "warn">("block");
const faceMatchConfidence = ref("0.75");
const timeValidationEnabled = ref(false);
const timeWindowStart = ref("09:00");
const timeWindowEnd = ref("17:00");
const timeWindowTimezone = ref("Asia/Manila");
const timeTestValue = ref("");
const timeLimitMinutes = ref("10");
const timeTrackDuration = ref(false);
const riderUrl = ref("");
const riderEditorOpen = ref(false);
const riderEditorElement = ref<InstanceType<typeof CockpitRiderEditor> | null>(null);
const riderEditorObservedUrl = ref<string | null>(null);
watch(riderEditorOpen, (open) => { if (open) riderEditorObservedUrl.value = riderUrl.value; });
const riderUrlPreset = ref("");
const riderRedirectTimeout = ref("");
const riderSplashHeadline = ref("");
const riderSplash = ref("");
const riderSplashFormat = ref<RiderContentFormat>("plain");
const riderSplashCtaText = ref("");
const riderSplashTimeout = ref("3");
const riderSplashMetaSanitized = ref(true);
const riderSplashMetaProfile = ref("");
const riderStampArtworkSource = ref<RiderStampArtworkSource>("x_change");
const riderStampArtworkSourceWasExplicitlySelected = ref(false);
const riderStampArtworkTreatment = ref<RiderStampArtworkTreatment>("automatic");
const riderStampCopySource = ref<RiderStampCopySource>("automatic");
const riderStampShowLogo = ref(true);
const riderStampShowTagline = ref(true);
const riderStampClaimMarker = ref<RiderStampClaimMarker>("qr");
const riderStampClaimMarkerPosition =
  ref<RiderStampClaimMarkerPosition>("bottom_right");
const riderStampTitle = ref("");
const riderStampDescription = ref("");
const riderStampFit = ref<RiderStampFit>("cover");
const riderStampPosition = ref<RiderStampPosition>("center");
const riderStampScrim = ref("18");
const riderStampTheme = ref<RiderStampTheme>("automatic");
const balanceValuesVisible = inject(balanceVisibilityKey, ref(false));
const stampPage = usePage();
const stampClaimEntryArtifact = computed<XChangeQrArtifactData | null>(() =>
  qrArtifactValue(
    dataGet(stampPage.props, ["cockpit_claim_entry_artifact"])
      ?? dataGet(stampPage.props, ["xchange", "claim_entry_artifact"]),
  ),
);
const systemStampOptions = computed<StampDesignOption[]>(() => (stampPage.props.xchange as { stamps?: StampDesignOption[] } | undefined)?.stamps ?? []);
const stampPresentation = ref<StampPresentation | null>(null);
const currentStampOption = computed(() => systemStampOptions.value.find(design => design.id === riderStampDesignId.value && design.revision === riderStampDesignVersion.value));
function changeStampAppearance(changes: Partial<StampOptions>): void {
  stampPresentation.value = changeStampPresentation(stampPresentation.value ?? defaultStampPresentation(currentStampOption.value), changes);
  if (changes.show_tagline !== undefined) riderStampShowTagline.value = changes.show_tagline;
}
function resetStampAppearance(): void {
  stampPresentation.value = defaultStampPresentation(currentStampOption.value);
  riderStampCopySource.value = 'automatic';
  riderStampTitle.value = '';
  riderStampDescription.value = '';
  riderStampShowLogo.value = true;
  riderStampShowTagline.value = stampPresentation.value?.options.show_tagline ?? true;
  riderStampClaimMarker.value = 'qr';
  riderStampClaimMarkerPosition.value = 'bottom_right';
  riderStampArtworkSource.value = 'x_change';
  riderStampArtworkTreatment.value = 'automatic';
  riderStampFit.value = 'cover'; riderStampPosition.value = 'center'; riderStampScrim.value = '18'; riderStampTheme.value = 'automatic';
}
function selectSystemStamp(id: string): void {
  const design = systemStampOptions.value.find(option => option.id === id);
  if (design) {
    riderStampDesignId.value = design.id; riderStampDesignVersion.value = design.revision;
    resetStampAppearance();
  }
}
function setStampCustomMessage(enabled: boolean): void {
  riderStampCopySource.value = enabled ? 'custom' : 'automatic';
  riderStampTitle.value = '';
  if (!enabled) riderStampDescription.value = '';
}
const defaultSystemStamp = (stampPage.props.xchange as { stamp_default?: string } | undefined)?.stamp_default ?? "steampunk";
const riderStampDesignId = ref<string | null>(defaultSystemStamp);
const defaultSystemStampRevision = Math.max(1, ...systemStampOptions.value.filter(design => design.id === defaultSystemStamp).map(design => design.revision));
const riderStampDesignVersion = ref<number | null>(defaultSystemStampRevision);
const {
  preview: riderUrlArtworkPreview,
  resolving: riderUrlArtworkResolving,
  message: riderUrlArtworkMessage,
} = useRiderUrlArtworkPreview(riderUrl);
const feedbackEmail = ref("");
const feedbackMobile = ref("");
const feedbackWebhook = ref("");
const feedbackEmailEnabled = ref(false);
const feedbackMobileEnabled = ref(false);
const feedbackWebhookEnabled = ref(false);
const feedbackTokenErrors = ref<string[]>([]);
const eventSubscriptions = ref<Array<{ url: string; events: string[] }>>([]);
const autoFilledFeedback = ref<Record<FeedbackChannel, string | null>>({
  email: null,
  mobile: null,
  webhook: null,
});
const prefix = ref("");
const mask = ref("");
const ttl = ref("");
const expiryPreset = ref<"none" | "P12H" | "P1D" | "P3D" | "P7D" | "custom">(
  "none",
);
const expiryCustomDays = ref("");
const startsAt = ref("");
const expiresAt = ref("");
const settlementRail = ref("");
const provider = ref(
  quickGenerateTemplateDefaults[selectedTemplate.value]?.provider ?? "netbank",
);
const feeStrategy = ref<"absorb" | "include" | "add">("absorb");
const cashType = ref("default");
const customCashType = ref("");
const selectedMandates = ref<string[]>([]);
const customMandates = ref("");
const sliceMode = ref<SliceMode>("whole");
const slices = ref("1");
const maxSlices = ref("1");
const minWithdrawal = ref(String(issuerDefaultMinimumWithdrawal));
const namedClaimSlices = ref<NamedClaimSlice[]>(defaultWholeNamedClaimSlices());
const rememberedScheduledClaimSlices = ref<NamedClaimSlice[] | null>(null);
const reusableBalance = ref(false);
const valueFlowDestination = ref("");
const valueFlowEditorOpen = ref(false);
const feeBearerEditorOpen = ref(false);
const payerDocumentsEditorOpen = ref(false);
const requestedDocumentsEditorOpen = ref(false);
const feeBearer = ref<"issuer" | "payer">("issuer");
const invoiceUploads = ref<{ reference: string; documentId: string; name: string }[]>([]);
const invoiceDraft = computed(() => invoiceUploads.value[0]?.reference ?? null);
const invoiceOrderKey = ref<string | null>(null);
const invoiceUploading = ref(false);
const invoiceError = ref("");
const paymentDescription = ref("");
const paymentReference = ref("");
const paymentFields = ref<{ label: string; value: string }[]>([]);
const documentRequestsEnabled = true;
async function stageInvoice(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement;
  const files = Array.from(input.files ?? []);
  invoiceError.value = "";
  if (!files.length || !props.invoiceDraftUrl) return;
  if (files.length + invoiceUploads.value.length > 5) { invoiceError.value = "You can attach up to five documents."; input.value = ""; return; }
  if (philhealthSettlement.value && files.some((file) => file.size > 5 * 1024 * 1024 || !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))) {
    invoiceError.value = "For PhilHealth, attach a PDF, JPEG, or PNG up to 5 MB."; input.value = ""; return;
  }
  invoiceUploading.value = true;
  try {
    for (const file of files) {
      const body = new FormData();
      body.append("invoice", file);
      const response = await fetch(props.invoiceDraftUrl, { method: "POST", credentials: "same-origin", headers: { Accept: "application/json", ...csrfHeader() }, body });
      const result = await response.json();
      if (!response.ok || typeof result.reference !== "string" || typeof result.document_id !== "string") throw new Error("upload failed");
      invoiceUploads.value.push({ reference: result.reference, documentId: result.document_id, name: file.name });
      invoiceOrderKey.value ??= generateIdempotencyKey();
    }
  } catch {
    invoiceError.value = "Could not upload the invoice. Please try again.";
  } finally {
    invoiceUploading.value = false;
    input.value = "";
  }
}
type RequestedDocument = { type: string; timing: "optional" | "before_payment" | "later_review"; requires_acceptance: boolean; contributor: "payer" | "claimant" | "invited" };
const requestedDocuments = ref<RequestedDocument[]>([]);
const documentTypes = computed(() => philhealthSettlement.value ? ["CLAIM_FORM", "HOSPITAL_BILL"] : ["INVOICE", "SUPPORTING_DOCUMENT", "PROOF_OF_PAYMENT"]);
function addRequestedDocument(): void {
  const type = documentTypes.value.find((candidate) => !requestedDocuments.value.some((item) => item.type === candidate));
  if (type) requestedDocuments.value.push({ type, timing: "optional", requires_acceptance: false, contributor: philhealthSettlement.value ? "claimant" : "payer" });
}
const settlementRepayment = ref(false);
const settlementWorkflowChosen = ref(false);
const settlementInstallmentRemainder = computed(() => {
  const target = Math.round(Number(targetAmount.value) * 100);
  const installment = Math.round(Number(rulesMinPayment.value) * 100);
  return Number.isFinite(target) && Number.isFinite(installment) && target > 0 && installment > 0
    ? target % installment
    : 0;
});
const valueFlowVisible = computed(
  () => reusableBalance.value || ["payable", "settlement"].includes(voucherType.value),
);
const valueFlowValid = computed(
  () => !valueFlowVisible.value || isValidValueFlowDestination(valueFlowDestination.value),
);
const valueFlowSummary = computed(() => {
  const destination = valueFlowDestination.value;
  if (!destination || destination.startsWith('account.mobile:')) {
    return philhealthSettlement.value ? 'Choose a bank or wallet' : 'Client Funds';
  }
  const match = /^instapay\.([a-z0-9_-]+)\.(?:mobile|account):([0-9]{6,34})$/i.exec(destination);
  if (!match) return 'Complete destination details';
  const name = BANKS.find(bank => bank.code.toLowerCase() === match[1].toLowerCase())?.name ?? match[1].toUpperCase();
  return `${name} · ${match[2]}`;
});
const storedValueReplenishable = ref(false);
const storedValueMaximumBalance = ref("");
const storedValueOtpAbove = ref("");
const voucherType = ref<"redeemable" | "payable" | "settlement">("redeemable");
watch(valueFlowVisible, (visible) => {
  if (!visible) valueFlowEditorOpen.value = false;
});
const destinationDrafts: Record<"redeemable" | "payable" | "settlement", string> = {
  redeemable: "",
  payable: "",
  settlement: "",
};
const claimOutcome = ref<ClaimOutcomeMode>(props.onboardingPreset ? "account_funding" : "provider_disbursement");
const targetAmount = ref("");
const rulesMinPayment = ref("");
const rulesMaxPayment = ref("");
function seedBlankSettlementAmounts(): void {
  const principal = Number(amount.value);
  if (voucherType.value !== 'settlement' || philhealthSettlement.value || !Number.isFinite(principal) || principal <= 0) return;
  if (targetAmount.value.trim() === '') targetAmount.value = amount.value;
  if (rulesMinPayment.value.trim() === '' && rulesMaxPayment.value.trim() === '') {
    rulesMinPayment.value = amount.value;
    rulesMaxPayment.value = amount.value;
  }
}
const rulesAllowOverpayment = ref(false);
const rulesAutoCloseOnFullPayment = ref(true);
const includeExecutionInstruction = ref(false);
const executionSchema = ref("voucher.execution.v2");
const philhealthSettlement = ref(false);
const amountBeforePhilhealth = ref<string | null>(null);
const settlementWorkflow = computed(() =>
  !settlementWorkflowChosen.value ? "" : philhealthSettlement.value ? "philhealth" : settlementRepayment.value ? "repayment" : "other",
);
function selectSettlementWorkflow(event: Event): void {
  const selected = (event.target as HTMLSelectElement).value;
  settlementWorkflowChosen.value = selected !== '';
  if (selected === "philhealth") {
    requestedDocuments.value = [];
    amountBeforePhilhealth.value = amount.value;
    philhealthSettlement.value = true;
    configurePhilhealthSettlement();
    return;
  }
  if (philhealthSettlement.value && amountBeforePhilhealth.value !== null) {
    amount.value = amountBeforePhilhealth.value;
  }
  amountBeforePhilhealth.value = null;
  if (philhealthSettlement.value) requestedDocuments.value = [];
  philhealthSettlement.value = false;
  settlementRepayment.value = selected === "repayment";
}
const availableNotificationEvents = computed(() => {
  if (props.publicMode) return [];
  if (!philhealthSettlement.value && includeExecutionInstruction.value && (executionSchema.value === "voucher.execution.v1" || executionDriver.value !== "default")) return [];
  const workflow = philhealthSettlement.value ? "philhealth" : voucherType.value === "payable" ? "payable" : null;
  if (workflow === null) return [];
  return Object.entries(props.v2EventCatalog ?? {})
    .filter(([, event]) => event.workflows.includes(workflow)
      && (!event.requires_destination || valueFlowDestination.value.startsWith("instapay.")))
    .map(([key, event]) => ({ key, label: event.label }));
});
const eventWebhookError = computed<string | null>(() => {
  if (eventSubscriptions.value.length === 0) return null;
  for (const subscription of eventSubscriptions.value) {
    if (!isValidWebhookUrl(subscription.url.trim())) return "Enter an http(s) URL for each event webhook.";
    if (subscription.events.length === 0) return "Select at least one event for each webhook.";
    if (subscription.events.some((key) => !availableNotificationEvents.value.some((event) => event.key === key))) return "Remove events that are unavailable for this workflow.";
  }
  return null;
});
function configurePhilhealthSettlement(): void {
  if (!philhealthSettlement.value) return;
  if (requestedDocuments.value.length === 0) {
    requestedDocuments.value = ["CLAIM_FORM", "HOSPITAL_BILL"].map((type) => ({ type, timing: "before_payment", requires_acceptance: false, contributor: "claimant" }));
  }
  if (!(Number(targetAmount.value) > 0) && Number(amount.value) > 0) {
    targetAmount.value = amount.value;
  }
  amount.value = "0";
  settlementRepayment.value = false;
  if (selectedInputFieldValues.value.length === 0) {
    selectedInputFieldValues.value = ["signature"];
  }
}
const executionDriver = ref("default");
const executionMode = ref("");
const executionPipeline = ref("");
const executionFallback = ref("");
const executionVisibility = ref("");
const executionMetadata = ref("");
const metadataFlowType = ref("");
const metadataIssuerId = ref("");
const interpretedPrompt = ref("");
const interpreterVersion = ref("");
const processing = ref(false);
const savingCheckoutDraft = ref(false);
const checkoutDraftToken = ref<string | null>(props.checkoutDraft?.guest_token ?? null);
const checkoutDraftMessage = ref<string | null>(props.checkoutDraft ? "A saved checkout draft is available in this browser." : null);
const preparingReserveCode = ref<string | null>(null);
const reserveProgress = useReserveIssuanceProgress(props.reserveIssuanceIndexUrl, handleReserveIssued, csrfHeader, handleReservePreparing);
const reserveLastCheckedAt = computed(() =>
  reserveProgress.issuance.value?.last_checked_at ?? reserveProgress.issuance.value?.escrow_check?.last_checked_at,
);
const reserveWaitingForBankCredit = computed(() => {
  const issuance = reserveProgress.issuance.value;
  return issuance?.status === "processing"
    && issuance.escrow_check?.outcome === "awaiting_evidence"
    && ["credit_missing", "credit_pending"].includes(issuance.escrow_check.evidence_outcome ?? "");
});
const sandboxEscrowBusy = ref(false);
const sandboxEscrowError = ref(false);

async function startSandboxEscrow(): Promise<void> {
  if (!props.sandboxEscrowUrl || sandboxEscrowBusy.value) return;
  sandboxEscrowBusy.value = true;
  sandboxEscrowError.value = false;
  try {
    await reserveProgress.startEscrow(props.sandboxEscrowUrl, csrfHeader());
  } catch {
    sandboxEscrowError.value = true;
  } finally {
    sandboxEscrowBusy.value = false;
  }
}

let retryAttempt: { signature: string; key: string } | null = null;
const lastStatus = ref("ready");
const lastMessage = ref("Ready to issue when the design is complete.");
const lastResponse = ref<Record<string, unknown> | null>(null);
const previewProcessing = ref(false);
const previewStatus = ref<"idle" | "ready" | "failed">("idle");
const previewMessage = ref(
  "Generate a no-money walkthrough from the current Pay Code design.",
);
const previewResult = ref<CockpitClaimExperiencePreviewManifest | null>(null);
const previewDraftSnapshot = ref<string | null>(null);
const previewSimulationState = ref("current");
const issuedPayCodeDialogOpen = ref(false);
const onDemandFundingDialogOpen = ref(false);
const onDemandFundingProjection =
  ref<CockpitOnDemandIssuanceFundingProjection | null>(null);
const instructionBuilderElement = ref<HTMLDetailsElement | null>(null);

function openClaimEditorSection(sectionId: string): void {
  const section = instructionBuilderElement.value?.querySelector<HTMLElement>(`#${sectionId}`);
  if (!section) {
    return;
  }

  if (section instanceof HTMLDetailsElement) {
    section.open = true;
  }
  section.scrollIntoView?.({ behavior: "smooth", block: "start" });
}

function reviewClaimExperience(): void {
  canvasView.value = "claim";
  canvasSectionElement.value?.scrollIntoView?.({ behavior: "smooth", block: "start" });
}
const canvasSectionElement = ref<HTMLElement | null>(null);
const canvasView = ref<"stamp" | "design" | "claim" | "cost" | "flow">("stamp");
const costPreviewOpen = ref(false);
const amountInputElement = ref<InstanceType<typeof CockpitAmountPicker> | null>(
  null,
);
const amountCalculatorPreview = ref<number | null>(null);
const amountCalculatorEstimatePending = ref(false);
const riderDesignEditor = ref<RiderDesignEditor>("appearance");
const riderDesignTeleportReady = ref(false);
const startingPoint = ref<"blank" | "last" | "template">("blank");
const templatePickerOpen = ref(false);
const templatesEditorOpen = ref(false);
const saveTemplateOpen = ref(false);
const orderOptionsOpen = ref(false);
const saveTemplateName = ref("");
const saveTemplateDescription = ref("");
const saveTemplateIncludeAmount = ref(false);
const saveTemplateIncludePurpose = ref(true);
const templateSaving = ref(false);
const templateSaveError = ref("");
const saveTemplateMode = ref<"create" | "update">("create");
const activeSavedTemplate = ref<CockpitSavedPayCodeTemplate | null>(null);
const applyingStartingPoint = ref(false);
const submissionErrors = ref<IssuanceFieldError[]>([]);
const submissionReference = ref("");
const diagnosticReportState = ref<"idle" | "saving" | "saved" | "unavailable">(
  "idle",
);
const diagnosticCopied = ref(false);
const riderLinkError = computed(
  () =>
    riderUrlError(
      riderUrl.value,
      stampPage.props.rider_url_policy as RiderUrlPolicy | undefined,
    ) ??
    submissionErrors.value.find((error) => error.path === "rider.url")
      ?.message ??
    null,
);
function fieldError(path: string): string | null {
  return (
    submissionErrors.value.find((error) => error.path === path)?.message ?? null
  );
}
watch(
  [amount, purpose, feedbackMobile, feedbackEmail, feedbackWebhook],
  (current, previous) => {
    const paths = [
      "cash.amount",
      "rider.message",
      "feedback.mobile",
      "feedback.email",
      "feedback.webhook",
    ];
    const changed = paths.filter(
      (_, index) => current[index] !== previous[index],
    );
    submissionErrors.value = submissionErrors.value.filter(
      (error) => !changed.includes(error.path ?? ""),
    );
  },
);
watch(riderUrl, () => {
  submissionErrors.value = submissionErrors.value.filter(
    (error) => error.path !== "rider.url",
  );
});
async function focusIssuanceField(path?: string): Promise<void> {
  if (path === "rider.url") {
    riderEditorOpen.value = true;
    await nextTick();
    await riderEditorElement.value?.focusUrl();
    return;
  }
  if (path?.startsWith("feedback.")) {
    orderOptionsOpen.value = true;
    await nextTick();
    document
      .querySelector<HTMLElement>(
        '[data-testid="cockpit-quick-generate-primary-feedback"] input',
      )
      ?.focus();
    return;
  }
  const selectors: Record<string, string> = {
    "cash.amount": '[data-testid="cockpit-quick-generate-primary-amount"]',
    "rider.message": "#cockpit-primary-purpose",
    "feedback.mobile":
      '[data-testid="cockpit-quick-generate-primary-feedback"] input',
    "feedback.email": '[data-testid="cockpit-quick-generate-feedback-email"]',
  };
  const target = path ? selectors[path] : null;
  if (target) document.querySelector<HTMLElement>(target)?.focus();
}
async function copyDiagnosticReference(): Promise<void> {
  try {
    await navigator.clipboard.writeText(submissionReference.value);
    diagnosticCopied.value = true;
  } catch {
    diagnosticCopied.value = false;
  }
}
function newSubmissionReference(): string {
  const uuid = globalThis.crypto?.randomUUID?.();
  return uuid && /^[a-f0-9-]{36}$/i.test(uuid)
    ? uuid
    : "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, (char) => {
        const value = Math.floor(Math.random() * 16);
        return (char === "x" ? value : (value & 3) | 8).toString(16);
      });
}
async function reportIssuanceFailure(
  reference: string,
  payload: Record<string, unknown>,
  response?: Response,
  clientValidation = false,
): Promise<void> {
  if (props.publicMode) {
    diagnosticReportState.value = "unavailable";
    return;
  }
  diagnosticReportState.value = "saving";
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 3000);
  try {
    const route = CockpitIssuanceDiagnosticController();
    const rawType =
      response?.headers?.get("content-type")?.split(";")[0].trim() ?? null;
    const rawId =
      response?.headers?.get("cf-ray") ??
      response?.headers?.get("x-request-id") ??
      null;
    const requestId =
      rawId && /^[a-zA-Z0-9_.:-]{1,128}$/.test(rawId) ? rawId : null;
    const observed = riderEditorObservedUrl.value ?? riderUrl.value;
    const preview = String(riderSummary.value.url ?? "");
    const submitted = String(
      (payload.rider as Record<string, unknown> | undefined)?.url ?? "",
    );
    const errorFields = submissionErrors.value
      .map((error) => error.path)
      .filter((path): path is string => Boolean(path))
      .slice(0, 20);
    const [editorEvidence, previewEvidence, submittedEvidence] =
      await Promise.all([
        urlEvidence(observed),
        urlEvidence(preview),
        urlEvidence(submitted),
      ]);
    const evidence = {
      editor: editorEvidence,
      preview: previewEvidence,
      submitted: submittedEvidence,
    };
    const result = await fetch(route.url, {
      method: route.method.toUpperCase(),
      credentials: "same-origin",
      signal: controller.signal,
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        ...csrfHeader(),
      },
      body: JSON.stringify({
        reference,
        failure_kind: clientValidation
          ? "client_validation"
          : response
            ? "http"
            : "network",
        error_fields: errorFields,
        http_status: response?.status ?? 0,
        content_type:
          rawType === null
            ? null
            : ["application/json", "text/html", "text/plain"].includes(rawType)
              ? rawType
              : "other",
        request_id: requestId,
        url_evidence: evidence,
      }),
    });
    const body = await safeJson(result);
    if (submissionReference.value === reference)
      diagnosticReportState.value =
        result.ok && body.recorded === true ? "saved" : "unavailable";
  } catch {
    if (submissionReference.value === reference)
      diagnosticReportState.value = "unavailable";
  } finally {
    clearTimeout(timeout);
  }
}
const submissionErrorHeading = ref("Fix these fields before issuing");
const publicIssuancePaused = ref(false);

const collectionDestinationError = computed<string | null>(() => {
  return (
    submissionErrors.value.find(
      (error) => error.path === "metadata.collection_wallet_id",
    )?.message ?? null
  );
});

const issuanceReadyNotice = ref(false);
const issuanceProgress = useIssuanceProgress(onDemandFundingProjection, {
  onIssued: handleOnDemandIssued,
  storageKey: `x-change.issuance-progress:${typeof window === "undefined" ? "" : window.location.pathname}`,
});

function viewIssuanceProgress(): void {
  issuanceReadyNotice.value = false;
  if (onDemandFundingProjection.value?.status === "issued" && onDemandFundingProjection.value.order.voucher) {
    issuedPayCodeDialogOpen.value = true;
  } else {
    issuanceProgress.dismissed.value = false;
    onDemandFundingDialogOpen.value = true;
  }
}

onBeforeMount((): void => {
  initializeStartingPoint();

  if (props.activeOnDemandFundingOrder) {
    onDemandFundingProjection.value = props.activeOnDemandFundingOrder;
    onDemandFundingDialogOpen.value = !issuanceProgress.dismissed.value;
    lastStatus.value = "awaiting_funds";
    lastMessage.value =
      props.activeOnDemandFundingOrder.lifecycle.message;
  }
});

onMounted((): void => {
  riderDesignTeleportReady.value = true;
  void reserveProgress.restore();
  void focusAmountEditor();
});

async function focusAmountEditor(): Promise<void> {
  await nextTick();
  if (props.issuanceSurface !== "composer") {
    return;
  }
  amountInputElement.value?.focus();
}

async function openAmountCalculator(
  returnFocusTo: HTMLElement | null = null,
): Promise<void> {
  await nextTick();
  amountInputElement.value?.open(returnFocusTo);
}

defineExpose({ openAmountCalculator, applyInstructionBlueprint, applyLlmInstructionBlueprint, openCostPreview, submit });

watch(
  selectedTemplate,
  (templateKey): void => {
    if (applyingStartingPoint.value) {
      return;
    }

    applyTemplateDefaults(templateKey);
    activeSavedTemplate.value = null;
    startingPoint.value =
      templateKey === "blank-pay-code" ? "blank" : "template";
  },
  { flush: "sync" },
);

watch(riderStampShowTagline, (visible): void => {
  if (stampPresentation.value && stampPresentation.value.options.show_tagline !== visible) {
    changeStampAppearance({ show_tagline: visible });
  }
});

watch(amount, (currentAmount, previousAmount): void => {
  if (!(Number(previousAmount) > 0) && Number(currentAmount) > 0) {
    seedBlankSettlementAmounts();
  }
  if (sliceMode.value === "whole") {
    configureWholeAmountSlices();
  }

  if (sliceMode.value === "fixed") {
    redistributeFixedNamedClaimSlices(fixedSliceCount());
  }

  if (sliceMode.value === "open") {
    reconcileOpenAmountSliceConstraints();
  }

  if (
    reusableBalance.value &&
    Number(storedValueMaximumBalance.value || 0) < normalizedPayCodeAmount()
  ) {
    storedValueMaximumBalance.value = formatSliceAmount(
      normalizedPayCodeAmount(),
    );
  }
});

watch([currency, provider], (): void => {
  if (sliceMode.value === "whole") {
    configureWholeAmountSlices();
  }

  if (sliceMode.value === "fixed") {
    redistributeFixedNamedClaimSlices(fixedSliceCount());
  }

  if (sliceMode.value === "open") {
    reconcileOpenAmountSliceConstraints();
  }
});

watch(slices, (): void => {
  if (sliceMode.value !== "fixed") {
    return;
  }

  const count = fixedSliceCount();

  if (count !== namedClaimSlices.value.length) {
    redistributeFixedNamedClaimSlices(count);
  }
});

watch(claimOutcome, (outcome): void => {
  if (outcome !== "account_funding") {
    return;
  }

  reusableBalance.value = false;
  configureWholeAmountSlices();
  voucherType.value = "redeemable";
  settlementRail.value = "";
  feeStrategy.value = "absorb";
});

watch(voucherType, (type, previousType): void => {
  destinationDrafts[previousType] = valueFlowDestination.value;
  valueFlowDestination.value = destinationDrafts[type];
  if (type === 'settlement') {
    settlementRepayment.value = true;
    settlementWorkflowChosen.value = true;
    seedBlankSettlementAmounts();
  }
  if (type !== "settlement") {
    settlementWorkflowChosen.value = false;
    settlementRepayment.value = false;
    requestedDocuments.value = requestedDocuments.value.map((item) => item.contributor === "claimant" ? { ...item, contributor: "payer" } : item);
    if (philhealthSettlement.value && amountBeforePhilhealth.value !== null) {
      amount.value = amountBeforePhilhealth.value;
    }
    amountBeforePhilhealth.value = null;
    philhealthSettlement.value = false;
  }
  if (type === "payable" && claimOutcome.value === "account_funding") {
    claimOutcome.value = "provider_disbursement";
  }
}, { flush: "sync" });

watch(onboardingEnabled, (enabled): void => {
  if (enabled) {
    reusableBalance.value = false;
  }
});

watch(
  [riderSplashHeadline, riderSplash, riderSplashCtaText],
  (currentValues, previousValues): void => {
    const hasCurrentSplash = currentValues.some((value) => value.trim() !== "");
    const hadPreviousSplash = previousValues.some(
      (value) => value.trim() !== "",
    );

    if (
      applyingStartingPoint.value ||
      startingPoint.value !== "blank" ||
      riderStampArtworkSourceWasExplicitlySelected.value ||
      riderStampArtworkSource.value !== "x_change" ||
      !hasCurrentSplash ||
      hadPreviousSplash
    ) {
      return;
    }

    riderStampArtworkSource.value = "splash";
  },
);

function applyTemplateDefaults(templateKey: string): void {
  const defaults = quickGenerateTemplateDefaults[templateKey];

  if (!defaults) {
    return;
  }

  amount.value = defaults.amount;
  currency.value = defaults.currency;
  count.value = defaults.count;
  recipientReference.value = defaults.payee;
  purpose.value = defaults.purpose;
  riderMessageFormat.value = "plain";
  selectedInputFieldValues.value = [...defaults.inputFields];
  if (defaults.onboarding) {
    onboardingEnabled.value = true;
  }
  expiryPreset.value = defaults.expiryPreset;
  expiryCustomDays.value = "";
  ttl.value = "";
  requireMobileValidation.value = defaults.requireMobileValidation;
  requirePayableValidation.value = defaults.requirePayableValidation;
  requireCountryValidation.value = defaults.requireCountryValidation;
  verificationKyc.value = defaults.verificationKyc || defaults.inputFields.includes("kyc");
  verificationOtp.value = defaults.verificationOtp || defaults.inputFields.includes("otp");
  verificationSelfie.value = defaults.verificationSelfie || defaults.inputFields.includes("selfie");
  signatureRequired.value = defaults.inputFields.includes("signature");
  faceMatchRequired.value = false;
  requireLocationValidation.value = false;
  timeValidationEnabled.value = false;
  feedbackMobile.value = defaults.feedbackMobile;
  feedbackEmail.value = defaults.feedbackEmail;
  feedbackWebhook.value = defaults.feedbackWebhook;
  eventSubscriptions.value = [];
  provider.value = defaults.provider;
  riderUrl.value = defaults.riderUrl;
  riderUrlPreset.value = "";
  riderSplashHeadline.value = "";
  riderSplash.value = defaults.riderSplash;
  riderSplashFormat.value = "plain";
  riderSplashCtaText.value = "";
  riderSplashTimeout.value = defaults.riderSplashTimeout;
  riderStampArtworkSource.value = "x_change";
  riderStampArtworkSourceWasExplicitlySelected.value = false;
  riderStampArtworkTreatment.value = "automatic";
  riderStampCopySource.value = "automatic";
  riderStampShowLogo.value = true;
  riderStampShowTagline.value = true;
  riderStampClaimMarker.value = "qr";
  riderStampClaimMarkerPosition.value = "bottom_right";
  riderStampTitle.value = "";
  riderStampDescription.value = "";
  riderStampFit.value = "cover";
  riderStampPosition.value = "center";
  riderStampScrim.value = "18";
  riderStampTheme.value = "automatic";
  riderStampDesignId.value = defaultSystemStamp;
  riderStampDesignVersion.value = defaultSystemStampRevision;
  stampPresentation.value = defaultStampPresentation(currentStampOption.value);
  cashType.value =
    defaults.executionDriver === "settlement_envelope"
      ? "settlement_cash"
      : "default";
  customCashType.value = "";
  selectedMandates.value =
    defaults.executionDriver === "settlement_envelope"
      ? ["settlement-readiness", "manual-review"]
      : [];
  customMandates.value = "";
  applyTemplateSliceDefaults(defaults);
  reusableBalance.value = false;
  philhealthSettlement.value = false;
  storedValueReplenishable.value = false;
  storedValueMaximumBalance.value = formatSliceAmount(
    normalizedPayCodeAmount(),
  );
  storedValueOtpAbove.value = "";
  valueFlowDestination.value = "";
  settlementRepayment.value = templateKey === 'loan';
  settlementWorkflowChosen.value = templateKey === 'loan';
  feeBearer.value = "issuer";
  voucherType.value = defaults.voucherType;
  targetAmount.value = defaults.targetAmount;
  includeExecutionInstruction.value = defaults.includeExecutionInstruction;
  executionSchema.value = defaults.executionDriver === "settlement_envelope"
    ? "voucher.execution.v1"
    : "voucher.execution.v2";
  executionDriver.value = defaults.executionDriver;
  claimOutcome.value = onboardingEnabled.value ? "account_funding" : defaults.claimOutcome;
  executionPipeline.value =
    defaults.executionDriver === "settlement_envelope"
      ? "readiness, authorize, execute"
      : "";
  metadataFlowType.value = templateKey === 'loan' ? 'settlement' : templateKey;
  lastStatus.value = "ready";
  lastMessage.value = `${selectedTemplateName.value} defaults applied. Submit will call the existing x-change issuance handoff route.`;
  lastResponse.value = null;
}

function startBlank(): void {
  applyingStartingPoint.value = true;
  selectedTemplate.value = "blank-pay-code";
  startingPoint.value = "blank";
  activeSavedTemplate.value = null;
  applyTemplateDefaults("blank-pay-code");
  applyingStartingPoint.value = false;
  lastMessage.value = "Blank Pay Code ready. Add only what this claim needs.";
  void focusAmountEditor();
}

function initializeStartingPoint(): void {
  if (props.publicMode) {
    startBlank();
    if (props.checkoutDraft?.instructions) {
      applyInstructionBlueprint(props.checkoutDraft.instructions, true);
      lastMessage.value = "Your saved checkout draft is ready to review or change.";
    } else if (props.publicPrefill) {
      amount.value = props.publicPrefill.amount;
      currency.value = props.publicPrefill.currency;
    }

    voucherType.value = "redeemable";
    targetAmount.value = "";

    return;
  }

  if (props.campaignContext?.status === "available") {
    startingPoint.value =
      selectedTemplate.value === "blank-pay-code" ? "blank" : "template";

    return;
  }

  if (props.startupMode === "repeat_last" && hydrateLastInstructions()) {
    riderStampDesignId.value = defaultSystemStamp;
    riderStampDesignVersion.value = defaultSystemStampRevision;
    resetStampAppearance();
    return;
  }

  startBlank();
}

function markRiderStampArtworkSourceSelection(): void {
  riderStampArtworkSourceWasExplicitlySelected.value = true;
}

function selectRiderDesignEditor(editor: RiderDesignEditor): void {
  riderDesignEditor.value = editor;
}

async function openDesignEditor(): Promise<void> {
  canvasView.value = "design";
  riderDesignEditor.value = "appearance";
  await nextTick();

  canvasSectionElement.value?.scrollIntoView?.({
    behavior: "smooth",
    block: "center",
  });
}

const reviewIssueAvailable = ref(false);

async function openCostPreview(allowIssue = false, view: "cost" | "stamp" = "cost"): Promise<void> {
  reviewIssueAvailable.value = allowIssue;
  canvasView.value = view;
  await nextTick();
  costPreviewOpen.value = true;

  await nextTick();

  if (canEstimateLivePricing.value) {
    await refreshLivePricingEstimate();
  }
}

function closeCostPreview(): void {
  reviewIssueAvailable.value = false;
  costPreviewOpen.value = false;
  emit("costPreviewClosed");
}

function hydrateLastInstructions(): boolean {
  const instructions = props.lastInstructions?.instructions;

  if (!instructions || props.campaignContext?.status === "available") {
    return false;
  }

  applyInstructionBlueprint(instructions, true);
  onboardingEnabled.value = props.onboardingPreset;
  startingPoint.value = "last";
  activeSavedTemplate.value = savedTemplateRecordedBy(instructions);
  lastStatus.value = "ready";
  lastMessage.value =
    "Your last successful Pay Code is ready to review or change.";

  return true;
}

function repeatLastDesign(): void {
  const instructions = props.lastInstructions?.instructions;

  if (!instructions) {
    return;
  }

  applyInstructionBlueprint(instructions, true);
  startingPoint.value = "last";
  activeSavedTemplate.value = savedTemplateRecordedBy(instructions);
  lastStatus.value = "ready";
  lastMessage.value =
    "Last Pay Code settings restored. Add the new recipient before issuing.";
  void focusAmountEditor();
}

function savedTemplateRecordedBy(
  instructions: Record<string, unknown>,
): CockpitSavedPayCodeTemplate | null {
  const reference = instructionString(instructions, [
    "metadata",
    "custom",
    "cockpit",
    "saved_template",
    "reference",
  ]);

  if (reference === "") {
    return null;
  }

  return (
    props.savedTemplates?.find(
      (template) => template.reference === reference,
    ) ?? null
  );
}

function applySystemTemplate(templateKey: string): void {
  const template = props.templates.find(
    (candidate) => candidate.key === templateKey,
  );

  if (!template || template.disabled) {
    return;
  }

  applyingStartingPoint.value = true;
  selectedTemplate.value = templateKey;
  applyTemplateDefaults(templateKey);
  applyingStartingPoint.value = false;
  startingPoint.value = templateKey === "blank-pay-code" ? "blank" : "template";
  activeSavedTemplate.value = null;
  templatePickerOpen.value = false;
  void focusAmountEditor();
}

function applySavedTemplate(template: CockpitSavedPayCodeTemplate): void {
  applyingStartingPoint.value = true;
  selectedTemplate.value = template.base_template_key;
  applyingStartingPoint.value = false;
  amount.value = "";
  purpose.value = "";
  applyInstructionBlueprint(template.instructions, true, true);
  startingPoint.value = "template";
  activeSavedTemplate.value = template;
  templatePickerOpen.value = false;
  lastStatus.value = "ready";
  lastMessage.value = `${template.name} is ready. Add the recipient and review before issuing.`;
  void focusAmountEditor();
}

function reusableTemplateInstructions(): Record<string, unknown> {
  const instructions = JSON.parse(JSON.stringify(buildPayload())) as Record<
    string,
    unknown
  >;
  const cash = instructionRecord(instructions, ["cash"]);
  const cashValidation = instructionRecord(cash, ["validation"]);
  const metadata = instructionRecord(instructions, ["metadata"]);
  const cockpit = instructionRecord(instructionRecord(metadata, ["custom"]), [
    "cockpit",
  ]);

  delete cashValidation.secret;
  delete cashValidation.mobile;
  delete cockpit.recipient_reference;
  delete cockpit.campaign_context;
  delete cockpit.saved_template;
  delete metadata.campaign;
  delete instructions.starts_at;
  delete instructions.expires_at;

  return instructions;
}

function openSaveTemplateDialog(): void {
  const template = activeSavedTemplate.value;

  saveTemplateMode.value = template === null ? "create" : "update";
  saveTemplateName.value = template?.name ?? "";
  saveTemplateDescription.value = template?.description ?? "";
  saveTemplateIncludeAmount.value = template?.include_amount ?? false;
  saveTemplateIncludePurpose.value = template?.include_purpose ?? true;
  templateSaveError.value = "";
  saveTemplateOpen.value = true;
}

function chooseSaveTemplateMode(mode: "create" | "update"): void {
  const template = activeSavedTemplate.value;

  if (mode === "update" && template === null) {
    return;
  }

  saveTemplateMode.value = mode;
  saveTemplateName.value =
    mode === "create" && template !== null
      ? `${template.name} Copy`
      : (template?.name ?? "");
}

function saveTemplate(): void {
  const name = saveTemplateName.value.trim();
  const template = activeSavedTemplate.value;

  if (name === "") {
    templateSaveError.value = "Give this template a short name.";

    return;
  }

  templateSaving.value = true;
  templateSaveError.value = "";

  const payload = {
    name,
    description: saveTemplateDescription.value.trim() || null,
    base_template_key: selectedTemplate.value,
    instructions: reusableTemplateInstructions(),
    include_amount: saveTemplateIncludeAmount.value,
    include_purpose: saveTemplateIncludePurpose.value,
  } as RequestPayload;
  const options = {
    preserveScroll: true,
    onSuccess: (page: { props: Record<string, unknown> }): void => {
      const savedTemplates = Array.isArray(page.props.saved_templates)
        ? (page.props.saved_templates as CockpitSavedPayCodeTemplate[])
        : (props.savedTemplates ?? []);
      const savedTemplate =
        saveTemplateMode.value === "update" && template !== null
          ? savedTemplates.find(
              (candidate) => candidate.reference === template.reference,
            )
          : savedTemplates.find((candidate) => candidate.name === name);

      if (savedTemplate !== undefined) {
        activeSavedTemplate.value = savedTemplate;
        startingPoint.value = "template";
      }

      saveTemplateOpen.value = false;
      templateSaveError.value = "";
      lastStatus.value = "ready";
      lastMessage.value =
        saveTemplateMode.value === "update"
          ? `${name} updated for future Pay Codes.`
          : `${name} saved to My Templates.`;
    },
    onError: (errors: Record<string, string>): void => {
      templateSaveError.value =
        String(Object.values(errors)[0] ?? "") ||
        "The template could not be saved.";
    },
    onFinish: (): void => {
      templateSaving.value = false;
    },
  };

  if (saveTemplateMode.value === "update" && template !== null) {
    router.patch(
      CockpitPayCodeTemplateUpdateController(template.reference),
      {
        ...payload,
        expected_updated_at: template.updated_at,
      },
      options,
    );

    return;
  }

  router.post(CockpitPayCodeTemplateStoreController(), payload, options);
}

function applyRiderUrlLibraryPayload(payload: Record<string, unknown>): void {
  const url = typeof payload.url === "string" ? payload.url.trim() : "";

  if (url === "") {
    return;
  }

  riderUrlPreset.value = "";
  riderUrl.value = url;
}

function applyRiderSplashLibraryPayload(
  payload: Record<string, unknown>,
): void {
  const splash =
    typeof payload.splash === "string" ? payload.splash.trim() : "";
  const format =
    payload.format === "markdown" || payload.format === "html"
      ? payload.format
      : "plain";

  if (splash === "") {
    return;
  }

  const meta =
    typeof payload.meta === "object" && payload.meta !== null
      ? (payload.meta as Record<string, unknown>)
      : {};

  riderSplashHeadline.value = "";
  riderSplash.value = splash;
  riderSplashCtaText.value = "";
  riderSplashFormat.value = format;
  riderSplashMetaSanitized.value = meta.sanitized === true;
  riderSplashMetaProfile.value =
    typeof meta.html_profile === "string" ? meta.html_profile : "";
}

function applyLlmInstructionBlueprint(instructions: Record<string, unknown>): void {
  const rider = (instructions.rider ?? {}) as Record<string, unknown>;
  const metadata = (instructions.metadata ?? {}) as Record<string, unknown>;
  const custom = (metadata.custom ?? {}) as Record<string, unknown>;
  applyInstructionBlueprint({
    ...instructions,
    rider: { ...rider, stamp: riderSummary.value.stamp },
    metadata: {
      ...metadata,
      custom: {
        ...custom,
        ...(stampPresentation.value ? { stamp_presentation: stampPresentation.value } : {}),
      },
    },
  }, false);
}

async function issueReviewedOrder(): Promise<void> {
  if (!canSubmit.value || processing.value) {
    return;
  }
  reviewIssueAvailable.value = false;
  costPreviewOpen.value = false;
  emit("reviewIssue");
  await nextTick();
  await submit();
}

function applyInstructionBlueprint(
  instructions: Record<string, unknown>,
  clearRecipient: boolean,
  preserveFeedback = false,
): void {
  interpretedPrompt.value = instructionString(instructions, [
    "metadata",
    "custom",
    "cockpit",
    "prompt",
  ]);
  interpreterVersion.value = instructionString(instructions, [
    "metadata",
    "custom",
    "cockpit",
    "parser_version",
  ]);
  const templateKey = instructionString(
    instructions,
    ["metadata", "custom", "cockpit", "template_key"],
    selectedTemplate.value,
  );

  if (props.templates.some((template) => template.key === templateKey)) {
    applyingStartingPoint.value = true;
    selectedTemplate.value = templateKey;
    applyingStartingPoint.value = false;
  }

  const rememberedVoucherType = instructionString(
    instructions,
    ["voucher_type"],
    "redeemable",
  );

  if (
    rememberedVoucherType === "redeemable" ||
    rememberedVoucherType === "payable" ||
    rememberedVoucherType === "settlement"
  ) {
    voucherType.value = rememberedVoucherType;
  }

  const rememberedCashAmount = instructionString(
    instructions,
    ["cash", "amount"],
    amount.value,
  );
  const rememberedTargetAmount = instructionString(instructions, [
    "target_amount",
  ]);
  amount.value =
    voucherType.value === "payable"
      ? rememberedTargetAmount || rememberedCashAmount
      : rememberedCashAmount;
  currency.value = instructionString(
    instructions,
    ["cash", "currency"],
    currency.value,
  );
  count.value = instructionString(instructions, ["count"], count.value);
  provider.value = instructionString(
    instructions,
    ["provider"],
    provider.value,
  );

  const mobileRecipient = instructionString(instructions, [
    "cash",
    "validation",
    "mobile",
  ]);
  const payableRecipient = instructionString(instructions, [
    "cash",
    "validation",
    "payable",
  ]);
  recipientReference.value = instructionString(
    instructions,
    ["metadata", "custom", "cockpit", "recipient_reference"],
    mobileRecipient ||
      (payableRecipient !== "required" && payableRecipient !== ""
        ? `@${payableRecipient.replace(/^@/, "")}`
        : "") ||
      recipientReference.value,
  );
  purpose.value = instructionString(
    instructions,
    ["rider", "message"],
    purpose.value,
  );
  riderMessageFormat.value = instructionContentFormat(
    instructions,
    ["rider", "message_format"],
    "plain",
  );
  selectedInputFieldValues.value = instructionStringArray(instructions, [
    "inputs",
    "fields",
  ]);
  const savedDocuments = dataGet(instructions, ["inputs", "documents"]);
  claimDocuments.value = Array.isArray(savedDocuments) ? savedDocuments.filter((entry): entry is ClaimDocument =>
    entry !== null && typeof entry === "object" && typeof entry.key === "string" && typeof entry.label === "string" && Array.isArray(entry.accept) && typeof entry.required === "boolean",
  ).map((entry) => ({ ...entry, accept: [...entry.accept] })) : [];
  // Invitation mode is durable: a template or saved/last design may turn
  // it on, but never turns it off. Only the explicit issue-action menu (see
  // setOnboardingMode) may disable it.
  if (
    dataGet(instructions, ["onboarding"]) === true ||
    instructionString(instructions, ["claim", "onboarding", "mode"]) ===
      "required"
  ) {
    onboardingEnabled.value = true;
  }

  validationSecret.value = "";
  requireMobileValidation.value =
    mobileRecipient !== "" ||
    dataGet(instructions, [
      "metadata",
      "custom",
      "cockpit",
      "template_preferences",
      "mobile_validation",
    ]) === true;
  requirePayableValidation.value = payableRecipient === "required";
  requireCountryValidation.value =
    instructionString(instructions, ["cash", "validation", "country"]) !== "";
  requireLocationValidation.value =
    instructionString(instructions, ["cash", "validation", "location"]) !== "";

  const requirements = instructionStringArray(instructions, [
    "inputs",
    "requirements",
  ]);
  verificationKyc.value = requirements.includes("kyc");
  verificationOtp.value = requirements.includes("otp");
  verificationSelfie.value = requirements.includes("selfie");

  const structuredValidation = instructionRecord(instructions, ["validation"]);
  const signature = instructionRecord(structuredValidation, ["signature"]);
  const selfie = instructionRecord(structuredValidation, ["selfie"]);
  const otp = instructionRecord(structuredValidation, ["otp"]);
  const faceMatch = instructionRecord(structuredValidation, ["face_match"]);
  const location = instructionRecord(structuredValidation, ["location"]);
  const time = instructionRecord(structuredValidation, ["time"]);
  const timeWindow = instructionRecord(time, ["window"]);

  if (location.required === true) {
    requireLocationValidation.value = true;
  }
  locationLatitude.value = instructionString(location, ["target_lat"]);
  locationLongitude.value = instructionString(location, ["target_lng"]);
  locationRadiusMeters.value = instructionString(location, ["radius_meters"], "100");

  signatureRequired.value = signature.required === true;
  signatureFailure.value = signature.on_failure === "warn" ? "warn" : "block";
  verificationSelfie.value =
    verificationSelfie.value || selfie.required === true;
  selfieFailure.value = selfie.on_failure === "warn" ? "warn" : "block";
  verificationOtp.value = verificationOtp.value || otp.required === true;
  otpFailure.value = otp.on_failure === "warn" ? "warn" : "block";
  faceMatchRequired.value = faceMatch.required === true;
  faceMatchFailure.value = faceMatch.on_failure === "warn" ? "warn" : "block";
  faceMatchConfidence.value = instructionString(
    faceMatch,
    ["min_confidence"],
    faceMatchConfidence.value,
  );
  timeValidationEnabled.value = Object.keys(time).length > 0;
  timeWindowStart.value = instructionString(
    timeWindow,
    ["start_time"],
    timeWindowStart.value,
  );
  timeWindowEnd.value = instructionString(
    timeWindow,
    ["end_time"],
    timeWindowEnd.value,
  );
  timeWindowTimezone.value = instructionString(
    timeWindow,
    ["timezone"],
    timeWindowTimezone.value,
  );
  timeLimitMinutes.value = instructionString(
    time,
    ["limit_minutes"],
    timeLimitMinutes.value,
  );
  timeTrackDuration.value =
    typeof time.track_duration === "boolean"
      ? time.track_duration
      : timeTrackDuration.value;

  riderUrl.value = instructionString(instructions, ["rider", "url"]);
  riderRedirectTimeout.value = instructionString(instructions, [
    "rider",
    "redirect_timeout",
  ]);
  riderSplashHeadline.value = "";
  riderSplash.value = instructionString(instructions, ["rider", "splash"]);
  riderSplashFormat.value = instructionContentFormat(
    instructions,
    ["rider", "splash_format"],
    riderSplash.value === "" ? "plain" : "html",
  );
  riderSplashCtaText.value = "";
  riderSplashTimeout.value = instructionString(
    instructions,
    ["rider", "splash_timeout"],
    riderSplashTimeout.value,
  );
  riderSplashMetaSanitized.value =
    dataGet(instructions, ["rider", "splash_meta", "sanitized"]) !== false;
  riderSplashMetaProfile.value = instructionString(instructions, [
    "rider",
    "splash_meta",
    "html_profile",
  ]);
  const stampSource = instructionString(instructions, [
    "rider",
    "stamp",
    "source",
  ]);
  const legacyStampSource =
    stampSource === "automatic"
      ? ""
      : stampSource || instructionString(instructions, ["rider", "og_source"]);
  riderStampArtworkSource.value = instructionStampArtworkSource(
    instructions,
    ["rider", "stamp", "artwork_source"],
    legacyStampSource,
  );
  riderStampArtworkTreatment.value = instructionStampArtworkTreatment(
    instructions,
    ["rider", "stamp", "artwork_treatment"],
  );
  riderStampCopySource.value = instructionStampCopySource(
    instructions,
    ["rider", "stamp", "copy_source"],
    legacyStampSource,
  );
  riderStampShowLogo.value =
    dataGet(instructions, ["rider", "stamp", "show_logo"]) !== false;
  riderStampShowTagline.value =
    dataGet(instructions, ["rider", "stamp", "show_tagline"]) !== false;
  riderStampClaimMarker.value = instructionStampClaimMarker(instructions, [
    "rider",
    "stamp",
    "claim_marker",
  ]);
  riderStampClaimMarkerPosition.value = instructionStampClaimMarkerPosition(
    instructions,
    ["rider", "stamp", "claim_marker_position"],
  );
  riderStampTitle.value = instructionString(instructions, [
    "rider",
    "stamp",
    "title",
  ]);
  riderStampDescription.value = instructionString(instructions, [
    "rider",
    "stamp",
    "description",
  ]);
  riderStampFit.value = instructionStampFit(instructions, [
    "rider",
    "stamp",
    "fit",
  ]);
  riderStampPosition.value = instructionStampPosition(instructions, [
    "rider",
    "stamp",
    "position",
  ]);
  riderStampScrim.value = instructionString(
    instructions,
    ["rider", "stamp", "scrim"],
    "18",
  );
  riderStampTheme.value = instructionStampTheme(instructions, [
    "rider",
    "stamp",
    "theme",
  ]);
  riderStampDesignId.value =
    instructionString(instructions, ["rider", "stamp", "design_id"]) || null;
  const hydratedStampDesignVersion = Number(
    dataGet(instructions, ["rider", "stamp", "design_version"]),
  );
  riderStampDesignVersion.value =
    Number.isInteger(hydratedStampDesignVersion) &&
    hydratedStampDesignVersion > 0
      ? hydratedStampDesignVersion
      : null;

  const savedPresentation = dataGet(instructions, ['metadata', 'custom', 'stamp_presentation']);
  stampPresentation.value = savedPresentation && typeof savedPresentation === 'object'
    ? JSON.parse(JSON.stringify(savedPresentation)) as StampPresentation : defaultStampPresentation(currentStampOption.value);

  feedbackEmail.value = instructionString(instructions, ["feedback", "email"]);
  feedbackMobile.value = instructionString(instructions, [
    "feedback",
    "mobile",
  ]);
  feedbackWebhook.value = instructionString(instructions, [
    "feedback",
    "webhook",
  ]);
  feedbackEmailEnabled.value = feedbackEmail.value !== "";
  feedbackMobileEnabled.value = feedbackMobile.value !== "";
  feedbackWebhookEnabled.value = feedbackWebhook.value !== "";
  const subscriptions = dataGet(instructions, ["feedback", "webhooks"]);
  eventSubscriptions.value = Array.isArray(subscriptions) ? subscriptions.map((subscription) => ({
    url: instructionString(subscription, ["url"]),
    events: instructionStringArray(subscription, ["events"]),
  })) : [];

  prefix.value = instructionString(instructions, ["prefix"]);
  mask.value = instructionString(instructions, ["mask"]);
  startsAt.value = instructionString(instructions, ["starts_at"]);
  expiresAt.value = instructionString(instructions, ["expires_at"]);

  const lastTtl = instructionString(instructions, ["ttl"]);
  const knownExpiryPresets = ["P12H", "P1D", "P3D", "P7D"];

  if (knownExpiryPresets.includes(lastTtl)) {
    expiryPreset.value = lastTtl as "P12H" | "P1D" | "P3D" | "P7D";
    ttl.value = "";
  } else if (lastTtl !== "") {
    expiryPreset.value = "custom";
    ttl.value = lastTtl;
  } else {
    expiryPreset.value = "none";
    ttl.value = "";
  }

  settlementRail.value = instructionString(instructions, [
    "cash",
    "settlement_rail",
  ]);
  const rememberedFeeStrategy = instructionString(instructions, [
    "cash",
    "fee_strategy",
  ]);

  if (
    rememberedFeeStrategy === "absorb" ||
    rememberedFeeStrategy === "include" ||
    rememberedFeeStrategy === "add"
  ) {
    feeStrategy.value = rememberedFeeStrategy;
  }

  const rememberedCashType = instructionString(instructions, ["cash", "type"]);
  const knownCashType = cashTypeOptions.some(
    (option) => option.value === rememberedCashType,
  );
  cashType.value =
    rememberedCashType === ""
      ? "default"
      : knownCashType
        ? rememberedCashType
        : "custom";
  customCashType.value = knownCashType ? "" : rememberedCashType;

  const rememberedMandates = instructionStringArray(instructions, [
    "cash",
    "mandates",
  ]);
  const knownMandates = new Set(mandateOptions.map((option) => option.value));
  selectedMandates.value = rememberedMandates.filter((mandate) =>
    knownMandates.has(mandate),
  );
  customMandates.value = rememberedMandates
    .filter((mandate) => !knownMandates.has(mandate))
    .join(", ");

  hydrateLastSlices(instructions);

  const rememberedClaimOutcome = instructionString(instructions, [
    "claim",
    "default_outcome",
  ]);

  if (
    rememberedClaimOutcome === "provider_disbursement" ||
    rememberedClaimOutcome === "account_funding"
  ) {
    claimOutcome.value = onboardingEnabled.value ? "account_funding" : rememberedClaimOutcome;
  }

  targetAmount.value = rememberedTargetAmount;
  rulesMinPayment.value = instructionString(instructions, [
    "rules",
    "min_payment",
  ]);
  rulesMaxPayment.value = instructionString(instructions, [
    "rules",
    "max_payment",
  ]);
  rulesAllowOverpayment.value =
    dataGet(instructions, ["rules", "allow_overpayment"]) === true;
  rulesAutoCloseOnFullPayment.value =
    dataGet(instructions, ["rules", "auto_close_on_full_payment"]) !== false;

  const execution = instructionRecord(instructions, ["execution"]);
  philhealthSettlement.value = instructionString(execution, ["schema"]) === "voucher.execution.v2"
    && instructionString(execution, ["settlement", "driver"]) === "philhealth-bst";
  settlementRepayment.value = instructionString(instructions, ["rules", "settlement_mode"]) === "disburse_then_repay";
  settlementWorkflowChosen.value = settlementRepayment.value || instructionString(instructions, ["execution", "metadata", "settlement_workflow"]) === 'collect_for_settlement' || philhealthSettlement.value;
  feeBearer.value = instructionString(instructions, ["fee_bearer"]) === "payer" ? "payer" : "issuer";
  valueFlowDestination.value =
    instructionString(instructions, ["value_flow", "destination"]) ||
    instructionString(instructions, ["execution", "value_flow", "destination"]) ||
    instructionString(instructions, ["execution", "metadata", "value_flow", "destination"]) || "";
  const storedValuePolicy = instructionRecord(instructions, ["stored_value"]);
  const compiledStoredValuePolicy = instructionRecord(execution, [
    "metadata",
    "stored_value",
  ]);
  reusableBalance.value =
    dataGet(storedValuePolicy, ["enabled"]) === true ||
    instructionString(execution, ["driver"]) === "stored_value";
  storedValueReplenishable.value =
    dataGet(storedValuePolicy, ["replenishable"]) === true ||
    dataGet(compiledStoredValuePolicy, ["replenishable"]) === true;
  const rememberedMaximumBalance =
    instructionString(storedValuePolicy, ["maximum_balance"]) ||
    minorToMajorInstructionValue(
      dataGet(compiledStoredValuePolicy, ["max_balance"]),
    );
  const rememberedOtpAbove =
    instructionString(storedValuePolicy, ["otp_required_above"]) ||
    minorToMajorInstructionValue(
      dataGet(compiledStoredValuePolicy, ["otp_required_above"]),
    );
  storedValueMaximumBalance.value =
    rememberedMaximumBalance || formatSliceAmount(normalizedPayCodeAmount());
  storedValueOtpAbove.value = rememberedOtpAbove;
  includeExecutionInstruction.value = Object.keys(execution).length > 0;
  executionSchema.value = instructionString(
    execution,
    ["schema"],
    executionSchema.value,
  );
  executionDriver.value = instructionString(
    execution,
    ["driver"],
    executionDriver.value,
  );
  executionMode.value = instructionString(execution, ["mode"]);
  executionPipeline.value = instructionStringArray(execution, [
    "pipeline",
  ]).join(", ");
  executionFallback.value = instructionString(execution, ["fallback"]);
  executionVisibility.value = instructionStringArray(execution, [
    "visibility",
  ]).join(", ");
  executionMetadata.value = instructionString(execution, [
    "metadata",
    "operator_note",
  ]);

  metadataFlowType.value = instructionString(instructions, [
    "metadata",
    "flow_type",
  ]);
  metadataIssuerId.value = "";
  if (clearRecipient) {
    recipientReference.value = "";
    validationSecret.value = "";
    if (!preserveFeedback) {
      feedbackEmail.value = "";
      feedbackMobile.value = "";
      feedbackWebhook.value = "";
      feedbackEmailEnabled.value = false;
      feedbackMobileEnabled.value = false;
      feedbackWebhookEnabled.value = false;
    }
    startsAt.value = "";
    expiresAt.value = "";
  }
}

function hydrateLastSlices(instructions: Record<string, unknown>): void {
  const rememberedSlices = dataGet(instructions, ["metadata", "slices"]);
  const rememberedMode = instructionString(instructions, [
    "cash",
    "slice_mode",
  ]);

  if (Array.isArray(rememberedSlices) && rememberedSlices.length > 0) {
    sliceMode.value = "named";
    namedClaimSlices.value = rememberedSlices.map((slice, index) => {
      const item =
        typeof slice === "object" && slice !== null
          ? (slice as Record<string, unknown>)
          : {};

      return {
        id: instructionString(item, ["id"], namedClaimSliceId(index)),
        amount: instructionString(item, ["amount"], "0"),
        description: instructionString(
          item,
          ["description"],
          defaultFixedSliceDescription(index),
        ),
        tag: instructionString(item, ["tag"]),
        claim_on: instructionString(item, ["claim_on"]),
        claim_by: instructionString(item, ["claim_by"]),
      };
    });
    slices.value = String(namedClaimSlices.value.length);
    maxSlices.value = String(namedClaimSlices.value.length);
    minWithdrawal.value = instructionString(
      instructions,
      ["cash", "min_withdrawal"],
      String(issuerDefaultMinimumWithdrawal),
    );

    return;
  }

  if (rememberedMode === "fixed") {
    const rememberedCount = Math.max(
      1,
      Number(instructionString(instructions, ["cash", "slices"], "1")),
    );

    sliceMode.value = "fixed";
    slices.value = String(rememberedCount);
    maxSlices.value = String(rememberedCount);
    minWithdrawal.value = String(issuerDefaultMinimumWithdrawal);
    namedClaimSlices.value = equalFixedNamedClaimSlices(rememberedCount);

    return;
  }

  if (rememberedMode === "open") {
    sliceMode.value = "open";
    slices.value = "1";
    maxSlices.value = instructionString(
      instructions,
      ["cash", "max_slices"],
      "2",
    );
    minWithdrawal.value = instructionString(
      instructions,
      ["cash", "min_withdrawal"],
      String(issuerDefaultMinimumWithdrawal),
    );
    namedClaimSlices.value = defaultOpenNamedClaimSlices();

    return;
  }

  sliceMode.value = "whole";
  slices.value = "1";
  maxSlices.value = "1";
  minWithdrawal.value = String(issuerDefaultMinimumWithdrawal);
  namedClaimSlices.value = defaultWholeNamedClaimSlices();
}

function minorToMajorInstructionValue(value: unknown): string {
  const minor = Number(value);

  return Number.isFinite(minor) && minor >= 0
    ? formatSliceAmount(minor / 100)
    : "";
}

const routeUrl = computed<string | null>(() =>
  stringValue(props.mutationContract?.route_url),
);
const routeName = computed<string>(
  () => stringValue(props.mutationContract?.route) ?? "not-loaded",
);
const claimPreviewRouteUrl = computed<string | null>(() =>
  stringValue(props.claimPreviewContract?.route_url),
);
const allowedMethods = computed<string[]>(() => {
  if (!Array.isArray(props.mutationContract?.allowed_methods)) {
    return [];
  }

  return props.mutationContract.allowed_methods
    .map((method) => method.toUpperCase())
    .filter((method) => method.length > 0);
});

const defaultFeedbackEmail = computed<string>(
  () => stringValue(props.feedbackDefaults?.email)?.trim().toLowerCase() ?? "",
);
const defaultFeedbackMobile = computed<string>(() =>
  normalizePhilippineMobile(stringValue(props.feedbackDefaults?.mobile) ?? ""),
);
const defaultFeedbackWebhook = computed<string>(
  () => stringValue(props.feedbackDefaults?.webhook)?.trim() ?? "",
);

const feedbackDestinations = computed<FeedbackDestinations>({
  get: () => ({
    email: feedbackEmail.value.trim().toLowerCase(),
    mobile: normalizePhilippineMobile(feedbackMobile.value),
    webhook: feedbackWebhook.value.trim(),
  }),
  set: (destinations) => {
    feedbackEmail.value = destinations.email;
    feedbackMobile.value = destinations.mobile;
    feedbackWebhook.value = destinations.webhook;
  },
});

const feedbackDestinationDefaults = computed<Partial<FeedbackDestinations>>(
  () => ({
    email: defaultFeedbackEmail.value,
    mobile: defaultFeedbackMobile.value,
    webhook: defaultFeedbackWebhook.value,
  }),
);

const feedbackUnavailableReasons = computed<
  Partial<Record<FeedbackChannel, string>>
>(() => ({
  ...(capabilityUnavailable("feedback.email")
    ? {
        email: capabilityReason(
          "feedback.email",
          "Email delivery is unavailable.",
        ),
      }
    : {}),
  ...(capabilityUnavailable("feedback.sms")
    ? {
        mobile: capabilityReason(
          "feedback.sms",
          "SMS delivery is unavailable.",
        ),
      }
    : {}),
  ...(capabilityUnavailable("feedback.webhook")
    ? {
        webhook: capabilityReason(
          "feedback.webhook",
          "Webhook delivery is unavailable.",
        ),
      }
    : {}),
}));

const feedbackEmailError = computed<string | null>(() => {
  const email = feedbackEmail.value.trim();

  if (email === "") {
    return feedbackEmailEnabled.value
      ? "Email updates are selected. Enter a valid email address."
      : null;
  }

  return isValidEmail(email) ? null : "Enter a valid email address.";
});

const normalizedFeedbackMobile = computed<string>(() =>
  normalizePhilippineMobile(feedbackMobile.value),
);

const feedbackMobileError = computed<string | null>(() => {
  if (fieldError("feedback.mobile")) return fieldError("feedback.mobile");
  const mobile = feedbackMobile.value.trim();

  if (mobile === "") {
    return feedbackMobileEnabled.value
      ? "Mobile updates are selected. Enter a Philippine mobile number."
      : null;
  }

  return normalizedFeedbackMobile.value === ""
    ? "Use a valid PH mobile number, e.g. 09173011987 or +639173011987."
    : null;
});

const feedbackWebhookError = computed<string | null>(() => {
  const webhook = feedbackWebhook.value.trim();

  if (webhook === "") {
    return feedbackWebhookEnabled.value
      ? "Webhook updates are selected. Enter a webhook URL."
      : null;
  }

  return isValidWebhookUrl(webhook)
    ? null
    : "Use an http(s) webhook URL. javascript:, data:, and mailto: are blocked.";
});

const feedbackValidationErrors = computed<string[]>(() => {
  return [
    feedbackEmailError.value,
    feedbackMobileError.value,
    feedbackWebhookError.value,
    eventWebhookError.value,
    ...feedbackTokenErrors.value,
  ].filter((error): error is string => error !== null);
});

const feedbackValid = computed<boolean>(() => {
  return feedbackValidationErrors.value.length === 0;
});

const locationRuleError = computed<string | null>(() => {
  if (!requireLocationValidation.value) {
    return null;
  }

  const latitude = Number(locationLatitude.value);
  const longitude = Number(locationLongitude.value);
  const radius = Number(locationRadiusMeters.value);

  if (
    String(locationLatitude.value).trim() === "" ||
    String(locationLongitude.value).trim() === "" ||
    !Number.isFinite(latitude) ||
    !Number.isFinite(longitude) ||
    latitude < -90 || latitude > 90 ||
    longitude < -180 || longitude > 180 ||
    (latitude === 0 && longitude === 0)
  ) {
    return "Choose an allowed location with valid coordinates before issuing.";
  }

  if (!Number.isInteger(radius) || radius < 1 || radius > 100000) {
    return "Enter an allowed radius from 1 to 100,000 meters.";
  }

  return null;
});

const locationTestResult = computed<string | null>(() => {
  if (locationRuleError.value !== null ||
    String(locationTestLatitude.value).trim() === "" ||
    String(locationTestLongitude.value).trim() === "") {
    return null;
  }

  const latitude = Number(locationTestLatitude.value);
  const longitude = Number(locationTestLongitude.value);
  if (!Number.isFinite(latitude) || !Number.isFinite(longitude) ||
    latitude < -90 || latitude > 90 || longitude < -180 || longitude > 180) {
    return "Enter valid test coordinates.";
  }

  const radians = Math.PI / 180;
  const deltaLatitude = (latitude - Number(locationLatitude.value)) * radians;
  const deltaLongitude = (longitude - Number(locationLongitude.value)) * radians;
  const arc = Math.sin(deltaLatitude / 2) ** 2 +
    Math.cos(Number(locationLatitude.value) * radians) *
    Math.cos(latitude * radians) * Math.sin(deltaLongitude / 2) ** 2;
  const distance = 6371000 * 2 * Math.atan2(Math.sqrt(arc), Math.sqrt(1 - arc));

  return distance <= Number(locationRadiusMeters.value)
    ? "Inside the allowed area"
    : "Outside the allowed area";
});

const timeWindowError = computed<string | null>(() => {
  if (!timeValidationEnabled.value) {
    return null;
  }

  if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(timeWindowStart.value) ||
    !/^([01]\d|2[0-3]):[0-5]\d$/.test(timeWindowEnd.value) ||
    timeWindowStart.value === timeWindowEnd.value) {
    return "Choose different start and end times for the daily claim window.";
  }

  try {
    new Intl.DateTimeFormat("en", { timeZone: timeWindowTimezone.value });
  } catch {
    return "Choose a valid IANA time zone, such as Asia/Manila.";
  }

  if (timeTrackDuration.value && (!Number.isInteger(Number(timeLimitMinutes.value)) ||
    Number(timeLimitMinutes.value) < 1 || Number(timeLimitMinutes.value) > 1440)) {
    return "Enter a duration limit from 1 to 1,440 minutes.";
  }

  return null;
});

const timeTestResult = computed<string | null>(() => {
  if (timeWindowError.value !== null || timeTestValue.value === "") {
    return null;
  }

  const minutes = (value: string): number => {
    const [hours, minute] = value.split(":").map(Number);
    return hours * 60 + minute;
  };
  const start = minutes(timeWindowStart.value);
  const end = minutes(timeWindowEnd.value);
  const test = minutes(timeTestValue.value);
  if (!Number.isFinite(test)) {
    return "Choose a valid test time.";
  }

  const allowed = start < end
    ? test >= start && test <= end
    : test >= start || test <= end;

  return allowed ? "Allowed claim time" : "Blocked outside the claim window";
});

function useCurrentLocation(): void {
  locationLookupError.value = null;
  if (typeof navigator === "undefined" || !navigator.geolocation) {
    locationLookupError.value = "Location is unavailable in this browser. Enter coordinates instead.";
    return;
  }

  navigator.geolocation.getCurrentPosition(
    (position): void => {
      locationLatitude.value = String(position.coords.latitude);
      locationLongitude.value = String(position.coords.longitude);
    },
    (): void => {
      locationLookupError.value = "Location permission was not granted. Enter coordinates instead.";
    },
    { enableHighAccuracy: true, timeout: 10000 },
  );
}

watch(feedbackEmail, (): void => {
  feedbackEmailEnabled.value = feedbackEmail.value.trim() !== "";
});

watch(feedbackMobile, (): void => {
  feedbackMobileEnabled.value = feedbackMobile.value.trim() !== "";
});

watch(feedbackWebhook, (): void => {
  feedbackWebhookEnabled.value = feedbackWebhook.value.trim() !== "";
});

const selectedUnavailableCapabilities = computed<
  CockpitInstructionCapabilityReadiness[]
>(() => {
  const selected = new Set<string>();

  selectedInputFields.value.forEach((field) => {
    const capability = inputFieldCapability(field);

    if (capability !== null) {
      selected.add(capability);
    }
  });

  if (requireLocationValidation.value) {
    selected.add("location");
  }

  if (effectiveVerificationKyc.value) {
    selected.add("kyc");
  }

  if (effectiveVerificationOtp.value) {
    selected.add("otp");
  }

  if (verificationSelfie.value) {
    selected.add("selfie");
  }

  if (signatureRequired.value) {
    selected.add("signature");
  }

  if (normalizedFeedbackMobile.value !== "") {
    selected.add("feedback.sms");
  }

  if (feedbackEmail.value.trim() !== "") {
    selected.add("feedback.email");
  }

  if (feedbackWebhook.value.trim() !== "") {
    selected.add("feedback.webhook");
  }

  if (reusableBalance.value) {
    selected.add("stored_value");
  }

  return [...selected]
    .map((key) => capabilityReadiness(key))
    .filter(
      (capability): capability is CockpitInstructionCapabilityReadiness =>
        capability?.issuance_allowed === false,
    );
});

const canSubmit = computed<boolean>(() => {
  const normalizedAmount = Number(amount.value);
  const payableAmountIsValid =
    voucherType.value !== "payable" ||
    (Number.isFinite(normalizedAmount) && normalizedAmount > 0);
  const normalizedTargetAmount = Number(targetAmount.value);
  const settlementTargetIsValid =
    voucherType.value !== "settlement" ||
    (Number.isFinite(normalizedTargetAmount) && normalizedTargetAmount > 0);
  const principalMinor = Math.round(normalizedAmount * 100);
  const targetMinor = Math.round(normalizedTargetAmount * 100);
  const installmentMinor = Math.round(Number(rulesMinPayment.value) * 100);
  const settlementScheduleIsValid = !settlementRepayment.value || voucherType.value !== 'settlement' ||
    (principalMinor > 0 && targetMinor >= principalMinor && installmentMinor > 0 && targetMinor % installmentMinor === 0);

  return (
    props.mutationContract?.runtime_enabled === true &&
    !invoiceUploading.value && invoiceError.value === "" &&
    claimDocumentsValid.value &&
    (!selectedInputFields.value.includes("documents") || (documentPricingCurrent.value && livePricingEstimate.value?.charges?.some((charge) => charge.catalog_item_reference === "inputs.fields.documents") === true)) &&
    !publicIssuancePaused.value &&
    routeUrl.value !== null &&
    (!props.turnstile?.enabled || props.turnstileToken !== "") &&
    allowedMethods.value.includes("POST") &&
    selectedUnavailableCapabilities.value.length === 0 &&
    payeePolicy.value.issuable &&
    feedbackValid.value &&
    locationRuleError.value === null &&
    timeWindowError.value === null &&
    expirationValidationError.value === null &&
    namedClaimSliceValidationMessage.value === null &&
    storedValuePolicyError.value === null &&
    valueFlowValid.value &&
    valueUseModeError.value === null &&
    claimRecipientError.value === null &&
    settlementRailSelectionError.value === null &&
    specializedJourneyReady.value &&
    (specializedJourney.value === null || (voucherType.value === 'redeemable' && count.value === '1' && claimOutcome.value === 'provider_disbursement')) &&
    payableAmountIsValid &&
    settlementTargetIsValid &&
    settlementScheduleIsValid &&
    (selectedTemplate.value !== 'loan' || (voucherType.value === 'settlement' && settlementRepayment.value)) &&
    (voucherType.value !== 'settlement' || settlementWorkflowChosen.value) &&
    (!philhealthSettlement.value || (valueFlowDestination.value !== "" && selectedInputFields.value.length > 0)) &&
    onDemandFundingProjection.value === null &&
    !reserveProgress.blocking.value &&
    (!isAccountFundingClaim.value || sliceMode.value === "whole")
  );
});

const canGenerateClaimPreview = computed<boolean>(() => {
  const normalizedAmount = Number(amount.value);

  return (
    claimPreviewRouteUrl.value !== null &&
    claimDocumentsValid.value &&
    !previewProcessing.value &&
    Number.isFinite(normalizedAmount) &&
    (normalizedAmount > 0 || (philhealthSettlement.value && Number(targetAmount.value) > 0)) &&
    (!isSettlementVoucher.value || (settlementWorkflowChosen.value && Number(targetAmount.value) > 0
      && (!settlementRepayment.value || settlementInstallmentRemainder.value === 0 && Number(rulesMinPayment.value) > 0))) &&
    (!philhealthSettlement.value || (valueFlowDestination.value !== "" && selectedInputFields.value.length > 0)) &&
    payeePolicy.value.issuable &&
    feedbackValid.value &&
    locationRuleError.value === null &&
    timeWindowError.value === null &&
    expirationValidationError.value === null &&
    namedClaimSliceValidationMessage.value === null &&
    storedValuePolicyError.value === null &&
    valueFlowValid.value &&
    valueUseModeError.value === null &&
    claimRecipientError.value === null &&
    settlementRailSelectionError.value === null
  );
});

const isAccountFundingClaim = computed<boolean>(
  () => claimOutcome.value === "account_funding",
);

const storedValueCapability = computed(() =>
  capabilityReadiness("stored_value"),
);
const storedValueAvailable = computed<boolean>(() => {
  return (
    storedValueCapability.value?.issuance_allowed === true &&
    voucherType.value === "redeemable" &&
    !isAccountFundingClaim.value &&
    !onboardingEnabled.value
  );
});
const storedValueUnavailableReason = computed<string>(() => {
  if (voucherType.value !== "redeemable") {
    return "Reusable Balance is available only for Disburse Pay Codes.";
  }

  if (isAccountFundingClaim.value) {
    return "Account Funding and Reusable Balance cannot be combined.";
  }

  if (onboardingEnabled.value) {
    return "Invitation ownership for Reusable Balance is not commissioned yet.";
  }

  return (
    storedValueCapability.value?.reason ??
    "Reusable Balance is unavailable until its durable wallet engine is commissioned."
  );
});
const normalizedStoredValueMaximumBalance = computed<number>(() => {
  const configured = Number(storedValueMaximumBalance.value);

  return Number.isFinite(configured) && configured > 0
    ? configured
    : normalizedPayCodeAmount();
});
const normalizedStoredValueOtpAbove = computed<number | null>(() => {
  if (storedValueOtpAbove.value.trim() === "") {
    return null;
  }

  const configured = Number(storedValueOtpAbove.value);

  return Number.isFinite(configured) && configured >= 0 ? configured : null;
});
const storedValuePolicyError = computed<string | null>(() => {
  if (!reusableBalance.value) {
    return null;
  }

  if (!storedValueAvailable.value) {
    return storedValueUnavailableReason.value;
  }

  if (
    normalizedStoredValueMaximumBalance.value + 0.0001 <
    normalizedPayCodeAmount()
  ) {
    return "Maximum balance cannot be lower than the starting balance.";
  }

  if (
    normalizedStoredValueOtpAbove.value !== null &&
    normalizedStoredValueOtpAbove.value >
      normalizedStoredValueMaximumBalance.value
  ) {
    return "OTP threshold cannot be higher than the maximum balance.";
  }

  return null;
});

const valueUseModeError = computed<string | null>(() =>
  voucherType.value === "payable" && (sliceMode.value !== "whole" || reusableBalance.value)
    ? "Collect Pay Codes use one collection target. Choose Whole Amount before issuing."
    : null,
);

const claimRecipientError = computed<string | null>(() => {
  if (
    !isAccountFundingClaim.value ||
    ["anyone", "mobile"].includes(payeeType.value)
  ) {
    return null;
  }

  return "Account Funding recipients must be CASH or a verified Philippine mobile.";
});

const campaignContextAvailable = computed<boolean>(() => {
  return (
    props.campaignContext?.status === "available" &&
    props.campaignContext?.authorized === true &&
    props.campaignContext?.read_only !== false &&
    props.campaignContext?.mutates_campaign !== true
  );
});

const resultCode = computed<string | null>(() => {
  return stringValue(dataGet(lastResponse.value, ["result", "code"]));
});

const resultStampProvider = computed<string>(() => {
  return (
    stringValue(dataGet(lastResponse.value, ["result", "stamp_provider"])) ??
    "manual"
  );
});

const resultAmount = computed<string | number>(() => {
  const issuedAmount = dataGet(lastResponse.value, ["result", "amount"]);

  return typeof issuedAmount === "string" || typeof issuedAmount === "number"
    ? issuedAmount
    : amount.value;
});

const resultCurrency = computed<string>(() => {
  return (
    stringValue(dataGet(lastResponse.value, ["result", "currency"])) ??
    currency.value
  );
});

const resultClaimOutcome = computed<string>(
  () =>
    stringValue(dataGet(lastResponse.value, ["result", "claim", "outcome"])) ??
    "provider_disbursement",
);

const isAccountFundingResult = computed<boolean>(
  () => resultClaimOutcome.value === "account_funding",
);

const cockpitDetailUrl = computed<string | null>(() => {
  return stringValue(
    dataGet(lastResponse.value, ["result", "links", "cockpit_detail"]),
  );
});

const collectionAttemptUrl = computed<string | null>(() => {
  return stringValue(
    dataGet(lastResponse.value, ["result", "links", "collection_attempt"]),
  );
});

const publicPaymentUrl = computed<string | null>(() => {
  const path = stringValue(
    dataGet(lastResponse.value, ["result", "links", "payment"]),
  );

  if (path === null || typeof window === "undefined") {
    return path;
  }

  return new URL(path, window.location.origin).toString();
});

const beneficiaryRedeemUrl = computed<string | null>(() => {
  return stringValue(
    dataGet(lastResponse.value, ["result", "links", "redeem"]),
  );
});

const beneficiaryRedeemPath = computed<string | null>(() => {
  return stringValue(
    dataGet(lastResponse.value, ["result", "links", "redeem_path"]),
  );
});

const beneficiaryClaimQr = computed<string | null>(() => {
  return stringValue(
    dataGet(lastResponse.value, ["result", "links", "claim_qr"]),
  );
});

const beneficiaryQrArtifacts = computed<XChangePayCodeQrArtifacts | null>(
  () => {
    const directClaim = qrArtifactValue(
      dataGet(lastResponse.value, [
        "result",
        "links",
        "qr_artifacts",
        "direct_claim",
      ]),
    );
    const claimEntry = qrArtifactValue(
      dataGet(lastResponse.value, [
        "result",
        "links",
        "qr_artifacts",
        "claim_entry",
      ]),
    );

    return directClaim && claimEntry
      ? { direct_claim: directClaim, claim_entry: claimEntry }
      : null;
  },
);

const beneficiaryShareCardUrl = computed<string | null>(() => {
  return stringValue(
    dataGet(lastResponse.value, ["result", "links", "share_card"]),
  );
});

const beneficiaryClaimUrl = computed<string | null>(() => {
  if (beneficiaryRedeemUrl.value !== null) {
    return beneficiaryRedeemUrl.value;
  }

  if (beneficiaryRedeemPath.value === null || typeof window === "undefined") {
    return beneficiaryRedeemPath.value;
  }

  return `${window.location.origin}${beneficiaryRedeemPath.value}`;
});

const beneficiaryClaimRouteLabel = computed<string>(() => {
  const value = beneficiaryClaimUrl.value ?? beneficiaryRedeemPath.value ?? "";

  if (value.includes("/x/claim/") && value.includes("/experience")) {
    return "Claim experience URL";
  }

  if (value.includes("/disburse")) {
    return "Legacy disburse URL";
  }

  return "Beneficiary URL";
});

const generationStatusLabel = computed<string>(() => {
  if (resultCode.value !== null) {
    return "Generation complete";
  }

  return "Operator-safe result received";
});

const generationSummary = computed<
  Array<{ label: string; value: string; detail: string }>
>(() => {
  return [
    {
      label: "Pay Code",
      value: resultCode.value ?? "received",
      detail: "Generated by the existing x-change issuance handoff.",
    },
    {
      label: isAccountFundingResult.value ? "Claim path" : "Beneficiary URL",
      value: isAccountFundingResult.value
        ? "Account Funding"
        : beneficiaryClaimUrl.value !== null
          ? "ready to copy"
          : "not returned",
      detail: isAccountFundingResult.value
        ? "The whole Pay Code amount can be added to one authenticated Account."
        : beneficiaryClaimUrl.value !== null
          ? "Manual distribution only; no delivery was sent."
          : "No full claim URL was included in the operator response.",
    },
    {
      label: "Pricing",
      value:
        pricingPreflight.value !== null
          ? displayValue(pricingPreflight.value.status)
          : "not returned",
      detail:
        pricingPreflight.value !== null
          ? `${displayValue(pricingPreflight.value.currency, "PHP")} ${displayValue(pricingPreflight.value.total, "0")} total`
          : "No pricing preflight was included in the operator response.",
    },
    {
      label: "Funding",
      value:
        fundingPreflight.value !== null
          ? displayValue(fundingPreflight.value.status)
          : "not returned",
      detail:
        fundingPreflight.value !== null
          ? `${displayValue(fundingPreflight.value.authority)} · ${displayValue(fundingPreflight.value.sync_status)}`
          : "No funding preflight was included in the operator response.",
    },
    {
      label: "Activity",
      value:
        activityRuntime.value !== null
          ? displayValue(activityRuntime.value.status)
          : "not returned",
      detail:
        activityRuntime.value?.presentation_only === true
          ? "Presentation-only activity status; no downstream delivery is implied."
          : "No durable activity status was included in the operator response.",
    },
  ];
});

const downstreamHandoffSummary = computed<
  Array<{ label: string; status: string; detail: string }>
>(() => {
  return [
    {
      label: "Journal",
      status:
        stringValue(
          dataGet(lastResponse.value, ["activity", "journal_handoff_status"]),
        ) ??
        stringValue(
          dataGet(lastResponse.value, [
            "activity",
            "metadata",
            "journal_handoff",
            "status",
          ]),
        ) ??
        "not wired",
      detail: "Journal evidence remains separately configured.",
    },
    {
      label: "Action",
      status:
        stringValue(
          dataGet(lastResponse.value, ["activity", "action_handoff_status"]),
        ) ??
        stringValue(
          dataGet(lastResponse.value, [
            "activity",
            "metadata",
            "action_handoff",
            "status",
          ]),
        ) ??
        "not wired",
      detail:
        "Action continuation remains presentation-only unless explicitly enabled.",
    },
    {
      label: "Feedback",
      status:
        stringValue(
          dataGet(lastResponse.value, ["activity", "feedback_handoff_status"]),
        ) ??
        stringValue(
          dataGet(lastResponse.value, [
            "activity",
            "metadata",
            "feedback_handoff",
            "status",
          ]),
        ) ??
        "not wired",
      detail: "Feedback delivery is not sent by this result card.",
    },
  ];
});

const pricingPreflight =
  computed<CockpitQuickGenerateRuntimePricingPreflight | null>(() => {
    return objectValue(
      dataGet(lastResponse.value, ["preflight", "pricing"]),
    ) as CockpitQuickGenerateRuntimePricingPreflight | null;
  });

const issuedCostEstimate = computed<PayCodeCostEstimate | null>(() => {
  return objectValue(
    dataGet(lastResponse.value, ["result", "issue_cost"]),
  ) as PayCodeCostEstimate | null;
});

const fundingPreflight =
  computed<CockpitQuickGenerateRuntimeFundingPreflight | null>(() => {
    return objectValue(
      dataGet(lastResponse.value, ["preflight", "funding"]),
    ) as CockpitQuickGenerateRuntimeFundingPreflight | null;
  });

const draftRuntime = computed<CockpitQuickGenerateRuntimeDraft | null>(() => {
  return objectValue(
    dataGet(lastResponse.value, ["draft"]),
  ) as CockpitQuickGenerateRuntimeDraft | null;
});

const activityRuntime = computed<CockpitQuickGenerateRuntimeActivity | null>(
  () => {
    return objectValue(
      dataGet(lastResponse.value, ["activity"]),
    ) as CockpitQuickGenerateRuntimeActivity | null;
  },
);

const campaignAttribution =
  computed<CockpitQuickGenerateCampaignAttribution | null>(() => {
    return objectValue(
      dataGet(lastResponse.value, ["campaign_attribution"]),
    ) as CockpitQuickGenerateCampaignAttribution | null;
  });

const campaignAttributionAvailable = computed<boolean>(() => {
  return (
    campaignAttribution.value?.status === "available" &&
    campaignAttribution.value?.available === true &&
    campaignAttribution.value?.read_only !== false &&
    campaignAttribution.value?.mutates_campaign !== true
  );
});

const postIssuanceNavigation =
  computed<CockpitQuickGeneratePostIssuanceNavigation | null>(() => {
    return objectValue(
      dataGet(lastResponse.value, ["post_issuance_navigation"]),
    ) as CockpitQuickGeneratePostIssuanceNavigation | null;
  });

const postIssuanceNavigationItems = computed<
  CockpitQuickGeneratePostIssuanceNavigationItem[]
>(() => {
  if (!Array.isArray(postIssuanceNavigation.value?.items)) {
    return [];
  }

  return postIssuanceNavigation.value.items
    .map((item): CockpitQuickGeneratePostIssuanceNavigationItem | null =>
      sanitizePostIssuanceNavigationItem(item),
    )
    .filter(
      (item): item is CockpitQuickGeneratePostIssuanceNavigationItem =>
        item !== null,
    );
});

const fundingWorkspaceUrl = computed<string | null>(() => {
  const item = postIssuanceNavigationItems.value.find(
    (candidate) =>
      candidate.key === "account_funding" && candidate.enabled === true,
  );

  return stringValue(item?.href);
});

const campaignReturnNavigationItems = computed<
  CockpitQuickGeneratePostIssuanceNavigationItem[]
>(() => {
  if (!campaignAttributionAvailable.value) {
    return [];
  }

  return postIssuanceNavigationItems.value.filter((item) => {
    const key = stringValue(item.key) ?? "";

    return key.startsWith("campaign_");
  });
});

const canRefreshReadModel = computed<boolean>(() => {
  return lastResponse.value !== null && !processing.value;
});

const selectedTemplateName = computed<string>(() => {
  return (
    props.templates.find((template) => template.key === selectedTemplate.value)
      ?.name ?? selectedTemplate.value
  );
});

const currentTemplateName = computed<string>(
  () => activeSavedTemplate.value?.name ?? selectedTemplateName.value,
);

const canvasInstructionKeys = computed<string[]>(() => {
  const keys = selectedInputFields.value.map((field) => `input.${field}`);

  if (effectiveMobileValidation.value && payeeRequiresMobile.value) {
    keys.push("validation.mobile");
  }

  if (effectiveVerificationOtp.value) {
    keys.push("validation.otp");
  }

  if (effectiveVerificationKyc.value) {
    keys.push("validation.identity");
  }

  if (verificationSelfie.value) {
    keys.push("validation.selfie");
  }

  if (signatureRequired.value) {
    keys.push("validation.signature");
  }

  if (requireLocationValidation.value) {
    keys.push("validation.location");
  }

  if (timeValidationEnabled.value) {
    keys.push("validation.time");
  }

  if (sliceMode.value !== "whole") {
    keys.push("claim.multiple");
  }

  return [...new Set(keys)];
});

const canvasExpiryLabel = computed<string>(() => {
  if (expiresAt.value.trim() !== "") {
    return `Expires ${expiresAt.value.trim().replace("T", " ")}`;
  }

  if (ttl.value.trim() !== "") {
    return `Duration: ${ttl.value.trim()}`;
  }

  if (expiryPreset.value === "none") {
    return "No Expiration";
  }

  const labels: Record<string, string> = {
    P12H: "12 Hours",
    P1D: "1 Day",
    P3D: "3 Days",
    P7D: "7 Days",
    custom: `${expiryCustomDays.value || "Custom"} Days`,
  };

  return labels[expiryPreset.value] ?? expiryPreset.value;
});

const isPayableVoucher = computed<boolean>(
  () => voucherType.value === "payable",
);
const isSettlementVoucher = computed<boolean>(
  () => voucherType.value === "settlement",
);
const amountFieldLabel = computed<string>(() =>
  philhealthSettlement.value ? "Disbursement Amount" : (isPayableVoucher.value ? "Amount to Collect" : isSettlementVoucher.value && settlementRepayment.value ? "Amount to Disburse" : "Amount"),
);
const amountFieldHelp = computed<string>(() =>
  philhealthSettlement.value
    ? "This workflow collects the target amount after review; no value is disbursed to the patient."
    : isPayableVoucher.value
    ? "Amount to be collected from the payer. Not funded upfront."
    : "Value the recipient can claim. Select the field to open the calculator.",
);
const amountFieldError = computed<string | null>(() => {
  if (fieldError("cash.amount")) return fieldError("cash.amount");
  if (!isPayableVoucher.value) {
    return null;
  }

  const normalizedAmount = Number(amount.value);

  return Number.isFinite(normalizedAmount) && normalizedAmount > 0
    ? null
    : "The amount to collect must be greater than zero.";
});
const targetAmountError = computed<string | null>(() => {
  if (!isSettlementVoucher.value) {
    return null;
  }

  const normalizedTargetAmount = Number(targetAmount.value);

  return Number.isFinite(normalizedTargetAmount) && normalizedTargetAmount > 0
    ? null
    : "The target value must be greater than zero.";
});

const onboardingOtpEnforced = computed<boolean>(() => {
  return (
    onboardingEnabled.value &&
    (props.onboardingOtpRequired !== false || payeeType.value === "mobile")
  );
});

const effectiveVerificationOtp = computed<boolean>(
  () =>
    verificationOtp.value ||
    onboardingOtpEnforced.value ||
    payeeRequiresMobile.value,
);

const effectiveVerificationKyc = computed<boolean>(
  () => verificationKyc.value || faceMatchRequired.value,
);

const effectiveMobileValidation = computed<boolean>(
  () => requireMobileValidation.value || payeeRequiresMobile.value,
);

const mobileValidationSelection = computed<boolean>({
  get: () => effectiveMobileValidation.value,
  set: (selected): void => {
    if (!payeeRequiresMobile.value) {
      requireMobileValidation.value = selected;
    }
  },
});

const otpSelection = computed<boolean>({
  get: () => effectiveVerificationOtp.value,
  set: (selected): void => {
    if (!payeeRequiresMobile.value && !onboardingOtpEnforced.value) {
      verificationOtp.value = selected;
    }
  },
});

const effectiveValidationSecret = computed<string>(() =>
  payeeRequiresSecret.value
    ? (payeePolicy.value.normalizedValue ?? "")
    : validationSecret.value.trim(),
);

// The only place allowed to disable Invitation mode explicitly. Templates,
// saved templates, and Repeat Last only ever durably turn it on (see
// applyTemplateDefaults/applyInstructionBlueprint), so choosing the Pay Code
// issue action requires this deliberate operator action.
function setOnboardingMode(enabled: boolean): void {
  if (!enabled && onboardingEnabled.value) {
    // While Invitation mode is on, selectedInputFields projects Name,
    // Email, Mobile, and (when applicable) OTP on top of whatever is
    // canonically selected — those projected fields may never have been
    // written back into selectedInputFieldValues (e.g. after Blank
    // replaced it with an empty array). Materialize the currently
    // effective set now, before turning onboarding off, so an explicit
    // switch to Pay Code preserves them as ordinary, unlocked, removable
    // requirements instead of silently dropping them.
    selectedInputFieldValues.value = [...selectedInputFields.value];
  }

  onboardingEnabled.value = enabled;
}

function selectIssueAction(enabled: boolean): void {
  setOnboardingMode(enabled);
  if (enabled) {
    claimOutcome.value = "account_funding";
  }
}

function applyOnboardingDependencies(): void {
  if (!onboardingEnabled.value) {
    return;
  }

  const fields = new Set(selectedInputFieldValues.value);
  fields.add("name");
  fields.add("email");
  fields.add("mobile");

  if (onboardingOtpEnforced.value) {
    fields.add("otp");
    verificationOtp.value = true;
  }

  selectedInputFieldValues.value = voucherInputFieldPayloadOrder.filter(
    (field) => fields.has(field),
  );
}

function isAutomaticInputField(field: string): boolean {
  if (reusableBalance.value && (field === "mobile" || field === "otp")) {
    return true;
  }

  if (field === "kyc" && faceMatchRequired.value) {
    return true;
  }

  if (field === "mobile" && payeeRequiresMobile.value) {
    return true;
  }

  if (field === "email" && payeeRequiresEmail.value) {
    return true;
  }

  if (field === "otp" && payeeRequiresMobile.value) {
    return true;
  }

  if (field === "location" && requireLocationValidation.value) {
    return true;
  }

  return (
    onboardingEnabled.value &&
    (["name", "email", "mobile"].includes(field) ||
      (field === "otp" && onboardingOtpEnforced.value))
  );
}

function isInputFieldSelected(field: string): boolean {
  return selectedInputFields.value.includes(field);
}

function toggleInputField(field: string, selected: boolean): void {
  if (isAutomaticInputField(field)) {
    return;
  }

  const fields = new Set(selectedInputFieldValues.value);

  if (selected) {
    fields.add(field);
    if (field === "documents" && claimDocuments.value.length === 0) addClaimDocument();
  } else {
    fields.delete(field);
  }

  selectedInputFieldValues.value = voucherInputFieldPayloadOrder.filter(
    (candidate) => fields.has(candidate),
  );

  if (field === "kyc") {
    verificationKyc.value = selected;
  } else if (field === "selfie") {
    verificationSelfie.value = selected;
  } else if (field === "signature") {
    signatureRequired.value = selected;
  }
}

// Human-readable explanation for a locked/automatic Claim Requirements chip.
// This mirrors isAutomaticInputField's existing conditions exactly and adds
// no new dependency policy — it only narrates rules that already exist.
function automaticInputFieldReason(field: string): string {
  if (reusableBalance.value && (field === "mobile" || field === "otp")) {
    return "Required to activate Reusable Balance with a verified mobile number.";
  }

  if (field === "kyc" && faceMatchRequired.value) {
    return "Required because face matching needs identity verification.";
  }

  if (field === "mobile" && payeeRequiresMobile.value) {
    return "Required because Pay To is a mobile number.";
  }

  if (field === "otp" && payeeRequiresMobile.value) {
    return "Required because Pay To is a mobile number.";
  }

  if (field === "email" && payeeRequiresEmail.value) {
    return "Required because Pay To is an email address.";
  }

  if (onboardingEnabled.value && ["name", "email", "mobile"].includes(field)) {
    return "Required because Invitation mode is enabled.";
  }

  if (field === "otp" && onboardingOtpEnforced.value) {
    return "Required because Invitation mode requires a one-time passcode.";
  }

  return "Required by an existing claim rule.";
}

// Optional price hint sourced only from the existing live pricing estimate's
// charges (see usePayCodeCostEstimate below) — never calculated locally.
function claimRequirementPriceLabel(field: string): string | null {
  const charges = livePricingEstimate.value?.charges;

  if (!Array.isArray(charges)) {
    return null;
  }

  const charge = charges.find(
    (candidate) =>
      candidate.catalog_item_reference === `inputs.fields.${field}`,
  );
  const price = optionalMoney(charge?.price ?? charge?.amount ?? charge?.total);

  return price === null ? null : `+${formatAccountMoney(price)}`;
}

// Compact Order-card Claim Requirements control: a second *view* of the
// same voucherInputFieldOptions / selectedInputFieldValues state used by
// the detailed Claim Experience controls below, never a competing model.
const claimRequirementOptions = computed<CockpitClaimRequirementOption[]>(
  () => {
    return voucherInputFieldOptions.map((field) => {
      const indicator = resolvePayCodeIndicator(`input.${field.value}`);
      const capabilityKey = inputFieldCapability(field.value);
      const selected = isInputFieldSelected(field.value);
      const locked = isAutomaticInputField(field.value);
      const unavailable =
        capabilityKey !== null && capabilityUnavailable(capabilityKey);

      return {
        value: field.value,
        label: indicator.label,
        icon: indicator.icon,
        category: claimRequirementCategory(field.value),
        helper: field.helper,
        selected,
        locked,
        lockedReason: locked ? automaticInputFieldReason(field.value) : null,
        disabled:
          locked ||
          (capabilityKey !== null &&
            capabilitySelectionDisabled(capabilityKey, selected)),
        unavailable,
        unavailableReason:
          capabilityKey !== null && unavailable
            ? capabilityReason(capabilityKey, field.helper)
            : null,
        priceLabel: claimRequirementPriceLabel(field.value),
      };
    });
  },
);

const claimRequirementPresets: CockpitClaimRequirementPreset[] = [
  { key: "basic_identity", label: "Basic Identity" },
  { key: "proof_of_receipt", label: "Proof of Receipt" },
  { key: "full_identity_check", label: "Full Identity Check" },
  { key: "clear_optional", label: "Clear Optional Requirements" },
];

// Presets only bundle multiple existing toggleInputField() calls over the
// existing catalog; they invent no new Voucher Instruction semantics.
const claimRequirementPresetFields: Record<string, string[]> = {
  basic_identity: ["name", "reference_code"],
  proof_of_receipt: ["signature", "selfie"],
  full_identity_check: ["name", "address", "kyc", "signature", "selfie"],
};

function applyClaimRequirementPreset(key: string): void {
  if (key === "clear_optional") {
    selectedInputFields.value
      .filter((field) => !isAutomaticInputField(field))
      .forEach((field) => toggleInputField(field, false));

    return;
  }

  (claimRequirementPresetFields[key] ?? []).forEach((field) => {
    const capabilityKey = inputFieldCapability(field);

    if (capabilityKey !== null && capabilityUnavailable(capabilityKey)) {
      return;
    }

    toggleInputField(field, true);
  });
}

watch(
  [onboardingEnabled, onboardingOtpEnforced],
  (): void => {
    applyOnboardingDependencies();
  },
  { flush: "sync", immediate: true },
);

const payeeHelpText = computed<string>(() => {
  if (isAccountFundingClaim.value && payeeType.value === "mobile") {
    return `Restricted to the verified Account for ${normalizedPayee.value}.`;
  }

  if (
    isAccountFundingClaim.value &&
    !["anyone", "mobile"].includes(payeeType.value)
  ) {
    return (
      claimRecipientError.value ??
      "Account Funding requires an Account recipient."
    );
  }

  if (isAccountFundingClaim.value) {
    return "CASH or blank creates a bearer Pay Code. Whoever holds it can add it to their Account.";
  }

  if (payeeType.value === "mobile") {
    return `${payeePolicy.value.message} Mobile and OTP requirements are locked.`;
  }

  if (payeeType.value === "vendor") {
    return `${payeePolicy.value.message} Vendor matching is locked.`;
  }

  if (payeeType.value === "email") {
    return "Email recipient recognized. Issuance stays unavailable until the email OTP capability is implemented.";
  }

  if (payeeType.value === "secret") {
    return "Explicit release secret. Quotes are removed before issuance. The full value is available in Engineering Preview.";
  }

  if (payeeType.value === "invalid") {
    return payeePolicy.value.message;
  }

  return "Blank or CASH allows anyone who meets the other claim requirements.";
});

const effectiveTtl = computed<string>(() => {
  const advancedTtl = ttl.value.trim();

  if (advancedTtl !== "") {
    return normalizeDurationInput(advancedTtl) ?? advancedTtl;
  }

  if (expiryPreset.value === "custom") {
    const customDays = Number(expiryCustomDays.value);

    return Number.isFinite(customDays) && customDays > 0
      ? `P${Math.round(customDays)}D`
      : "";
  }

  return expiryPreset.value === "none" ? "" : expiryPreset.value;
});

function normalizeDurationInput(value: string): string | null {
  const trimmed = value.trim();

  if (trimmed === "") {
    return "";
  }

  if (
    /^P(?:\d+(?:\.\d+)?[DWMY]|T\d+(?:\.\d+)?[HMS])(?:\d+(?:\.\d+)?[DWMY])?(?:T\d+(?:\.\d+)?[HMS])?$/i.test(
      trimmed,
    )
  ) {
    return trimmed.toUpperCase();
  }

  const match = trimmed.match(
    /^(\d+(?:\.\d+)?)\s*(minutes?|mins?|m|hours?|hrs?|h|days?|d|weeks?|w)$/i,
  );

  if (match === null) {
    return null;
  }

  const amount = Number(match[1]);
  const unit = match[2].toLowerCase();

  if (!Number.isFinite(amount) || amount <= 0) {
    return null;
  }

  if (["minutes", "minute", "mins", "min", "m"].includes(unit)) {
    return `PT${amount}M`;
  }

  if (["hours", "hour", "hrs", "hr", "h"].includes(unit)) {
    return `PT${amount}H`;
  }

  if (["weeks", "week", "w"].includes(unit)) {
    return `P${amount}W`;
  }

  return `P${amount}D`;
}

const expirationValidationError = computed<string | null>(() => {
  const value = ttl.value.trim();

  return value === "" || normalizeDurationInput(value) !== null
    ? null
    : "Use a duration such as 30 minutes, 2 hours, 1 day, or 1 week.";
});

const effectiveExpiry = computed<EffectiveExpiry>(() => {
  const absoluteExpiresAt = expiresAt.value.trim();

  if (absoluteExpiresAt !== "") {
    const payload: Record<string, string> = {
      expires_at: absoluteExpiresAt,
    };

    return {
      source: "Exact Time",
      label: `Expires At: ${absoluteExpiresAt}`,
      payload,
    };
  }

  const advancedTtl = ttl.value.trim();

  if (advancedTtl !== "") {
    const payload: Record<string, string> = {
      ttl: normalizeDurationInput(advancedTtl) ?? advancedTtl,
    };

    return {
      source: "Custom Duration",
      label: `Duration: ${advancedTtl}`,
      payload,
    };
  }

  if (effectiveTtl.value !== "") {
    const payload: Record<string, string> = {
      ttl: effectiveTtl.value,
    };

    return {
      source: "Preset",
      label: `Duration: ${effectiveTtl.value}`,
      payload,
    };
  }

  return {
    source: "No Expiration",
    label: "No Expiration",
    payload: {},
  };
});

const configuredSettlementRails = computed<CockpitSettlementRailCapability[]>(
  () => props.settlementRailCapabilities?.rails ?? [],
);

const payoutProviderLabel = computed<string>(
  () => props.settlementRailCapabilities?.provider.label ?? "Unavailable",
);

const settlementRailOptions = computed(() => [
  {
    code: "",
    label: "Automatic",
    enabled: true,
    helper: "Recommended · chosen for each payout amount.",
  },
  ...configuredSettlementRails.value.map((capability) => ({
    code: capability.code,
    label: capability.label,
    enabled: capability.enabled,
    helper: settlementRailHelper(capability),
  })),
]);

const automaticSettlementRailCapability =
  computed<CockpitSettlementRailCapability | null>(() => {
    const amountMinor = Math.round(Number(amount.value) * 100);
    const threshold =
      props.settlementRailCapabilities?.automatic_policy
        .instapay_below_amount_minor ?? 5_000_000;
    const code =
      Number.isFinite(amountMinor) && amountMinor >= threshold
        ? "PESONET"
        : "INSTAPAY";

    return (
      configuredSettlementRails.value.find(
        (capability) => capability.code === code,
      ) ?? null
    );
  });

const selectedSettlementRailCapability =
  computed<CockpitSettlementRailCapability | null>(() => {
    if (settlementRail.value === "") {
      return automaticSettlementRailCapability.value;
    }

    return (
      configuredSettlementRails.value.find(
        (capability) => capability.code === settlementRail.value,
      ) ?? null
    );
  });

const settlementRailSelectionError = computed<string | null>(() => {
  if (
    isAccountFundingClaim.value ||
    props.settlementRailCapabilities === undefined
  ) {
    return null;
  }

  const capability = selectedSettlementRailCapability.value;

  if (capability === null) {
    return "The selected transfer network is not available from the configured payout provider.";
  }

  if (!capability.enabled) {
    return (
      capability.availability_reason ??
      `${capability.label} is not available from the configured payout provider.`
    );
  }

  return null;
});

function formatSettlementRailMoney(
  value: number,
  currencyCode: string,
): string {
  // Mirrors formatAccountMoney's ₱-for-PHP convention so rail descriptions
  // render consistently with the rest of the Cockpit, but is parameterized
  // by the capability's own currency instead of the unrelated live pricing
  // currency, since a settlement rail's currency is authoritative here.
  const code = currencyCode.trim().toUpperCase() || "PHP";
  const formattedValue = value.toLocaleString("en-PH", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });

  return code === "PHP" ? `₱${formattedValue}` : `${code} ${formattedValue}`;
}

function settlementRailHelper(
  capability: CockpitSettlementRailCapability,
): string {
  if (!capability.enabled) {
    return capability.availability_reason ?? "Unavailable";
  }

  const minimum = capability.minimum_amount_minor;
  const maximum = capability.maximum_amount_minor;

  if (minimum !== null && maximum !== null) {
    const feeLabel =
      capability.provider_fee_minor === null
        ? "not published"
        : formatSettlementRailMoney(
            capability.provider_fee_minor / 100,
            capability.currency,
          );

    return `${formatSettlementRailMoney(minimum / 100, capability.currency)}–${formatSettlementRailMoney(maximum / 100, capability.currency)} · provider cost ${feeLabel}`;
  }

  return "Available for compatible receiving institutions.";
}

const settlementRailCycleCodes = ["", "INSTAPAY", "PESONET"] as const;

const settlementRailCycleOptions = computed(() => {
  return settlementRailCycleCodes
    .map((code) =>
      settlementRailOptions.value.find((option) => option.code === code),
    )
    .filter(
      (option): option is (typeof settlementRailOptions.value)[number] =>
        option !== undefined,
    );
});

const availableSettlementRailCycleOptions = computed(() => {
  return settlementRailCycleOptions.value.filter(
    (option) => option.code === "" || option.enabled,
  );
});

function cycleSettlementRail(): void {
  const options = availableSettlementRailCycleOptions.value;

  if (options.length === 0) {
    return;
  }

  const currentIndex = options.findIndex(
    (option) => option.code === settlementRail.value,
  );
  const nextIndex =
    currentIndex === -1 ? 0 : (currentIndex + 1) % options.length;

  settlementRail.value = options[nextIndex].code;
}

const currentSettlementRailLabel = computed<string>(() => {
  return (
    settlementRailOptions.value.find(
      (option) => option.code === settlementRail.value,
    )?.label ?? "Automatic"
  );
});

const settlementRailCycleAccessibleLabel = computed<string>(() => {
  return `Transfer network: ${currentSettlementRailLabel.value}. Tap to cycle to the next available network.`;
});

const automaticSettlementRailDescription = computed<string>(() => {
  const capability = automaticSettlementRailCapability.value;

  if (capability === null) {
    return "x-change chooses the eligible network for this amount.";
  }

  return `x-change chooses the eligible network for this amount — currently ${capability.label}.`;
});

const settlementRailCycleDescription = computed<string>(() => {
  if (settlementRail.value === "") {
    return automaticSettlementRailDescription.value;
  }

  const capability = selectedSettlementRailCapability.value;

  if (capability === null) {
    return "The selected transfer network is not available from the configured payout provider.";
  }

  return settlementRailHelper(capability);
});

const illustrativeFee = computed<number>(() => {
  const providerFeeMinor =
    selectedSettlementRailCapability.value?.provider_fee_minor;

  return providerFeeMinor === null || providerFeeMinor === undefined
    ? 0
    : providerFeeMinor / 100;
});

const feeStrategyLabel = computed<string>(() => {
  if (feeStrategy.value === "include") {
    return "Include fee inside Pay Code amount";
  }

  if (feeStrategy.value === "add") {
    return "Add fee on top of amount";
  }

  return "Issuer Absorbs Fee";
});

const feeStrategyPreview = computed<{
  recipientAmount: string;
  issuerCost: string;
  note: string;
}>(() => {
  const normalizedAmount = Number(amount.value);
  const safeAmount = Number.isFinite(normalizedAmount)
    ? Math.max(normalizedAmount, 0)
    : 0;
  const fee = illustrativeFee.value;

  if (feeStrategy.value === "include") {
    return {
      recipientAmount: formatMoney(Math.max(safeAmount - fee, 0)),
      issuerCost: formatMoney(safeAmount),
      note: "Configured provider transfer cost is deducted from the visible amount.",
    };
  }

  if (feeStrategy.value === "add") {
    return {
      recipientAmount: formatMoney(safeAmount),
      issuerCost: formatMoney(safeAmount + fee),
      note: "Configured provider transfer cost is added to the issuer cost.",
    };
  }

  return {
    recipientAmount: formatMoney(safeAmount),
    issuerCost: formatMoney(safeAmount + fee),
    note: "Configured provider transfer cost is absorbed by the issuer.",
  };
});

const effectiveCashType = computed<string>(() => {
  if (cashType.value === "custom") {
    return customCashType.value.trim();
  }

  if (cashType.value === "default") {
    return "";
  }

  return cashType.value;
});

const cashTypeHelper = computed<string>(() => {
  return (
    cashTypeOptions.find((option) => option.value === cashType.value)?.helper ??
    "Choose the purpose of this Pay Code."
  );
});

const effectiveMandates = computed<string[]>(() => {
  const mandates = customMandates.value
    .split(",")
    .map((mandate) => mandate.trim())
    .filter((mandate) => mandate.length > 0);

  return [...new Set([...selectedMandates.value, ...mandates])];
});

const effectiveMandatesDisplay = computed<string>(() => {
  if (effectiveMandates.value.length === 0) {
    return "No Conditions Selected";
  }

  return effectiveMandates.value.join(", ");
});

const selectedInputFields = computed<string[]>(() => {
  const fields = new Set(selectedInputFieldValues.value);

  if (reusableBalance.value) {
    fields.add("mobile");
    fields.add("otp");
  }

  if (effectiveVerificationKyc.value) {
    fields.add("kyc");
  }

  if (verificationSelfie.value) {
    fields.add("selfie");
  }

  if (signatureRequired.value) {
    fields.add("signature");
  }

  if (onboardingEnabled.value) {
    fields.add("name");
    fields.add("email");
    fields.add("mobile");
  }

  if (onboardingOtpEnforced.value || payeeRequiresMobile.value) {
    fields.add("otp");
  }

  if (payeeRequiresMobile.value) {
    fields.add("mobile");
  }

  if (payeeRequiresEmail.value) {
    fields.add("email");
  }

  if (requireLocationValidation.value) {
    fields.add("location");
  }

  return voucherInputFieldPayloadOrder.filter((field) => fields.has(field));
});

type OrderOptionSummary = {
  key: "requirements" | "updates" | "value-use" | "network";
  label: string;
  accessibleLabel: string;
};

const orderOptionSummaries = computed<OrderOptionSummary[]>(() => {
  const summaries: OrderOptionSummary[] = [];
  const requirementCount = selectedInputFields.value.length;
  const updateDestinationCount = Object.values(
    feedbackDestinations.value,
  ).filter((destination) => destination !== "").length;

  if (requirementCount > 0) {
    summaries.push({
      key: "requirements",
      label: `Requirements · ${requirementCount}`,
      accessibleLabel: `Claim Requirements (${requirementCount})`,
    });
  }

  if (updateDestinationCount > 0) {
    summaries.push({
      key: "updates",
      label: "Status Updates",
      accessibleLabel: `Status Updates (${updateDestinationCount})`,
    });
  }

  if (reusableBalance.value || sliceMode.value !== "whole") {
    summaries.push({
      key: "value-use",
      label: "Value Use",
      accessibleLabel: "Value Use",
    });
  }

  if (settlementRail.value.trim() !== "") {
    summaries.push({
      key: "network",
      label: "Transfer Network",
      accessibleLabel: "Transfer Network",
    });
  }

  return summaries;
});

const orderOptionsAccessibleLabel = computed<string>(() => {
  if (orderOptionSummaries.value.length === 0) {
    return "Options. Default configuration.";
  }

  return `Options. Configured: ${orderOptionSummaries.value
    .map((summary) => summary.accessibleLabel)
    .join(", ")}.`;
});

const validationSummary = computed<Record<string, unknown>>(() => {
  const secret = effectiveValidationSecret.value;

  return {
    ...(secret === "" ? {} : { secret }),
    ...(effectiveMobileValidation.value && payeeRequiresMobile.value
      ? { mobile: normalizedPayee.value }
      : {}),
    ...(payeeRequiresVendor.value ? { payable: normalizedPayee.value } : {}),
    ...(requirePayableValidation.value && payeeType.value === "anyone"
      ? { payable: "required" }
      : {}),
    ...(requireCountryValidation.value ? { country: "PH" } : {}),
    ...(requireLocationValidation.value
      ? { location: "required", radius: locationRadiusMeters.value }
      : {}),
    ...(effectiveVerificationOtp.value ? { mobile_verification: {} } : {}),
  };
});

const structuredValidationSummary = computed<Record<string, unknown>>(() => {
  const confidence = Number(faceMatchConfidence.value);
  const limitMinutes = Number(timeLimitMinutes.value);

  return {
    ...(signatureRequired.value
      ? {
          signature: {
            required: true,
            on_failure: signatureFailure.value,
          },
        }
      : {}),
    ...(verificationSelfie.value
      ? {
          selfie: {
            required: true,
            on_failure: selfieFailure.value,
          },
        }
      : {}),
    ...(requireLocationValidation.value
      ? {
          location: {
            required: true,
            target_lat: Number(locationLatitude.value),
            target_lng: Number(locationLongitude.value),
            radius_meters: Number(locationRadiusMeters.value),
            on_failure: "block",
          },
        }
      : {}),
    ...(effectiveVerificationOtp.value
      ? {
          otp: {
            required: true,
            on_failure: otpFailure.value,
          },
        }
      : {}),
    ...(faceMatchRequired.value
      ? {
          face_match: {
            required: true,
            on_failure: faceMatchFailure.value,
            min_confidence: Number.isFinite(confidence) ? confidence : 0.75,
          },
        }
      : {}),
    ...(timeValidationEnabled.value
      ? {
          time: {
            window: {
              start_time: timeWindowStart.value,
              end_time: timeWindowEnd.value,
              timezone: timeWindowTimezone.value,
            },
            limit_minutes:
              timeTrackDuration.value && Number.isFinite(limitMinutes)
                ? limitMinutes
                : null,
            track_duration: timeTrackDuration.value,
          },
        }
      : {}),
  };
});

const validationPreviewLabels: Record<string, string> = {
  secret: "secret configured",
  mobile: "match mobile number",
  payable: "require payable / vendor alias",
  country: "country: PH",
  location: "location radius",
  mobile_verification: "OTP mobile verification",
};

const structuredValidationPreviewLabels: Record<string, string> = {
  signature: "signature required",
  selfie: "selfie required",
  location: "location evidence required",
  otp: "OTP required",
  face_match: "face match required",
  time: "claim time window",
};

const validationPreviewDisplay = computed<string>(() => {
  const labels = Object.keys(validationSummary.value).map((key) =>
    key === "radius"
      ? `radius: ${locationRadiusMeters.value} m`
      : (validationPreviewLabels[key] ?? key),
  );

  if (labels.length === 0) {
    return "No Recipient Rules Selected";
  }

  return [...new Set(labels)].join(", ");
});

const structuredValidationPreviewDisplay = computed<string>(() => {
  const labels = Object.keys(structuredValidationSummary.value).map(
    (key) => structuredValidationPreviewLabels[key] ?? key,
  );

  if (labels.length === 0) {
    return "No Additional Checks Selected";
  }

  return labels.join(", ");
});

const verificationSummary = computed<string[]>(() => {
  return [
    effectiveVerificationKyc.value ? "kyc" : null,
    effectiveVerificationOtp.value ? "otp" : null,
    verificationSelfie.value ? "selfie" : null,
  ].filter((item): item is string => item !== null);
});

const feedbackSummary = computed<Record<string, unknown>>(() => {
  const mobile = normalizedFeedbackMobile.value;
  const email = feedbackEmail.value.trim().toLowerCase();
  const webhook = feedbackWebhook.value.trim();

  return {
    mobile: mobile === "" ? null : mobile,
    email: email === "" ? null : email,
    webhook: webhook === "" ? null : webhook,
    ...(eventWebhookError.value === null && eventSubscriptions.value.length > 0
      ? { webhooks: eventSubscriptions.value.map((subscription) => ({ url: subscription.url.trim(), events: subscription.events })) }
      : {}),
  };
});

const selectedRiderUrlPreset = computed<RiderUrlPreset>(() => {
  return (
    riderUrlPresets.find((preset) => preset.value === riderUrlPreset.value) ??
    riderUrlPresets[0]
  );
});

function applyRiderUrlPreset(): void {
  if (selectedRiderUrlPreset.value.value === "custom") {
    return;
  }

  riderUrl.value = selectedRiderUrlPreset.value.url;
}

const riderSplashContent = computed<string>(() => {
  return buildRiderSplashContent({
    headline: riderSplashHeadline.value,
    body: riderSplash.value,
    cta: riderSplashCtaText.value,
    format: riderSplashFormat.value,
  });
});

const riderSplashInstructionContent = computed<string>(() => {
  const headline = riderSplashHeadline.value.trim();
  const body = riderSplash.value.trim();
  const cta = riderSplashCtaText.value.trim();

  if (riderSplashFormat.value === "html") {
    return riderSplashContent.value;
  }

  if (riderSplashFormat.value === "markdown") {
    return [
      headline === "" ? null : `# ${headline}`,
      body === "" ? null : body,
      cta === "" ? null : `**${cta}**`,
    ]
      .filter((item): item is string => item !== null)
      .join("\n\n");
  }

  return [headline, body, cta].filter((item) => item !== "").join("\n\n");
});

const riderSplashPreviewDocument = computed<string>(() => {
  return buildSandboxedPreviewDocument(riderSplashContent.value);
});

const riderUrlPreview = computed<RiderStampPreview>(() => {
  return resolveRiderStampPreview({
    source: "url",
    url: riderUrl.value,
    urlArtwork: riderUrlArtworkPreview.value,
    artworkSource: "url",
    artworkTreatment: "artwork",
    copySource: "url",
    fit: "contain",
    position: "center",
    scrim: 18,
    theme: "automatic",
    showLogo: false,
    showTagline: false,
    claimMarker: "none",
  });
});

const riderUrlPreviewDocument = computed<string>(() => {
  return buildRiderStampPreviewDocument(riderUrlPreview.value, "", "stamp");
});

const riderSplashThumbnailPreview = computed<RiderStampPreview>(() => {
  return resolveRiderStampPreview({
    source: "splash",
    splashHeadline: riderSplashHeadline.value,
    splashBody: riderSplash.value,
    splashCta: riderSplashCtaText.value,
    artworkSource: "splash",
    artworkTreatment: "artwork",
    copySource: "splash",
    fit: riderStampFit.value,
    position: riderStampPosition.value,
    scrim: riderStampScrim.value,
    theme: riderStampTheme.value,
    showLogo: false,
    showTagline: false,
    claimMarker: "none",
  });
});

const riderArtworkSourceOptions = computed<RiderArtworkSourceOption[]>(() => {
  const urlArtwork = riderUrlArtworkPreview.value;
  const splashPreview = riderSplashThumbnailPreview.value;

  return [
    {
      value: "x_change",
      label: "x-change",
      imageUrl: null,
      title: "x-change",
      description: "Money should adapt to people.",
      resolving: false,
    },
    {
      value: "url",
      label: "Rider Link",
      imageUrl: urlArtwork?.image_url ?? null,
      title: urlArtwork?.title || riderUrl.value.trim() || "Rider Link",
      description:
        urlArtwork?.description ||
        (riderUrl.value.trim() === ""
          ? "Add a Rider Link to preview it."
          : "Link artwork preview"),
      resolving: riderUrlArtworkResolving.value,
    },
    {
      value: "splash",
      label: "Rider Splash",
      imageUrl: firstRiderArtworkImageUrl(riderSplashContent.value),
      title: splashPreview.title || "Rider Splash",
      description:
        splashPreview.description ||
        (riderSplash.value.trim() === ""
          ? "Add Rider Splash content to preview it."
          : "Splash artwork preview"),
      resolving: false,
    },
    {
      value: "none",
      label: "None",
      imageUrl: null,
      title: "No Artwork",
      description: "Text-only Stamp",
      resolving: false,
    },
  ];
});

const riderStampPreview = computed<RiderStampPreview>(() => {
  return resolveRiderStampPreview({
    source:
      riderStampArtworkSource.value === "url" ||
      riderStampArtworkSource.value === "splash"
        ? riderStampArtworkSource.value
        : riderStampCopySource.value,
    message: purpose.value,
    url: riderUrl.value,
    splashHeadline: riderSplashHeadline.value,
    splashBody: riderSplash.value,
    splashCta: riderSplashCtaText.value,
    urlArtwork: riderUrlArtworkPreview.value,
    title: riderStampTitle.value,
    description: riderStampDescription.value,
    fit: riderStampFit.value,
    position: riderStampPosition.value,
    scrim: riderStampScrim.value,
    theme: riderStampTheme.value,
    artworkSource: riderStampArtworkSource.value,
    artworkTreatment: riderStampArtworkTreatment.value,
    copySource: riderStampCopySource.value,
    showLogo: riderStampShowLogo.value,
    showTagline: riderStampShowTagline.value,
    claimMarker: riderStampClaimMarker.value,
    claimMarkerPosition: riderStampClaimMarkerPosition.value,
    experienceTheme: currentTheme.value,
    designId: riderStampDesignId.value,
    designVersion: riderStampDesignVersion.value,
  });
});

const riderCanvasArtworkDocument = computed<string>(() => {
  return buildRiderStampPreviewDocument(
    riderStampPreview.value,
    riderSplashContent.value,
    "canvas",
  );
});

const hasRiderStampCustomization = computed<boolean>(() => {
  return (
    riderStampArtworkSource.value !== "x_change" ||
    riderStampArtworkTreatment.value !== "automatic" ||
    riderStampCopySource.value !== "automatic" ||
    !riderStampShowLogo.value ||
    !riderStampShowTagline.value ||
    riderStampClaimMarker.value !== "qr" ||
    riderStampClaimMarkerPosition.value !== "bottom_right" ||
    riderStampTitle.value.trim() !== "" ||
    riderStampDescription.value.trim() !== "" ||
    riderStampFit.value !== "cover" ||
    riderStampPosition.value !== "center" ||
    riderStampScrim.value !== "18" ||
    riderStampTheme.value !== "automatic"
  );
});

const usesRiderArtwork = computed<boolean>(
  () =>
    riderStampArtworkTreatment.value !== "text" &&
    (riderStampArtworkSource.value === "url" ||
      riderStampArtworkSource.value === "splash"),
);

const riderMessageDisclosureSummary = computed<string>(() => {
  const message = purpose.value.trim();

  return message === ""
    ? "Add an optional message for the recipient."
    : message.slice(0, 96);
});

const riderUrlDisclosureSummary = computed<string>(() => {
  const value = riderUrl.value.trim();

  if (value === "") {
    return "Add an optional destination after the claim.";
  }

  try {
    return new URL(value).hostname;
  } catch {
    return value.slice(0, 96);
  }
});

const riderSplashDisclosureSummary = computed<string>(() => {
  const headline = riderSplashHeadline.value.trim();
  const body = riderSplash.value.trim();

  return (
    headline ||
    body.slice(0, 96) ||
    "Design an optional introduction before the claim."
  );
});

const riderStampDisclosureSummary = computed<string>(() => {
  const artwork =
    riderStampArtworkSource.value === "x_change"
      ? "x-change"
      : riderStampArtworkSource.value === "none"
        ? "No artwork"
        : `Rider ${riderStampArtworkSource.value}`;

  return `${artwork} · ${riderStampCopySource.value} copy`;
});

const riderSummary = computed<Record<string, unknown>>(() => {
  const message = purpose.value.trim();
  const url = riderUrl.value.trim();
  const redirectTimeout = Number(riderRedirectTimeout.value);
  const splash = riderSplashInstructionContent.value.trim();
  const timeout = Number(riderSplashTimeout.value);
  const htmlProfile = riderSplashMetaProfile.value.trim();
  const stampTitle = riderStampTitle.value.trim();
  const stampDescription = riderStampDescription.value.trim();
  const scrim = Math.min(
    100,
    Math.max(0, Math.round(Number(riderStampScrim.value) || 0)),
  );

  return {
    message: message === "" ? null : message,
    message_format: message === "" ? null : riderMessageFormat.value,
    url: url === "" ? null : url,
    redirect_timeout:
      Number.isFinite(redirectTimeout) && redirectTimeout >= 0
        ? redirectTimeout
        : null,
    splash: splash === "" ? null : splash,
    splash_format: splash === "" ? null : riderSplashFormat.value,
    splash_timeout: Number.isFinite(timeout) && timeout > 0 ? timeout : null,
    splash_meta:
      riderSplashFormat.value === "html" &&
      (riderSplashMetaSanitized.value || htmlProfile !== "")
        ? {
            sanitized: riderSplashMetaSanitized.value,
            ...(htmlProfile === "" ? {} : { html_profile: htmlProfile }),
          }
        : null,
    og_source:
      riderStampArtworkSource.value === "x_change"
        ? null
        : riderStampArtworkSource.value,
    stamp: {
      source:
        riderStampArtworkSource.value === "x_change"
          ? "automatic"
          : riderStampArtworkSource.value,
      title: stampTitle === "" ? null : stampTitle,
      description: stampDescription === "" ? null : stampDescription,
      fit: riderStampFit.value,
      position: riderStampPosition.value,
      scrim,
      theme: riderStampTheme.value,
      artwork_source: riderStampArtworkSource.value,
      artwork_treatment: riderStampArtworkTreatment.value,
      copy_source: riderStampCopySource.value,
      show_logo: riderStampShowLogo.value,
      show_tagline: riderStampShowTagline.value,
      claim_marker: riderStampClaimMarker.value,
      claim_marker_position: riderStampClaimMarkerPosition.value,
      design_id: riderStampPreview.value.design.id,
      design_version: riderStampPreview.value.design.version,
      version: 3,
    },
  };
});

const normalizedNamedClaimSlices = computed<NormalizedNamedClaimSlice[]>(() => {
  const source =
    namedClaimSlices.value.length > 0
      ? namedClaimSlices.value
      : defaultWholeNamedClaimSlices();

  return source.map((slice, index) => ({
    id: slice.id || namedClaimSliceId(index),
    amount: Number(slice.amount || 0),
    description:
      slice.description.trim() ||
      (source.length === 1
        ? wholeSliceDescription
        : defaultFixedSliceDescription(index)),
    tag: slice.tag.trim() || null,
    claim_on: slice.claim_on.trim() || null,
    claim_by: slice.claim_by.trim() || null,
  }));
});

const namedClaimSliceTotal = computed<number>(() => {
  return normalizedNamedClaimSlices.value.reduce(
    (total, slice) => total + Number(slice.amount || 0),
    0,
  );
});

const namedClaimSliceRemaining = computed<number>(() => {
  const normalizedAmount = Number(amount.value);

  return Number(
    (
      (Number.isFinite(normalizedAmount) ? normalizedAmount : 0) -
      namedClaimSliceTotal.value
    ).toFixed(2),
  );
});

const providerMinimumWithdrawal = computed<number | null>(() => {
  const normalizedProvider = provider.value.trim().toLowerCase();
  const normalizedCurrency = (currency.value.trim() || "PHP").toUpperCase();

  return (
    providerMinimumWithdrawalByCurrency[normalizedProvider]?.[
      normalizedCurrency
    ] ?? null
  );
});

const minimumWithdrawalFloor = computed<number>(() => {
  return Math.max(
    issuerDefaultMinimumWithdrawal,
    providerMinimumWithdrawal.value ?? 0,
  );
});

const minimumWithdrawalPolicySource = computed<string>(() => {
  if (
    providerMinimumWithdrawal.value !== null &&
    providerMinimumWithdrawal.value > issuerDefaultMinimumWithdrawal
  ) {
    return provider.value.trim().toLowerCase() || "provider";
  }

  return "issuer default";
});

const maxValidClaimCount = computed<number>(() => {
  const amount = normalizedPayCodeAmount();
  const minimum = minimumWithdrawalFloor.value;

  if (amount <= 0 || minimum <= 0) {
    return 1;
  }

  return Math.max(1, Math.floor(amount / minimum));
});

const scheduledPortionsUnavailableReason = computed<string | null>(() => {
  if (normalizedPayCodeAmount() <= 0) {
    return "Enter a Pay Code amount before scheduling portions.";
  }

  if (maxValidClaimCount.value < 2) {
    return `Scheduled portions require enough value for at least two ${currency.value || "PHP"} ${formatSliceAmount(minimumWithdrawalFloor.value)} claims.`;
  }

  return null;
});

const addSliceDisabledReason = computed<string | null>(() => {
  const nextCount = Math.max(2, namedClaimSlices.value.length + 1);
  const nextAmount = normalizedPayCodeAmount() / nextCount;

  if (nextAmount + 0.0001 < minimumWithdrawalFloor.value) {
    return `Adding another portion would create ${currency.value || "PHP"} ${formatSliceAmount(nextAmount)} claims, below the ${currency.value || "PHP"} ${formatSliceAmount(minimumWithdrawalFloor.value)} effective minimum.`;
  }

  return null;
});

const addSliceDisabled = computed<boolean>(() => {
  return processing.value || addSliceDisabledReason.value !== null;
});

const namedClaimSliceValidationMessage = computed<string | null>(() => {
  const normalizedAmount = Number(amount.value);

  if (!Number.isFinite(normalizedAmount) || normalizedAmount <= 0) {
    return sliceMode.value === "whole"
      ? null
      : "Enter a Pay Code amount before configuring portions.";
  }

  if (sliceMode.value === "fixed") {
    const count = fixedSliceCount();
    const computedAmount = count > 0 ? normalizedAmount / count : 0;

    if (computedAmount + 0.0001 < minimumWithdrawalFloor.value) {
      return `${count} equal portions would create ${currency.value || "PHP"} ${formatSliceAmount(computedAmount)} claims, below the ${currency.value || "PHP"} ${formatSliceAmount(minimumWithdrawalFloor.value)} effective minimum.`;
    }

    return null;
  }

  if (sliceMode.value === "open") {
    const minimum = Number(minWithdrawal.value);

    if (
      Number.isFinite(minimum) &&
      minimum + 0.0001 < minimumWithdrawalFloor.value
    ) {
      return `Minimum Claim Amount must be at least ${currency.value || "PHP"} ${formatSliceAmount(minimumWithdrawalFloor.value)}.`;
    }

    return null;
  }

  if (sliceMode.value !== "named") {
    return null;
  }

  if (normalizedNamedClaimSlices.value.length === 0) {
    return "Add at least one scheduled portion.";
  }

  if (
    normalizedNamedClaimSlices.value.some(
      (slice) =>
        slice.claim_on !== null &&
        slice.claim_by !== null &&
        slice.claim_by < slice.claim_on,
    )
  ) {
    return "A scheduled portion cannot expire before it becomes available.";
  }

  if (normalizedNamedClaimSlices.value.some((slice) => slice.amount <= 0)) {
    return "Each scheduled portion must have an amount greater than zero.";
  }

  if (
    normalizedNamedClaimSlices.value.some(
      (slice) => slice.amount + 0.0001 < minimumWithdrawalFloor.value,
    )
  ) {
    return `Each scheduled portion must be at least ${currency.value || "PHP"} ${formatSliceAmount(minimumWithdrawalFloor.value)}.`;
  }

  if (Math.abs(namedClaimSliceRemaining.value) >= 0.01) {
    return "Scheduled portion amounts must equal the Pay Code amount.";
  }

  return null;
});

const sliceSummary = computed<Record<string, unknown>>(() => {
  const fixed = Number(slices.value);
  const max = Number(maxSlices.value);
  const minimum = Number(minWithdrawal.value);

  if (sliceMode.value === "named") {
    const minimumNamedSliceAmount = Math.min(
      ...normalizedNamedClaimSlices.value.map((slice) => slice.amount),
    );

    return {
      mode: "named",
      max_slices: normalizedNamedClaimSlices.value.length,
      min_withdrawal:
        Number.isFinite(minimumNamedSliceAmount) && minimumNamedSliceAmount > 0
          ? minimumNamedSliceAmount
          : null,
      slices: normalizedNamedClaimSlices.value,
      total: namedClaimSliceTotal.value,
      remaining: namedClaimSliceRemaining.value,
      validation_message: namedClaimSliceValidationMessage.value,
    };
  }

  if (sliceMode.value !== "open") {
    return {
      mode: sliceMode.value,
      slices:
        sliceMode.value === "fixed" && Number.isFinite(fixed) && fixed > 0
          ? Math.round(fixed)
          : null,
      max_slices: sliceMode.value === "whole" ? 1 : null,
      min_withdrawal: null,
    };
  }

  return {
    mode: "open",
    max_slices: Number.isFinite(max) && max > 0 ? Math.round(max) : 2,
    min_withdrawal: Number.isFinite(minimum) && minimum > 0 ? minimum : null,
  };
});

const slicePlanRows = computed<Array<Record<string, unknown>>>(() => {
  return normalizedNamedClaimSlices.value.map((slice) => {
    const row: Record<string, unknown> = {
      id: slice.id,
      amount: slice.amount,
      description: slice.description,
    };

    if (slice.tag !== null) {
      row.tag = slice.tag;
    }

    if (slice.claim_on !== null) {
      row.claim_on = slice.claim_on;
    }

    if (slice.claim_by !== null) {
      row.claim_by = slice.claim_by;
    }

    return row;
  });
});

const canonicalSlicePlan = computed<Record<string, unknown>>(() => {
  const normalizedSlices = Number(sliceSummary.value.slices);
  const normalizedMaxSlices = Number(sliceSummary.value.max_slices);
  const normalizedMinWithdrawal = Number(sliceSummary.value.min_withdrawal);
  const maxClaims =
    sliceMode.value === "fixed"
      ? Number.isFinite(normalizedSlices)
        ? normalizedSlices
        : slicePlanRows.value.length
      : sliceMode.value === "open"
        ? Number.isFinite(normalizedMaxSlices)
          ? normalizedMaxSlices
          : 1
        : sliceMode.value === "named"
          ? slicePlanRows.value.length
          : 1;
  const minimumWithdrawal =
    sliceMode.value === "open" || sliceMode.value === "named"
      ? Number.isFinite(normalizedMinWithdrawal)
        ? normalizedMinWithdrawal
        : minimumWithdrawalFloor.value
      : minimumWithdrawalFloor.value;

  return {
    schema: "x-change.cockpit.slice-plan.v1",
    mode: sliceMode.value,
    cash_mode:
      sliceMode.value === "named"
        ? "open"
        : sliceMode.value === "whole"
          ? null
          : sliceMode.value,
    currency: currency.value.trim() || "PHP",
    total_amount: normalizedPayCodeAmount(),
    row_total: namedClaimSliceTotal.value,
    remaining: namedClaimSliceRemaining.value,
    max_claims: maxClaims,
    min_withdrawal: minimumWithdrawal,
    effective_minimum: minimumWithdrawalFloor.value,
    policy_source: minimumWithdrawalPolicySource.value,
    validation_message: namedClaimSliceValidationMessage.value,
    rows: slicePlanRows.value,
  };
});

const executableSlicePlan = computed<Record<string, unknown> | null>(() => {
  if (reusableBalance.value || sliceMode.value === "whole") {
    return null;
  }

  const totalMinor = Math.round(normalizedPayCodeAmount() * 100);
  const planBase = {
    schema: "voucher.slice-plan.v1",
    total_minor: totalMinor,
    currency: currency.value.trim().toUpperCase() || "PHP",
  };

  if (sliceMode.value === "fixed") {
    const count = Math.max(
      2,
      Math.round(Number(sliceSummary.value.slices) || 2),
    );
    const baseMinor = Math.floor(totalMinor / count);
    const remainder = totalMinor % count;

    return {
      ...planBase,
      mode: "equal",
      selection: "next_only",
      slices: Array.from({ length: count }, (_, index) => ({
        id: `slice_${index + 1}`,
        label: `Slice ${index + 1}`,
        amount_minor: baseMinor + (index < remainder ? 1 : 0),
        sequence: index + 1,
        claim_on: null,
        claim_by: null,
      })),
      max_slices: null,
      min_amount_minor: null,
    };
  }

  if (sliceMode.value === "named") {
    return {
      ...planBase,
      mode: "scheduled",
      selection: "one_or_many",
      slices: normalizedNamedClaimSlices.value.map((slice, index) => ({
        id: slice.id,
        label: slice.description || `Slice ${index + 1}`,
        amount_minor: Math.round(Number(slice.amount) * 100),
        sequence: index + 1,
        claim_on: slice.claim_on,
        claim_by: slice.claim_by,
      })),
      max_slices: null,
      min_amount_minor: null,
    };
  }

  return {
    ...planBase,
    mode: "flexible",
    selection: "flexible_amount",
    slices: [],
    max_slices: Math.max(
      1,
      Math.round(Number(sliceSummary.value.max_slices) || 1),
    ),
    min_amount_minor: Math.round(
      (Number(sliceSummary.value.min_withdrawal) ||
        minimumWithdrawalFloor.value) * 100,
    ),
  };
});

const contractSummaryItems = computed<Array<{ label: string; value: string }>>(
  () => {
    return [
      { label: "Template", value: selectedTemplateName.value },
      {
        label: "Value",
        value: `${currency.value.trim() || "PHP"} ${amount.value || "0"} × ${count.value || "1"}`,
      },
      {
        label: "Recipient",
        value:
          payeeType.value === "anyone"
            ? "anyone"
            : `${payeeType.value}: ${payeeDisplayReference.value}`,
      },
      {
        label: "Expiration",
        value: effectiveTtl.value === "" ? "none" : effectiveTtl.value,
      },
      {
        label: "Claim Requirements",
        value:
          selectedInputFields.value.length > 0
            ? selectedInputFields.value.join(", ")
            : "none",
      },
      {
        label: "Validation",
        value:
          Object.keys(validationSummary.value).length > 0
            ? Object.keys(validationSummary.value).join(", ")
            : "none",
      },
      {
        label: "Verification",
        value:
          verificationSummary.value.length > 0
            ? verificationSummary.value.join(", ")
            : "none",
      },
      {
        label: "Rider",
        value:
          purpose.value.trim() ||
          riderUrl.value.trim() ||
          riderSplash.value.trim()
            ? "configured"
            : "none",
      },
      {
        label: "Status Updates",
        value: Object.values(feedbackSummary.value).some(
          (value) => value !== null,
        )
          ? "configured"
          : "none",
      },
      {
        label: "Claim Schedule",
        value:
          sliceMode.value === "named"
            ? `named · ${normalizedNamedClaimSlices.value.length} slices · ${currency.value.trim() || "PHP"} ${namedClaimSliceTotal.value.toLocaleString("en-US", { maximumFractionDigits: 2 })}`
            : sliceMode.value === "open"
              ? `open · max ${sliceSummary.value.max_slices}`
              : sliceMode.value === "fixed"
                ? `fixed · ${sliceSummary.value.slices ?? 1}`
                : "whole amount",
      },
    ];
  },
);

const sanitizedInstructionPayload = computed<Record<string, unknown>>(() => {
  return buildPayloadShape(true, null, true);
});

const engineeringPreviewJson = computed<string>(() => {
  return JSON.stringify(buildPayloadShape(false, null, true), null, 2);
});
const engineeringPreviewExportMessage = ref("");
const engineeringPreviewClipboard = useClipboard();

async function copyEngineeringPreview(): Promise<void> {
  const copied = await engineeringPreviewClipboard.copy(engineeringPreviewJson.value);
  engineeringPreviewExportMessage.value = copied
    ? "JSON copied."
    : "Could not copy. Use Download JSON instead.";
}

function downloadEngineeringPreview(): void {
  const blob = new Blob([engineeringPreviewJson.value], { type: "application/json;charset=utf-8" });
  const href = URL.createObjectURL(blob);
  const anchor = document.createElement("a");
  anchor.href = href;
  anchor.download = "pay-code-instructions.json";
  document.body.appendChild(anchor);
  try {
    anchor.click();
    engineeringPreviewExportMessage.value = "JSON download started.";
  } finally {
    anchor.remove();
    URL.revokeObjectURL(href);
  }
}

const previewDraftFingerprint = computed<string>(() => {
  return JSON.stringify({
    instructions: sanitizedInstructionPayload.value,
    preview_state: previewSimulationState.value,
  });
});

const previewStale = computed<boolean>(() => {
  return (
    previewStatus.value === "ready" &&
    previewDraftSnapshot.value !== null &&
    previewDraftSnapshot.value !== previewDraftFingerprint.value
  );
});

watch(canvasView, (view): void => {
  if (
    view === "claim" &&
    previewStatus.value === "idle" &&
    !previewProcessing.value
  ) {
    void generateClaimPreview(false);
  }
});

watch(settlementWorkflowChosen, (chosen, previouslyChosen): void => {
  if (chosen && !previouslyChosen && canvasView.value === 'claim' && canGenerateClaimPreview.value) {
    void generateClaimPreview(false);
  }
});

const settlementRulesSummary = computed<Record<string, unknown> | null>(() => {
  const minPayment = Number(rulesMinPayment.value);
  const maxPayment = Number(rulesMaxPayment.value);
  const rules: Record<string, unknown> = {};
  if (isSettlementVoucher.value && settlementRepayment.value) {
    rules.settlement_mode = "disburse_then_repay";
  }

  if ((!isSettlementVoucher.value || settlementRepayment.value) && Number.isFinite(minPayment) && minPayment > 0) {
    rules.min_payment = minPayment;
  }

  if ((!isSettlementVoucher.value || settlementRepayment.value) && Number.isFinite(maxPayment) && maxPayment > 0) {
    rules.max_payment = maxPayment;
  }

  if (rulesAllowOverpayment.value) {
    rules.allow_overpayment = true;
  }

  if (rulesAutoCloseOnFullPayment.value) {
    rules.auto_close_on_full_payment = true;
  }

  if (isSettlementVoucher.value && settlementRepayment.value) {
    rules.allow_overpayment = false;
    rules.auto_close_on_full_payment = true;
  }

  return Object.keys(rules).length > 0 ? rules : null;
});

const executionSummary = computed<Record<string, unknown> | null>(() => {
  if (reusableBalance.value || !includeExecutionInstruction.value) {
    return null;
  }

  const pipeline = executionPipeline.value
    .split(",")
    .map((item) => item.trim())
    .filter((item) => item.length > 0);
  const visibility = executionVisibility.value
    .split(",")
    .map((item) => item.trim())
    .filter((item) => item.length > 0);
  const metadata = executionMetadata.value.trim();

  return {
    schema: executionSchema.value.trim() || "voucher.execution.v1",
    driver: executionDriver.value.trim() || "default",
    ...(executionMode.value.trim() === ""
      ? {}
      : { mode: executionMode.value.trim() }),
    ...(pipeline.length === 0 ? {} : { pipeline }),
    ...(executionFallback.value.trim() === ""
      ? {}
      : { fallback: executionFallback.value.trim() }),
    ...(visibility.length === 0 ? {} : { visibility }),
    ...(metadata === ""
      ? {}
      : {
          metadata: {
            operator_note: metadata,
          },
        }),
  };
});

const livePricingPayload = computed<Record<string, unknown>>(() => {
  const payload = buildPayloadShape(true, amountCalculatorPreview.value);
  if (valueFlowVisible.value && valueFlowDestination.value) {
    const execution = payload.execution as Record<string, unknown> | undefined;
    if (execution?.schema === "voucher.execution.v2") {
      execution.value_flow = { destination: valueFlowDestination.value };
    } else {
      payload.value_flow = { destination: valueFlowDestination.value };
    }
  }
  return payload;
});
const canEstimateLivePricing = computed<boolean>(() => {
  const normalizedAmount =
    amountCalculatorPreview.value ?? Number(amount.value);
  const normalizedCount = Number(count.value);

  return (
    valueFlowValid.value &&
    Number.isFinite(normalizedAmount) &&
    (normalizedAmount > 0 || (philhealthSettlement.value && Number(targetAmount.value) > 0 && valueFlowDestination.value !== "" && selectedInputFields.value.length > 0)) &&
    Number.isFinite(normalizedCount) &&
    normalizedCount > 0
  );
});
const {
  estimate: livePricingEstimate,
  estimatePayload: livePricingEstimatePayload,
  estimating: livePricingEstimating,
  estimateError: livePricingEstimateError,
  refreshEstimate: refreshLivePricingEstimate,
} = usePayCodeCostEstimate(livePricingPayload, canEstimateLivePricing);
const documentPricingCurrent = computed(() => !livePricingEstimating.value && livePricingEstimateError.value === null && livePricingEstimate.value !== null && livePricingEstimatePayload.value === JSON.stringify(livePricingPayload.value));
const serviceFeeAmount = computed(() => documentPricingCurrent.value ? optionalMoney(livePricingEstimate.value?.total) : null);
const serviceFeeStatus = computed(() => {
  if (serviceFeeAmount.value !== null) return null;
  if (livePricingEstimateError.value) return 'Fee estimate unavailable';
  if (!canEstimateLivePricing.value) return 'Complete the order details to calculate the fee';
  return 'Calculating fee…';
});
const issuerFeeLabel = computed(() => `Issuer pays${serviceFeeAmount.value === null ? '' : ` ${formatAccountMoney(serviceFeeAmount.value)}`} at issuance`);
const payerFeeLabel = computed(() => `Customer pays${serviceFeeAmount.value === null ? '' : ` ${formatAccountMoney(serviceFeeAmount.value)}`} with the payment`);
const documentPricingMessage = computed(() => {
  if (!selectedInputFields.value.includes('documents') || !claimDocumentsValid.value) return null;
  if (!canEstimateLivePricing.value) return 'Enter the required order details to calculate the document charge.';
  if (livePricingEstimateError.value !== null) return 'Could not calculate the document charge. Please try again.';
  if (!documentPricingCurrent.value) return 'Calculating the document charge…';
  if (!livePricingEstimate.value?.charges?.some(charge => charge.catalog_item_reference === 'inputs.fields.documents')) return 'Document pricing is unavailable. Ask an operator to update the active pricing catalog before issuing.';
  return null;
});
const liveFundingPreflightPayload = computed<Record<string, unknown>>(() =>
  buildPayloadShape(false, amountCalculatorPreview.value),
);
const {
  preflight: liveFundingPreflight,
  preflighting: liveFundingPreflighting,
  preflightError: liveFundingPreflightError,
  refreshPreflight: refreshLiveFundingPreflight,
} = useIssuanceFundingPreflight(
  liveFundingPreflightPayload,
  computed(() => canEstimateLivePricing.value && !props.publicMode),
);
const liveAccountDebit = computed<number | null>(() =>
  optionalMoney(livePricingEstimate.value?.account_debit),
);
const liveAccountDebitFormatted = computed<string | null>(() =>
  liveAccountDebit.value === null
    ? null
    : formatAccountMoney(liveAccountDebit.value),
);
const amountCalculatorEstimatedCost = computed<string | null>(() => {
  if (
    amountCalculatorEstimatePending.value ||
    livePricingEstimateError.value !== null
  ) {
    return null;
  }

  return liveAccountDebitFormatted.value;
});
const livePricingCurrency = computed<string>(
  () => livePricingEstimate.value?.currency?.trim() || currency.value,
);
const liveAccountDebitPending = computed<boolean>(
  () =>
    canEstimateLivePricing.value &&
    liveAccountDebit.value === null &&
    livePricingEstimateError.value === null,
);
const liveAccountDebitAffordability = computed<
  "unknown" | "affordable" | "insufficient-client-funds"
>(() => {
  const funding = liveFundingPreflight.value?.funding;
  if (funding && 'account_shortfall_minor' in funding) {
    if (typeof funding.account_shortfall_minor !== 'number') return 'unknown';
    return funding.account_shortfall_minor > 0 ? 'insufficient-client-funds' : 'affordable';
  }
  const execution = funding?.execution;
  if (execution === "direct") {
    return "affordable";
  }

  if (execution === "payment_required") {
    return "insufficient-client-funds";
  }

  if (
    liveAccountDebit.value === null ||
    typeof props.clientFundsMinor !== "number" ||
    !Number.isFinite(props.clientFundsMinor)
  ) {
    return "unknown";
  }

  const accountDebitMinor = Math.round(liveAccountDebit.value * 100);

  return accountDebitMinor > Math.round(props.clientFundsMinor)
    ? "insufficient-client-funds"
    : "affordable";
});
const liveAccountDebitExceedsClientFunds = computed<boolean>(
  () => liveAccountDebitAffordability.value === "insufficient-client-funds",
);
const requiresOnDemandFunding = computed<boolean>(() => {
  const execution = liveFundingPreflight.value?.funding?.execution;

  if (execution === "payment_required") {
    return true;
  }

  if (execution === "direct") {
    return false;
  }

  if (!props.onDemandIssuancePolicy?.enabled) {
    return false;
  }

  return props.onDemandIssuancePolicy.basis === "full_amount" ||
    liveAccountDebitAffordability.value === "insufficient-client-funds";
});
const issueActionLabel = computed<string>(() => {
  if (onboardingEnabled.value) {
    return requiresOnDemandFunding.value ? "Fund and Issue Invitation" : "Issue Invitation";
  }

  return requiresOnDemandFunding.value
    ? "Fund and Issue Pay Code"
    : "Issue Pay Code";
});

function previewAmountInCalculator(value: number | null): void {
  amountCalculatorPreview.value = value;

  if (value === null) {
    amountCalculatorEstimatePending.value = false;

    return;
  }

  amountCalculatorEstimatePending.value =
    value !== Number(amount.value) || liveAccountDebit.value === null;
}

watch([livePricingEstimate, livePricingEstimateError], () => {
  if (amountCalculatorPreview.value !== null) {
    amountCalculatorEstimatePending.value = false;
  }
});

async function submit(): Promise<void> {
  if (!canSubmit.value || processing.value || invoiceUploading.value || routeUrl.value === null) {
    return;
  }

  if (riderLinkError.value !== null) {
    submissionErrors.value = [{ path: 'rider.url', field: 'Rider → Link', message: riderLinkError.value }];
    submissionErrorHeading.value = 'Fix these fields before issuing';
    submissionReference.value = newSubmissionReference();
    void reportIssuanceFailure(submissionReference.value, buildIssuancePayload(), undefined, true);
    await focusIssuanceField('rider.url');
    return;
  }
  submissionReference.value = newSubmissionReference();
  diagnosticReportState.value = 'idle';
  diagnosticCopied.value = false;
  processing.value = true;
  lastStatus.value = "submitting";
  lastMessage.value =
    "Submitting through the idempotency-protected issuance handoff.";
  submissionErrors.value = [];
  submissionErrorHeading.value = "Fix these fields before issuing";

  const payload = buildIssuancePayload();
  const signature = JSON.stringify(payload);
  if (retryAttempt === null || retryAttempt.signature !== signature) {
    retryAttempt = { signature, key: generateIdempotencyKey() };
  }
  const idempotencyKey = invoiceOrderKey.value ?? retryAttempt.key;

  emit("submitStart", payload);

  try {
    if (props.publicMode) {
      await saveCheckoutDraft(payload);
    }

    const response = await fetch(routeUrl.value, {
      method: "POST",
      credentials: "same-origin",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        "Idempotency-Key": idempotencyKey,
        "X-XChange-Submission-Reference": submissionReference.value,
        "X-Requested-With": "XMLHttpRequest",
        ...(props.publicMode && props.turnstile?.enabled
          ? { "X-Turnstile-Token": props.turnstileToken ?? "" }
          : {}),
        ...csrfHeader(),
      },
      body: JSON.stringify(payload),
    });

    const body = await safeJson(response);

    if (!response.ok || (response.redirected && response.url?.includes('/login')) || (response.ok && !body.schema && !body.result && !body.status)) {
      const failure = issuanceFailure(response.redirected && response.url?.includes('/login') ? 401 : response.status ?? 422, body);
      const normalizedErrors = failure.errors;
      const issuanceIsBusy =
        stringValue(body.code) === "PAY_CODE_ISSUANCE_BUSY";
      const issuanceIsPaused =
        props.publicMode && stringValue(body.code) === "PUBLIC_ISSUANCE_PAUSED";

      if (issuanceIsPaused) {
        publicIssuancePaused.value = true;
      }

      lastStatus.value = "failed";
      if (issuanceIsPaused) {
        lastMessage.value = "No payment was requested. Your Pay Code order was not created.";
        submissionErrorHeading.value = "New orders are temporarily paused";
      } else {
        lastMessage.value = issuanceIsBusy
          ? "No Pay Code was issued or charged. Please try again."
          : normalizedErrors.length > 0
            ? "Your Pay Code needs a few corrections before it can be issued."
            : (stringValue(body.message) ?? "The Pay Code could not be issued.");
        submissionErrorHeading.value = issuanceIsBusy
          ? "Issuance is temporarily busy"
          : failure.heading;
      }
      submissionErrors.value = issuanceIsPaused || issuanceIsBusy
        ? [{ field: "Submission", message: lastMessage.value }]
        : normalizedErrors;
      if (!issuanceIsPaused && !issuanceIsBusy && !normalizedErrors.some(error => error.path)) {
        lastMessage.value = failure.errors[0]?.message ?? lastMessage.value;
      }
      void reportIssuanceFailure(submissionReference.value, payload, response);
      emit("submitError", body);

      return;
    }

    if (body.schema === "x-change.cockpit.reserve-issuance.v1") {
      retryAttempt = null;
      lastStatus.value = "processing";
      lastMessage.value = "Preparing your Pay Code. Please do not submit it again.";
      submissionErrors.value = [];
      reserveProgress.track(body as ReserveIssuance);
      emit("submitSuccess", body);
      return;
    }

    retryAttempt = null;
    invoiceUploads.value = [];
    invoiceOrderKey.value = null;
    if (body.schema === "x-change.cockpit.on-demand-issuance-funding.v1") {
      checkoutDraftToken.value = null;
      checkoutDraftMessage.value = null;
      issuanceProgress.dismissed.value = false;
      onDemandFundingDialogOpen.value = true;
      onDemandFundingProjection.value =
        body as CockpitOnDemandIssuanceFundingProjection;
      lastStatus.value = "awaiting_funds";
      lastMessage.value =
        "The instruction is frozen. Complete the exact payment to issue the Pay Code.";
      submissionErrors.value = [];
      emit("submitSuccess", body);

      return;
    }

    lastStatus.value = body.status === "replayed" ? "replayed" : "issued";
    lastMessage.value =
      body.status === "replayed"
        ? "Idempotent replay returned the existing operator-safe result."
        : "Pay Code issued through the existing x-change issuance handoff.";
    submissionErrors.value = [];
    submissionErrorHeading.value = "Fix these fields before issuing";
    lastResponse.value = body;
    issuedPayCodeDialogOpen.value = resultCode.value !== null;
    emit("submitSuccess", body);
  } catch {
    const failure = issuanceFailure(0, {});
    lastStatus.value = 'failed';
    lastMessage.value = failure.errors[0].message;
    submissionErrorHeading.value = failure.heading;
    submissionErrors.value = failure.errors;
    void reportIssuanceFailure(submissionReference.value, payload);
    emit('submitError', { message: lastMessage.value });
  } finally {
    processing.value = false;
    if (props.publicMode && props.turnstile?.enabled) {
      emit("resetTurnstile");
    }
  }
}

async function saveCheckoutDraft(payload: Record<string, unknown>): Promise<void> {
  if (savingCheckoutDraft.value) {
    return;
  }

  savingCheckoutDraft.value = true;

  try {
    const response = await fetch(savePublicCheckoutDraft().url, {
      method: "POST",
      credentials: "same-origin",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        "X-Requested-With": "XMLHttpRequest",
        ...(checkoutDraftToken.value
          ? { "X-XChange-Guest-Checkout-Token": checkoutDraftToken.value }
          : {}),
        ...csrfHeader(),
      },
      body: JSON.stringify({ instructions: payload }),
    });

    if (!response.ok) {
      throw new Error("The checkout draft could not be saved. Try again shortly.");
    }

    const draft = await safeJson(response);
    checkoutDraftToken.value = stringValue(draft.guest_token);
    checkoutDraftMessage.value = "Checkout draft saved in this browser. No payment is needed yet.";
  } finally {
    savingCheckoutDraft.value = false;
  }
}

async function saveCheckoutDraftFromButton(): Promise<void> {
  try {
    await saveCheckoutDraft(buildIssuancePayload());
  } catch (error) {
    checkoutDraftMessage.value = error instanceof Error ? error.message : "The checkout draft could not be saved.";
  }
}

function setIssuedVoucherResult(voucher: ReserveIssuedVoucher): void {
  lastResponse.value = {
    status: "issued",
    result: {
      code: voucher.code,
      stamp_provider: voucher.stamp_provider,
      stamp_presentation: voucher.stamp_presentation,
      amount: voucher.amount,
      currency: voucher.currency,
      links: {
        redeem: voucher.claim_url,
        redeem_path: voucher.claim_url,
        claim_qr: voucher.claim_qr,
        qr_artifacts: voucher.qr_artifacts,
        share_card: voucher.share_card_url,
        cockpit_detail: voucher.detail_url,
      },
    },
  };
}

function handleReservePreparing(voucher: ReserveIssuedVoucher): void {
  preparingReserveCode.value = voucher.code;
  setIssuedVoucherResult(voucher);
  lastMessage.value = "Pay Code created. Preparing funds.";
  issuedPayCodeDialogOpen.value = true;
}

function handleReserveIssued(voucher: ReserveIssuedVoucher): void {
  const alreadyPresented = preparingReserveCode.value === voucher.code;
  setIssuedVoucherResult(voucher);
  lastStatus.value = "issued";
  lastMessage.value = "Escrow verified and Pay Code issued.";
  liveFundingPreflight.value = null;
  void refreshLiveFundingPreflight();
  if (!alreadyPresented) issuedPayCodeDialogOpen.value = true;
}

function handleOnDemandIssued(
  projection: CockpitOnDemandIssuanceFundingProjection,
): void {
  const voucher = projection.order.voucher;

  if (voucher === null) {
    return;
  }

  setIssuedVoucherResult(voucher);
  lastStatus.value = "issued";
  lastMessage.value = "Payment verified and Pay Code issued.";
  onDemandFundingProjection.value = projection;
  const showResult = onDemandFundingDialogOpen.value && !issuanceProgress.dismissed.value;
  onDemandFundingDialogOpen.value = false;
  issuedPayCodeDialogOpen.value = showResult;
  issuanceReadyNotice.value = !showResult;
}

function handleOnDemandClosed(
  projection: CockpitOnDemandIssuanceFundingProjection,
): void {
  issuanceProgress.dismissed.value = true;
  onDemandFundingDialogOpen.value = false;

  if (["expired", "cancelled"].includes(projection.status)) {
    onDemandFundingProjection.value = null;
    lastStatus.value = "ready";
    lastMessage.value =
      projection.order.late_payment_disposition === "client_funds"
        ? "The late payment was added to Client Funds. You may prepare a new Pay Code."
        : "Ready to prepare another Pay Code.";
    emit("fundingFlowClosed");

    return;
  }

  lastStatus.value = "awaiting_funds";
  lastMessage.value =
    "Your order is still active. We’ll keep checking its progress.";
  emit("fundingFlowClosed");
}

function generateAnotherAfterOnDemandIssuance(): void {
  issuedPayCodeDialogOpen.value = false;
  onDemandFundingProjection.value = null;
  lastResponse.value = null;
  lastStatus.value = "ready";
  lastMessage.value = "Ready to issue another Pay Code.";
  void focusAmountEditor();
}

function handleOnDemandCancelled(): void {
  onDemandFundingDialogOpen.value = false;
  onDemandFundingProjection.value = null;
  lastStatus.value = "ready";
  lastMessage.value = "Funding cancelled safely. No Pay Code was issued.";
  emit("fundingFlowClosed");
}

function handleIssuedPayCodeDialogClosed(): void {
  issuedPayCodeDialogOpen.value = false;
  // The issued receipt is already complete. Release the funding projection so
  // the next issuance can be prepared without requiring the operator to use
  // the explicit "Generate another" action.
  onDemandFundingProjection.value = null;
  emit("fundingFlowClosed");
}

async function generateClaimPreview(refreshPreview = false): Promise<void> {
  if (!canGenerateClaimPreview.value || claimPreviewRouteUrl.value === null) {
    return;
  }

  const submittedFingerprint = previewDraftFingerprint.value;
  previewProcessing.value = true;
  previewStatus.value = "idle";
  previewMessage.value = refreshPreview
    ? "Refreshing the claim walkthrough preview."
    : "Rendering the claim walkthrough preview.";

  try {
    const response = await fetch(claimPreviewRouteUrl.value, {
      method: "POST",
      credentials: "same-origin",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        "X-Requested-With": "XMLHttpRequest",
        ...csrfHeader(),
      },
      body: JSON.stringify({
        ...buildPayload(),
        refresh_preview: refreshPreview,
        preview_profile: "issuer",
        preview_state: previewSimulationState.value,
      }),
    });
    const body = await safeJson(response);

    if (!response.ok) {
      previewStatus.value = "failed";
      previewMessage.value =
        stringValue(body.message) ??
        "The claim walkthrough preview could not be generated.";
      previewResult.value = null;
      previewDraftSnapshot.value = null;

      return;
    }

    previewStatus.value = "ready";
    previewMessage.value =
      body.cache_hit === true
        ? "Cached claim walkthrough preview is ready."
        : "Claim walkthrough preview is ready.";
    previewResult.value =
      body as unknown as CockpitClaimExperiencePreviewManifest;
    previewDraftSnapshot.value = submittedFingerprint;
  } catch (error) {
    previewStatus.value = "failed";
    previewMessage.value =
      error instanceof Error
        ? error.message
        : "The claim walkthrough preview could not be generated.";
    previewResult.value = null;
    previewDraftSnapshot.value = null;
  } finally {
    previewProcessing.value = false;
  }
}

function selectClaimPreviewSimulationState(state: string): void {
  if (state === previewSimulationState.value) {
    return;
  }

  previewSimulationState.value = state;
  void generateClaimPreview(true);
}

function refreshReadModel(): void {
  if (!canRefreshReadModel.value) {
    return;
  }

  router.reload({
    only: ["quick_generate_read_model"],
  });
}

function buildPayload(): Record<string, unknown> {
  return buildPayloadShape(false, null, true);
}

function buildIssuancePayload(): Record<string, unknown> {
  const payload = buildPayload();
  if (invoiceUploads.value.length && (isPayableVoucher.value || isSettlementVoucher.value)) payload.issuer_invoice_drafts = invoiceUploads.value.map((item) => item.reference);
  const estimate = livePricingEstimate.value;

  if (
    typeof estimate?.commercial_offering_reference === "string" &&
    typeof estimate.commercial_offering_version === "number" &&
    typeof estimate.commercial_offering_snapshot_hash === "string"
  ) {
    payload._pricing = {
      offering_reference: estimate.commercial_offering_reference,
      offering_version: estimate.commercial_offering_version,
      offering_snapshot_hash: estimate.commercial_offering_snapshot_hash,
      ...(typeof estimate.commercial_quote_reference === "string"
        ? { quote_reference: estimate.commercial_quote_reference }
        : {}),
    };
  }

  return payload;
}

function buildPayloadShape(
  redactSensitive: boolean,
  amountOverride: number | null = null,
  includePricing = false,
): Record<string, unknown> {
  const normalizedAmount =
    amountOverride === null ? Number(amount.value) : amountOverride;
  const normalizedCount = Number(count.value);
  const campaign = campaignMetadata();
  const cash: Record<string, unknown> = {
    amount: philhealthSettlement.value || isPayableVoucher.value ? 0 : (Number.isFinite(normalizedAmount) ? normalizedAmount : amount.value),
    currency: currency.value.trim() || "PHP",
    validation: validationSummary.value,
  };

  if (!reusableBalance.value && settlementRail.value.trim() !== "") {
    cash.settlement_rail = settlementRail.value.trim();
  }

  cash.fee_strategy = feeStrategy.value;

  if (effectiveCashType.value !== "") {
    cash.type = effectiveCashType.value;
  }

  if (effectiveMandates.value.length > 0) {
    cash.mandates = effectiveMandates.value;
  }

  const validation = { ...validationSummary.value };

  if (redactSensitive && "secret" in validation) {
    validation.secret = "[redacted secret]";
  }

  cash.validation = validation;

  const preserveLegacyExecution = includeExecutionInstruction.value && executionSchema.value.trim() === "voucher.execution.v1";
  const execution = philhealthSettlement.value ? {
    schema: "voucher.execution.v2",
    driver: "settlement_envelope",
    settlement: { driver: "philhealth-bst", readiness_gate: "settleable" },
    events: {
      attest: { actor: "beneficiary", surface: "claim", authentication: "anonymous", requires: [] },
      review: { actor: "hospital_reviewer", surface: "claim", authentication: "required", requires: ["attestation_recorded"] },
      settle: { actor: "payer", surface: "pay", authentication: "optional", requires: ["settlement_ready", "confirmed_payment"] },
    },
  } : reusableBalance.value ? (preserveLegacyExecution ? null : { schema: "voucher.execution.v2", driver: "stored_value" }) : onboardingEnabled.value
    ? { schema: preserveLegacyExecution ? "voucher.execution.v1" : "voucher.execution.v2", driver: "onboarding_account_provisioning" }
    : voucherType.value === "payable" && eventSubscriptions.value.length > 0 && eventWebhookError.value === null
    ? { schema: "voucher.execution.v2", driver: "default", events: { settle: { actor: "payer", surface: "pay", authentication: "optional", requires: ["confirmed_payment"] } } }
    : executionSummary.value ??
    (!reusableBalance.value && !onboardingEnabled.value
      ? { schema: "voucher.execution.v2", driver: "default" }
      : null);
  const destination = valueFlowVisible.value && valueFlowDestination.value
    ? { destination: redactSensitive
        ? valueFlowDestination.value.replace(/:[0-9]+(?=\.client_funds$|$)/, ":[redacted]")
        : valueFlowDestination.value }
    : null;
  const isV2Execution = execution?.schema === "voucher.execution.v2";
  const estimate = includePricing ? livePricingEstimate.value : null;
  const reference = estimate?.commercial_quote_reference;
  const pricing = isV2Execution && typeof reference === "string"
    && /^commercial-quote:[a-f0-9]{64}$/.test(reference)
    && typeof estimate?.currency === "string"
    && livePricingEstimatePayload.value === JSON.stringify(livePricingPayload.value)
    ? { quote_reference: reference, currency: estimate.currency,
        fee_bearer: isPayableVoucher.value || isSettlementVoucher.value ? feeBearer.value : "issuer",
        quote_hash: reference.slice("commercial-quote:".length) }
    : null;
  const stamp = riderSummary.value.stamp as Record<string, unknown> | undefined;
  const presentation = isV2Execution && typeof stamp?.design_id === "string" && typeof stamp?.design_version === "number"
    ? { stamp: {
        design_id: stamp.design_id,
        design_version: stamp.design_version,
        show_logo: stamp.show_logo,
        show_tagline: stamp.show_tagline,
        claim_marker: stamp.claim_marker,
      } }
    : null;

  const payload: Record<string, unknown> = {
    cash,
    ...(pricing === null ? {} : { pricing }),
    ...(presentation === null ? {} : { presentation }),
    ...((isPayableVoucher.value || isSettlementVoucher.value) ? { fee_bearer: feeBearer.value } : {}),
    ...(destination && !isV2Execution ? { value_flow: destination } : {}),
    ...(executableSlicePlan.value === null
      ? {}
      : { slice_plan: executableSlicePlan.value }),
    ...(reusableBalance.value
      ? {
          stored_value: {
            enabled: true,
            replenishable: storedValueReplenishable.value,
            maximum_balance: normalizedStoredValueMaximumBalance.value,
            otp_required_above: normalizedStoredValueOtpAbove.value,
          },
        }
      : {}),
    ...(onboardingEnabled.value ? { onboarding: true } : {}),
    ...(provider.value.trim() === ""
      ? {}
      : { provider: provider.value.trim() }),
    inputs: {
      fields: selectedInputFields.value,
      requirements: verificationSummary.value,
      ...(selectedInputFields.value.includes("documents") ? { documents: claimDocuments.value.map((document) => ({ ...document, label: document.label.trim() })) } : {}),
    },
    count:
      Number.isFinite(normalizedCount) && normalizedCount > 0
        ? Math.round(normalizedCount)
        : 1,
    feedback: feedbackSummary.value,
    rider: riderSummary.value,
    validation: structuredValidationSummary.value,
    claim: {
      outcomes: [
        claimOutcome.value === "account_funding"
          ? {
              key: "account_funding",
              pricing_profile: "account-funding-v1",
            }
          : {
              key: "provider_disbursement",
            },
      ],
      selection: "server",
      consumption: "one_of",
      default_outcome: claimOutcome.value,
      onboarding: {
        mode: "if_required",
      },
      claimant: {
        mode: "unbound",
      },
      profile: "voucher.claim.v1",
    },
    metadata: {
      ...(campaign === null ? {} : { campaign }),
      custom: {
        ...(specializedJourney.value === null ? {} : { app_journey: {
          key: specializedJourney.value,
          reference: journeyReference.value.trim(),
          ...(specializedJourney.value === 'send_offshore_remittance' ? { origin_country: journeyOriginCountry.value.trim().toUpperCase() } : {}),
          ...(specializedJourney.value === 'exchange_payout' ? {
            source_currency: journeySourceCurrency.value.trim().toUpperCase(),
            source_amount: String(journeySourceAmount.value).trim(),
          } : {}),
        } }),
        ...(stampPresentation.value && !usesRiderArtwork.value ? { stamp_presentation: stampPresentation.value } : {}),
        ...(selectedTemplate.value === 'loan' && voucherType.value === 'settlement' && settlementRepayment.value ? {
          claim_presentation: {
            title: 'Receive your loan',
            primary_action_label: 'Receive loan',
            confirmation_title: 'Confirm loan details',
            confirmation_label: 'Confirm loan details',
          },
          loan_presentation: {
            destination_title: 'Where should we send your loan?',
            destination_description: 'Provide the destination for your loan.',
            confirmation_title: 'Confirm loan details',
            confirmation_label: 'Confirm Loan Details',
          },
        } : {}),
        cockpit: {
          template_key: selectedTemplate.value,
          ...(selectedTemplate.value === 'loan' && voucherType.value === 'settlement' && settlementRepayment.value ? { template_version: 1 } : {}),
          ...(activeSavedTemplate.value === null
            ? {}
            : {
                saved_template: {
                  reference: activeSavedTemplate.value.reference,
                  name: activeSavedTemplate.value.name,
                },
              }),
          source: "cockpit.quick-generate",
          builder: "guided-voucher-instruction-builder",
          ...(interpretedPrompt.value === ""
            ? {}
            : {
                interpreted_prompt: interpretedPrompt.value,
                interpreter_version: interpreterVersion.value || "unknown",
              }),
          payee: {
            kind: payeePolicy.value.kind,
            explicit_secret: payeePolicy.value.explicitSecret,
          },
          contract_summary: contractSummaryItems.value,
          ...(!reusableBalance.value
            ? { slice_plan: canonicalSlicePlan.value }
            : {}),
          ...(isAccountFundingClaim.value
            ? {
                recipient_reference:
                  payeePolicy.value.kind === "open"
                    ? recipientReference.value.trim()
                    : (payeePolicy.value.normalizedValue ?? ""),
              }
            : {}),
          ...(campaign === null
            ? {}
            : { campaign_context: "read-model-prefill" }),
        },
      },
    },
  };

  if (prefix.value.trim() !== "") {
    payload.prefix = prefix.value.trim();
  }

  if (mask.value.trim() !== "") {
    payload.mask = mask.value.trim();
  }

  if (startsAt.value.trim() !== "") {
    payload.starts_at = startsAt.value.trim();
  }

  if (effectiveExpiry.value.payload.ttl) {
    payload.ttl = effectiveExpiry.value.payload.ttl;
  }

  if (effectiveExpiry.value.payload.expires_at) {
    payload.expires_at = effectiveExpiry.value.payload.expires_at;
  }

  if (voucherType.value !== "redeemable") {
    payload.voucher_type = voucherType.value;
  }

  const normalizedTargetAmount = Number(targetAmount.value);
  const collectionTargetAmount = isPayableVoucher.value
    ? normalizedAmount
    : isSettlementVoucher.value
      ? normalizedTargetAmount
      : null;

  if (
    collectionTargetAmount !== null &&
    Number.isFinite(collectionTargetAmount) &&
    collectionTargetAmount > 0
  ) {
    payload.target_amount = collectionTargetAmount;
  }

  if (settlementRulesSummary.value !== null) {
    payload.rules = settlementRulesSummary.value;
  }

  if (execution !== null) {
    payload.execution = {
      ...execution,
      ...(isV2Execution && isSettlementVoucher.value && settlementWorkflowChosen.value && !settlementRepayment.value && !philhealthSettlement.value
        ? { metadata: { ...((execution.metadata as Record<string, unknown> | undefined) ?? {}), settlement_workflow: 'collect_for_settlement' } }
        : {}),
      ...(destination && isV2Execution ? { value_flow: destination } : {}),
      ...(isV2Execution && (isPayableVoucher.value || isSettlementVoucher.value) && requestedDocuments.value.length
        ? { document_requirements: requestedDocuments.value.filter((item) => !(philhealthSettlement.value && invoiceDraft.value && item.type === "HOSPITAL_BILL")).map((item) => ({ ...item })) }
        : {}),
    };
  }

  if (isV2Execution && (isPayableVoucher.value || isSettlementVoucher.value)) {
    const fields = paymentFields.value.filter((field) => field.label.trim() && field.value.trim()).map((field) => ({ label: field.label.trim(), value: field.value.trim() }));
    const documents = invoiceUploads.value.map((item) => ({ id: item.documentId, type: "invoice", label: item.name }));
    if (paymentDescription.value.trim() || paymentReference.value.trim() || fields.length || documents.length) {
      payload.payment_details = { description: paymentDescription.value.trim() || null, reference: paymentReference.value.trim() || null, fields, documents };
    }
  }

  const flowType = philhealthSettlement.value ? "settlement" : metadataFlowType.value.trim();
  const issuerId = metadataIssuerId.value.trim();

  if (flowType !== "") {
    (payload.metadata as Record<string, unknown>).flow_type = flowType;
  }

  if (issuerId !== "") {
    (payload.metadata as Record<string, unknown>).issuer_id = issuerId;
  }

  return payload;
}

function campaignMetadata(): Record<string, unknown> | null {
  if (!campaignContextAvailable.value) {
    return null;
  }

  return {
    planning_key: stringValue(props.campaignContext?.planning_key),
    execution_id: stringValue(props.campaignContext?.execution_id),
    campaign_id: stringValue(props.campaignContext?.campaign_id),
    audience_id: stringValue(props.campaignContext?.audience_id),
    recipient_id: stringValue(props.campaignContext?.recipient_id),
    source: stringValue(props.campaignContext?.source) ?? "campaign_cockpit",
    read_only: true,
    mutates_campaign: false,
  };
}

function generateIdempotencyKey(): string {
  if (
    typeof crypto !== "undefined" &&
    typeof crypto.randomUUID === "function"
  ) {
    return crypto.randomUUID();
  }

  return `cockpit-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function csrfHeader(): Record<string, string> {
  if (typeof document === "undefined") {
    return {};
  }

  const token = document.querySelector<HTMLMetaElement>(
    'meta[name="csrf-token"]',
  )?.content;

  return token ? { "X-CSRF-TOKEN": token } : {};
}

async function safeJson(response: Response): Promise<Record<string, unknown>> {
  try {
    const body = await response.json();

    return typeof body === "object" && body !== null
      ? (body as Record<string, unknown>)
      : {};
  } catch {
    return {};
  }
}

function stringValue(value: unknown): string | null {
  if (
    typeof value !== "string" &&
    typeof value !== "number" &&
    typeof value !== "boolean"
  ) {
    return null;
  }

  const normalized = String(value).trim();

  return normalized === "" ? null : normalized;
}

function qrArtifactValue(value: unknown): XChangeQrArtifactData | null {
  if (typeof value !== "object" || value === null) {
    return null;
  }

  const artifact = value as Record<string, unknown>;
  const kind = stringValue(artifact.kind);
  const destination = stringValue(artifact.destination);
  const imageDataUri = stringValue(artifact.image_data_uri);
  const title = stringValue(artifact.title);
  const description = stringValue(artifact.description);
  const identifier = stringValue(artifact.identifier);
  const supportedKinds: XChangeQrArtifactKind[] = [
    "claim_entry",
    "pay_code",
    "campaign_endpoint",
    "qrph_payment",
  ];

  if (
    !supportedKinds.includes(kind as XChangeQrArtifactKind) ||
    destination === null ||
    imageDataUri === null ||
    title === null ||
    description === null
  ) {
    return null;
  }

  return {
    kind: kind as XChangeQrArtifactKind,
    destination,
    image_data_uri: imageDataUri,
    title,
    description,
    identifier,
    center_mark: artifact.center_mark === "none" ? "none" : "pay_code",
  };
}

function isValidEmail(value: string): boolean {
  return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value.trim());
}

function normalizePhilippineMobile(value: string): string {
  return normalizePhilippineFeedbackMobile(value);
}

function isValidWebhookUrl(value: string): boolean {
  try {
    const url = new URL(value.trim());

    return url.protocol === "https:" || url.protocol === "http:";
  } catch {
    return false;
  }
}

function feedbackValue(channel: FeedbackChannel): string {
  if (channel === "email") {
    return feedbackEmail.value.trim().toLowerCase();
  }

  if (channel === "mobile") {
    return normalizePhilippineMobile(feedbackMobile.value);
  }

  return feedbackWebhook.value.trim();
}

function defaultFeedbackValue(channel: FeedbackChannel): string {
  if (channel === "email") {
    return defaultFeedbackEmail.value;
  }

  if (channel === "mobile") {
    return defaultFeedbackMobile.value;
  }

  return defaultFeedbackWebhook.value;
}

function setFeedbackValue(channel: FeedbackChannel, value: string): void {
  if (channel === "email") {
    feedbackEmail.value = value;

    return;
  }

  if (channel === "mobile") {
    feedbackMobile.value = value;

    return;
  }

  feedbackWebhook.value = value;
}

function toggleFeedbackChannel(
  channel: FeedbackChannel,
  enabled: boolean,
): void {
  if (!enabled) {
    setFeedbackValue(channel, "");
    autoFilledFeedback.value[channel] = null;

    return;
  }

  const fallback = defaultFeedbackValue(channel);

  if (fallback === "") {
    return;
  }

  setFeedbackValue(channel, fallback);
  autoFilledFeedback.value[channel] = fallback;
}

function namedClaimSliceId(index: number): string {
  return `slice_${index + 1}`;
}

function normalizedPayCodeAmount(): number {
  const normalizedAmount = Number(amount.value);

  return Number.isFinite(normalizedAmount) && normalizedAmount > 0
    ? normalizedAmount
    : 0;
}

function formatSliceAmount(value: number): string {
  return String(Number(value.toFixed(2)));
}

function defaultFixedSliceDescription(index: number): string {
  return `Slice ${index + 1}`;
}

function defaultWholeNamedClaimSlices(): NamedClaimSlice[] {
  return [
    {
      id: "slice_1",
      amount: formatSliceAmount(normalizedPayCodeAmount()),
      description: wholeSliceDescription,
      tag: "",
      claim_on: "",
      claim_by: "",
    },
  ];
}

function defaultOpenNamedClaimSlices(): NamedClaimSlice[] {
  return [
    {
      id: "slice_1",
      amount: formatSliceAmount(normalizedPayCodeAmount()),
      description: openSliceDescription,
      tag: "",
      claim_on: "",
      claim_by: "",
    },
  ];
}

function equalFixedNamedClaimSlices(count: number): NamedClaimSlice[] {
  const safeCount = Math.max(1, Math.round(count));
  const normalizedAmount = Number(amount.value);
  const total =
    Number.isFinite(normalizedAmount) && normalizedAmount > 0
      ? normalizedAmount
      : 0;
  const base = Number((total / safeCount).toFixed(2));
  let allocated = 0;

  return Array.from({ length: safeCount }, (_, index) => {
    const isLast = index === safeCount - 1;
    const sliceAmount = isLast ? Number((total - allocated).toFixed(2)) : base;

    allocated = Number((allocated + sliceAmount).toFixed(2));

    return {
      id: namedClaimSliceId(index),
      amount: formatSliceAmount(sliceAmount),
      description: defaultFixedSliceDescription(index),
      tag: "",
      claim_on: "",
      claim_by: "",
    };
  });
}

function cloneNamedClaimSlices(source: NamedClaimSlice[]): NamedClaimSlice[] {
  return source.map((slice) => ({ ...slice }));
}

function defaultScheduledClaimSlices(): NamedClaimSlice[] {
  return equalFixedNamedClaimSlices(2);
}

function rememberScheduledClaimSlices(): void {
  if (sliceMode.value !== "named" || namedClaimSlices.value.length === 0) {
    return;
  }

  rememberedScheduledClaimSlices.value = cloneNamedClaimSlices(
    namedClaimSlices.value,
  );
}

function configureScheduledClaimSlices(): void {
  const remembered = rememberedScheduledClaimSlices.value;
  const current =
    sliceMode.value === "named" && namedClaimSlices.value.length > 0
      ? namedClaimSlices.value
      : null;

  namedClaimSlices.value =
    remembered !== null && remembered.length > 0
      ? cloneNamedClaimSlices(remembered)
      : current !== null
        ? cloneNamedClaimSlices(current)
        : defaultScheduledClaimSlices();
  sliceMode.value = "named";
  slices.value = String(namedClaimSlices.value.length);
  maxSlices.value = String(namedClaimSlices.value.length);
  minWithdrawal.value = formatSliceAmount(
    Math.min(...namedClaimSlices.value.map((slice) => Number(slice.amount))),
  );
}

function nextNamedClaimSliceId(): string {
  const usedIds = new Set(namedClaimSlices.value.map((slice) => slice.id));
  let index = 0;

  while (usedIds.has(namedClaimSliceId(index))) {
    index += 1;
  }

  return namedClaimSliceId(index);
}

function redistributeExistingNamedClaimSliceAmounts(
  existingSlices: NamedClaimSlice[],
): NamedClaimSlice[] {
  const redistributedSlices = equalFixedNamedClaimSlices(existingSlices.length);

  return existingSlices.map((slice, index) => ({
    ...slice,
    id: namedClaimSliceId(index),
    amount:
      redistributedSlices[index]?.amount ??
      formatSliceAmount(normalizedPayCodeAmount()),
  }));
}

function configureWholeAmountSlices(): void {
  sliceMode.value = "whole";
  slices.value = "1";
  maxSlices.value = "1";
  minWithdrawal.value = formatSliceAmount(minimumWithdrawalFloor.value);
  namedClaimSlices.value = defaultWholeNamedClaimSlices();
}

function configureOpenAmountSlice(): void {
  sliceMode.value = "open";
  slices.value = "1";
  maxSlices.value = String(Math.max(2, Number(maxSlices.value) || 2));
  minWithdrawal.value = formatSliceAmount(minimumWithdrawalFloor.value);
  namedClaimSlices.value = defaultOpenNamedClaimSlices();
}

function reconcileOpenAmountSliceConstraints(): void {
  const minimum = Number(minWithdrawal.value);

  if (
    !Number.isFinite(minimum) ||
    minimum + 0.0001 < minimumWithdrawalFloor.value
  ) {
    minWithdrawal.value = formatSliceAmount(minimumWithdrawalFloor.value);
  }

  maxSlices.value = String(Math.max(1, Number(maxSlices.value) || 1));
}

function fixedSliceCount(): number {
  const normalizedSlices = Number(slices.value);

  return Number.isFinite(normalizedSlices) && normalizedSlices > 0
    ? Math.round(normalizedSlices)
    : Math.max(1, namedClaimSlices.value.length);
}

function applyTemplateSliceDefaults(
  defaults: QuickGenerateTemplateDefaults,
): void {
  if (defaults.sliceMode === "open") {
    configureOpenAmountSlice();
    maxSlices.value = String(Math.max(1, Number(defaults.maxSlices) || 1));
    minWithdrawal.value = formatSliceAmount(
      Math.max(
        Number(defaults.minWithdrawal || 0),
        minimumWithdrawalFloor.value,
      ),
    );

    return;
  }

  configureWholeAmountSlices();
  minWithdrawal.value = formatSliceAmount(
    Math.max(Number(defaults.minWithdrawal || 0), minimumWithdrawalFloor.value),
  );
}

function redistributeFixedNamedClaimSlices(count: number): void {
  const safeCount = Math.max(1, Math.round(count));

  sliceMode.value = "fixed";
  slices.value = String(safeCount);
  maxSlices.value = String(safeCount);
  minWithdrawal.value = formatSliceAmount(minimumWithdrawalFloor.value);
  namedClaimSlices.value = equalFixedNamedClaimSlices(safeCount);
}

function namedClaimSliceHasCustomMetadata(slice: NamedClaimSlice): boolean {
  return (
    slice.tag.trim() !== "" ||
    slice.claim_on.trim() !== "" ||
    slice.claim_by.trim() !== ""
  );
}

function namedClaimSliceAmountEquals(
  slice: NamedClaimSlice,
  value: number,
): boolean {
  return Math.abs(Number(slice.amount || 0) - value) < 0.01;
}

function namedClaimSlicesAreEqualFixed(): boolean {
  if (namedClaimSlices.value.length < 1) {
    return false;
  }

  const total = namedClaimSlices.value.reduce(
    (sum, slice) => sum + Number(slice.amount || 0),
    0,
  );

  if (Math.abs(total - normalizedPayCodeAmount()) >= 0.01) {
    return false;
  }

  const firstAmount = Number(namedClaimSlices.value[0]?.amount || 0);

  return namedClaimSlices.value.every((slice, index) => {
    return (
      namedClaimSliceAmountEquals(slice, firstAmount) &&
      slice.description.trim() === defaultFixedSliceDescription(index) &&
      !namedClaimSliceHasCustomMetadata(slice)
    );
  });
}

function reconcileSliceModeFromNamedClaimSlices(): void {
  const firstSlice = namedClaimSlices.value[0];

  if (
    namedClaimSlices.value.length === 1 &&
    firstSlice !== undefined &&
    namedClaimSliceAmountEquals(firstSlice, normalizedPayCodeAmount()) &&
    firstSlice.description.trim() === openSliceDescription &&
    !namedClaimSliceHasCustomMetadata(firstSlice)
  ) {
    sliceMode.value = "open";
    slices.value = "1";
    maxSlices.value = "1";
    minWithdrawal.value = formatSliceAmount(minimumWithdrawalFloor.value);

    return;
  }

  if (
    namedClaimSlices.value.length === 1 &&
    firstSlice !== undefined &&
    namedClaimSliceAmountEquals(firstSlice, normalizedPayCodeAmount()) &&
    firstSlice.description.trim() === wholeSliceDescription &&
    !namedClaimSliceHasCustomMetadata(firstSlice)
  ) {
    sliceMode.value = "whole";
    slices.value = "1";
    maxSlices.value = "1";
    minWithdrawal.value = formatSliceAmount(minimumWithdrawalFloor.value);

    return;
  }

  if (namedClaimSlicesAreEqualFixed()) {
    sliceMode.value = "fixed";
    slices.value = String(namedClaimSlices.value.length);
    maxSlices.value = String(namedClaimSlices.value.length);
    minWithdrawal.value = formatSliceAmount(minimumWithdrawalFloor.value);

    return;
  }

  sliceMode.value = "named";
  slices.value = String(Math.max(1, namedClaimSlices.value.length));
  maxSlices.value = String(Math.max(1, namedClaimSlices.value.length));
  minWithdrawal.value = formatSliceAmount(
    Math.min(...normalizedNamedClaimSlices.value.map((slice) => slice.amount)),
  );
}

function addNamedClaimSlice(): void {
  if (addSliceDisabled.value) {
    return;
  }

  const nextIndex = namedClaimSlices.value.length;
  const nextSlices = [
    ...namedClaimSlices.value,
    {
      id: nextNamedClaimSliceId(),
      amount: "0.00",
      description: defaultFixedSliceDescription(nextIndex),
      tag: "",
      claim_on: "",
      claim_by: "",
    },
  ];

  namedClaimSlices.value =
    redistributeExistingNamedClaimSliceAmounts(nextSlices);
  sliceMode.value = "named";
  slices.value = String(namedClaimSlices.value.length);
  maxSlices.value = String(namedClaimSlices.value.length);
  rememberScheduledClaimSlices();
}

function removeNamedClaimSlice(index: number): void {
  if (namedClaimSlices.value.length <= 1) {
    return;
  }

  const wasScheduled = sliceMode.value === "named";
  const wasEqualFixed = namedClaimSlicesAreEqualFixed();

  namedClaimSlices.value = namedClaimSlices.value
    .filter((_, sliceIndex) => sliceIndex !== index)
    .map((slice, sliceIndex) => ({
      ...slice,
      id: slice.id || namedClaimSliceId(sliceIndex),
    }));

  if (wasScheduled) {
    namedClaimSlices.value = redistributeExistingNamedClaimSliceAmounts(
      namedClaimSlices.value,
    );
    sliceMode.value = "named";
    slices.value = String(namedClaimSlices.value.length);
    maxSlices.value = String(namedClaimSlices.value.length);
    rememberScheduledClaimSlices();

    return;
  }

  if (wasEqualFixed && namedClaimSlices.value.length === 1) {
    configureWholeAmountSlices();

    return;
  }

  if (wasEqualFixed) {
    redistributeFixedNamedClaimSlices(namedClaimSlices.value.length);

    return;
  }

  namedClaimSlices.value = redistributeExistingNamedClaimSliceAmounts(
    namedClaimSlices.value,
  );
  reconcileSliceModeFromNamedClaimSlices();
}

function updateNamedClaimSlice(
  index: number,
  key: keyof NamedClaimSlice,
  value: string,
): void {
  const wasScheduled = sliceMode.value === "named";

  namedClaimSlices.value = namedClaimSlices.value.map((slice, sliceIndex) =>
    sliceIndex === index ? { ...slice, [key]: value } : slice,
  );

  if (wasScheduled) {
    sliceMode.value = "named";
    rememberScheduledClaimSlices();

    return;
  }

  reconcileSliceModeFromNamedClaimSlices();
}

function setSliceMode(mode: CockpitValueUseMode): void {
  if (voucherType.value === "payable" && mode !== "whole") {
    return;
  }

  if (isAccountFundingClaim.value && mode !== "whole") {
    return;
  }

  if (sliceMode.value === "named" && mode !== "named") {
    rememberScheduledClaimSlices();
  }

  if (mode === "whole") {
    configureWholeAmountSlices();

    return;
  }

  if (mode === "fixed") {
    redistributeFixedNamedClaimSlices(fixedSliceCount());

    return;
  }

  if (mode === "open") {
    configureOpenAmountSlice();

    return;
  }

  if (mode === "named") {
    configureScheduledClaimSlices();
  }
}

function setFixedSliceCount(count: number): void {
  redistributeFixedNamedClaimSlices(count);
}

function setMaximumClaims(count: number): void {
  maxSlices.value = String(Math.max(1, count));
}

function setMinimumClaimAmount(value: number): void {
  minWithdrawal.value = formatSliceAmount(value);
  reconcileOpenAmountSliceConstraints();
}

function setReusableBalance(enabled: boolean): void {
  if (enabled && !storedValueAvailable.value) {
    return;
  }

  reusableBalance.value = enabled;

  if (
    enabled &&
    Number(storedValueMaximumBalance.value || 0) < normalizedPayCodeAmount()
  ) {
    storedValueMaximumBalance.value = formatSliceAmount(
      normalizedPayCodeAmount(),
    );
  }
}

function setStoredValueReplenishable(enabled: boolean): void {
  storedValueReplenishable.value = enabled;

  if (!enabled) {
    storedValueMaximumBalance.value = formatSliceAmount(
      normalizedPayCodeAmount(),
    );
  }
}

function setStoredValueMaximumBalance(value: number): void {
  storedValueMaximumBalance.value = formatSliceAmount(
    Math.max(normalizedPayCodeAmount(), value),
  );
}

function setStoredValueOtpAbove(value: number | null): void {
  storedValueOtpAbove.value =
    value === null ? "" : formatSliceAmount(Math.max(0, value));
}

function objectValue(value: unknown): Record<string, unknown> | null {
  return typeof value === "object" && value !== null && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : null;
}

function displayValue(value: unknown, fallback = "not available"): string {
  const normalized = stringValue(value);

  return normalized ?? fallback;
}

function formatMoney(value: number): string {
  return `${currency.value.trim() || "PHP"} ${value.toLocaleString("en-US", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  })}`;
}

function formatAccountMoney(value: number): string {
  const currencyCode = livePricingCurrency.value.trim().toUpperCase() || "PHP";
  const formattedValue = value.toLocaleString("en-PH", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });

  return currencyCode === "PHP"
    ? `₱${formattedValue}`
    : `${currencyCode} ${formattedValue}`;
}

function optionalMoney(value: unknown): number | null {
  if (typeof value !== "number" && typeof value !== "string") {
    return null;
  }

  const normalized = Number(value);

  return Number.isFinite(normalized) ? normalized : null;
}

function sanitizePostIssuanceNavigationItem(
  item: CockpitQuickGeneratePostIssuanceNavigationItem,
): CockpitQuickGeneratePostIssuanceNavigationItem | null {
  const key = stringValue(item.key);
  const label = stringValue(item.label);

  if (!key || !label) {
    return null;
  }

  return {
    key,
    label,
    href: stringValue(item.href),
    status: stringValue(item.status) ?? "unknown",
    enabled: item.enabled === true,
    read_only: item.read_only !== false,
    reason: stringValue(item.reason) ?? "Read-only post-issuance destination.",
  };
}

function dataGet(source: unknown, path: string[]): unknown {
  return path.reduce<unknown>((value, key) => {
    if (typeof value !== "object" || value === null || !(key in value)) {
      return null;
    }

    return (value as Record<string, unknown>)[key];
  }, source);
}

function instructionString(
  source: unknown,
  path: string[],
  fallback = "",
): string {
  return stringValue(dataGet(source, path)) ?? fallback;
}

function instructionContentFormat(
  source: unknown,
  path: string[],
  fallback: RiderContentFormat,
): RiderContentFormat {
  const value = instructionString(source, path);

  return value === "plain" || value === "markdown" || value === "html"
    ? value
    : fallback;
}

function instructionStampFit(source: unknown, path: string[]): RiderStampFit {
  return instructionString(source, path) === "contain" ? "contain" : "cover";
}

function instructionStampPosition(
  source: unknown,
  path: string[],
): RiderStampPosition {
  const value = instructionString(source, path);

  return value === "top" ||
    value === "bottom" ||
    value === "left" ||
    value === "right"
    ? value
    : "center";
}

function instructionStampTheme(
  source: unknown,
  path: string[],
): RiderStampTheme {
  const value = instructionString(source, path);

  return value === "light" || value === "dark" ? value : "automatic";
}

function instructionStampArtworkSource(
  source: unknown,
  path: string[],
  legacySource: string,
): RiderStampArtworkSource {
  const value = instructionString(source, path);

  if (
    value === "x_change" ||
    value === "url" ||
    value === "splash" ||
    value === "none"
  ) {
    return value;
  }

  return legacySource === "url" || legacySource === "splash"
    ? legacySource
    : "x_change";
}

function instructionStampArtworkTreatment(
  source: unknown,
  path: string[],
): RiderStampArtworkTreatment {
  const value = instructionString(source, path);

  return value === "artwork" || value === "text" ? value : "automatic";
}

function instructionStampCopySource(
  source: unknown,
  path: string[],
  legacySource: string,
): RiderStampCopySource {
  const value = instructionString(source, path);

  if (
    value === "automatic" ||
    value === "message" ||
    value === "url" ||
    value === "splash" ||
    value === "custom" ||
    value === "none"
  ) {
    return value;
  }

  return legacySource === "message" ||
    legacySource === "url" ||
    legacySource === "splash"
    ? legacySource
    : "automatic";
}

function instructionStampClaimMarker(
  source: unknown,
  path: string[],
): RiderStampClaimMarker {
  const value = instructionString(source, path);

  return value === "none" ||
    value === "code" ||
    value === "both" ||
    value === "qr"
    ? value
    : "qr";
}

function instructionStampClaimMarkerPosition(
  source: unknown,
  path: string[],
): RiderStampClaimMarkerPosition {
  const value = instructionString(source, path);

  return value === "top_left" ||
    value === "top_right" ||
    value === "bottom_left"
    ? value
    : "bottom_right";
}

function instructionStringArray(source: unknown, path: string[]): string[] {
  const value = dataGet(source, path);

  if (!Array.isArray(value)) {
    return [];
  }

  return value
    .map((item) => stringValue(item))
    .filter((item): item is string => item !== null);
}

function instructionRecord(
  source: unknown,
  path: string[],
): Record<string, unknown> {
  const value = dataGet(source, path);

  return typeof value === "object" && value !== null && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : {};
}
const stampPreviewProjection = computed<PayCodeStampPreviewState>(() => ({
  stampInstructions: sanitizedInstructionPayload.value,
  amount: amount.value, currency: currency.value, provider: provider.value,
  recipient: payeeDisplayReference.value, purpose: purpose.value,
  claimOutcome: claimOutcome.value, voucherType: voucherType.value,
  expiry: canvasExpiryLabel.value, instructionKeys: canvasInstructionKeys.value,
  hasRiderDesign: usesRiderArtwork.value, riderDesignSource: riderStampPreview.value.source,
  riderDesignDocument: riderCanvasArtworkDocument.value, riderStamp: riderStampPreview.value,
  stampPresentation: stampPresentation.value, claimEntryArtifact: stampClaimEntryArtifact.value,
  quantity: count.value,
}));
watch(stampPreviewProjection, (value) => emit("stampPreview", value), { immediate: true });
</script>

<template>
  <form
    novalidate
    class="-mx-4 border-y border-emerald-200 bg-gradient-to-br from-emerald-50 via-white to-sky-50 p-4 shadow-none md:mx-0 md:rounded-3xl md:border md:shadow-sm dark:border-emerald-900/70 dark:from-emerald-950/40 dark:via-slate-950 dark:to-sky-950/30"
    data-testid="cockpit-quick-generate-submit-panel"
    @submit.prevent="submit"
  >
    <CockpitAutomaticEscrowIssue v-if="automaticEscrowUrl" :url="automaticEscrowUrl" :csrf="csrfHeader" :progress="reserveProgress.issuance.value" @track="reserveProgress.track" />
    <div v-else-if="sandboxEscrowUrl" class="space-y-2">
      <button
        type="button"
        class="rounded-md border px-3 py-2 text-sm"
        data-testid="cockpit-start-sandbox-escrow"
        :disabled="sandboxEscrowBusy || reserveProgress.issuance.value?.status === 'processing'"
        @click="startSandboxEscrow"
      >
        {{ sandboxEscrowBusy ? "Starting escrow…" : "Issue approved Pay Code from sandbox escrow" }}
      </button>
      <p v-if="sandboxEscrowError" role="alert" class="text-sm">Escrow could not be started. You can check again using this button.</p>
    </div>

    <div
      v-if="templatePickerOpen"
      class="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/60 p-0 sm:items-center sm:p-6"
      data-testid="cockpit-quick-generate-template-picker"
      @click.self="templatePickerOpen = false"
    >
      <section
        class="max-h-[88vh] w-full overflow-y-auto rounded-t-3xl bg-white p-4 shadow-2xl sm:max-w-2xl sm:rounded-3xl sm:p-6 dark:bg-slate-950"
        role="dialog"
        aria-modal="true"
        aria-labelledby="quick-generate-template-title"
      >
        <div class="flex items-start justify-between gap-4">
          <div>
            <p
              class="text-xs font-semibold uppercase tracking-[0.18em] text-emerald-700 dark:text-emerald-300"
            >
              Recommended
            </p>
            <h3
              id="quick-generate-template-title"
              class="mt-1 text-xl font-semibold text-slate-950 dark:text-slate-50"
            >
              Choose a starting template
            </h3>
          </div>
          <button
            type="button"
            class="inline-flex size-10 items-center justify-center rounded-full border border-slate-200 text-slate-600 hover:bg-slate-50 dark:border-slate-800 dark:text-slate-300 dark:hover:bg-slate-900"
            aria-label="Close template picker"
            @click="templatePickerOpen = false"
          >
            <X class="size-4" aria-hidden="true" />
          </button>
        </div>

        <div class="mt-5 grid gap-3 sm:grid-cols-2">
          <button
            v-for="template in templates"
            :key="template.key"
            type="button"
            :disabled="template.disabled"
            class="rounded-2xl border border-slate-200 p-4 text-left transition hover:border-emerald-400 hover:bg-emerald-50/60 disabled:cursor-not-allowed disabled:opacity-45 dark:border-slate-800 dark:hover:border-emerald-700 dark:hover:bg-emerald-950/30"
            data-testid="cockpit-quick-generate-template-option"
            @click="applySystemTemplate(template.key)"
          >
            <div class="flex items-start justify-between gap-3">
              <p class="font-semibold text-slate-950 dark:text-slate-50">
                {{ template.name }}
              </p>
              <Clock3 class="size-4 text-slate-400" aria-hidden="true" />
            </div>
            <p
              class="mt-2 text-sm leading-5 text-slate-600 dark:text-slate-300"
            >
              {{ template.description }}
            </p>
          </button>
        </div>

        <div class="mt-6 border-t border-slate-200 pt-5 dark:border-slate-800">
          <div class="flex items-center justify-between gap-3">
            <div>
              <p
                class="text-xs font-semibold uppercase tracking-[0.18em] text-sky-700 dark:text-sky-300"
              >
                My Templates
              </p>
              <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                Designs you saved for reuse.
              </p>
            </div>
            <span
              class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-600 dark:bg-slate-900 dark:text-slate-300"
            >
              {{ savedTemplates?.length ?? 0 }}
            </span>
          </div>

          <div
            v-if="savedTemplates?.length"
            class="mt-3 grid gap-3 sm:grid-cols-2"
          >
            <button
              v-for="template in savedTemplates"
              :key="template.reference"
              type="button"
              class="rounded-2xl border border-slate-200 p-4 text-left transition hover:border-sky-400 hover:bg-sky-50/60 dark:border-slate-800 dark:hover:border-sky-700 dark:hover:bg-sky-950/30"
              data-testid="cockpit-quick-generate-saved-template-option"
              @click="applySavedTemplate(template)"
            >
              <p class="font-semibold text-slate-950 dark:text-slate-50">
                {{ template.name }}
              </p>
              <p
                v-if="template.description"
                class="mt-1 line-clamp-2 text-sm text-slate-600 dark:text-slate-300"
              >
                {{ template.description }}
              </p>
              <p
                class="mt-3 text-[0.68rem] font-semibold uppercase tracking-wide text-slate-400"
              >
                {{ template.base_template_key }}
              </p>
            </button>
          </div>
          <div
            v-else
            class="mt-3 rounded-2xl border border-dashed border-slate-300 px-4 py-5 text-center text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400"
          >
            Save a template to find it here next time.
          </div>
        </div>
      </section>
    </div>

    <div
      v-if="saveTemplateOpen"
      class="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/60 p-0 sm:items-center sm:p-6"
      data-testid="cockpit-quick-generate-save-template-dialog"
      @click.self="saveTemplateOpen = false"
    >
      <section
        class="w-full rounded-t-3xl bg-white p-4 shadow-2xl sm:max-w-lg sm:rounded-3xl sm:p-6 dark:bg-slate-950"
        role="dialog"
        aria-modal="true"
        aria-labelledby="quick-generate-save-template-title"
      >
        <div class="flex items-start justify-between gap-4">
          <div>
            <p
              class="text-xs font-semibold uppercase tracking-[0.18em] text-emerald-700 dark:text-emerald-300"
            >
              My Templates
            </p>
            <h3
              id="quick-generate-save-template-title"
              class="mt-1 text-xl font-semibold text-slate-950 dark:text-slate-50"
            >
              {{
                activeSavedTemplate
                  ? "Save Template Changes"
                  : "Create A Template"
              }}
            </h3>
          </div>
          <button
            type="button"
            class="inline-flex size-10 items-center justify-center rounded-full border border-slate-200 text-slate-600 hover:bg-slate-50 dark:border-slate-800 dark:text-slate-300 dark:hover:bg-slate-900"
            aria-label="Close save template dialog"
            @click="saveTemplateOpen = false"
          >
            <X class="size-4" aria-hidden="true" />
          </button>
        </div>

        <div class="mt-5 grid gap-4">
          <div
            v-if="activeSavedTemplate"
            class="grid grid-cols-2 rounded-xl bg-slate-100 p-1 dark:bg-slate-900"
            data-testid="cockpit-quick-generate-template-save-mode"
          >
            <button
              type="button"
              :class="[
                'min-h-10 rounded-lg px-3 text-sm font-semibold transition',
                saveTemplateMode === 'update'
                  ? 'bg-white text-emerald-800 shadow-sm dark:bg-slate-800 dark:text-emerald-200'
                  : 'text-slate-600 dark:text-slate-300',
              ]"
              data-testid="cockpit-quick-generate-template-update-mode"
              @click="chooseSaveTemplateMode('update')"
            >
              Update “{{ activeSavedTemplate.name }}”
            </button>
            <button
              type="button"
              :class="[
                'min-h-10 rounded-lg px-3 text-sm font-semibold transition',
                saveTemplateMode === 'create'
                  ? 'bg-white text-emerald-800 shadow-sm dark:bg-slate-800 dark:text-emerald-200'
                  : 'text-slate-600 dark:text-slate-300',
              ]"
              data-testid="cockpit-quick-generate-template-create-mode"
              @click="chooseSaveTemplateMode('create')"
            >
              Save As New
            </button>
          </div>
          <label
            class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
          >
            Template Name
            <input
              v-model="saveTemplateName"
              type="text"
              maxlength="80"
              placeholder="e.g. Weekly Allowance"
              class="min-h-11 rounded-xl border border-slate-200 bg-white px-3 text-slate-950 outline-none ring-emerald-500 focus:ring-2 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
              data-testid="cockpit-quick-generate-template-name"
            />
          </label>
          <label
            class="grid gap-1.5 text-sm font-medium text-slate-700 dark:text-slate-200"
          >
            Description
            <textarea
              v-model="saveTemplateDescription"
              rows="2"
              maxlength="240"
              placeholder="Optional note for future you"
              class="rounded-xl border border-slate-200 bg-white px-3 py-2 text-slate-950 outline-none ring-emerald-500 focus:ring-2 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
              data-testid="cockpit-quick-generate-template-description"
            />
          </label>
          <div class="grid gap-2 sm:grid-cols-2">
            <label
              class="flex min-h-11 items-center gap-3 rounded-xl border border-slate-200 px-3 text-sm text-slate-700 dark:border-slate-800 dark:text-slate-200"
            >
              <input
                v-model="saveTemplateIncludeAmount"
                type="checkbox"
                class="size-4 rounded border-slate-300 text-emerald-600"
                data-testid="cockpit-quick-generate-template-include-amount"
              />
              Include Amount
            </label>
            <label
              class="flex min-h-11 items-center gap-3 rounded-xl border border-slate-200 px-3 text-sm text-slate-700 dark:border-slate-800 dark:text-slate-200"
            >
              <input
                v-model="saveTemplateIncludePurpose"
                type="checkbox"
                class="size-4 rounded border-slate-300 text-emerald-600"
                data-testid="cockpit-quick-generate-template-include-purpose"
              />
              Include Purpose
            </label>
          </div>
          <p class="text-xs leading-5 text-slate-500 dark:text-slate-400">
            Recipient details, contact destinations, secrets, and one-time dates
            are never saved.
          </p>
          <p
            v-if="saveTemplateMode === 'update'"
            class="text-xs leading-5 text-slate-500 dark:text-slate-400"
          >
            Updating affects future Pay Codes only. Already issued Pay Codes
            will not change.
          </p>
          <p
            v-if="templateSaveError"
            class="text-sm font-medium text-rose-600 dark:text-rose-300"
            data-testid="cockpit-quick-generate-template-save-error"
          >
            {{ templateSaveError }}
          </p>
          <button
            type="button"
            :disabled="templateSaving"
            class="inline-flex min-h-12 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 text-sm font-semibold text-white transition hover:bg-emerald-700 disabled:cursor-wait disabled:opacity-60"
            data-testid="cockpit-quick-generate-template-save-submit"
            @click="saveTemplate"
          >
            <Save class="size-4" aria-hidden="true" />
            {{
              templateSaving
                ? "Saving…"
                : saveTemplateMode === "update"
                  ? "Update Template"
                  : "Create Template"
            }}
          </button>
        </div>
      </section>
    </div>

    <div
      class="grid min-w-0 gap-5 2xl:grid-cols-[repeat(2,minmax(28rem,40rem))] 2xl:justify-center"
      data-testid="cockpit-quick-generate-essentials-canvas"
    >
      <div
        class="min-w-0 rounded-2xl border border-emerald-200 bg-white/80 p-4 dark:border-emerald-900/70 dark:bg-slate-950/70"
        data-testid="cockpit-quick-generate-order-card"
      >
        <div class="flex items-start justify-between gap-3">
          <div class="min-w-0 flex-1">
            <h4 class="text-lg font-semibold text-slate-950 dark:text-slate-50">
              Order
            </h4>
          </div>
        </div>
        <div v-if="reserveProgress.checking.value || reserveProgress.error.value || reserveProgress.issuance.value" class="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-slate-900" role="status" data-testid="reserve-issuance-progress">
          <p v-if="reserveProgress.issuance.value?.submitted_at">
            {{ reserveProgress.issuance.value.escrow_check?.evidence_outcome === "credit_pending" ? "Debit verified" : "Transfer submitted" }}<span v-if="reserveWaitingForBankCredit"> · waiting for bank credit verification</span> · {{ formatSettlementRailMoney(reserveProgress.issuance.value.amount_minor / 100, reserveProgress.issuance.value.currency) }} ·
            <time :datetime="reserveProgress.issuance.value.submitted_at">{{ new Date(reserveProgress.issuance.value.submitted_at).toLocaleString() }}</time>
          </p>
          <p v-if="reserveLastCheckedAt">
            Escrow last checked
            <time :datetime="reserveLastCheckedAt">{{ new Date(reserveLastCheckedAt).toLocaleString() }}</time>
          </p>
          <p v-else-if="reserveProgress.issuance.value?.submitted_at && reserveProgress.issuance.value.status === 'processing'">
            No escrow check recorded yet.
          </p>
          <p v-if="reserveProgress.checking.value">Checking your Pay Code request…</p>
          <template v-else-if="reserveProgress.error.value">
            <p>We could not check your existing request. Please check again before issuing another Pay Code.</p>
            <button type="button" class="mt-2 underline" @click="reserveProgress.issuance.value ? reserveProgress.refresh() : reserveProgress.restore()">Check again</button>
          </template>
          <template v-else-if="reserveProgress.issuance.value?.status === 'processing'">
            <p v-if="reserveProgress.issuance.value.pay_code">
              Pay Code {{ reserveProgress.issuance.value.pay_code }} will be ready to redeem once escrow is verified.
            </p>
            <template v-else>
              <p v-if="!reserveProgress.issuance.value.submitted_at">Your Pay Code is being prepared.</p>
              <p>Please do not submit it again. The stamp opens automatically once your Pay Code is issued.</p>
            </template>
            <template v-if="reserveProgress.issuance.value.check_url">
              <p v-if="reserveProgress.issuance.value.escrow_check?.outcome === 'deferred'">
                The bank check was deferred. We’ll check again automatically.
              </p>
              <p v-else-if="reserveProgress.issuance.value.escrow_check?.outcome === 'awaiting_evidence' && !reserveWaitingForBankCredit">
                Waiting for verified bank settlement evidence.
              </p>
              <p v-else-if="reserveProgress.issuance.value.escrow_check?.outcome === 'verified'">
                Escrow verified. Finishing issuance.
              </p>
              <p v-if="reserveProgress.escrowError.value || reserveProgress.issuance.value.escrow_check?.outcome === 'check_failed'">
                The escrow check is temporarily unavailable. Automatic checks continue.
              </p>
              <button type="button" class="mt-2 underline" data-testid="reserve-escrow-check"
                :disabled="reserveProgress.checkingEscrow.value" @click="reserveProgress.checkEscrow()">
                {{ reserveProgress.checkingEscrow.value ? 'Checking escrow…' : 'Check escrow now' }}
              </button>
            </template>
          </template>
          <template v-else-if="reserveProgress.issuance.value?.status === 'needs_review'">
            <p>Your request needs review. Please do not submit it again.</p>
          </template>
          <template v-else-if="reserveProgress.issuance.value?.status === 'issued'">
            <p>Pay Code || {{ reserveProgress.issuance.value.pay_code }} || is ready.</p>
            <a v-if="reserveProgress.issuance.value.detail_url" :href="reserveProgress.issuance.value.detail_url" class="mt-2 inline-block underline">View Pay Code</a>
          </template>
          <p v-else>The request could not be completed. Please review your account before trying again.</p>
        </div>
        <CockpitIssuanceProgressCard
          v-if="onDemandFundingProjection && !onDemandFundingDialogOpen && !issuedPayCodeDialogOpen"
          :projection="onDemandFundingProjection"
          :delayed="issuanceProgress.delayed.value"
          :error="issuanceProgress.error.value"
          @view="viewIssuanceProgress"
        />
        <div
          class="mt-1 flex min-w-0 flex-wrap items-center gap-2 text-sm text-slate-600 dark:text-slate-300"
          data-testid="cockpit-quick-generate-order-mode-row"
        >
          <span class="shrink-0">Workspace</span>
          <CockpitQuickGenerateSurfaceSwitch
            v-if="showWorkspaceSwitcher"
            class="w-auto p-0.5 [&>button]:min-h-7 [&>button]:px-2"
            :model-value="issuanceSurface"
            :surfaces="availableSurfaces"
            :disabled="processing"
            @update:model-value="emit('update:issuanceSurface', $event)"
          />
        </div>
        <div
          class="mt-4 grid min-w-0 items-start gap-3 sm:grid-cols-[minmax(0,18rem)_minmax(0,18rem)]"
          data-testid="cockpit-quick-generate-order-fields"
        >
          <section v-if="specializedJourney" class="grid gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3 sm:col-span-2 dark:border-slate-700 dark:bg-slate-900" data-testid="cockpit-app-journey-intake">
            <p class="text-sm font-semibold text-slate-900 dark:text-slate-100">{{ applicationJourney?.label }}</p>
            <label class="grid gap-1 text-xs font-medium text-slate-700 dark:text-slate-200">
              {{ specializedJourney === 'loan_disbursement' ? 'Loan reference' : specializedJourney === 'exchange_payout' ? 'External quote reference' : 'Remittance origin reference' }}
              <input v-model="journeyReference" required maxlength="120" data-testid="cockpit-app-journey-reference" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-950" />
            </label>
            <label v-if="specializedJourney === 'send_offshore_remittance'" class="grid gap-1 text-xs font-medium text-slate-700 dark:text-slate-200">
              Origin country
              <input v-model="journeyOriginCountry" required maxlength="2" placeholder="US" data-testid="cockpit-app-journey-origin-country" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm uppercase dark:border-slate-700 dark:bg-slate-950" />
            </label>
            <div v-if="specializedJourney === 'exchange_payout'" class="grid gap-3 sm:grid-cols-2">
              <label class="grid gap-1 text-xs font-medium text-slate-700 dark:text-slate-200">Source currency<input v-model="journeySourceCurrency" required maxlength="3" placeholder="USD" data-testid="cockpit-app-journey-source-currency" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm uppercase dark:border-slate-700 dark:bg-slate-950" /></label>
              <label class="grid gap-1 text-xs font-medium text-slate-700 dark:text-slate-200">Source amount<input v-model="journeySourceAmount" required type="text" inputmode="decimal" data-testid="cockpit-app-journey-source-amount" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-950" /></label>
              <p class="text-xs text-slate-500 sm:col-span-2 dark:text-slate-400">The Pay Code amount below is the externally quoted PHP payout. No exchange rate is calculated here.</p>
            </div>
          </section>
          <fieldset v-if="!publicMode" class="grid min-w-0 gap-2 sm:col-span-2" data-testid="cockpit-quick-generate-voucher-kind">
            <legend class="mb-2 text-sm font-semibold text-slate-900 dark:text-slate-100">What would you like to do?</legend>
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-3" role="radiogroup" aria-label="Pay Code purpose" data-testid="cockpit-quick-generate-voucher-type">
              <label v-for="option in voucherTypeOptions" :key="option.value" class="relative min-w-0" :data-testid="`cockpit-quick-generate-voucher-type-${option.value}`">
                <input v-model="voucherType" type="radio" name="cockpit-quick-generate-voucher-type" :value="option.value" :aria-label="option.label" :disabled="processing" class="peer sr-only" />
                <span class="flex min-h-14 cursor-pointer flex-col justify-center rounded-xl border border-slate-200 bg-white px-3 py-2 text-left transition peer-checked:border-emerald-500 peer-checked:bg-emerald-50 peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-emerald-600 peer-disabled:opacity-60 dark:border-slate-700 dark:bg-slate-900 dark:peer-checked:border-emerald-500 dark:peer-checked:bg-emerald-950/40">
                  <span class="text-sm font-semibold text-slate-900 dark:text-slate-100">{{ option.label }}</span>
                  <span class="text-xs leading-5 text-slate-500 dark:text-slate-400">{{ option.value === 'redeemable' ? 'Send value' : option.value === 'payable' ? 'Receive a payment' : 'Coordinate settlement' }}</span>
                </span>
              </label>
            </div>
          </fieldset>
          <fieldset v-if="!publicMode" class="grid gap-2 sm:col-span-2" data-testid="cockpit-quick-generate-issuance-type">
            <legend class="mb-2 text-xs font-semibold text-slate-700 dark:text-slate-300">Issue as</legend>
            <div class="flex flex-wrap gap-2" role="group" aria-label="Issuance type">
              <button type="button" data-testid="cockpit-quick-generate-mode-paycode" :aria-pressed="!onboardingEnabled" :disabled="processing" @click="selectIssueAction(false)" :class="!onboardingEnabled ? 'border-emerald-500 bg-emerald-50 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-100' : 'border-slate-200 bg-white text-slate-600 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300'" class="min-h-11 rounded-xl border px-4 text-sm font-semibold">Pay Code</button>
              <button type="button" data-testid="cockpit-quick-generate-mode-invitation" :aria-pressed="onboardingEnabled" :disabled="processing || philhealthSettlement" @click="selectIssueAction(true)" :class="onboardingEnabled ? 'border-emerald-500 bg-emerald-50 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-100' : 'border-slate-200 bg-white text-slate-600 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300'" class="min-h-11 rounded-xl border px-4 text-sm font-semibold">Invitation</button>
            </div>
            <p v-if="philhealthSettlement" class="text-xs text-slate-500 dark:text-slate-400">Invitation is unavailable for the PhilHealth settlement workflow.</p>
          </fieldset>
          <label v-if="isSettlementVoucher && !publicMode" class="grid gap-2 text-sm font-semibold text-slate-800 sm:col-span-2 dark:text-slate-200">
            Settlement workflow
            <select :value="settlementWorkflow" :disabled="processing" class="min-h-12 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm font-normal dark:border-slate-700 dark:bg-slate-900" data-testid="settlement-workflow" @change="selectSettlementWorkflow">
              <option value="" disabled>Select a workflow</option>
              <option value="other">Collect for settlement</option>
              <option value="repayment">Disburse, then collect</option>
              <option value="philhealth" :disabled="onboardingEnabled">PhilHealth settlement</option>
            </select>
            <span v-if="!settlementWorkflowChosen" class="text-xs font-normal text-slate-600 dark:text-slate-300">Choose how this settlement should work before issuing.</span>
            <span v-if="selectedTemplate === 'loan' && !settlementRepayment" class="text-xs font-normal text-rose-600 dark:text-rose-300">The Loan template requires disburse, then collect. Choose another template to use a different workflow.</span>
          </label>
          <div
            v-if="!philhealthSettlement"
            class="grid min-w-0 gap-1.5 text-xs font-medium text-slate-700 sm:col-span-2 dark:text-slate-300"
            data-testid="cockpit-quick-generate-amount-field"
          >
            <label
              class="flex items-center gap-1"
              for="cockpit-quick-generate-primary-amount"
            >
              {{ amountFieldLabel }}
              <CockpitFieldHelp
                :label="`About ${amountFieldLabel}`"
                :tooltip="amountFieldHelp"
              />
            </label>
            <p
              v-if="publicMode && (mutationContract?.runtime_enabled !== true || publicIssuancePaused)"
              class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs leading-5 text-amber-900 dark:border-amber-900/70 dark:bg-amber-950/30 dark:text-amber-200"
              data-testid="cockpit-quick-generate-public-paused"
              role="status"
            >
              New Pay Code orders are temporarily paused.
            </p>
            <div v-if="publicMode" class="flex flex-wrap items-center gap-3 text-xs">
              <button type="button" :disabled="savingCheckoutDraft || processing" class="rounded-lg border border-slate-300 bg-white px-3 py-2 font-semibold text-slate-700 disabled:opacity-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200" @click="saveCheckoutDraftFromButton">{{ savingCheckoutDraft ? 'Saving…' : 'Save checkout draft' }}</button>
              <span v-if="checkoutDraftMessage" role="status" class="text-slate-600 dark:text-slate-300">{{ checkoutDraftMessage }}</span>
            </div>
            <div
              class="grid min-w-0 grid-cols-1 items-start gap-1.5"
              data-testid="cockpit-quick-generate-amount-action-row"
            >
              <CockpitAmountPicker
                ref="amountInputElement"
                v-model="amount"
                class="col-start-1 row-start-1 min-w-0 w-full max-w-72"
                :disabled="processing || philhealthSettlement"
                :estimated-cost="amountCalculatorEstimatedCost"
                :estimate-pending="amountCalculatorEstimatePending"
                :estimate-affordability="liveAccountDebitAffordability"
                @preview="previewAmountInCalculator"
              />
              <span
                v-if="amountFieldError"
                class="text-[11px] font-medium text-rose-600 dark:text-rose-300"
                data-testid="cockpit-quick-generate-amount-error"
              >
                {{ amountFieldError }}
              </span>
            </div>
          </div>
          <div
            v-if="isSettlementVoucher"
            class="grid min-w-0 max-w-72 gap-1.5 text-xs font-medium text-slate-700 sm:col-span-2 dark:text-slate-300"
            data-testid="cockpit-quick-generate-target-amount-field"
          >
            <label for="cockpit-quick-generate-target-amount" class="flex items-center gap-1">
              {{ philhealthSettlement ? 'Settlement Amount' : 'Total to Collect' }}
              <CockpitFieldHelp
                :label="philhealthSettlement ? 'About Settlement Amount' : 'About Total to Collect'"
                :tooltip="philhealthSettlement ? 'The amount to be paid after the patient attestation and hospital review.' : 'The total collection target, separate from any amount disbursed.'"
              />
            </label>
            <CockpitAmountPicker
              v-model="targetAmount"
              input-id="cockpit-quick-generate-target-amount"
              test-id="cockpit-quick-generate-target-amount"
              :label="philhealthSettlement ? 'Settlement amount' : 'Total to collect'"
              :title="philhealthSettlement ? 'Settlement Amount' : 'Total to Collect'"
              :show-estimate="false"
              :invalid="Boolean(targetAmountError)"
              :disabled="processing"
            />
            <span
              v-if="targetAmountError"
              class="text-[11px] font-medium text-rose-600 dark:text-rose-300"
              data-testid="cockpit-quick-generate-target-amount-error"
            >
              {{ targetAmountError }}
            </span>
          </div>
          <div v-if="isSettlementVoucher && settlementRepayment && !philhealthSettlement" class="grid min-w-0 gap-4 rounded-2xl border border-slate-200 bg-slate-50/70 p-4 sm:col-span-2 dark:border-slate-700 dark:bg-slate-900/50" data-testid="cockpit-quick-generate-installment-controls">
            <fieldset v-if="isSettlementVoucher && settlementRepayment && !philhealthSettlement" class="grid gap-2" data-testid="settlement-repayment-control">
              <label for="settlement-repayment-amount" class="text-sm">{{ selectedTemplate === 'loan' ? 'Fixed repayment amount' : 'Fixed collection amount' }}</label>
              <CockpitAmountPicker
                :model-value="rulesMinPayment"
                input-id="settlement-repayment-amount"
                test-id="settlement-repayment-amount"
                :label="selectedTemplate === 'loan' ? 'Fixed repayment amount' : 'Fixed collection amount'"
                :title="selectedTemplate === 'loan' ? 'Fixed Repayment Amount' : 'Fixed Collection Amount'"
                :show-estimate="false"
                :disabled="processing"
                class="w-full max-w-72"
                @update:model-value="rulesMinPayment = $event; rulesMaxPayment = $event"
              />
              <p class="text-xs text-slate-600 dark:text-slate-400">Collections begin after the initial disbursement is accepted and continue until the target is paid.</p>
              <p v-if="settlementInstallmentRemainder > 0" role="alert" class="text-xs text-rose-600 dark:text-rose-300">The total to collect must be a multiple of the fixed collection amount. Adjust either amount to continue.</p>
            </fieldset>



          </div>
          <label
            class="grid w-full min-w-0 max-w-72 content-start gap-1.5 text-xs font-medium text-slate-700 dark:text-slate-300"
            data-testid="cockpit-quick-generate-recipient-field"
          >
            <span class="flex items-center gap-1">
              Pay To
              <CockpitFieldHelp
                label="About Pay To"
                tooltip="Leave blank or use CASH for an open claim. A mobile, email, @vendor, or quoted secret adds the matching safeguards."
              />
            </span>
            <input
              v-model="recipientReference"
              :type="
                payeeRequiresSecret && !payeeInputFocused ? 'password' : 'text'
              "
              class="h-12 w-full rounded-xl border bg-white px-3 text-sm text-slate-950 shadow-sm dark:bg-slate-900 dark:text-slate-50"
              :class="
                payeePolicy.kind === 'invalid' || payeePolicy.kind === 'email'
                  ? 'border-rose-300 ring-2 ring-rose-100 dark:border-rose-800 dark:ring-rose-950'
                  : 'border-slate-200 dark:border-slate-800'
              "
              data-testid="cockpit-quick-generate-primary-recipient"
              :disabled="processing"
              @focus="payeeInputFocused = true"
              @blur="payeeInputFocused = false"
            />
            <span
              v-if="payeeType !== 'anyone'"
              class="min-h-5 px-0.5 text-[0.7rem] font-normal leading-5"
              :class="
                payeePolicy.kind === 'invalid' || payeePolicy.kind === 'email'
                  ? 'text-rose-600 dark:text-rose-300'
                  : 'text-slate-500 dark:text-slate-400'
              "
              data-testid="cockpit-quick-generate-primary-recipient-help"
            >
              {{ payeeHelpText }}
            </span>
          </label>
          <div
            class="grid w-full min-w-0 max-w-72 content-start gap-1.5 text-xs font-medium text-slate-700 dark:text-slate-300"
            data-testid="cockpit-quick-generate-purpose-field"
          >
            <label for="cockpit-primary-purpose" class="flex items-center gap-1">
              Purpose
              <CockpitFieldHelp
                label="About Purpose"
                tooltip="Shown to the recipient as the Rider Message."
              />
            </label>
            <div class="relative">
              <input
                id="cockpit-primary-purpose"
                v-model="purpose"
                type="text"
                class="h-12 w-full rounded-xl border border-slate-200 bg-white pl-3 pr-12 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                data-testid="cockpit-quick-generate-primary-purpose"
                :aria-invalid="Boolean(fieldError('rider.message'))"
                :disabled="processing"
              />
              <button type="button" class="absolute inset-y-0 right-0 flex w-11 items-center justify-center rounded-r-xl text-sky-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sky-600 disabled:opacity-50 dark:text-sky-300" aria-label="Edit rider" :disabled="processing" data-testid="open-rider-editor" @click="riderEditorOpen = true"><Pencil class="size-4" aria-hidden="true" /></button>
            </div>
            <p v-if="fieldError('rider.message')" role="alert" class="text-xs text-rose-700">{{ fieldError('rider.message') }}</p>
            <button v-if="riderLinkError" type="button" class="text-left text-xs text-rose-700 underline" @click="focusIssuanceField('rider.url')" data-testid="rider-link-correction">Rider → Link: {{ riderLinkError }}</button>
          </div>
          <section
            v-if="metadataFlowType.trim() === 'collectible' && !isPayableVoucher && !isSettlementVoucher"
            class="grid min-w-0 gap-2 rounded-xl border border-emerald-200 bg-emerald-50/70 p-3 sm:col-span-2 dark:border-emerald-900 dark:bg-emerald-950/30"
            data-testid="cockpit-quick-generate-collection-destination"
            aria-label="Collection destination"
          >
            <div class="flex min-w-0 items-center justify-between gap-3">
              <span
                class="flex min-w-0 items-center gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                <span class="truncate">{{ philhealthSettlement ? 'Hospital payout destination' : 'Collection destination' }}</span>
                <CockpitFieldHelp
                  label="About Collection destination"
                  :tooltip="philhealthSettlement ? 'Choose the hospital account in Options. Verified payment is routed to that account.' : 'Payments are credited automatically to the collection account authorized for the signed-in operator.'"
                />
              </span>
              <span
                class="inline-flex shrink-0 items-center gap-1 rounded-full bg-emerald-100 px-2 py-1 text-[0.68rem] font-semibold text-emerald-800 dark:bg-emerald-900 dark:text-emerald-100"
              >
                <Check class="size-3" aria-hidden="true" />
                {{ philhealthSettlement ? (valueFlowDestination ? 'Selected' : 'Required') : 'Automatic' }}
              </span>
            </div>
            <p
              class="truncate text-sm font-semibold text-slate-950 dark:text-slate-50"
              data-testid="cockpit-quick-generate-collection-destination-label"
            >
              {{ philhealthSettlement ? (valueFlowDestination ? 'Bank / Wallet selected' : 'Choose a bank or wallet in Options') : (collectionDestination?.label ?? "Your Client Funds") }}
            </p>
            <p class="text-xs leading-5 text-slate-600 dark:text-slate-400">
              {{
                philhealthSettlement ? 'The hospital receives the verified settlement through its selected account.' : (collectionDestination?.description ??
                "Payments are credited to the collection account authorized for the signed-in operator.")
              }}
            </p>
            <span
              v-if="collectionDestinationError"
              class="text-[11px] font-medium text-rose-600 dark:text-rose-300"
              data-testid="cockpit-quick-generate-collection-destination-error"
            >
              {{ collectionDestinationError }}
            </span>
          </section>
          <div class="grid gap-2 sm:col-span-2" data-testid="cockpit-quick-generate-final-action">
              <p v-if="valueUseModeError" class="text-xs font-medium text-rose-700 dark:text-rose-300" role="alert">{{ valueUseModeError }} Open Options to change Value Use.</p>
              <div
                class="flex min-h-5 w-full min-w-0 items-baseline justify-between gap-2 px-0.5 text-xs leading-5"
                data-testid="cockpit-quick-generate-account-debit"
                :data-affordability="liveAccountDebitAffordability"
                :title="
                  liveAccountDebitExceedsClientFunds
                    ? 'Estimated Cost exceeds Client Funds.'
                    : undefined
                "
                aria-live="polite"
              >
                <button
                  type="button"
                  class="min-w-0 truncate text-left underline-offset-2 hover:underline focus-visible:rounded focus-visible:outline-2 focus-visible:outline-offset-2"
                  :class="
                    liveAccountDebitExceedsClientFunds
                      ? 'font-semibold text-rose-600 hover:text-rose-700 focus-visible:outline-rose-600 dark:text-rose-300 dark:hover:text-rose-200'
                      : 'font-medium text-slate-500 hover:text-emerald-700 focus-visible:outline-emerald-600 dark:text-slate-400 dark:hover:text-emerald-300'
                  "
                  aria-label="View estimated cost"
                  data-testid="cockpit-quick-generate-account-debit-view-cost"
                  @click="canvasView = 'cost'"
                >
                  <span class="sm:hidden">Est. cost</span>
                  <span class="hidden sm:inline">Estimated Cost</span>
                </button>
                <span
                  v-if="liveAccountDebit !== null"
                  class="shrink-0 text-right font-semibold tabular-nums"
                  :class="
                    liveAccountDebitExceedsClientFunds
                      ? 'text-rose-600 dark:text-rose-300'
                      : 'text-slate-700 dark:text-slate-200'
                  "
                  data-testid="cockpit-quick-generate-account-debit-amount"
                >
                  {{ formatAccountMoney(liveAccountDebit) }}
                </span>
                <span
                  v-else-if="liveAccountDebitPending"
                  class="shrink-0 text-right text-slate-400 dark:text-slate-500"
                  data-testid="cockpit-quick-generate-account-debit-loading"
                >
                  Calculating…
                </span>
                <span
                  v-else
                  class="shrink-0 text-right text-slate-400 dark:text-slate-500"
                  data-testid="cockpit-quick-generate-account-debit-unavailable"
                >
                  —
                </span>
              </div>
              <div v-if="!publicMode && liveFundingPreflight?.funding" class="grid gap-1 text-xs text-slate-600 dark:text-slate-300" aria-live="polite" data-testid="cockpit-funding-summary">
                <div class="flex justify-between gap-3">
                  <span>Selected account Client Funds</span><span class="font-semibold tabular-nums">{{ !balanceValuesVisible ? '••••••' : typeof liveFundingPreflight.funding.available_client_funds_minor === 'number' ? formatAccountMoney(liveFundingPreflight.funding.available_client_funds_minor / 100) : 'Not available' }}</span>
                </div>
                <div v-if="typeof liveFundingPreflight.funding.account_shortfall_minor === 'number'" class="flex justify-between gap-3">
                  <span>Additional funding required</span><span class="font-semibold tabular-nums">{{ formatAccountMoney(liveFundingPreflight.funding.account_shortfall_minor / 100) }}</span>
                </div>
                <div v-else class="flex justify-between gap-3"><span>Additional funding required</span><span>Not available</span></div>
              </div>
              <p v-else-if="!publicMode && liveFundingPreflighting" class="text-xs text-slate-500 dark:text-slate-400" role="status">Checking funding…</p>
              <div
                class="inline-flex w-full min-w-0 rounded-xl shadow-sm"
                data-testid="cockpit-quick-generate-mode-control"
                role="group"
                aria-label="Issue action"
              >
                <button
                  type="submit"
                  class="inline-flex min-h-12 min-w-0 flex-1 items-center justify-center gap-1.5 whitespace-nowrap rounded-xl bg-emerald-600 px-2.5 text-sm font-semibold text-white transition hover:bg-emerald-700 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600 sm:px-4 dark:disabled:bg-slate-800 dark:disabled:text-slate-500"
                  data-testid="cockpit-quick-generate-submit-button"
                  :aria-label="issueActionLabel"
                  :disabled="!canSubmit || processing"
                >
                  <LoaderCircle
                    v-if="processing"
                    class="size-4 animate-spin"
                    aria-hidden="true"
                    data-testid="cockpit-quick-generate-issue-spinner"
                  />
                  <TicketCheck
                    v-else
                    class="size-4 shrink-0"
                    aria-hidden="true"
                    data-testid="cockpit-quick-generate-issue-icon"
                  />
                  <span v-if="processing">Issuing…</span>
                  <template v-else>
                    <span>{{ issueActionLabel }}</span>
                  </template>
                </button>
              </div>
          </div>
        </div>

        <section
          class="mt-4 border-t border-emerald-100 pt-4 dark:border-emerald-900/70"
        >
          <button
            type="button"
            class="flex min-h-11 w-full min-w-0 items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-left text-sm font-semibold text-slate-800 transition hover:border-slate-300 hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 dark:border-slate-800 dark:bg-slate-900/70 dark:text-slate-100 dark:hover:border-slate-700 dark:hover:bg-slate-900"
            aria-haspopup="dialog"
            :aria-expanded="orderOptionsOpen"
            :aria-label="orderOptionsAccessibleLabel"
            aria-controls="cockpit-quick-generate-order-options-panel"
            data-testid="cockpit-quick-generate-order-options-toggle"
            @click="orderOptionsOpen = !orderOptionsOpen"
          >
            <span class="flex min-w-0 flex-wrap items-center gap-1.5">
              <span class="mr-0.5 shrink-0">Options</span>
              <span
                v-if="orderOptionSummaries.length === 0"
                class="inline-flex shrink-0 items-center rounded-full border border-slate-200 bg-white px-2 py-0.5 text-[0.68rem] font-semibold text-slate-500 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-400"
                data-testid="cockpit-quick-generate-order-options-default"
              >
                Default
              </span>
              <span
                v-for="summary in orderOptionSummaries"
                :key="summary.key"
                class="inline-flex shrink-0 items-center rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[0.68rem] font-semibold text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-200"
                :data-testid="`cockpit-quick-generate-order-option-summary-${summary.key}`"
              >
                {{ summary.label }}
              </span>
            </span>
            <Pencil class="size-4 shrink-0" aria-hidden="true" />
          </button>

          <Dialog v-model:open="orderOptionsOpen">
          <DialogContent class="flex h-[100dvh] max-h-[100dvh] w-full max-w-none flex-col overflow-hidden rounded-none sm:h-[min(42rem,90dvh)] sm:max-h-[90dvh] sm:max-w-xl sm:rounded-lg" :show-close-button="false">
            <DialogTitle>Options</DialogTitle>
            <DialogDescription>Configure the claim, updates, value use and transfer network.</DialogDescription>
          <div
            id="cockpit-quick-generate-order-options-panel"
            class="grid min-h-0 min-w-0 flex-1 content-start gap-4 overflow-y-auto"
            role="region"
            aria-label="Options"
            data-testid="cockpit-quick-generate-order-options-panel"
          >
            <div class="min-w-0">
              <CockpitClaimRequirementsControl
                :options="claimRequirementOptions"
                :presets="claimRequirementPresets"
                :disabled="processing"
                :editable-values="['documents']"
                help-tooltip="Information or evidence the recipient must provide before claiming."
                @toggle="toggleInputField"
                @preset="applyClaimRequirementPreset"
                @edit="showClaimDocumentSetup"
              />
              <div v-if="documentPricingMessage" class="mt-2 text-xs text-amber-700 dark:text-amber-300" role="status" data-testid="document-pricing-status">
                {{ documentPricingMessage }}
                <button v-if="livePricingEstimateError && canEstimateLivePricing" type="button" class="ml-1 underline" @click="refreshLivePricingEstimate">Retry</button>
              </div>
            </div>

            <div
              class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              data-testid="cockpit-quick-generate-primary-feedback"
            >
              <span class="flex min-w-0 items-center gap-1">
                <span class="min-w-0 truncate">Status Updates</span>
                <CockpitFieldHelp
                  label="About Status Updates"
                  :tooltip="
                    publicMode
                      ? 'Optional email or mobile destination notified after the claim.'
                      : 'Optional email, mobile, or webhook destinations notified after the claim.'
                  "
                />
              </span>
              <CockpitFeedbackDestinationInput
                v-model="feedbackDestinations"
                :defaults="feedbackDestinationDefaults"
                :unavailable="feedbackUnavailableReasons"
                :allowed-channels="publicMode ? ['email', 'mobile'] : undefined"
                :disabled="processing"
                @validation="feedbackTokenErrors = $event"
              />
              <p v-for="error in submissionErrors.filter(item => item.path?.startsWith('feedback.'))" :key="error.path" class="text-xs text-rose-600 dark:text-rose-300" role="alert" data-testid="feedback-server-error">
                {{ error.field }}: {{ error.message }}
              </p>
            </div>

            <fieldset v-if="!publicMode && (availableNotificationEvents.length > 0 || eventSubscriptions.length > 0)" class="grid gap-2 rounded-xl border border-slate-200 p-3 dark:border-slate-700" data-testid="v2-event-subscriptions">
              <legend class="px-1 text-xs font-semibold">Event updates</legend>
              <div v-for="(subscription, index) in eventSubscriptions" :key="index" class="grid gap-2 rounded-lg border border-slate-200 p-3 dark:border-slate-700" :data-testid="`v2-event-subscription-${index}`">
                <label class="grid gap-1 text-xs font-medium">
                  Event webhook URL
                  <input v-model="subscription.url" type="url" class="w-full rounded-xl border bg-white px-3 py-2 text-sm dark:bg-slate-900" :disabled="processing" :data-testid="`v2-event-webhook-url-${index}`" />
                </label>
                <label v-for="event in availableNotificationEvents" :key="event.key" class="flex items-center gap-2 text-sm">
                  <input v-model="subscription.events" type="checkbox" :value="event.key" :disabled="processing" :data-testid="`v2-event-${index}-${event.key}`" />
                  {{ event.label }}
                </label>
                <label v-for="event in subscription.events.filter((key) => !availableNotificationEvents.some((available) => available.key === key))" :key="event" class="flex items-center gap-2 text-xs text-rose-600 dark:text-rose-300">
                  <input v-model="subscription.events" type="checkbox" :value="event" :disabled="processing" />
                  Unavailable event: {{ event }}
                </label>
                <button type="button" class="justify-self-start text-xs underline" :disabled="processing" @click="eventSubscriptions.splice(index, 1)">Remove webhook</button>
              </div>
              <button v-if="availableNotificationEvents.length > 0" type="button" class="justify-self-start text-xs underline" :disabled="processing" data-testid="v2-event-add-webhook" @click="eventSubscriptions.push({ url: '', events: [] })">Add event webhook</button>
              <p v-if="eventWebhookError" class="text-xs text-rose-600 dark:text-rose-300">{{ eventWebhookError }}</p>
            </fieldset>

            <label
              v-if="publicMode"
              class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              data-testid="public-auto-generate-expiration"
            >
              <span class="flex min-w-0 items-center gap-1">
                <span class="min-w-0 truncate">Expiration</span>
                <CockpitFieldHelp
                  label="About Expiration"
                  tooltip="Choose how long the Pay Code can be claimed."
                />
              </span>
              <input
                v-model="ttl"
                type="text"
                inputmode="text"
                autocomplete="off"
                placeholder="1 day"
                class="h-11 w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 text-sm text-slate-950 shadow-sm focus:border-emerald-400 focus:outline-none focus:ring-2 focus:ring-emerald-100 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50 dark:focus:border-emerald-600 dark:focus:ring-emerald-950"
                data-testid="public-auto-generate-expiration-input"
                :aria-invalid="expirationValidationError !== null"
                :disabled="processing"
              />
              <span class="text-[11px] font-normal leading-5 text-slate-500 dark:text-slate-400">
                Try “30 minutes”, “2 hours”, “1 day”, or “1 week”. Leave blank
                for no expiration.
              </span>
              <span
                v-if="expirationValidationError"
                class="text-[11px] font-medium text-rose-600 dark:text-rose-300"
                data-testid="public-auto-generate-expiration-error"
              >
                {{ expirationValidationError }}
              </span>
            </label>

            <label
              v-if="publicMode"
              class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              data-testid="public-auto-generate-after-claim-destination"
            >
              <span class="flex min-w-0 items-center gap-1">
                <span class="min-w-0 truncate">After-claim destination</span>
                <CockpitFieldHelp
                  label="About After-claim destination"
                  tooltip="An optional page the recipient can open after completing the claim."
                />
              </span>
              <input
                v-model="riderUrl"
                type="url"
                inputmode="url"
                autocomplete="url"
                placeholder="https://your-page.example"
                class="h-11 w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 text-sm text-slate-950 shadow-sm focus:border-emerald-400 focus:outline-none focus:ring-2 focus:ring-emerald-100 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50 dark:focus:border-emerald-600 dark:focus:ring-emerald-950"
                data-testid="public-auto-generate-rider-url"
                :disabled="processing"
              />
              <span
                class="text-[11px] font-normal leading-5 text-slate-500 dark:text-slate-400"
              >
                Continue the moment on your website, video, music, article, or
                thank-you page.
              </span>
            </label>

            <div v-if="!publicMode || storedValueAvailable" class="min-w-0">
              <CockpitValueUseControl
                :mode="sliceMode"
                :amount="normalizedPayCodeAmount()"
                :currency="currency"
                :fixed-count="fixedSliceCount()"
                :max-claims="Math.max(1, Number(maxSlices) || 1)"
                :minimum-claim="Number(minWithdrawal) || 0"
                :scheduled-count="namedClaimSlices.length"
                :scheduled-portions="namedClaimSlices"
                :scheduled-total="namedClaimSliceTotal"
                :scheduled-remaining="namedClaimSliceRemaining"
                :scheduled-minimum-amount="minimumWithdrawalFloor"
                :scheduled-available="
                  scheduledPortionsUnavailableReason === null
                "
                :scheduled-unavailable-reason="
                  scheduledPortionsUnavailableReason
                "
                :scheduled-add-disabled-reason="addSliceDisabledReason"
                :scheduled-validation-message="namedClaimSliceValidationMessage"
                :reusable-balance="reusableBalance"
                :stored-value-available="storedValueAvailable"
                :stored-value-unavailable-reason="storedValueUnavailableReason"
                :stored-value-replenishable="storedValueReplenishable"
                :allow-replenishment="!publicMode"
                :stored-value-maximum-balance="
                  normalizedStoredValueMaximumBalance
                "
                :stored-value-otp-above="normalizedStoredValueOtpAbove"
                :disabled="processing"
                @mode="setSliceMode"
                @fixed-count="setFixedSliceCount"
                @max-claims="setMaximumClaims"
                @minimum-claim="setMinimumClaimAmount"
                @reusable-balance="setReusableBalance"
                @stored-value-replenishable="setStoredValueReplenishable"
                @stored-value-maximum-balance="setStoredValueMaximumBalance"
                @stored-value-otp-above="setStoredValueOtpAbove"
                @scheduled-add="addNamedClaimSlice"
                @scheduled-remove="removeNamedClaimSlice"
                @scheduled-update="updateNamedClaimSlice"
              />
              <p
                v-if="storedValuePolicyError"
                class="mt-1 text-[11px] font-medium text-rose-600 dark:text-rose-300"
                data-testid="cockpit-value-use-policy-error"
              >
                {{ storedValuePolicyError }}
              </p>
            </div>

            <fieldset
              v-if="!publicMode && !isAccountFundingClaim && !reusableBalance"
              class="grid min-w-0 gap-1.5 border-t border-slate-200 pt-4 dark:border-slate-800"
              data-testid="cockpit-quick-generate-primary-settlement-rail"
            >
              <div
                class="flex min-w-0 flex-wrap items-center justify-between gap-2"
              >
                <div class="flex min-w-0 flex-wrap items-center gap-2">
                  <legend
                    class="flex min-w-0 items-center gap-1 text-xs font-semibold text-slate-700 dark:text-slate-300"
                  >
                    <span class="min-w-0 truncate">Transfer Network</span>
                    <CockpitFieldHelp
                      label="About Transfer Network"
                      :tooltip="settlementRailCycleDescription"
                    />
                  </legend>
                  <button
                    type="button"
                    class="inline-flex h-9 min-w-0 items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 text-sm font-semibold text-slate-700 transition hover:border-slate-300 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 disabled:cursor-not-allowed disabled:opacity-55 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-200 dark:hover:border-slate-700 dark:hover:bg-slate-900"
                    :disabled="processing"
                    :aria-label="settlementRailCycleAccessibleLabel"
                    data-testid="cockpit-quick-generate-settlement-rail-cycle"
                    @click="cycleSettlementRail"
                  >
                    <RotateCcw class="size-3.5 shrink-0" aria-hidden="true" />
                    <span class="min-w-0 truncate">{{
                      currentSettlementRailLabel
                    }}</span>
                  </button>
                </div>
                <p
                  class="min-w-0 text-[11px] text-slate-500 dark:text-slate-400"
                  data-testid="cockpit-quick-generate-payout-provider"
                >
                  via
                  <span class="font-semibold">{{ payoutProviderLabel }}</span>
                </p>
              </div>
              <p
                v-if="settlementRailSelectionError"
                class="text-xs font-medium text-rose-600 dark:text-rose-300"
                data-testid="cockpit-quick-generate-settlement-rail-error"
              >
                {{ settlementRailSelectionError }}
              </p>
            </fieldset>
          </div>
          <button type="button" class="shrink-0 rounded-lg bg-slate-900 px-4 py-3 text-sm font-semibold text-white dark:bg-slate-100 dark:text-slate-900" @click="orderOptionsOpen = false">Done</button>
          </DialogContent>
          </Dialog>
        </section>
        <div v-if="isPayableVoucher || isSettlementVoucher || reusableBalance" class="mt-4 grid min-w-0 gap-3" data-testid="cockpit-quick-generate-money-flow-controls">
            <button v-if="valueFlowVisible" type="button" class="flex min-h-11 w-full min-w-0 items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-left text-sm font-semibold text-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 disabled:opacity-50 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100" aria-haspopup="dialog" :disabled="processing" data-testid="open-value-flow-editor" @click="valueFlowEditorOpen = true">
              <span class="flex min-w-0 flex-wrap items-center gap-2"><span>Value Flow</span><span class="min-w-0 break-all rounded-xl bg-emerald-50 px-2 py-0.5 text-xs text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200" data-testid="value-flow-summary">{{ valueFlowSummary }}</span></span>
              <Pencil class="size-4 shrink-0" aria-hidden="true" />
            </button>

            <button v-if="isPayableVoucher || isSettlementVoucher" type="button" class="flex min-h-11 w-full min-w-0 items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-left text-sm font-semibold text-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 disabled:opacity-50 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100" aria-haspopup="dialog" :disabled="processing" data-testid="open-payer-documents-editor" @click="payerDocumentsEditorOpen = true">
              <span class="flex min-w-0 flex-wrap items-center gap-2"><span>Payment Details</span><span class="min-w-0 rounded-xl bg-emerald-50 px-2 py-0.5 text-xs text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200" data-testid="payer-documents-summary">{{ invoiceUploading ? 'Uploading…' : invoiceUploads.length ? `${invoiceUploads.length} ${invoiceUploads.length === 1 ? 'document' : 'documents'} added` : (paymentDescription.trim() || paymentReference.trim() || paymentFields.length) ? 'Details added' : 'Optional · None added' }}</span><span v-if="invoiceError" class="text-xs text-rose-600 dark:text-rose-300">Upload needs attention</span></span>
              <Pencil class="size-4 shrink-0" aria-hidden="true" />
            </button>

            <button v-if="isPayableVoucher || isSettlementVoucher" type="button" class="flex min-h-11 w-full min-w-0 items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-left text-sm font-semibold text-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 disabled:opacity-50 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100" aria-haspopup="dialog" :disabled="processing" data-testid="fee-bearer-control" @click="feeBearerEditorOpen = true">
              <span class="flex min-w-0 flex-wrap items-center gap-2"><span>Service Fee</span><span class="min-w-0 rounded-xl bg-emerald-50 px-2 py-0.5 text-xs text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200" data-testid="fee-bearer-summary">{{ feeBearer === 'issuer' ? issuerFeeLabel : payerFeeLabel }}</span><span v-if="serviceFeeStatus" class="text-xs font-normal text-slate-500 dark:text-slate-400" data-testid="fee-bearer-estimate-status">{{ serviceFeeStatus }}</span></span>
              <Pencil class="size-4 shrink-0" aria-hidden="true" />
            </button>

            <div v-if="documentRequestsEnabled && (isPayableVoucher || isSettlementVoucher) && (philhealthSettlement || !includeExecutionInstruction || executionSchema !== 'voucher.execution.v1')">
              <button type="button" class="flex min-h-11 w-full min-w-0 items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-left text-sm font-semibold text-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 disabled:opacity-50 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100" aria-haspopup="dialog" :disabled="processing" data-testid="open-document-requests-editor" @click="requestedDocumentsEditorOpen = true">
                <span class="flex min-w-0 flex-wrap items-center gap-2"><span>Document Requests</span><span class="rounded-xl bg-emerald-50 px-2 py-0.5 text-xs text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200" data-testid="document-requests-summary">{{ requestedDocuments.length === 0 ? 'None requested' : `${requestedDocuments.length} ${requestedDocuments.length === 1 ? 'document' : 'documents'} requested` }}</span></span>
                <Pencil class="size-4 shrink-0" aria-hidden="true" />
              </button>
              <Dialog v-model:open="requestedDocumentsEditorOpen">
              <DialogContent class="flex h-[100dvh] max-h-[100dvh] w-full max-w-none flex-col overflow-hidden rounded-none sm:h-[min(42rem,90dvh)] sm:max-h-[90dvh] sm:max-w-xl sm:rounded-lg" :show-close-button="false">
                <DialogTitle>Document Requests</DialogTitle>
                <DialogDescription>Choose documents to request from the payer or claimant.</DialogDescription>
            <fieldset class="grid min-h-0 content-start gap-3 overflow-y-auto" data-testid="document-requirement-control">
              <legend class="sr-only">Request a document from the payer or claimant</legend>
              <div v-for="(document, index) in requestedDocuments" :key="index" class="grid gap-3 rounded-xl border border-slate-200 p-3 dark:border-slate-700">
                <p v-if="philhealthSettlement && invoiceDraft && document.type === 'HOSPITAL_BILL'" class="text-xs text-slate-600 dark:text-slate-400">The uploaded invoice supplies the hospital bill.</p>
                <label class="grid gap-1 text-sm">Document type
                  <select v-model="document.type" :disabled="processing || philhealthSettlement" class="min-h-12 rounded-xl border border-slate-200 bg-white px-3 dark:border-slate-700 dark:bg-slate-900">
                    <option v-for="type in documentTypes" :key="type" :value="type" :disabled="requestedDocuments.some((item, i) => i !== index && item.type === type)">{{ type.replaceAll('_', ' ') }}</option>
                  </select>
                </label>
                <label class="grid gap-1 text-sm">When is it needed?
                  <select v-model="document.timing" :disabled="processing || philhealthSettlement" class="min-h-12 rounded-xl border border-slate-200 bg-white px-3 dark:border-slate-700 dark:bg-slate-900">
                    <option value="optional">Optional</option>
                    <option value="before_payment">Before payment</option>
                    <option value="later_review">For later review</option>
                  </select>
                </label>
                <label class="grid gap-1 text-sm">Who provides it?
                  <select v-model="document.contributor" :disabled="processing || (philhealthSettlement && !!invoiceDraft && document.type === 'HOSPITAL_BILL')" class="min-h-12 rounded-xl border border-slate-200 bg-white px-3 dark:border-slate-700 dark:bg-slate-900">
                    <option value="payer">Payer</option><option v-if="isSettlementVoucher" value="claimant">Claimant</option><option value="invited">Invited contributor</option>
                  </select>
                </label>
                <label class="flex items-center gap-2 text-sm"><input v-model="document.requires_acceptance" type="checkbox" :disabled="processing || (philhealthSettlement && !!invoiceDraft && document.type === 'HOSPITAL_BILL')" /> Reviewer acceptance required</label>
                <button v-if="!philhealthSettlement" type="button" :disabled="processing" class="w-fit text-xs font-semibold underline" @click="requestedDocuments.splice(index, 1)">Remove document</button>
              </div>
              <button v-if="requestedDocuments.length < documentTypes.length" type="button" :disabled="processing" class="w-fit rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold dark:border-slate-700" data-testid="add-document-requirement" @click="addRequestedDocument">Add document</button>
            </fieldset>
                <button type="button" class="shrink-0 rounded-lg bg-slate-900 px-4 py-3 text-sm font-semibold text-white dark:bg-slate-100 dark:text-slate-900" data-testid="document-requests-editor-done" @click="requestedDocumentsEditorOpen = false">Done</button>
              </DialogContent>
              </Dialog>
            </div>


            <p v-if="collectionDestinationError" class="text-xs font-medium text-rose-600 dark:text-rose-300" data-testid="cockpit-quick-generate-collection-destination-error">{{ collectionDestinationError }}</p>
        </div>
        <section
          v-if="!publicMode"
          class="mt-4"
          data-testid="cockpit-quick-generate-starting-point"
        >
          <button type="button" class="flex min-h-11 w-full min-w-0 items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-left text-sm font-semibold text-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100" aria-haspopup="dialog" data-testid="open-templates-editor" @click="templatesEditorOpen = true">
            <span class="flex min-w-0 flex-wrap items-center gap-2"><span>Templates</span>
            <span
              class="min-w-0 break-words rounded-xl bg-emerald-50 px-2 py-0.5 text-xs text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200"
              data-testid="cockpit-quick-generate-current-template"
            >
              Current · {{ currentTemplateName }}
            </span>
            </span><Pencil class="size-4 shrink-0" aria-hidden="true" />
          </button>
          <Dialog v-model:open="templatesEditorOpen">
          <DialogContent class="flex max-h-[90dvh] w-full max-w-xl flex-col overflow-hidden" :show-close-button="false">
          <DialogTitle>Templates</DialogTitle>
          <DialogDescription>Choose a starting point or save this Pay Code as a template.</DialogDescription>
          <div
            class="grid grid-cols-2 gap-2 overflow-y-auto"
            data-testid="cockpit-quick-generate-template-toolbar"
          >
            <button
              type="button"
              :aria-pressed="startingPoint === 'blank'"
              :class="[
                'inline-flex h-9 min-w-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border px-2.5 text-xs font-semibold transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 sm:w-auto sm:shrink-0',
                startingPoint === 'blank'
                  ? 'border-emerald-400 bg-emerald-50 text-emerald-900 ring-1 ring-emerald-200 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-100 dark:ring-emerald-900'
                  : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300 hover:bg-slate-50 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-200 dark:hover:border-slate-700 dark:hover:bg-slate-900',
              ]"
              data-testid="cockpit-quick-generate-start-blank"
              @click="templatesEditorOpen = false; startBlank()"
            >
              <Check
                v-if="startingPoint === 'blank'"
                class="size-3.5"
                aria-hidden="true"
                data-testid="cockpit-quick-generate-start-blank-check"
              />
              <FilePlus2 v-else class="size-3.5" aria-hidden="true" />
              Blank
            </button>
            <button
              v-if="allowTemplateManagement"
              type="button"
              :disabled="!lastInstructions"
              :aria-pressed="startingPoint === 'last'"
              :class="[
                'inline-flex h-9 min-w-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border px-2.5 text-xs font-semibold transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 disabled:cursor-not-allowed disabled:opacity-45 sm:w-auto sm:shrink-0',
                startingPoint === 'last'
                  ? 'border-emerald-400 bg-emerald-50 text-emerald-900 ring-1 ring-emerald-200 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-100 dark:ring-emerald-900'
                  : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300 hover:bg-slate-50 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-200 dark:hover:border-slate-700 dark:hover:bg-slate-900',
              ]"
              data-testid="cockpit-quick-generate-repeat-last"
              @click="templatesEditorOpen = false; repeatLastDesign()"
            >
              <Check
                v-if="startingPoint === 'last'"
                class="size-3.5"
                aria-hidden="true"
                data-testid="cockpit-quick-generate-repeat-last-check"
              />
              <RotateCcw v-else class="size-3.5" aria-hidden="true" />
              Repeat Last
            </button>
            <button
              type="button"
              class="inline-flex h-9 min-w-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-slate-200 bg-white px-2.5 text-xs font-semibold text-slate-700 transition hover:border-slate-300 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 sm:w-auto sm:shrink-0 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-200 dark:hover:border-slate-700 dark:hover:bg-slate-900"
              data-testid="cockpit-quick-generate-choose-template"
              @click="templatesEditorOpen = false; templatePickerOpen = true"
            >
              <LayoutTemplate class="size-3.5" aria-hidden="true" />
              Choose Template
            </button>
            <button
              v-if="allowTemplateManagement"
              type="button"
              class="inline-flex h-9 min-w-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-slate-200 bg-white px-2.5 text-xs font-semibold text-slate-700 transition hover:border-slate-300 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 sm:w-auto sm:shrink-0 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-200 dark:hover:border-slate-700 dark:hover:bg-slate-900"
              data-testid="cockpit-quick-generate-save-template"
              @click="templatesEditorOpen = false; openSaveTemplateDialog()"
            >
              <Save class="size-3.5" aria-hidden="true" />
              Save Template
            </button>
          </div>
          <button type="button" class="shrink-0 rounded-lg bg-slate-900 px-4 py-3 text-sm font-semibold text-white dark:bg-slate-100 dark:text-slate-900" data-testid="templates-editor-done" @click="templatesEditorOpen = false">Done</button>
          </DialogContent>
          </Dialog>
        </section>
      </div>

      <Teleport to="body" :disabled="!costPreviewOpen">
        <div
          v-if="costPreviewOpen"
          class="fixed inset-0 z-50 bg-slate-950/60"
          data-testid="cockpit-quick-generate-cost-preview-backdrop"
          @click="closeCostPreview"
        />
        <div
          ref="canvasSectionElement"
          class="min-w-0"
          :class="
            costPreviewOpen
              ? 'fixed inset-x-4 top-6 z-[51] mx-auto max-h-[calc(100vh-3rem)] max-w-7xl overflow-y-auto rounded-3xl bg-white p-4 shadow-2xl dark:bg-slate-950'
              : '2xl:sticky 2xl:top-4 2xl:self-start'
          "
          data-testid="cockpit-quick-generate-cost-preview"
        >
        <CockpitPayCodeCanvas
          :stamp-instructions="sanitizedInstructionPayload"
          v-model:view="canvasView"
          :render-stamp="issuanceSurface === 'composer' || costPreviewOpen"
          :amount="amount"
          :currency="currency"
          :recipient="payeeDisplayReference"
          :purpose="purpose"
          :claim-outcome="claimOutcome"
          :voucher-type="voucherType"
          :expiry="canvasExpiryLabel"
          :instruction-keys="canvasInstructionKeys"
          :issued-code="resultCode"
          :has-rider-design="usesRiderArtwork"
          :rider-design-source="riderStampPreview.source"
          :rider-design-document="riderCanvasArtworkDocument"
          :rider-stamp="riderStampPreview"
          :stamp-presentation="stampPresentation"
          :provider="provider"
          :claim-qr="beneficiaryClaimQr"
          :claim-entry-artifact="stampClaimEntryArtifact"
          :cost-estimate="livePricingEstimate"
          :cost-loading="livePricingEstimating"
          :cost-error="livePricingEstimateError"
          :cost-retry="refreshLivePricingEstimate"
          :quantity="count"
        >
          <template #design>
            <CockpitStampDesigner :legacy-artwork="usesRiderArtwork" :designs="systemStampOptions" :design-id="riderStampPreview.design.id" :revision="riderStampPreview.design.version" :presentation="stampPresentation" :custom-message="riderStampCopySource === 'custom'" :message="riderStampDescription" @choose="selectSystemStamp" @change="changeStampAppearance" @reset="resetStampAppearance" @custom-message="setStampCustomMessage" @message="riderStampDescription = $event">
              <div id="quick-generate-rider-design-editor" class="max-h-[50vh] overflow-y-auto overscroll-contain pr-1" data-testid="cockpit-quick-generate-rider-design-editor" />
            </CockpitStampDesigner>
          </template>
          <template #claim>
            <CockpitClaimExperiencePreview
              :status="isSettlementVoucher && !settlementWorkflowChosen ? 'idle' : previewStatus"
              :processing="previewProcessing"
              :message="isSettlementVoucher && !settlementWorkflowChosen ? 'Choose a settlement workflow to see its claim journey.' : previewMessage"
              :manifest="isSettlementVoucher && !settlementWorkflowChosen ? null : previewResult"
              :stale="previewStale"
              :can-generate="canGenerateClaimPreview"
              :simulation-state="previewSimulationState"
              @generate="generateClaimPreview(false)"
              @refresh="generateClaimPreview(true)"
              @simulation-state-change="selectClaimPreviewSimulationState"
            />
          </template>
          <template v-if="!publicMode" #flow>
            <CockpitOrderFlowSummary :voucher-type="voucherType" :amount="amount" :target-amount="targetAmount" :destination="valueFlowVisible ? valueFlowDestination : ''" :default-destination="collectionDestination?.label ?? 'Client Funds'" :fee-bearer="feeBearer" :repayment="settlementRepayment" :repayment-amount="rulesMinPayment" :philhealth="philhealthSettlement" />
          </template>
        </CockpitPayCodeCanvas>
        <div v-if="costPreviewOpen" class="sticky bottom-0 z-10 mt-4 flex flex-wrap justify-end gap-3 border-t bg-white py-4 dark:bg-slate-950" data-testid="pay-code-review-actions">
          <button
            type="button"
            class="rounded-xl border border-slate-300 bg-white px-5 py-3 text-sm font-semibold text-slate-700 transition hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800"
            data-testid="cockpit-quick-generate-cost-preview-close"
            @click="closeCostPreview"
          >
            Close
          </button>
          <button v-if="reviewIssueAvailable" type="button" data-testid="llm-reviewed-order-issue" class="rounded-xl bg-emerald-600 px-5 py-3 text-sm font-semibold text-white disabled:opacity-50" :disabled="!canSubmit || processing" @click="issueReviewedOrder">{{ issueActionLabel }}</button>
        </div>
        </div>
      </Teleport>
    </div>

    <CockpitOnDemandIssuanceFundingDialog
      :tracker="issuanceProgress"
      :open="onDemandFundingDialogOpen"
      :projection="onDemandFundingProjection"
      :stamp-preview="stampPreviewProjection"
      @issued="handleOnDemandIssued"
      @cancelled="handleOnDemandCancelled"
      @closed="handleOnDemandClosed"
    />

    <Teleport to="body">
    <div v-if="issuanceReadyNotice && onDemandFundingProjection?.status === 'issued'"
      class="fixed bottom-5 right-5 z-40 flex max-w-[calc(100vw-2.5rem)] items-center gap-3 rounded-xl border border-emerald-300 bg-white p-4 text-slate-900 shadow-xl dark:border-emerald-800 dark:bg-slate-900 dark:text-slate-100"
      data-testid="issuance-ready-notice">
      <span class="text-sm font-semibold">Your Pay Code is ready</span>
      <button type="button" class="min-h-10 px-2 font-semibold text-emerald-700 dark:text-emerald-300" @click="viewIssuanceProgress">View</button>
      <button type="button" class="min-h-10 px-2" aria-label="Dismiss notification" @click="issuanceReadyNotice = false"><X class="size-4" /></button>
    </div>
    </Teleport>

    <CockpitIssuedPayCodeDialog
      :open="issuedPayCodeDialogOpen"
      :funding-status="preparingReserveCode === resultCode && reserveProgress.issuance.value?.status !== 'issued' ? reserveProgress.issuance.value?.status : undefined"
      :code="resultCode"
      :amount="resultAmount"
      :currency="resultCurrency"
      :recipient="payeeDisplayReference"
      :purpose="purpose"
      :claim-outcome="
        isAccountFundingResult ? 'account_funding' : 'provider_disbursement'
      "
      :voucher-type="voucherType"
      :expiry="canvasExpiryLabel"
      :instruction-keys="canvasInstructionKeys"
      :has-rider-design="usesRiderArtwork"
      :rider-design-source="riderStampPreview.source"
      :rider-design-document="riderCanvasArtworkDocument"
      :rider-stamp="riderStampPreview"
      :provider="resultStampProvider"
      :stamp-presentation="dataGet(lastResponse, ['result', 'stamp_presentation']) as Record<string, unknown> | null"
      :cost-estimate="issuedCostEstimate"
      :quantity="count"
      :claim-url="beneficiaryClaimUrl"
      :claim-qr="beneficiaryClaimQr"
      :qr-artifacts="beneficiaryQrArtifacts"
      :share-card-url="beneficiaryShareCardUrl"
      :detail-url="cockpitDetailUrl"
      :collection-attempt-url="collectionAttemptUrl"
      :payment-url="publicPaymentUrl"
      :funding-receipt="onDemandFundingProjection?.order.receipt ?? null"
      :public-receipt-url="
        publicMode
          ? (onDemandFundingProjection?.public_links?.receipt ?? null)
          : null
      "
      :public-account-url="publicMode ? publicAccountUrl : null"
      @close="handleIssuedPayCodeDialogClosed"
      @generate-another="generateAnotherAfterOnDemandIssuance"
    />

    <section
      v-if="campaignContextAvailable"
      class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-900/70 dark:bg-amber-950/30 dark:text-amber-100"
      data-testid="cockpit-quick-generate-campaign-context-panel"
    >
      <div class="flex items-start justify-between gap-3">
        <div>
          <p class="font-semibold">Campaign context prefill</p>
          <p class="mt-1 leading-5">
            Campaign context is used only to prefill this form. Quick Generate
            still hands off to existing issuance and does not mutate campaign
            state.
          </p>
        </div>
        <span
          class="rounded-full bg-white px-2 py-1 text-[11px] font-semibold text-amber-700 ring-1 ring-amber-200 dark:bg-amber-950 dark:text-amber-200 dark:ring-amber-800"
        >
          read-only
        </span>
      </div>
      <dl class="mt-3 grid gap-2 sm:grid-cols-2">
        <div>
          <dt class="text-amber-700/80 dark:text-amber-200/80">Planning key</dt>
          <dd class="font-semibold">
            {{ displayValue(campaignContext?.planning_key) }}
          </dd>
        </div>
        <div>
          <dt class="text-amber-700/80 dark:text-amber-200/80">Execution</dt>
          <dd class="font-semibold">
            {{ displayValue(campaignContext?.execution_id) }}
          </dd>
        </div>
        <div>
          <dt class="text-amber-700/80 dark:text-amber-200/80">Campaign</dt>
          <dd class="font-semibold">
            {{ displayValue(campaignContext?.campaign_id) }}
          </dd>
        </div>
        <div>
          <dt class="text-amber-700/80 dark:text-amber-200/80">Source</dt>
          <dd class="font-semibold">
            {{ displayValue(campaignContext?.source, "campaign_cockpit") }}
          </dd>
        </div>
      </dl>
    </section>

    <details
      ref="instructionBuilderElement"
      class="mt-5 min-w-0 rounded-2xl border border-slate-200 bg-white/80 px-4 py-3 shadow-sm dark:border-slate-800 dark:bg-slate-950/70"
      data-testid="cockpit-voucher-instruction-builder"
    >
      <summary
        class="cursor-pointer list-none text-sm font-semibold text-slate-950 dark:text-slate-50"
      >
        <span class="flex min-w-0 items-center justify-between gap-3">
          <span class="min-w-0">
            Claim Experience
            <span
              class="ml-2 text-xs font-normal text-slate-500 dark:text-slate-400"
            >
              Recipient journey, checks, value use, and rider content
            </span>
          </span>
          <span
            class="rounded-full bg-slate-100 px-2.5 py-1 text-[0.65rem] font-semibold text-slate-600 dark:bg-slate-900 dark:text-slate-300"
          >
            Customize
          </span>
        </span>
      </summary>
      <div class="mt-4 grid gap-4">
        <section
          class="grid gap-3 rounded-2xl border border-emerald-200 bg-emerald-50/70 p-4 text-sm text-slate-800 sm:grid-cols-[minmax(0,1fr)_auto] dark:border-emerald-900 dark:bg-emerald-950/20 dark:text-slate-100"
          data-testid="cockpit-claim-experience-overview"
        >
          <div class="grid gap-1">
            <p class="font-semibold">{{ voucherTypeOptions.find((option) => option.value === voucherType)?.label }} journey</p>
            <p v-if="isPayableVoucher" class="text-xs text-slate-600 dark:text-slate-300">
              Collect {{ formatAccountMoney(Number(amount) || 0) }} from the payer. No value is funded upfront.
            </p>
            <p v-else-if="philhealthSettlement" class="text-xs text-slate-600 dark:text-slate-300">
              Patient attestation and hospital review precede the verified settlement payment of {{ formatAccountMoney(Number(targetAmount) || 0) }}.
            </p>
            <p v-else-if="isSettlementVoucher" class="text-xs text-slate-600 dark:text-slate-300">
              Collect {{ formatAccountMoney(Number(targetAmount) || 0) }} and release {{ formatAccountMoney(Number(amount) || 0) }} under the settlement rules.
            </p>
            <p v-else class="text-xs text-slate-600 dark:text-slate-300">
              Release {{ formatAccountMoney(Number(amount) || 0) }} after the recipient completes the claim.
            </p>
            <p class="text-xs text-slate-600 dark:text-slate-300">
              Location and daily time rules govern claim or release steps. They cannot restrict a payment made outside this app.
            </p>
          </div>
          <span class="self-start rounded-full bg-white px-3 py-1 text-xs font-semibold text-emerald-800 dark:bg-slate-900 dark:text-emerald-200">
            {{ reusableBalance ? 'Reusable balance' : sliceMode === 'whole' ? 'Whole value' : sliceMode === 'fixed' ? 'Equal portions' : sliceMode === 'open' ? 'Flexible portions' : 'Scheduled portions' }}
          </span>
        </section>
        <nav class="flex gap-2 overflow-x-auto pb-1" aria-label="Claim Experience sections" data-testid="cockpit-claim-experience-navigation">
          <button
            v-for="section in [
              { id: 'quick-generate-contract-money', label: 'Basics' },
              { id: 'quick-generate-contract-inputs', label: 'Requirements' },
              { id: 'quick-generate-contract-validation', label: 'When & where' },
              { id: 'quick-generate-contract-value-use', label: 'Value use' },
              { id: 'quick-generate-contract-rider', label: 'Rider' },
              { id: 'quick-generate-contract-feedback', label: 'Updates' },
              { id: 'quick-generate-contract-execution', label: 'Advanced' },
            ]"
            :key="section.id"
            type="button"
            class="shrink-0 rounded-full border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:border-emerald-400 hover:text-emerald-800 focus-visible:outline-2 focus-visible:outline-emerald-600 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
            :data-testid="`cockpit-claim-experience-nav-${section.id}`"
            @click="openClaimEditorSection(section.id)"
          >{{ section.label }}</button>
          <button
            type="button"
            class="shrink-0 rounded-full bg-emerald-700 px-3 py-2 text-xs font-semibold text-white hover:bg-emerald-800 focus-visible:outline-2 focus-visible:outline-emerald-600"
            data-testid="cockpit-claim-experience-review"
            @click="reviewClaimExperience"
          >Review claim</button>
        </nav>
        <details
          id="quick-generate-contract-money"
          class="min-w-0 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-slate-950"
        >
          <summary
            class="flex min-w-0 cursor-pointer list-none items-center gap-3"
          >
            <span
              class="flex h-8 w-8 items-center justify-center rounded-full bg-emerald-100 text-sm font-bold text-emerald-700 dark:bg-emerald-900/60 dark:text-emerald-200"
              >1</span
            >
            <div class="min-w-0 flex-1">
              <h4
                class="text-sm font-semibold text-slate-950 dark:text-slate-50"
              >
                Issuance Details
              </h4>
              <p class="text-xs text-slate-500 dark:text-slate-400">
                Choose the template, value, recipient, availability, and
                quantity.
              </p>
            </div>
          </summary>
          <div class="mt-4 grid grid-cols-1 gap-3 lg:grid-cols-2">
            <label
              class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              Template
              <select
                v-model="selectedTemplate"
                class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                data-testid="cockpit-quick-generate-submit-template"
                :disabled="processing"
              >
                <option
                  v-for="template in templates"
                  :key="template.key"
                  :value="template.key"
                >
                  {{ template.name }}
                </option>
              </select>
            </label>

            <label
              class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              Quantity
              <input
                v-model="count"
                type="number"
                min="1"
                step="1"
                class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                data-testid="cockpit-quick-generate-submit-count"
                :disabled="processing"
              />
            </label>

            <label
              class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              {{ amountFieldLabel }}
              <div class="flex min-w-0 rounded-xl shadow-sm">
                <span
                  class="inline-flex items-center rounded-l-xl border border-r-0 border-slate-200 bg-slate-50 px-3 text-sm font-semibold text-slate-500 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-400"
                >
                  ₱
                </span>
                <input
                  :value="amount"
                  type="number"
                  min="0.01"
                  step="0.01"
                  class="w-full min-w-0 border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-submit-amount"
                  :disabled="processing"
                  @input="amount = ($event.target as HTMLInputElement).value"
                />
                <input
                  v-model="currency"
                  type="text"
                  class="w-24 min-w-0 rounded-r-xl border border-l-0 border-slate-200 bg-slate-50 px-3 py-2 text-sm font-semibold uppercase text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300"
                  data-testid="cockpit-quick-generate-submit-currency"
                  :disabled="processing"
                />
              </div>
            </label>


            <label
              class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              Recipient
              <input
                v-model="recipientReference"
                :type="
                  payeeRequiresSecret && !payeeInputFocused
                    ? 'password'
                    : 'text'
                "
                :placeholder="
                  isAccountFundingClaim
                    ? 'CASH or verified 0917...'
                    : 'CASH, 0917..., or vendor alias'
                "
                class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                data-testid="cockpit-quick-generate-submit-recipient"
                :disabled="processing"
                @focus="payeeInputFocused = true"
                @blur="payeeInputFocused = false"
              />
              <span
                class="text-[11px] font-normal text-slate-500 dark:text-slate-400"
                data-testid="cockpit-quick-generate-payee-help"
              >
                {{ payeeHelpText }}
              </span>
            </label>

            <fieldset
              v-if="!isPayableVoucher"
              id="quick-generate-claim-outcome"
              class="grid min-w-0 gap-2 lg:col-span-2"
              data-testid="cockpit-quick-generate-claim-outcome"
            >
              <legend
                class="text-xs font-semibold text-slate-700 dark:text-slate-300"
              >
                Recipient Receives
              </legend>
              <div class="grid gap-2 sm:grid-cols-2">
                <label
                  class="flex cursor-pointer items-start gap-3 rounded-xl border p-3 transition"
                  :class="
                    claimOutcome === 'provider_disbursement'
                      ? 'border-emerald-400 bg-emerald-50 text-emerald-950 ring-2 ring-emerald-100 dark:border-emerald-500 dark:bg-emerald-950/40 dark:text-emerald-100 dark:ring-emerald-950'
                      : 'border-slate-200 bg-white text-slate-600 hover:border-emerald-200 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300'
                  "
                >
                  <input
                    v-model="claimOutcome"
                    type="radio"
                    value="provider_disbursement"
                    class="mt-0.5 rounded-full border-slate-300 text-emerald-600"
                    data-testid="cockpit-quick-generate-claim-outcome-provider"
                    :disabled="
                      onboardingEnabled || capabilitySelectionDisabled(
                        'feedback.email',
                        feedbackEmailEnabled,
                      )
                    "
                  />
                  <span>
                    <span class="block text-sm font-semibold">
                      Cash Payout
                    </span>
                    <span class="mt-0.5 block text-[11px] leading-4">
                      Send the value through the selected payout provider.
                    </span>
                  </span>
                </label>

                <label
                  class="flex cursor-pointer items-start gap-3 rounded-xl border p-3 transition"
                  :class="
                    claimOutcome === 'account_funding'
                      ? 'border-cyan-400 bg-cyan-50 text-cyan-950 ring-2 ring-cyan-100 dark:border-cyan-500 dark:bg-cyan-950/40 dark:text-cyan-100 dark:ring-cyan-950'
                      : 'border-slate-200 bg-white text-slate-600 hover:border-cyan-200 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300'
                  "
                >
                  <input
                    v-model="claimOutcome"
                    type="radio"
                    value="account_funding"
                    class="mt-0.5 rounded-full border-slate-300 text-cyan-600"
                    data-testid="cockpit-quick-generate-claim-outcome-account"
                    :disabled="processing"
                  />
                  <span>
                    <span class="block text-sm font-semibold">
                      Account Funds
                    </span>
                    <span class="mt-0.5 block text-[11px] leading-4">
                      Add the whole amount to an Account. No bank payout occurs.
                    </span>
                  </span>
                </label>
              </div>
              <p
                v-if="claimRecipientError"
                class="text-xs font-medium text-rose-600 dark:text-rose-300"
                data-testid="cockpit-quick-generate-claim-recipient-error"
              >
                {{ claimRecipientError }}
              </p>
            </fieldset>

            <label
              class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              Expiration
              <select
                v-model="expiryPreset"
                class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                data-testid="cockpit-quick-generate-expiry-preset"
                :disabled="processing"
              >
                <option value="none">No Expiration</option>
                <option value="P12H">12 Hours</option>
                <option value="P1D">1 Day</option>
                <option value="P3D">3 Days</option>
                <option value="P7D">7 Days</option>
                <option value="custom">Custom</option>
              </select>
              <span
                class="text-[11px] font-normal text-slate-500 dark:text-slate-400"
              >
                Advanced timing settings take precedence.
              </span>
            </label>

            <label
              v-if="expiryPreset === 'custom'"
              class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
            >
              Custom Expiration (Days)
              <input
                v-model="expiryCustomDays"
                type="number"
                min="1"
                step="1"
                class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                data-testid="cockpit-quick-generate-expiry-custom-days"
                :disabled="processing"
              />
            </label>
          </div>
          <details
            class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900/60"
            data-testid="cockpit-quick-generate-generation-advanced"
          >
            <summary
              class="cursor-pointer text-xs font-semibold text-slate-700 dark:text-slate-300"
            >
              Advanced Issuance Settings
            </summary>
            <div
              class="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-950 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-100"
              data-testid="cockpit-quick-generate-effective-expiry"
            >
              <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <p class="font-semibold">Effective Expiration</p>
                  <p class="mt-1">
                    {{ effectiveExpiry.label }}
                  </p>
                </div>
                <span
                  class="rounded-full bg-white px-2.5 py-1 text-[11px] font-semibold text-amber-800 shadow-sm dark:bg-amber-900/60 dark:text-amber-100"
                >
                  {{ effectiveExpiry.source }}
                </span>
              </div>
              <p class="mt-2 text-[11px] text-amber-800 dark:text-amber-200">
                An exact expiration takes priority over a custom duration, which
                takes priority over the preset.
              </p>
            </div>
            <div class="mt-3 grid grid-cols-1 items-start gap-3 lg:grid-cols-3">
              <label
                class="grid min-w-0 content-start gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                <span class="leading-none">Prefix</span>
                <input
                  v-model="prefix"
                  type="text"
                  class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-prefix"
                  :disabled="processing"
                />
                <span
                  class="min-h-8 text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                >
                  Optional characters shown before the generated code.
                </span>
              </label>
              <label
                class="grid min-w-0 content-start gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                <span class="leading-none">Mask</span>
                <input
                  v-model="mask"
                  type="text"
                  placeholder="****"
                  class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-mask"
                  :disabled="processing"
                />
                <span
                  class="min-h-8 text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                >
                  Optional pattern for generated codes.
                </span>
              </label>
              <label
                class="grid min-w-0 content-start gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                <span class="leading-none">Custom Duration</span>
                <input
                  v-model="ttl"
                  type="text"
                  placeholder="P1D"
                  class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-ttl"
                  :disabled="processing"
                />
                <span
                  class="min-h-8 text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                >
                  Use an ISO-8601 duration, such as P1D or PT12H.
                </span>
              </label>
              <label
                class="grid min-w-0 content-start gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                <span class="leading-none">Starts At</span>
                <input
                  v-model="startsAt"
                  type="datetime-local"
                  class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-starts-at"
                  :disabled="processing"
                />
                <span
                  class="min-h-8 text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                >
                  Optional date and time when claims begin.
                </span>
              </label>
              <label
                class="grid min-w-0 content-start gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                <span class="leading-none">Expires At</span>
                <input
                  v-model="expiresAt"
                  type="datetime-local"
                  class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-expires-at"
                  :disabled="processing"
                />
                <span
                  class="min-h-8 text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                >
                  Exact date and time when claims end.
                </span>
              </label>
              <label
                class="grid min-w-0 content-start gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                <span class="leading-none">Fee Handling</span>
                <select
                  v-model="feeStrategy"
                  class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-fee-strategy"
                  :disabled="processing || isAccountFundingClaim"
                >
                  <option value="absorb">Absorb — Issuer Pays</option>
                  <option value="include">Include — Deduct From Value</option>
                  <option value="add">Add — Charge On Top</option>
                </select>
                <span
                  class="min-h-8 text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                >
                  Preview how the configured provider transfer cost affects the
                  recipient and issuer.
                </span>
              </label>
              <div
                class="grid gap-2 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-xs text-emerald-950 lg:col-span-3 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-100"
                data-testid="cockpit-quick-generate-fee-preview"
              >
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <p class="font-semibold">
                    {{ feeStrategyLabel }}
                  </p>
                  <span
                    class="rounded-full bg-white px-2.5 py-1 text-[11px] font-semibold text-emerald-800 shadow-sm dark:bg-emerald-900/60 dark:text-emerald-100"
                  >
                    {{ feeStrategy }}
                  </span>
                </div>
                <div class="grid gap-2 sm:grid-cols-3">
                  <div>
                    <p
                      class="text-[11px] uppercase tracking-wide text-emerald-700 dark:text-emerald-300"
                    >
                      Provider Transfer Cost
                    </p>
                    <p class="font-semibold">
                      {{ formatMoney(illustrativeFee) }}
                    </p>
                  </div>
                  <div>
                    <p
                      class="text-[11px] uppercase tracking-wide text-emerald-700 dark:text-emerald-300"
                    >
                      Recipient Amount
                    </p>
                    <p class="font-semibold">
                      {{ feeStrategyPreview.recipientAmount }}
                    </p>
                  </div>
                  <div>
                    <p
                      class="text-[11px] uppercase tracking-wide text-emerald-700 dark:text-emerald-300"
                    >
                      Issuer Cost
                    </p>
                    <p class="font-semibold">
                      {{ feeStrategyPreview.issuerCost }}
                    </p>
                  </div>
                </div>
                <p class="text-[11px] text-emerald-700 dark:text-emerald-300">
                  {{ feeStrategyPreview.note }} x-change issuance pricing
                  remains separately itemized under Cost.
                </p>
              </div>
              <label
                class="grid min-w-0 content-start gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                <span class="leading-none">Pay Code Purpose</span>
                <select
                  v-model="cashType"
                  class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-cash-type"
                  :disabled="processing"
                >
                  <option
                    v-for="option in cashTypeOptions"
                    :key="option.value"
                    :value="option.value"
                  >
                    {{ option.label }}
                  </option>
                </select>
                <span
                  class="min-h-8 text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                  data-testid="cockpit-quick-generate-cash-type-helper"
                >
                  {{ cashTypeHelper }}
                </span>
              </label>
              <label
                v-if="cashType === 'custom'"
                class="grid min-w-0 content-start gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                <span class="leading-none">Custom Purpose Key</span>
                <input
                  v-model="customCashType"
                  type="text"
                  placeholder="Approved purpose key"
                  class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-custom-cash-type"
                  :disabled="processing"
                />
                <span
                  class="min-h-8 text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                >
                  Use the key supplied by the approved integration.
                </span>
              </label>
              <div
                class="grid min-w-0 gap-2 rounded-xl border border-slate-200 bg-white p-3 text-xs text-slate-700 lg:col-span-3 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300"
                data-testid="cockpit-quick-generate-mandate-options"
              >
                <div>
                  <p
                    class="font-semibold leading-none text-slate-800 dark:text-slate-100"
                  >
                    Required Conditions
                  </p>
                  <p
                    class="mt-1 text-[11px] leading-snug text-slate-500 dark:text-slate-400"
                  >
                    Choose any conditions that must be met before the Pay Code
                    can be completed.
                  </p>
                </div>
                <div class="grid gap-2 md:grid-cols-2">
                  <label
                    v-for="option in mandateOptions"
                    :key="option.value"
                    class="flex min-w-0 items-start gap-2 rounded-lg border border-slate-200 bg-slate-50 p-2 dark:border-slate-800 dark:bg-slate-950"
                  >
                    <input
                      v-model="selectedMandates"
                      type="checkbox"
                      :value="option.value"
                      class="mt-0.5 h-4 w-4 rounded border-slate-300 text-sky-600"
                      :data-testid="`cockpit-quick-generate-mandate-${option.value}`"
                      :disabled="processing"
                    />
                    <span class="grid gap-0.5">
                      <span
                        class="text-xs font-semibold text-slate-800 dark:text-slate-100"
                      >
                        {{ option.label }}
                      </span>
                      <span
                        class="text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                      >
                        {{ option.helper }}
                      </span>
                    </span>
                  </label>
                </div>
                <label
                  class="grid min-w-0 content-start gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  <span class="leading-none">Additional Condition Keys</span>
                  <input
                    v-model="customMandates"
                    type="text"
                    placeholder="Comma-separated custom keys"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    data-testid="cockpit-quick-generate-mandates"
                    :disabled="processing"
                  />
                  <span
                    class="min-h-8 text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                  >
                    Add approved condition keys that are not listed above.
                  </span>
                </label>
                <details
                  class="rounded-lg border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-950"
                  data-testid="cockpit-quick-generate-mandates-preview"
                >
                  <summary
                    class="cursor-pointer text-xs font-semibold text-slate-700 dark:text-slate-300"
                  >
                    Selected Conditions
                  </summary>
                  <div class="mt-2 grid gap-2">
                    <p
                      class="text-[11px] leading-snug text-slate-500 dark:text-slate-400"
                    >
                      Review the condition keys that will be included with this
                      Pay Code.
                    </p>
                    <div
                      class="break-words rounded-lg border border-slate-200 bg-white p-3 font-mono text-xs text-slate-800 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-100"
                      data-testid="cockpit-quick-generate-mandates-preview-value"
                    >
                      {{ effectiveMandatesDisplay }}
                    </div>
                  </div>
                </details>
              </div>
            </div>
          </details>
        </details>

        <details
          id="quick-generate-contract-inputs"
          class="min-w-0 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-slate-950"
        >
          <summary
            class="flex min-w-0 cursor-pointer list-none items-center gap-3"
          >
            <span
              class="flex h-8 w-8 items-center justify-center rounded-full bg-sky-100 text-sm font-bold text-sky-700 dark:bg-sky-900/60 dark:text-sky-200"
              >2</span
            >
            <div class="min-w-0 flex-1">
              <h4
                class="text-sm font-semibold text-slate-950 dark:text-slate-50"
              >
                Claim Requirements
              </h4>
              <p class="text-xs text-slate-500 dark:text-slate-400">
                Choose what the recipient must provide before claiming.
              </p>
            </div>
          </summary>
          <div class="mt-4 grid gap-3">
            <div
              class="grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-3"
              data-testid="cockpit-quick-generate-input-fields"
            >
              <label
                v-for="field in voucherInputFieldOptions"
                :key="field.value"
                class="flex items-center gap-2 rounded-xl border border-slate-200 p-3 text-xs font-medium text-slate-700 dark:border-slate-800 dark:text-slate-300"
                :class="{
                  'border-amber-200 bg-amber-50/70 text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/20 dark:text-amber-200':
                    inputFieldCapability(field.value) !== null &&
                    capabilityUnavailable(field.value),
                }"
              >
                <input
                  type="checkbox"
                  :value="field.value"
                  :checked="isInputFieldSelected(field.value)"
                  class="rounded border-slate-300"
                  :disabled="
                    isAutomaticInputField(field.value) ||
                    (inputFieldCapability(field.value) !== null &&
                      capabilitySelectionDisabled(
                        field.value,
                        isInputFieldSelected(field.value),
                      ))
                  "
                  :data-onboarding-locked="
                    isAutomaticInputField(field.value) ? 'true' : undefined
                  "
                  @change="
                    toggleInputField(
                      field.value,
                      ($event.target as HTMLInputElement).checked,
                    )
                  "
                />
                <span>
                  <span class="block">{{ field.label }}</span>
                  <span
                    class="mt-0.5 block text-[11px] font-normal text-slate-500 dark:text-slate-400"
                  >
                    {{
                      inputFieldCapability(field.value) !== null &&
                      capabilityUnavailable(field.value)
                        ? capabilityReason(field.value, field.helper)
                        : field.helper
                    }}
                  </span>
                </span>
              </label>
            </div>
            <div v-if="selectedInputFields.includes('documents')" class="rounded-xl border border-slate-200 p-3 text-sm dark:border-slate-700" data-testid="claim-document-configuration">
              <p class="font-semibold">Documents from the recipient</p>
              <p v-for="document in claimDocuments" :key="document.key" class="mt-1 text-xs text-slate-500">{{ document.label || 'Unnamed document' }} · {{ document.required ? 'Required' : 'Optional' }}</p>
              <button type="button" class="mt-2 text-xs font-medium text-sky-700 underline dark:text-sky-300" @click="showClaimDocumentSetup">Edit documents</button>
            </div>
          </div>
        </details>

        <details
          id="quick-generate-contract-validation"
          class="min-w-0 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-slate-950"
          data-testid="cockpit-quick-generate-validation-section"
        >
          <summary
            class="flex min-w-0 cursor-pointer list-none items-center gap-3"
          >
            <span
              class="flex h-8 w-8 items-center justify-center rounded-full bg-violet-100 text-sm font-bold text-violet-700 dark:bg-violet-900/60 dark:text-violet-200"
              >3</span
            >
            <div class="min-w-0 flex-1">
              <h4
                class="text-sm font-semibold text-slate-950 dark:text-slate-50"
              >
                Validation And Verification
              </h4>
              <p class="text-xs text-slate-500 dark:text-slate-400">
                Choose how the recipient and submitted proof will be checked.
              </p>
            </div>
          </summary>
          <div class="mt-4 grid gap-3">
            <div
              class="grid gap-3 rounded-xl border border-violet-100 bg-violet-50 p-3 text-xs text-violet-900 dark:border-violet-900/60 dark:bg-violet-950/40 dark:text-violet-100"
              data-testid="cockpit-quick-generate-recipient-match-group"
            >
              <div>
                <p class="font-semibold">Recipient Matching</p>
                <p class="mt-1">
                  Match claim data against the intended recipient when the Pay
                  Code should be restricted to a mobile number or payable alias.
                </p>
              </div>
              <div
                class="rounded-lg border border-violet-200 bg-white/70 p-3 dark:border-violet-900/60 dark:bg-violet-950/40"
                data-testid="cockpit-quick-generate-payee-interpretation"
              >
                <p class="font-semibold">Recipient Matching Guide</p>
                <p class="mt-1">
                  {{ payeeHelpText }}
                </p>
                <p class="mt-1 text-violet-700 dark:text-violet-300">
                  Mobile numbers and vendor aliases restrict who may claim. CASH
                  or a blank recipient allows any eligible claimant.
                </p>
              </div>
              <div class="grid gap-2 sm:grid-cols-2">
                <label
                  class="flex items-start gap-2 rounded-xl border border-violet-200 bg-white/70 p-3 text-xs font-medium text-violet-900 dark:border-violet-900/60 dark:bg-violet-950/40 dark:text-violet-100"
                >
                  <input
                    v-model="mobileValidationSelection"
                    type="checkbox"
                    class="mt-0.5 rounded border-violet-300"
                    :disabled="processing || payeeRequiresMobile"
                    data-testid="cockpit-quick-generate-mobile-validation"
                  />
                  <span class="grid gap-0.5">
                    <span>Match Mobile Number</span>
                    <span
                      class="text-[11px] font-normal leading-snug text-violet-700 dark:text-violet-300"
                    >
                      Require the claimant’s mobile number to match the
                      recipient.
                    </span>
                  </span>
                </label>
                <label
                  class="flex items-start gap-2 rounded-xl border border-violet-200 bg-white/70 p-3 text-xs font-medium text-violet-900 dark:border-violet-900/60 dark:bg-violet-950/40 dark:text-violet-100"
                >
                  <input
                    v-model="requirePayableValidation"
                    type="checkbox"
                    class="mt-0.5 rounded border-violet-300"
                    :disabled="processing"
                  />
                  <span class="grid gap-0.5">
                    <span>Require Vendor Alias</span>
                    <span
                      class="text-[11px] font-normal leading-snug text-violet-700 dark:text-violet-300"
                    >
                      Require a payable vendor alias when one is expected.
                    </span>
                  </span>
                </label>
                <label
                  class="flex items-start gap-2 rounded-xl border border-violet-200 bg-white/70 p-3 text-xs font-medium text-violet-900 dark:border-violet-900/60 dark:bg-violet-950/40 dark:text-violet-100"
                >
                  <input
                    v-model="requireCountryValidation"
                    type="checkbox"
                    class="mt-0.5 rounded border-violet-300"
                    :disabled="processing"
                  />
                  <span class="grid gap-0.5">
                    <span>Restrict To The Philippines</span>
                    <span
                      class="text-[11px] font-normal leading-snug text-violet-700 dark:text-violet-300"
                    >
                      Accept claims only from the Philippines.
                    </span>
                  </span>
                </label>
                <label
                  class="flex items-start gap-2 rounded-xl border border-violet-200 bg-white/70 p-3 text-xs font-medium text-violet-900 dark:border-violet-900/60 dark:bg-violet-950/40 dark:text-violet-100"
                >
                  <input
                    v-model="requireLocationValidation"
                    type="checkbox"
                    class="mt-0.5 rounded border-violet-300"
                    data-testid="cockpit-quick-generate-location-validation-enabled"
                    :disabled="
                      capabilitySelectionDisabled(
                        'location',
                        requireLocationValidation,
                      )
                    "
                  />
                  <span class="grid gap-0.5">
                    <span>Require Location Radius</span>
                    <span
                      class="text-[11px] font-normal leading-snug text-violet-700 dark:text-violet-300"
                    >
                      {{
                        capabilityUnavailable("location")
                          ? capabilityReason(
                              "location",
                              "Location evidence is unavailable.",
                            )
                          : "Require the claim to occur within the allowed area."
                      }}
                    </span>
                  </span>
                </label>
              </div>
              <div
                v-if="requireLocationValidation"
                class="grid gap-3 rounded-xl border border-violet-200 bg-white p-3 sm:grid-cols-3 dark:border-violet-900 dark:bg-slate-950"
                data-testid="cockpit-quick-generate-location-rule"
              >
                <div class="sm:col-span-3">
                  <p class="text-xs font-semibold text-slate-900 dark:text-slate-100">Allowed claim area</p>
                  <p class="text-xs text-slate-600 dark:text-slate-300">Set the center and radius. The recipient must share location during the claim.</p>
                </div>
                <label class="grid gap-1 text-xs text-slate-700 dark:text-slate-300">Latitude
                  <input v-model="locationLatitude" type="number" min="-90" max="90" step="any" class="min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900" data-testid="cockpit-quick-generate-location-latitude" :disabled="processing" />
                </label>
                <label class="grid gap-1 text-xs text-slate-700 dark:text-slate-300">Longitude
                  <input v-model="locationLongitude" type="number" min="-180" max="180" step="any" class="min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900" data-testid="cockpit-quick-generate-location-longitude" :disabled="processing" />
                </label>
                <label class="grid gap-1 text-xs text-slate-700 dark:text-slate-300">Radius (meters)
                  <input v-model="locationRadiusMeters" type="number" min="1" max="100000" step="1" class="min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900" data-testid="cockpit-quick-generate-location-radius" :disabled="processing" />
                </label>
                <button type="button" class="w-fit rounded-lg border border-violet-300 px-3 py-2 text-xs font-semibold text-violet-800 dark:border-violet-700 dark:text-violet-200" :disabled="processing" @click="useCurrentLocation">Use my current location as center</button>
                <p v-if="locationLookupError" class="text-xs text-rose-700 sm:col-span-3 dark:text-rose-300">{{ locationLookupError }}</p>
                <p v-if="locationRuleError" class="text-xs font-semibold text-rose-700 sm:col-span-3 dark:text-rose-300" data-testid="cockpit-quick-generate-location-error">{{ locationRuleError }}</p>
                <div v-else class="grid gap-2 border-t border-slate-200 pt-3 sm:col-span-3 sm:grid-cols-2 dark:border-slate-800">
                  <label class="grid gap-1 text-xs text-slate-700 dark:text-slate-300">Test latitude
                    <input v-model="locationTestLatitude" type="number" min="-90" max="90" step="any" class="min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900" data-testid="cockpit-quick-generate-location-test-latitude" />
                  </label>
                  <label class="grid gap-1 text-xs text-slate-700 dark:text-slate-300">Test longitude
                    <input v-model="locationTestLongitude" type="number" min="-180" max="180" step="any" class="min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900" data-testid="cockpit-quick-generate-location-test-longitude" />
                  </label>
                  <p v-if="locationTestResult" class="text-xs font-semibold sm:col-span-2" data-testid="cockpit-quick-generate-location-test-result">{{ locationTestResult }}</p>
                </div>
              </div>
            </div>
            <div
              class="grid gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900/60"
              data-testid="cockpit-quick-generate-secret-group"
            >
              <label
                class="grid gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                <span>Claim PIN Or Release Code</span>
                <input
                  v-model="validationSecret"
                  type="text"
                  class="rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-validation-secret"
                  :disabled="processing"
                />
                <span
                  class="text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                >
                  Use a private code when staff must verify the recipient before
                  release.
                </span>
              </label>
            </div>
            <div
              class="grid gap-2 rounded-xl border border-sky-100 bg-sky-50 p-3 text-xs text-sky-900 dark:border-sky-900/60 dark:bg-sky-950/40 dark:text-sky-100"
              data-testid="cockpit-quick-generate-evidence-required-group"
            >
              <div>
                <p class="font-semibold">Required Proof</p>
                <p class="mt-1">
                  Choose the proof the recipient must complete during the claim.
                </p>
              </div>
              <div class="grid gap-2 sm:grid-cols-2">
                <label
                  class="flex items-start gap-2 rounded-xl border border-sky-200 bg-white/70 p-3 text-xs font-medium text-sky-900 dark:border-sky-900/60 dark:bg-sky-950/40 dark:text-sky-100"
                >
                  <input
                    :checked="effectiveVerificationKyc"
                    type="checkbox"
                    @change="toggleInputField('kyc', ($event.target as HTMLInputElement).checked)"
                    class="mt-0.5 rounded border-sky-300"
                    :disabled="
                      faceMatchRequired ||
                      capabilitySelectionDisabled('kyc', effectiveVerificationKyc)
                    "
                  />
                  <span class="grid gap-0.5">
                    <span>KYC</span>
                    <span
                      class="text-[11px] font-normal leading-snug text-sky-700 dark:text-sky-300"
                    >
                      {{
                        capabilityUnavailable("kyc")
                          ? capabilityReason("kyc", "KYC is unavailable.")
                          : "Verify the recipient’s identity."
                      }}
                    </span>
                  </span>
                </label>
                <label
                  class="flex items-start gap-2 rounded-xl border border-sky-200 bg-white/70 p-3 text-xs font-medium text-sky-900 dark:border-sky-900/60 dark:bg-sky-950/40 dark:text-sky-100"
                >
                  <input
                    v-model="otpSelection"
                    type="checkbox"
                    class="mt-0.5 rounded border-sky-300"
                    :disabled="
                      onboardingOtpEnforced ||
                      payeeRequiresMobile ||
                      capabilitySelectionDisabled(
                        'otp',
                        effectiveVerificationOtp,
                      )
                    "
                    data-testid="cockpit-quick-generate-otp-verification"
                  />
                  <span class="grid gap-0.5">
                    <span>OTP</span>
                    <span
                      class="text-[11px] font-normal leading-snug text-sky-700 dark:text-sky-300"
                    >
                      {{
                        capabilityUnavailable("otp")
                          ? capabilityReason("otp", "OTP is unavailable.")
                          : "Confirm a one-time passcode."
                      }}
                    </span>
                  </span>
                </label>
                <label
                  class="flex items-start gap-2 rounded-xl border border-sky-200 bg-white/70 p-3 text-xs font-medium text-sky-900 dark:border-sky-900/60 dark:bg-sky-950/40 dark:text-sky-100"
                >
                  <input
                    v-model="verificationSelfie"
                    type="checkbox"
                    @change="toggleInputField('selfie', verificationSelfie)"
                    class="mt-0.5 rounded border-sky-300"
                    :disabled="
                      capabilitySelectionDisabled('selfie', verificationSelfie)
                    "
                  />
                  <span class="grid gap-0.5">
                    <span>Selfie</span>
                    <span
                      class="text-[11px] font-normal leading-snug text-sky-700 dark:text-sky-300"
                    >
                      Capture a recipient selfie.
                    </span>
                  </span>
                </label>
                <label
                  class="flex items-start gap-2 rounded-xl border border-sky-200 bg-white/70 p-3 text-xs font-medium text-sky-900 dark:border-sky-900/60 dark:bg-sky-950/40 dark:text-sky-100"
                >
                  <input
                    v-model="signatureRequired"
                    type="checkbox"
                    @change="toggleInputField('signature', signatureRequired)"
                    class="mt-0.5 rounded border-sky-300"
                    data-testid="cockpit-quick-generate-signature-required"
                    :disabled="
                      capabilitySelectionDisabled(
                        'signature',
                        signatureRequired,
                      )
                    "
                  />
                  <span class="grid gap-0.5">
                    <span>Require Signature</span>
                    <span
                      class="text-[11px] font-normal leading-snug text-sky-700 dark:text-sky-300"
                    >
                      Capture the recipient’s signature.
                    </span>
                  </span>
                </label>
              </div>
            </div>
            <details
              class="rounded-xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900/60"
              data-testid="cockpit-quick-generate-validation-advanced"
            >
              <summary
                class="cursor-pointer text-xs font-semibold text-slate-700 dark:text-slate-300"
              >
                Advanced Verification Rules
              </summary>
              <div class="mt-3 grid grid-cols-1 gap-3 lg:grid-cols-3">
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Signature Failure
                  <select
                    v-model="signatureFailure"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing || !signatureRequired"
                  >
                    <option value="block">Block Claim</option>
                    <option value="warn">Allow With Warning</option>
                  </select>
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  OTP Failure
                  <select
                    v-model="otpFailure"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing || !effectiveVerificationOtp"
                  >
                    <option value="block">Block Claim</option>
                    <option value="warn">Allow With Warning</option>
                  </select>
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Selfie Failure
                  <select
                    v-model="selfieFailure"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing || !verificationSelfie"
                  >
                    <option value="block">Block Claim</option>
                    <option value="warn">Allow With Warning</option>
                  </select>
                </label>
                <label
                  class="flex items-center gap-2 rounded-xl border border-slate-200 p-3 text-xs font-medium text-slate-700 dark:border-slate-800 dark:text-slate-300"
                >
                  <input
                    v-model="faceMatchRequired"
                    type="checkbox"
                    class="rounded border-slate-300"
                    data-testid="cockpit-quick-generate-face-match-required"
                    :disabled="processing"
                  />
                  Require Face Match
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Face Match Confidence
                  <input
                    v-model="faceMatchConfidence"
                    type="number"
                    min="0"
                    max="1"
                    step="0.01"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    data-testid="cockpit-quick-generate-face-match-confidence"
                    :disabled="processing || !faceMatchRequired"
                  />
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Face Match Failure
                  <select
                    v-model="faceMatchFailure"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing || !faceMatchRequired"
                  >
                    <option value="block">Block Claim</option>
                    <option value="warn">Allow With Warning</option>
                  </select>
                </label>
                <label
                  class="flex items-center gap-2 rounded-xl border border-slate-200 p-3 text-xs font-medium text-slate-700 dark:border-slate-800 dark:text-slate-300"
                >
                  <input
                    v-model="timeValidationEnabled"
                    type="checkbox"
                    class="rounded border-slate-300"
                    data-testid="cockpit-quick-generate-time-validation-enabled"
                    :disabled="processing"
                  />
                  Restrict Claim Time Window
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Start Time
                  <input
                    v-model="timeWindowStart"
                    type="time"
                    data-testid="cockpit-quick-generate-time-window-start"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing || !timeValidationEnabled"
                  />
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  End Time
                  <input
                    v-model="timeWindowEnd"
                    type="time"
                    data-testid="cockpit-quick-generate-time-window-end"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing || !timeValidationEnabled"
                  />
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Time Zone
                  <input
                    v-model="timeWindowTimezone"
                    type="text"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing || !timeValidationEnabled"
                  />
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Minutes since Pay Code start
                  <input
                    v-model="timeLimitMinutes"
                    type="number"
                    min="1"
                    max="1440"
                    step="1"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing || !timeValidationEnabled || !timeTrackDuration"
                  />
                </label>
                <label
                  class="flex items-center gap-2 rounded-xl border border-slate-200 p-3 text-xs font-medium text-slate-700 dark:border-slate-800 dark:text-slate-300"
                >
                  <input
                    v-model="timeTrackDuration"
                    type="checkbox"
                    class="rounded border-slate-300"
                    :disabled="processing || !timeValidationEnabled"
                  />
                  Enforce limit from Pay Code start time
                </label>
                <p v-if="timeValidationEnabled" class="text-xs leading-5 text-slate-600 sm:col-span-2 dark:text-slate-300" data-testid="cockpit-quick-generate-time-window-example">
                  Claims are allowed daily from {{ timeWindowStart }} to {{ timeWindowEnd }} in {{ timeWindowTimezone }}. Outside this window, the claim is blocked. A duration limit applies only when a Pay Code start time is set.
                </p>
                <label v-if="timeValidationEnabled && !timeWindowError" class="grid gap-1 text-xs text-slate-700 dark:text-slate-300">
                  Test a clock time in {{ timeWindowTimezone }}
                  <input v-model="timeTestValue" type="time" class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 dark:border-slate-800 dark:bg-slate-900" data-testid="cockpit-quick-generate-time-test" />
                </label>
                <p v-if="timeTestResult" class="self-end text-xs font-semibold" data-testid="cockpit-quick-generate-time-test-result">{{ timeTestResult }}</p>
                <p v-if="timeWindowError" class="text-xs font-semibold text-rose-700 sm:col-span-2 dark:text-rose-300" data-testid="cockpit-quick-generate-time-window-error">{{ timeWindowError }}</p>
              </div>
            </details>
            <details
              class="rounded-xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900/60"
              data-testid="cockpit-quick-generate-validation-preview"
            >
              <summary
                class="cursor-pointer text-xs font-semibold text-slate-700 dark:text-slate-300"
              >
                Validation Summary
              </summary>
              <div class="mt-3 grid gap-2 sm:grid-cols-2">
                <div
                  class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-950"
                >
                  <p
                    class="text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400"
                  >
                    Recipient Rules
                  </p>
                  <p
                    class="mt-1 break-words font-mono text-xs text-slate-800 dark:text-slate-100"
                    data-testid="cockpit-quick-generate-cash-validation-preview-value"
                  >
                    {{ validationPreviewDisplay }}
                  </p>
                </div>
                <div
                  class="rounded-lg border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-950"
                >
                  <p
                    class="text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400"
                  >
                    Additional Checks
                  </p>
                  <p
                    class="mt-1 break-words font-mono text-xs text-slate-800 dark:text-slate-100"
                    data-testid="cockpit-quick-generate-structured-validation-preview-value"
                  >
                    {{ structuredValidationPreviewDisplay }}
                  </p>
                </div>
              </div>
              <p
                class="mt-2 text-[11px] leading-snug text-slate-500 dark:text-slate-400"
              >
                Only rule names are shown. Private codes and submitted proof
                remain hidden.
              </p>
            </details>
          </div>
        </details>

        <section
          id="quick-generate-contract-value-use"
          class="grid gap-1 rounded-2xl border border-cyan-200 bg-cyan-50/60 p-4 text-xs text-slate-700 dark:border-cyan-900 dark:bg-cyan-950/20 dark:text-slate-200"
          data-testid="cockpit-claim-experience-value-use-summary"
        >
          <h4 class="text-sm font-semibold text-slate-950 dark:text-slate-50">Value use</h4>
          <p v-if="isPayableVoucher">The payer makes one collection payment. Release slices and reusable balance do not apply.</p>
          <p v-else-if="reusableBalance">The recipient activates reusable balance under the commissioned wallet policy.</p>
          <p v-else>{{ sliceMode === 'whole' ? 'One successful claim uses the full value.' : sliceMode === 'fixed' ? 'The value is released in equal claims.' : sliceMode === 'open' ? 'The recipient chooses an allowed amount per claim.' : 'Each portion has its own amount and schedule.' }}</p>
          <p v-if="!storedValueAvailable">Reusable balance: {{ storedValueUnavailableReason }}</p>
          <p v-if="valueUseModeError" class="font-semibold text-rose-700 dark:text-rose-300" data-testid="cockpit-claim-experience-value-use-error">{{ valueUseModeError }}</p>
        </section>

        <details
          v-if="!reusableBalance"
          id="quick-generate-contract-slices"
          class="min-w-0 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-slate-950"
        >
          <summary
            class="flex min-w-0 cursor-pointer list-none items-center gap-3"
          >
            <span
              class="flex h-8 w-8 items-center justify-center rounded-full bg-cyan-100 text-sm font-bold text-cyan-700 dark:bg-cyan-900/60 dark:text-cyan-200"
              >4</span
            >
            <div class="min-w-0 flex-1">
              <h4
                class="text-sm font-semibold text-slate-950 dark:text-slate-50"
              >
                Claim Schedule And Availability
              </h4>
              <p class="text-xs text-slate-500 dark:text-slate-400">
                Choose whether the value is claimed once, in portions, or on a
                schedule.
              </p>
            </div>
          </summary>
          <div class="mt-4 grid gap-4">
            <div
              class="grid grid-cols-1 gap-2 lg:grid-cols-4"
              data-testid="cockpit-quick-generate-slice-mode-cards"
            >
              <button
                v-for="option in [
                  {
                    value: 'whole',
                    label: 'Whole Amount',
                    helper: 'One claim uses the entire Pay Code.',
                  },
                  {
                    value: 'fixed',
                    label: 'Equal Portions',
                    helper: 'Split the value into equal claims.',
                  },
                  {
                    value: 'open',
                    label: 'Flexible Amounts',
                    helper: 'Let the recipient choose each partial amount.',
                  },
                  {
                    value: 'named',
                    label: 'Scheduled Portions',
                    helper: 'Set each portion’s value, label, and dates.',
                  },
                ] as const"
                :key="option.value"
                type="button"
                class="rounded-xl border p-3 text-left text-xs transition"
                :class="
                  sliceMode === option.value
                    ? 'border-cyan-400 bg-cyan-50 text-cyan-950 ring-2 ring-cyan-100 dark:border-cyan-500 dark:bg-cyan-950/40 dark:text-cyan-100 dark:ring-cyan-950'
                    : 'border-slate-200 bg-white text-slate-600 hover:border-cyan-200 hover:bg-cyan-50/50 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300 dark:hover:border-cyan-900'
                "
                :disabled="
                  processing ||
                  (isAccountFundingClaim && option.value !== 'whole') ||
                  (isPayableVoucher && option.value !== 'whole')
                "
                :data-testid="`cockpit-quick-generate-slice-mode-${option.value}`"
                @click="setSliceMode(option.value)"
              >
                <span class="block font-semibold">
                  {{ option.label }}
                </span>
                <span class="mt-1 block leading-snug">
                  {{ option.helper }}
                </span>
              </button>
            </div>

            <div
              class="grid gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900/60"
            >
              <div class="grid grid-cols-1 gap-3 lg:grid-cols-3">
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Equal Portions
                  <input
                    v-model="slices"
                    type="number"
                    min="1"
                    :max="maxValidClaimCount"
                    step="1"
                    inputmode="numeric"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-center text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    data-testid="cockpit-quick-generate-fixed-slices"
                    :disabled="processing || sliceMode !== 'fixed'"
                  />
                  <span
                    class="text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                  >
                    Number of equal claims.
                  </span>
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Maximum Claims
                  <input
                    v-model="maxSlices"
                    type="number"
                    min="1"
                    :max="maxValidClaimCount"
                    step="1"
                    inputmode="numeric"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-center text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    data-testid="cockpit-quick-generate-max-slices"
                    :disabled="processing || sliceMode !== 'open'"
                  />
                  <span
                    class="text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                  >
                    Available only for Flexible Amounts.
                  </span>
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Minimum Claim Amount
                  <div class="flex min-w-0 rounded-xl shadow-sm">
                    <span
                      class="inline-flex items-center rounded-l-xl border border-r-0 border-slate-200 bg-slate-50 px-3 text-sm font-semibold text-slate-500 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-400"
                    >
                      ₱
                    </span>
                    <input
                      v-model="minWithdrawal"
                      type="number"
                      :min="minimumWithdrawalFloor"
                      step="0.01"
                      inputmode="decimal"
                      class="w-full min-w-0 border border-slate-200 bg-white px-3 py-2 text-center text-sm text-slate-950 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                      data-testid="cockpit-quick-generate-min-withdrawal"
                      :disabled="processing || sliceMode !== 'open'"
                    />
                    <span
                      class="inline-flex w-24 min-w-0 items-center justify-center rounded-r-xl border border-l-0 border-slate-200 bg-slate-50 px-3 py-2 text-sm font-semibold uppercase text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300"
                      data-testid="cockpit-quick-generate-min-withdrawal-currency"
                    >
                      {{ currency || "PHP" }}
                    </span>
                  </div>
                  <span
                    class="text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                  >
                    Smallest permitted claim amount, shown in
                    {{ currency || "PHP" }}.
                  </span>
                </label>
              </div>
              <div
                class="grid gap-2 rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-[11px] leading-snug text-emerald-900 lg:grid-cols-3 dark:border-emerald-900/60 dark:bg-emerald-950/30 dark:text-emerald-100"
                data-testid="cockpit-quick-generate-minimum-withdrawal-policy"
              >
                <p>
                  <span class="font-semibold">Effective Minimum</span>
                  <span class="block">
                    {{ currency || "PHP" }}
                    {{ formatSliceAmount(minimumWithdrawalFloor) }}
                  </span>
                </p>
                <p>
                  <span class="font-semibold">Source</span>
                  <span class="block capitalize">
                    {{ minimumWithdrawalPolicySource }}
                  </span>
                </p>
                <p>
                  <span class="font-semibold">Maximum Claims</span>
                  <span class="block">
                    {{ maxValidClaimCount }}
                  </span>
                </p>
              </div>
              <p
                class="text-[11px] leading-snug text-slate-500 dark:text-slate-400"
              >
                The selected plan controls how much may be claimed and how many
                successful claims are allowed.
              </p>
            </div>

            <div
              class="rounded-xl border border-cyan-200 bg-cyan-50/70 p-3 dark:border-cyan-900/60 dark:bg-cyan-950/30"
              data-testid="cockpit-quick-generate-named-slices-panel"
            >
              <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                  <p
                    class="text-xs font-semibold text-cyan-950 dark:text-cyan-100"
                  >
                    Claim Plan
                  </p>
                  <p class="mt-1 text-[11px] text-cyan-800 dark:text-cyan-200">
                    Review or customize the portions available to the recipient.
                  </p>
                </div>
                <button
                  type="button"
                  class="rounded-full border border-cyan-200 bg-white px-3 py-1.5 text-xs font-semibold text-cyan-800 shadow-sm hover:bg-cyan-50 disabled:opacity-50 dark:border-cyan-800 dark:bg-slate-950 dark:text-cyan-100"
                  data-testid="cockpit-quick-generate-add-named-slice"
                  :disabled="addSliceDisabled"
                  @click="addNamedClaimSlice"
                >
                  Add Portion
                </button>
              </div>
              <p
                v-if="addSliceDisabledReason"
                class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-2 text-xs text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-100"
                data-testid="cockpit-quick-generate-add-slice-warning"
              >
                {{ addSliceDisabledReason }}
              </p>

              <div class="mt-3 grid gap-3">
                <div
                  v-for="(slice, index) in namedClaimSlices"
                  :key="slice.id || index"
                  class="rounded-xl border border-cyan-100 bg-white p-3 shadow-sm dark:border-cyan-900/50 dark:bg-slate-950"
                  :data-testid="`cockpit-quick-generate-named-slice-${index}`"
                >
                  <div class="mb-3 flex items-center justify-between gap-3">
                    <p
                      class="text-xs font-semibold text-slate-900 dark:text-slate-100"
                    >
                      {{
                        sliceMode === "open"
                          ? openSliceDescription
                          : `Slice ${index + 1}`
                      }}
                    </p>
                    <button
                      type="button"
                      class="text-[11px] font-semibold text-rose-600 disabled:text-slate-400 dark:text-rose-300"
                      :data-testid="`cockpit-quick-generate-remove-named-slice-${index}`"
                      :disabled="processing || namedClaimSlices.length <= 1"
                      @click="removeNamedClaimSlice(index)"
                    >
                      Remove
                    </button>
                  </div>
                  <div class="grid grid-cols-1 gap-3 lg:grid-cols-6">
                    <label
                      class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 lg:col-span-1 dark:text-slate-300"
                    >
                      Amount
                      <input
                        :value="slice.amount"
                        type="number"
                        min="0.01"
                        step="0.01"
                        class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-center text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                        :data-testid="`cockpit-quick-generate-named-slice-${index}-amount`"
                        :disabled="processing"
                        @input="
                          updateNamedClaimSlice(
                            index,
                            'amount',
                            ($event.target as HTMLInputElement).value,
                          )
                        "
                      />
                    </label>
                    <label
                      class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 lg:col-span-2 dark:text-slate-300"
                    >
                      Label
                      <input
                        :value="slice.description"
                        type="text"
                        class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-center text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                        :data-testid="`cockpit-quick-generate-named-slice-${index}-description`"
                        :disabled="processing"
                        @input="
                          updateNamedClaimSlice(
                            index,
                            'description',
                            ($event.target as HTMLInputElement).value,
                          )
                        "
                      />
                    </label>
                    <label
                      class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 lg:col-span-1 dark:text-slate-300"
                    >
                      Category
                      <input
                        :value="slice.tag"
                        type="text"
                        class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-center text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                        :data-testid="`cockpit-quick-generate-named-slice-${index}-tag`"
                        :disabled="processing"
                        @input="
                          updateNamedClaimSlice(
                            index,
                            'tag',
                            ($event.target as HTMLInputElement).value,
                          )
                        "
                      />
                    </label>
                    <label
                      class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 lg:col-span-1 dark:text-slate-300"
                    >
                      Available On
                      <input
                        :value="slice.claim_on"
                        type="date"
                        class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-center text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                        :data-testid="`cockpit-quick-generate-named-slice-${index}-claim-on`"
                        :disabled="processing"
                        @input="
                          updateNamedClaimSlice(
                            index,
                            'claim_on',
                            ($event.target as HTMLInputElement).value,
                          )
                        "
                      />
                    </label>
                    <label
                      class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 lg:col-span-1 dark:text-slate-300"
                    >
                      Expires On
                      <input
                        :value="slice.claim_by"
                        type="date"
                        class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-center text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                        :data-testid="`cockpit-quick-generate-named-slice-${index}-claim-by`"
                        :disabled="processing"
                        @input="
                          updateNamedClaimSlice(
                            index,
                            'claim_by',
                            ($event.target as HTMLInputElement).value,
                          )
                        "
                      />
                    </label>
                  </div>
                </div>
              </div>

              <div class="mt-3 grid gap-2 text-xs lg:grid-cols-3">
                <div class="rounded-lg bg-white p-3 dark:bg-slate-950">
                  <p class="text-[11px] text-slate-500 dark:text-slate-400">
                    Scheduled Total
                  </p>
                  <p
                    class="mt-1 font-semibold text-slate-950 dark:text-slate-50"
                    data-testid="cockpit-quick-generate-named-slices-total"
                  >
                    {{ currency || "PHP" }}
                    {{
                      namedClaimSliceTotal.toLocaleString("en-US", {
                        minimumFractionDigits: 2,
                        maximumFractionDigits: 2,
                      })
                    }}
                  </p>
                </div>
                <div class="rounded-lg bg-white p-3 dark:bg-slate-950">
                  <p class="text-[11px] text-slate-500 dark:text-slate-400">
                    Unassigned Value
                  </p>
                  <p
                    class="mt-1 font-semibold"
                    :class="
                      Math.abs(namedClaimSliceRemaining) < 0.01
                        ? 'text-emerald-700 dark:text-emerald-300'
                        : 'text-rose-700 dark:text-rose-300'
                    "
                    data-testid="cockpit-quick-generate-named-slices-remaining"
                  >
                    {{ currency || "PHP" }}
                    {{
                      namedClaimSliceRemaining.toLocaleString("en-US", {
                        minimumFractionDigits: 2,
                        maximumFractionDigits: 2,
                      })
                    }}
                  </p>
                </div>
                <div class="rounded-lg bg-white p-3 dark:bg-slate-950">
                  <p class="text-[11px] text-slate-500 dark:text-slate-400">
                    Claim Mode
                  </p>
                  <p
                    class="mt-1 font-semibold text-cyan-800 dark:text-cyan-200"
                  >
                    {{
                      sliceMode === "whole"
                        ? "Whole Amount"
                        : sliceMode === "fixed"
                          ? "Equal Portions"
                          : sliceMode === "open"
                            ? "Flexible Amounts"
                            : "Scheduled Portions"
                    }}
                  </p>
                </div>
              </div>
              <p
                v-if="namedClaimSliceValidationMessage"
                class="mt-3 rounded-lg border border-rose-200 bg-rose-50 p-2 text-xs text-rose-700 dark:border-rose-900/60 dark:bg-rose-950/30 dark:text-rose-200"
                data-testid="cockpit-quick-generate-named-slices-error"
              >
                {{ namedClaimSliceValidationMessage }}
              </p>
            </div>

            <div
              class="grid gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-950 lg:grid-cols-3 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-100"
              data-testid="cockpit-quick-generate-availability-summary"
            >
              <div>
                <p class="font-semibold">Availability Window</p>
                <p class="mt-1 text-[11px]">
                  Starts:
                  {{ startsAt || "Immediately" }}
                </p>
              </div>
              <div>
                <p class="font-semibold">Effective Expiration</p>
                <p class="mt-1 text-[11px]">
                  {{ effectiveExpiry.label }}
                </p>
              </div>
              <div>
                <p class="font-semibold">Timing Priority</p>
                <p class="mt-1 text-[11px]">
                  Exact expiration, then custom duration, then preset.
                </p>
              </div>
            </div>
          </div>
        </details>

        <section
          id="quick-generate-contract-rider"
          class="min-w-0 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-slate-950"
        >
          <div
            class="flex min-w-0 flex-col items-stretch gap-3 sm:flex-row sm:items-center sm:justify-between"
          >
            <div class="flex min-w-0 flex-1 items-center gap-3">
              <span
                class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-amber-100 text-sm font-bold text-amber-700 dark:bg-amber-900/60 dark:text-amber-200"
              >5</span
              >
              <div class="min-w-0 flex-1">
                <h4
                  class="text-sm font-semibold text-slate-950 dark:text-slate-50"
                >
                  Rider Design
                </h4>
                <p class="truncate text-xs text-slate-500 dark:text-slate-400">
                  {{
                    purpose.trim() !== "" ||
                    riderUrl.trim() !== "" ||
                    riderSplash.trim() !== "" ||
                    hasRiderStampCustomization
                      ? "Configured in the Pay Code canvas."
                      : "Optional message, link, artwork, and Stamp presentation."
                  }}
                </p>
              </div>
            </div>
            <button
              type="button"
              class="inline-flex min-h-9 w-full shrink-0 items-center justify-center gap-1.5 rounded-xl border border-amber-200 bg-amber-50 px-3 text-xs font-semibold text-amber-800 transition hover:border-amber-300 hover:bg-amber-100 sm:w-auto dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-200"
              data-testid="cockpit-quick-generate-open-design-button"
              :disabled="processing"
              @click="openDesignEditor"
            >
              <Palette class="size-3.5" aria-hidden="true" />
              Open Design
            </button>
          </div>
          <Teleport
            v-if="
              riderDesignTeleportReady && canvasView === 'design'
            "
            to="#quick-generate-rider-design-editor"
          >
            <div class="grid gap-3">
              <div
                role="tablist"
                aria-label="Rider Design editor"
                class="sticky top-0 z-30 grid grid-cols-2 gap-1 rounded-xl border border-slate-200 bg-white/95 p-1 shadow-sm backdrop-blur @sm:grid-cols-4 dark:border-slate-800 dark:bg-slate-950/95"
                data-testid="cockpit-quick-generate-rider-design-tabs"
              >
                <button
                  type="button"
                  role="tab"
                  class="inline-flex min-w-0 items-center justify-center gap-1 rounded-lg px-0.5 py-2 text-[0.68rem] font-semibold transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 @sm:gap-1.5 @sm:px-2 sm:text-xs"
                  :class="
                    riderDesignEditor === 'appearance'
                      ? 'bg-slate-950 text-white shadow-sm dark:bg-white dark:text-slate-950'
                      : 'text-slate-500 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-900 dark:hover:text-slate-100'
                  "
                  :aria-selected="riderDesignEditor === 'appearance'"
                  data-testid="cockpit-quick-generate-rider-design-appearance-tab"
                  @click="selectRiderDesignEditor('appearance')"
                >
                  <Palette class="size-3.5 shrink-0" aria-hidden="true" />
                  <span class="whitespace-nowrap">Appearance</span>
                </button>
                <button
                  type="button"
                  role="tab"
                  class="inline-flex min-w-0 items-center justify-center gap-1 rounded-lg px-0.5 py-2 text-[0.68rem] font-semibold transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 @sm:gap-1.5 @sm:px-2 sm:text-xs"
                  :class="
                    riderDesignEditor === 'message'
                      ? 'bg-slate-950 text-white shadow-sm dark:bg-white dark:text-slate-950'
                      : 'text-slate-500 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-900 dark:hover:text-slate-100'
                  "
                  :aria-selected="riderDesignEditor === 'message'"
                  data-testid="cockpit-quick-generate-rider-design-message-tab"
                  @click="selectRiderDesignEditor('message')"
                >
                  <MessageSquareText
                    class="size-3.5 shrink-0"
                    aria-hidden="true"
                  />
                  <span class="whitespace-nowrap">Message</span>
                </button>
                <button
                  type="button"
                  role="tab"
                  class="inline-flex min-w-0 items-center justify-center gap-1 rounded-lg px-0.5 py-2 text-[0.68rem] font-semibold transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 @sm:gap-1.5 @sm:px-2 sm:text-xs"
                  :class="
                    riderDesignEditor === 'link'
                      ? 'bg-slate-950 text-white shadow-sm dark:bg-white dark:text-slate-950'
                      : 'text-slate-500 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-900 dark:hover:text-slate-100'
                  "
                  :aria-selected="riderDesignEditor === 'link'"
                  data-testid="cockpit-quick-generate-rider-design-link-tab"
                  @click="selectRiderDesignEditor('link')"
                >
                  <Link2 class="size-3.5 shrink-0" aria-hidden="true" />
                  <span class="whitespace-nowrap">Link</span>
                </button>
                <button
                  type="button"
                  role="tab"
                  class="inline-flex min-w-0 items-center justify-center gap-1 rounded-lg px-0.5 py-2 text-[0.68rem] font-semibold transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 @sm:gap-1.5 @sm:px-2 sm:text-xs"
                  :class="
                    riderDesignEditor === 'splash'
                      ? 'bg-slate-950 text-white shadow-sm dark:bg-white dark:text-slate-950'
                      : 'text-slate-500 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-900 dark:hover:text-slate-100'
                  "
                  :aria-selected="riderDesignEditor === 'splash'"
                  data-testid="cockpit-quick-generate-rider-design-splash-tab"
                  @click="selectRiderDesignEditor('splash')"
                >
                  <Sparkles class="size-3.5 shrink-0" aria-hidden="true" />
                  <span class="whitespace-nowrap">Splash</span>
                </button>
              </div>
              <CockpitRiderEditorDisclosure
                v-show="riderDesignEditor === 'message'"
                title="Rider Message"
                description="Add an optional message for the recipient."
                :default-open="true"
                :status="purpose.trim() === '' ? 'Empty' : 'Configured'"
                :summary="riderMessageDisclosureSummary"
                data-testid="cockpit-quick-generate-rider-message-editor"
              >
                <CockpitRiderMessageEditor
                  v-model:message="purpose"
                  v-model:format="riderMessageFormat"
                  :disabled="processing"
                />
              </CockpitRiderEditorDisclosure>
              <CockpitRiderEditorDisclosure
                v-show="riderDesignEditor === 'link'"
                title="Rider URL"
                description="Add an optional destination after the claim."
                :default-open="true"
                :status="riderUrl.trim() === '' ? 'Empty' : 'Configured'"
                :summary="riderUrlDisclosureSummary"
                data-testid="cockpit-quick-generate-rider-cta-section"
              >
                <div class="grid gap-3">
                  <label
                    class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                  >
                    Link
                    <input
                      v-model="riderUrl"
                      type="url"
                      class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                      data-testid="cockpit-quick-generate-rider-url"
                      :disabled="processing"
                    />
                  </label>
                  <CockpitRiderLibrary
                    kind="url"
                    :entries="riderLibrary"
                    :current-payload="{
                      url: riderUrl.trim(),
                    }"
                    :disabled="processing"
                    @apply="applyRiderUrlLibraryPayload"
                  />
                </div>
                <div
                  v-if="riderUrl.trim() !== ''"
                  class="mt-3 rounded-xl border border-sky-200 bg-white p-3 dark:border-sky-900/60 dark:bg-slate-950"
                  data-testid="cockpit-quick-generate-rider-url-preview"
                >
                  <div
                    class="flex flex-wrap items-center justify-between gap-2"
                  >
                    <p
                      class="text-[11px] font-semibold uppercase tracking-wide text-sky-700 dark:text-sky-300"
                    >
                      Rider URL Preview
                    </p>
                    <p
                      class="text-[11px] text-sky-700 dark:text-sky-300"
                      data-testid="cockpit-quick-generate-rider-url-preview-status"
                    >
                      {{
                        riderUrlArtworkResolving
                          ? "Loading Artwork…"
                          : riderUrlArtworkMessage
                      }}
                    </p>
                  </div>
                  <div class="mt-2">
                    <CockpitRiderPreviewFrame
                      title="Rider URL Preview"
                      surface="stamp"
                      class="border-sky-200 dark:border-sky-900/60"
                      data-testid="cockpit-quick-generate-rider-url-artwork-preview"
                      :document="riderUrlPreviewDocument"
                    />
                  </div>
                </div>
              </CockpitRiderEditorDisclosure>
              <CockpitRiderEditorDisclosure
                v-show="riderDesignEditor === 'splash'"
                title="Rider Splash"
                description="Design an optional introduction before the claim."
                :default-open="true"
                :status="riderSplash.trim() === '' ? 'Empty' : 'Configured'"
                :summary="riderSplashDisclosureSummary"
                data-testid="cockpit-quick-generate-rider-splash-builder"
              >
                <div class="grid gap-3">
                  <fieldset
                    class="flex flex-wrap items-center gap-1"
                    data-testid="cockpit-quick-generate-rider-splash-format"
                  >
                    <legend class="sr-only">Splash format</legend>
                    <label
                      v-for="option in [
                        {
                          value: 'plain',
                          label: 'Text',
                        },
                        {
                          value: 'markdown',
                          label: 'Markdown',
                        },
                        {
                          value: 'html',
                          label: 'HTML',
                        },
                      ]"
                      :key="option.value"
                      class="cursor-pointer rounded-lg border px-2.5 py-1.5 text-xs font-semibold transition focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-orange-600"
                      :class="
                        riderSplashFormat === option.value
                          ? 'border-orange-600 bg-orange-600 text-white'
                          : 'border-orange-200 bg-white text-orange-800 hover:bg-orange-50 dark:border-orange-900/60 dark:bg-slate-900 dark:text-orange-200 dark:hover:bg-orange-950/40'
                      "
                    >
                      <input
                        v-model="riderSplashFormat"
                        type="radio"
                        class="sr-only"
                        name="rider-splash-format"
                        :value="option.value"
                        :disabled="processing"
                      />
                      {{ option.label }}
                    </label>
                  </fieldset>
                  <label
                    class="grid min-w-0 gap-1 text-xs font-medium text-orange-950 dark:text-orange-100"
                  >
                    Splash
                    <textarea
                      v-model="riderSplash"
                      rows="5"
                      class="w-full min-w-0 rounded-xl border border-orange-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-orange-900/60 dark:bg-slate-900 dark:text-slate-50"
                      data-testid="cockpit-quick-generate-rider-splash-body"
                      :disabled="processing"
                    />
                  </label>
                  <CockpitRiderLibrary
                    kind="splash"
                    :entries="riderLibrary"
                    :current-payload="{
                      splash: riderSplashInstructionContent,
                      format: riderSplashFormat,
                    }"
                    :disabled="processing"
                    @apply="applyRiderSplashLibraryPayload"
                  />
                  <div
                    class="rounded-xl border border-orange-200 bg-white p-3 dark:border-orange-900/60 dark:bg-slate-950"
                    data-testid="cockpit-quick-generate-rider-splash-preview"
                  >
                    <p
                      class="text-[11px] font-semibold uppercase tracking-wide text-orange-700 dark:text-orange-300"
                    >
                      Claim Splash Preview
                    </p>
                    <p
                      class="mt-1 text-[11px] leading-snug text-orange-800 dark:text-orange-200"
                    >
                      {{
                        riderSplashFormat === "html"
                          ? "Custom HTML is isolated inside this preview."
                          : "Formatting is rendered inside an isolated preview."
                      }}
                    </p>
                    <div class="mt-2">
                      <CockpitRiderPreviewFrame
                        title="Claim Splash Preview"
                        surface="splash"
                        class="border-orange-200 dark:border-orange-900/60"
                        data-testid="cockpit-quick-generate-rider-splash-html-preview"
                        :document="riderSplashPreviewDocument"
                      />
                    </div>
                  </div>
                </div>
              </CockpitRiderEditorDisclosure>
              <CockpitRiderEditorDisclosure
                v-show="riderDesignEditor === 'appearance'"
                id="quick-generate-front-design"
                title="Stamp Appearance"
                description="Compose the Stamp from Rider content."
                :default-open="true"
                :status="hasRiderStampCustomization ? 'Configured' : 'x-change'"
                :summary="riderStampDisclosureSummary"
                data-testid="cockpit-quick-generate-rider-stamp-editor"
              >
                <div
                  class="grid gap-5"
                  data-testid="cockpit-quick-generate-rider-appearance-layout"
                >
                  <div class="grid min-w-0 gap-5">
                    <div
                      class="grid gap-2"
                      data-testid="cockpit-quick-generate-rider-artwork-picker"
                    >
                      <fieldset
                        data-testid="cockpit-quick-generate-rider-stamp-source"
                      >
                        <legend class="sr-only">Artwork</legend>
                        <div
                          class="grid grid-cols-4 gap-1 rounded-xl border border-slate-200 bg-slate-100/80 p-1 dark:border-slate-800 dark:bg-slate-900/80"
                        >
                          <label
                            v-for="option in riderArtworkSourceOptions"
                            :key="option.value"
                            class="group relative grid min-w-0 cursor-pointer place-items-center rounded-lg border p-1 transition focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-sky-600"
                            :class="[
                              riderStampArtworkSource === option.value
                                ? 'border-sky-600 bg-sky-100 shadow-sm ring-2 ring-sky-500/25 dark:border-sky-400 dark:bg-sky-950/70'
                                : 'border-transparent bg-white hover:border-sky-300 dark:bg-slate-950 dark:hover:border-sky-800',
                              (option.value === 'url' &&
                                riderUrl.trim() === '' &&
                                riderStampArtworkSource !== 'url') ||
                              (option.value === 'splash' &&
                                riderSplashContent.trim() === '' &&
                                riderStampArtworkSource !== 'splash')
                                ? 'cursor-not-allowed opacity-40'
                                : '',
                            ]"
                            :title="option.label"
                          >
                            <input
                              v-model="riderStampArtworkSource"
                              type="radio"
                              class="sr-only"
                              name="rider-stamp-artwork-source"
                              :value="option.value"
                              :aria-label="option.label"
                              :aria-describedby="`rider-stamp-artwork-tooltip-${option.value}`"
                              :data-testid="`cockpit-quick-generate-rider-stamp-source-${option.value}`"
                              :disabled="
                                processing ||
                                (option.value === 'url' &&
                                  riderUrl.trim() === '' &&
                                  riderStampArtworkSource !== 'url') ||
                                (option.value === 'splash' &&
                                  riderSplashContent.trim() === '' &&
                                  riderStampArtworkSource !== 'splash')
                              "
                              @change="markRiderStampArtworkSourceSelection"
                            />
                            <CockpitRiderArtworkThumbnail
                              :source="option.value"
                              :image-url="option.imageUrl"
                              :title="option.title"
                              :description="option.description"
                              :resolving="option.resolving"
                            />
                            <span
                              v-if="riderStampArtworkSource === option.value"
                              class="absolute right-1.5 top-1.5 grid size-4 place-items-center rounded-full bg-sky-600 text-[9px] font-black text-white shadow-sm dark:bg-sky-400 dark:text-slate-950"
                              aria-hidden="true"
                              data-testid="cockpit-quick-generate-rider-artwork-selected"
                            >
                              ✓
                            </span>
                            <span
                              :id="`rider-stamp-artwork-tooltip-${option.value}`"
                              role="tooltip"
                              class="pointer-events-none absolute bottom-full left-1/2 z-30 mb-2 -translate-x-1/2 whitespace-nowrap rounded-md bg-slate-950 px-2 py-1 text-[10px] font-semibold text-white opacity-0 shadow-lg transition-opacity group-focus-within:opacity-100 group-hover:opacity-100 dark:bg-white dark:text-slate-950"
                            >
                              {{ option.label }}
                            </span>
                          </label>
                        </div>
                      </fieldset>
                      <CockpitRiderArtworkInspector
                        class="static w-full"
                        data-testid="cockpit-quick-generate-rider-artwork-inspector"
                        :artwork-source="riderStampArtworkSource"
                        :fit="riderStampFit"
                        :position="riderStampPosition"
                        :preview-document="riderCanvasArtworkDocument"
                        :url-artwork-resolving="riderUrlArtworkResolving"
                        :url-artwork-message="riderUrlArtworkMessage ?? undefined"
                      />
                    </div>
                    <fieldset
                      v-if="
                        riderStampArtworkSource === 'url' ||
                        riderStampArtworkSource === 'splash'
                      "
                      class="grid gap-2"
                      data-testid="cockpit-quick-generate-rider-stamp-artwork-treatment"
                    >
                      <legend
                        class="text-xs font-semibold text-sky-950 dark:text-sky-100"
                      >
                        Treatment
                      </legend>
                      <div class="flex flex-wrap gap-1">
                        <label
                          v-for="option in [
                            {
                              value: 'automatic',
                              label: 'Automatic',
                            },
                            {
                              value: 'artwork',
                              label: 'Artwork',
                            },
                            {
                              value: 'text',
                              label: 'Text',
                            },
                          ]"
                          :key="option.value"
                          class="cursor-pointer rounded-lg border px-2.5 py-1.5 text-xs font-semibold transition focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-sky-600"
                          :class="
                            riderStampArtworkTreatment === option.value
                              ? 'border-sky-600 bg-sky-600 text-white'
                              : 'border-slate-200 bg-white text-slate-600 hover:border-sky-300 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300'
                          "
                        >
                          <input
                            v-model="riderStampArtworkTreatment"
                            type="radio"
                            class="sr-only"
                            name="rider-stamp-artwork-treatment"
                            :value="option.value"
                            :disabled="processing"
                          />
                          {{ option.label }}
                        </label>
                      </div>
                    </fieldset>
                    <fieldset
                      class="grid gap-2"
                      data-testid="cockpit-quick-generate-rider-stamp-copy-source"
                    >
                      <legend
                        class="text-xs font-semibold text-sky-950 dark:text-sky-100"
                      >
                        Stamp Copy
                      </legend>
                      <div
                        class="grid grid-cols-3 gap-1.5 sm:grid-cols-6 lg:grid-cols-3"
                      >
                        <label
                          v-for="option in [
                            {
                              value: 'automatic',
                              label: 'Automatic',
                            },
                            {
                              value: 'message',
                              label: 'Message',
                            },
                            {
                              value: 'url',
                              label: 'Link',
                            },
                            {
                              value: 'splash',
                              label: 'Splash',
                            },
                            {
                              value: 'custom',
                              label: 'Custom',
                            },
                            {
                              value: 'none',
                              label: 'None',
                            },
                          ]"
                          :key="option.value"
                          class="cursor-pointer rounded-lg border px-2 py-1.5 text-center text-[11px] font-semibold transition focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-sky-600"
                          :class="[
                            riderStampCopySource === option.value
                              ? 'border-sky-600 bg-sky-600 text-white'
                              : 'border-slate-200 bg-white text-slate-600 hover:border-sky-300 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300',
                            (option.value === 'message' &&
                              purpose.trim() === '') ||
                            (option.value === 'url' &&
                              riderUrl.trim() === '') ||
                            (option.value === 'splash' &&
                              riderSplash.trim() === '')
                              ? 'cursor-not-allowed opacity-45'
                              : '',
                          ]"
                        >
                          <input
                            v-model="riderStampCopySource"
                            type="radio"
                            class="sr-only"
                            name="rider-stamp-copy-source"
                            :value="option.value"
                            :disabled="
                              processing ||
                              (option.value === 'message' &&
                                purpose.trim() === '') ||
                              (option.value === 'url' &&
                                riderUrl.trim() === '') ||
                              (option.value === 'splash' &&
                                riderSplash.trim() === '')
                            "
                          />
                          {{ option.label }}
                        </label>
                      </div>
                    </fieldset>
                    <div
                      class="grid gap-4 rounded-xl border border-slate-200 bg-slate-50/70 p-3 dark:border-slate-800 dark:bg-slate-900/50"
                    >
                      <fieldset
                        class="grid gap-2"
                        data-testid="cockpit-quick-generate-rider-stamp-fit"
                      >
                        <legend
                          class="text-xs font-semibold text-sky-950 dark:text-sky-100"
                        >
                          Fit
                        </legend>
                        <div class="grid grid-cols-2 gap-1">
                          <label
                            v-for="option in [
                              {
                                value: 'cover',
                                label: 'Cover',
                              },
                              {
                                value: 'contain',
                                label: 'Contain',
                              },
                            ]"
                            :key="option.value"
                            class="cursor-pointer rounded-lg border px-2.5 py-1.5 text-center text-xs font-semibold transition focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-sky-600"
                            :class="
                              riderStampFit === option.value
                                ? 'border-sky-600 bg-sky-600 text-white'
                                : 'border-slate-200 bg-white text-slate-600 hover:border-sky-300 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-300'
                            "
                          >
                            <input
                              v-model="riderStampFit"
                              type="radio"
                              class="sr-only"
                              name="rider-stamp-fit"
                              :value="option.value"
                              :data-testid="`cockpit-quick-generate-rider-stamp-fit-${option.value}`"
                              :disabled="processing"
                            />
                            {{ option.label }}
                          </label>
                        </div>
                      </fieldset>
                      <fieldset
                        class="grid gap-2"
                        data-testid="cockpit-quick-generate-rider-stamp-position"
                      >
                        <legend
                          class="text-xs font-semibold text-sky-950 dark:text-sky-100"
                        >
                          Position
                        </legend>
                        <div class="grid grid-cols-5 gap-1">
                          <label
                            v-for="option in [
                              {
                                value: 'top',
                                label: 'Top',
                              },
                              {
                                value: 'left',
                                label: 'Left',
                              },
                              {
                                value: 'center',
                                label: 'Center',
                              },
                              {
                                value: 'right',
                                label: 'Right',
                              },
                              {
                                value: 'bottom',
                                label: 'Bottom',
                              },
                            ]"
                            :key="option.value"
                            class="cursor-pointer rounded-lg border px-1 py-1.5 text-center text-[10px] font-semibold transition focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-sky-600"
                            :class="
                              riderStampPosition === option.value
                                ? 'border-sky-600 bg-sky-600 text-white'
                                : 'border-slate-200 bg-white text-slate-600 hover:border-sky-300 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-300'
                            "
                          >
                            <input
                              v-model="riderStampPosition"
                              type="radio"
                              class="sr-only"
                              name="rider-stamp-position"
                              :value="option.value"
                              :disabled="processing"
                            />
                            {{ option.label }}
                          </label>
                        </div>
                      </fieldset>
                      <fieldset
                        class="grid gap-2"
                        data-testid="cockpit-quick-generate-rider-stamp-theme"
                      >
                        <legend
                          class="text-xs font-semibold text-sky-950 dark:text-sky-100"
                        >
                          Theme
                        </legend>
                        <div class="grid grid-cols-3 gap-1">
                          <label
                            v-for="option in [
                              {
                                value: 'automatic',
                                label: 'Automatic',
                              },
                              {
                                value: 'light',
                                label: 'Light',
                              },
                              {
                                value: 'dark',
                                label: 'Dark',
                              },
                            ]"
                            :key="option.value"
                            class="cursor-pointer rounded-lg border px-1.5 py-1.5 text-center text-[11px] font-semibold transition focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-sky-600"
                            :class="
                              riderStampTheme === option.value
                                ? 'border-sky-600 bg-sky-600 text-white'
                                : 'border-slate-200 bg-white text-slate-600 hover:border-sky-300 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-300'
                            "
                          >
                            <input
                              v-model="riderStampTheme"
                              type="radio"
                              class="sr-only"
                              name="rider-stamp-theme"
                              :value="option.value"
                              :disabled="processing"
                            />
                            {{ option.label }}
                          </label>
                        </div>
                      </fieldset>
                    </div>
                    <details
                      class="rounded-xl border border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-950"
                      data-testid="cockpit-quick-generate-rider-stamp-more-options"
                    >
                      <summary
                        class="cursor-pointer text-xs font-semibold text-sky-950 dark:text-sky-100"
                      >
                        More Stamp Options
                      </summary>
                      <div class="mt-4 grid gap-3">
                        <label
                          class="grid min-w-0 gap-1 text-xs font-medium text-sky-950 sm:col-span-2 dark:text-sky-100"
                        >
                          Front Title
                          <input
                            v-model="riderStampTitle"
                            type="text"
                            maxlength="120"
                            class="w-full min-w-0 rounded-xl border border-sky-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-sky-900/60 dark:bg-slate-900 dark:text-slate-50"
                            data-testid="cockpit-quick-generate-rider-stamp-title"
                            :disabled="processing"
                            placeholder="Use the selected Rider title"
                          />
                        </label>
                        <label
                          class="grid min-w-0 gap-1 text-xs font-medium text-sky-950 sm:col-span-2 dark:text-sky-100"
                        >
                          Front Subtitle
                          <input
                            v-model="riderStampDescription"
                            type="text"
                            maxlength="240"
                            class="w-full min-w-0 rounded-xl border border-sky-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-sky-900/60 dark:bg-slate-900 dark:text-slate-50"
                            data-testid="cockpit-quick-generate-rider-stamp-description"
                            :disabled="processing"
                            placeholder="Use the selected Rider description"
                          />
                        </label>
                        <label
                          class="flex items-center gap-2 rounded-xl border border-sky-200 bg-white px-3 py-2 text-xs font-medium text-sky-950 dark:border-sky-900/60 dark:bg-slate-950 dark:text-sky-100"
                        >
                          <input
                            v-model="riderStampShowLogo"
                            type="checkbox"
                            class="rounded border-sky-300"
                            :disabled="processing"
                          />
                          Show x-change Logo
                        </label>
                        <label
                          class="flex items-center gap-2 rounded-xl border border-sky-200 bg-white px-3 py-2 text-xs font-medium text-sky-950 dark:border-sky-900/60 dark:bg-slate-950 dark:text-sky-100"
                        >
                          <input
                            v-model="riderStampShowTagline"
                            type="checkbox"
                            class="rounded border-sky-300"
                            :disabled="processing"
                          />
                          Show brand messaging
                        </label>
                        <fieldset
                          class="grid gap-2"
                          data-testid="cockpit-quick-generate-rider-stamp-claim-marker"
                        >
                          <legend
                            class="text-xs font-semibold text-sky-950 dark:text-sky-100"
                          >
                            Claim Marker
                          </legend>
                          <div class="grid grid-cols-4 gap-1">
                            <label
                              v-for="option in [
                                {
                                  value: 'qr',
                                  label: 'QR',
                                },
                                {
                                  value: 'code',
                                  label: 'Code',
                                },
                                {
                                  value: 'both',
                                  label: 'Both',
                                },
                                {
                                  value: 'none',
                                  label: 'None',
                                },
                              ]"
                              :key="option.value"
                              class="cursor-pointer rounded-lg border px-1.5 py-1.5 text-center text-[11px] font-semibold transition focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-sky-600"
                              :class="
                                riderStampClaimMarker === option.value
                                  ? 'border-sky-600 bg-sky-600 text-white'
                                  : 'border-slate-200 bg-white text-slate-600 hover:border-sky-300 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300'
                              "
                            >
                              <input
                                v-model="riderStampClaimMarker"
                                type="radio"
                                class="sr-only"
                                name="rider-stamp-claim-marker"
                                :value="option.value"
                                :disabled="processing"
                              />
                              {{ option.label }}
                            </label>
                          </div>
                        </fieldset>
                        <fieldset
                          v-if="riderStampClaimMarker !== 'none'"
                          class="grid gap-2"
                          data-testid="cockpit-quick-generate-rider-stamp-claim-marker-position"
                        >
                          <legend
                            class="text-xs font-semibold text-sky-950 dark:text-sky-100"
                          >
                            Marker Position
                          </legend>
                          <div class="grid grid-cols-2 gap-1">
                            <label
                              v-for="option in [
                                {
                                  value: 'top_left',
                                  label: 'Top Left',
                                },
                                {
                                  value: 'top_right',
                                  label: 'Top Right',
                                },
                                {
                                  value: 'bottom_left',
                                  label: 'Bottom Left',
                                },
                                {
                                  value: 'bottom_right',
                                  label: 'Bottom Right',
                                },
                              ]"
                              :key="option.value"
                              class="cursor-pointer rounded-lg border px-2 py-1.5 text-center text-[11px] font-semibold transition focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-sky-600"
                              :class="
                                riderStampClaimMarkerPosition === option.value
                                  ? 'border-sky-600 bg-sky-600 text-white'
                                  : 'border-slate-200 bg-white text-slate-600 hover:border-sky-300 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300'
                              "
                            >
                              <input
                                v-model="riderStampClaimMarkerPosition"
                                type="radio"
                                class="sr-only"
                                name="rider-stamp-claim-marker-position"
                                :value="option.value"
                                :disabled="processing"
                              />
                              {{ option.label }}
                            </label>
                          </div>
                        </fieldset>
                        <label
                          class="grid min-w-0 gap-1 text-xs font-medium text-sky-950 dark:text-sky-100"
                        >
                          <span class="flex items-center justify-between gap-3">
                            <span>Contrast</span>
                            <span>{{ riderStampScrim }}%</span>
                          </span>
                          <input
                            v-model="riderStampScrim"
                            type="range"
                            min="0"
                            max="100"
                            step="1"
                            data-testid="cockpit-quick-generate-rider-stamp-scrim"
                            :disabled="processing"
                          />
                        </label>
                      </div>
                    </details>
                  </div>
                </div>
              </CockpitRiderEditorDisclosure>
            </div>
          </Teleport>
          <details
            class="mt-4 rounded-xl border border-slate-200 bg-slate-50/70 p-3 dark:border-slate-800 dark:bg-slate-900/50"
            data-testid="cockpit-quick-generate-rider-behavior"
          >
            <summary
              class="flex cursor-pointer list-none items-center justify-between gap-3"
            >
              <div>
                <p
                  class="text-xs font-semibold text-slate-900 dark:text-slate-100"
                >
                  Rider Behavior
                </p>
                <p
                  class="mt-0.5 text-[11px] text-slate-500 dark:text-slate-400"
                >
                  Timing, claim navigation, and advanced Splash handling.
                </p>
              </div>
              <span
                class="rounded-full bg-slate-200/80 px-2 py-1 text-[10px] font-semibold text-slate-600 dark:bg-slate-800 dark:text-slate-300"
              >
                Details
              </span>
            </summary>
            <div
              class="mt-4 grid gap-3 border-t border-slate-200 pt-4 sm:grid-cols-2 dark:border-slate-800"
            >
              <label
                class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                Link Preset
                <select
                  v-model="riderUrlPreset"
                  class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-950 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-rider-url-preset"
                  :disabled="processing"
                  @change="applyRiderUrlPreset"
                >
                  <option
                    v-for="preset in riderUrlPresets"
                    :key="preset.value"
                    :value="preset.value"
                  >
                    {{ preset.label }}
                  </option>
                </select>
                <span
                  class="text-[11px] font-normal leading-snug text-slate-500 dark:text-slate-400"
                  data-testid="cockpit-quick-generate-rider-url-preset-helper"
                >
                  {{ selectedRiderUrlPreset.helper }}
                </span>
              </label>
              <label
                class="grid min-w-0 content-start gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                Redirect Delay (Seconds)
                <input
                  v-model="riderRedirectTimeout"
                  type="number"
                  min="0"
                  max="300"
                  step="1"
                  class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-950 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-rider-redirect-timeout"
                  :disabled="processing"
                />
              </label>
              <label
                class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                Splash Headline
                <input
                  v-model="riderSplashHeadline"
                  type="text"
                  class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-950 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-rider-splash-headline"
                  :disabled="processing"
                />
              </label>
              <label
                class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                Splash Button Label
                <input
                  v-model="riderSplashCtaText"
                  type="text"
                  class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-950 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-rider-splash-cta-text"
                  :disabled="processing"
                />
              </label>
              <label
                class="grid min-w-0 content-start gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                Splash Duration (Seconds)
                <input
                  v-model="riderSplashTimeout"
                  type="number"
                  min="0"
                  max="60"
                  step="1"
                  class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-950 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-rider-splash-timeout"
                  :disabled="processing"
                />
              </label>
              <label
                v-if="riderSplashFormat === 'html'"
                class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                HTML Profile
                <input
                  v-model="riderSplashMetaProfile"
                  type="text"
                  class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-950 dark:text-slate-50"
                  data-testid="cockpit-quick-generate-rider-splash-profile"
                  :disabled="processing"
                />
              </label>
              <label
                v-if="riderSplashFormat === 'html'"
                class="flex items-center gap-2 rounded-xl border border-slate-200 bg-white p-3 text-xs font-medium text-slate-700 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-300"
              >
                <input
                  v-model="riderSplashMetaSanitized"
                  type="checkbox"
                  class="rounded border-slate-300"
                  :disabled="processing"
                />
                Sanitize Custom HTML
              </label>
            </div>
          </details>
        </section>

        <details
          id="quick-generate-contract-feedback"
          class="min-w-0 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-slate-950"
        >
          <summary
            class="flex min-w-0 cursor-pointer list-none items-center gap-3"
          >
            <span
              class="flex h-8 w-8 items-center justify-center rounded-full bg-rose-100 text-sm font-bold text-rose-700 dark:bg-rose-900/60 dark:text-rose-200"
              >6</span
            >
            <div class="min-w-0 flex-1">
              <h4
                class="text-sm font-semibold text-slate-950 dark:text-slate-50"
              >
                Status Updates
              </h4>
              <p class="text-xs text-slate-500 dark:text-slate-400">
                Choose optional destinations for claim updates. Issuing the Pay
                Code does not send a message.
              </p>
            </div>
          </summary>
          <div
            class="mt-4 grid gap-3"
            data-testid="cockpit-quick-generate-feedback-channels"
          >
            <div
              class="grid gap-2 rounded-xl border border-violet-100 bg-violet-50 p-3 text-xs text-violet-950 dark:border-violet-900/60 dark:bg-violet-950/40 dark:text-violet-100"
            >
              <p class="font-semibold">Suggested Update Destinations</p>
              <p class="text-violet-800 dark:text-violet-200">
                Use your saved contact details or enter different destinations
                below.
              </p>
              <div class="grid gap-2 lg:grid-cols-2">
                <label
                  class="flex items-start gap-2 rounded-lg border border-violet-200 bg-white p-2 lg:row-start-2 dark:border-violet-900/60 dark:bg-slate-950"
                >
                  <input
                    v-model="feedbackEmailEnabled"
                    type="checkbox"
                    class="mt-0.5 rounded border-violet-300"
                    data-testid="cockpit-quick-generate-feedback-email-toggle"
                    :disabled="processing"
                    @change="
                      toggleFeedbackChannel('email', feedbackEmailEnabled)
                    "
                  />
                  <span>
                    <span class="font-semibold">Use My Email</span>
                    <span
                      class="block text-[11px] text-violet-700 dark:text-violet-200"
                    >
                      {{
                        capabilityUnavailable("feedback.email")
                          ? capabilityReason(
                              "feedback.email",
                              "Email delivery is unavailable.",
                            )
                          : defaultFeedbackEmail || "No Saved Email"
                      }}
                    </span>
                  </span>
                </label>
                <label
                  class="flex items-start gap-2 rounded-lg border border-violet-200 bg-white p-2 dark:border-violet-900/60 dark:bg-slate-950"
                >
                  <input
                    v-model="feedbackMobileEnabled"
                    type="checkbox"
                    class="mt-0.5 rounded border-violet-300"
                    data-testid="cockpit-quick-generate-feedback-mobile-toggle"
                    :disabled="
                      capabilitySelectionDisabled(
                        'feedback.sms',
                        feedbackMobileEnabled,
                      )
                    "
                    @change="
                      toggleFeedbackChannel('mobile', feedbackMobileEnabled)
                    "
                  />
                  <span>
                    <span class="font-semibold">Use My Mobile</span>
                    <span
                      class="block text-[11px] text-violet-700 dark:text-violet-200"
                    >
                      {{
                        capabilityUnavailable("feedback.sms")
                          ? capabilityReason(
                              "feedback.sms",
                              "SMS delivery is unavailable.",
                            )
                          : defaultFeedbackMobile || "No Saved Mobile Number"
                      }}
                    </span>
                  </span>
                </label>
                <label
                  class="flex items-start gap-2 rounded-lg border border-violet-200 bg-white p-2 dark:border-violet-900/60 dark:bg-slate-950"
                >
                  <input
                    v-model="feedbackWebhookEnabled"
                    type="checkbox"
                    class="mt-0.5 rounded border-violet-300"
                    data-testid="cockpit-quick-generate-feedback-webhook-toggle"
                    :disabled="
                      capabilitySelectionDisabled(
                        'feedback.webhook',
                        feedbackWebhookEnabled,
                      )
                    "
                    @change="
                      toggleFeedbackChannel('webhook', feedbackWebhookEnabled)
                    "
                  />
                  <span class="min-w-0">
                    <span class="font-semibold">Use My Webhook</span>
                    <span
                      class="block break-all text-[11px] text-violet-700 dark:text-violet-200"
                    >
                      {{ defaultFeedbackWebhook || "No Saved Webhook" }}
                    </span>
                  </span>
                </label>
              </div>
            </div>
            <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
              <label
                class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                Update Email
                <input
                  v-model="feedbackEmail"
                  type="email"
                  class="w-full min-w-0 rounded-xl border bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:bg-slate-900 dark:text-slate-50"
                  :class="
                    feedbackEmailError
                      ? 'border-rose-300 dark:border-rose-700'
                      : 'border-slate-200 dark:border-slate-800'
                  "
                  data-testid="cockpit-quick-generate-feedback-email"
                  :disabled="processing"
                />
                <span
                  v-if="feedbackEmailError"
                  class="text-[11px] font-normal text-rose-600 dark:text-rose-300"
                  data-testid="cockpit-quick-generate-feedback-email-error"
                >
                  {{ feedbackEmailError }}
                </span>
              </label>
              <label
                class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
              >
                Update Mobile
                <CockpitPhoneInput
                  v-model="feedbackMobile"
                  :error="feedbackMobileError"
                  input-test-id="cockpit-quick-generate-feedback-mobile"
                  :disabled="processing"
                />
                <span
                  v-if="feedbackMobileError"
                  class="text-[11px] font-normal text-rose-600 dark:text-rose-300"
                  data-testid="cockpit-quick-generate-feedback-mobile-error"
                >
                  {{ feedbackMobileError }}
                </span>
                <span
                  v-else-if="normalizedFeedbackMobile !== ''"
                  class="text-[11px] font-normal text-emerald-700 dark:text-emerald-300"
                  data-testid="cockpit-quick-generate-feedback-mobile-normalized"
                >
                  Saved As:
                  {{ normalizedFeedbackMobile }}
                </span>
              </label>
              <label
                class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 lg:col-span-2 dark:text-slate-300"
              >
                Update Webhook
                <input
                  v-model="feedbackWebhook"
                  type="url"
                  class="w-full min-w-0 rounded-xl border bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:bg-slate-900 dark:text-slate-50"
                  :class="
                    feedbackWebhookError
                      ? 'border-rose-300 dark:border-rose-700'
                      : 'border-slate-200 dark:border-slate-800'
                  "
                  data-testid="cockpit-quick-generate-feedback-webhook"
                  :disabled="processing"
                />
                <span
                  v-if="feedbackWebhookError"
                  class="text-[11px] font-normal text-rose-600 dark:text-rose-300"
                  data-testid="cockpit-quick-generate-feedback-webhook-error"
                >
                  {{ feedbackWebhookError }}
                </span>
                <span
                  v-else
                  class="text-[11px] font-normal text-slate-500 dark:text-slate-400"
                >
                  Webhook delivery must be configured separately.
                </span>
              </label>
            </div>
          </div>
        </details>

        <details
          v-if="!reusableBalance"
          id="quick-generate-contract-execution"
          class="min-w-0 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-slate-950"
          data-testid="cockpit-quick-generate-advanced-contract-section"
        >
          <summary
            class="flex min-w-0 cursor-pointer list-none items-center gap-3"
          >
            <span
              class="flex h-8 w-8 items-center justify-center rounded-full bg-violet-100 text-sm font-bold text-violet-700 dark:bg-violet-900/60 dark:text-violet-200"
              >7</span
            >
            <div class="min-w-0 flex-1">
              <h4
                class="text-sm font-semibold text-slate-950 dark:text-slate-50"
              >
                Advanced Settlement Settings
              </h4>
              <p class="text-xs text-slate-500 dark:text-slate-400">
                Use only for specialized collection, settlement, or automated
                claim flows.
              </p>
            </div>
          </summary>

          <div class="mt-4 grid gap-3">
            <details
              class="rounded-xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900/60"
            >
              <summary
                class="cursor-pointer text-xs font-semibold text-slate-700 dark:text-slate-300"
              >
                Payment Rules
              </summary>
              <div class="mt-3 grid grid-cols-1 gap-3 lg:grid-cols-3">
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Minimum Payment
                  <input
                    v-model="rulesMinPayment"
                    type="number"
                    min="0"
                    step="0.01"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    data-testid="cockpit-quick-generate-rules-min-payment"
                    :disabled="processing || voucherType === 'redeemable'"
                  />
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Maximum Payment
                  <input
                    v-model="rulesMaxPayment"
                    type="number"
                    min="0"
                    step="0.01"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing || voucherType === 'redeemable'"
                  />
                </label>
                <label
                  class="flex items-center gap-2 rounded-xl border border-slate-200 p-3 text-xs font-medium text-slate-700 dark:border-slate-800 dark:text-slate-300"
                >
                  <input
                    v-model="rulesAllowOverpayment"
                    type="checkbox"
                    class="rounded border-slate-300"
                    :disabled="processing || voucherType === 'redeemable'"
                  />
                  Allow Overpayment
                </label>
                <label
                  class="flex items-center gap-2 rounded-xl border border-slate-200 p-3 text-xs font-medium text-slate-700 dark:border-slate-800 dark:text-slate-300"
                >
                  <input
                    v-model="rulesAutoCloseOnFullPayment"
                    type="checkbox"
                    class="rounded border-slate-300"
                    :disabled="processing || voucherType === 'redeemable'"
                  />
                  Close When Fully Paid
                </label>
              </div>
            </details>

            <details
              class="rounded-xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900/60"
            >
              <summary
                class="cursor-pointer text-xs font-semibold text-slate-700 dark:text-slate-300"
              >
                Automated Claim Flow
              </summary>
              <div class="mt-3 grid grid-cols-1 gap-3 lg:grid-cols-3">
                <label
                  class="flex items-center gap-2 rounded-xl border border-slate-200 p-3 text-xs font-medium text-slate-700 dark:border-slate-800 dark:text-slate-300"
                >
                  <input
                    v-model="includeExecutionInstruction"
                    type="checkbox"
                    class="rounded border-slate-300"
                    data-testid="cockpit-quick-generate-include-execution"
                    :disabled="processing"
                  />
                  Use Automated Claim Flow
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Flow Version
                  <input
                    v-model="executionSchema"
                    type="text"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing || !includeExecutionInstruction"
                  />
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Handler
                  <input
                    v-model="executionDriver"
                    type="text"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    data-testid="cockpit-quick-generate-execution-driver"
                    :disabled="processing || !includeExecutionInstruction"
                  />
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Processing Mode
                  <input
                    v-model="executionMode"
                    type="text"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing || !includeExecutionInstruction"
                  />
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Processing Steps
                  <input
                    v-model="executionPipeline"
                    type="text"
                    placeholder="Step keys, separated by commas"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    data-testid="cockpit-quick-generate-execution-pipeline"
                    :disabled="processing || !includeExecutionInstruction"
                  />
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Fallback Action
                  <input
                    v-model="executionFallback"
                    type="text"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing || !includeExecutionInstruction"
                  />
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Visible To
                  <input
                    v-model="executionVisibility"
                    type="text"
                    placeholder="Audience keys, separated by commas"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing || !includeExecutionInstruction"
                  />
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 lg:col-span-2 dark:text-slate-300"
                >
                  Operator Note
                  <input
                    v-model="executionMetadata"
                    type="text"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing || !includeExecutionInstruction"
                  />
                </label>
              </div>
            </details>

            <details
              class="rounded-xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900/60"
            >
              <summary
                class="cursor-pointer text-xs font-semibold text-slate-700 dark:text-slate-300"
              >
                Issuance References
              </summary>
              <div class="mt-3 grid grid-cols-1 gap-3 lg:grid-cols-3">
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Flow Name
                  <input
                    v-model="metadataFlowType"
                    type="text"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    data-testid="cockpit-quick-generate-metadata-flow-type"
                    :disabled="processing"
                  />
                </label>
                <label
                  class="grid min-w-0 gap-1 text-xs font-medium text-slate-700 dark:text-slate-300"
                >
                  Issuer Reference
                  <input
                    v-model="metadataIssuerId"
                    type="text"
                    class="w-full min-w-0 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-950 shadow-sm dark:border-slate-800 dark:bg-slate-900 dark:text-slate-50"
                    :disabled="processing"
                  />
                </label>
              </div>
            </details>
          </div>
        </details>
      </div>
    </details>

    <section
      v-if="selectedUnavailableCapabilities.length > 0"
      class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-950 dark:border-amber-900/70 dark:bg-amber-950/30 dark:text-amber-100"
      data-testid="cockpit-quick-generate-capability-warning"
    >
      <p class="font-semibold">This design needs unavailable services</p>
      <ul class="mt-2 space-y-1">
        <li
          v-for="capability in selectedUnavailableCapabilities"
          :key="capability.key"
        >
          {{ capability.label }} — {{ capability.reason }} Remove it before
          issuing.
        </li>
      </ul>
    </section>

    <details
      v-if="showEngineeringPreview"
      class="mt-5 rounded-2xl border border-slate-800 bg-slate-950 p-4 text-xs text-slate-300 shadow-sm"
      data-testid="cockpit-quick-generate-engineering-preview"
    >
      <summary class="cursor-pointer text-sm font-semibold text-slate-100">
        Engineering Preview
      </summary>
      <p class="mt-2 text-xs leading-5 text-slate-400">
        Current Pay Code issuance request, including the full values you entered.
      </p>
      <div class="mt-3 flex flex-wrap items-center gap-2">
        <button
          type="button"
          class="rounded-lg border border-slate-600 px-3 py-2 font-semibold text-slate-100 hover:bg-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-400"
          data-testid="engineering-preview-copy"
          @click="copyEngineeringPreview"
        >Copy JSON</button>
        <button
          type="button"
          class="rounded-lg border border-slate-600 px-3 py-2 font-semibold text-slate-100 hover:bg-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-400"
          data-testid="engineering-preview-download"
          @click="downloadEngineeringPreview"
        >Download JSON</button>
        <span role="status" aria-live="polite">{{ engineeringPreviewExportMessage }}</span>
      </div>
      <pre
        class="mt-3 max-h-96 overflow-auto rounded-xl border border-slate-800 bg-slate-950 p-3 text-[11px] leading-5 text-slate-200"
        data-testid="cockpit-quick-generate-engineering-preview-json"
        >{{ engineeringPreviewJson }}</pre
      >
    </details>

    <p class="mt-3 text-xs leading-5 text-slate-600 dark:text-slate-300">
      {{ lastMessage }}
    </p>

    <section
      v-if="submissionErrors.length > 0"
      class="mt-3 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs text-rose-900 dark:border-rose-900/70 dark:bg-rose-950/30 dark:text-rose-100"
      data-testid="cockpit-quick-generate-submission-errors"
    >
      <p class="font-semibold">{{ submissionErrorHeading }}</p>
      <div v-if="submissionReference" class="mt-2" data-testid="issuance-diagnostic-reference">
        <span>Reference: {{ submissionReference }}</span>
        <button type="button" class="ml-2 underline" @click="copyDiagnosticReference">{{ diagnosticCopied ? 'Copied' : 'Copy reference' }}</button>
        <p v-if="diagnosticReportState === 'saved'">Diagnostic report saved.</p>
        <p v-else-if="diagnosticReportState === 'saving'">Saving diagnostic report…</p>
        <p v-else-if="diagnosticReportState === 'unavailable'">The diagnostic report could not be saved. Keep this reference for support.</p>
      </div>
      <ul class="mt-2 space-y-1">
        <li
          v-for="error in submissionErrors"
          :key="`${error.field}:${error.message}`"
          class="leading-5"
          data-testid="cockpit-quick-generate-submission-error"
        >
          <button v-if="error.path" type="button" class="font-semibold underline" @click="focusIssuanceField(error.path)">{{ error.field }}:</button>
          <span v-else class="font-semibold">{{ error.field }}:</span>
          {{ error.message }}
        </li>
      </ul>
    </section>

    <div
      v-if="lastResponse"
      class="mt-4 rounded-2xl border border-emerald-200 bg-white p-4 text-xs text-slate-700 shadow-sm dark:border-emerald-900 dark:bg-slate-950 dark:text-slate-300"
      data-testid="cockpit-quick-generate-result-panel"
    >
      <section
        class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 dark:border-emerald-900/70 dark:bg-emerald-950/30"
        data-testid="cockpit-quick-generate-productized-result-card"
      >
        <div
          class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between"
        >
          <div>
            <p
              class="text-xs font-semibold uppercase tracking-[0.22em] text-emerald-700 dark:text-emerald-300"
            >
              {{ generationStatusLabel }}
            </p>
            <h3
              class="mt-2 text-2xl font-semibold tracking-tight text-emerald-950 dark:text-emerald-50"
            >
              Pay Code issued
            </h3>
            <p
              class="mt-2 max-w-2xl text-sm leading-6 text-emerald-800 dark:text-emerald-200"
            >
              <template v-if="isAccountFundingResult">
                This Pay Code is reserved for Account Funding. Claiming it adds
                the whole amount to one authenticated Account without a provider
                payout.
              </template>
              <template v-else>
                Generated through the existing x-change issuance handoff.
                Cockpit presents the result, claim URL, preflight summaries, and
                activity status without sending feedback or executing the claim
                from this UI.
              </template>
            </p>
          </div>
          <span
            class="w-fit rounded-full bg-white px-3 py-1 text-xs font-semibold text-emerald-700 ring-1 ring-emerald-200 dark:bg-emerald-950 dark:text-emerald-200 dark:ring-emerald-800"
          >
            {{ resultCode ?? "issued" }}
          </span>
        </div>

        <dl class="mt-4 grid gap-3 md:grid-cols-2 xl:grid-cols-5">
          <div
            v-for="item in generationSummary"
            :key="item.label"
            class="rounded-xl border border-emerald-200 bg-white/80 p-3 dark:border-emerald-900/70 dark:bg-slate-950/60"
          >
            <dt
              class="text-[11px] font-semibold uppercase tracking-[0.18em] text-emerald-700 dark:text-emerald-300"
            >
              {{ item.label }}
            </dt>
            <dd
              class="mt-1 break-words font-semibold text-emerald-950 dark:text-emerald-50"
            >
              {{ item.value }}
            </dd>
            <p
              class="mt-2 text-[11px] leading-4 text-emerald-800 dark:text-emerald-200"
            >
              {{ item.detail }}
            </p>
          </div>
        </dl>

        <div
          class="mt-4 flex flex-col gap-3 rounded-xl border border-emerald-200 bg-white/80 p-3 lg:flex-row lg:items-center lg:justify-between dark:border-emerald-900/70 dark:bg-slate-950/60"
          data-testid="cockpit-quick-generate-primary-next-actions"
        >
          <div class="min-w-0">
            <p
              class="text-[11px] font-semibold uppercase tracking-[0.18em] text-emerald-700 dark:text-emerald-300"
            >
              Primary next step
            </p>
            <p
              class="mt-1 text-sm font-semibold text-emerald-950 dark:text-emerald-50"
            >
              {{
                isAccountFundingResult
                  ? "Copy the Pay Code or open Account Funding"
                  : "Copy or inspect the beneficiary claim URL"
              }}
            </p>
            <p
              v-if="!isAccountFundingResult && beneficiaryClaimUrl"
              class="mt-1 break-all font-mono text-[11px] text-emerald-800 dark:text-emerald-200"
            >
              {{ beneficiaryClaimUrl }}
            </p>
            <p
              v-if="
                !isAccountFundingResult &&
                (beneficiaryClaimUrl || beneficiaryRedeemPath)
              "
              class="mt-2 inline-flex rounded-full bg-emerald-100 px-2 py-1 text-[11px] font-semibold text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-200"
              data-testid="cockpit-quick-generate-primary-claim-route-source"
            >
              {{ beneficiaryClaimRouteLabel }}
            </p>
            <p
              v-else-if="!isAccountFundingResult"
              class="mt-1 text-[11px] leading-4 text-emerald-800 dark:text-emerald-200"
            >
              No beneficiary URL was returned. Use the generated Pay Code detail
              for inspection.
            </p>
          </div>

          <div class="flex flex-wrap gap-2">
            <CockpitManualCopyButton
              v-if="isAccountFundingResult && resultCode !== null"
              :value="resultCode"
              label="Copy Pay Code"
              data-testid="cockpit-quick-generate-copy-funding-pay-code"
            />
            <a
              v-if="isAccountFundingResult && fundingWorkspaceUrl !== null"
              :href="fundingWorkspaceUrl"
              class="rounded-lg bg-cyan-700 px-3 py-2 text-xs font-semibold text-white shadow-sm transition hover:bg-cyan-800 dark:bg-cyan-500 dark:text-cyan-950 dark:hover:bg-cyan-400"
              data-testid="cockpit-quick-generate-open-account-funding"
            >
              Open Account Funding
            </a>
            <CockpitManualCopyButton
              v-if="!isAccountFundingResult && beneficiaryClaimUrl"
              :value="beneficiaryClaimUrl"
              label="Copy claim URL"
              data-testid="cockpit-quick-generate-primary-copy-control"
            />
            <a
              v-if="!isAccountFundingResult && beneficiaryClaimUrl"
              :href="beneficiaryClaimUrl"
              target="_blank"
              rel="noopener noreferrer"
              class="rounded-lg bg-emerald-700 px-3 py-2 text-xs font-semibold text-white shadow-sm transition hover:bg-emerald-800 dark:bg-emerald-500 dark:text-emerald-950 dark:hover:bg-emerald-400"
              data-testid="cockpit-quick-generate-primary-claim-link"
            >
              Open claim URL
            </a>
            <a
              v-if="cockpitDetailUrl"
              :href="cockpitDetailUrl"
              class="rounded-lg border border-emerald-300 bg-white px-3 py-2 text-xs font-semibold text-emerald-800 transition hover:border-emerald-500 hover:text-emerald-950 dark:border-emerald-800 dark:bg-slate-950 dark:text-emerald-200"
              data-testid="cockpit-quick-generate-primary-detail-link"
            >
              Inspect Pay Code
            </a>
          </div>
        </div>

        <div
          v-if="pricingPreflight || fundingPreflight"
          class="mt-4 grid gap-3 lg:grid-cols-2"
          data-testid="cockpit-quick-generate-primary-financial-readiness"
        >
          <section
            v-if="pricingPreflight"
            class="rounded-xl border border-emerald-200 bg-white/80 p-3 dark:border-emerald-900/70 dark:bg-slate-950/60"
          >
            <div class="flex items-start justify-between gap-3">
              <div>
                <p
                  class="text-[11px] font-semibold uppercase tracking-[0.18em] text-emerald-700 dark:text-emerald-300"
                >
                  Pricing summary
                </p>
                <p
                  class="mt-1 text-xl font-semibold text-emerald-950 dark:text-emerald-50"
                >
                  {{ displayValue(pricingPreflight.currency, "PHP") }}
                  {{ displayValue(pricingPreflight.total, "0") }}
                </p>
              </div>
              <span
                class="rounded-full bg-emerald-100 px-2 py-1 text-[11px] font-semibold text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-200"
              >
                {{ displayValue(pricingPreflight.status) }}
              </span>
            </div>
            <p
              class="mt-2 text-[11px] leading-4 text-emerald-800 dark:text-emerald-200"
            >
              Base fee:
              {{ displayValue(pricingPreflight.base_fee, "0") }} · Blocking:
              {{ pricingPreflight.blocking === true ? "yes" : "no" }}
            </p>
          </section>

          <section
            v-if="fundingPreflight"
            class="rounded-xl border border-emerald-200 bg-white/80 p-3 dark:border-emerald-900/70 dark:bg-slate-950/60"
          >
            <div class="flex items-start justify-between gap-3">
              <div>
                <p
                  class="text-[11px] font-semibold uppercase tracking-[0.18em] text-emerald-700 dark:text-emerald-300"
                >
                  Funding summary
                </p>
                <p
                  class="mt-1 text-xl font-semibold text-emerald-950 dark:text-emerald-50"
                >
                  {{
                    displayValue(
                      fundingPreflight.authoritative?.currency,
                      "PHP",
                    )
                  }}
                  {{
                    displayValue(
                      fundingPreflight.authoritative?.balance,
                      "not available",
                    )
                  }}
                </p>
              </div>
              <span
                class="rounded-full bg-emerald-100 px-2 py-1 text-[11px] font-semibold text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-200"
              >
                {{ displayValue(fundingPreflight.status) }}
              </span>
            </div>
            <p
              class="mt-2 text-[11px] leading-4 text-emerald-800 dark:text-emerald-200"
            >
              Authority:
              {{ displayValue(fundingPreflight.authority) }} · Sync:
              {{ displayValue(fundingPreflight.sync_status) }}
            </p>
          </section>
        </div>

        <div
          v-if="activityRuntime"
          class="mt-4 rounded-xl border border-emerald-200 bg-white/80 p-3 dark:border-emerald-900/70 dark:bg-slate-950/60"
          data-testid="cockpit-quick-generate-primary-handoff-status"
        >
          <div
            class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between"
          >
            <div>
              <p
                class="text-[11px] font-semibold uppercase tracking-[0.18em] text-emerald-700 dark:text-emerald-300"
              >
                Downstream handoff status
              </p>
              <p
                class="mt-1 text-sm font-semibold text-emerald-950 dark:text-emerald-50"
              >
                Activity:
                {{ displayValue(activityRuntime.status) }}
              </p>
            </div>
            <span
              class="w-fit rounded-full bg-emerald-100 px-2 py-1 text-[11px] font-semibold text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-200"
            >
              {{
                activityRuntime.presentation_only === true
                  ? "presentation-only"
                  : "runtime"
              }}
            </span>
          </div>

          <dl class="mt-3 grid gap-2 md:grid-cols-3">
            <div
              v-for="handoff in downstreamHandoffSummary"
              :key="handoff.label"
              class="rounded-lg border border-emerald-100 bg-emerald-50/70 p-2 dark:border-emerald-900/70 dark:bg-emerald-950/30"
            >
              <dt
                class="text-[11px] font-semibold text-emerald-700 dark:text-emerald-300"
              >
                {{ handoff.label }}
              </dt>
              <dd
                class="mt-1 font-semibold text-emerald-950 dark:text-emerald-50"
              >
                {{ handoff.status }}
              </dd>
              <p
                class="mt-1 text-[11px] leading-4 text-emerald-800 dark:text-emerald-200"
              >
                {{ handoff.detail }}
              </p>
            </div>
          </dl>
        </div>
      </section>

      <details
        class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900"
        data-testid="cockpit-quick-generate-supporting-result-details"
      >
        <summary
          class="cursor-pointer text-sm font-semibold text-slate-900 dark:text-slate-100"
        >
          Supporting result details
        </summary>
        <p class="mt-2 text-xs leading-5 text-slate-500 dark:text-slate-400">
          Additional generated Pay Code links, campaign return navigation,
          runtime metadata, and preflight details remain available for
          inspection. The primary card above is the operator workflow surface.
        </p>

        <div class="mt-3 flex flex-wrap gap-2">
          <a
            v-if="cockpitDetailUrl"
            :href="cockpitDetailUrl"
            class="rounded-lg bg-slate-950 px-3 py-2 font-semibold text-white dark:bg-slate-100 dark:text-slate-950"
            data-testid="cockpit-quick-generate-result-link"
          >
            Open Cockpit detail
          </a>
          <button
            type="button"
            class="rounded-lg border border-slate-200 px-3 py-2 font-semibold text-slate-700 disabled:cursor-not-allowed disabled:opacity-60 dark:border-slate-800 dark:text-slate-200"
            data-testid="cockpit-quick-generate-refresh-button"
            :disabled="!canRefreshReadModel"
            @click="refreshReadModel"
          >
            Refresh read model
          </button>
        </div>
        <p class="mt-3 leading-5 text-slate-500 dark:text-slate-400">
          No automatic redirect is performed. The operator chooses whether to
          refresh Cockpit data, open the generated Pay Code detail, or copy the
          beneficiary URL for an approved external distribution workflow.
        </p>

        <section
          v-if="beneficiaryClaimUrl || beneficiaryRedeemPath"
          class="mt-4 rounded-lg border border-emerald-200 bg-emerald-50 p-3 dark:border-emerald-900/70 dark:bg-emerald-950/30"
          data-testid="cockpit-quick-generate-beneficiary-url-panel"
        >
          <div class="flex items-start justify-between gap-3">
            <div>
              <p class="font-semibold text-emerald-950 dark:text-emerald-50">
                Beneficiary Pay Code URL
              </p>
              <p
                class="mt-1 text-[11px] leading-4 text-emerald-800 dark:text-emerald-200"
              >
                Operator-safe full URL from the existing issuance result.
                Showing this link does not send SMS, email, webhook, or campaign
                delivery.
              </p>
            </div>
            <span
              class="rounded-full bg-white px-2 py-1 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-200 dark:bg-emerald-950 dark:text-emerald-200 dark:ring-emerald-800"
            >
              read-only
            </span>
          </div>
          <dl class="mt-3 grid gap-2">
            <div v-if="beneficiaryClaimUrl">
              <dt
                class="text-[11px] font-medium uppercase tracking-[0.18em] text-emerald-700/80 dark:text-emerald-200/80"
              >
                Full URL
              </dt>
              <dd
                class="mt-1 break-all font-mono text-[12px] font-semibold text-emerald-950 dark:text-emerald-50"
              >
                <a
                  :href="beneficiaryClaimUrl"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="underline decoration-emerald-400 underline-offset-4"
                  data-testid="cockpit-quick-generate-beneficiary-url-link"
                >
                  {{ beneficiaryClaimUrl }}
                </a>
              </dd>
            </div>
            <div v-if="beneficiaryRedeemPath">
              <dt
                class="text-[11px] font-medium uppercase tracking-[0.18em] text-emerald-700/80 dark:text-emerald-200/80"
              >
                Path
              </dt>
              <dd
                class="mt-1 break-all font-mono text-[12px] font-semibold text-emerald-950 dark:text-emerald-50"
              >
                {{ beneficiaryRedeemPath }}
              </dd>
            </div>
          </dl>
          <div class="mt-3">
            <CockpitManualCopyButton
              :value="beneficiaryClaimUrl"
              label="Copy beneficiary URL"
            />
          </div>
        </section>

        <section
          v-if="campaignAttributionAvailable"
          class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 dark:border-amber-900/70 dark:bg-amber-950/30"
          data-testid="cockpit-quick-generate-campaign-attribution-panel"
        >
          <div class="flex items-start justify-between gap-3">
            <div>
              <p class="font-semibold text-amber-950 dark:text-amber-50">
                Campaign attribution
              </p>
              <p
                class="mt-1 text-[11px] leading-4 text-amber-800 dark:text-amber-200"
              >
                This result keeps campaign context for read-only navigation
                only. Campaign state is not mutated here.
              </p>
            </div>
            <span
              class="rounded-full bg-white px-2 py-1 text-[11px] font-semibold text-amber-700 ring-1 ring-amber-200 dark:bg-amber-950 dark:text-amber-200 dark:ring-amber-800"
            >
              read-only
            </span>
          </div>
          <dl class="mt-3 grid gap-2 sm:grid-cols-2">
            <div>
              <dt class="text-amber-700/80 dark:text-amber-200/80">
                Planning key
              </dt>
              <dd class="font-semibold text-amber-950 dark:text-amber-50">
                {{ displayValue(campaignAttribution?.planning_key) }}
              </dd>
            </div>
            <div>
              <dt class="text-amber-700/80 dark:text-amber-200/80">
                Execution
              </dt>
              <dd class="font-semibold text-amber-950 dark:text-amber-50">
                {{ displayValue(campaignAttribution?.execution_id) }}
              </dd>
            </div>
            <div>
              <dt class="text-amber-700/80 dark:text-amber-200/80">Campaign</dt>
              <dd class="font-semibold text-amber-950 dark:text-amber-50">
                {{ displayValue(campaignAttribution?.campaign_id) }}
              </dd>
            </div>
            <div>
              <dt class="text-amber-700/80 dark:text-amber-200/80">
                Generated Pay Code
              </dt>
              <dd class="font-semibold text-amber-950 dark:text-amber-50">
                {{ displayValue(campaignAttribution?.generated_code) }}
              </dd>
            </div>
            <div>
              <dt class="text-amber-700/80 dark:text-amber-200/80">
                Recipient
              </dt>
              <dd class="font-semibold text-amber-950 dark:text-amber-50">
                {{ displayValue(campaignAttribution?.recipient_id) }}
              </dd>
            </div>
            <div>
              <dt class="text-amber-700/80 dark:text-amber-200/80">
                Recipient reference
              </dt>
              <dd class="font-semibold text-amber-950 dark:text-amber-50">
                {{ displayValue(campaignAttribution?.recipient_reference) }}
              </dd>
            </div>
            <div>
              <dt class="text-amber-700/80 dark:text-amber-200/80">Template</dt>
              <dd class="font-semibold text-amber-950 dark:text-amber-50">
                {{ displayValue(campaignAttribution?.template_key) }}
              </dd>
            </div>
            <div>
              <dt class="text-amber-700/80 dark:text-amber-200/80">Amount</dt>
              <dd class="font-semibold text-amber-950 dark:text-amber-50">
                {{ displayValue(campaignAttribution?.currency) }}
                {{ displayValue(campaignAttribution?.amount) }}
              </dd>
            </div>
          </dl>
        </section>

        <section
          v-if="campaignReturnNavigationItems.length > 0"
          class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 dark:border-amber-900/70 dark:bg-amber-950/30"
          data-testid="cockpit-quick-generate-campaign-return-navigation-panel"
        >
          <div class="flex items-start justify-between gap-3">
            <div>
              <p class="font-semibold text-amber-950 dark:text-amber-50">
                Campaign return navigation
              </p>
              <p
                class="mt-1 text-[11px] leading-4 text-amber-800 dark:text-amber-200"
              >
                Return to campaign-filtered Cockpit views after generation.
                These links are read-only and do not update campaign state.
              </p>
            </div>
            <span
              class="rounded-full bg-white px-2 py-1 text-[11px] font-semibold text-amber-700 ring-1 ring-amber-200 dark:bg-amber-950 dark:text-amber-200 dark:ring-amber-800"
            >
              Read-only
            </span>
          </div>

          <div class="mt-3 grid gap-2 sm:grid-cols-2">
            <a
              v-for="item in campaignReturnNavigationItems"
              :key="String(item.key ?? item.label ?? 'campaign-return')"
              :href="item.enabled === true && item.href ? item.href : undefined"
              class="rounded-lg border border-amber-200 bg-white px-3 py-3 font-semibold text-amber-900 transition hover:border-amber-300 hover:bg-amber-100 aria-disabled:cursor-not-allowed aria-disabled:opacity-60 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100 dark:hover:bg-amber-900/40"
              :aria-disabled="
                item.enabled === true && item.href ? undefined : 'true'
              "
              :data-testid="`cockpit-quick-generate-campaign-return-link-${item.key}`"
            >
              <span class="block">{{ item.label }}</span>
              <span
                class="mt-1 block text-[11px] font-medium text-amber-700 dark:text-amber-200"
              >
                Campaign context preserved · {{ item.status }}
              </span>
            </a>
          </div>
        </section>

        <section
          v-if="postIssuanceNavigationItems.length > 0"
          class="mt-4 rounded-lg border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900"
          data-testid="cockpit-quick-generate-post-issuance-navigation-panel"
        >
          <div class="flex items-start justify-between gap-3">
            <div>
              <p class="font-semibold text-slate-950 dark:text-slate-50">
                Post-issuance handoff
              </p>
              <p
                class="mt-1 text-[11px] leading-4 text-slate-500 dark:text-slate-400"
              >
                Read-only destinations for the generated Pay Code. Automatic
                redirect:
                {{
                  postIssuanceNavigation?.auto_redirect === true
                    ? "enabled"
                    : "disabled"
                }}.
              </p>
            </div>
            <span
              class="rounded-full bg-white px-2 py-1 text-[11px] font-semibold text-slate-600 ring-1 ring-slate-200 dark:bg-slate-950 dark:text-slate-300 dark:ring-slate-800"
            >
              {{ displayValue(postIssuanceNavigation?.status) }}
            </span>
          </div>

          <div class="mt-3 grid gap-2">
            <a
              v-for="item in postIssuanceNavigationItems"
              :key="String(item.key ?? item.label ?? 'post-issuance')"
              :href="item.enabled === true && item.href ? item.href : undefined"
              class="rounded-lg border border-slate-200 bg-white px-3 py-2 font-semibold text-slate-700 transition hover:border-emerald-300 hover:text-emerald-700 aria-disabled:cursor-not-allowed aria-disabled:opacity-60 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-200 dark:hover:border-emerald-900 dark:hover:text-emerald-300"
              :aria-disabled="
                item.enabled === true && item.href ? undefined : 'true'
              "
              :data-testid="`cockpit-quick-generate-post-issuance-link-${item.key}`"
            >
              {{ item.label }}
              <span
                class="ml-2 text-[11px] font-medium text-slate-500 dark:text-slate-400"
              >
                {{ item.status }} ·
                {{ item.read_only === true ? "read-only" : "mutation" }}
              </span>
            </a>
          </div>
        </section>

        <div
          v-if="draftRuntime || activityRuntime"
          class="mt-4 grid gap-3 md:grid-cols-2"
          data-testid="cockpit-quick-generate-runtime-metadata-panel"
        >
          <section
            v-if="draftRuntime"
            class="rounded-lg border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900"
            data-testid="cockpit-quick-generate-draft-runtime-card"
          >
            <div class="flex items-center justify-between gap-3">
              <p class="font-semibold text-slate-950 dark:text-slate-50">
                Draft runtime
              </p>
              <span
                class="rounded-full bg-white px-2 py-1 text-[11px] font-semibold text-slate-600 ring-1 ring-slate-200 dark:bg-slate-950 dark:text-slate-300 dark:ring-slate-800"
              >
                {{ displayValue(draftRuntime.status) }}
              </span>
            </div>
            <dl class="mt-3 grid gap-2">
              <div class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">Factory</dt>
                <dd class="font-medium text-slate-700 dark:text-slate-200">
                  {{ displayValue(draftRuntime.factory) }}
                </dd>
              </div>
              <div class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">Compiler</dt>
                <dd class="font-medium text-slate-700 dark:text-slate-200">
                  {{ displayValue(draftRuntime.compiler) }}
                </dd>
              </div>
            </dl>
          </section>

          <section
            v-if="activityRuntime"
            class="rounded-lg border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900"
            data-testid="cockpit-quick-generate-activity-runtime-card"
          >
            <div class="flex items-center justify-between gap-3">
              <p class="font-semibold text-slate-950 dark:text-slate-50">
                Activity runtime
              </p>
              <span
                class="rounded-full bg-white px-2 py-1 text-[11px] font-semibold text-slate-600 ring-1 ring-slate-200 dark:bg-slate-950 dark:text-slate-300 dark:ring-slate-800"
              >
                {{ displayValue(activityRuntime.status) }}
              </span>
            </div>
            <dl class="mt-3 grid gap-2">
              <div class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">Schema</dt>
                <dd class="font-medium text-slate-700 dark:text-slate-200">
                  {{ displayValue(activityRuntime.schema) }}
                </dd>
              </div>
              <div class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">
                  Presentation only
                </dt>
                <dd class="font-medium text-slate-700 dark:text-slate-200">
                  {{
                    activityRuntime.presentation_only === true ? "yes" : "no"
                  }}
                </dd>
              </div>
            </dl>
          </section>
        </div>

        <div
          v-if="pricingPreflight || fundingPreflight"
          class="mt-4 grid gap-3 md:grid-cols-2"
          data-testid="cockpit-quick-generate-runtime-preflight-panel"
        >
          <section
            v-if="pricingPreflight"
            class="rounded-lg border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900"
            data-testid="cockpit-quick-generate-pricing-preflight-card"
          >
            <div class="flex items-center justify-between gap-3">
              <p class="font-semibold text-slate-950 dark:text-slate-50">
                Pricing preflight
              </p>
              <span
                class="rounded-full bg-white px-2 py-1 text-[11px] font-semibold text-slate-600 ring-1 ring-slate-200 dark:bg-slate-950 dark:text-slate-300 dark:ring-slate-800"
              >
                {{ displayValue(pricingPreflight.status) }}
              </span>
            </div>
            <dl class="mt-3 grid gap-2">
              <div class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">Total</dt>
                <dd class="font-semibold text-slate-900 dark:text-slate-100">
                  {{ displayValue(pricingPreflight.currency, "PHP") }}
                  {{ displayValue(pricingPreflight.total, "0") }}
                </dd>
              </div>
              <div class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">Base fee</dt>
                <dd class="font-medium text-slate-700 dark:text-slate-200">
                  {{ displayValue(pricingPreflight.base_fee, "0") }}
                </dd>
              </div>
              <div class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">Blocking</dt>
                <dd class="font-medium text-slate-700 dark:text-slate-200">
                  {{ pricingPreflight.blocking === true ? "yes" : "no" }}
                </dd>
              </div>
            </dl>
          </section>

          <section
            v-if="fundingPreflight"
            class="rounded-lg border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900"
            data-testid="cockpit-quick-generate-funding-preflight-card"
          >
            <div class="flex items-center justify-between gap-3">
              <p class="font-semibold text-slate-950 dark:text-slate-50">
                Funding preflight
              </p>
              <span
                class="rounded-full bg-white px-2 py-1 text-[11px] font-semibold text-slate-600 ring-1 ring-slate-200 dark:bg-slate-950 dark:text-slate-300 dark:ring-slate-800"
              >
                {{ displayValue(fundingPreflight.status) }}
              </span>
            </div>
            <dl class="mt-3 grid gap-2">
              <div class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">Authority</dt>
                <dd class="font-semibold text-slate-900 dark:text-slate-100">
                  {{ displayValue(fundingPreflight.authority) }}
                </dd>
              </div>
              <div class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">
                  Available Funds
                </dt>
                <dd class="font-medium text-slate-700 dark:text-slate-200">
                  {{
                    displayValue(
                      fundingPreflight.authoritative?.currency,
                      "PHP",
                    )
                  }}
                  {{
                    displayValue(
                      fundingPreflight.authoritative?.balance,
                      "not available",
                    )
                  }}
                </dd>
              </div>
              <div class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">Sync</dt>
                <dd class="font-medium text-slate-700 dark:text-slate-200">
                  {{ displayValue(fundingPreflight.sync_status) }}
                </dd>
              </div>
            </dl>
          </section>
        </div>
      </details>
    </div>
    <Dialog v-model:open="riderEditorOpen">
      <DialogContent class="flex h-[100dvh] max-h-[100dvh] w-full max-w-none flex-col overflow-hidden rounded-none sm:h-[min(42rem,90dvh)] sm:max-h-[90dvh] sm:max-w-3xl sm:rounded-lg" :show-close-button="false">
        <DialogTitle>Rider</DialogTitle>
        <DialogDescription>Customize the message, destination and introduction for this Pay Code.</DialogDescription>
        <div class="min-h-0 flex-1 overflow-y-auto">
          <CockpitRiderEditor ref="riderEditorElement" :url-error="riderLinkError" @url-observed="riderEditorObservedUrl = $event" v-model:message="purpose" v-model:message-format="riderMessageFormat" v-model:url="riderUrl" v-model:redirect-timeout="riderRedirectTimeout" v-model:splash="riderSplash" v-model:splash-format="riderSplashFormat" v-model:splash-timeout="riderSplashTimeout" v-model:splash-headline="riderSplashHeadline" v-model:splash-cta-text="riderSplashCtaText" :disabled="processing" :url-preview-document="riderUrlPreviewDocument" :splash-preview-document="riderSplashPreviewDocument" :url-preview-message="riderUrlArtworkMessage ?? undefined" :url-preview-loading="riderUrlArtworkResolving" />
        </div>
        <button type="button" class="shrink-0 rounded-lg bg-slate-900 px-4 py-3 text-sm font-semibold text-white dark:bg-slate-100 dark:text-slate-900" @click="riderEditorOpen = false">Done</button>
      </DialogContent>
    </Dialog>
    <Dialog v-model:open="valueFlowEditorOpen">
      <DialogContent class="flex max-h-[90dvh] w-full max-w-xl flex-col overflow-hidden" :show-close-button="false">
        <DialogTitle>Value Flow</DialogTitle>
        <DialogDescription>Choose where collected value should go.</DialogDescription>
        <div class="min-h-0 overflow-y-auto">
          <ValueFlowDestination v-model="valueFlowDestination" :stored-value="reusableBalance" :disabled="processing" />
        </div>
        <button type="button" class="shrink-0 rounded-lg bg-slate-900 px-4 py-3 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50 dark:bg-slate-100 dark:text-slate-900" :disabled="!valueFlowValid" data-testid="value-flow-editor-done" @click="valueFlowEditorOpen = false">Done</button>
      </DialogContent>
    </Dialog>
    <Dialog v-model:open="feeBearerEditorOpen">
      <DialogContent class="flex max-h-[90dvh] w-full max-w-xl flex-col overflow-hidden" :show-close-button="false">
        <DialogTitle>Service Fee</DialogTitle>
        <DialogDescription>Choose who pays the service fee.</DialogDescription>
        <fieldset class="grid gap-3 py-2">
          <legend class="sr-only">Who pays the service fee?</legend>
          <label class="flex min-h-11 items-center gap-3 rounded-xl border border-slate-200 px-3 text-sm dark:border-slate-700"><input v-model="feeBearer" type="radio" value="issuer" :disabled="processing" data-testid="fee-bearer-issuer" />{{ issuerFeeLabel }}</label>
          <label class="flex min-h-11 items-center gap-3 rounded-xl border border-slate-200 px-3 text-sm dark:border-slate-700"><input v-model="feeBearer" type="radio" value="payer" :disabled="processing" data-testid="fee-bearer-payer" />{{ payerFeeLabel }}</label>
        </fieldset>
        <button type="button" class="shrink-0 rounded-lg bg-slate-900 px-4 py-3 text-sm font-semibold text-white dark:bg-slate-100 dark:text-slate-900" data-testid="fee-bearer-editor-done" @click="feeBearerEditorOpen = false">Done</button>
      </DialogContent>
    </Dialog>
    <Dialog v-model:open="payerDocumentsEditorOpen">
      <DialogContent class="flex max-h-[90dvh] w-full max-w-xl flex-col overflow-hidden" :show-close-button="false">
        <DialogTitle>Payment Details</DialogTitle>
        <DialogDescription>Describe the payment and optionally share documents with the payer.</DialogDescription>
        <div class="grid min-h-0 content-start gap-4 overflow-y-auto">
        <fieldset class="grid gap-3" data-testid="issuer-payment-details">
          <legend class="sr-only">Payment details for the payer</legend>
          <label class="grid gap-1 text-sm">What is this payment for?<textarea v-model="paymentDescription" maxlength="2000" class="min-h-20 rounded-xl border border-slate-200 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900" /></label>
          <label class="grid gap-1 text-sm">Reference (optional)<input v-model="paymentReference" maxlength="255" class="min-h-12 rounded-xl border border-slate-200 bg-white px-3 dark:border-slate-700 dark:bg-slate-900" /></label>
          <div v-for="(field, index) in paymentFields" :key="index" class="grid gap-2 sm:grid-cols-2">
            <input v-model="field.label" placeholder="Label" aria-label="Detail label" maxlength="100" class="min-h-12 rounded-xl border border-slate-200 bg-white px-3 dark:border-slate-700 dark:bg-slate-900" />
            <input v-model="field.value" placeholder="Value" aria-label="Detail value" maxlength="1000" class="min-h-12 rounded-xl border border-slate-200 bg-white px-3 dark:border-slate-700 dark:bg-slate-900" />
            <button type="button" class="w-fit text-xs underline" @click="paymentFields.splice(index, 1)">Remove detail</button>
          </div>
          <button v-if="paymentFields.length < 20" type="button" class="w-fit text-xs underline" @click="paymentFields.push({ label: '', value: '' })">Add detail</button>
        </fieldset>
        <div v-if="!publicMode && invoiceDraftUrl" class="grid gap-3 text-sm" data-testid="issuer-invoice-upload">
          <span class="font-medium">Documents for the payer <span class="font-normal text-slate-500 dark:text-slate-400">(optional)</span></span>
          <label class="inline-flex min-h-11 w-fit cursor-pointer items-center justify-center gap-2 rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-800 shadow-sm transition hover:border-emerald-500 hover:text-emerald-700 focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-emerald-600 has-[:disabled]:cursor-not-allowed has-[:disabled]:opacity-50 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100 dark:hover:border-emerald-400">
            <FilePlus2 class="size-4" aria-hidden="true" />
            <span>{{ invoiceUploading ? 'Uploading…' : 'Upload document' }}</span>
            <input type="file" multiple class="sr-only" :accept="philhealthSettlement ? '.pdf,.jpg,.jpeg,.png' : '.pdf,.doc,.docx,.xls,.xlsx,.csv,.jpg,.jpeg,.png'" :disabled="processing || invoiceUploading || invoiceUploads.length >= 5" @change="stageInvoice" />
          </label>
          <span class="text-xs">{{ philhealthSettlement ? 'PDF, JPEG, or PNG up to 5 MB each.' : 'Up to five files, 10 MB each.' }}</span>
          <span v-for="(item, index) in invoiceUploads" :key="item.documentId" class="flex gap-2 text-xs">{{ item.name }} <button type="button" class="underline" @click.prevent="invoiceUploads.splice(index, 1)">Remove</button></span>
          <span v-if="invoiceError" role="alert" class="text-xs text-rose-600">{{ invoiceError }}</span>
        </div>
        </div>
        <button type="button" class="shrink-0 rounded-lg bg-slate-900 px-4 py-3 text-sm font-semibold text-white dark:bg-slate-100 dark:text-slate-900" data-testid="payer-documents-editor-done" @click="payerDocumentsEditorOpen = false">Done</button>
      </DialogContent>
    </Dialog>
    <Dialog v-model:open="documentEditorOpen">
      <DialogContent class="h-[100dvh] max-h-[100dvh] w-full max-w-none overflow-y-auto rounded-none sm:h-auto sm:max-h-[90dvh] sm:max-w-xl sm:rounded-lg" :show-close-button="false">
        <DialogTitle>Documents from the recipient</DialogTitle>
        <DialogDescription>Choose the documents and formats the recipient can provide.</DialogDescription>
        <CockpitDocumentEditor title="Document requirements" mode="requirements" :documents="claimDocuments" :formats="claimDocumentFormats" :valid="claimDocumentsValid" :disabled="processing" @update:documents="claimDocuments = $event" @add="addClaimDocument" />
        <button type="button" class="rounded-lg bg-slate-900 px-4 py-3 text-sm font-semibold text-white dark:bg-slate-100 dark:text-slate-900" @click="documentEditorOpen = false">Done</button>
      </DialogContent>
    </Dialog>
  </form>
</template>
if (instructionBuilder !== null) { instructionBuilder.open = true; }
