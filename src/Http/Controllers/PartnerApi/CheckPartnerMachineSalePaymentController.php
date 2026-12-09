<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\PartnerApi;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\RateLimiter;
use LBHurtado\XChange\Actions\Payment\VerifyPaymentAttempt;
use LBHurtado\XChange\Enums\PaymentAttemptStatus;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Models\MachineSale;
use LBHurtado\XChange\Services\ApiResponseFactory;
use LBHurtado\XChange\Services\PartnerApi\PartnerApiRequestContext;
use Throwable;

final class CheckPartnerMachineSalePaymentController extends Controller
{
    public function __invoke(string $device, string $order, PartnerApiRequestContext $context, VerifyPaymentAttempt $verify, ApiResponseFactory $responses): JsonResponse
    {
        $matches = MachineSale::query()->where('partner_api_client_id', $context->client()->getKey())
            ->where('device_no', $device)->where('order_no', $order)->limit(2)->get();
        abort_unless($matches->count() === 1, 404);
        $sale = $matches->first();
        $attempt = $sale->paymentAttempt;
        abort_if($attempt === null || $attempt->voucher_id !== $sale->voucher_id, 404);

        try {
            $provider = strtolower(trim((string) $attempt->provider_code));
            $limit = max(1, min(
                (int) config('x-change.funding.verification_provider_rate_limit_per_minute', 30),
                (int) config('x-change.payment.attempts.verification_provider_rate_limit_per_minute', 30),
            ));
            // Match the existing queue middleware's provider-wide limiter key.
            $checked = RateLimiter::attempt(
                md5('x-change-provider-verification'.$provider),
                $limit,
                fn () => $verify->handle($attempt, PaymentVerificationTrigger::Operator),
                60,
            );
            if ($checked === false) {
                return $responses->error('Payment checking is temporarily busy.', 'PAYMENT_CHECK_RATE_LIMITED', [], 429)
                    ->header('Cache-Control', 'no-store, private');
            }
            $attempt = $checked;
        } catch (LockTimeoutException) {
            return $responses->success(['state' => 'checking'])->header('Cache-Control', 'no-store, private');
        } catch (Throwable $exception) {
            $attempt = $attempt->fresh();
            if ($attempt?->status !== PaymentAttemptStatus::Verified) {
                report($exception);

                return $responses->error('Payment checking is temporarily unavailable.', 'PAYMENT_CHECK_UNAVAILABLE', [], 503)
                    ->header('Cache-Control', 'no-store, private');
            }
            report($exception);
        }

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

        return $responses->success(['state' => $state, 'last_checked_at' => $attempt->last_checked_at?->toIso8601String()])
            ->header('Cache-Control', 'no-store, private');
    }
}
