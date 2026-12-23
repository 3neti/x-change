<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Jobs\Funding;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryHoldOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryHoldConsumptionData;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose;
use LBHurtado\XChange\Actions\Funding\TransitionPayCodeIssuanceFundingOrder;
use LBHurtado\XChange\Actions\IssuanceBatch\IssueIssuanceBatchPayCodes;
use LBHurtado\XChange\Contracts\AccountBalanceReadModelContract;
use LBHurtado\XChange\Contracts\TreasuryAccountPortfolioProvisioningContract;
use LBHurtado\XChange\Enums\IssuanceBatchStatus;
use LBHurtado\XChange\Enums\PayCodeIssuanceFundingOrderStatus;
use LBHurtado\XChange\Jobs\Payment\QueueIssuedPayCodeSmsJob;
use LBHurtado\XChange\Models\Checkout;
use LBHurtado\XChange\Models\IssuanceBatch;
use LBHurtado\XChange\Models\PayCodeIssuanceFundingOrder;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Queue\Concerns\HasSafeQueueTags;
use LBHurtado\XChange\Services\Banking\AssignedFundingTreasuryConnection;
use LBHurtado\XChange\Services\Funding\SettlementIssuanceRecoveryAssessment;
use LBHurtado\XChange\Services\PartnerApi\PartnerIssuanceReservationService;
use LBHurtado\XChange\Services\Reserve\IssuanceEscrowStrategies;
use LBHurtado\XChange\Services\Reserve\SharedIssuanceEscrow;
use LBHurtado\XChange\Services\Treasury\TreasuryAccountBalanceReadModel;
use RuntimeException;
use Throwable;

