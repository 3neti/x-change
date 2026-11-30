<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Cockpit;

use Illuminate\Support\Number;
use LBHurtado\EmiCore\Data\Funding\FundingDestinationData;
use LBHurtado\XChange\Enums\FundingIntentPurpose;
use LBHurtado\XChange\Models\FundingIntent;
use LBHurtado\XChange\Support\Funding\FundingDestinationSnapshot;

class FundingInstructionPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function forIntent(FundingIntent $intent): array
    {
        $instructions = (array) $intent->instructions_ciphertext;
        $display = is_array($instructions['display_data'] ?? null)
            ? $instructions['display_data']
            : [];
        $simulationOnly = $intent->provider_code === 'qrph_simulator';
        $bankTransferDestination = $this->bankTransferDestination($intent);

        return [
            'reference' => $intent->reference,
            'provider' => $intent->provider_code,
            'amount' => Number::currency($intent->expected_amount_minor / 100, in: $intent->currency),
            'currency' => $intent->currency,
            'status' => $intent->status->value,
            'expires_at' => $intent->expires_at?->toIso8601String(),
            'funding_address' => $bankTransferDestination?->bankAccountNumber
                ?? $this->optionalString($instructions['funding_address'] ?? null),
            'action_url' => $this->safeActionUrl($instructions['action_url'] ?? null),
            'institution' => $this->optionalString($display['institution'] ?? null),
            'account_name' => $bankTransferDestination?->bankAccountName
                ?? $this->optionalString($display['account_name'] ?? null),
            'delivery' => $this->optionalString($display['delivery'] ?? null),
            'qr_code' => $this->qrCode($instructions['qr_code'] ?? null),
            'qr_mode' => $this->optionalString(data_get($instructions, 'qr_code.qr_mode')),
            'transaction_type' => $this->optionalString(data_get($instructions, 'qr_code.transaction_type')),
            'embedded_amount' => data_get($instructions, 'qr_code.embedded_amount') === true,
            'provider_generated' => data_get($instructions, 'qr_code.provider_generated') === true,
            'display_content' => $this->displayContent(data_get($instructions, 'qr_code.display_content')),
            'balance_changed' => false,
            'simulation_only' => $simulationOnly,
            'sensitive' => ! $simulationOnly,
        ];
    }

    private function bankTransferDestination(FundingIntent $intent): ?FundingDestinationData
    {
        $snapshot = $intent->destination_snapshot_ciphertext;

        if ($intent->purpose !== FundingIntentPurpose::OnDemandIssuance || ! is_array($snapshot)
            || data_get($snapshot, 'mode') === 'dedicated') {
            return null;
        }

        $destination = FundingDestinationSnapshot::toData($snapshot);

        return $destination->destinationType === 'bank_account'
            ? $destination
            : null;
    }

    private function qrCode(mixed $value): ?string
    {
        if (! is_array($value) || ($value['mime_type'] ?? null) !== 'image/png') {
            return null;
        }

        $encoded = $this->optionalString($value['base64_payload'] ?? null);

        if ($encoded === null) {
            return null;
        }

        $decoded = base64_decode($encoded, true);

        if (! is_string($decoded) || ! str_starts_with($decoded, "\x89PNG\r\n\x1a\n")) {
            return null;
        }

        return 'data:image/png;base64,'.$encoded;
    }

    /** @return array{format:string,value:string,provider_generated:bool}|null */
    private function displayContent(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $format = $this->optionalString($value['format'] ?? null);
        $content = $this->optionalString($value['value'] ?? null);

        if ($format === null || $content === null) {
            return null;
        }

        return [
            'format' => $format,
            'value' => $content,
            'provider_generated' => ($value['provider_generated'] ?? false) === true,
        ];
    }

    private function safeActionUrl(mixed $value): ?string
    {
        $url = $this->optionalString($value);

        if ($url === null || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return in_array(parse_url($url, PHP_URL_SCHEME), ['https'], true) ? $url : null;
    }

    private function optionalString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }
}
