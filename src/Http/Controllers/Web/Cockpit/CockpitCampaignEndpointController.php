<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LBHurtado\XCampaign\Contracts\EndpointCampaignRepository;
use LBHurtado\XChange\Actions\Campaigns\ProvisionCampaignPaymentQr;
use LBHurtado\XChange\Actions\Campaigns\SetCampaignPaymentMonitoring;
use LBHurtado\XChange\Actions\Leads\CreateLeadCampaign;
use LBHurtado\XChange\Contracts\AuditLoggerContract;
use LBHurtado\XChange\Enums\CampaignEntryMode;
use LBHurtado\XChange\Enums\CampaignPaymentAmountMode;
use LBHurtado\XChange\Enums\CampaignPaymentMonitoringMode;
use LBHurtado\XChange\Http\Requests\Web\Cockpit\StoreCampaignEndpointRequest;
use LBHurtado\XChange\Http\Requests\Web\Cockpit\UpdateCampaignEndpointTemplateRequest;
use LBHurtado\XChange\Http\Requests\Web\Cockpit\UpdateCampaignPaymentMonitoringRequest;
use LBHurtado\XChange\Models\CampaignPaymentQrBinding;
use LBHurtado\XChange\Models\CampaignPaymentRecognition;
use LBHurtado\XChange\Models\CampaignWorkflowPublication;
use LBHurtado\XChange\Models\LeadCampaign;
use LBHurtado\XChange\Models\PayCodeTemplate;
use LBHurtado\XChange\Services\Campaigns\CollectionShirtClaim;
use LBHurtado\XChange\Services\Commercial\PayCodeCommercialQuoteService;
use LBHurtado\XChange\Services\Leads\LeadCampaignTemplateVersionId;
use LBHurtado\XChange\Services\Settlement\CampaignWorkflowPublicationResolver;

final class CockpitCampaignEndpointController extends Controller
{
    public function __construct(private readonly EndpointCampaignRepository $endpoints) {}

    public function store(
        StoreCampaignEndpointRequest $request,
        CreateLeadCampaign $createLeadCampaign,
        PayCodeCommercialQuoteService $quotes,
    ): RedirectResponse {
        $owner = $request->user();
        $validated = $request->validated();

        $template = PayCodeTemplate::query()
            ->where('owner_type', $owner instanceof Model ? $owner->getMorphClass() : $owner::class)
            ->where('owner_id', (string) $owner->getAuthIdentifier())
            ->whereKey($validated['pay_code_template_id'])
            ->firstOrFail();

        $usageProfiles = (array) config('x-change.campaigns.usage_profiles', []);
        $usageProfile = (array) data_get($usageProfiles, (string) $validated['usage_key'], []);

        $amount = $validated['collection_amount'] ?? null;
        $collection = $amount === null ? [] : [
            'entry_mode' => CampaignEntryMode::ReusablePaymentQr->value,
            'collection_amount_minor' => (int) round((float) $amount * 100),
            'claim_delivery' => $validated['claim_delivery'] ?? 'automatic_sms',
        ];

        if ($request->boolean('settlement_pay_code')) {
            $collection['settlement_pay_code'] = [
                'destination' => $validated['settlement_destination'] ?? null,
            ];
        }

        if ($request->filled('qr_merchant_name')) {
            $collection['qr_merchant_name'] = $validated['qr_merchant_name'];
        }

        if ($request->filled('shirt_colors')) {
            if ($amount === null || ! config('x-change.campaigns.shirt_claim.enabled', false)) {
                throw ValidationException::withMessages([
                    'shirt_colors' => 'Shirt details require an enabled fixed-amount collection campaign.',
                ]);
            }

            $shirt = CollectionShirtClaim::choices($validated['shirt_colors'], $validated['shirt_sizes'], $validated['shirt_default_color'] ?? null, $validated['shirt_default_size'] ?? null);
            CollectionShirtClaim::quote(CollectionShirtClaim::instructions('PHP', '09170000000', ['shirt_claim' => $shirt]), $quotes);
            CollectionShirtClaim::quote(CollectionShirtClaim::instructions('PHP', null, ['shirt_claim' => $shirt]), $quotes);
            $collection['shirt_claim'] = $shirt;
        }

        $campaign = $createLeadCampaign->handle($owner, $template, [
            ...$validated,
            'settings' => [
                ...$collection,
                'usage_key' => (string) $validated['usage_key'],
                'usage_label' => (string) data_get($usageProfile, 'label', $validated['usage_key']),
                'capabilities' => array_values(array_unique((array) ($validated['capabilities'] ?? []))),
                'entry_point' => (string) data_get($usageProfile, 'entry_point', 'public_qr_link'),
                'person_type' => (string) data_get($usageProfile, 'person_type', 'participant'),
                'pay_code_generation' => (string) data_get($usageProfile, 'pay_code_generation', 'on_scan'),
                'limits' => [
                    'budget_cap_minor' => $validated['budget_cap_minor'] ?? null,
                ],
                'availability' => [
                    'starts_at' => $validated['starts_at'] ?? null,
                    'daily_window_start' => $validated['daily_window_start'] ?? null,
                    'daily_window_end' => $validated['daily_window_end'] ?? null,
                    'timezone' => $validated['timezone'] ?? config('app.timezone', 'UTC'),
                ],
            ],
        ]);

        return to_route('x-change.cockpit.campaigns.index')
            ->with('campaign_notice', sprintf('%s is ready to share.', $campaign->title));
    }