final class ResumeOnDemandPayCodeIssuanceJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use HasSafeQueueTags;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public int $uniqueFor = 900;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    /** @var list<int> */
    public array $backoff = [5, 15, 45, 120];

    public function __construct(public readonly int $fundingOrderId)
    {
        $this->onQueue((string) config(
            'x-change.issuance_funding.on_demand.queue',
            'x-change-issuance',
        ));
    }

    public function uniqueId(): string
    {
        return 'on-demand-pay-code-issuance:'.$this->fundingOrderId;
    }

    public function handle(
        TreasuryHoldOperationContract $holds,
        TreasuryAccountPortfolioProvisioningContract $portfolios,
        AccountBalanceReadModelContract $accountBalances,
        TransitionPayCodeIssuanceFundingOrder $transition,
        IssueIssuanceBatchPayCodes $issueBatch,
        SettlementIssuanceRecoveryAssessment $settlementFunding,
        PartnerIssuanceReservationService $partnerReservations,
    ): void {
        DB::transaction(function () use ($holds, $portfolios, $accountBalances, $transition, $issueBatch, $settlementFunding, $partnerReservations): void {
            $order = PayCodeIssuanceFundingOrder::query()
                ->lockForUpdate()
                ->findOrFail($this->fundingOrderId);

            if ($order->status === PayCodeIssuanceFundingOrderStatus::Issued) {
                return;
            }

            if ($order->status === PayCodeIssuanceFundingOrderStatus::Issuing
                && ReserveTransfer::query()->where('funding_order_id', $order->getKey())->exists()) {
                return;
            }

            if (data_get($order->metadata, 'provider_reversal') !== null) {
                throw new RuntimeException(
                    'The issuance funding order is blocked by a provider reversal.',
                );
            }

            if (Checkout::query()->where('funding_order_id', $order->getKey())
                ->whereHas('refundCase')->exists()) {
                throw new RuntimeException('The issuance funding order has a refund case.');
            }

            if (! in_array($order->status, [
                PayCodeIssuanceFundingOrderStatus::Funded,
                PayCodeIssuanceFundingOrderStatus::IssuanceAttention,
            ], true)
                || $order->treasury_hold_reference === null
                || $order->funded_at === null) {
                throw new RuntimeException('The issuance funding order is not ready to issue.');
            }

            $issuer = $this->issuer($order);
            $assignedConnection = app(AssignedFundingTreasuryConnection::class)->resolveForOrder($issuer, $order);
            $positions = $portfolios->provision(
                $issuer,
                [$order->connection_reference],
            )->positions;
            $clientFunds = collect($positions)->first(
                static fn ($position): bool => $position->purpose === TreasuryPositionPurpose::ClientFunds,
            );

            if ($clientFunds === null) {
                throw new RuntimeException('The Client Funds position required for issuance is unavailable.');
            }

            $metadata = (array) $order->metadata;
            if (data_get($metadata, 'issuance_retry.pending') === true) {
                data_set($metadata, 'issuance_retry.pending', false);
            }

            $order = $transition->handle(
                order: $order,
                status: PayCodeIssuanceFundingOrderStatus::Issuing,
                eventType: 'issuance_started',
                actorType: self::class,
                actorId: (string) $this->fundingOrderId,
                attributes: ['issuing_at' => now(), 'metadata' => $metadata],
            );
            $holds->consume(new TreasuryHoldConsumptionData(
                operationReference: 'issuance-hold-consume:'.$order->reference.':'.mb_strtolower((string) $order->treasury_hold_reference),
                holdReference: $order->treasury_hold_reference,
                destinationPositionReference: $clientFunds->positionReference,
                amountMinor: $order->required_amount_minor,
                currency: $order->currency,
                idempotencyKey: 'issuance-hold-consume-key:'.$order->reference.':'.mb_strtolower((string) $order->treasury_hold_reference),
                externalReference: 'issuance-funding-order:'.$order->reference,
            ));

            $instructions = $order->instructions_ciphertext;

            if (method_exists($accountBalances, 'forget')) {
                collect([
                    $order->provider,
                    data_get($instructions, 'provider'),
                ])->filter()
                    ->unique()
                    ->each(fn (string $provider) => $accountBalances->forget(
                        $issuer,
                        $order->currency,
                        $provider,
                    ));
            }

            $issuanceProvider = (string) data_get($instructions, 'provider', $order->provider);
            if ($assignedConnection !== null && $issuanceProvider !== $order->provider) {
                throw new RuntimeException('The issuance provider does not match the frozen funding account.');
            }
            $availableMinor = $assignedConnection === null
                ? $accountBalances->providerBalanceMinor($issuer, $issuanceProvider, $order->currency)
                : app(TreasuryAccountBalanceReadModel::class)->connectionBalanceMinor(
                    $issuer, $issuanceProvider, $assignedConnection->reference, $order->currency,
                );

            $requiredMinor = $order->required_amount_minor + $settlementFunding->assess($order)['required_minor'];
            if ($availableMinor === null || $availableMinor < $requiredMinor) {
                throw new RuntimeException(sprintf(
                    'Authoritative Client Funds are insufficient for issuance [provider=%s; available=%s; required=%d].',
                    $issuanceProvider,
                    $availableMinor === null ? 'unavailable' : (string) $availableMinor,
                    $requiredMinor,
                ));
            }

            $escrow = app(IssuanceEscrowStrategies::class)->forSource($assignedConnection !== null, $instructions);
            $batchReference = data_get($order->metadata, 'issuance_batch_reference')
                ?? data_get($instructions, 'metadata.issuance_batch_reference');
            if ($escrow instanceof SharedIssuanceEscrow && is_string($batchReference) && $batchReference !== '') {
                $batch = IssuanceBatch::query()->where('reference', $batchReference)->lockForUpdate()->firstOrFail();
                $issueBatch->handle($batch, $issuer, $order->reference, $order);
                $batch->refresh();
                $batchIssued = $batch->status === IssuanceBatchStatus::Issued;
                $transition->handle(
                    order: $order,
                    status: $batchIssued
                        ? PayCodeIssuanceFundingOrderStatus::Issued
                        : PayCodeIssuanceFundingOrderStatus::IssuanceAttention,
                    eventType: $batchIssued ? 'issuance_batch_issued' : 'issuance_batch_attention',
                    actorType: self::class,
                    actorId: (string) $this->fundingOrderId,
                    attributes: $batchIssued ? ['issued_at' => now()] : ['attention_at' => now()],
                    metadata: [
                        'batch_reference' => $batch->reference,
                        'batch_status' => $batch->status->value,
                    ],
                );
                Checkout::query()->where('funding_order_id', $order->getKey())
                    ->update(['status' => $batchIssued ? 'issued' : 'attention', 'updated_at' => now()]);

                return;
            }

            $result = $escrow->issue($issuer, $instructions, 'funded-order:'.$order->reference, $order);
            if ($result instanceof ReserveTransfer) {
                return;
            }

            $reservationId = data_get($instructions, '_meta.partner_issuance_reservation_id');
            if ($reservationId !== null) {
                $partnerReservations->complete((int) $reservationId, $order, $result);
            }

            $transition->handle(
                order: $order,
                status: PayCodeIssuanceFundingOrderStatus::Issued,
                eventType: 'pay_code_issued',
                actorType: self::class,
                actorId: (string) $this->fundingOrderId,
                attributes: [
                    'voucher_id' => $result->voucher_id,
                    'issued_at' => now(),
                ],
                metadata: ['pay_code' => $result->code],
            );
            Checkout::query()->where('funding_order_id', $order->getKey())
                ->update(['status' => 'issued', 'updated_at' => now()]);
            if (data_get($order->metadata, 'source') === 'public.auto-generate') {
                DB::afterCommit(static function () use ($order): void {
                    QueueIssuedPayCodeSmsJob::dispatch($order->getKey());
                });
            }
        }, attempts: 5);
    }

    public function failed(Throwable $exception): void
    {
        $order = PayCodeIssuanceFundingOrder::query()->find($this->fundingOrderId);

        if (! $order instanceof PayCodeIssuanceFundingOrder
            || ! in_array($order->status, [
                PayCodeIssuanceFundingOrderStatus::Funded,
                PayCodeIssuanceFundingOrderStatus::Issuing,
                PayCodeIssuanceFundingOrderStatus::IssuanceAttention,
            ], true)) {
            return;
        }

        $metadata = (array) $order->metadata;
        data_set($metadata, 'issuance_retry.pending', false);

        app(TransitionPayCodeIssuanceFundingOrder::class)->handle(
            order: $order,
            status: PayCodeIssuanceFundingOrderStatus::IssuanceAttention,
            eventType: 'issuance_attention_required',
            actorType: self::class,
            actorId: (string) $this->fundingOrderId,
            attributes: ['attention_at' => now(), 'metadata' => $metadata],
            metadata: ['exception' => $exception::class],
        );
    }

    private function issuer(PayCodeIssuanceFundingOrder $order): Model
    {
        if (! class_exists($order->issuer_type)
            || ! is_a($order->issuer_type, Model::class, true)) {
            throw new RuntimeException('The issuance funding owner type is unavailable.');
        }

        $issuer = $order->issuer_type::query()->find($order->issuer_id);

        if (! $issuer instanceof Model) {
            throw new RuntimeException('The issuance funding owner is unavailable.');
        }

        return $issuer;
    }
}
