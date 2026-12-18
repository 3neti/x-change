<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Requests\Web\Cockpit;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCampaignEndpointRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $usageKeys = array_keys((array) config('x-change.campaigns.usage_profiles', []));
        $capabilityKeys = array_keys((array) config('x-change.campaigns.endpoint_capabilities', []));

        return [
            'collection_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999'],
            'settlement_pay_code' => ['nullable', 'boolean', Rule::prohibitedIf(! $this->filled('collection_amount'))],
            'settlement_destination' => [
                'nullable', 'regex:/^instapay\.gcash\.mobile:(?:09[0-9]{9}|\+?639[0-9]{9})$/',
                Rule::prohibitedIf(! $this->boolean('settlement_pay_code') || ! $this->filled('collection_amount')),
            ],
            'claim_delivery' => ['nullable', Rule::in(['automatic_sms', 'share_only']), Rule::prohibitedIf(! $this->filled('collection_amount'))],
            'qr_merchant_name' => [
                'nullable',
                'string',
                'max:'.config('payment-gateway.netbank.funding.qr_merchant_name_max_length', 25),
                'not_regex:/[\p{Cc}\p{Cf}]/u',
                Rule::prohibitedIf(! $this->filled('collection_amount')),
            ],
            'shirt_colors' => ['nullable', 'required_with:shirt_sizes,shirt_default_color,shirt_default_size', 'string', 'max:480'],
            'shirt_default_color' => ['nullable', 'string', 'max:40'],
            'shirt_default_size' => ['nullable', 'string', 'max:40'],
            'shirt_sizes' => ['nullable', 'required_with:shirt_colors', 'string', 'max:480'],
            'title' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:240'],
            'usage_key' => ['required', 'string', Rule::in($usageKeys)],
            'capabilities' => ['array', 'max:8'],
            'capabilities.*' => ['string', Rule::in($capabilityKeys)],
            'pay_code_template_id' => ['required', 'integer'],
            'endpoint_slug' => ['nullable', 'string', 'max:120', 'regex:/^[a-z0-9][a-z0-9-]*$/'],
            'starts_limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'budget_cap_minor' => ['nullable', 'integer', 'min:0', 'max:9999999999'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => [
                'nullable',
                'date',
                Rule::when($this->filled('starts_at'), ['after:starts_at']),
            ],
            'daily_window_start' => ['nullable', 'date_format:H:i'],
            'daily_window_end' => ['nullable', 'date_format:H:i'],
            'timezone' => ['nullable', 'timezone'],
        ];
    }
}
