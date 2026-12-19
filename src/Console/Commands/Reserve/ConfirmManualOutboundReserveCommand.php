<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Reserve;

use Illuminate\Console\Command;
use LBHurtado\XChange\Services\Reserve\ConfirmManualOutboundReserve;

final class ConfirmManualOutboundReserveCommand extends Command
{
    protected $signature = 'xchange:reserve:confirm-manual-outbound
        {reserve : Existing outbound reserve reference}
        {transaction : NetBank transaction ID shown in Collect}
        {--operator= : Authorized Treasury operator ID}
        {--confirm-collect : Attest to the full settled shared escrow credit on the frozen route with no fee charged}';

    protected $description = 'Verify an existing DIRECT reserve debit and attested Collect credit, then activate the frozen Pay Code';

    public function handle(ConfirmManualOutboundReserve $confirmation): int
    {
        if (! $this->option('confirm-collect') || ! filled($this->option('operator'))) {
            $this->components->error('An operator ID and --confirm-collect are required.');

            return self::INVALID;
        }

        $voucher = $confirmation->confirm(
            (string) $this->argument('reserve'),
            (string) $this->argument('transaction'),
            (string) $this->option('operator'),
        );
        $this->components->info("Pay Code [{$voucher->code}] is issued against the verified reserve.");

        return self::SUCCESS;
    }
}
