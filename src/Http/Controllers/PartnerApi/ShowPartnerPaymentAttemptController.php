<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\PartnerApi;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Enums\PaymentAttemptStatus;
use LBHurtado\XChange\Models\PaymentAttempt;
use LBHurtado\XChange\Services\ApiResponseFactory;
use LBHurtado\XChange\Services\PartnerApi\PartnerApiRequestContext;

class ShowPartnerPaymentAttemptController extends Controller
{
    public function __invoke(string $code, string $reference, PartnerApiRequestContext $context, ApiResponseFactory $responses): JsonResponse
    {
        $issuer = $context->issuer();
        $voucher = Voucher::query()->where('code', strtoupper(trim($code)))
            ->where('owner_type', $issuer->getMorphClass())->where('owner_id', (string) $issuer->getKey())->firstOrFail();
        $attempt = PaymentAttempt::query()->whereBelongsTo($voucher)->where('reference', $reference)->firstOrFail();
        $state = match ($attempt->status) {
            PaymentAttemptStatus::PendingInstructions => 'preparing',
            PaymentAttemptStatus::AwaitingPayment => 'awaiting_payment',
            PaymentAttemptStatus::Verifying => 'checking',
            PaymentAttemptStatus::Verified => 'verified_settlement_pending',
            PaymentAttemptStatus::Settled => 'settled',
            PaymentAttemptStatus::CreditedToClientFunds => 'credited_to_client_funds',
            PaymentAttemptStatus::Suspense => 'review_required',
            PaymentAttemptStatus::Expired => 'expired',
            PaymentAttemptStatus::Cancelled => 'cancelled',
        };

        return $responses->success([
            'schema' => 'x-change.partner-payment-attempt-status.v1',
            'code' => (string) $voucher->code,
            'reference' => $attempt->reference,
            'state' => $state,
            'amount_minor' => $attempt->expected_amount_minor,
            'currency' => $attempt->currency,
            'expires_at' => $attempt->expires_at?->toIso8601String(),
            'last_checked_at' => $attempt->last_checked_at?->toIso8601String(),
        ]);
    }
}
