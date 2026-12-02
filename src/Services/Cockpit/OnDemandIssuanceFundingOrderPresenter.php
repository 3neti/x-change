<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Cockpit;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Actions\Funding\RequestOnDemandPayCodeIssuanceRetry;
use LBHurtado\XChange\Contracts\ClaimShareCardUrlResolverContract;
use LBHurtado\XChange\Enums\FundingIntentStatus;
use LBHurtado\XChange\Enums\IssuanceBatchStatus;
use LBHurtado\XChange\Enums\PayCodeIssuanceFundingOrderStatus;
use LBHurtado\XChange\Models\Checkout;
use LBHurtado\XChange\Models\IssuanceBatch;
use LBHurtado\XChange\Models\PayCodeIssuanceFundingOrder;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\QrArtifactFactory;
use LBHurtado\XChange\Services\Stamp\StampProviderIdentity;
use Throwable;

final readonly class OnDemandIssuanceFundingOrderPresenter
{
    public function __construct(
        private FundingInstructionPresenter $instructions,
        private FundingMethodSelectorCockpitReadModel $selectors,
        private QrArtifactFactory $qrArtifacts,
        private ClaimShareCardUrlResolverContract $shareCardUrls,
        private RequestOnDemandPayCodeIssuanceRetry $retry,
        private ProviderFailureSupportBrief $supportBrief,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(
        PayCodeIssuanceFundingOrder $order,
        ?string $guestAccessToken = null,
        bool $public = false,
    ): array {
        $order->loadMissing(['fundingIntent.settlement', 'fundingIntent.events', 'voucher', 'events']);
        $batch = IssuanceBatch::query()->where('funding_order_id', $order->getKey())->first();
        $issuedBatchItem = $batch?->items()->where('status', 'issued')->first();
        $instructions = $order->fundingIntent === null
            ? []
            : $this->instructions->forIntent($order->fundingIntent);
        $checkout = $public ? Checkout::query()->where('funding_order_id', $order->getKey())->first() : null;
        $bankUnlocked = $checkout instanceof Checkout
            && $checkout->selected_method === 'bank_transfer'
            && $checkout->visitor_mobile_hash !== null;
        $selector = $this->selectors->forOnDemandIssuance(
            orderReference: $order->reference,
            amountMinor: $order->expected_payment_minor,
            currency: $order->currency,
            status: $order->status->value,
            expiresAt: $order->expires_at?->toIso8601String(),
            fundingInstructions: $instructions,
        );

        if ($public) {
            $selector['default_mode'] = $bankUnlocked ? 'bank_transfer' : 'self_top_up';
            if (! $bankUnlocked) {
                $selector['bank_transfer']['instructions'] = [];
            }
        }

        $result = [
            'schema' => 'x-change.cockpit.on-demand-issuance-funding.v1',
            'status' => $order->status->value,
            'funding_required' => $order->on_demand_amount_minor > 0,
            'lifecycle' => $this->lifecycle($order, $batch),
            'guest_access_token' => $public ? $guestAccessToken : null,
            'public_links' => $public ? [
                'recovery' => URL::temporarySignedRoute(
                    'x-change.public-auto-generate.recover',
                    now()->addDays(max(1, (int) config('x-change.public_auto_generate.recovery_link_ttl_days', 7))),
                    ['order' => $order->reference],
                ),
                'receipt' => URL::temporarySignedRoute(
                    'x-change.public-auto-generate.receipt',
                    now()->addDays(max(1, (int) config('x-change.public_auto_generate.receipt_link_ttl_days', 30))),
                    ['order' => $order->reference],
                ),
            ] : null,
            'actions' => $public ? [
                'show' => route('x-change.public-auto-generate.funding-orders.show', ['order' => $order->reference], false),
                'acknowledge' => route('x-change.public-auto-generate.funding-orders.acknowledge', ['order' => $order->reference], false),
                'verify' => route('x-change.public-auto-generate.funding-orders.verification', ['order' => $order->reference], false),
                'retry_issuance' => route('x-change.public-auto-generate.funding-orders.retry-issuance', ['order' => $order->reference], false),
                'funding_method' => route('x-change.public-auto-generate.funding-orders.funding-method', ['order' => $order->reference], false),
                'cancel' => route('x-change.public-auto-generate.funding-orders.cancel', ['order' => $order->reference], false),
            ] : [
                'show' => route(
                    'x-change.cockpit.quick-generate.funding-orders.show',
                    ['order' => $order->reference],
                    false,
                ),
                'acknowledge' => route(
                    'x-change.cockpit.quick-generate.funding-orders.acknowledge',
                    ['order' => $order->reference],
                    false,
                ),
                'verify' => route(
                    'x-change.cockpit.quick-generate.funding-orders.verification',
                    ['order' => $order->reference],
                    false,
                ),
                'retry_issuance' => route(
                    'x-change.cockpit.quick-generate.funding-orders.retry-issuance',
                    ['order' => $order->reference],
                    false,
                ),
                'retry_funding_instructions' => $this->canRetryFundingInstructions($order)
                    ? route(
                        'x-change.cockpit.quick-generate.funding-orders.retry-funding-instructions',
                        ['order' => $order->reference],
                        false,
                    )
                    : null,
                'cancel' => route(
                    'x-change.cockpit.quick-generate.funding-orders.cancel',
                    ['order' => $order->reference],
                    false,
                ),
            ],
            'batch' => $batch === null ? null : [
                'reference' => $batch->reference,
                'status' => $batch->status->value,
                'item_count' => $batch->item_count,
                'valid_item_count' => $batch->valid_item_count,
                'total_minor' => $batch->total_minor,
                'issued_item_count' => $batch->items()->where('status', 'issued')->count(),
                'download_url' => route(
                    'x-change.public-auto-generate.batches.download',
                    ['batch' => $batch->reference],
                    false,
                ),
                'workspace_url' => URL::temporarySignedRoute(
                    'x-change.public-auto-generate.batches.pay-codes',
                    now()->addDays(max(1, (int) config('x-change.public_auto_generate.receipt_link_ttl_days', 30))),
                    ['batch' => $batch->reference],
                ),
                'detail_url' => $batch->item_count === 1 && is_string($issuedBatchItem?->pay_code)
                    ? route(
                        'x-change.public-auto-generate.batches.pay-codes.detail',
                        ['batch' => $batch->reference, 'code' => $issuedBatchItem->pay_code],
                        false,
                    )
                    : null,
            ],
            'pricing' => [
                'pay_code_value' => (float) data_get($order->pricing_snapshot_ciphertext, 'pay_code_value', 0),
                'customer_charge' => (float) data_get($order->pricing_snapshot_ciphertext, 'customer_charge', 0),
                'total' => (float) data_get($order->pricing_snapshot_ciphertext, 'account_debit', $order->expected_payment_minor / 100),
                'currency' => $order->currency,
            ],
            'order' => [
                'reference' => $order->reference,
                'funding_basis' => $order->funding_basis->value,
                'required_amount_minor' => $order->required_amount_minor,
                'reserved_client_funds_minor' => $order->reserved_client_funds_minor,
                'on_demand_amount_minor' => $order->on_demand_amount_minor,
                'reconciliation_adjustment_minor' => $order->reconciliation_adjustment_minor,
                'expected_payment_minor' => $order->expected_payment_minor,
                'currency' => $order->currency,
                'status' => $order->status->value,
                'expires_at' => $order->expires_at?->toIso8601String(),
                'can_cancel' => in_array($order->status->value, [
                    'awaiting_payment',
                    'payer_acknowledged',
                    'issuance_attention',
                ], true) && $order->funded_at === null
                    && data_get($order->metadata, 'provider_reversal') === null,
                'late_payment_disposition' => $order->late_payment_disposition,
                'late_payment_detected_at' => $order->late_payment_detected_at?->toIso8601String(),
                'voucher' => ! $order->voucher instanceof Voucher
                    ? null
                    : $this->voucher($order->voucher, $order),
                'receipt' => $this->receipt($order),
            ],
            'monitor' => $this->monitor($order),
            'funding_instruction_failure' => $this->failure($order),
            'retry' => $this->retry->availability($order),
            'checkout' => $public ? [
                'reference' => $checkout?->reference,
                'selected_method' => $checkout?->selected_method ?? 'qr_ph',
                'bank_transfer_unlocked' => $bankUnlocked,
            ] : null,
            'funding_selector' => $selector,
        ];

        if ($result['funding_instruction_failure'] !== null) {
            $result['support'] = [
                'brief' => $this->supportBrief->make(
                    $result['funding_instruction_failure'],
                    $order->reference,
                    data_get($order->metadata, 'last_successful_provider_check'),
                ),
                'label' => config('x-change.claim.experience_ui.support_label') ?: 'Contact Support',
                'href' => config('x-change.claim.experience_ui.support_href'),
                'do_not_pay' => true,
            ];
        } else {
            $result['support'] = null;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function failure(PayCodeIssuanceFundingOrder $order): ?array
    {
        $failure = data_get($order->metadata, 'funding_instruction_failure');

        if (! is_array($failure)) {
            return null;
        }

        return [
            'operation' => is_string($failure['operation'] ?? null) ? $failure['operation'] : 'unknown',
            'http_status' => is_int($failure['http_status'] ?? null) ? $failure['http_status'] : null,
            'classification' => is_string($failure['classification'] ?? null)
                ? $failure['classification']
                : 'provider_unavailable',
            'retryable' => ($failure['retryable'] ?? false) === true,
            'order_reference' => $order->reference,
            'funding_intent_reference' => $order->fundingIntent?->reference,
            'failed_at' => is_string($failure['failed_at'] ?? null) ? $failure['failed_at'] : null,
            'user_message' => match ($failure['classification'] ?? null) {
                'authentication_failed' => 'NetBank authentication is unavailable.',
                'authorization_failed' => 'NetBank authorization was rejected.',
                'timeout' => 'NetBank did not respond in time.',
                'invalid_response' => 'NetBank returned an invalid response.',
                'matching_failure' => 'Payment evidence could not be matched safely.',
                default => 'NetBank is temporarily unavailable.',
            },
        ];
    }

    private function canRetryFundingInstructions(PayCodeIssuanceFundingOrder $order): bool
    {
        return $order->status === PayCodeIssuanceFundingOrderStatus::IssuanceAttention
            && $order->voucher_id === null
            && $order->funded_at === null
            && $order->fundingIntent?->status === FundingIntentStatus::PendingInstructions
            && ($order->reserved_client_funds_minor === 0 || $order->treasury_hold_reference !== null)
            && data_get($order->metadata, 'funding_instruction_failure.retryable') === true;
    }

    /**
     * @return array<string, mixed>
     */
    private function voucher(Voucher $voucher, PayCodeIssuanceFundingOrder $order): array
    {
        $claimUrl = route('x-change.claim.show', ['code' => $voucher->code]);
        $directClaimQr = $this->qrArtifacts->payCode((string) $voucher->code, $claimUrl);
        $claimEntryQr = $this->qrArtifacts->claimEntry((string) $voucher->code);
        $amount = data_get($order->instructions_ciphertext, 'cash.amount', 0);
        $currency = data_get($order->instructions_ciphertext, 'cash.currency', $order->currency);

        return [
            'code' => $voucher->code,
            'stamp_provider' => app(StampProviderIdentity::class)->forVoucher($voucher)['code'] ?? null,
            'stamp_presentation' => data_get($voucher, 'metadata.instructions.metadata.custom.stamp_presentation'),
            'amount' => is_numeric($amount) ? (float) $amount : 0.0,
            'currency' => is_string($currency) && $currency !== '' ? $currency : $order->currency,
            'claim_url' => $claimUrl,
            'claim_qr' => $directClaimQr->image_data_uri,
            'qr_artifacts' => [
                'direct_claim' => $directClaimQr->toArray(),
                'claim_entry' => $claimEntryQr->toArray(),
            ],
            'share_card_url' => $this->shareCardUrl($voucher),
            'detail_url' => Route::has('x-change.cockpit.pay-codes.show')
                ? route('x-change.cockpit.pay-codes.show', ['code' => $voucher->code], false)
                : null,
        ];
    }

    private function shareCardUrl(Voucher $voucher): string
    {
        try {
            return $this->shareCardUrls->resolve($voucher);
        } catch (Throwable) {
            return route('x-change.claim.share-card', ['code' => $voucher->code]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function lifecycle(PayCodeIssuanceFundingOrder $order, ?IssuanceBatch $batch = null): array
    {
        $current = $batch !== null && $batch->status !== IssuanceBatchStatus::Issued
            && $order->status->value === 'issued'
            ? 'attention'
            : match ($order->status->value) {
                'payer_acknowledged', 'verifying' => 'checking_payment',
                'underfunded' => 'underfunded',
                'payment_ambiguous' => 'payment_ambiguous',
                'funded' => 'payment_verified',
                'issuing' => 'issuing_pay_code',
                'issued' => 'pay_code_ready',
                'cancelled' => 'cancelled',
                'expired' => 'expired',
                'issuance_attention' => 'attention',
                default => 'awaiting_payment',
            };
        $reserveNeedsReview = $order->status === PayCodeIssuanceFundingOrderStatus::Issuing
            && ReserveTransfer::query()->where('funding_order_id', $order->getKey())
                ->whereIn('status', ['uncertain', 'review_required'])->exists();
        if ($reserveNeedsReview) {
            $current = 'attention';
        }
        $latestIntentEvent = $order->fundingIntent?->events->last()?->event_type;
        $verificationUnavailable = $latestIntentEvent === 'provider_verification_unavailable';

        $latePaymentCredited = $order->status === PayCodeIssuanceFundingOrderStatus::Expired
            && $order->late_payment_disposition === 'client_funds';

        return [
            'current' => $current,
            'verification_unavailable' => $verificationUnavailable,
            'message' => $reserveNeedsReview
                ? 'Payment verified. Issuance needs review; do not pay again.'
                : ($verificationUnavailable
                ? 'Verification is temporarily unavailable. You do not need to pay again.'
                : match ($current) {
                    'checking_payment' => 'Payment is not visible yet. You do not need to pay again.',
                    'underfunded' => 'A payment was found, but it is below the exact amount. Do not pay again; this order needs review.',
                    'payment_ambiguous' => 'A payment was found, but it cannot be applied automatically. Do not pay again; this order needs review.',
                    'payment_verified' => 'Payment verified. Your frozen instruction is ready for issuance.',
                    'issuing_pay_code' => 'Payment verified. Your Pay Code is being issued.',
                    'pay_code_ready' => $batch === null
                        ? 'Payment verified and Pay Code issued.'
                        : sprintf('Payment verified and %d Pay Codes issued.', $batch->item_count),
                    'cancelled' => 'Funding was cancelled safely. No Pay Code was issued.',
                    'expired' => $latePaymentCredited
                        ? 'Your payment arrived after this order expired and was added to Client Funds. No Pay Code was issued.'
                        : 'This order expired. Do not pay these instructions. No Pay Code was issued.',
                    'attention' => data_get($order->metadata, 'funding_instruction_failure') !== null
                        ? 'Payment QR temporarily unavailable. Do not pay yet; retry when it is available.'
                        : 'This funding order needs attention. Do not make another payment.',
                    default => 'Pay the exact amount once. We will check for it automatically.',
                }),
            'steps' => collect([
                ['key' => 'awaiting_payment', 'label' => 'Awaiting payment'],
                ['key' => 'checking_payment', 'label' => 'Checking payment'],
                ['key' => 'payment_verified', 'label' => 'Payment verified'],
                ['key' => 'issuing_pay_code', 'label' => 'Issuing Pay Code'],
                ['key' => 'pay_code_ready', 'label' => 'Pay Code ready'],
            ])->map(function (array $step) use ($current): array {
                $order = ['awaiting_payment', 'checking_payment', 'payment_verified', 'issuing_pay_code', 'pay_code_ready'];
                $currentIndex = array_search($current, $order, true);
                $stepIndex = array_search($step['key'], $order, true);

                return [
                    ...$step,
                    'state' => ! is_int($currentIndex) || ! is_int($stepIndex)
                        ? 'pending'
                        : ($stepIndex < $currentIndex ? 'complete' : ($stepIndex === $currentIndex ? 'current' : 'pending')),
                ];
            })->all(),
        ];
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    private function monitor(PayCodeIssuanceFundingOrder $order): array
    {
        $enabled = (bool) config(
            'x-change.issuance_funding.on_demand.automatic_verification.enabled',
            true,
        );
        $intervalSeconds = max(
            5,
            (int) config(
                'x-change.issuance_funding.on_demand.automatic_verification.interval_seconds',
                10,
            ),
        );
        $intent = $order->fundingIntent;
        $eligible = $intent !== null
            && in_array($order->status, [
                PayCodeIssuanceFundingOrderStatus::AwaitingPayment,
                PayCodeIssuanceFundingOrderStatus::PayerAcknowledged,
                PayCodeIssuanceFundingOrderStatus::Verifying,
            ], true)
            && in_array($intent->status, [
                FundingIntentStatus::AwaitingFunds,
                FundingIntentStatus::EvidenceReceived,
                FundingIntentStatus::Verifying,
                FundingIntentStatus::Verified,
            ], true);
        $latestVerification = $intent?->events
            ->filter(static fn ($event): bool => in_array($event->event_type, [
                'provider_verification_started',
                'provider_funds_not_observed',
                'provider_verification_unavailable',
                'provider_settlement_pending',
                'provider_settlement_verified',
            ], true))
            ->last();

        return [
            'enabled' => $enabled,
            'eligible' => $eligible,
            'interval_milliseconds' => $intervalSeconds * 1000,
            'last_checked_at' => $latestVerification?->occurred_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function receipt(PayCodeIssuanceFundingOrder $order): array
    {
        return [
            'order_reference' => $order->reference,
            'expected_payment_minor' => $order->expected_payment_minor,
            'currency' => $order->currency,
            'provider_transaction_id' => $order->fundingIntent?->provider_transaction_id,
            'verified_at' => $order->fundingIntent?->verified_at?->toIso8601String(),
            'settled_at' => $order->fundingIntent?->settlement?->settled_at?->toIso8601String(),
            'issued_at' => $order->issued_at?->toIso8601String(),
        ];
    }
}
