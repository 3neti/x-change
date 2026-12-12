<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Integrations\XApi;

use DomainException;
use LBHurtado\XApi\Contracts\DeviceRegistry;
use LBHurtado\XApi\Data\RegisteredDevice;
use LBHurtado\XApiJetinno\Contracts\MachineSales;
use LBHurtado\XApiJetinno\QrCodePayload;
use LBHurtado\XApiJetinno\QrResult;
use LBHurtado\XChange\Actions\MachineSale\CreateMachineSale;
use LBHurtado\XChange\Actions\MachineSale\RecordMachineSaleDispensingResult;
use LBHurtado\XChange\Actions\MachineSale\RequestMachineSaleRefundReview;
use LBHurtado\XChange\Data\MachineSale\CreateMachineSaleData;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Models\PartnerApiClient;
use LBHurtado\XChange\Services\MachineSale\MachineDisplayPolicyResolver;
use LBHurtado\XChange\Services\MachineSale\MachineRequestStatus;

final readonly class JetinnoMachineSales implements MachineSales
{
    public function __construct(
        private DeviceRegistry $registry,
        private CreateMachineSale $create,
        private RecordMachineSaleDispensingResult $record,
        private RequestMachineSaleRefundReview $refund,
        private MachineDisplayPolicyResolver $displayPolicies,
    ) {}

    public function issue(QrCodePayload $payload): QrResult
    {
        $environment = (string) config('jetinno.environment');
        $device = $this->registry->findActive($environment, $payload->deviceNo);
        if ($device === null || ($payload->merchantNo !== '' && $device->merchantNumber !== $payload->merchantNo)) {
            throw new DomainException('The machine is not available for this merchant.');
        }
        $receivedAt = now();
        $status = app(MachineRequestStatus::class);
        try {
            $result = $this->issueForDevice($payload, $device, $environment);
        } catch (DomainException $exception) {
            $status->record($device->partnerClientId, $environment, $payload->deviceNo, $payload->orderNo, 'rejected', $receivedAt);
            throw $exception;
        }

        $status->record($device->partnerClientId, $environment, $payload->deviceNo, $payload->orderNo, 'generated', $receivedAt);

        return $result;
    }

    private function issueForDevice(QrCodePayload $payload, RegisteredDevice $device, string $environment): QrResult
    {
        $maximumAmount = (int) config('x-change.machine_sales.jetinno_maximum_amount_minor', 100_000);
        if ($payload->amountCentavos < 1 || $payload->amountCentavos > $maximumAmount) {
            throw new DomainException('The requested amount is outside the machine payment limit.');
        }
        $host = parse_url($payload->notifyUrl, PHP_URL_HOST);
        if (filter_var($payload->notifyUrl, FILTER_VALIDATE_URL) === false || parse_url($payload->notifyUrl, PHP_URL_SCHEME) !== 'https' || ! is_string($host) || ! in_array($host, config('jetinno.allowed_notify_hosts', []), true)) {
            throw new DomainException('The notification address is not configured.');
        }
        $client = PartnerApiClient::query()->findOrFail($device->partnerClientId);
        $expectedClientEnvironment = match ($environment) {
            'test', 'sandbox' => 'sandbox',
            'production' => 'production',
            default => throw new DomainException('The Jetinno environment is not supported.'),
        };
        if ($client->environment !== $expectedClientEnvironment) {
            throw new DomainException('The machine and its x-change client must use the same environment.');
        }
        $policy = $this->displayPolicies->resolve($client);
        $channelLimit = (int) config('jetinno.max_qr_content_length', 128);
        if ($channelLimit < 1 || $channelLimit > 175 || $policy->maximumContentLength > $channelLimit) {
            throw new DomainException('The machine display policy exceeds the Jetinno QR length limit.');
        }
        $connection = config('jetinno.connection');
        if (! is_string($connection) || $connection === '') {
            throw new DomainException('The Jetinno connection is not configured.');
        }
        $result = $this->create->handle($client, new CreateMachineSaleData(
            environment: $environment,
            deviceNo: $payload->deviceNo,
            orderNo: $payload->orderNo,
            merchantNo: $device->merchantNumber,
            productId: $payload->productId,
            productName: $payload->productName,
            amountMinor: $payload->amountCentavos,
            currency: 'PHP',
            purpose: sprintf('Jetinno %s %s', $payload->deviceNo, $payload->productName),
            callbackProfile: 'jetinno',
            attach: $payload->attach,
            metadata: ['x_api_connection' => $connection, 'jetinno_notify_url' => $payload->notifyUrl, 'jetinno_pay_type' => (string) config('jetinno.qr_pay_type', '1001')],
        ));

        return new QrResult($result->qrContent);
    }

    public function recordDispensingResult(string $deviceNo, string $orderNo, bool $successful, array $payload): void
    {
        $sale = $this->sale($deviceNo, $orderNo);
        if (($payload['productId'] ?? null) !== $sale->product_id || ! $this->matchesAmount($payload['orderAmount'] ?? null, (int) $sale->amount_minor)) {
            throw new DomainException('The dispensing result does not match the original sale.');
        }
        $this->record->handle($sale, $successful, $payload);
    }

    public function requestRefundReview(string $deviceNo, string $orderNo, string $reason, array $payload): void
    {
        $sale = $this->sale($deviceNo, $orderNo);
        if (! $this->matchesAmount($payload['refundAmount'] ?? null, (int) $sale->amount_minor)) {
            throw new DomainException('The refund request does not match the original sale amount.');
        }
        $this->refund->handle($sale, $reason, $payload);
    }

    private function matchesAmount(mixed $value, int $expected): bool
    {
        if ((! is_string($value) && ! is_int($value)) || ! ctype_digit((string) $value)) {
            return false;
        }

        return ltrim((string) $value, '0') === (string) $expected;
    }

    private function sale(string $deviceNo, string $orderNo): MachineSale
    {
        return MachineSale::query()->where('environment', (string) config('jetinno.environment'))
            ->where('device_no', $deviceNo)->where('order_no', $orderNo)->sole();
    }
}
