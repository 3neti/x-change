<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use LBHurtado\EmiCore\Enums\SettlementRail;
use LBHurtado\Voucher\Data\VoucherInstructionsData;
use LBHurtado\Voucher\Enums\RiderContentFormat;
use LBHurtado\Voucher\Enums\RiderStampArtworkSource;
use LBHurtado\Voucher\Enums\RiderStampArtworkTreatment;
use LBHurtado\Voucher\Enums\RiderStampClaimMarker;
use LBHurtado\Voucher\Enums\RiderStampClaimMarkerPosition;
use LBHurtado\Voucher\Enums\RiderStampCopySource;
use LBHurtado\Voucher\Enums\RiderStampFit;
use LBHurtado\Voucher\Enums\RiderStampPosition;
use LBHurtado\Voucher\Enums\RiderStampSource;
use LBHurtado\Voucher\Enums\RiderStampTheme;
use LBHurtado\XChange\Enums\CockpitPayeeKind;
use LBHurtado\XChange\Http\Requests\Concerns\SanitizesRiderSplashHtml;
use LBHurtado\XChange\Http\Requests\Concerns\ValidatesCockpitPayeePolicy;
use LBHurtado\XChange\Http\Requests\Concerns\ValidatesMinimumWithdrawalPolicy;
use LBHurtado\XChange\Services\RiderStampDesignRegistry;
use Propaganistas\LaravelPhone\Rules\Phone;

class GeneratePayCodeRequest extends FormRequest
{
    use SanitizesRiderSplashHtml;
    use ValidatesCockpitPayeePolicy;
    use ValidatesMinimumWithdrawalPolicy {
        after as minimumWithdrawalPolicyValidators;
    }

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            ...$this->minimumWithdrawalPolicyValidators(),
            ...$this->cockpitPayeePolicyValidators(),
            function (Validator $validator): void {
                if ($this->input('execution.schema') === 'voucher.execution.v2') {
                    foreach (['campaign'] as $field) {
                        if ($this->input($field) !== null) {
                            $validator->errors()->add($field, 'This v2 instruction is not supported for issuance.');
                        }
                    }
                }
                if ($this->routeIs('x-change.cockpit.quick-generate.store')) {
                    if ($this->isPayable() && $this->filled('slice_plan')) {
                        $validator->errors()->add('slice_plan', 'Collect Pay Codes use one collection target without release slices.');
                    }

                    if (in_array($this->input('voucher_type'), ['payable', 'settlement'], true) && $this->boolean('stored_value.enabled')) {
                        $validator->errors()->add('stored_value', 'Reusable balance is available only for Disburse Pay Codes.');
                    }

                    $location = $this->input('validation.location');

                    if (is_array($location) && ($location['required'] ?? false) === true) {
                        $latitude = $location['target_lat'] ?? null;
                        $longitude = $location['target_lng'] ?? null;
                        $radius = $location['radius_meters'] ?? null;

                        if (! is_numeric($latitude) || ! is_numeric($longitude)
                            || (float) $latitude < -90 || (float) $latitude > 90
                            || (float) $longitude < -180 || (float) $longitude > 180
                            || ((float) $latitude === 0.0 && (float) $longitude === 0.0)
                            || ! is_numeric($radius) || (int) $radius < 1 || (int) $radius > 100000
                        ) {
                            $validator->errors()->add('validation.location', 'Choose an allowed location and a radius from 1 to 100,000 meters.');
                        }
                    }

                    $window = $this->input('validation.time.window');

                    if (is_array($window) && (
                        ! isset($window['start_time'], $window['end_time'], $window['timezone'])
                        || $window['start_time'] === $window['end_time']
                        || ! in_array($window['timezone'], timezone_identifiers_list(), true)
                    )) {
                        $validator->errors()->add('validation.time.window', 'Choose different daily start and end times in a valid time zone.');
                    }
                }

                if ($this->isPayable()) {
                    $targetAmount = $this->input('target_amount')
                        ?? $this->input('cash.target_amount')
                        ?? $this->input('cash.amount')
                        ?? $this->input('amount');

                    if (is_numeric($targetAmount) && (float) $targetAmount > 0) {
                        return;
                    }

                    $validator->errors()->add(
                        'cash.amount',
                        'The amount to collect must be greater than zero for a payable Pay Code.',
                    );

                    return;
                }

                if ($this->input('voucher_type') === 'settlement') {
                    $targetAmount = $this->input('target_amount');

                    if (! is_numeric($targetAmount) || (float) $targetAmount <= 0) {
                        $validator->errors()->add(
                            'target_amount',
                            'The target value must be greater than zero for a settlement Pay Code.',
                        );
                    }
                }
            },
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cash' => ['required', 'array'],
            'cash.amount' => [
                'required',
                'numeric',
                Rule::when($this->isPayable() || ($this->input('voucher_type') === 'settlement'
                    && $this->input('execution.schema') === 'voucher.execution.v2'
                    && $this->input('execution.settlement.driver') === 'philhealth-bst'), ['min:0'], ['min:0.01']),
            ],
            'cash.currency' => ['required', 'string', 'max:10'],
            'cash.settlement_rail' => ['nullable', Rule::enum(SettlementRail::class)],
            'cash.slice_mode' => ['nullable', 'string', 'in:fixed,open'],
            'cash.slices' => ['nullable', 'integer', 'min:1'],
            'cash.max_slices' => ['nullable', 'integer', 'min:1'],
            'cash.min_withdrawal' => ['nullable', 'numeric', 'min:0'],
            'cash.fee_strategy' => ['nullable', 'string', 'max:80'],
            'cash.type' => ['nullable', 'string', 'max:80'],
            'cash.mandates' => ['nullable', 'array'],
            'cash.mandates.*' => ['string', 'max:120'],

