<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use LBHurtado\EmiCore\Enums\FundingAddressPurpose;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XCampaign\Contracts\CampaignWorksheetImportRepository;
use LBHurtado\XCampaign\Contracts\CampaignWorksheetIntakeRepository;
use LBHurtado\XCampaign\Contracts\CampaignWorksheetRepository;
use LBHurtado\XCampaign\Contracts\EndpointCampaignRepository;
use LBHurtado\XCampaign\Data\CampaignWorksheetData;
use LBHurtado\XCampaign\Data\CampaignWorksheetImportData;
use LBHurtado\XCampaign\Data\CampaignWorksheetIntakeData;
use LBHurtado\XCampaign\Data\CampaignWorksheetRowData;
use LBHurtado\XCampaign\Data\CampaignWorksheetSummaryData;
use LBHurtado\XCampaign\Models\CampaignWorksheet;
use LBHurtado\XCampaign\Models\CampaignWorksheetAuthorization;
use LBHurtado\XCampaign\Models\CampaignWorksheetFulfillment;
use LBHurtado\XCampaign\ReadModels\EndpointCampaignSummary;
use LBHurtado\XChange\Contracts\ClaimUrlQrRendererContract;
use LBHurtado\XChange\Enums\CampaignPaymentMonitoringMode;
use LBHurtado\XChange\Enums\FundingAddressStatus;
use LBHurtado\XChange\Enums\PaymentAttemptStatus;
use LBHurtado\XChange\Enums\StandingFundingAddressSyncStatus;
use LBHurtado\XChange\Enums\StandingFundingRuntimeMode;
use LBHurtado\XChange\Http\Requests\Web\Cockpit\CreateCampaignWorksheetRequest;
use LBHurtado\XChange\Http\Requests\Web\Cockpit\CreateCampaignWorksheetRowRequest;
use LBHurtado\XChange\Models\CampaignDeliveryAttempt;
use LBHurtado\XChange\Models\CampaignDisplaySession;
use LBHurtado\XChange\Models\CampaignPaymentQrBinding;
use LBHurtado\XChange\Models\CampaignPaymentRecognition;
use LBHurtado\XChange\Models\LeadCampaign;
use LBHurtado\XChange\Models\PayCodeTemplate;
use LBHurtado\XChange\Models\StandingFundingRuntimeControl;
use LBHurtado\XChange\Models\VoucherClaim;
use LBHurtado\XChange\Services\Cockpit\CampaignPaymentEvidenceAttentionReadModel;
use LBHurtado\XChange\Services\Cockpit\CampaignPaymentProgressReadModel;
use LBHurtado\XChange\Services\Cockpit\CampaignWorkflowDraftEditor;
use LBHurtado\XChange\Services\Configuration\InstructionCapabilityReadinessRegistry;
use LBHurtado\XChange\Services\Configuration\InstructionCapabilityRequirementResolver;
use LBHurtado\XFeedback\Models\FeedbackDeliveryRecord;
use Throwable;

class CockpitCampaignWorksheetController extends Controller
{
    public function __construct(
        private readonly CampaignWorksheetRepository $worksheets,
        private readonly CampaignWorksheetImportRepository $imports,
        private readonly CampaignWorksheetIntakeRepository $intakes,
        private readonly InstructionCapabilityReadinessRegistry $instructionCapabilities,
        private readonly InstructionCapabilityRequirementResolver $instructionCapabilityRequirements,
        private readonly ClaimUrlQrRendererContract $claimUrlQrRenderer,
        private readonly EndpointCampaignRepository $endpoints,
        private readonly EndpointCampaignSummary $endpointSummary,
        private readonly CampaignPaymentEvidenceAttentionReadModel $paymentEvidenceAttention,
        private readonly CampaignPaymentProgressReadModel $paymentProgress,
    ) {}

    public function index(Request $request, CampaignWorkflowDraftEditor $workflowDrafts): Response
    {
        $owner = $request->user();

        return Inertia::render('x-change/cockpit/Campaigns', [
            'worksheets' => $this->summariesFor($owner),
            'active_intake' => $this->activeIntakeFor($owner),
            'campaign_usage_profiles' => $this->usageProfiles(),
            'endpoint_capabilities' => $this->endpointCapabilities(),
            'pay_code_templates' => $this->payCodeTemplatesFor($owner),
            'endpoint_campaigns' => $this->endpointCampaignsFor($owner),
            'workflow_drafts' => $workflowDrafts->for($owner),
            'commercial_pay_code_scenario_runner_enabled' => (bool) config(
                'x-change.lifecycle.commercial_pay_code.browser_enabled',
                ! app()->isProduction(),
            ),
            'endpoint_campaign_form' => [
                'action_url' => route('x-change.cockpit.campaigns.endpoints.store'),
                'default_timezone' => config('app.timezone', 'UTC'),
                'shirt_claim_enabled' => (bool) config('x-change.campaigns.shirt_claim.enabled', false),
            ],
        ]);
    }

    public function store(CreateCampaignWorksheetRequest $request): RedirectResponse
    {
        $owner = $request->user();
        $validated = $request->validated();
        $worksheet = $this->worksheets->put(new CampaignWorksheetData(
            reference: null,
            ownerType: $this->ownerType($owner),
            ownerId: (string) $owner->getAuthIdentifier(),
            profile: $validated['profile'],
            name: $validated['name'],
            metadata: $validated['profile'] === 'gaming'
                ? ['gaming' => ['event_reference' => $validated['event_reference']]]
                : [],
            instructionBlueprint: $validated['profile'] === 'gaming'
                ? ['rider' => ['message' => 'Gaming payout '.$validated['event_reference']]]
                : [],
            fulfillmentMode: $validated['fulfillment_mode'],
            deliveryPlan: $validated['delivery_plan'],
        ));

        return to_route('x-change.cockpit.campaigns.index')
            ->with('campaign_notice', sprintf('%s is ready for beneficiary entries.', $worksheet->name));
    }

