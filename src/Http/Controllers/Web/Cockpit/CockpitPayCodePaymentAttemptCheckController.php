<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use LBHurtado\XChange\Actions\Payment\VerifyPaymentAttempt;
use LBHurtado\XChange\Contracts\VoucherAccessContract;
use LBHurtado\XChange\Enums\PaymentAttemptStatus;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Models\PaymentAttempt;
use LBHurtado\XChange\Services\Cockpit\CockpitPayCodeDetailAccess;
use LBHurtado\XChange\Services\Payment\PaymentAttemptPresenter;
use LBHurtado\XChange\Services\Payment\PaymentAttemptSessionGuard;
use LBHurtado\XChange\Services\Payment\ProviderVerificationBudget;
use Throwable;

final class CockpitPayCodePaymentAttemptCheckController extends Controller
{
    public function __construct(
        private readonly VoucherAccessContract $vouchers,
        private readonly CockpitPayCodeDetailAccess $access,
        private readonly PaymentAttemptSessionGuard $sessions,
        private readonly VerifyPaymentAttempt $verify,
        private readonly PaymentAttemptPresenter $presenter,
    ) {}

    public function __invoke(Request $request, string $code, PaymentAttempt $attempt): JsonResponse
    {
        abort_unless((bool) config('x-change.payment.attempts.enabled', true), 404);

        $voucher = $this->vouchers->findByCode($code);
        abort_if($voucher === null, 404);
        abort_unless(
            $request->user() !== null
            && $this->access->canView($request->user(), $voucher)
            && $attempt->voucher_id === $voucher->getKey(),
            404,
        );

        $browserKey = (string) $request->session()->get('x-change.cockpit.payment.browser-key', '');
        $this->sessions->assertOwner($attempt, $browserKey);

        if (in_array($attempt->status, [PaymentAttemptStatus::AwaitingPayment, PaymentAttemptStatus::Verifying, PaymentAttemptStatus::Expired], true)) {
            $budget = app(ProviderVerificationBudget::class)->acquire($attempt->provider_code);
            abort_unless($budget['allowed'], 429, 'Payment checks are busy. Try again shortly.', [
                'Retry-After' => (string) $budget['retry_after'],
            ]);
        }

        try {
            $checked = $this->verify->handle($attempt, PaymentVerificationTrigger::Operator);
        } catch (Throwable $exception) {
            $checked = $attempt->fresh();

            if ($checked?->status !== PaymentAttemptStatus::Verified) {
                throw $exception;
            }

            report($exception);
        }

        return response()->json([
            'schema' => 'x-change.cockpit.payment-attempt-check.v1',
            'attempt' => $this->presenter->present($checked),
            'message' => $this->message($checked->status),
        ])->withHeaders([
            'Cache-Control' => 'no-store, private, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function message(PaymentAttemptStatus $status): string
    {
        return match ($status) {
            PaymentAttemptStatus::Settled => 'Payment confirmed.',
            PaymentAttemptStatus::Verified => 'Payment verified — completing collection. Do not pay again.',
            PaymentAttemptStatus::AwaitingPayment => 'Awaiting payment. No exact settled payment is visible yet.',
            PaymentAttemptStatus::Suspense => 'Payment needs review.',
            PaymentAttemptStatus::Expired => 'Payment QR expired.',
            default => 'Payment verification is in progress.',
        };
    }
}