            'cash.validation' => ['nullable', 'array'],
            'cash.validation.secret' => ['nullable', 'string', 'min:4', 'max:255'],
            'cash.validation.mobile' => ['nullable', 'string'],
            'cash.validation.mobile_verification' => ['nullable', 'array:driver,enforcement'],
            'cash.validation.mobile_verification.driver' => ['nullable', 'string', 'max:80'],
            'cash.validation.mobile_verification.enforcement' => ['nullable', 'string', 'in:strict,soft'],
            'cash.validation.payable' => ['nullable', 'string'],
            'cash.validation.country' => ['nullable', 'string', 'max:10'],
            'cash.validation.location' => ['nullable', 'string'],
            'cash.validation.radius' => ['nullable', 'string'],

            'inputs' => ['required', 'array'],
            'inputs.fields' => ['present', 'array'],
            'inputs.fields.*' => ['string', 'max:120', 'distinct:strict'],
            ...array_filter(VoucherInstructionsData::rules(), static fn (string $key): bool => str_starts_with($key, 'inputs.documents'), ARRAY_FILTER_USE_KEY),
            'inputs.requirements' => ['nullable', 'array'],
            'inputs.requirements.*' => ['string', 'max:120'],

            'feedback' => ['required', 'array'],
            'feedback.email' => ['nullable', 'email'],
            'feedback.mobile' => ['nullable', (new Phone)->country('PH')->type('mobile')],
            'feedback.webhook' => ['nullable', 'url:http,https'],
            'feedback.webhooks' => ['prohibited_unless:execution.schema,voucher.execution.v2', 'nullable', 'array'],
            'feedback.webhooks.*' => ['required', 'array:url,events'],
            'feedback.webhooks.*.url' => ['required', 'url:http,https'],
            'feedback.webhooks.*.events' => ['required', 'array', 'min:1'],
            'feedback.webhooks.*.events.*' => ['required', 'string', 'max:120'],

