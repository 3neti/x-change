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
use LBHurtado\XChange\Data\MachineSale\MachineSaleQrData;
use LBHurtado\XChange\Enums\MachineSaleStatus;
use LBHurtado\XChange\Enums\PaymentQrDeliveryMode;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Jobs\Payment\VerifyPaymentAttemptJob;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Models\PartnerApiClient;
use LogicException;

final readonly class CreateMachineSale
{
    public function __construct(
        private GeneratePayCode $payCodes,
        private CreatePaymentAttempt $paymentAttempts,
        private IssuePaymentInstructions $paymentInstructions,
    ) {}

    public function handle(PartnerApiClient $client, CreateMachineSaleData $data): MachineSaleQrData
    {
        $this->assertValid($client, $data);

        return Cache::lock($this->lockKey($client, $data), 90)->block(10, function () use ($client, $data): MachineSaleQrData {
            $fingerprint = $this->fingerprint($data);
            $sale = DB::transaction(function () use ($client, $data, $fingerprint): MachineSale {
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
                    'metadata' => $data->metadata,
                ]);

                if (! hash_equals($sale->request_fingerprint, $fingerprint)) {
                    throw new LogicException('The machine order was reused with different payment details.');
                }

                return $sale;
            }, 3);

            $replayed = $sale->voucher_id !== null && $sale->payment_attempt_id !== null;
            if (! $replayed) {
                $issued = $this->payCodes->handle($this->instructions($client, $data));
                $voucher = Voucher::query()->findOrFail($issued->voucher_id);
                $attempt = $this->paymentAttempts->handle(
                    voucher: $voucher,
                    provider: strtolower($data->provider),
                    browserKey: $this->machineSessionKey($client, $data),
                    idempotencyKey: $this->machineSessionKey($client, $data),
                    qrDeliveryModes: [PaymentQrDeliveryMode::ApiPayload],
                );
                $attempt = $this->paymentInstructions->handle($attempt);

                $sale->forceFill([
                    'voucher_id' => $voucher->getKey(),
                    'payment_attempt_id' => $attempt->getKey(),
                    'status' => MachineSaleStatus::AwaitingPayment,
                ])->save();

                VerifyPaymentAttemptJob::dispatch(
                    paymentAttemptId: (int) $attempt->getKey(),
                    providerCode: $attempt->provider_code,
                    trigger: PaymentVerificationTrigger::Schedule,
                )->delay(now()->addSeconds(max(0, (int) config(
                    'x-change.machine_sales.initial_verification_delay_seconds',
                    15,
                ))));
            }

            return $this->qr($sale->refresh()->load('voucher', 'paymentAttempt'), $replayed);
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
            'cash' => ['amount' => $amount, 'currency' => strtoupper($data->currency), 'validation' => ['country' => 'PH']],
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

    private function qr(MachineSale $sale, bool $replayed): MachineSaleQrData
    {
        $attempt = $sale->paymentAttempt;
        $voucher = $sale->voucher;
        $display = data_get($attempt?->instructions_ciphertext, 'qr_code.display_content');

        if (! $attempt instanceof \LBHurtado\XChange\Models\PaymentAttempt
            || ! $voucher instanceof Voucher
            || ! is_array($display)
            || ! is_string($display['format'] ?? null)
            || ! is_string($display['value'] ?? null)
            || $display['value'] === '') {
            throw new LogicException('The payment provider did not supply machine-compatible QR content.');
        }

        if (mb_strlen($display['value']) > 256) {
            throw new LogicException('The provider QR content exceeds the machine channel limit.');
        }

        return new MachineSaleQrData(
            saleReference: (string) $sale->getKey(),
            payCode: (string) $voucher->code,
            paymentAttemptReference: $attempt->reference,
            qrContent: $display['value'],
            qrFormat: $display['format'],
            replayed: $replayed,
        );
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
