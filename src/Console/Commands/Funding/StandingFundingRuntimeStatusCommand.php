<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Funding;

use Illuminate\Console\Command;
use LBHurtado\XChange\Models\StandingFundingAddressState;
use LBHurtado\XChange\Models\StandingFundingSyncRun;
use LBHurtado\XChange\Services\Funding\StandingFundingRuntimeManager;

final class StandingFundingRuntimeStatusCommand extends Command
{
    protected $signature = 'xchange:funding:standing-runtime:status {--provider=netbank} {--timeline : Show recent run observations}';

    protected $description = 'Show the sanitized Standing Funding runtime posture';

    public function handle(StandingFundingRuntimeManager $runtime): int
    {
        $provider = strtolower(trim((string) $this->option('provider')));
        $facts = $runtime->read($provider);
        $active = StandingFundingSyncRun::query()->where('provider_code', $provider)->whereIn('status', ['queued', 'running']);
        $facts['active_runs'] = (clone $active)->count();
        $oldestActive = $active->oldest('created_at')->first(['reference', 'created_at']);
        $facts['oldest_active_run_reference'] = $oldestActive?->reference;
        $facts['oldest_active_run_age_seconds'] = $oldestActive === null ? null : (int) $oldestActive->created_at->diffInSeconds(now());
        $facts['last_successful_check_at_utc'] = StandingFundingSyncRun::query()
            ->where('provider_code', $provider)->where('status', 'succeeded')->max('finished_at');
        $facts['quarantined_addresses'] = StandingFundingAddressState::query()->where('provider_code', $provider)->where('status', 'quarantined')->count();
        $facts['ambiguous_addresses'] = StandingFundingAddressState::query()->where('provider_code', $provider)->where('status', 'ambiguous')->count();
        $this->table(['Fact', 'Value'], collect($facts)->map(fn ($value, $key) => [$key, $value ?? 'none'])->values()->all());

        if ($this->option('timeline')) {
            $runs = StandingFundingSyncRun::query()->where('provider_code', $provider)->latest('id')->limit(25)->get();
            $this->table(
                ['Run', 'Address ID', 'Trigger', 'Status', 'Admitted', 'Queue acknowledged (UTC)', 'Queue uncertain (UTC)', 'Picked up (UTC)', 'Started (UTC)', 'Finished (UTC)'],
                $runs->map(fn (StandingFundingSyncRun $run): array => [
                    $run->reference,
                    $run->standing_funding_address_id,
                    $run->trigger,
                    $run->status->value,
                    $run->created_at?->toIso8601String(),
                    $run->getRawOriginal('queue_acknowledged_at'),
                    $run->getRawOriginal('queue_submission_uncertain_at'),
                    $run->getRawOriginal('worker_picked_up_at'),
                    $run->getRawOriginal('started_at'),
                    $run->getRawOriginal('finished_at'),
                ])->all(),
            );
        }

        return self::SUCCESS;
    }
}
