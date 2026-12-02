<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Claim;

use InvalidArgumentException;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Services\Stamp\StampCatalog;
use LBHurtado\XChange\Services\Stamp\StampPresentation;
use LBHurtado\XStamp\Appearance;
use LBHurtado\XStamp\Renderer;

final readonly class RiderStampArtworkRenderer
{
    public function __construct(
        private StampCatalog $catalog,
        private StampPresentation $presentation,
        private Renderer $renderer,
    ) {}

    public function render(Voucher $voucher): ?string
    {
        $rider = $voucher->instructions->rider;
        $designId = (string) (data_get($rider, 'stamp.design_id')
            ?? data_get($voucher, 'metadata.instructions.metadata.custom.rider_stamp_design.id'));
        $revision = (int) (data_get($rider, 'stamp.design_version')
            ?? data_get($voucher, 'metadata.instructions.metadata.custom.rider_stamp_design.version'));

        if ($designId === '' || $revision < 1 || str_starts_with($designId, 'x-change-')) {
            return null;
        }

        try {
            $design = $this->catalog->resolve($designId, $revision);
            $appearance = $this->presentation->appearance(
                $design,
                data_get($voucher, 'metadata.instructions.metadata.custom.stamp_presentation'),
            );
        } catch (InvalidArgumentException) {
            return null;
        }

        return $this->renderer->staticArtworkPng((new Appearance)->apply($design, $appearance));
    }
}
