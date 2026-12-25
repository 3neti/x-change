<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Funding;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use LBHurtado\XChange\Actions\Funding\CheckFundingRequestTransfer;
use LBHurtado\XChange\Models\FundingRequest;
use RuntimeException;

final class RecoverLateNetbankTransferCommand extends Command
{
    protected $signature = 'x-change:funding:recover-late-netbank-transfer
        {request : Original funding request reference}
        {transaction : NetBank transaction ID}
        {--bank-time= : Exact NetBank transaction timestamp in ISO 8601 with offset}
        {--operator= : Authorized Treasury reconciliation operator ID}
        {--reason= : Audit reason for attributing the transfer to this request}
        {--commit : Credit the verified transfer to the original funding request}';

    protected $description = 'Verify and credit one late NetBank transfer with an operator audit record';

    public function handle(CheckFundingRequestTransfer $reconciliation): int
    {
        $bankTime = (string) $this->option('bank-time');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $bankTime)) {
            $this->error('Provide --bank-time as an ISO 8601 timestamp with a timezone.');

            return self::FAILURE;
        }

        try {
            $result = $reconciliation->recoverLateNetbankTransfer(
                FundingRequest::query()->where('reference', $this->argument('request'))->firstOrFail(),
                (string) $this->argument('transaction'),
                CarbonImmutable::parse($bankTime),
                (string) $this->option('operator'),
                (string) $this->option('reason'),
                (bool) $this->option('commit'),
            );
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line($result->status.' · '.$result->message);

        return $result->status === 'checking_in_progress' ? self::FAILURE : self::SUCCESS;
    }
}
