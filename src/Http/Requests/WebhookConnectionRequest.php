<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LBHurtado\XChange\Enums\WebhookConnectionAuthType;
use LBHurtado\XChange\Services\Execution\WebhookConnectionUrlPolicy;

final class WebhookConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'key' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9][a-z0-9._-]*$/'],
            'name' => ['required', 'string', 'max:160'],
            'base_url' => ['required', 'url:https', 'max:2048'],
            'auth_type' => ['required', Rule::enum(WebhookConnectionAuthType::class)],
            'secret' => ['nullable', 'string', 'max:2048'],
            'supported_events' => ['required', 'array', 'min:1'],
            'supported_events.*' => ['string', Rule::in(['payment.collected'])],
            'supported_methods' => ['required', 'array', 'min:1'],
            'supported_methods.*' => ['string', Rule::in(['POST', 'GET', 'PUT', 'PATCH'])],
            'default_headers' => ['nullable', 'array', 'max:12'],
            'default_headers.*' => ['string', 'max:200'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('base_url')) {
            $this->merge(['base_url' => app(WebhookConnectionUrlPolicy::class)->validateBaseUrl((string) $this->input('base_url'))]);
        }

        foreach (array_keys((array) $this->input('default_headers', [])) as $header) {
            if (strtolower((string) $header) === 'authorization') {
                throw ValidationException::withMessages(['default_headers' => 'Authorization is managed by the connection authentication settings.']);
            }
        }
    }
}