    public function show(Request $request, string $worksheet): Response
    {
        $worksheetReadModel = $this->worksheetFor($worksheet, $request->user());

        return Inertia::render('x-change/cockpit/CampaignWorksheet', [
            'worksheet' => $worksheetReadModel,
            'imports' => $this->importsFor($worksheet, $request->user()),
            'fulfillment_summary' => $this->fulfillmentSummaryFor($worksheet, $request->user()),
            'authorization' => $this->authorizationFor($worksheet, $request->user()),
            'fulfillments' => $this->fulfillmentsFor($worksheet, $request->user()),
            'direct_bank_transfer_enabled' => (bool) config('x-change.campaigns.netbank_dispatch.enabled', false),
            'onboarding_otp_required' => (bool) config('x-change.onboarding.voucher.require_otp', false),
            'delivery' => $this->deliveryFor($worksheet, $request->user()),
            'instruction_capabilities' => $this->instructionCapabilities->sanitized(),
            'instruction_capability_blockers' => $this->instructionCapabilityBlockers(
                (array) data_get($worksheetReadModel, 'instruction_blueprint', []),
            ),
        ]);
    }

    /**
     * @param  array<string, mixed>  $instructions
     * @return list<string>
     */
    private function instructionCapabilityBlockers(array $instructions): array
    {
        return collect($this->instructionCapabilityRequirements->forInstructions($instructions))
            ->map(fn (string $key) => $this->instructionCapabilities->find($key))
            ->filter(fn ($capability): bool => $capability !== null && ! $capability->issuanceAllowed)
            ->map(fn ($capability): string => $capability->reason ?? sprintf('%s is unavailable.', $capability->label))
            ->values()
            ->all();
    }

    public function destroy(Request $request, string $worksheet): RedirectResponse
    {
        $owner = $request->user();
        $campaign = $this->worksheets->findForOwner(
            $worksheet,
            $this->ownerType($owner),
            (string) $owner->getAuthIdentifier(),
        );
        abort_unless($campaign instanceof CampaignWorksheetData, 404);
        if ($campaign->status !== 'draft') {
            return to_route('x-change.cockpit.campaigns.index')
                ->withErrors(['campaign' => 'Only a draft Campaign may be deleted.']);
        }

        try {
            $this->worksheets->deleteDraft(
                $worksheet,
                $this->ownerType($owner),
                (string) $owner->getAuthIdentifier(),
            );
        } catch (InvalidArgumentException $exception) {
            return to_route('x-change.cockpit.campaigns.index')
                ->withErrors(['campaign' => $exception->getMessage()]);
        }

        return to_route('x-change.cockpit.campaigns.index')
            ->with('campaign_notice', sprintf('%s was deleted.', $campaign->name));
    }

    public function addRow(
        CreateCampaignWorksheetRowRequest $request,
        string $worksheet,
    ): RedirectResponse {
        $owner = $request->user();
        $validated = $request->validated();
        $campaign = $this->worksheets->appendRow(
            $worksheet,
            $this->ownerType($owner),
            (string) $owner->getAuthIdentifier(),
            new CampaignWorksheetRowData(
                reference: null,
                ordinal: 0,
                beneficiary: array_filter([
                    'name' => $validated['name'] ?: null,
                    'mobile' => $validated['mobile'] ?: null,
                    'bank_account' => $validated['bank_account'] ?: null,
                    'bank_code' => $validated['bank_code'] ?: null,
                    'email' => $validated['email'] ?: null,
                    'remarks' => $validated['remarks'] ?: null,
                    'external_reference' => $validated['external_reference'] ?: null,
                ]),
                amountMinor: $validated['amount_minor'],
                deliveryPreference: $validated['delivery_preference'],
            ),
        );

        return to_route('x-change.cockpit.campaigns.show', $campaign->reference)
            ->with('campaign_notice', 'Beneficiary added to the draft worksheet.');
    }

    /**
     * @return array<int, array<string, int|string|null|array<int, string>>>
     */
    private function summariesFor(mixed $owner): array
    {
        return array_map(
            fn (CampaignWorksheetSummaryData $worksheet): array => [
                'reference' => $worksheet->reference,
                'profile' => $worksheet->profile,
                'name' => $worksheet->name,
                'currency' => $worksheet->currency,
                'status' => $worksheet->status,
                'fulfillment_mode' => $worksheet->fulfillmentMode,
                'delivery_plan' => $worksheet->deliveryPlan,
                'beneficiary_count' => $worksheet->beneficiaryCount,
                'principal_minor' => $worksheet->principalMinor,
                'updated_at' => $worksheet->updatedAt,
            ],
            $this->worksheets->summariesForOwner(
                $this->ownerType($owner),
                (string) $owner->getAuthIdentifier(),
            ),
        );
    }

