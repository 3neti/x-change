<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Payment;

use Illuminate\Console\Command;
use LBHurtado\XChange\Jobs\Reserve\ProcessRevenueSweepRequest;
use LBHurtado\XChange\Models\RevenueSweepRequest;

final class ProcessRevenueSweepRequests extends Command
{
    protected $signature = 'x-change:commercial:process-revenue-sweeps';

    protected $description = 'Process due commissioned revenue sweeps and reconcile submitted transfers';

    public function handle(): int
    {
        $ids = RevenueSweepRequest::whereIn('status', ['queued', 'checking'])
            ->where('next_check_at', '<=', now())->orderBy('next_check_at')->orderBy('id')->limit(20)->pluck('id');
        foreach ($ids as $id) {
            ProcessRevenueSweepRequest::dispatch($id);
        }

        return self::SUCCESS;
    }
}