    public function pause(
        Request $request,
        string $campaign,
        AuditLoggerContract $audit,
        SetCampaignPaymentMonitoring $monitoring,
    ): RedirectResponse {
        $endpoint = $this->endpointForOwner($request, $campaign);

        DB::transaction(function () use ($endpoint, $request, $audit, $monitoring): void {
            $binding = CampaignPaymentQrBinding::query()
                ->with('monitoringControl')
                ->where('endpoint_campaign_id', $endpoint->getKey())
                ->lockForUpdate()
                ->first();

            if ($binding?->monitoringControl?->mode === CampaignPaymentMonitoringMode::Live) {
                $monitoring->handle(
                    binding: $binding,
                    mode: CampaignPaymentMonitoringMode::Paused,
                    expectedGeneration: $binding->monitoringControl->generation,
                    reason: 'campaign_paused',
                    actorType: $request->user() instanceof Model ? $request->user()->getMorphClass() : $request->user()::class,
                    actorId: (string) $request->user()->getAuthIdentifier(),
                );
            }

            $this->setEndpointStatus($endpoint, 'paused', $request, $audit);
        });

        return to_route('x-change.cockpit.campaigns.index')
            ->with('campaign_notice', sprintf('%s is paused. Existing Pay Codes remain untouched.', $endpoint->title));
    }

    public function updatePaymentMonitoring(
        UpdateCampaignPaymentMonitoringRequest $request,
        string $campaign,
        SetCampaignPaymentMonitoring $monitoring,
        AuditLoggerContract $audit,
    ): RedirectResponse {
        $endpoint = $this->endpointForOwner($request, $campaign);
        $binding = CampaignPaymentQrBinding::query()
            ->where('endpoint_campaign_id', $endpoint->getKey())
            ->firstOrFail();
        $validated = $request->validated();
        $mode = CampaignPaymentMonitoringMode::from($validated['mode']);
        $reason = filled($validated['reason'] ?? null)
            ? (string) $validated['reason']
            : 'operator_'.$mode->value;
        $owner = $request->user();

        try {
            $control = $monitoring->handle(
                binding: $binding,
                mode: $mode,
                expectedGeneration: (int) $validated['expected_generation'],
                reason: $reason,
                actorType: $owner instanceof Model ? $owner->getMorphClass() : $owner::class,
                actorId: (string) $owner->getAuthIdentifier(),
            );
        } catch (\DomainException|\LogicException $exception) {
            throw ValidationException::withMessages([
                'payment_monitoring' => $exception->getMessage(),
            ]);
        }

        $audit->log('campaign.payment_monitoring.changed', [
            'campaign_reference' => $endpoint->reference,
            'payment_qr_binding_reference' => $binding->reference,
            'mode' => $control->mode->value,
            'generation' => $control->generation,
            'reason' => $control->transition_reason,
            'actor_type' => $owner instanceof Model ? $owner->getMorphClass() : $owner::class,
            'actor_id' => (string) $owner->getAuthIdentifier(),
        ]);

        return to_route('x-change.cockpit.campaigns.index')
            ->with('campaign_notice', sprintf(
                '%s payment monitoring is %s.',
                $endpoint->title,
                $mode === CampaignPaymentMonitoringMode::Live ? 'live' : 'paused',
            ));
    }

    public function provisionPaymentQr(
        Request $request,
        string $campaign,
        ProvisionCampaignPaymentQr $provision,
        CampaignWorkflowPublicationResolver $publications,
    ): RedirectResponse {
        $endpoint = $this->endpointForOwner($request, $campaign);
        $publication = $publications->forCampaignRevision($endpoint, (string) $endpoint->active_template_version_id);
        $premiumMinor = $publication === null
            ? data_get($endpoint->settings, 'scenario_run.product.premium_minor')
            : $publication['plan']['premium_minor'];
        $amount = data_get($endpoint->settings, 'collection_amount_minor', $premiumMinor);
        $fixedAmountMinor = is_numeric($amount) ? (int) $amount : null;

        $provision->handle(
            owner: $request->user(),
            campaign: $endpoint,
            amountMode: $fixedAmountMinor === null
                ? CampaignPaymentAmountMode::Open
                : CampaignPaymentAmountMode::Fixed,
            fixedAmountMinor: $fixedAmountMinor,
            availableFrom: $endpoint->created_at?->toImmutable(),
            availableUntil: $endpoint->expires_at?->toImmutable(),
            permittedPaymentRules: [
                'allowed_rails' => ['INSTAPAY'],
            ],
        );

        return to_route('x-change.cockpit.campaigns.index')
            ->with('campaign_notice', sprintf('%s QR Ph is ready to display and print.', $endpoint->title));
    }

