<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use InvalidArgumentException;
use LBHurtado\EmiCore\Enums\AccountTransferDebitVerification;
use LBHurtado\XChange\Models\ReserveTransfer;
use Symfony\Component\Yaml\Yaml;

final class DirectEscrowActivationPolicy
{
    public function mode(): string
    {
        $path = config('x-change.reserve_transfer.direct_escrow_policy_file');
        if ($path === null) {
            return 'lenient';
        }

        if (! is_string($path) || ! str_starts_with($path, DIRECTORY_SEPARATOR) || ! is_file($path)) {
            throw new InvalidArgumentException('The DIRECT escrow policy must be a local YAML file.');
        }

        $manifest = Yaml::parseFile($path);
        $mode = data_get($manifest, 'escrow_issuance.direct.activation_policy');
        if (data_get($manifest, 'schema') !== 'x-change.direct-escrow-activation.v1'
            || ! in_array($mode, ['lenient', 'stringent'], true)) {
            throw new InvalidArgumentException('The DIRECT escrow policy must explicitly select lenient or stringent.');
        }

        return $mode;
    }

    public function acceptsDebit(string $mode, AccountTransferDebitVerification $verification): bool
    {
        return $verification === AccountTransferDebitVerification::Verified
            || ($mode === 'lenient' && $verification === AccountTransferDebitVerification::SettlementPending);
    }

    public function mayReviewSavedCredit(ReserveTransfer $transfer): bool
    {
        return ($transfer->collect_confirmation['state'] ?? null) === 'review_required'
            && ($transfer->collect_confirmation['outcome'] ?? null) === AccountTransferDebitVerification::SettlementPending->value
            && ($transfer->collect_confirmation['activation_policy'] ?? null) !== 'lenient'
            && $this->mode() === 'lenient';
    }
}