            'rider' => ['required', 'array'],
            'rider.message' => ['nullable'],
            'rider.url' => ['nullable', 'url'],
            'rider.redirect_timeout' => ['nullable'],
            'rider.splash' => ['nullable'],
            'rider.splash_timeout' => ['nullable'],
            'rider.splash_meta' => ['nullable', 'array'],
            'rider.splash_meta.sanitized' => ['nullable', 'boolean'],
            'rider.splash_meta.html_profile' => ['nullable', 'string'],
            'rider.og_source' => ['nullable'],
            'rider.message_format' => ['nullable', Rule::enum(RiderContentFormat::class)],
            'rider.splash_format' => ['nullable', Rule::enum(RiderContentFormat::class)],
            'rider.stamp' => ['nullable', 'array'],
            'rider.stamp.source' => ['nullable', Rule::enum(RiderStampSource::class)],
            'rider.stamp.title' => ['nullable', 'string', 'max:120'],
            'rider.stamp.description' => ['nullable', 'string', 'max:240'],
            'rider.stamp.fit' => ['nullable', Rule::enum(RiderStampFit::class)],
            'rider.stamp.position' => ['nullable', Rule::enum(RiderStampPosition::class)],
            'rider.stamp.scrim' => ['nullable', 'integer', 'between:0,100'],
            'rider.stamp.theme' => ['nullable', Rule::enum(RiderStampTheme::class)],
            'rider.stamp.version' => ['nullable', 'integer', Rule::in(
                RiderStampDesignRegistry::supportedStampSchemaVersions(),
            )],
            'rider.stamp.design_id' => [
                'required_if:rider.stamp.version,'.RiderStampDesignRegistry::StampSchemaVersion,
                'nullable',
                'string',
                Rule::in(array_keys(app(RiderStampDesignRegistry::class)->all())),
            ],
            'rider.stamp.design_version' => [
                'required_if:rider.stamp.version,'.RiderStampDesignRegistry::StampSchemaVersion,
                'nullable',
                'integer',
                Rule::in(app(RiderStampDesignRegistry::class)->versions($this->input('rider.stamp.design_id'))),
            ],
            'rider.stamp.artwork_source' => ['nullable', Rule::enum(RiderStampArtworkSource::class)],
            'rider.stamp.artwork_treatment' => ['nullable', Rule::enum(RiderStampArtworkTreatment::class)],
            'rider.stamp.copy_source' => ['nullable', Rule::enum(RiderStampCopySource::class)],
            'rider.stamp.show_logo' => ['nullable', 'boolean'],
            'rider.stamp.show_tagline' => ['nullable', 'boolean'],
            'rider.stamp.claim_marker' => ['nullable', Rule::enum(RiderStampClaimMarker::class)],
            'rider.stamp.claim_marker_position' => ['nullable', Rule::enum(RiderStampClaimMarkerPosition::class)],

