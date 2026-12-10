<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\MachineSale;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Actions\PayCode\GeneratePayCode;
use LBHurtado\XChange\Actions\Payment\CreatePaymentAttempt;
use LBHurtado\XChange\Actions\Payment\IssuePaymentInstructions;
use LBHurtado\XChange\Data\MachineSale\CreateMachineSaleData;
use LBHurtado\XChange\Data\MachineSale\MachineDisplayPolicyData;
use LBHurtado\XChange\Data\MachineSale\MachineSaleQrData;
use LBHurtado\XChange\Enums\MachineSaleStatus;
use LBHurtado\XChange\Enums\PaymentQrDeliveryMode;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Exceptions\MachineSaleQrPolicyRejected;
use LBHurtado\XChange\Jobs\Payment\VerifyPaymentAttemptJob;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Models\PartnerApiClient;
use LBHurtado\XChange\Models\PaymentAttempt;
use LBHurtado\XChange\Services\MachineSale\MachineDisplayPolicyResolver;
use LBHurtado\XChange\Services\MachineSale\MachineQrContentResolver;
use LBHurtado\XChange\Services\Payment\MachinePaymentWorkerReadiness;
use LogicException;
use Throwable;

final readonly class CreateMachineSale
{
    public function __construct(
        private GeneratePayCode $payCodes,
        private CreatePaymentAttempt $paymentAttempts,
        private IssuePaymentInstructions $paymentInstructions,
        private MachineDisplayPolicyResolver $displayPolicies,
        private MachineQrContentResolver $qrContent,
    ) {}

    public function handle(PartnerApiClient $client, CreateMachineSaleData $data): MachineSaleQrData
    {
        $this->assertValid($client, $data);

        return Cache::lock($this->lockKey($client, $data), 90)->block(10, function () use ($client, $data): MachineSaleQrData {
            $fingerprint = $this->fingerprint($data);
            $existing = MachineSale::query()->where([
                'partner_api_client_id' => $client->getKey(),
                'environment' => $data->environment,
                'device_no' => $data->deviceNo,
                'order_no' => $data->orderNo,
            ])->first();

            if ($existing instanceof MachineSale) {
                if (! hash_equals($existing->request_fingerprint, $fingerprint)) {
                    throw new LogicException('The machine order was reused with different payment details.');
                }

                if ($existing->status === MachineSaleStatus::ReviewRequired) {
                    $failure = data_get($existing->metadata, 'machine_display_policy.failure');
                    throw new MachineSaleQrPolicyRejected(
                        saleReference: (string) $existing->getKey(),
                        classification: (string) data_get($failure, 'classification', 'review_required'),
                        evidence: is_array($failure) ? $failure : [],
                    );
                }

                if ($existing->voucher_id !== null && $existing->payment_attempt_id !== null) {
                    return $this->qrFromStoredSale($existing->refresh()->load('voucher', 'paymentAttempt'), true);
                }
            }

            $storedPolicy = $existing instanceof MachineSale
                ? data_get($existing->metadata, 'machine_display_policy')
                : null;
            $policy = is_array($storedPolicy)
                ? MachineDisplayPolicyData::fromSnapshot($storedPolicy)
                : $this->displayPolicies->resolve($client);
            if ($policy->allowProviderDecode) {
                $this->qrContent->assertDecoderAvailable($data->provider);
            }
            $sale = DB::transaction(function () use ($client, $data, $fingerprint, $policy): MachineSale {
                $sale = MachineSale::query()->firstOrCreate([
                    'partner_api_client_id' => $client->getKey(),
                    'environment' => $data->environment,
                    'device_no' => $data->deviceNo,
                    'order_no' => $data->orderNo,
                ], [
                    'merchant_no' => $data->merchantNo,
                    'product_id' => $data->productId,
                    'product_name' => $data->productName,
                    'amount_minor' => $data->amountMinor,
                    'currency' => strtoupper($data->currency),
                    'purpose' => $data->purpose,
                    'request_fingerprint' => $fingerprint,
                    'callback_profile' => $data->callbackProfile,
                    'attach_hash' => $data->attach === null ? null : hash('sha256', $data->attach),
                    'status' => MachineSaleStatus::Preparing,
                    'metadata' => [
                        ...$data->metadata,
                        'machine_display_policy' => $policy->snapshot(),
                    ],
                ]);

                if (! hash_equals($sale->request_fingerprint, $fingerprint)) {
                    throw new LogicException('The machine order was reused with different payment details.');
                }

                return $sale;
            }, 3);

            if ($sale->status === MachineSaleStatus::ReviewRequired) {
                $failure = data_get($sale->metadata, 'machine_display_policy.failure');
                throw new MachineSaleQrPolicyRejected(
                    saleReference: (string) $sale->getKey(),
                    classification: (string) data_get($failure, 'classification', 'review_required'),
                    evidence: is_array($failure) ? $failure : [],
                );
            }

            if ($sale->voucher_id !== null && $sale->payment_attempt_id !== null) {
                return $this->qrFromStoredSale($sale->refresh()->load('voucher', 'paymentAttempt'), true);
            }

            $issued = $this->payCodes->handle($this->instructions($client, $data));
            $voucher = Voucher::query()->findOrFail($issued->voucher_id);
            $attempt = $this->paymentAttempts->handle(
                voucher: $voucher,
                provider: strtolower($data->provider),
                browserKey: $this->machineSessionKey($client, $data),
                idempotencyKey: $this->machineSessionKey($client, $data),
                qrDeliveryModes: [PaymentQrDeliveryMode::ApiPayload],
            );

            $this->linkFinancialRecords($sale, $voucher, $attempt, $policy, MachineSaleStatus::Preparing);

            try {
                $attempt = $this->paymentInstructions->handle($attempt);
            } catch (Throwable $exception) {
                $this->markReviewRequired($sale, $policy, $voucher, $attempt, 'provider_instruction_failed');
                throw $exception;
            }

            $result = $this->finalizeQr($sale, $voucher, $attempt, $policy);

            $dedicatedVerification = (bool) config('x-change.machine_sales.fast_verification.dedicated_enabled', false)
                && $attempt->provider_code === 'netbank'
                && app(MachinePaymentWorkerReadiness::class)->isReady();
            VerifyPaymentAttemptJob::dispatch(
                paymentAttemptId: (int) $attempt->getKey(),
                providerCode: $attempt->provider_code,
                trigger: $dedicatedVerification ? PaymentVerificationTrigger::MachineFast : PaymentVerificationTrigger::Schedule,
            )->delay(now()->addSeconds($dedicatedVerification ? 0 : max(0, (int) config(
                'x-change.machine_sales.initial_verification_delay_seconds', 15,
            ))));

            return $result;
        });
    }

    /** @return array<string, mixed> */
    private function instructions(PartnerApiClient $client, CreateMachineSaleData $data): array
    {
        $issuer = $client->issuer;
        if ($issuer === null) {
            throw new LogicException('The commissioned machine client has no issuer.');
        }

        $amount = number_format($data->amountMinor / 100, 2, '.', '');

        return [
            'cash' => ['amount' => 0, 'currency' => strtoupper($data->currency), 'validation' => ['country' => 'PH']],
            'target_amount' => $amount,
            'voucher_type' => 'payable',
            'count' => 1,
            'inputs' => ['fields' => [], 'requirements' => []],
            'feedback' => ['email' => null, 'mobile' => null, 'webhook' => null],
            'rider' => [
                'message' => null,
                'url' => null,
                'redirect_timeout' => null,
                'splash' => null,
                'splash_timeout' => null,
                'og_source' => null,
            ],
            'metadata' => [
                'issuer_id' => (string) $issuer->getKey(),
                'custom' => [
                    'external_reference' => $data->deviceNo.':'.$data->orderNo,
                    'machine_sale' => [
                        'schema' => 'x-change.machine-sale.v1',
                        'device_no' => $data->deviceNo,
                        'order_no' => $data->orderNo,
                        'merchant_no' => $data->merchantNo,
                        'product_id' => $data->productId,
                        'product_name' => $data->productName,
                        'purpose' => $data->purpose,
                    ],
                ],
            ],
            '_meta' => ['source' => 'machine-sale'],
        ];
    }

    private function qrFromStoredSale(MachineSale $sale, bool $replayed): MachineSaleQrData
    {
        $attempt = $sale->paymentAttempt;
        $voucher = $sale->voucher;
        $policySnapshot = data_get($sale->metadata, 'machine_display_policy');
        $display = $attempt instanceof PaymentAttempt && is_array($policySnapshot)
            ? $this->qrContent->resolve($attempt, MachineDisplayPolicyData::fromSnapshot($policySnapshot))
            : null;
        $resolvedFormat = data_get($policySnapshot, 'resolved_format');
        $expectedHash = data_get($policySnapshot, 'content_hash');
        $expectedProviderGenerated = data_get($policySnapshot, 'provider_generated');
        $storedFormat = is_array($display) && is_string($display['format'] ?? null) ? $display['format'] : null;
        $storedValue = is_array($display) && is_string($display['value'] ?? null) ? $display['value'] : null;
        $storedProviderGenerated = is_array($display) && is_bool($display['provider_generated'] ?? null) ? $display['provider_generated'] : null;

        if (! $attempt instanceof PaymentAttempt
            || ! $voucher instanceof Voucher
            || ! is_array($display)
            || ! is_string($storedValue)
            || $storedValue === ''
            || ! is_string($storedFormat)
            || ! is_string($resolvedFormat)
            || ! is_string($expectedHash)
            || ! is_bool($expectedProviderGenerated)) {
            throw new MachineSaleQrPolicyRejected(
                saleReference: (string) $sale->getKey(),
                classification: 'missing_stored_policy_evidence',
            );
        }

        if ($storedFormat !== $resolvedFormat) {
            throw new MachineSaleQrPolicyRejected((string) $sale->getKey(), 'stored_display_format_mismatch');
        }

        if (! hash_equals($expectedHash, hash('sha256', $storedValue))) {
            throw new MachineSaleQrPolicyRejected((string) $sale->getKey(), 'stored_display_content_hash_mismatch');
        }

        if ($storedProviderGenerated !== $expectedProviderGenerated) {
            throw new MachineSaleQrPolicyRejected((string) $sale->getKey(), 'stored_display_origin_mismatch');
        }

        return new MachineSaleQrData(
            saleReference: (string) $sale->getKey(),
            payCode: (string) $voucher->code,
            paymentAttemptReference: $attempt->reference,
            qrContent: $storedValue,
            qrFormat: $resolvedFormat,
            replayed: $replayed,
        );
    }

    private function finalizeQr(MachineSale $sale, Voucher $voucher, PaymentAttempt $attempt, MachineDisplayPolicyData $policy): MachineSaleQrData
    {
        try {
            $display = $this->qrContent->resolve($attempt, $policy);
        } catch (Throwable) {
            $failure = $this->markReviewRequired($sale, $policy, $voucher, $attempt, 'qr_decode_verification_failed');
            throw new MachineSaleQrPolicyRejected((string) $sale->getKey(), 'qr_decode_verification_failed', $failure);
        }
        $value = is_array($display) && is_string($display['value'] ?? null) ? $display['value'] : null;
        $format = is_array($display) && is_string($display['format'] ?? null) ? $display['format'] : null;
        $providerGenerated = is_array($display) && is_bool($display['provider_generated'] ?? null) ? $display['provider_generated'] : null;
        $classification = null;

        if ($value === null || $value === '') {
            $classification = 'missing_display_content';
        } elseif ($format === null || ! in_array($format, $policy->allowedFormats, true)) {
            $classification = 'unsupported_display_format';
        } elseif (mb_strlen($value) > $policy->maximumContentLength) {
            $classification = 'display_content_too_long';
        } elseif ($policy->providerContentRequired && $providerGenerated !== true) {
            $classification = 'display_content_not_provider_generated';
        }

        if ($classification !== null) {
            $failure = $this->markReviewRequired($sale, $policy, $voucher, $attempt, $classification, $format, $value, $providerGenerated);
            throw new MachineSaleQrPolicyRejected((string) $sale->getKey(), $classification, $failure);
        }

        $snapshot = $policy->snapshot([
            'format' => $format,
            'provider_generated' => $providerGenerated,
            'content_hash' => hash('sha256', $value),
            'resolved_at' => now()->toIso8601String(),
        ]);

        $this->linkFinancialRecords($sale, $voucher, $attempt, $snapshot, MachineSaleStatus::AwaitingPayment);

        return new MachineSaleQrData(
            saleReference: (string) $sale->getKey(),
            payCode: (string) $voucher->code,
            paymentAttemptReference: $attempt->reference,
            qrContent: $value,
            qrFormat: $format,
            replayed: false,
        );
    }

    /** @param MachineDisplayPolicyData|array<string, mixed> $policy */
    private function linkFinancialRecords(MachineSale $sale, Voucher $voucher, PaymentAttempt $attempt, MachineDisplayPolicyData|array $policy, MachineSaleStatus $status): void
    {
        $snapshot = $policy instanceof MachineDisplayPolicyData ? $policy->snapshot() : $policy;

        DB::transaction(function () use ($sale, $voucher, $attempt, $snapshot, $status): void {
            $locked = MachineSale::query()->lockForUpdate()->findOrFail($sale->getKey());
            $metadata = $locked->metadata ?? [];
            $metadata['machine_display_policy'] = $snapshot;
            $locked->forceFill([
                'voucher_id' => $voucher->getKey(),
                'payment_attempt_id' => $attempt->getKey(),
                'status' => $status,
                'metadata' => $metadata,
            ])->save();
        }, 3);
    }

    /** @return array<string, mixed> */
    private function markReviewRequired(MachineSale $sale, MachineDisplayPolicyData $policy, Voucher $voucher, PaymentAttempt $attempt, string $classification, ?string $format = null, ?string $value = null, ?bool $providerGenerated = null): array
    {
        $resolvedAt = now()->toIso8601String();
        $failure = [
            'classification' => $classification,
            'policy_identifier' => $policy->policyIdentifier,
            'policy_version' => $policy->policyVersion,
            'channel' => $policy->channel,
            'format' => $format,
            'content_hash' => $value === null ? null : hash('sha256', $value),
            'provider_generated' => $providerGenerated,
            'failed_at' => $resolvedAt,
            'pay_code_reference' => (string) $voucher->getKey(),
            'payment_attempt_reference' => $attempt->reference,
        ];

        DB::transaction(function () use ($sale, $policy, $failure, $format, $value, $providerGenerated, $resolvedAt): void {
            $locked = MachineSale::query()->lockForUpdate()->findOrFail($sale->getKey());
            $metadata = $locked->metadata ?? [];
            $snapshot = $policy->snapshot([
                'format' => $format,
                'provider_generated' => $providerGenerated,
                'content_hash' => $value === null ? null : hash('sha256', $value),
                'resolved_at' => $resolvedAt,
            ]);
            $snapshot['failure'] = $failure;
            $metadata['machine_display_policy'] = $snapshot;
            $locked->forceFill(['status' => MachineSaleStatus::ReviewRequired, 'metadata' => $metadata])->save();
        }, 3);

        return $failure;
    }

    private function assertValid(PartnerApiClient $client, CreateMachineSaleData $data): void
    {
        if (! $client->isActive()) {
            throw new LogicException('The machine client is not commissioned.');
        }

        foreach ([$data->environment, $data->deviceNo, $data->orderNo, $data->merchantNo, $data->productId, $data->productName, $data->purpose, $data->callbackProfile] as $value) {
            if (trim($value) === '') {
                throw new InvalidArgumentException('Machine sale fields must not be blank.');
            }
        }

        if ($data->amountMinor <= 0 || strtoupper($data->currency) !== 'PHP') {
            throw new InvalidArgumentException('Machine sales require a positive PHP amount.');
        }
    }

    private function lockKey(PartnerApiClient $client, CreateMachineSaleData $data): string
    {
        return 'x-change:machine-sale:'.hash('sha256', implode('|', [$client->getKey(), $data->environment, $data->deviceNo, $data->orderNo]));
    }

    private function machineSessionKey(PartnerApiClient $client, CreateMachineSaleData $data): string
    {
        return 'machine-sale:'.$client->reference.':'.$data->environment.':'.$data->deviceNo.':'.$data->orderNo;
    }

    private function fingerprint(CreateMachineSaleData $data): string
    {
        return hash('sha256', json_encode([
            $data->merchantNo,
            $data->productId,
            $data->productName,
            $data->amountMinor,
            strtoupper($data->currency),
            $data->purpose,
            $data->callbackProfile,
            $data->metadata,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
