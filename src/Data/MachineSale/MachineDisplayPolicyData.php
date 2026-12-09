<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Data\MachineSale;

use Spatie\LaravelData\Data;

final class MachineDisplayPolicyData extends Data
{
    /**
     * @param  list<string>  $allowedFormats
     */
    public function __construct(
        public string $policyIdentifier,
        public string $policyVersion,
        public string $channel,
        public int $maximumContentLength,
        public array $allowedFormats,
        public bool $providerContentRequired,
        public bool $allowProviderDecode = false,
    ) {}

    /** @param array<string, mixed> $snapshot */
    public static function fromSnapshot(array $snapshot): self
    {
        return new self(
            policyIdentifier: (string) ($snapshot['policy_identifier'] ?? ''),
            policyVersion: (string) ($snapshot['policy_version'] ?? ''),
            channel: (string) ($snapshot['channel'] ?? ''),
            maximumContentLength: (int) ($snapshot['maximum_content_length'] ?? 0),
            allowedFormats: array_values(array_filter(array_map('strval', (array) ($snapshot['allowed_formats'] ?? [])))),
            providerContentRequired: (bool) ($snapshot['provider_content_required'] ?? true),
            allowProviderDecode: (bool) ($snapshot['allow_provider_decode'] ?? false),
        );
    }

    /**
     * @param  array{format?: string|null, provider_generated?: bool|null, content_hash?: string|null, resolved_at?: string|null}  $decision
     * @return array<string, mixed>
     */
    public function snapshot(array $decision = []): array
    {
        return [
            'policy_identifier' => $this->policyIdentifier,
            'policy_version' => $this->policyVersion,
            'channel' => $this->channel,
            'maximum_content_length' => $this->maximumContentLength,
            'allowed_formats' => $this->allowedFormats,
            'provider_content_required' => $this->providerContentRequired,
            'allow_provider_decode' => $this->allowProviderDecode,
            'resolved_format' => $decision['format'] ?? null,
            'provider_generated' => $decision['provider_generated'] ?? null,
            'content_hash' => $decision['content_hash'] ?? null,
            'resolved_at' => $decision['resolved_at'] ?? null,
        ];
    }
}
