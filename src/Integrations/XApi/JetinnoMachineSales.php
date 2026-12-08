<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Integrations\XApi;

use DomainException;
use LBHurtado\XApi\Contracts\MachineRegistry;
use LBHurtado\XApiJetinno\Contracts\MachineSales;
use LBHurtado\XApiJetinno\QrCodePayload;
use LBHurtado\XApiJetinno\QrResult;
use LBHurtado\XChange\Actions\MachineSale\CreateMachineSale;
use LBHurtado\XChange\Actions\MachineSale\RecordMachineSaleDispensingResult;
use LBHurtado\XChange\Actions\MachineSale\RequestMachineSaleRefundReview;
use LBHurtado\XChange\Data\MachineSale\CreateMachineSaleData;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Models\PartnerApiClient;

final readonly class JetinnoMachineSales implements MachineSales
{
    public function __construct(
        private MachineRegistry $registry,
        private CreateMachineSale $create,
        private RecordMachineSaleDispensingResult $record,
        private RequestMachineSaleRefundReview $refund,
    ) {}

    public function issue(QrCodePayload $payload): QrResult
    {
        $environment = (string) config('jetinno.environment');
        $product = $this->registry->findProduct($environment, $payload->deviceNo, $payload->productId);
        if ($product === null || $product->merchantNo !== $payload->merchantNo || $product->productName !== $payload->productName || $product->amountMinor !== $payload->amountCentavos) {
            throw new DomainException('The machine or product is not available at the requested price.');
        }
        $host = parse_url($payload->notifyUrl, PHP_URL_HOST);
        if (filter_var($payload->notifyUrl, FILTER_VALIDATE_URL) === false || parse_url($payload->notifyUrl, PHP_URL_SCHEME) !== 'https' || ! is_string($host) || ! in_array($host, config('jetinno.allowed_notify_hosts', []), true)) {
            throw new DomainException('The notification address is not configured.');
        }
        $client = PartnerApiClient::query()->findOrFail($product->partnerClientId);
        $expectedClientEnvironment = match ($environment) {
            'test', 'sandbox' => 'sandbox',
            'production' => 'production',
            default => throw new DomainException('The Jetinno environment is not supported.'),
        };
        if ($client->environment !== $expectedClientEnvironment) {
            throw new DomainException('The machine and its x-change client must use the same environment.');
        }
        $connection = config('jetinno.connection');
        if (! is_string($connection) || $connection === '') {
            throw new DomainException('The Jetinno connection is not configured.');
        }
        $result = $this->create->handle($client, new CreateMachineSaleData(
            environment: $environment,
            deviceNo: $payload->deviceNo,
            orderNo: $payload->orderNo,
            merchantNo: $payload->merchantNo,
            productId: $payload->productId,
            productName: $payload->productName,
            amountMinor: $payload->amountCentavos,
            currency: 'PHP',
            purpose: sprintf('Jetinno %s %s', $payload->deviceNo, $payload->productName),
            callbackProfile: 'jetinno',
            attach: $payload->attach,
            metadata: ['x_api_connection' => $connection, 'jetinno_notify_url' => $payload->notifyUrl, 'jetinno_pay_type' => $payload->payType],
        ));

        return new QrResult($result->qrContent);
    }

    public function recordDispensingResult(string $deviceNo, string $orderNo, bool $successful, array $payload): void
    {
        $this->record->handle($this->sale($deviceNo, $orderNo), $successful, $payload);
    }

    public function requestRefundReview(string $deviceNo, string $orderNo, string $reason, array $payload): void
    {
        $this->refund->handle($this->sale($deviceNo, $orderNo), $reason, $payload);
    }

    private function sale(string $deviceNo, string $orderNo): MachineSale
    {
        return MachineSale::query()->where('environment', (string) config('jetinno.environment'))
            ->where('device_no', $deviceNo)->where('order_no', $orderNo)->sole();
    }
}
