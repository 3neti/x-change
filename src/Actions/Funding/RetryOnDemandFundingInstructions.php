<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\Funding;

use Illuminate\Support\Facades\DB;
use LBHurtado\XChange\Enums\FundingIntentStatus;
use LBHurtado\XChange\Enums\PayCodeIssuanceFundingOrderStatus;
use LBHurtado\XChange\Exceptions\OnDemandFundingInstructionsUnavailable;
use LBHurtado\XChange\Models\PayCodeIssuanceFundingOrder;
use LBHurtado\XChange\Services\Funding\FundingInstructionFailureDetails;
use LBHurtado\XChange\Services\Funding\FundingProviderDiagnosticJournal;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

final readonly class RetryOnDemandFundingInstructions
{
    public function __construct(
        private IssueFundingInstructions $issue,
        private TransitionPayCodeIssuanceFundingOrder $transition,
        private FundingProviderDiagnosticJournal $diagnosticJournal,
    ) {}

    public function handle(
        PayCodeIssuanceFundingOrder $order,
        string $actorType,
        string $actorId,
    ): PayCodeIssuanceFundingOrder {
        $locked = DB::transaction(function () use ($order): PayCodeIssuanceFundingOrder {
            $current = PayCodeIssuanceFundingOrder::query()
                ->with('fundingIntent')
                ->lockForUpdate()
                ->findOrFail($order->getKey());

            if ($current->status !== PayCodeIssuanceFundingOrderStatus::IssuanceAttention
                || $current->voucher_id !== null
                || $current->funded_at !== null
                || $current->fundingIntent?->status !== FundingIntentStatus::PendingInstructions
                || ($current->reserved_client_funds_minor > 0 && $current->treasury_hold_reference === null)) {
                throw new ConflictHttpException('Funding instructions cannot be retried for this order.');
            }

            return $current;
        }, attempts: 5);

        try {
            $this->issue->handle(
                $locked->fundingIntent,
                $actorType,
                $actorId,
            );
        } catch (Throwable $exception) {
            $failure = FundingInstructionFailureDetails::from($exception);
            $metadata = (array) $locked->metadata;
            $metadata['funding_instruction_failure'] = [
                ...$failure->safeDiagnostics(),
                'order_reference' => $locked->reference,
                'funding_intent_reference' => $locked->fundingIntent?->reference,
                'failed_at' => now()->toIso8601String(),
            ];
            $this->transition->handle(
                order: $locked,
                status: PayCodeIssuanceFundingOrderStatus::IssuanceAttention,
                eventType: 'funding_instructions_retry_failed',
                actorType: self::class,
                actorId: $locked->reference,
                attributes: ['metadata' => $metadata],
                metadata: [
                    ...$failure->safeDiagnostics(),
                    'order_reference' => $locked->reference,
                    'funding_intent_reference' => $locked->fundingIntent?->reference,
                ],
            );
            $this->diagnosticJournal->record(
                event: 'instruction_retry_failed',
                requestReference: $locked->reference,
                orderReference: $locked->reference,
                intentReference: $locked->fundingIntent?->reference,
                diagnostics: $failure->safeDiagnostics(),
            );

            if (! FundingInstructionFailureDetails::isProviderFailure($exception)) {
                throw $exception;
            }

            throw new OnDemandFundingInstructionsUnavailable(
                orderReference: $locked->reference,
                fundingIntentReference: (string) ($locked->fundingIntent?->reference ?? ''),
                operation: $failure->operation,
                httpStatus: $failure->httpStatus,
                classification: $failure->classification,
            );
        }

        return $this->transition->handle(
            order: $locked->refresh(),
            status: PayCodeIssuanceFundingOrderStatus::AwaitingPayment,
            eventType: 'funding_instructions_retry_succeeded',
            actorType: $actorType,
            actorId: $actorId,
        );
    }
}
