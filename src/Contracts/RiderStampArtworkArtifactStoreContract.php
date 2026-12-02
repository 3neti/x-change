<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Contracts;

use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Data\Claim\ClaimShareCardData;
use LBHurtado\XChange\Data\Claim\RiderStampArtworkArtifactData;

interface RiderStampArtworkArtifactStoreContract
{
    public function materialize(Voucher $voucher, bool $force = false): ?RiderStampArtworkArtifactData;

    public function descriptor(Voucher $voucher): ?RiderStampArtworkArtifactData;

    public function read(Voucher $voucher): ?ClaimShareCardData;
}
