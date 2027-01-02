<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Reserve;

use Illuminate\Console\Command;
use LBHurtado\XChange\Services\Reserve\DirectEscrowActivationPolicy;
use Throwable;

final class PreviewDirectEscrowPolicyCommand extends Command
{
    protected $signature = 'xchange:reserve:preview-direct-policy';

    protected $description = 'Validate and show the effective instance DIRECT escrow activation policy';

    public function handle(DirectEscrowActivationPolicy $policy): int
    {
        try {
            $mode = $policy->mode();
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode([
            'activation_policy' => $mode,
            'live_submission_enabled' => config('x-change.reserve_transfer.live_submission_enabled', false),
            'automatic_returns_enabled' => config('x-change.reserve_transfer.returns_enabled', false),
            'pending_direct_advance_cap_minor' => config('x-change.reserve_transfer.pending_direct_advance_cap_minor', 0),
        ], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
