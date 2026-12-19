<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Cockpit;

use Illuminate\Support\Facades\Route;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Contracts\ClaimShareCardUrlResolverContract;
use LBHurtado\XChange\Services\QrArtifactFactory;
use LBHurtado\XChange\Services\Stamp\StampProviderIdentity;
use Throwable;

final readonly class IssuedPayCodePresenter
{
    public function __construct(
        private QrArtifactFactory $qrArtifacts,
        private ClaimShareCardUrlResolverContract $shareCardUrls,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(Voucher $voucher, mixed $amount, string $currency): array
    {
        $claimUrl = route('x-change.claim.show', ['code' => $voucher->code]);
        $directClaimQr = $this->qrArtifacts->payCode((string) $voucher->code, $claimUrl);
        $claimEntryQr = $this->qrArtifacts->claimEntry((string) $voucher->code);

        return [
            'code' => $voucher->code,
            'stamp_provider' => app(StampProviderIdentity::class)->forVoucher($voucher)['code'] ?? null,
            'stamp_presentation' => data_get($voucher, 'metadata.instructions.metadata.custom.stamp_presentation'),
            'amount' => is_numeric($amount) ? (float) $amount : 0.0,
            'currency' => $currency,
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
}
