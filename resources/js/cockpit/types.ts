import type { XRayClaimPreviewResult } from "../components/x-change/xrayClaimPreviewViewModel";

export type CockpitNavigationGroup = "primary" | "secondary";

export type CockpitNavigationItem = {
  key: string;
  label: string;
  href: string;
  group: CockpitNavigationGroup;
  badge?: string;
  description?: string;
  enabled?: boolean;
  disabledLabel?: string;
  disabledReason?: string;
};

export type CockpitBalanceMetric = {
  key: string;
  label: string;
  value: string;
  helper?: string;
  tone?: "neutral" | "healthy" | "warning" | "critical";
  amount_minor?: number | null;
};

export type CockpitShellContext = {
  institution: string;
  operatingIdentity: string;
  connectivity: string;
  balances: CockpitBalanceMetric[];
};

export type CockpitDashboardMetric = {
  key: string;
  label: string;
  value: string;
  helper?: string;
  tone?: "neutral" | "healthy" | "warning" | "critical";
};

export type CockpitPipelineStage = {
  key: string;
  label: string;
  value: string;
  tone?: "neutral" | "healthy" | "warning" | "critical";
};

export type CockpitRiskSignal = {
  key: string;
  label: string;
  value: string;
  severity: "watch" | "warning" | "critical";
};

export type CockpitActivityItem = {
  id: string;
  label: string;
  description: string;
  timestamp: string;
  source: "execution" | "journal" | "action" | "feedback" | "system";
  projection_badge?: string;
  projection_status?: string;
  projection_detail?: string;
  code?: string;
  amount?: string;
  status?: string;
  target_label?: string;
  detail_href?: string;
  claim_summary?: CockpitPayCodeClaimSummaryReadModel;
  projection_targets?: string[];
  metadata?: Record<string, unknown>;
};