    public function assignPayment(Request $request, string $campaign, string $payment): RedirectResponse
    {
        $endpoint = $this->endpointForOwner($request, $campaign);
        abort_unless(data_get($endpoint->settings, 'collection_amount_minor') !== null, 404);

        $recognition = CampaignPaymentRecognition::query()
            ->where('reference', $payment)
            ->whereHas('binding', fn ($binding) => $binding->where('endpoint_campaign_id', $endpoint->getKey()))
            ->firstOrFail();
        abort_if(data_get($recognition->binding?->permitted_payment_rules, 'shirt_claim') !== null, 404);

        $data = $request->validate(['participant_name' => ['required', 'string', 'max:120']]);

        DB::table('x_change_campaign_payment_assignments')->upsert([
            'recognition_id' => $recognition->getKey(),
            'participant_name' => encrypt($data['participant_name']),
            'updated_at' => now(),
        ], ['recognition_id'], ['participant_name', 'updated_at']);

        return back()->with('campaign_notice', 'Payment assigned.');
    }

    public function resume(Request $request, string $campaign, AuditLoggerContract $audit): RedirectResponse
    {
        $endpoint = $this->endpointForOwner($request, $campaign);
        $this->setEndpointStatus($endpoint, 'active', $request, $audit);

        return to_route('x-change.cockpit.campaigns.index')
            ->with('campaign_notice', sprintf('%s is open again.', $endpoint->title));
    }

    public function updateTemplate(
        UpdateCampaignEndpointTemplateRequest $request,
        string $campaign,
        AuditLoggerContract $audit,
        LeadCampaignTemplateVersionId $templateVersions,
    ): RedirectResponse {
        $endpoint = $this->endpointForOwner($request, $campaign);
        if (data_get($endpoint->settings, 'workflow_publication') !== null
            || CampaignWorkflowPublication::query()->where('endpoint_campaign_id', $endpoint->getKey())->exists()) {
            throw ValidationException::withMessages([
                'template' => 'Published workflow revisions are immutable. Prepare a new workflow draft.',
            ]);
        }
        $owner = $request->user();
        $validated = $request->validated();

        $template = PayCodeTemplate::query()
            ->where('owner_type', $owner instanceof Model ? $owner->getMorphClass() : $owner::class)
            ->where('owner_id', (string) $owner->getAuthIdentifier())
            ->where('status', 'active')
            ->whereKey($validated['pay_code_template_id'])
            ->firstOrFail();

        $previousTemplate = $endpoint->payCodeTemplate()->first();
        $previousTemplateVersion = $endpoint->active_template_version_id;
        $newTemplateVersion = $templateVersions->forTemplate($template);

        if (
            (string) $endpoint->pay_code_template_id === (string) $template->getKey()
            && (string) $previousTemplateVersion === $newTemplateVersion
        ) {
            return to_route('x-change.cockpit.campaigns.index')
                ->with('campaign_notice', sprintf('%s is already using that template for future starts.', $endpoint->title));
        }

        $endpoint->forceFill([
            'pay_code_template_id' => $template->getKey(),
            'active_template_version_id' => $newTemplateVersion,
        ])->save();

        $endpoint->refresh();

        $audit->log('campaign.endpoint.template_version_changed', [
            'campaign_reference' => $endpoint->reference,
            'previous_template_id' => $previousTemplate?->getKey(),
            'previous_template_reference' => $previousTemplate?->reference,
            'previous_template_version_id' => $previousTemplateVersion,
            'template_id' => $template->getKey(),
            'template_reference' => $template->reference,
            'template_version_id' => $newTemplateVersion,
            'actor_type' => $owner instanceof Model ? $owner->getMorphClass() : $owner::class,
            'actor_id' => (string) $owner->getAuthIdentifier(),
        ]);

        return to_route('x-change.cockpit.campaigns.index')
            ->with('campaign_notice', sprintf('%s will use %s for future starts. Existing Pay Codes remain untouched.', $endpoint->title, $template->name));
    }

    private function endpointForOwner(Request $request, string $reference): LeadCampaign
    {
        $owner = $request->user();

        return LeadCampaign::query()
            ->where('owner_type', $owner instanceof Model ? $owner->getMorphClass() : $owner::class)
            ->where('owner_id', (string) $owner->getAuthIdentifier())
            ->where('reference', $reference)
            ->firstOrFail();
    }

    private function setEndpointStatus(
        LeadCampaign $campaign,
        string $status,
        Request $request,
        AuditLoggerContract $audit,
    ): void {
        if ($campaign->status === $status) {
            return;
        }

        $previous = $campaign->status;
        $campaign->forceFill(['status' => $status])->save();

        $audit->log('campaign.endpoint.status_changed', [
            'campaign_reference' => $campaign->reference,
            'previous_status' => $previous,
            'status' => $status,
            'actor_type' => $request->user() instanceof Model ? $request->user()->getMorphClass() : $request->user()::class,
            'actor_id' => (string) $request->user()->getAuthIdentifier(),
        ]);
    }
}
