<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Requests\Concerns;

trait ValidatesExecutionEvents
{
    /** @return array<string, array<int, string>> */
    private function executionEventRules(): array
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

        return [
            ...$rules,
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
        ];
    }
}
