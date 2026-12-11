<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Payment;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Actions\Payment\VerifyPaymentAttempt;
use LBHurtado\XChange\Enums\PaymentAttemptStatus;
use LBHurtado\XChange\Enums\PaymentVerificationTrigger;
use LBHurtado\XChange\Models\PaymentAttempt;
use LBHurtado\XChange\Services\Payment\PaymentAttemptSessionGuard;
use LBHurtado\XChange\Services\Payment\ProviderVerificationBudget;
use Throwable;

class PaymentVerificationCheckController extends Controller
{
    public function __invoke(
        Request $request,
        string $code,
        PaymentAttempt $attempt,
        PaymentAttemptSessionGuard $sessions,
        VerifyPaymentAttempt $verify,
        ProviderVerificationBudget $budget,
    ): RedirectResponse {
        $voucher = Voucher::query()
            ->where('code', strtoupper(trim($code)))
            ->firstOrFail();

        abort_unless($attempt->voucher_id === $voucher->getKey(), 404);

        $browserKey = (string) $request->session()->get('x-change.payment.browser-key', '');
        $sessions->assertOwner($attempt, $browserKey);

        $attempt->refresh();
        if (in_array($attempt->status, [PaymentAttemptStatus::AwaitingPayment, PaymentAttemptStatus::Verifying, PaymentAttemptStatus::Expired], true)) {
            $allowance = $budget->acquire($attempt->provider_code);
            abort_unless($allowance['allowed'], 429, 'Payment checks are busy. Try again shortly.', [
                'Retry-After' => (string) $allowance['retry_after'],
            ]);
        }

        try {
            $checked = $verify->handle($attempt, PaymentVerificationTrigger::Payer)->load('events');
        } catch (LockTimeoutException) {
            abort(429, 'A payment check is already running.', ['Retry-After' => '5']);
        } catch (Throwable $exception) {
            $checked = $attempt->fresh();
            if ($checked?->status !== PaymentAttemptStatus::Verified) {
                throw $exception;
            }
            report($exception);
        }

        return redirect()
            ->route('x-change.pay.show', [
                'code' => $voucher->code,
                'attempt' => $checked->reference,
            ])
            ->with('payment_notice', $this->notice($checked));
    }

    private function notice(PaymentAttempt $attempt): string
    {
        if ($attempt->status === PaymentAttemptStatus::AwaitingPayment
            && $attempt->events->sortByDesc('sequence')->first()?->event_type === 'provider_verification_unavailable') {
            return 'Payment verification is temporarily unavailable. Please do not pay again.';
        }

        return match ($attempt->status) {
            PaymentAttemptStatus::Settled => 'Payment confirmed from NetBank history.',
            PaymentAttemptStatus::CreditedToClientFunds => 'The payment was credited to the Pay Code issuer’s Client Funds. It was not applied to this Pay Code.',
            PaymentAttemptStatus::Verified => 'Your bank payment is verified. Collection completion is pending. Do not pay again.',
            PaymentAttemptStatus::AwaitingPayment => 'Awaiting payment. Do not pay again if you already paid.',
            PaymentAttemptStatus::Suspense => 'NetBank returned payment evidence that needs review.',
            PaymentAttemptStatus::Expired => 'This payment QR has expired.',
            default => 'NetBank verification is in progress.',
        };
    }
}
