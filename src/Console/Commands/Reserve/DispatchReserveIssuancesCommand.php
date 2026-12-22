<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Reserve;

use Illuminate\Console\Command;
use LBHurtado\XChange\Jobs\Reserve\AdvanceReserveIssuanceJob;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\Reserve\AllocateSandboxEscrow;

final class DispatchReserveIssuancesCommand extends Command
{
    protected $signature = 'xchange:reserve:dispatch-issuances {--limit=100} {--fast : Check recently submitted reserves only}';

    protected $description = 'Dispatch safe advancement of pending reserve-backed issuances';

    public function handle(): int
    {
        if (! (bool) config('x-change.reserve_transfer.enabled', false)) {
            $this->components->info('Reserve-backed issuance is disabled.');

            return self::SUCCESS;
        }
        $count = 0;
        $query = ReserveTransfer::query()->where('transfer_kind', 'issuance');
        if ($this->option('fast')) {
            $query->where('status', 'pending')->whereNotNull('provider_transaction_id')->where('submitted_at', '>=', now()->subSeconds(90));
        } else {
            $query->where(function ($query): void {
                $query->whereIn('status', ['held', AllocateSandboxEscrow::SUBMISSION_READY, AllocateSandboxEscrow::RETRY_READY, 'pending', 'provider_settled', 'treasury_posted', 'rejected'])
                    ->orWhere(function ($query): void {
                        $query->where('status', 'submitting')->where('submitted_at', '<=', now()->subMinutes(10));
                    });
            });
        }
        $query->where(function ($query): void {
            $query->whereNull('collect_confirmation->state')
                ->orWhere('collect_confirmation->state', '!=', 'review_required');
        });
        $query->oldest('updated_at')->limit(max(1, min(1000, (int) $this->option('limit'))))->get()
            ->each(function (ReserveTransfer $transfer) use (&$count): void {
                AdvanceReserveIssuanceJob::dispatch($transfer->getKey());
                $count++;
            });
        $this->components->info("Dispatched {$count} reserve issuance(s).");

        return self::SUCCESS;
    }
}