    private function ownerType(mixed $owner): string
    {
        return $owner instanceof Model ? $owner->getMorphClass() : $owner::class;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function usageProfiles(): array
    {
        return collect((array) config('x-change.campaigns.usage_profiles', []))
            ->map(fn (array $profile, string $key): array => [
                'key' => $key,
                'label' => (string) ($profile['label'] ?? $key),
                'description' => (string) ($profile['description'] ?? ''),
                'entry_point' => (string) ($profile['entry_point'] ?? 'operator_defined'),
                'person_type' => (string) ($profile['person_type'] ?? 'participant'),
                'pay_code_generation' => (string) ($profile['pay_code_generation'] ?? 'operator_defined'),
                'default_capabilities' => array_values((array) ($profile['default_capabilities'] ?? [])),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    private function endpointCapabilities(): array
    {
        return collect((array) config('x-change.campaigns.endpoint_capabilities', []))
            ->map(fn (string $label, string $key): array => [
                'key' => $key,
                'label' => $label,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function payCodeTemplatesFor(mixed $owner): array
    {
        return PayCodeTemplate::query()
            ->where('owner_type', $this->ownerType($owner))
            ->where('owner_id', (string) $owner->getAuthIdentifier())
            ->where('status', 'active')
            ->latest('updated_at')
            ->limit(50)
            ->get()
            ->map(fn (PayCodeTemplate $template): array => [
                'id' => $template->getKey(),
                'reference' => $template->reference,
                'name' => $template->name,
                'description' => $template->description,
                'amount_minor' => $this->templateAmountMinor($template),
                'currency' => (string) data_get($template->instructions_ciphertext, 'cash.currency', 'PHP'),
                'flow_type' => (string) data_get(
                    $template->instructions_ciphertext,
                    'voucher_type',
                    data_get($template->instructions_ciphertext, 'flow_type', 'disbursable'),
                ),
                'input_fields' => array_values((array) data_get($template->instructions_ciphertext, 'inputs.fields', [])),
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectionPayments(LeadCampaign $campaign, ?CampaignPaymentQrBinding $binding): array
    {
        if ($binding === null) {
            return [];
        }

        $table = (new CampaignPaymentRecognition)->getTable();

        $payments = DB::table($table.' as payment')
            ->leftJoin('x_change_collection_payment_pay_codes as completion', 'completion.recognition_id', '=', 'payment.id')
            ->leftJoin((new Voucher)->getTable().' as voucher', 'voucher.id', '=', 'completion.voucher_id')
            ->leftJoin('x_change_campaign_payment_assignments as assignment', 'assignment.recognition_id', '=', 'payment.id')
            ->where('payment.campaign_payment_qr_binding_id', $binding->getKey())
            ->orderBy('payment.id')
            ->get(['payment.reference', 'payment.gross_amount_minor', 'payment.recognized_at', 'assignment.participant_name', 'assignment.shirt_answers', 'completion.claimed_at', 'voucher.code as pay_code', 'voucher.metadata as voucher_metadata']);
        $smsStatuses = FeedbackDeliveryRecord::query()
            ->where('channel', 'sms')
            ->whereIn('correlation_id', $payments->map(fn (object $payment): string => 'collection-payment-claim:'.$payment->reference))
            ->pluck('status', 'correlation_id');

        return $payments->map(function (object $payment) use ($binding, $campaign, $smsStatuses): array {
            $metadata = json_decode((string) $payment->voucher_metadata, true);
            $mobileMissing = data_get($metadata, 'instructions.metadata.custom.collection_payment.settlement') === true
                && ! filled(data_get($metadata, 'instructions.cash.validation.mobile'));

            return [
                'reference' => $payment->reference,
                'amount_minor' => (int) $payment->gross_amount_minor,
                'recognized_at' => Carbon::parse($payment->recognized_at)->toIso8601String(),
                'shirt_claim' => is_array(data_get($binding->permitted_payment_rules, 'shirt_claim')),
                'shirt_answers' => $payment->shirt_answers === null ? null : decrypt($payment->shirt_answers),
                'participant_name' => $payment->participant_name === null ? null : decrypt($payment->participant_name),
                'pay_code' => $payment->pay_code,
                'pay_code_url' => $payment->pay_code === null ? null : route('x-change.cockpit.pay-codes.show', ['code' => $payment->pay_code]),
                'claimed' => $payment->claimed_at !== null,
                'claim_link_pending' => $mobileMissing,
                'claim_url' => ! $mobileMissing && $payment->pay_code !== null && $payment->claimed_at === null
                    ? route('x-change.claim.show', ['code' => $payment->pay_code])
                    : null,
                'claim_delivery' => data_get($binding->permitted_payment_rules, 'claim_delivery', 'automatic_sms'),
                'sms_status' => $smsStatuses->get('collection-payment-claim:'.$payment->reference),
                'assign_url' => route('x-change.cockpit.campaigns.endpoints.payments.assign', [
                    'campaign' => $campaign->reference,
                    'payment' => $payment->reference,
                ]),
            ];
        })->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function endpointCampaignsFor(mixed $owner): array
    {
        $campaigns = $this->endpoints->recentForOwner(
            $this->ownerType($owner),
            (string) $owner->getAuthIdentifier(),
        )
            ->load('payCodeTemplate');
        $paymentQrBindings = CampaignPaymentQrBinding::query()
            ->with(['campaign', 'monitoringControl', 'qrArtifact', 'standingFundingAddress.syncState'])
            ->whereIn('endpoint_campaign_id', $campaigns->modelKeys())
            ->get()
            ->keyBy('endpoint_campaign_id');
        $runtimeControls = StandingFundingRuntimeControl::query()
            ->whereIn('provider_code', $paymentQrBindings->pluck('provider_code')->unique()->values())
            ->get()
            ->keyBy('provider_code');
        $paymentScheduleEnabled = (bool) config(
            'x-change.campaigns.payment_monitoring.scheduled_sync_enabled',
            false,
        );
        $progress = $this->endpointProgressFor($campaigns);
        $paymentProgress = $this->paymentProgress->forCampaigns($campaigns);
        $attention = $this->paymentEvidenceAttention->forCampaigns($campaigns);
        $creator = $this->endpointCreatorFor($owner);

        return $campaigns
            ->map(function (LeadCampaign $campaign) use ($attention, $creator, $paymentProgress, $paymentQrBindings, $paymentScheduleEnabled, $progress, $runtimeControls): array {
                $publicUrl = route('x-change.leads.start', [
                    'merchant_slug' => $campaign->merchant_slug,
                    'endpoint_slug' => $campaign->endpoint_slug,
                ]);
                $paymentQrBinding = $paymentQrBindings->get($campaign->getKey());
                $paymentQrArtifact = $paymentQrBinding?->qrArtifact;
                $paymentQrPayload = $paymentQrArtifact?->payload_ciphertext;

                return [
                    ...$this->endpointSummary->forCampaign($campaign),
                    'public_url' => $publicUrl,
                    'qr_data_uri' => $this->qrFor($publicUrl),
                    'creator' => $creator,
                    'availability_state' => $this->endpointAvailabilityFor($campaign),
                    'progress' => $progress[$campaign->getKey()] ?? $this->emptyEndpointProgress($campaign),
                    'collection_payments' => data_get($campaign->settings, 'collection_amount_minor') === null
                        ? null
                        : $this->collectionPayments($campaign, $paymentQrBinding),
                    'payment_progress' => $paymentProgress[$campaign->getKey()] ?? null,
                    'payment_attention' => $attention[$campaign->getKey()] ?? null,
                    'entry_mode' => (string) data_get($campaign->settings, 'entry_mode', 'pay_code_on_open'),
                    'payment_qr' => $paymentQrBinding === null ? null : [
                        'reference' => $paymentQrBinding->reference,
                        'amount_mode' => $paymentQrBinding->amount_mode->value,
                        'fixed_amount_minor' => $paymentQrBinding->fixed_amount_minor,
                        'currency' => $paymentQrBinding->currency,
                        'qr_data_uri' => filled($paymentQrPayload)
                            ? sprintf('data:%s;base64,%s', $paymentQrArtifact->mime_type, $paymentQrPayload)
                            : null,
                        'generated_at' => $paymentQrArtifact?->generated_at?->toIso8601String(),
                    ],
                    'payment_monitoring' => $paymentQrBinding === null ? null : $this->paymentMonitoringFor(
                        binding: $paymentQrBinding,
                        runtime: $runtimeControls->get($paymentQrBinding->provider_code),
                        scheduleEnabled: $paymentScheduleEnabled,
                        needsAttention: isset($attention[$campaign->getKey()]),
                    ),
                    'actions' => [
                        'template_update_url' => data_get($campaign->settings, 'workflow_publication') === null
                            ? route('x-change.cockpit.campaigns.endpoints.template.update', $campaign->reference) : '',
                        'pause_url' => route('x-change.cockpit.campaigns.endpoints.pause', $campaign->reference),
                        'resume_url' => route('x-change.cockpit.campaigns.endpoints.resume', $campaign->reference),
                        'payment_qr_provision_url' => route('x-change.cockpit.campaigns.endpoints.payment-qr.store', $campaign->reference),
                        'payment_monitoring_url' => route('x-change.cockpit.campaigns.endpoints.payment-monitoring.update', $campaign->reference),
                    ],
                    'template' => $campaign->payCodeTemplate instanceof PayCodeTemplate ? [
                        'id' => $campaign->payCodeTemplate->getKey(),
                        'reference' => $campaign->payCodeTemplate->reference,
                        'name' => $campaign->payCodeTemplate->name,
                        'version_id' => $campaign->active_template_version_id,
                        'amount_minor' => $this->templateAmountMinor($campaign->payCodeTemplate),
                        'currency' => (string) data_get($campaign->payCodeTemplate->instructions_ciphertext, 'cash.currency', 'PHP'),
                    ] : null,
                ];
            })
            ->all();
    }

    /** @return array<string, mixed> */
    private function paymentMonitoringFor(
        CampaignPaymentQrBinding $binding,
        ?StandingFundingRuntimeControl $runtime,
        bool $scheduleEnabled,
        bool $needsAttention,
    ): array {
        $controlMode = $binding->monitoringControl?->mode ?? CampaignPaymentMonitoringMode::Paused;
        $address = $binding->standingFundingAddress;
        $addressState = $address?->syncState;
        $eligibilityReason = match (true) {
            $binding->campaign?->status !== 'active' => 'campaign_not_active',
            $binding->available_from?->isFuture() === true => 'binding_not_available',
            $binding->available_until?->isPast() === true => 'binding_not_available',
            $address?->purpose !== FundingAddressPurpose::Payment => 'not_payment_address',
            $address?->status !== FundingAddressStatus::Active => 'address_not_active',
            $addressState?->status === StandingFundingAddressSyncStatus::Quarantined => 'quarantined',
            $addressState?->status === StandingFundingAddressSyncStatus::Ambiguous => 'ambiguous',
            default => null,
        };
        $runtimeMode = $runtime?->mode ?? StandingFundingRuntimeMode::Disabled;
        $status = match (true) {
            $needsAttention => 'needs_attention',
            $controlMode === CampaignPaymentMonitoringMode::Paused => 'paused',
            $eligibilityReason !== null => 'unavailable',
            ! $scheduleEnabled => 'unavailable',
            ! $runtimeMode->admitsNewWork() => 'unavailable',
            $runtimeMode === StandingFundingRuntimeMode::Canary
                && $runtime?->canary_address_id !== $address?->getKey() => 'unavailable',
            default => 'live',
        };

        return [
            'status' => $status,
            'control_mode' => $controlMode->value,
            'generation' => $binding->monitoringControl?->generation ?? 0,
            'last_checked_at' => $address?->last_checked_at?->toIso8601String(),
            'eligibility_reason' => $eligibilityReason,
            'runtime_mode' => $runtimeMode->value,
            'schedule_enabled' => $scheduleEnabled,
        ];
    }

    /**
     * @param  Collection<int, LeadCampaign>  $campaigns
     * @return array<int|string, array{started: int, completed: int, in_progress: int, source: string}>
     */
    private function endpointProgressFor(Collection $campaigns): array
    {
        $ids = $campaigns->modelKeys();
        if ($ids === []) {
            return [];
        }

        $sessions = CampaignDisplaySession::query()
            ->with(['attempt', 'voucher'])
            ->whereIn('lead_campaign_id', $ids)
            ->get()
            ->groupBy('lead_campaign_id');

        return $campaigns->mapWithKeys(function (LeadCampaign $campaign) use ($sessions): array {
            $campaignSessions = $sessions->get($campaign->getKey(), collect());
            $completed = $campaignSessions
                ->filter(fn (CampaignDisplaySession $session): bool => $this->endpointSessionCompleted($campaign, $session))
                ->count();
            $started = (int) $campaign->usage_count;

            return [
                $campaign->getKey() => [
                    'started' => $started,
                    'completed' => min($completed, $started),
                    'in_progress' => max(0, $started - $completed),
                    'source' => $campaignSessions->isEmpty() ? 'starts' : 'display_sessions',
                ],
            ];
        })->all();
    }

    private function endpointSessionCompleted(LeadCampaign $campaign, CampaignDisplaySession $session): bool
    {
        $usage = (string) data_get($campaign->settings, 'usage_key', data_get($campaign->settings, 'kind', 'lead'));
        $capabilities = array_values((array) data_get($campaign->settings, 'capabilities', []));
        $collectsPayment = $usage === 'collection' || in_array('collection', $capabilities, true);

        if ($collectsPayment) {
            return $session->attempt?->status === PaymentAttemptStatus::Settled;
        }

        return $session->intake_completed_at !== null || $session->voucher?->redeemed_at !== null;
    }

    /**
     * @return array{started: int, completed: int, in_progress: int, source: string}
     */
    private function emptyEndpointProgress(LeadCampaign $campaign): array
    {
        $started = (int) $campaign->usage_count;

        return [
            'started' => $started,
            'completed' => 0,
            'in_progress' => $started,
            'source' => 'starts',
        ];
    }

    /**
     * @return array{name: string, type: string}
     */
    private function endpointCreatorFor(mixed $owner): array
    {
        return [
            'name' => filled($owner->name ?? null) ? (string) $owner->name : 'Account owner',
            'type' => $this->ownerType($owner),
        ];
    }

    /**
     * @return array{key: string, label: string, reason: string|null}
     */
    private function endpointAvailabilityFor(LeadCampaign $campaign): array
    {
        if ($campaign->status === 'paused') {
            return ['key' => 'paused', 'label' => 'Paused', 'reason' => 'New starts are paused.'];
        }

        if ($campaign->expires_at !== null && $campaign->expires_at->isPast()) {
            return ['key' => 'ended', 'label' => 'Ended', 'reason' => 'The end date has passed.'];
        }

        $availability = (array) data_get((array) $campaign->settings, 'availability', []);
        $timezone = (string) ($availability['timezone'] ?? config('app.timezone', 'UTC'));

        if (filled($availability['starts_at'] ?? null)) {
            $startsAt = Carbon::parse((string) $availability['starts_at'], $timezone);
            if ($startsAt->isFuture()) {
                return ['key' => 'scheduled', 'label' => 'Scheduled', 'reason' => 'Not open yet.'];
            }
        }

        if ($campaign->starts_limit !== null && (int) $campaign->usage_count >= (int) $campaign->starts_limit) {
            return ['key' => 'limit_reached', 'label' => 'Limit reached', 'reason' => 'The start limit has been reached.'];
        }

        $dailyStart = $availability['daily_window_start'] ?? null;
        $dailyEnd = $availability['daily_window_end'] ?? null;
        if (is_string($dailyStart) && is_string($dailyEnd)) {
            $now = Carbon::now($timezone);
            $current = $now->format('H:i');
            $isOpen = $dailyStart <= $dailyEnd
                ? $current >= $dailyStart && $current <= $dailyEnd
                : $current >= $dailyStart || $current <= $dailyEnd;

            if (! $isOpen) {
                return ['key' => 'outside_hours', 'label' => 'Outside hours', 'reason' => 'Closed by the daily schedule.'];
            }
        }

        if ($campaign->status === 'active') {
            return ['key' => 'open', 'label' => 'Open', 'reason' => 'Accepting new starts.'];
        }

        return ['key' => 'unavailable', 'label' => Str::headline($campaign->status), 'reason' => 'Not accepting new starts.'];
    }

    private function templateAmountMinor(PayCodeTemplate $template): int
    {
        return (int) data_get($template->instructions_ciphertext, 'cash.amount', 0);
    }

    private function qrFor(string $url): ?string
    {
        try {
            return $this->claimUrlQrRenderer->render($url);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function activeIntakeFor(mixed $owner): array
    {
        $intake = $this->intakes->activeForOwner(
            $this->ownerType($owner),
            (string) $owner->getAuthIdentifier(),
        );
        if (! $intake instanceof CampaignWorksheetIntakeData) {
            return [];
        }

        $validRows = collect($intake->rows)->where('status', 'valid');
        $invalidRows = collect($intake->rows)->where('status', 'invalid');

        return [
            'reference' => $intake->reference,
            'source_name' => $intake->sourceName,
            'source_format' => $intake->sourceFormat,
            'source_headers' => $intake->sourceHeaders,
            'source_sheet' => $intake->sourceSheet,
            'row_count' => $intake->rowCount,
            'mapping' => $intake->mapping,
            'suggestion' => $intake->suggestion,
            'valid_count' => $validRows->count(),
            'invalid_count' => $invalidRows->count(),
            'valid_principal_minor' => $validRows->sum(
                fn (array $row): int => (int) data_get($row, 'normalized.amount_minor', 0),
            ),
            'valid_source_rows' => $validRows->pluck('source_row')->map(fn (mixed $row): int => (int) $row)->values()->all(),
            'rows' => collect($intake->rows)->take(100)->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function worksheetFor(string $reference, mixed $owner): array
    {
        $worksheet = $this->worksheets->findForOwner(
            $reference,
            $this->ownerType($owner),
            (string) $owner->getAuthIdentifier(),
        );

        abort_unless($worksheet instanceof CampaignWorksheetData, 404);

        return [
            'reference' => $worksheet->reference,
            'profile' => $worksheet->profile,
            'name' => $worksheet->name,
            'event_reference' => data_get($worksheet->metadata, 'gaming.event_reference'),
            'currency' => $worksheet->currency,
            'status' => $worksheet->status,
            'fulfillment_mode' => $worksheet->fulfillmentMode,
            'delivery_plan' => $worksheet->deliveryPlan,
            'pay_code_template_reference' => $worksheet->payCodeTemplateReference,
            'instruction_blueprint' => $worksheet->instructionBlueprint,
            'instruction_blueprint_hash' => $worksheet->instructionBlueprintHash,
            'instruction_blueprint_schema' => $worksheet->instructionBlueprintSchema,
            'instruction_blueprint_revision' => $worksheet->instructionBlueprintRevision,
            'manifest_hash' => $worksheet->manifestHash,
            'rows' => array_map(fn (CampaignWorksheetRowData $row): array => [
                'reference' => $row->reference,
                'ordinal' => $row->ordinal,
                'beneficiary' => $row->beneficiary,
                'amount_minor' => $row->amountMinor,
                'delivery_preference' => $row->deliveryPreference,
                'status' => $row->status,
            ], $worksheet->rows),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function importsFor(string $reference, mixed $owner): array
    {
        return array_values(array_filter(array_map(function (CampaignWorksheetImportData $import): ?array {
            if ($import->status === 'discarded') {
                return null;
            }

            $unapplied = collect($import->stagedRows)->whereNull('applied_at');
            $valid = $unapplied->where('status', 'valid');
            $mapping = array_filter(
                $import->mapping,
                fn (string $key): bool => ! str_starts_with($key, '__'),
                ARRAY_FILTER_USE_KEY,
            );

            return [
                'reference' => $import->reference,
                'status' => $import->status,
                'source_format' => $import->sourceFormat,
                'source_sheet' => $import->sourceSheet,
                'source_headers' => $import->sourceHeaders,
                'row_count' => $import->rowCount,
                'valid_count' => count($import->validRows),
                'unapplied_valid_count' => $valid->count(),
                'invalid_count' => $unapplied->where('status', 'invalid')->count(),
                'valid_principal_minor' => $valid->sum(
                    fn (array $row): int => (int) data_get($row, 'normalized.amount_minor', 0),
                ),
                'validation_errors' => $import->validationErrors,
                'mapping' => $mapping,
                'default_wallet' => $import->mapping['__default_wallet'] ?? 'GCash',
                'default_delivery_preference' => $import->mapping['__default_delivery_preference'] ?? 'manual',
                'preview' => $unapplied->take(50)->values()->all(),
            ];
        }, $this->imports->forOwner(
            $reference,
            $this->ownerType($owner),
            (string) $owner->getAuthIdentifier(),
        ))));
    }

    /** @return array<string, int> */
    private function fulfillmentSummaryFor(string $reference, mixed $owner): array
    {
        $worksheet = CampaignWorksheet::query()
            ->where('reference', $reference)
            ->where('owner_type', $this->ownerType($owner))
            ->where('owner_id', (string) $owner->getAuthIdentifier())
            ->first();
        if (! $worksheet instanceof CampaignWorksheet) {
            return [];
        }

        return $worksheet->authorizations()
            ->withCount([
                'fulfillments as planned_count' => fn ($query) => $query->where('status', 'planned'),
                'fulfillments as issued_count' => fn ($query) => $query->where('status', 'issued'),
                'fulfillments as completed_count' => fn ($query) => $query->where('status', 'completed'),
                'fulfillments as recovery_required_count' => fn ($query) => $query->where('status', 'recovery_required'),
                'fulfillments as recovery_ready_count' => fn ($query) => $query->where('status', 'recovery_ready'),
                'fulfillments as executing_count' => fn ($query) => $query->where('status', 'executing'),
                'fulfillments as indeterminate_count' => fn ($query) => $query->where('status', 'provider_indeterminate'),
                'fulfillments as provider_ready_count' => fn ($query) => $query->where('status', 'awaiting_provider_dispatch'),
                'fulfillments as fallback_count' => fn ($query) => $query->where('status', 'fallback_planned'),
            ])
            ->latest('id')
            ->first()
            ?->only([
                'planned_count',
                'issued_count',
                'completed_count',
                'recovery_required_count',
                'recovery_ready_count',
                'executing_count',
                'indeterminate_count',
                'provider_ready_count',
                'fallback_count',
            ]) ?? [];
    }

    /** @return array<string, int|string|null> */
    private function authorizationFor(string $reference, mixed $owner): array
    {
        $authorization = $this->authorization($reference, $owner);

        if (! $authorization instanceof CampaignWorksheetAuthorization) {
            return [];
        }

        return [
            'reference' => (string) $authorization->reference,
            'status' => (string) $authorization->status,
            'approval_pay_code' => $authorization->approval_pay_code,
            'beneficiary_count' => (int) $authorization->beneficiary_count,
            'principal_minor' => (int) $authorization->principal_minor,
            'manifest_hash' => (string) $authorization->manifest_hash,
            'instruction_blueprint_hash' => $authorization->instruction_blueprint_hash,
            'instruction_summary' => $this->instructionSummary(
                $authorization->instruction_blueprint_ciphertext ?? [],
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $blueprint
     * @return array<string, mixed>
     */
    private function instructionSummary(array $blueprint): array
    {
        return [
            'purpose' => data_get($blueprint, 'rider.message'),
            'has_link' => filled(data_get($blueprint, 'rider.url')),
            'has_splash' => filled(data_get($blueprint, 'rider.splash')),
            'input_fields' => data_get($blueprint, 'inputs.fields', []),
            'feedback_channels' => data_get($blueprint, 'feedback.channels', []),
            'validations' => array_keys(array_filter(
                data_get($blueprint, 'validation', []),
                fn (mixed $value): bool => data_get($value, 'required') === true,
            )),
            'onboarding_mode' => data_get($blueprint, 'claim.onboarding.mode', 'if_required'),
            'expiry_days' => (int) data_get($blueprint, 'expiry_days', 7),
        ];
    }

    /** @return array<int, array<string, int|string|null>> */
    private function fulfillmentsFor(string $reference, mixed $owner): array
    {
        $authorization = $this->authorization($reference, $owner);

        if (! $authorization instanceof CampaignWorksheetAuthorization) {
            return [];
        }

        $fulfillments = $authorization->fulfillments()
            ->with('row')
            ->orderBy('id')
            ->limit(100)
            ->get();
        $payCodes = $fulfillments
            ->pluck('pay_code')
            ->filter(fn (mixed $code): bool => is_string($code) && trim($code) !== '')
            ->map(fn (string $code): string => trim($code))
            ->values();
        $claimStatusByCode = VoucherClaim::query()
            ->join('vouchers', 'vouchers.id', '=', 'voucher_claims.voucher_id')
            ->whereIn('vouchers.code', $payCodes)
            ->select(['vouchers.code', 'voucher_claims.status', 'voucher_claims.completed_at'])
            ->orderBy('voucher_claims.id')
            ->get()
            ->groupBy('code')
            ->map(fn ($claims) => [
                'status' => (string) $claims->last()->status,
                'completed_at' => $claims->last()->completed_at?->toIso8601String(),
            ]);
        $deliveryStatusByFulfillment = CampaignDeliveryAttempt::query()
            ->with('events')
            ->where('campaign_worksheet_authorization_id', $authorization->getKey())
            ->whereNotNull('campaign_worksheet_fulfillment_id')
            ->whereIn('campaign_worksheet_fulfillment_id', $fulfillments->pluck('id'))
            ->latest('id')
            ->get()
            ->groupBy('campaign_worksheet_fulfillment_id')
            ->map(function ($attempts): array {
                $attempt = $attempts->first();
                $lastEvent = $attempt?->events?->last();

                return [
                    'channel' => $attempt?->channel,
                    'status' => $lastEvent?->event_type ?? 'requested',
                    'safe_error_code' => $lastEvent?->safe_error_code,
                    'requested_at' => $attempt?->requested_at?->toIso8601String(),
                ];
            });

        return $fulfillments
            ->map(function (CampaignWorksheetFulfillment $fulfillment) use ($claimStatusByCode, $deliveryStatusByFulfillment): array {
                $beneficiary = $fulfillment->row?->beneficiary_ciphertext ?? [];
                $claim = $fulfillment->pay_code === null ? null : $claimStatusByCode->get($fulfillment->pay_code);
                $delivery = $deliveryStatusByFulfillment->get($fulfillment->getKey());

                return [
                    'reference' => (string) $fulfillment->reference,
                    'ordinal' => (int) ($fulfillment->row?->ordinal ?? 0),
                    'beneficiary' => (string) ($beneficiary['name'] ?? $beneficiary['mobile'] ?? $beneficiary['bank_account'] ?? 'Beneficiary'),
                    'amount_minor' => (int) ($fulfillment->row?->amount_minor ?? 0),
                    'mode' => (string) $fulfillment->mode,
                    'status' => (string) $fulfillment->status,
                    'monitor_label' => $this->fulfillmentMonitorLabel(
                        (string) $fulfillment->status,
                        is_array($claim) ? (string) ($claim['status'] ?? '') : null,
                        is_array($delivery) ? (string) ($delivery['status'] ?? '') : null,
                    ),
                    'provider_transfer_reference' => $fulfillment->provider_transfer_reference,
                    'pay_code' => $fulfillment->pay_code,
                    'claim_status' => is_array($claim) ? $claim['status'] : null,
                    'claim_completed_at' => is_array($claim) ? $claim['completed_at'] : null,
                    'delivery_status' => is_array($delivery) ? $delivery['status'] : null,
                    'delivery_channel' => is_array($delivery) ? $delivery['channel'] : null,
                    'delivery_requested_at' => is_array($delivery) ? $delivery['requested_at'] : null,
                    'delivery_safe_error_code' => is_array($delivery) ? $delivery['safe_error_code'] : null,
                ];
            })
            ->all();
    }

    private function fulfillmentMonitorLabel(
        string $status,
        ?string $claimStatus,
        ?string $deliveryStatus,
    ): string {
        if ($claimStatus === 'succeeded') {
            return 'Paid';
        }

        if ($status === 'completed') {
            return 'Paid';
        }

        if ($claimStatus === 'payout_retry_pending') {
            return 'Recovery claimed';
        }

        if ($deliveryStatus === 'completed') {
            return 'Recovery SMS sent';
        }

        if ($deliveryStatus === 'superseded') {
            return 'Recovery SMS superseded';
        }

        if ($deliveryStatus === 'queued' || $deliveryStatus === 'provider_queued') {
            return 'Recovery SMS queued';
        }

        return match ($status) {
            'planned' => 'Pending',
            'issued' => 'Pay Code issued',
            'executing' => 'Executing transfer',
            'provider_dispatched', 'awaiting_provider_dispatch' => 'Provider dispatched',
            'provider_indeterminate' => 'Provider review',
            'provider_dispatch_failed', 'recovery_required' => 'Recovery ready',
            'recovery_ready' => 'Recovery SMS ready',
            'fallback_planned' => 'Pay Code fallback planned',
            default => str($status)->replace('_', ' ')->title()->toString(),
        };
    }

    private function authorization(string $reference, mixed $owner): ?CampaignWorksheetAuthorization
    {
        $worksheet = CampaignWorksheet::query()
            ->where('reference', $reference)
            ->where('owner_type', $this->ownerType($owner))
            ->where('owner_id', (string) $owner->getAuthIdentifier())
            ->first();

        return $worksheet instanceof CampaignWorksheet
            ? $worksheet->authorizations()->latest('id')->first()
            : null;
    }

    /** @return array<string, mixed> */
    private function deliveryFor(string $reference, mixed $owner): array
    {
        $authorization = $this->authorization($reference, $owner);

        if (! $authorization instanceof CampaignWorksheetAuthorization) {
            return [
                'channels' => ['sms' => false, 'email' => false],
                'attempts' => [],
            ];
        }

        $latestBeneficiaryAttempts = [];
        $attempts = CampaignDeliveryAttempt::query()
            ->with(['events', 'fulfillment.row'])
            ->where('campaign_worksheet_authorization_id', $authorization->getKey())
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(function (CampaignDeliveryAttempt $attempt) use (&$latestBeneficiaryAttempts): array {
                $lastEvent = $attempt->events->last();
                $beneficiary = (array) ($attempt->fulfillment?->row?->beneficiary_ciphertext ?? []);
                $metadata = (array) $attempt->metadata;
                $purpose = (string) ($metadata['purpose'] ?? ($attempt->channel === 'export' ? 'beneficiary_export' : 'beneficiary_delivery'));
                $beneficiaryAttemptKey = $attempt->campaign_worksheet_fulfillment_id === null
                    ? null
                    : $attempt->campaign_worksheet_fulfillment_id.':'.$attempt->channel;
                $isLatestBeneficiaryAttempt = $beneficiaryAttemptKey !== null
                    && ! isset($latestBeneficiaryAttempts[$beneficiaryAttemptKey]);

                if ($beneficiaryAttemptKey !== null) {
                    $latestBeneficiaryAttempts[$beneficiaryAttemptKey] = true;
                }

                return [
                    'reference' => (string) $attempt->reference,
                    'channel' => (string) $attempt->channel,
                    'attempt_number' => (int) $attempt->attempt_number,
                    'retry_of_reference' => $attempt->retry_of_reference,
                    'purpose' => $purpose,
                    'beneficiary' => (string) ($beneficiary['name'] ?? ($purpose === 'officer_authorization' ? 'Approval officer' : 'Batch export')),
                    'pay_code' => $attempt->fulfillment?->pay_code,
                    'status' => (string) ($lastEvent?->event_type ?? 'requested'),
                    'safe_error_code' => $lastEvent?->safe_error_code,
                    'requested_at' => $attempt->requested_at?->toIso8601String(),
                    'can_retry' => in_array($lastEvent?->event_type, ['failed', 'blocked'], true)
                        && (bool) config("x-change.campaigns.delivery.{$attempt->channel}.enabled", false),
                    'can_resend' => $isLatestBeneficiaryAttempt
                        && $purpose === 'beneficiary_pay_code'
                        && $lastEvent?->event_type === 'completed'
                        && (bool) config("x-change.campaigns.delivery.{$attempt->channel}.enabled", false),
                ];
            })
            ->all();

        return [
            'channels' => [
                'sms' => (bool) config('x-change.campaigns.delivery.sms.enabled', false),
                'email' => (bool) config('x-change.campaigns.delivery.email.enabled', false),
            ],
            'attempts' => $attempts,
        ];
    }
}
