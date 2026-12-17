<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Funding;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use LBHurtado\XChange\Enums\FundingAddressStatus;
use LBHurtado\XChange\Jobs\Funding\SyncStandingFundingAddressJob;
use LBHurtado\XChange\Models\StandingFundingAddress;
use LBHurtado\XChange\Services\Funding\StandingFundingScheduleReport;
use LBHurtado\XChange\Services\Funding\StandingFundingSyncAdmission;
use LBHurtado\XChange\Services\Funding\StandingFundingSyncDispatch;

final class SyncStandingFundingAddressesCommand extends Command
{
    protected $signature = 'xchange:funding:sync-standing
        {--provider=netbank : Funding provider code}
        {--campaign-first : Run enabled campaign monitoring before the general sweep}
        {--limit= : Maximum addresses to inspect in this run}';

    protected $description = 'Queue authoritative provider synchronization for active Standing Funding Addresses';

    public function handle(StandingFundingSyncAdmission $admission, StandingFundingSyncDispatch $dispatch): int
    {
        $provider = strtolower(trim((string) $this->option('provider')));

        if ($provider === '' || ! config()->has("x-change.funding.providers.{$provider}")) {
            $this->components->error('The requested funding provider is not configured.');

            return self::INVALID;
        }

        $report = new StandingFundingScheduleReport($provider, 'schedule');
        if (! (bool) config('x-change.funding.standing_addresses.enabled', false)
            || ! (bool) config("x-change.funding.providers.{$provider}.enabled", false)) {
            $report->skip('runtime_disabled');
            $report->record();
            $this->components->info("Standing Funding Address synchronization for [{$provider}] is disabled.");

            return self::SUCCESS;
        }

        $campaignEnabled = (bool) config('x-change.campaigns.payment_monitoring.scheduled_sync_enabled', false);
        if ($campaignEnabled && $this->option('campaign-first')) {
            $this->call('xchange:campaigns:sync-payment-addresses', ['--provider' => $provider]);
        }

        $configuredLimit = max(
            1,
            (int) config('x-change.funding.standing_addresses.scheduled_batch_size', 100),
        );
        $requestedLimit = $this->option('limit');
        $limit = $requestedLimit === null
            ? $configuredLimit
            : min($configuredLimit, max(1, (int) $requestedLimit));
        $minimumIntervalSeconds = max(
            1,
            (int) config(
                'x-change.funding.standing_addresses.scheduled_minimum_interval_seconds',
                60,
            ),
        );
        $dueBefore = now()->subSeconds($minimumIntervalSeconds);
        $candidates = StandingFundingAddress::query()
            ->where('provider_code', $provider)
            ->where('status', FundingAddressStatus::Active)
            ->when($campaignEnabled, fn (Builder $query) => $query->whereDoesntHave(
                'campaignPaymentQrBinding.monitoringControl',
                fn (Builder $control) => $control->where('mode', 'live'),
            ));
        $due = (clone $candidates)->where(function (Builder $query) use ($dueBefore): void {
            $query
                ->whereNull('last_checked_at')
                ->orWhere('last_checked_at', '<=', $dueBefore);
        });
        $report->observeDue($due, $minimumIntervalSeconds);
        $report->skip('not_due', (clone $candidates)->count() - $report->due);
        $due->orderByRaw('CASE WHEN last_checked_at IS NULL THEN 0 ELSE 1 END')
            ->oldest('last_checked_at')
            ->orderByRaw('COALESCE(activated_at, created_at)')
            ->oldest('id')
            ->limit($limit)
            ->each(function (StandingFundingAddress $address) use ($admission, $dispatch, $provider, $report, $dueBefore): void {
                $decision = $admission->admit($address, 'schedule', dueBefore: $dueBefore);

                if (! $decision->admitted) {
                    $report->skip($decision->reason, addressId: (int) $address->getKey());

                    return;
                }

                $report->admitted++;
                if ($dispatch->handle(new SyncStandingFundingAddressJob(
                    standingFundingAddressId: (int) $address->getKey(),
                    providerCode: $provider,
                    trigger: 'schedule',
                    runtimeGeneration: $decision->generation,
                    runReference: $decision->runReference,
                    leaseToken: $decision->leaseToken,
                ))) {
                    $report->queued++;
                } else {
                    $report->skip('queue_submission_uncertain', addressId: (int) $address->getKey());
                }
            });

        $report->skip('batch_limit', max(0, $report->due - $limit));
        $report->record();
        $this->components->info("Queued {$report->queued} Standing Funding Address synchronization check(s).");

        return self::SUCCESS;
    }
}