            'count' => ['nullable', 'integer', 'min:1'],
            'issuer_invoice_draft' => ['nullable', 'uuid'],
            'issuer_invoice_drafts' => ['sometimes', 'array', 'max:5'],
            'issuer_invoice_drafts.*' => ['required', 'uuid', 'distinct'],
            'payment_details' => ['sometimes', 'array:description,reference,fields,documents'],
            'payment_details.description' => ['nullable', 'string', 'max:2000'],
            'payment_details.reference' => ['nullable', 'string', 'max:255'],
            'payment_details.fields' => ['sometimes', 'array', 'max:20'],
            'payment_details.fields.*' => ['required', 'array:label,value'],
            'payment_details.fields.*.label' => ['required', 'string', 'max:100'],
            'payment_details.fields.*.value' => ['required', 'string', 'max:1000'],
            'payment_details.documents' => ['sometimes', 'array', 'max:5'],
            'payment_details.documents.*' => ['required', 'array:id,type,label'],
            'payment_details.documents.*.id' => ['required', 'string', 'ulid', 'distinct'],
            'payment_details.documents.*.type' => ['required', 'string', 'max:64'],
            'payment_details.documents.*.label' => ['required', 'string', 'max:255'],
            'provider' => ['nullable', 'string', 'max:80'],
            'prefix' => ['nullable', 'string'],
            'mask' => ['nullable', 'string'],
            'ttl' => ['nullable'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'voucher_type' => ['nullable', 'string', 'max:80'],
            'target_amount' => ['nullable', 'numeric', 'min:0'],
            'fee_bearer' => ['nullable', 'string', 'in:issuer,payer'],
            'rules.settlement_mode' => ['nullable', 'string', 'in:disburse_then_repay'],
            'rules.min_payment' => ['nullable', 'numeric', 'min:0'],
            'rules.max_payment' => ['nullable', 'numeric', 'min:0'],
            'rules' => ['nullable', 'array'],
            'rules.auto_close_on_full_payment' => ['nullable', 'boolean'],
            'onboarding' => ['nullable', 'boolean'],
            'validation' => ['nullable', 'array'],
            'validation.*' => ['nullable'],
            'validation.location.required' => ['nullable', 'boolean'],
            'validation.location.target_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'validation.location.target_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'validation.location.radius_meters' => ['nullable', 'integer', 'between:1,100000'],
            'validation.time.window.start_time' => ['nullable', 'date_format:H:i'],
            'validation.time.window.end_time' => ['nullable', 'date_format:H:i'],
            'validation.time.window.timezone' => ['nullable', 'timezone'],
            'execution' => ['nullable', 'array'],
            'execution.schema' => ['nullable', 'string', 'max:120'],
            'execution.driver' => ['nullable', 'string', 'max:120'],
            'execution.mode' => ['nullable', 'string', 'max:120'],
            'execution.pipeline' => ['nullable', 'array'],
            'execution.pipeline.*' => ['string', 'max:120'],
            'execution.fallback' => ['nullable', 'string', 'max:120'],
            'execution.visibility' => ['nullable', 'array'],
            'execution.metadata' => ['nullable', 'array'],
            'execution.settlement' => ['nullable', 'array:driver,version,readiness_gate,payment_requirement'],
            'execution.settlement.driver' => ['nullable', 'string', 'max:120'],
            'execution.settlement.version' => ['nullable', 'string', 'max:120'],
            'execution.settlement.readiness_gate' => ['nullable', 'string', 'max:120'],
            'execution.settlement.payment_requirement' => ['nullable', 'string', 'max:120'],
            'execution.value_flow' => ['nullable', 'array:source,destination'],
            'execution.value_flow.source' => ['sometimes', 'string', 'max:200'],
            'execution.value_flow.destination' => ['sometimes', 'string', 'max:200'],
            'execution.events' => ['nullable', 'array'],
            ...$this->executableEventRules(),
            'execution.events.subscriptions' => ['prohibited_unless:execution.schema,voucher.execution.v2', 'nullable', 'array', 'max:32'],
            'execution.events.subscriptions.*' => ['array:event,delivery'],
            'execution.events.subscriptions.*.event' => ['required', 'string', 'max:120'],
            'execution.events.subscriptions.*.delivery' => ['required', 'array'],
            'execution.events.subscriptions.*.delivery.method' => ['required', 'string', 'in:POST,GET,PUT,PATCH'],
            'execution.events.subscriptions.*.delivery.connection' => ['required', 'string', 'max:120'],
            'execution.events.subscriptions.*.delivery.path' => ['nullable', 'string', 'starts_with:/', 'max:500'],
            'execution.events.subscriptions.*.delivery.headers' => ['nullable', 'array'],
            'execution.events.subscriptions.*.delivery.headers.*' => ['string', 'max:200'],
            'execution.events.subscriptions.*.delivery.payload' => ['nullable', 'array', 'max:32'],
            'execution.events.subscriptions.*.delivery.payload.*' => ['string', 'max:200'],
            'presentation' => ['nullable', 'array:stamp,share'],
            'presentation.stamp' => ['nullable', 'array:design_id,design_version,show_logo,show_tagline,claim_marker'],
            'presentation.stamp.design_id' => ['required_with:presentation.stamp', 'string', 'max:80'],
            'presentation.stamp.design_version' => ['required_with:presentation.stamp', 'integer', 'min:1'],
            'presentation.stamp.show_logo' => ['nullable', 'boolean'],
            'presentation.stamp.show_tagline' => ['nullable', 'boolean'],
            'presentation.stamp.claim_marker' => ['nullable', Rule::enum(RiderStampClaimMarker::class)],
            'presentation.share' => ['nullable', 'array:title,description,image_source'],
            'presentation.share.title' => ['nullable', 'string', 'max:120'],
            'presentation.share.description' => ['nullable', 'string', 'max:240'],
            'presentation.share.image_source' => ['nullable', 'in:stamp'],
            'pricing' => ['prohibited_unless:execution.schema,voucher.execution.v2', 'nullable', 'array:quote_reference,currency,fee_bearer,quote_hash'],
            'pricing.quote_reference' => ['required_with:pricing', 'regex:/^commercial-quote:[a-f0-9]{64}$/'],
            'pricing.currency' => ['required_with:pricing', 'string', 'size:3'],
            'pricing.fee_bearer' => ['required_with:pricing', 'in:issuer,payer'],
            'pricing.quote_hash' => ['nullable', 'regex:/^[a-f0-9]{64}$/'],
            'value_flow' => ['nullable', 'array:source,destination'],
            'value_flow.source' => ['sometimes', 'string', 'max:200'],
            'value_flow.destination' => ['sometimes', 'string', 'max:200'],
            'stored_value' => [
                'nullable',
                'array:enabled,replenishable,maximum_balance,otp_required_above',
            ],
            'stored_value.enabled' => ['required_with:stored_value', 'boolean'],
            'stored_value.replenishable' => [
                'required_if:stored_value.enabled,true',
                'boolean',
            ],
            'stored_value.maximum_balance' => [
                'required_if:stored_value.enabled,true',
                'numeric',
                'min:0.01',
            ],
            'stored_value.otp_required_above' => [
                'nullable',
                'numeric',
                'min:0',
            ],
            'claim' => ['nullable', 'array'],
            'claim.outcomes' => ['required_with:claim', 'array', 'min:1'],
            'claim.outcomes.*' => ['required', 'array'],
            'claim.outcomes.*.key' => [
                'required',
                'string',
                'regex:/^[a-z][a-z0-9_]*$/',
                'distinct:strict',
            ],
            'claim.outcomes.*.pricing_profile' => ['nullable', 'string', 'max:120'],
            'claim.outcomes.*.requirements' => ['nullable', 'array'],
            'claim.selection' => ['nullable', 'string', 'in:claimant,server'],
            'claim.consumption' => ['nullable', 'string', 'in:one_of'],
            'claim.default_outcome' => [
                'nullable',
                'string',
                'regex:/^[a-z][a-z0-9_]*$/',
                Rule::in($this->declaredClaimOutcomeKeys()),
            ],
            'claim.onboarding' => ['nullable', 'array'],
            'claim.onboarding.mode' => ['nullable', 'string', 'in:never,if_required,required'],
            'claim.onboarding.profile' => ['nullable', 'string', 'max:120'],
            'claim.claimant' => ['nullable', 'array'],
            'claim.claimant.mode' => ['nullable', 'string', 'in:unbound,recipient'],
            'claim.claimant.reference' => [
                'nullable',
                'string',
                'max:255',
                'required_if:claim.claimant.mode,recipient',
                'prohibited_unless:claim.claimant.mode,recipient',
            ],
            'claim.profile' => ['nullable', 'string', 'in:voucher.claim.v1'],
            'slice_plan' => ['nullable', 'array'],
            'slice_plan.schema' => ['required_with:slice_plan', 'string', 'in:voucher.slice-plan.v1'],
            'slice_plan.mode' => ['required_with:slice_plan', 'string', 'in:equal,flexible,scheduled'],
            'slice_plan.selection' => ['required_with:slice_plan', 'string', 'in:next_only,one,one_or_many,flexible_amount'],
            'slice_plan.total_minor' => ['required_with:slice_plan', 'integer', 'min:1'],
            'slice_plan.currency' => ['required_with:slice_plan', 'string', 'size:3', 'uppercase'],
            'slice_plan.slices' => ['present_with:slice_plan', 'array'],
            'slice_plan.slices.*.id' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{0,79}$/'],
            'slice_plan.slices.*.label' => ['required', 'string', 'min:1', 'max:120'],
            'slice_plan.slices.*.amount_minor' => ['required', 'integer', 'min:1'],
            'slice_plan.slices.*.sequence' => ['required', 'integer', 'min:1'],
            'slice_plan.slices.*.claim_on' => ['nullable', 'date'],
            'slice_plan.slices.*.claim_by' => ['nullable', 'date'],
            'slice_plan.max_slices' => ['nullable', 'integer', 'min:1'],
            'slice_plan.min_amount_minor' => ['nullable', 'integer', 'min:1'],
            'metadata' => ['nullable', 'array'],
            'metadata.collection_wallet_id' => ['nullable', 'string', 'max:190'],
            'metadata.campaign' => ['nullable', 'array'],
            'metadata.campaign.planning_key' => ['nullable', 'string', 'max:120'],
            'metadata.campaign.execution_id' => ['nullable', 'string', 'max:120'],
            'metadata.campaign.campaign_id' => ['nullable', 'string', 'max:120'],
            'metadata.campaign.audience_id' => ['nullable', 'string', 'max:120'],
            'metadata.campaign.recipient_id' => ['nullable', 'string', 'max:120'],
            'metadata.campaign.source' => ['nullable', 'string', 'max:80'],
            'metadata.slices' => ['nullable', 'array'],
            'metadata.slices.*' => ['required', 'array'],
            'metadata.slices.*.id' => ['nullable', 'string', 'max:80'],
            'metadata.slices.*.amount' => ['required_with:metadata.slices', 'numeric', 'min:0.01'],
            'metadata.slices.*.description' => ['nullable', 'string', 'max:255'],
            'metadata.slices.*.tag' => ['nullable', 'string', 'max:80'],
            'metadata.slices.*.claim_on' => ['nullable', 'date'],
            'metadata.slices.*.claim_by' => ['nullable', 'date'],
            'metadata.slices.*.metadata' => ['nullable', 'array'],
            'metadata.slice_policy' => ['nullable', 'array'],
            'metadata.slice_policy.mode' => ['nullable', 'string'],
            'metadata.slice_policy.selection' => ['nullable', 'string'],
            'metadata.slice_policy.enforced' => ['nullable', 'boolean'],
            'metadata.custom' => ['nullable', 'array'],
            'metadata.custom.external_reference' => ['nullable', 'string', 'max:190'],
            'metadata.custom.app_journey' => ['nullable', 'array'],
            'metadata.custom.app_journey.key' => ['nullable', 'string', 'max:80'],
            'metadata.custom.app_journey.reference' => ['nullable', 'string', 'max:120'],
            'metadata.custom.app_journey.origin_country' => ['nullable', 'string', 'size:2'],
            'metadata.custom.app_journey.source_currency' => ['nullable', 'string', 'size:3'],
            'metadata.custom.app_journey.source_amount' => ['nullable', 'regex:/^[0-9]{1,15}(?:\\.[0-9]{1,8})?$/D'],
            'metadata.custom.cockpit' => ['nullable', 'array'],
            'metadata.custom.cockpit.template_key' => ['nullable', 'string', 'max:80'],
            'metadata.custom.cockpit.template_version' => ['nullable', 'integer', 'min:1'],
            'metadata.custom.cockpit.settlement_workflow' => ['nullable', 'string', 'in:collect_for_settlement'],
            'metadata.custom.claim_presentation' => ['nullable', 'array'],
            'metadata.custom.loan_presentation' => ['nullable', 'array'],
            'metadata.custom.cockpit.source' => ['nullable', 'string', 'max:80'],
            'metadata.custom.cockpit.builder' => ['nullable', 'string', 'max:80'],
            'metadata.custom.cockpit.payee' => ['nullable', 'array'],
            'metadata.custom.cockpit.payee.kind' => ['nullable', Rule::enum(CockpitPayeeKind::class)],
            'metadata.custom.cockpit.payee.explicit_secret' => ['nullable', 'boolean'],
            'metadata.custom.cockpit.purpose' => ['nullable', 'string', 'max:255'],
            'metadata.custom.cockpit.order_reference' => ['nullable', 'string', 'max:190'],
            'metadata.custom.cockpit.recipient_reference' => ['nullable', 'string', 'max:80'],
            'metadata.custom.settlement' => ['nullable', 'array'],
            'metadata.custom.settlement.destinations' => ['nullable', 'array'],
            'metadata.custom.settlement.destinations.*' => [
                'string',
                'in:provider_payout,account_funding',
            ],
            'metadata.custom.settlement.account_funding' => ['nullable', 'array'],
            'metadata.custom.settlement.account_funding.pricing_profile' => [
                'nullable',
                'string',
                'in:account-funding-v1',
            ],
            'metadata.custom.named_slices' => ['nullable', 'array'],
            'metadata.custom.named_slice_policy' => ['nullable', 'array'],

            '_pricing' => ['nullable', 'array:offering_reference,offering_version,offering_snapshot_hash,quote_reference'],
            '_pricing.offering_reference' => ['required_with:_pricing', 'string', 'max:190'],
            '_pricing.offering_version' => ['required_with:_pricing', 'integer', 'min:1'],
            '_pricing.offering_snapshot_hash' => ['required_with:_pricing', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            '_pricing.quote_reference' => ['nullable', 'string', 'max:190'],

            'issuer_id' => ['sometimes', 'integer'], // TODO: make this intentional, require this
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeSettlementRailForValidation();
        $this->sanitizeRiderSplashHtmlForValidation();
    }

    private function normalizeSettlementRailForValidation(): void
    {
        $cash = $this->input('cash', []);

        if (! is_array($cash) || ! is_string($cash['settlement_rail'] ?? null)) {
            return;
        }

        $cash['settlement_rail'] = strtoupper(trim($cash['settlement_rail']));

        $this->merge(['cash' => $cash]);
    }

    /**
     * @return list<string>
     */
    private function declaredClaimOutcomeKeys(): array
    {
        return collect($this->input('claim.outcomes', []))
            ->pluck('key')
            ->filter(static fn (mixed $key): bool => is_string($key) && $key !== '')
            ->values()
            ->all();
    }

    /** @return array<string, array<int, string>> */
    private function executableEventRules(): array
    {
        $rules = [];
        foreach (array_keys((array) $this->input('execution.events', [])) as $key) {
            if ($key === 'subscriptions') {
                continue;
            }
            $path = 'execution.events.'.str_replace('.', '\\.', (string) $key);
            $rules[$path] = ['array:actor,requires,surface,authentication'];
            $rules[$path.'.actor'] = ['required', 'string', 'max:120'];
            $rules[$path.'.requires'] = ['nullable', 'array'];
            $rules[$path.'.requires.*'] = ['string', 'max:120'];
            $rules[$path.'.surface'] = ['nullable', 'string', 'max:120'];
            $rules[$path.'.authentication'] = ['nullable', 'string', 'max:120'];
        }

        return $rules;
    }

    private function isPayable(): bool
    {
        return $this->input('voucher_type') === 'payable';
    }
}
