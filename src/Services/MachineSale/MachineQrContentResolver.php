<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\MachineSale;

use Illuminate\Support\Facades\RateLimiter;
use LBHurtado\EmiCore\Contracts\FundingQrCodeDecoder;
use LBHurtado\EmiCore\Data\Funding\FundingQrCodeData;
use LBHurtado\XChange\Data\MachineSale\MachineDisplayPolicyData;
use LBHurtado\XChange\Models\PaymentAttempt;
use RuntimeException;
use Throwable;

final class MachineQrContentResolver
{
    public function assertDecoderAvailable(string $provider): void
    {
        $key = config('x-change.machine_sales.qr_decoders.'.strtolower($provider));
        try {
            if (! is_string($key) || $key === '' || ! app($key) instanceof FundingQrCodeDecoder) {
                throw new RuntimeException('Invalid decoder.');
            }
        } catch (Throwable) {
            throw new RuntimeException('Machine QR decoder is not available.');
        }
    }

    /** @return array{format: string, value: string, provider_generated: bool}|null */
    public function resolve(PaymentAttempt $attempt, MachineDisplayPolicyData $policy): ?array
    {
        $qr = data_get($attempt->instructions_ciphertext, 'qr_code');
        $display = is_array($qr) ? ($qr['display_content'] ?? null) : null;
        if (is_array($display)) {
            return $display;
        }
        if (! $policy->allowProviderDecode) {
            return null;
        }
        $decoderKey = config('x-change.machine_sales.qr_decoders.'.strtolower($attempt->provider_code));
        if (! is_string($decoderKey) || $decoderKey === '' || ! is_array($qr)
            || ($qr['mime_type'] ?? null) !== 'image/png'
            || ($qr['qr_mode'] ?? null) !== 'dynamic'
            || strtolower((string) ($qr['transaction_type'] ?? '')) !== 'p2m'
            || ($qr['embedded_amount'] ?? null) !== true
            || ($qr['provider_generated'] ?? null) !== true
            || ! is_string($qr['base64_payload'] ?? null)) {
            throw new RuntimeException('Machine QR cannot be verified.');
        }
        $limitKey = 'x-change:machine-qr-decode:'.hash('sha256', $attempt->reference);
        if (RateLimiter::tooManyAttempts($limitKey, 10)) {
            throw new RuntimeException('Machine QR verification is temporarily rate limited.');
        }
        RateLimiter::hit($limitKey, 60);
        try {
            $decoder = app($decoderKey);
            if (! $decoder instanceof FundingQrCodeDecoder) {
                throw new RuntimeException('Invalid decoder.');
            }
            $decoded = $decoder->decode(new FundingQrCodeData(
                mimeType: $qr['mime_type'], base64Payload: $qr['base64_payload'], qrMode: $qr['qr_mode'],
                transactionType: $qr['transaction_type'], embeddedAmount: $qr['embedded_amount'], providerGenerated: $qr['provider_generated'],
            ));
        } catch (Throwable) {
            throw new RuntimeException('Machine QR verification is unavailable.');
        }
        $data = $decoded->providerData;
        $amount = data_get($data, 'amount.num');
        $currency = data_get($data, 'amount.cur');
        $destination = data_get($data, 'destination_account');
        $expectedDestination = $attempt->funding_address_ciphertext;
        $digits = static fn (mixed $value): string => is_string($value) && preg_match('/^[0-9\s-]+$/D', $value) === 1
            ? (preg_replace('/[^0-9]/', '', $value) ?? '') : '';
        $amountValue = is_string($amount) || is_int($amount) ? (string) $amount : '';
        if ($decoded->qrString === '' || ! ctype_digit($amountValue)
            || ltrim($amountValue, '0') !== (string) $attempt->expected_amount_minor
            || ! is_string($currency) || strtoupper($currency) !== strtoupper($attempt->currency)
            || $digits($destination) === '' || $digits($expectedDestination) === ''
            || ! hash_equals($digits($expectedDestination), $digits($destination))
            || strtolower((string) data_get($data, 'qr_type')) !== 'dynamic'
            || strtolower((string) data_get($data, 'qr_transaction_type')) !== 'p2m') {
            throw new RuntimeException('Machine QR details do not match the payment.');
        }

        return ['format' => 'emv_payload', 'value' => $decoded->qrString, 'provider_generated' => true];
    }
}
