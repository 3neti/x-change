<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Funding;

use Illuminate\Console\Command;
use LBHurtado\XChange\Actions\Funding\CreditCampaignProceeds;

final class CreditCampaignProceedsCommand extends Command
{
    protected $signature = 'xchange:funding:credit-campaign-proceeds
        {payment : Campaign payment reference}
        {transaction : NetBank transaction ID}
        {amount-minor : Expected net amount in minor PHP units}
        {--confirm : Confirm the scoped Client Funds credit}';

    protected $description = 'Credit one settled dedicated NetBank campaign payment to Client Funds';

    public function handle(CreditCampaignProceeds $credit): int
    {
        $amount = (string) $this->argument('amount-minor');
        if (! $this->option('confirm') || ! ctype_digit($amount) || (int) $amount <= 0) {
            $this->components->error('A positive amount in minor units and --confirm are required.');

            return self::INVALID;
        }

        $receipt = $credit->handle(
            (string) $this->argument('payment'),
            (string) $this->argument('transaction'),
            (int) $amount,
        );
        $this->components->info("Client Funds receipt [{$receipt->reference}] is {$receipt->status->value}.");

        return self::SUCCESS;
    }
}
