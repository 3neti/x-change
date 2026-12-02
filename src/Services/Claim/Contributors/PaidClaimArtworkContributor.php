<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Claim\Contributors;

use Illuminate\Support\Facades\Route;
use LBHurtado\XChange\Contracts\Claim\ClaimSurfaceContributor;
use LBHurtado\XChange\Contracts\ClaimShareCardUrlResolverContract;
use LBHurtado\XChange\Contracts\RiderStampArtworkArtifactStoreContract;
use LBHurtado\XChange\Data\Claim\ClaimSurfaceContextData;
use LBHurtado\XChange\Services\Claim\ClaimSurfaceBuilder;

final readonly class PaidClaimArtworkContributor implements ClaimSurfaceContributor
{
    public function __construct(
        private RiderStampArtworkArtifactStoreContract $artwork,
        private ClaimShareCardUrlResolverContract $stamps,
    ) {}

    public function contribute(ClaimSurfaceBuilder $surface, ClaimSurfaceContextData $context): void
    {
        if ($context->viewer->role === 'issuer' || $context->state->key !== 'paid') {
            return;
        }

        $artifact = $this->artwork->descriptor($context->voucher);

        if (
            $artifact === null
            || $this->artwork->read($context->voucher) === null
            || ! Route::has('x-change.claim.artwork.show')
        ) {
            return;
        }

        $surface->addComponent('paid_claim_artwork', [
            'stamp_url' => $this->stamps->resolve($context->voucher),
            'artwork_url' => route('x-change.claim.artwork.show', [
                'code' => $context->code,
                'sha256' => $artifact->sha256,
            ]),
        ]);
    }
}
