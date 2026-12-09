<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\MachineSale;

use InvalidArgumentException;
use LBHurtado\XChange\Data\MachineSale\MachineDisplayPolicyData;
use LBHurtado\XChange\Models\PartnerApiClient;

final class MachineDisplayPolicyResolver
{
    public function resolve(PartnerApiClient $client): MachineDisplayPolicyData
    {
        $channel = data_get($client->mandate, 'machine_display_channel');
        if (! is_string($channel) || trim($channel) === '') {
            throw new InvalidArgumentException('The machine client has no commissioned display channel.');
        }
        $channel = trim($channel);
        $definition = config("x-change.machine_sales.display_policies.{$channel}");

        if (! is_array($definition)) {
            throw new InvalidArgumentException('The commissioned machine display policy is unavailable.');
        }

        $policy = new MachineDisplayPolicyData(
            policyIdentifier: (string) ($definition['policy_identifier'] ?? $channel),
            policyVersion: (string) ($definition['policy_version'] ?? '1'),
            channel: $channel,
            maximumContentLength: (int) ($definition['maximum_content_length'] ?? 0),
            allowedFormats: array_values(array_filter(array_map('strval', (array) ($definition['allowed_formats'] ?? [])))),
            providerContentRequired: (bool) ($definition['provider_content_required'] ?? true),
            allowProviderDecode: (bool) ($definition['allow_provider_decode'] ?? false),
        );

        if ($policy->maximumContentLength <= 0 || $policy->allowedFormats === []) {
            throw new InvalidArgumentException('The commissioned machine display policy is invalid.');
        }

        return $policy;
    }
}
