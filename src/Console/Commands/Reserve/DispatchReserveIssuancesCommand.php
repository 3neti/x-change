<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Reserve;

use Illuminate\Console\Command;
use LBHurtado\XChange\Jobs\Reserve\AdvanceReserveIssuanceJob;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\Reserve\AllocateSandboxEscrow;
use LBHurtado\XChange\Services\Reserve\ImmediateReserveSubmission;

final class DispatchReserveIssuancesCommand extends Command
{
    protected $signature = 'xchange:reserve:dispatch-issuances {--limit=100} {--fast : Check recently submitted reserves only}';

    protected $description = 'Dispatch safe advancement of pending reserve-backed issuances';

    public function handle(ImmediateReserveSubmission $pilot): int
    {
        if (! (bool) config('x-change.reserve_transfer.enabled', false)) {
            $this->components->info('Reserve-backed issuance is disabled.');

            return self::SUCCESS;
        }
        $count = 0;
        $query = ReserveTransfer::query()->where('transfer_kind', 'issuance');
        $fast = (bool) $this->option('fast');
        $standardCutoff = now()->subSeconds(90);
        if ($fast) {
            $query->where('status', 'pending')->whereNotNull('provider_transaction_id');
            $query->where(function ($query) use ($standardCutoff): void {
                $query->where('submitted_at', '>=', $standardCutoff);
                $config = config('x-change.reserve_transfer.immediate_submission', []);
                if (($config['enabled'] ?? false) && filled($config['owner_id'] ?? null) && ctype_digit((string) ($config['account_link_id'] ?? ''))) {
                    $query->orWhere(function ($query) use ($config): void {
                        $query->where('owner_id', $config['owner_id'])
                            ->where('bank_account_link_id', $config['account_link_id'])
                            ->where('submitted_at', '>', now()->subSeconds(ImmediateReserveSubmission::FAST_ESCROW_RETRY_WINDOW_SECONDS));
                    });
                }
            });
        } else {
            $query->where(function ($query): void {
                $query->whereIn('status', ['held', AllocateSandboxEscrow::SUBMISSION_READY, AllocateSandboxEscrow::RETRY_READY, 'pending', 'provider_settled', 'treasury_posted', 'rejected'])
                    ->orWhere(fn ($query) => $query->where('status', 'issued')->where('early_escrow_credit_state', 'pending'))
                    ->orWhere(function ($query): void {
                        $query->where('status', 'submitting')->where('submitted_at', '<=', now()->subMinutes(10));
                    });
            });
        }
        $query->where(function ($query): void {
            $query->whereNull('collect_confirmation->state')
                ->orWhere('collect_confirmation->state', '!=', 'review_required');
        });
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $query->oldest('updated_at');
        $transfers = $fast
            ? $query->cursor()->filter(fn (ReserveTransfer $transfer): bool => $transfer->submitted_at->gte($standardCutoff) || $pilot->allowsFastEscrowRetry($transfer))->take($limit)
            : $query->limit($limit)->get();
        $transfers
            ->each(function (ReserveTransfer $transfer) use (&$count): void {
                AdvanceReserveIssuanceJob::dispatch($transfer->getKey());
                $count++;
            });
        $this->components->info("Dispatched {$count} reserve issuance(s).");

        return self::SUCCESS;
    }
}
