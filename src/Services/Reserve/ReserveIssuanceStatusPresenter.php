<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\Cockpit\IssuedPayCodePresenter;

final readonly class ReserveIssuanceStatusPresenter
{
    public function __construct(private IssuedPayCodePresenter $issuedPayCode, private CheckReserveEscrow $escrow) {}

    /** @return array{reference: string, status: string, submitted_at: ?string, last_checked_at: ?string, amount_minor: int, currency: string, pay_code: ?string, status_url: string, detail_url: ?string, voucher?: array<string, mixed>, check_url: ?string, escrow_check?: array<string, mixed>|null} */
    public function present(ReserveTransfer $transfer, ?string $knownCode = null, bool $codeLoaded = false, bool $includeVoucher = false): array
    {
        $status = match ($transfer->status) {
            'prepared', 'held', AllocateSandboxEscrow::SUBMISSION_READY, AllocateSandboxEscrow::RETRY_READY, 'submitting', 'pending', 'provider_settled', 'treasury_posted' => 'processing',
            'sandbox_allocated', 'uncertain', 'review_required' => 'needs_review',
            'rejected', 'released' => 'failed',
            'issued' => 'issued',
            default => 'needs_review',
        };
        $voucher = $includeVoucher && $transfer->voucher_id !== null && in_array($status, ['processing', 'issued'], true)
            ? Voucher::query()->find($transfer->voucher_id) : null;
        $code = $transfer->voucher_id !== null && in_array($status, ['processing', 'issued'], true)
            ? ($includeVoucher ? $voucher?->code : ($codeLoaded ? $knownCode : Voucher::query()->whereKey($transfer->voucher_id)->value('code'))) : null;
        if ($status === 'issued' && ! is_string($code)) {
            $status = 'needs_review';
        }

        $canCheck = config('x-change.reserve_transfer.enabled', false) && $transfer->transfer_kind === 'issuance'
            && $status === 'processing' && filled($transfer->provider_transaction_id)
            && in_array($transfer->status, ['pending', 'provider_settled', 'treasury_posted'], true);

        $check = $includeVoucher || ($status === 'processing' && $transfer->submitted_at !== null)
            ? $this->escrow->latest($transfer)
            : null;

        return [
            'submitted_at' => $transfer->submitted_at?->toIso8601String(),
            'last_checked_at' => $check['last_checked_at'] ?? null,
            'check_url' => $canCheck ? route('x-change.cockpit.quick-generate.reserve-issuances.check-escrow', ['reference' => $transfer->reference], false) : null,
            ...($includeVoucher ? ['escrow_check' => $check] : []),
            'reference' => $transfer->reference, 'status' => $status,
            'amount_minor' => $transfer->amount_minor, 'currency' => $transfer->currency,
            'pay_code' => $code,
            'status_url' => route('x-change.cockpit.quick-generate.reserve-issuances.show', ['reference' => $transfer->reference], false),
            ...($voucher instanceof Voucher ? [
                'voucher' => $this->issuedPayCode->present($voucher, $transfer->amount_minor / 100, $transfer->currency),
            ] : []),
            'detail_url' => is_string($code) ? route('x-change.cockpit.pay-codes.show', ['code' => $code], false) : null,
        ];
    }
}
