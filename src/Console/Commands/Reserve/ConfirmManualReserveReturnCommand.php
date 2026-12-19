<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Reserve;

use Illuminate\Console\Command;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\Reserve\ConfirmManualReserveReturn;

final class ConfirmManualReserveReturnCommand extends Command
{
    protected $signature = 'xchange:reserve:confirm-manual-return
        {return : Frozen return reference}
        {transaction? : NetBank transaction ID shown in Collect}
        {--operator= : Authorized Treasury operator ID}
        {--confirm-collect : Attest that Collect shows the full settled credit on the frozen return route with no fee charged}';

    protected $description = 'Confirm an existing NetBank return using independently checked debit and operator-attested Collect evidence';

    public function handle(ConfirmManualReserveReturn $confirmation): int
    {
        if ($this->argument('transaction') === null && ! $this->option('confirm-collect')
            && in_array((string) $this->option('operator'), config('x-change.reserve_transfer.manual_return_operator_ids', []), true)) {
            $return = ReserveTransfer::query()->where('reference', (string) $this->argument('return'))
                ->where('transfer_kind', 'return')->where('manual_return', true)->sole();
            $this->table(['Return', 'State', 'Amount (minor units)', 'Currency', 'Bank transaction'], [
                [$return->reference, $return->status === 'held' ? 'Awaiting operator confirmation' : $return->status,
                    $return->amount_minor, $return->currency, $return->provider_transaction_id],
            ]);

            return self::SUCCESS;
        }

        if (! filled($this->argument('transaction')) || ! $this->option('confirm-collect') || ! filled($this->option('operator'))) {
            $this->components->error('An operator ID and --confirm-collect are required.');

            return self::INVALID;
        }

        $return = $confirmation->confirm(
            (string) $this->argument('return'),
            (string) $this->argument('transaction'),
            (string) $this->option('operator'),
        );
        $this->components->info("Reserve return [{$return->reference}] is posted to the originating Client Funds.");

        return self::SUCCESS;
    }
}