export type CockpitDashboardReadModel = {
  status: string;
  authorized?: boolean;
  metrics?: CockpitDashboardMetric[];
  pipeline?: CockpitPipelineStage[];
  risk_signals?: CockpitRiskSignal[];
  activity?: CockpitActivityItem[];
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitOperatorIssuanceActivityPresentation = {
  id?: string | null;
  code?: string | null;
  title?: string | null;
  subtitle?: string | null;
  status?: string | null;
  detail_href?: string | null;
  correlation_id?: string | null;
  handoffs?: {
    journal?: string | null;
    action?: string | null;
    feedback?: string | null;
    [key: string]: unknown;
  };
  safety?: {
    presentation_only?: boolean | null;
    writes_journal?: boolean | null;
    executes_actions?: boolean | null;
    sends_feedback?: boolean | null;
    moves_money?: boolean | null;
    owns_lifecycle_truth?: boolean | null;
    [key: string]: unknown;
  };
  metadata?: {
    journal_handoff?: {
      status?: string | null;
      journal_entry_id?: string | null;
      writes_journal?: boolean | null;
      source?: string | null;
      reason?: string | null;
      diagnostic?: {
        classification?: string | null;
        tone?: string | null;
        label?: string | null;
        description?: string | null;
        operator_action?: string | null;
        read_only?: boolean | null;
        retry_enabled?: boolean | null;
        mutation_enabled?: boolean | null;
        raw_payloads_exposed?: boolean | null;
        [key: string]: unknown;
      };
      metadata?: {
        reference_number?: string | null;
        event_type?: string | null;
        idempotency_key?: string | null;
        exception?: string | null;
        [key: string]: unknown;
      };
      [key: string]: unknown;
    };
    action_handoff?: {
      status?: string | null;
      action_hint_id?: string | null;
      action_run_id?: string | null;
      action_required?: boolean | null;
      executes_action?: boolean | null;
      source?: string | null;
      reason?: string | null;
      metadata?: {
        event_or_state?: string | null;
        actions?: Array<{
          key?: string | null;
          label?: string | null;
          run_id?: string | null;
          [key: string]: unknown;
        }>;
        composition?: Record<string, unknown>;
        safe_diagnostics?: Array<Record<string, unknown>>;
        exception?: string | null;
        [key: string]: unknown;
      };
      [key: string]: unknown;
    };
    feedback_handoff?: {
      status?: string | null;
      feedback_intent_id?: string | null;
      delivery_plan_id?: string | null;
      delivery_receipt_id?: string | null;
      feedback_required?: boolean | null;
      sends_feedback?: boolean | null;
      source?: string | null;
      reason?: string | null;
      metadata?: {
        intent_key?: string | null;
        event_type?: string | null;
        delivery_boundary?: string | null;
        planned_deliveries?: number | string | null;
        channels?: Array<string | null>;
        plan_items?: Array<{
          intent_key?: string | null;
          recipient_type?: string | null;
          recipient_id?: string | number | null;
          channel?: string | null;
          status?: string | null;
          priority?: number | string | null;
          [key: string]: unknown;
        }>;
        composition?: Record<string, unknown>;
        exception?: string | null;
        [key: string]: unknown;
      };
      [key: string]: unknown;
    };
    campaign_attribution?: {
      schema?: string | null;
      status?: string | null;
      read_only?: boolean | null;
      mutates_campaign?: boolean | null;
      planning_key?: string | null;
      execution_id?: string | null;
      campaign_id?: string | null;
      audience_id?: string | null;
      recipient_id?: string | null;
      source?: string | null;
      generated_code?: string | null;
      template_key?: string | null;
      amount?: string | number | null;
      currency?: string | null;
      recipient_reference?: string | number | null;
      purpose?: string | null;
      redactions?: Record<string, unknown>;
      [key: string]: unknown;
    };
    [key: string]: unknown;
  };
  [key: string]: unknown;
};

export type CockpitOperatorIssuanceActivityReadModel = {
  schema?: string;
  status: string;
  authorized?: boolean;
  source?: string;
  presentations?: CockpitOperatorIssuanceActivityPresentation[];
  empty_state?: {
    title?: string | null;
    description?: string | null;
    [key: string]: unknown;
  };
  search_filters?: {
    schema?: string;
    status?: string;
    read_only?: boolean;
    search?: string | null;
    statuses?: string[];
    handoff_statuses?: string[];
    available_statuses?: string[];
    available_handoff_statuses?: string[];
    safety?: Record<string, unknown>;
    [key: string]: unknown;
  };
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitCampaignReadModel = {
  schema?: string;
  status: string;
  authorized?: boolean;
  source?: string;
  surfaces?: Array<Record<string, unknown>>;
  facts?: Record<string, unknown>;
  mutation?: Record<string, unknown>;
  quick_generate_link?: CockpitCampaignQuickGenerateLink;
  recipient_quick_generate_links?: CockpitCampaignQuickGenerateLink[];
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitCampaignQuickGenerateLink = {
  schema?: string;
  status?: string;
  enabled?: boolean;
  label?: string;
  href?: string | null;
  route?: string;
  read_only?: boolean;
  mutates_campaign?: boolean;
  planning_key?: string | null;
  execution_id?: string | null;
  campaign_id?: string | null;
  audience_id?: string | null;
  recipient_id?: string | null;
  source?: string | null;
  draft?: Record<string, unknown> | null;
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitCampaignSurface = {
  key: string;
  status: string;
  enabled: boolean;
  read_only: boolean;
  reason?: string;
};

export type CockpitCampaignPanelStatus = {
  key: string;
  status: string;
};

export type CockpitCampaignActionStatus = {
  key: string;
  status: "available" | "blocked";
};

export type CockpitCampaignNavigationContext = {
  schema?: string;
  status: string;
  authorized?: boolean;
  source?: string;
  planning_key?: string | null;
  execution_id?: string | null;
  campaign_id?: string | null;
  audience_id?: string | null;
  recipient_id?: string | null;
  destination?: string;
  read_only?: boolean;
  mutation?: Record<string, unknown>;
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitActivityNavigationContext = {
  schema?: string;
  status: string;
  authorized?: boolean;
  source?: string;
  code?: string | null;
  destination?: string;
  read_only?: boolean;
  mutation?: Record<string, unknown>;
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitHeaderReadModel = {
  schema?: string;
  status?: string;
  authorized?: boolean;
  read_only?: boolean;
  operating_identity?: "Account holder" | "System Treasury";
  balances?: CockpitBalanceMetric[];
  vocabulary?: Record<string, CockpitVocabularyTerm>;
  redactions?: CockpitReadModelRedactions;
  funding_realtime?: CockpitFundingRealtime;
};

export type CockpitVocabularyTerm = {
  key: string;
  label: string;
  description: string;
  source: string;
  profile: string;
  profile_version: string;
  approved_for_public_display: boolean;
};

export type CockpitHeaderPageProps = {
  cockpit_header_read_model?: CockpitHeaderReadModel;
  cockpit_entry_notice?: CockpitEntryNotice | null;
  application_journey?: {
    key: string;
    label: string;
    kind: string;
  } | null;
};

export type CockpitEntryNotice = {
  schema: "x-change.cockpit.entry-notice.v1";
  destination: "funding" | "issuance";
  title: string;
  message: string;
  read_only: true;
};

export type CockpitFundingDestinationSummary = {
  status: string;
  display_reference?: string | null;
  managed_by?: string;
};

export type CockpitDedicatedFundingDestinationSummary = {
  configured: boolean;
  display_reference?: string | null;
  status: string;
  verification_status: string;
  verified_at?: string | null;
  last_synced_at?: string | null;
  can_activate: boolean;
  can_rotate_token: boolean;
  ownership_verification_required: boolean;
};

export type CockpitAccountProvider = {
  code: "netbank" | "paynamics_constellation";
  label: string;
  mode: "shared" | "dedicated";
  shared: CockpitFundingDestinationSummary;
  dedicated: CockpitDedicatedFundingDestinationSummary;
};

export type CockpitAccountConnectionHistory = {
  id: string;
  provider: string;
  display_reference?: string | null;
  status: string;
  verification_status: string;
  created_at?: string | null;
  disabled_at?: string | null;
};

export type CockpitAccountReadModel = {
  schema: string;
  status: string;
  account: {
    reference: string;
    currency: string;
    ledger_authority: string;
    funding_credit_policy: string;
  };
  providers: CockpitAccountProvider[];
  connection_history: CockpitAccountConnectionHistory[];
  controls: {
    shared_is_default: boolean;
    dedicated_fallback_enabled: boolean;
    pin_confirmation_required: boolean;
    manual_balance_adjustment_enabled: boolean;
    provider_webhook_settlement_required: boolean;
  };
  redactions: {
    account_numbers: string;
    wallet_ids: string;
    routing_tokens: string;
    credentials_exposed: boolean;
  };
};

export type CockpitFundingQrMerchantProfile = {
  name: string;
  city: string;
  merchant_category_code: string;
  merchant_name_template: string;
  rendered_label: string;
  maximum_label_length: number;
  uppercase: boolean;
  application_name: string;
  template_options: Array<{
    value: "{name}" | "{name} - {city}" | "{app_name} - {name}";
    label: string;
  }>;
  category_options: Array<{
    code: string;
    label: string;
  }>;
  presentation_only: false;
  controls_routing: false;
  controls_settlement: true;
};

export type CockpitDepositorAccountOverview = {
  schema: "x-change.cockpit.depositor-account.v1";
  status: "available";
  account: {
    reference: string;
    currency: string;
  };
  funding_destinations: Array<{
    code: string;
    label: string;
    mode: "shared" | "dedicated";
    status: string;
    display_reference?: string | null;
  }>;
};

export type CockpitAccountsPageProps = CockpitHeaderPageProps & {
  account_overview: CockpitDepositorAccountOverview;
  can_view_bank_accounts?: boolean;
  can_manage_bank_accounts?: boolean;
  can_configure_bank_accounts?: boolean;
  personal_netbank_funding_enabled?: boolean;
  personal_netbank_fresh_commissioning_available?: boolean;
  treasury_connections?: string[];
  bank_accounts: Array<{
    owner_id?: string | null;
    is_owner?: boolean;
    id: number;
    provider: string;
    nickname: string | null;
    account_name: string;
    account_number: string;
    is_default: boolean;
    funding_ready: boolean;
    disbursement_ready: boolean;
  }>;
};

export type CockpitAccountScenarioFact = {
  label: string;
  value: string;
};

export type CockpitAccountScenarioProvider = {
  code: "netbank" | "paynamics_constellation";
  label: string;
  mode: string;
  shared: {
    status: string;
    display_reference?: string | null;
  };
  dedicated: {
    configured: boolean;
    display_reference?: string | null;
    status: string;
    verification_status: string;
    can_activate: boolean;
    can_rotate_token: boolean;
    ownership_verification_required: boolean;
  };
};

export type CockpitAccountScenarioStep = {
  key: string;
  label: string;
  outcome: "ready" | "blocked" | "protected" | "complete" | "failed";
  summary: string;
  providers: CockpitAccountScenarioProvider[];
  facts: CockpitAccountScenarioFact[];
};

export type CockpitAccountScenarioResult = {
  schema: "x-change.lifecycle.account-management-scenario.v1";
  scenario: string;
  label: string;
  mode: "account_management";
  success: boolean;
  message: string;
  rollback_completed: boolean;
  simulation: {
    rollback_only: boolean;
    provider_calls: number;
    balance_changed: boolean;
    persisted: boolean;
    funding_instructions_issued: boolean;
    webhooks_received: boolean;
  };
  steps: CockpitAccountScenarioStep[];
};

export type CockpitDashboardPageProps = CockpitHeaderPageProps & {
  dashboard_read_model?: CockpitDashboardReadModel;
  campaign_read_model?: CockpitCampaignReadModel;
  operator_issuance_activity_read_model?: CockpitOperatorIssuanceActivityReadModel;
  read_model?: CockpitReadModelBundle;
};

export type CockpitFundingSummary = {
  awaiting_funds: number;
  settled_funding: string;
  open_suspense: number;
  recovery_outstanding: string;
};

export type CockpitFundingProvider = {
  code: string;
  label: string;
  status: string;
  authoritative_verification: boolean;
  destination_mode?: "shared" | "dedicated";
  destination_status?: string;
  destination_reference?: string | null;
  simulation_only?: boolean;
};

export type CockpitFundingIntent = {
  reference: string;
  provider: string;
  amount: string;
  currency: string;
  status: string;
  can_check_provider: boolean;
  can_reopen_instructions: boolean;
  verification_status: string;
  last_checked_at?: string | null;
  created_at?: string | null;
  expires_at?: string | null;
  settled_at?: string | null;
};

export type CockpitFundingSuspenseCase = {
  reference: string;
  provider: string;
  reason: string;
  status: string;
  opened_at?: string | null;
  pending_approval: boolean;
  pending_action?: string | null;
  pending_request_reference?: string | null;
  order_reference?: string | null;
  payment_minor?: number | null;
  currency?: string | null;
  allowed_actions: string[];
};

export type CockpitFundingApproval = {
  reference: string;
  case_reference: string;
  provider: string;
  reason: string;
  action: string;
  status: string;
  requested_at?: string | null;
  requested_by_self: boolean;
  can_approve: boolean;
  amount_input_allowed: false;
  evidence_input_allowed: false;
};

export type CockpitFundingRecoveryHold = {
  reference: string;
  status: string;
  hold_status: string;
  outstanding: string;
  currency: string;
  opened_at?: string | null;
};

export type CockpitTreasuryPosition = {
  provider: string;
  currency: string;
  status: string;
  recognized: string;
  has_treasury_facts: boolean;
};

export type CockpitFundingTreasuryConnection = {
  provider: string;
  provider_label: string;
  mode: string;
  currency: string;
  status: string;
  client_funds_minor: number;
  client_funds: string;
  pay_code_reserve_minor: number;
  pay_code_reserve: string;
  account_position_minor: number;
  account_position: string;
  provider_inventory_minor: number | null;
  provider_inventory: string | null;
  provider_liquidity_minor: number | null;
  provider_liquidity: string | null;
  provider_liquidity_status: string;
  provider_liquidity_is_stale: boolean;
  provider_liquidity_checked_at?: string | null;
  issuance_capacity_minor: number | null;
  issuance_capacity: string | null;
  inventory_matches_positions: boolean | null;
  control_status: string;
  provider_calls: false;
};

export type CockpitFundingTreasuryPortfolio = {
  schema: string;
  status: string;
  read_only: true;
  provider_calls: false;
  currency: string;
  vocabulary: Record<
    string,
    {
      label: string;
      description: string;
    }
  >;
  totals: {
    client_funds_minor: number;
    client_funds: string;
    pay_code_reserve_minor: number;
    pay_code_reserve: string;
    account_position_minor: number;
    account_position: string;
    provider_inventory_minor: number | null;
    provider_inventory: string | null;
    issuance_capacity_minor: number | null;
    issuance_capacity: string | null;
  };
  connections: CockpitFundingTreasuryConnection[];
  accounting_boundary: {
    provider_outflow: "provider_principal_only";
    sender_system_charge: "deferred_accounting_wave";
    provider_liquidity_source: "cached_projection_only";
  };
  redactions: Record<string, boolean>;
};

export type CockpitFundingReadModel = {
  schema: string;
  status: string;
  authorized: boolean;
  read_only: boolean;
  summary: CockpitFundingSummary;
  providers: CockpitFundingProvider[];
  intents: CockpitFundingIntent[];
  suspense_cases: CockpitFundingSuspenseCase[];
  approval_queue: CockpitFundingApproval[];
  recovery_holds: CockpitFundingRecoveryHold[];
  treasury_positions: CockpitTreasuryPosition[];
  treasury_portfolio?: CockpitFundingTreasuryPortfolio;
  controls: Record<string, boolean | string>;
  redactions: CockpitReadModelRedactions;
};

export type CockpitReviewedFundingPayCode = {
  request_reference: string;
  code: string;
  display_code: string;
  last_four: string;
  status: string;
  amount: string;
  voucher_type: string;
  collection_mode: "system_treasury" | "recipient_claim";
  can_claim: boolean;
  can_copy: boolean;
  expires_at?: string | null;
};

export type CockpitFundingEvidenceDocument = {
  id: number;
  type: string;
  filename: string;
  mime_type: string;
  size: number;
  review_status: string;
  url?: string;
};

export type CockpitFundingEvidenceSummary = {
  attachment_count: number;
  pending_count?: number;
  accepted_count?: number;
  envelope_status?: string | null;
  documents: CockpitFundingEvidenceDocument[];
};

export type CockpitFundingRequest = {
  reference: string;
  type: string;
  type_label: string;
  requested_value: string;
  recognized_value?: string | null;
  currency: string;
  status: string;
  receipt_status: string;
  receipt_status_label: string;
  description: string;
  transfer?: {
    provider: string;
    target_label: string;
    account_name?: string | null;
    account_number?: string | null;
    reference_hint?: string | null;
    verification_status:
      | "ready_to_check"
      | "awaiting_provider_evidence"
      | "provider_authentication_failed"
      | "provider_authorization_failed"
      | "provider_unavailable"
      | "approval_required"
      | "review_required"
      | "credited";
    window: "recent" | "last_hour" | "today";
    window_label: string;
    requested_amount: string;
    matching_adjustment?: string | null;
    expected_amount: string;
    instruction_status?: string | null;
    instruction_expires_at?: string | null;
    full_expected_amount_is_credited: boolean;
    last_checked_at?: string | null;
    can_check: boolean;
    provider_authority_required: true;
    diagnostic?: {
      reference: string;
      operation: string;
      http_status: number | null;
      classification: string;
      retryable: boolean;
      occurred_at: string | null;
      order_reference: string | null;
      intent_reference: string | null;
      user_message: string;
      support: {
        brief: string;
        label: string;
        href?: string | null;
        do_not_pay: boolean;
      };
    } | null;
  } | null;
  submitted_at?: string | null;
  completed_at?: string | null;
  evidence?: CockpitFundingEvidenceSummary;
  pay_code?: CockpitReviewedFundingPayCode | null;
};

export type CockpitFundingRequestReviewItem = {
  reference: string;
  type: string;
  type_label: string;
  requested_value: string;
  recognized_value?: string | null;
  requested_value_minor: number;
  currency: string;
  status: string;
  description: string;
  evidence_reference?: string | null;
  connection_reference?: string | null;
  maker_id?: string | null;
  evidence?: CockpitFundingEvidenceSummary;
  can_prepare: boolean;
  can_approve: boolean;
};

export type CockpitFundingRequestReadModel = {
  schema: string;
  requests: CockpitFundingRequest[];
  notices: Array<{
    reference: string;
    type: string;
    title: string;
    message: string;
    action?: Record<string, string> | null;
    read: boolean;
    created_at?: string | null;
  }>;
  review_queue: CockpitFundingRequestReviewItem[];
  bank_transfer: {
    default_account?: string;
    account_options?: { value: string; label: string }[];
    enabled: boolean;
    provider: string;
    institution: string;
    account_name: string;
    account_number: string;
    currency: string;
    minimum_requested_amount_minor: number;
    minimum_requested_amount: string;
    reserved_exact_amounts_enabled: boolean;
    minimum_adjustment: string;
    maximum_adjustment: string;
    instruction_valid_for_minutes: number;
    full_expected_amount_is_credited: true;
    automatic_credit_window_minutes: number;
    windows: Array<{
      value: "recent" | "last_hour" | "today";
      label: string;
      automatic: boolean;
    }>;
    sender_reference_authority: false;
  };
  controls: {
    attachments_enabled: boolean;
    evidence_authorizes_credit: boolean;
    maker_checker_required: boolean;
    reviewer: boolean;
    provider_payout_enabled: boolean;
  };
  redactions: Record<string, boolean>;
};

export type CockpitFundingMethodKey = "qr_ph" | "bank_transfer" | "pay_code";

export type CockpitPrimaryFundingWorkspaceMode =
  | "self_top_up"
  | "bank_transfer"
  | "pay_code";

export type CockpitFundingMethodSelectorReadModel = {
  schema: "x-change.cockpit.funding-method-selector.v1";
  context: "account_funding" | "pay_code_issuance";
  intent_reference: string | null;
  order_reference?: string;
  amount: {
    currency: string;
    principal_minor: number;
    fee_minor: number;
    required_minor: number;
    principal: string;
    fee: string;
    required: string;
  } | null;
  expires_at: string | null;
  status:
    | "ready"
    | "awaiting_funds"
    | "detected"
    | "reconciled"
    | "expired"
    | "failed"
    | "awaiting_payment"
    | "payer_acknowledged"
    | "verifying"
    | "funded"
    | "issuing"
    | "issued"
    | "underfunded"
    | "payment_ambiguous"
    | "cancelled"
    | "issuance_attention";
  default_mode?: CockpitPrimaryFundingWorkspaceMode;
  notice: string;
  methods: Array<{
    key: CockpitFundingMethodKey;
    workspace_mode: CockpitPrimaryFundingWorkspaceMode;
    label: string;
    description: string;
    available: boolean;
    selectable: boolean;
    unavailable_reason: string | null;
  }>;
  bank_transfer: {
    instructions?: Record<string, unknown>;
    reconciliation_reference: {
      mode: "required" | "optional" | "disabled";
      value: string | null;
      label: string;
      instructions: string;
    };
    matching_strategies: Array<
      | "reserved_exact_amount"
      | "destination_account"
      | "currency"
      | "observation_window"
      | "manual_review"
    >;
  };
  qr_ph?: {
    fixed_amount: boolean;
    amount_minor: number | null;
    currency: string | null;
    image: string | null;
    qr_mode: string | null;
    transaction_type: string | null;
    provider_generated: boolean;
    notice: string | null;
  };
};

export type CockpitOnDemandIssuanceFundingProjection = {
  schema: "x-change.cockpit.on-demand-issuance-funding.v1";
  status: string;
  funding_required: boolean;
  guest_access_token?: string | null;
  public_links?: {
    recovery: string;
    receipt: string;
  } | null;
  lifecycle: {
    current:
      | "awaiting_payment"
      | "checking_payment"
      | "payment_verified"
      | "issuing_pay_code"
      | "pay_code_ready"
      | "underfunded"
      | "payment_ambiguous"
      | "cancelled"
      | "expired"
      | "attention";
    verification_unavailable: boolean;
    message: string;
    steps: Array<{
      key: string;
      label: string;
      state: "complete" | "current" | "pending";
    }>;
  };
  actions: {
    show: string;
    acknowledge: string;
    verify: string;
    retry_issuance: string;
    funding_method?: string;
    cancel: string;
  };
  checkout?: {
    reference: string | null;
    selected_method: "qr_ph" | "bank_transfer";
    bank_transfer_unlocked: boolean;
  } | null;
  retry: {
    eligible: boolean;
    pending: boolean;
    attempts_remaining: number;
    next_available_at: string | null;
    additional_client_funds_minor?: number | null;
    funding_balance_unavailable?: boolean;
  };
  funding_instruction_failure?: {
    operation: string;
    http_status: number | null;
    classification: string;
    retryable: boolean;
    user_message?: string;
    order_reference?: string;
    funding_intent_reference?: string | null;
    failed_at?: string | null;
  } | null;
  support?: {
    brief: string;
    label: string;
    href?: string | null;
    do_not_pay: boolean;
  } | null;
  monitor: {
    enabled: boolean;
    eligible: boolean;
    interval_milliseconds: number;
    last_checked_at: string | null;
  };
  pricing?: {
    pay_code_value: number;
    customer_charge: number;
    total: number;
    currency: string;
  } | null;
  batch?: {
    reference: string;
    status: string;
    item_count: number;
    valid_item_count: number;
    total_minor: number;
    issued_item_count: number;
    download_url: string;
    workspace_url: string;
    detail_url?: string | null;
  } | null;
  order: {
    reference: string;
    funding_basis: "full_amount" | "shortfall";
    required_amount_minor: number;
    reserved_client_funds_minor: number;
    on_demand_amount_minor: number;
    reconciliation_adjustment_minor: number;
    expected_payment_minor: number;
    currency: string;
    status: string;
    expires_at: string | null;
    can_cancel: boolean;
    late_payment_disposition: string | null;
    late_payment_detected_at: string | null;
    voucher: {
      stamp_provider?: string | null;
      stamp_presentation?: Record<string, unknown> | null;
      code: string;
      amount: number;
      currency: string;
      claim_url: string;
      claim_qr: string;
      qr_artifacts: import("@/components/x-change/qrArtifacts").XChangePayCodeQrArtifacts;
      share_card_url: string;
      detail_url: string | null;
    } | null;
    receipt: {
      order_reference: string;
      expected_payment_minor: number;
      currency: string;
      provider_transaction_id: string | null;
      verified_at: string | null;
      settled_at: string | null;
      issued_at: string | null;
    };
  };
  funding_selector: CockpitFundingMethodSelectorReadModel;
};

export type CockpitFundingActivityItem = {
  key: string;
  source:
    | "funding_request"
    | "standing_funding_receipt"
    | "system_account_funding_pay_code";
  reference: string;
  display_reference: string;
  method: "qr_ph" | "bank_transfer" | "pay_code" | "reviewed_value";
  method_label: string;
  amount: string;
  status:
    | "awaiting_payment"
    | "checking_provider"
    | "under_review"
    | "pay_code_ready"
    | "processing"
    | "recognized"
    | "needs_attention"
    | "declined"
    | "expired"
    | "cancelled"
    | "reversed";
  status_label: string;
  updated_at?: string | null;
  timestamps: {
    requested_at?: string | null;
    observed_at?: string | null;
    recognized_at?: string | null;
  };
  summary: string;
  action_keys: Array<
    "view_instructions" | "check_provider" | "copy_pay_code" | "approve_receipt"
  >;
  request_reference?: string;
  approval_reference?: string | null;
  provisional?: boolean;
  pay_code?: CockpitReviewedFundingPayCode | null;
  transfer?: CockpitFundingRequest["transfer"];
};

export type CockpitFundingActivityReadModel = {
  schema: "x-change.cockpit.funding-activity.v1";
  items: CockpitFundingActivityItem[];
  filters: Array<{
    key: "all" | "qr_ph" | "bank_transfer" | "pay_code" | "reviewed_value";
    label: string;
  }>;
  redactions: {
    payer_identity_exposed: false;
    provider_transaction_id_exposed: false;
    raw_evidence_exposed: false;
  };
};

export type CockpitPayCodeFundingPreview = {
  eligible: boolean;
  status: string;
  message: string;
  code_hint?: string | null;
  amount?: string | null;
  currency?: string | null;
  expires_at?: string | null;
  provider_calls: false;
  inspection_token?: string | null;
};

export type CockpitFundingPageProps = CockpitHeaderPageProps & {
  selected_account_funds?: { mode: string; amount_minor: number | null };
  funding_read_model: CockpitFundingReadModel;
  funding_requests?: CockpitFundingRequestReadModel;
  funding_method_selector?: CockpitFundingMethodSelectorReadModel;
  funding_activity?: CockpitFundingActivityReadModel;
  funding_instruction?: CockpitFundingInstruction | null;
  funding_notice?: string | null;
  funding_request_submitted_reference?: string | null;
  funding_workspace_mode?:
    | "self_top_up"
    | "bank_transfer"
    | "pay_code"
    | "reviewed_value";
  funding_poll_interval?: number;
  funding_realtime?: {
    enabled: boolean;
    channel: string;
    event: ".FundingProjectionChanged";
    workflow_event: ".FundingRequestChanged";
  };
  funding_simulation?: CockpitQrPhFundingSimulation;
  standing_funding_address?: CockpitStandingFundingAddressAvailability;
  funding_qr_merchant_profile?: CockpitFundingQrMerchantProfile;
  pay_code_funding_preview?: CockpitPayCodeFundingPreview | null;
};

export type CockpitStandingFundingAddressAvailability = {
  enabled: boolean;
  available: boolean;
  status: string;
  provider: "netbank";
  exists: boolean;
  address_scheme?: string | null;
  scheme_label: string;
  scheme_warning?: string | null;
  production_safe: boolean;
  purpose: "account_funding";
  recognition_mode: "observe_only" | "supervised" | "automatic";
  address_status?: "active" | "suspended" | "retired" | null;
  temporary: false;
  provider_calls: true;
  funding_intent_created: false;
  automatic_credit_enabled: boolean;
  minimum_amount_minor: number;
  maximum_amount_minor: number;
  daily_limit_minor: number;
};

export type CockpitStandingFundingAddress = {
  reference: string;
  provider: "netbank";
  funding_address: string;
  masked_funding_address: string;
  purpose: "account_funding";
  recognition_mode: "observe_only" | "supervised" | "automatic";
  status: "active" | "suspended" | "retired";
  currency: string;
  institution: string;
  merchant_name: string;
  qr_code: string;
  qr_mode: "static";
  transaction_type: "p2m";
  embedded_amount: false;
  provider_generated: true;
  temporary: false;
  funding_intent_created: false;
  automatic_credit_enabled: boolean;
  minimum_amount_minor: number | null;
  maximum_amount_minor: number | null;
  daily_limit_minor: number | null;
};

export type CockpitStandingFundingReceipt = {
  reference: string;
  gross_amount_minor: number;
  fee_amount_minor: number;
  net_amount_minor: number;
  gross_amount: string;
  net_amount: string;
  currency: string;
  status: string;
  provider_status: string;
  applied: boolean;
  applied_amount_minor: number;
  applied_amount: string;
  applied_at?: string | null;
  provisional: boolean;
  can_approve: boolean;
  approval_reference?: string | null;
  occurred_at?: string | null;
  provider_settled_at?: string | null;
};

export type CockpitQrPhFundingSimulation = {
  enabled: boolean;
  mode: "rollback-only";
  provider_calls: false;
  balance_changes: false;
  amount: string;
  mobile_ready: boolean;
  qr_code: string;
};

export type CockpitQrPhFundingSimulationStep = {
  key: string;
  label: string;
  outcome: string;
  facts: Array<{
    label: string;
    value: string;
  }>;
};

export type CockpitQrPhFundingSimulationResult = {
  schema:
    | "x-change.lifecycle.qrph-funding-simulation.v1"
    | "x-change.lifecycle.on-demand-fixed-qr-ph.v1";
  scenario: string;
  label: string;
  mode: "qrph_funding_simulation" | "on_demand_issuance_funding";
  success: boolean;
  message: string;
  rollback_completed: boolean;
  simulation: {
    rollback_only: true;
    provider_calls: 0;
    simulated_provider_ledger?: true;
    signed_webhook?: true;
    authoritative_verification?: true;
    monetary_value?: false;
    persisted: false;
  };
  balance?: {
    before_minor: number;
    after_minor: number;
    credited_minor: number;
    after_replay_minor: number;
  };
  artifacts?: Record<string, unknown>;
  steps: CockpitQrPhFundingSimulationStep[];
};

export type CockpitFundingInstruction = {
  reference: string;
  provider: string;
  amount: string;
  currency: string;
  status: string;
  expires_at?: string | null;
  funding_address?: string | null;
  action_url?: string | null;
  institution?: string | null;
  account_name?: string | null;
  delivery?: string | null;
  qr_code?: string | null;
  qr_mode?: string | null;
  transaction_type?: string | null;
  embedded_amount?: boolean;
  provider_generated?: boolean;
  balance_changed: false;
  simulation_only?: boolean;
  sensitive: boolean;
};

export type CockpitRuntimeProfileComponent = {
  key: string;
  configured?: string | null;
  enabled: boolean;
  resolved_class: string;
  fallback_class: string;
  uses_fallback: boolean;
  purpose: string;
};

export type CockpitRuntimeProfile = {
  schema: string;
  status: string;
  repository_enabled: boolean;
  recorder_enabled: boolean;
  journal_handoff_enabled: boolean;
  action_handoff_enabled: boolean;
  feedback_handoff_enabled: boolean;
  components: CockpitRuntimeProfileComponent[];
  safety: Record<string, unknown>;
};

export type CockpitSystemReadinessCheck = {
  name: string;
  passed: boolean;
  message: string;
};

export type CockpitSystemReadinessSection = {
  key: string;
  label: string;
  description: string;
  status: "ready" | "attention";
  checks: CockpitSystemReadinessCheck[];
};

export type CockpitSystemReadiness = {
  schema: string;
  status: "operational" | "attention_required";
  checked_at: string;
  summary: {
    ready: number;
    total: number;
    attention: number;
  };
  context: {
    environment: string;
    profile: string;
    active_connections: string[];
    active_providers: string[];
  };
  sections: CockpitSystemReadinessSection[];
  providers: {
    status: "ready" | "attention";
    active: string[];
    connections: string[];
    installed_but_disabled: string[];
    capabilities: Record<string, { ready: boolean; missing: string[] }>;
  };
  runtime_processes: {
    queues: string[];
    local: Record<string, string>;
    cloud: string[];
    forge: string[];
    broadcasting_required: boolean;
  };
  technical: {
    operator_activity: CockpitRuntimeProfile;
    legacy_published_config: boolean;
  };
  redactions: Record<string, boolean>;
};

export type CockpitRuntimeProfileReadModel = {
  schema: string;
  status: string;
  authorized: boolean;
  read_only: boolean;
  profile: CockpitRuntimeProfile;
  system_readiness: CockpitSystemReadiness;
  commercial_accounting: CockpitCommercialAccountingAttestation | null;
  copy: {
    eyebrow: string;
    title: string;
    description: string;
  };
  safety: Record<string, unknown>;
  redactions: CockpitReadModelRedactions;
};

export type CockpitCommercialAccountingAttestation = {
  schema: string;
  ready: boolean;
  connections: Array<{
    reference: string;
    provider: string;
    currency: string;
    inventory_balance_minor: number | null;
    position_balance_minor: number;
    difference_minor: number | null;
  }>;
  commercial_sales: number;
  provider_cost_settlements: number;
  partner_commission_payouts: number;
  issue_count: number;
  issues: Array<{
    code: string;
    commercial_sale_reference?: string;
    position_reference?: string;
    connection_reference?: string;
  }>;
  inspected_at: string;
};

export type CockpitRuntimeProfilePageProps = CockpitHeaderPageProps & {
  runtime_profile_read_model: CockpitRuntimeProfileReadModel;
  read_model?: CockpitReadModelBundle;
};

export type CockpitQuickGenerateTemplate = {
  key: string;
  name: string;
  description: string;
  profile: string;
  estimatedTime: string;
  disabled?: boolean;
};

export type CockpitQuickGenerateReadModelTemplate = {
  key?: string | null;
  name?: string | null;
  description?: string | null;
  profile?: string | null;
  estimated_time?: string | null;
  disabled?: boolean | null;
  [key: string]: unknown;
};

export type CockpitRuntimeInput = {
  key: string;
  label: string;
  value: string;
  helper: string;
};

export type CockpitQuickGenerateReadModelRuntimeInput = {
  key?: string | null;
  label?: string | null;
  value?: string | null;
  helper?: string | null;
  [key: string]: unknown;
};

export type CockpitPricingFundingSummary = {
  key: string;
  label: string;
  value: string;
  helper: string;
};

export type CockpitQuickGenerateReadModelPricingSummary = {
  key?: string | null;
  label?: string | null;
  value?: string | null;
  helper?: string | null;
  [key: string]: unknown;
};

export type CockpitQuickGeneratePricingGateCheck = {
  key?: string | null;
  label?: string | null;
  status?: string | null;
  reason?: string | null;
  [key: string]: unknown;
};

export type CockpitQuickGeneratePricingGate = {
  status?: string | null;
  checks?: CockpitQuickGeneratePricingGateCheck[];
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitQuickGenerateFundingGateCheck = {
  key?: string | null;
  label?: string | null;
  status?: string | null;
  reason?: string | null;
  [key: string]: unknown;
};

export type CockpitQuickGenerateFundingGate = {
  status?: string | null;
  checks?: CockpitQuickGenerateFundingGateCheck[];
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitQuickGenerateIdempotencyGateCheck = {
  key?: string | null;
  label?: string | null;
  status?: string | null;
  reason?: string | null;
  [key: string]: unknown;
};

export type CockpitQuickGenerateIdempotencyGate = {
  status?: string | null;
  checks?: CockpitQuickGenerateIdempotencyGateCheck[];
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitQuickGenerateValidationRedactionGateCheck = {
  key?: string | null;
  label?: string | null;
  status?: string | null;
  reason?: string | null;
  [key: string]: unknown;
};

export type CockpitQuickGenerateValidationRedactionGate = {
  status?: string | null;
  checks?: CockpitQuickGenerateValidationRedactionGateCheck[];
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitQuickGenerateMutationHandoffPlanStep = {
  key?: string | null;
  label?: string | null;
  status?: string | null;
  reason?: string | null;
  [key: string]: unknown;
};

export type CockpitQuickGenerateMutationHandoffPlan = {
  status?: string | null;
  steps?: CockpitQuickGenerateMutationHandoffPlanStep[];
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitQuickGenerateMutationPreconditionsReviewItem = {
  key?: string | null;
  label?: string | null;
  status?: string | null;
  reason?: string | null;
  [key: string]: unknown;
};

export type CockpitQuickGenerateMutationPreconditionsReview = {
  status?: string | null;
  recommendation?: string | null;
  items?: CockpitQuickGenerateMutationPreconditionsReviewItem[];
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitQuickGenerateMutationAuthorizationDecision = {
  status?: string | null;
  decision?: string | null;
  required_approval?: string | null;
  rationale?: string | null;
  next_step?: string | null;
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitQuickGenerateMutationContractGate = {
  key?: string | null;
  label?: string | null;
  status?: string | null;
  decision?: string | null;
  reason?: string | null;
  [key: string]: unknown;
};

export type CockpitQuickGenerateMutationContract = {
  schema?: string | null;
  status?: string | null;
  authorization?: string | null;
  route?: string | null;
  route_url?: string | null;
  request_adapter?: string | null;
  issuance_owner?: string | null;
  idempotency?: string | null;
  response_contract?: string | null;
  runtime_enabled?: boolean | null;
  gates?: CockpitQuickGenerateMutationContractGate[];
  allowed_methods?: string[];
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitQuickGenerateDraftContract = {
  schema?: string | null;
  status?: string | null;
  template_key?: string | null;
  amount?: string | number | null;
  currency?: string | null;
  recipient_reference?: string | null;
  purpose?: string | null;
  idempotency_key?: string | null;
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitQuickGenerateCampaignContextDraft = {
  schema?: string | null;
  status?: string | null;
  template_key?: string | null;
  amount?: string | number | null;
  currency?: string | null;
  count?: string | number | null;
  recipient_reference?: string | null;
  purpose?: string | null;
  idempotency_key?: string | null;
  correlation_id?: string | null;
  campaign?: {
    planning_key?: string | null;
    execution_id?: string | null;
    campaign_id?: string | null;
    audience_id?: string | null;
    recipient_id?: string | null;
    source?: string | null;
    [key: string]: unknown;
  } | null;
  [key: string]: unknown;
};

export type CockpitQuickGenerateCampaignContext = {
  schema?: string | null;
  status?: string | null;
  authorized?: boolean | null;
  read_only?: boolean | null;
  mutates_campaign?: boolean | null;
  planning_key?: string | null;
  execution_id?: string | null;
  campaign_id?: string | null;
  audience_id?: string | null;
  recipient_id?: string | null;
  source?: string | null;
  draft?: CockpitQuickGenerateCampaignContextDraft | null;
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitQuickGenerateRuntimePricingPreflight = {
  status?: string | null;
  currency?: string | null;
  base_fee?: string | number | null;
  total?: string | number | null;
  blocking?: boolean | null;
  source?: string | null;
  reason?: string | null;
  components?: Record<string, string | number | null>;
  [key: string]: unknown;
};

export type CockpitQuickGenerateRuntimeFundingPreflight = {
  status?: string | null;
  provider?: string | null;
  topology?: string | null;
  authority?: string | null;
  sync_status?: string | null;
  blocking?: boolean | null;
  source?: string | null;
  reason?: string | null;
  authoritative?: {
    key?: string | null;
    authority?: string | null;
    source?: string | null;
    balance?: string | number | null;
    currency?: string | null;
    is_stale?: boolean | null;
    [key: string]: unknown;
  };
  [key: string]: unknown;
};

export type CockpitQuickGenerateRuntimePreflight = {
  pricing?: CockpitQuickGenerateRuntimePricingPreflight;
  funding?: CockpitQuickGenerateRuntimeFundingPreflight;
  [key: string]: unknown;
};

export type CockpitQuickGenerateRuntimeDraft = {
  status?: string | null;
  factory?: string | null;
  compiler?: string | null;
  source?: string | null;
  [key: string]: unknown;
};

export type CockpitQuickGenerateRuntimeActivity = {
  schema?: string | null;
  status?: string | null;
  source?: string | null;
  presentation_only?: boolean | null;
  metadata_alignment?: string | null;
  [key: string]: unknown;
};

export type CockpitQuickGenerateCampaignAttribution = {
  schema?: string | null;
  status?: string | null;
  available?: boolean | null;
  read_only?: boolean | null;
  mutates_campaign?: boolean | null;
  planning_key?: string | null;
  execution_id?: string | null;
  campaign_id?: string | null;
  audience_id?: string | null;
  recipient_id?: string | null;
  source?: string | null;
  generated_code?: string | null;
  template_key?: string | null;
  amount?: string | number | null;
  currency?: string | null;
  recipient_reference?: string | null;
  purpose?: string | null;
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitQuickGeneratePostIssuanceNavigationItem = {
  key?: string | null;
  label?: string | null;
  href?: string | null;
  status?: string | null;
  enabled?: boolean | null;
  read_only?: boolean | null;
  reason?: string | null;
  [key: string]: unknown;
};

export type CockpitQuickGeneratePostIssuanceNavigation = {
  schema?: string | null;
  status?: string | null;
  auto_redirect?: boolean | null;
  items?: CockpitQuickGeneratePostIssuanceNavigationItem[];
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitQuickGenerateAuthorizationGate = {
  key?: string | null;
  label?: string | null;
  status?: string | null;
  reason?: string | null;
  [key: string]: unknown;
};

export type CockpitQuickGenerateAuthorization = {
  status?: string | null;
  gates?: CockpitQuickGenerateAuthorizationGate[];
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitQuickGenerateClaimPreviewContract = {
  schema?: string | null;
  status?: string | null;
  route?: string | null;
  route_url?: string | null;
  source?: string | null;
  artifact_contract?: string | null;
  preview_cache?: boolean | null;
  money_movement?: boolean | null;
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitClaimExperiencePreviewFrame = {
  url: string;
  mime_type: string;
  sha256: string;
  width: number;
  height: number;
};

export type CockpitClaimExperiencePreviewStep = {
  sequence: number;
  key: string;
  phase: string;
  title: string;
  description: string;
  actor: string;
  render_kind: "captured_frame" | "live_screen" | "actual_screen";
  status: "captured" | "rendered";
  preview_url: string;
  frame: CockpitClaimExperiencePreviewFrame | null;
  screen: {
    kind: string;
    xray?: XRayClaimPreviewResult | null;
    code?: string;
    amount?: string;
    title?: string;
    description?: string;
    fields?: Array<{
      key: string;
      label: string;
      value: string;
    }>;
    message?: string | null;
    artwork_url?: string | null;
    handoff?: {
      title?: string | null;
      description?: string | null;
      public_image_url?: string | null;
    } | null;
    component?: string | null;
    props?: Record<string, unknown> | null;
    progress_state?: string | null;
    simulated?: boolean | null;
  } | null;
};

export type CockpitClaimPreviewSimulation = {
  schema: string;
  mode: "simulated";
  state: string;
  verified_live_outcome: false;
  source: "issuer_selected_preview";
  workflow_state: "resolved" | "needs_attention";
  workflow_key?: string | null;
  allowed_states: string[];
  attention_source?: "workflow_interpretation" | "simulated_progress" | null;
  presentation?: {
    state: string;
    title_template: string;
    body: string;
    suppress_legacy_rider: boolean;
  } | null;
};

export type CockpitClaimExperiencePreviewManifest = {
  expires_at?: string | null;
  schema: string;
  status: "ready";
  reference: string;
  fingerprint: string;
  generated_at: string;
  cache_hit: boolean;
  safety: {
    preview_only: boolean;
    interactive: boolean;
    money_movement: boolean;
    provider_calls: boolean;
    claim_submission: boolean;
  };
  journey: {
    viewport: {
      profile: string;
      width: number;
      height: number;
    };
    step_count: number;
    steps: CockpitClaimExperiencePreviewStep[];
    simulation?: CockpitClaimPreviewSimulation | null;
  };
  exports: {
    pdf_url?: string | null;
    html_url?: string | null;
  };
};

export type CockpitQuickGenerateReadModel = {
  status: string;
  authorized?: boolean;
  templates?: CockpitQuickGenerateReadModelTemplate[];
  runtime_inputs?: CockpitQuickGenerateReadModelRuntimeInput[];
  pricing_summaries?: CockpitQuickGenerateReadModelPricingSummary[];
  pricing_gate?: CockpitQuickGeneratePricingGate;
  funding_gate?: CockpitQuickGenerateFundingGate;
  idempotency_gate?: CockpitQuickGenerateIdempotencyGate;
  validation_redaction_gate?: CockpitQuickGenerateValidationRedactionGate;
  mutation_handoff_plan?: CockpitQuickGenerateMutationHandoffPlan;
  mutation_preconditions_review?: CockpitQuickGenerateMutationPreconditionsReview;
  mutation_authorization_decision?: CockpitQuickGenerateMutationAuthorizationDecision;
  mutation_contract?: CockpitQuickGenerateMutationContract;
  draft_contract?: CockpitQuickGenerateDraftContract;
  campaign_context?: CockpitQuickGenerateCampaignContext;
  authorization?: CockpitQuickGenerateAuthorization;
  post_issuance_navigation?: CockpitQuickGeneratePostIssuanceNavigation;
  claim_preview_contract?: CockpitQuickGenerateClaimPreviewContract;
  action?: {
    enabled?: boolean;
    reason?: string;
    [key: string]: unknown;
  };
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitCollectionDestination = {
  schema: "x-change.cockpit.collection-destination.v1";
  label: string;
  description: string;
  authority: "authenticated_operator";
  status: "ready";
  editable: false;
  managed_automatically: true;
};

export type CockpitQuickGeneratePageProps = CockpitHeaderPageProps & {
  selected_account_funds?: { mode: string; amount_minor: number | null };
  issuance_bank_account?: { name: string; number: string; mode: "shared" | "dedicated" | "unavailable" } | null;
  invoice_draft_url?: string;
  v2_event_catalog?: Record<string, { label: string; stage: string; workflows: string[]; requires_destination?: boolean }>;
  stored_value_collect_url?: string;
  composer_view?: "prompt" | "standard";
  initial_workspace?: "composer" | "llm";
  prompt_interpret_endpoint?: string;
  surface_profile?: {
    kind: "cockpit" | "public_auto_generate";
    show_funding_navigation: boolean;
    show_engineering_preview: boolean;
    show_workspace_switcher: boolean;
    allow_template_management: boolean;
    available_surfaces?: Array<"composer" | "llm" | "pos" | "qr">;
  };
  public_navigation?: {
    pricing_url: string | null;
    analytics_url: string | null;
    claim_url: string | null;
    create_url: string | null;
    login_url: string | null;
    register_url: string | null;
  };
  batch_endpoints?: { preview: string; create: string; fund: string };
  batch_recovery_endpoints?: { request: string; verify: string; select: string };
  public_prefill?: {
    amount: string;
    currency: string;
  } | null;
  checkout_draft?: {
    reference: string;
    guest_token: string;
    instructions: Record<string, unknown> | null;
  } | null;
  turnstile?: { enabled: boolean; site_key: string | null };
  service_discovery?: {
    canonical_url: string;
    description: string;
    structured_data: Record<string, unknown>;
  };
  commercial_principal?: {
    reference: string;
    display_name: string;
  };
  display_campaigns?: import("./pairedDisplay").DisplayCampaign[];
  display_session?: import("./pairedDisplay").DisplaySession | null;
  collection_destination?: CockpitCollectionDestination | null;
  startup_mode?: "blank" | "repeat_last";
  quick_generate_read_model?: CockpitQuickGenerateReadModel;
  feedback_defaults?: CockpitQuickGenerateFeedbackDefaults;
  onboarding_policy?: CockpitQuickGenerateOnboardingPolicy;
  invitation_preset?: CockpitQuickGenerateInvitationPreset;
  last_instructions?: CockpitQuickGenerateLastInstructions | null;
  saved_templates?: CockpitSavedPayCodeTemplate[];
  rider_library?: CockpitRiderLibraryEntry[];
  instruction_capabilities?: CockpitInstructionCapabilityReadinessMap;
  settlement_rail_capabilities?: CockpitSettlementRailCapabilities;
  pos_voucher?: CockpitVoucherReadModel | null;
  active_on_demand_funding_order?: CockpitOnDemandIssuanceFundingProjection | null;
  automatic_escrow_url?: string | null;
  sandbox_escrow_url?: string | null;
  reserve_issuance_index_url?: string | null;
  on_demand_issuance_policy?: {
    enabled: boolean;
    basis: "full_amount" | "shortfall";
  };
};

export type CockpitFundingRealtime = {
  enabled: boolean;
  channel: string;
  event: ".FundingProjectionChanged";
};

export type CockpitSettlementRailCapability = {
  code: "INSTAPAY" | "PESONET";
  label: string;
  enabled: boolean;
  currency: string;
  minimum_amount_minor: number | null;
  maximum_amount_minor: number | null;
  provider_fee_minor: number | null;
  availability_reason: string | null;
};

export type CockpitSettlementRailCapabilities = {
  schema: string;
  provider: {
    code: string;
    label: string;
    enabled: boolean;
    binding_provider: string | null;
    binding_coherent: boolean;
  };
  connection_reference: string | null;
  default_mode: "automatic";
  automatic_policy: {
    instapay_below_amount_minor: number;
    resolved_per_payout: boolean;
  };
  rails: CockpitSettlementRailCapability[];
  source: string;
  live_provider_call: false;
};

export type CockpitInstructionCapabilityReadiness = {
  key: string;
  label: string;
  status: "ready" | "simulation" | "degraded" | "unavailable";
  issuance_allowed: boolean;
  claim_retryable: boolean;
  reason?: string | null;
  missing_configuration: string[];
  source: string;
};

export type CockpitInstructionCapabilityReadinessMap = Record<
  string,
  CockpitInstructionCapabilityReadiness
>;

export type CockpitQuickGenerateOnboardingPolicy = {
  otp_required: boolean;
};

export type CockpitQuickGenerateInvitationPreset = {
  enabled: boolean;
  source: "cockpit";
};

export type CockpitSavedPayCodeTemplate = {
  reference: string;
  name: string;
  description?: string | null;
  base_template_key: string;
  instructions: Record<string, unknown>;
  include_amount: boolean;
  include_purpose: boolean;
  updated_at?: string | null;
};

export type CockpitRiderLibraryEntry = {
  reference: string;
  kind: "url" | "splash";
  label: string;
  payload: Record<string, unknown>;
  saved: boolean;
  pinned: boolean;
  use_count: number;
  last_used_at?: string | null;
  updated_at?: string | null;
};

export type CockpitQuickGenerateLastInstructions = {
  schema: string;
  saved_at: string;
  instructions: Record<string, unknown>;
};

export type CockpitQuickGenerateFeedbackDefaults = {
  schema?: string;
  email?: string | null;
  mobile?: string | null;
  webhook?: string | null;
  source?: string;
  read_only?: boolean;
};

export type CockpitPayCodeExplorerFilter = {
  key: string;
  label: string;
  value: string;
  helper?: string;
  active?: boolean;
  read_only?: boolean;
};

export type CockpitPayCodeExplorerStats = {
  total?: number;
  active?: number;
  awaiting_approval?: number;
  redeemed?: number;
  expired?: number;
  pending?: number;
  failed?: number;
  filtered?: number;
};

export type CockpitPayCodeExplorerRecord = {
  code: string;
  storedValueActivated?: boolean;
  stamp?: CockpitPayCodeStamp;
  template: string;
  purpose: string | null;
  capability: {
    key: string;
    label: string;
    voucherTypeLabel: string;
  };
  instructionBadges: Array<{
    key: string;
    label: string;
  }>;
  amount: string;
  amountPresentation: CockpitPayCodeAmountPresentation | null;
  status: string;
  consumerStatus: string | null;
  collection: Record<string, unknown>;
  claimSummary: CockpitPayCodeClaimSummaryReadModel;
  posReference?: CockpitPosSaleReferenceReadModel;
  voucherStatus: string | null;
  operationalStatus: {
    key: string;
    label: string;
    tone: string;
    availabilityKey: string;
    availabilityLabel: string;
    settlementOutcome: string;
    isTerminal: boolean;
    canClaim: boolean;
    canRetryPayout: boolean;
  };
  party: {
    state: string;
    label: string;
    primary: string;
    secondary: string | null;
    masked: boolean;
  };
  timing: {
    createdAt: string | null;
    startsAt: string | null;
    expiresAt: string | null;
    redeemedAt: string | null;
    terminalAt: string | null;
  };
  terminalControl: {
    canExpire: boolean;
    canCancel: boolean;
    blockedReason: string | null;
    status: string;
  };
  owner: string;
  lastActivity: string;
  copyable?: boolean;
  claimUrl?: string | null;
  attention?: {
    key: string;
    label: string;
    message: string;
    tone: "warning" | "critical";
  } | null;
  actions?: CockpitPayCodeRowAction[];
};

export type CockpitPayCodeAmountPresentation = {
  schema?: string;
  flowType: "disbursable" | "payable" | "settlement";
  label: string;
  amountMinor: number | null;
  targetAmountMinor: number | null;
  amount: string | null;
  targetAmount: string | null;
};

export type CockpitPayCodeRowAction = {
  key: string;
  label: string;
  enabled?: boolean;
  disabled?: boolean;
  read_only?: boolean;
  href?: string | null;
  reason?: string | null;
};

export type CockpitVoucherOverviewItem = {
  key: string;
  label: string;
  value: string;
  helper?: string;
};

export type CockpitVoucherTimelineItem = {
  id: string;
  label: string;
  description: string;
  timestamp: string;
  source: "execution" | "journal" | "feedback" | "system";
};

export type CockpitVoucherEvidenceItem = {
  id: string;
  label: string;
  status: string;
  helper: string;
  source?: string | null;
  read_only?: boolean;
  available?: boolean;
};

export type CockpitVoucherEvidenceSummary = {
  key: string;
  label: string;
  status: string;
  description: string;
  read_only?: boolean;
  available?: boolean;
  source?: string | null;
};

export type CockpitVoucherDistributionItem = {
  id: string;
  channel: string;
  status: string;
  helper: string;
};

export type CockpitVoucherAuditItem = {
  id: string;
  label: string;
  status: string;
  helper: string;
};

export type CockpitVoucherDetailAction = {
  key: string;
  label: string;
  disabled: boolean;
  reason: string;
};

export type CockpitReadModelRedactions = {
  payloads?: string;
  [key: string]: unknown;
};

export type CockpitPayCodeClaimSummaryReadModel = {
  schema?: string;
  status?: string | null;
  claimed_at?: string | null;
  claimed_by_label?: string | null;
  claimed_mobile_masked?: string | null;
  amount_minor?: number | null;
  amount_kind?: 'requested' | 'disbursed' | null;
  currency?: string | null;
  location_label?: string | null;
  evidence_count?: number | null;
  latest_claim_reference?: string | null;
  [key: string]: unknown;
};

export type CockpitVoucherReadModel = {
  code?: string | null;
  status: string;
  summary?: Record<string, unknown>;
  overview?: Record<string, unknown>;
  instructions?: Record<string, unknown>;
  claims?: Record<string, unknown>;
  slices?: Record<string, unknown>;
  settlement?: Record<string, unknown>;
  treasury?: Record<string, unknown>;
  claim_summary?: CockpitPayCodeClaimSummaryReadModel;
  collection?: CockpitVoucherCollectionReadModel;
  pos_reference?: CockpitPosSaleReferenceReadModel;
  evidence_summary?: CockpitVoucherEvidenceSummary[];
  distribution_links?: Record<string, unknown>;
  stamp?: CockpitPayCodeStamp;
  redactions?: CockpitReadModelRedactions;
  authorized?: boolean;
};

export type CockpitPayCodeStamp = {
  available: boolean;
  reconstructed?: boolean;
  thumbnail_url?: string;
  image_url?: string;
  download_url?: string;
  fallback_url?: string;
  detail_url?: string;
};

export type CockpitPosSaleReferenceReadModel = {
  schema?: string;
  sale_reference?: string | null;
  order_reference?: string | null;
  purpose?: string | null;
  legacy_reference?: string | null;
  reference_kind?: "canonical" | "legacy" | "none" | string;
};

export type CockpitVoucherCollectionReadModel = {
  schema?: string;
  consumer_status?: string | null;
  currency?: string;
  target_amount_minor?: number;
  collected_total_minor?: number;
  remaining_to_collect_minor?: number;
  is_fully_collected?: boolean;
  is_overpaid?: boolean;
  overpaid_amount_minor?: number;
};

export type CockpitPosPaymentAttempt = {
  reference: string;
  status: string;
  provider: string;
  amount_minor: number;
  currency: string;
  expires_at: string | null;
  last_checked_at?: string | null;
  can_check: boolean;
  qr_code: {
    mime_type: string | null;
    base64_payload: string | null;
    qr_mode: string | null;
    transaction_type: string | null;
    embedded_amount: boolean;
  } | null;
};

export type CockpitDependentReadModel = {
  status: string;
  authorized?: boolean;
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitReadModelBundle = {
  code?: string | null;
  voucher?: CockpitVoucherReadModel;
  execution?: CockpitDependentReadModel;
  journal?: CockpitDependentReadModel;
  actions?: CockpitDependentReadModel;
  feedback?: CockpitDependentReadModel;
};

export type CockpitPageAuthorization = {
  view_cockpit?: boolean;
  mutate_vouchers?: boolean;
  execute_drivers?: boolean;
  write_journal_entries?: boolean;
  send_feedback?: boolean;
  call_providers?: boolean;
  move_money?: boolean;
  [key: string]: boolean | undefined;
};

export type CockpitVoucherDetailPageProps = CockpitHeaderPageProps & {
  revenue_sweep?: {
    amount_minor: number;
    status: string;
    reason: string | null;
    reference: string | null;
    provider_transaction_id: string | null;
  } | null;
  context?: {
    code?: string | null;
  };
  can?: CockpitPageAuthorization;
  redaction?: CockpitReadModelRedactions & {
    policy?: string;
  };
  campaign_navigation_context?: CockpitCampaignNavigationContext;
  read_model?: CockpitReadModelBundle;
  payout_institutions?: CockpitMoneyIssuerOption[];
  terminal_control?: CockpitPayCodeTerminalControl;
  stored_value?: { activated: boolean; holder_url: string | null };
  explorer_url?: string | null;
  distribution_url?: string | null;
};

export type CockpitPayCodeTerminalControl = {
  schema: string;
  authorized: boolean;
  status: "available" | "blocked";
  can_expire: boolean;
  can_cancel: boolean;
  blocked_reason?: string | null;
  release: {
    amount_minor: number;
    currency: string;
    from: string;
    to: string;
    provider_inventory_changed: boolean;
    provider_calls: boolean;
    issuance_charges_refunded: boolean;
  };
  history: Array<{
    action: string;
    reason?: string | null;
    occurred_at?: string | null;
  }>;
};

export type CockpitMoneyIssuerOption = {
  key: string;
  value: string;
  name: string;
  short_name: string;
  category: string;
  account_label: string;
  identifier_scheme: string;
  aliases: string[];
  commonly_used: boolean;
};

export type CockpitPayCodeExplorerReadModelRecord = {
  code?: string | null;
  stored_value_activated?: boolean;
  stamp?: CockpitPayCodeStamp;
  template?: string | null;
  purpose?: string | null;
  amount?: string | number | null;
  amount_presentation?: {
    schema?: string | null;
    flow_type?: string | null;
    label?: string | null;
    amount_minor?: number | null;
    target_amount_minor?: number | null;
    amount?: string | null;
    target_amount?: string | null;
    [key: string]: unknown;
  } | null;
  currency?: string | null;
  status?: string | null;
  display_status?: string | null;
  voucher_status?: string | null;
  consumer_status?: string | null;
  collection?: Record<string, unknown>;
  claim_summary?: CockpitPayCodeClaimSummaryReadModel;
  pos_reference?: CockpitPosSaleReferenceReadModel;
  operational_status?: {
    key?: string | null;
    label?: string | null;
    tone?: string | null;
    availability_key?: string | null;
    availability_label?: string | null;
    settlement_outcome?: string | null;
    is_terminal?: boolean;
    can_claim?: boolean;
    can_retry_payout?: boolean;
    [key: string]: unknown;
  };
  capability?: {
    key?: string | null;
    label?: string | null;
    voucher_type_label?: string | null;
    [key: string]: unknown;
  };
  instruction_badges?: Array<{
    key?: string | null;
    label?: string | null;
    [key: string]: unknown;
  }>;
  party?: {
    state?: string | null;
    label?: string | null;
    primary?: string | null;
    secondary?: string | null;
    masked?: boolean;
    [key: string]: unknown;
  };
  timing?: {
    created_at?: string | null;
    starts_at?: string | null;
    expires_at?: string | null;
    redeemed_at?: string | null;
    terminal_at?: string | null;
    [key: string]: unknown;
  };
  terminal_control?: {
    can_expire?: boolean;
    can_cancel?: boolean;
    blocked_reason?: string | null;
    status?: string | null;
    [key: string]: unknown;
  };
  owner?: string | null;
  last_activity?: string | null;
  attention?: {
    key?: string | null;
    label?: string | null;
    message?: string | null;
    tone?: string | null;
    [key: string]: unknown;
  } | null;
  created_at?: string | null;
  expires_at?: string | null;
  actions?: CockpitPayCodeRowAction[];
  [key: string]: unknown;
};

export type CockpitPayCodeExplorerReadModel = {
  status: string;
  authorized?: boolean;
  query?: string | null;
  status_filter?: string | null;
  stats?: CockpitPayCodeExplorerStats;
  filters?: CockpitPayCodeExplorerFilter[];
  records?: CockpitPayCodeExplorerReadModelRecord[];
  redactions?: CockpitReadModelRedactions;
};

export type CockpitPayCodeExplorerPageProps = CockpitHeaderPageProps & {
  can?: CockpitPageAuthorization;
  pay_codes_read_model?: CockpitPayCodeExplorerReadModel;
  campaign_navigation_context?: CockpitCampaignNavigationContext;
  activity_navigation_context?: CockpitActivityNavigationContext;
  read_model?: CockpitReadModelBundle;
};

export type CockpitDistributionChannel = {
  key: string;
  label: string;
  status: string;
  helper: string;
  metadata?: Record<string, unknown>;
};

export type CockpitPrintTemplate = {
  key: string;
  label: string;
  format: string;
  helper: string;
};

export type CockpitShareAsset = {
  key: string;
  label: string;
  value: string;
  helper: string;
};

export type CockpitDistributionMetric = {
  key: string;
  label: string;
  value: string;
  helper: string;
  metadata?: Record<string, unknown>;
};

export type CockpitDistributionAction = {
  key: string;
  label: string;
  disabled: boolean;
  reason: string;
  metadata?: Record<string, unknown>;
};

export type CockpitDistributionWorkspaceItem = {
  key: string;
  label: string;
  status: string;
  description: string;
  read_only?: boolean;
  available?: boolean;
  source?: string | null;
  href?: string | null;
  metadata?: Record<string, unknown>;
};

export type CockpitDistributionWorkspaceReadModel = {
  schema?: string;
  status: string;
  authorized?: boolean;
  code?: string | null;
  summary?: Record<string, unknown>;
  distribution_links?: Record<string, unknown>;
  share_assets?: CockpitDistributionWorkspaceItem[];
  channels?: CockpitDistributionWorkspaceItem[];
  print_templates?: CockpitDistributionWorkspaceItem[];
  analytics?: CockpitDistributionWorkspaceItem[];
  actions?: CockpitDistributionWorkspaceItem[];
  redactions?: CockpitReadModelRedactions;
  [key: string]: unknown;
};

export type CockpitDistributionWorkspacePageProps = CockpitHeaderPageProps & {
  context?: {
    code?: string | null;
  };
  can?: CockpitPageAuthorization;
  redaction?: CockpitReadModelRedactions & {
    policy?: string;
  };
  read_model?: CockpitReadModelBundle;
  campaign_navigation_context?: CockpitCampaignNavigationContext;
  distribution_workspace_read_model?: CockpitDistributionWorkspaceReadModel;
};
