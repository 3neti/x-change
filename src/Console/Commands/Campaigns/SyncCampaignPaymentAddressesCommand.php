<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Campaigns;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use LBHurtado\EmiCore\Enums\FundingAddressPurpose;
use LBHurtado\XChange\Enums\CampaignPaymentMonitoringMode;
use LBHurtado\XChange\Enums\FundingAddressStatus;
use LBHurtado\XChange\Jobs\Funding\SyncStandingFundingAddressJob;
use LBHurtado\XChange\Models\StandingFundingAddress;
use LBHurtado\XChange\Services\Campaigns\CampaignPaymentMonitoringEligibility;
use LBHurtado\XChange\Services\Funding\StandingFundingScheduleReport;
use LBHurtado\XChange\Services\Funding\StandingFundingSyncAdmission;
use LBHurtado\XChange\Services\Funding\StandingFundingSyncDispatch;

final class SyncCampaignPaymentAddressesCommand extends Command
{
    protected $signature = 'xchange:campaigns:sync-payment-addresses
        {--provider=netbank : Funding provider code}
        {--limit= : Maximum campaign payment addresses to inspect}';

    protected $description = 'Queue synchronization for live reusable campaign payment addresses';

    public function handle(
        StandingFundingSyncAdmission $admission,
        CampaignPaymentMonitoringEligibility $eligibility,
        StandingFundingSyncDispatch $dispatch,
    ): int {
        $provider = strtolower(trim((string) $this->option('provider')));

        if ($provider === '' || ! config()->has("x-change.funding.providers.{$provider}")) {
            $this->components->error('The requested funding provider is not configured.');

            return self::INVALID;
        }

        $report = new StandingFundingScheduleReport($provider, 'campaign_schedule');
        if (! (bool) config('x-change.campaigns.payment_monitoring.scheduled_sync_enabled', false)
            || ! (bool) config('x-change.funding.standing_addresses.enabled', false)
            || ! (bool) config("x-change.funding.providers.{$provider}.enabled", false)) {
            $report->skip('runtime_disabled');
            $report->record();
            $this->components->info("Campaign payment synchronization for [{$provider}] is disabled.");

            return self::SUCCESS;
        }

        $configuredLimit = max(1, (int) config('x-change.campaigns.payment_monitoring.scheduled_batch_size', 1));
        $requestedLimit = $this->option('limit');
        $limit = $requestedLimit === null
            ? $configuredLimit
            : min($configuredLimit, max(1, (int) $requestedLimit));
        $minimumIntervalSeconds = max(
            1,
            (int) config('x-change.campaigns.payment_monitoring.scheduled_minimum_interval_seconds', 60),
        );
        $dueBefore = now()->subSeconds($minimumIntervalSeconds);
        $candidates = StandingFundingAddress::query()
            ->with(['campaignPaymentQrBinding.campaign', 'campaignPaymentQrBinding.monitoringControl'])
            ->where('provider_code', $provider)
            ->where('purpose', FundingAddressPurpose::Payment)
            ->where('status', FundingAddressStatus::Active)
            ->whereHas('campaignPaymentQrBinding');
        $live = (clone $candidates)->whereHas('campaignPaymentQrBinding.monitoringControl', function (Builder $query): void {
            $query->where('mode', CampaignPaymentMonitoringMode::Live);
        });
        $due = (clone $live)->where(function (Builder $query) use ($dueBefore): void {
            $query->whereNull('last_checked_at')->orWhere('last_checked_at', '<=', $dueBefore);
        });
        $report->observeDue($due, $minimumIntervalSeconds);
        $report->skip('campaign_not_live', (clone $candidates)->count() - (clone $live)->count());
        $report->skip('not_due', (clone $live)->count() - $report->due);
        $examinedSkips = 0;
        $due->orderByRaw('CASE WHEN last_checked_at IS NULL THEN 0 ELSE 1 END')
            ->oldest('last_checked_at')
            ->orderByRaw('COALESCE(activated_at, created_at)')
            ->oldest('id')
            ->lazy()
            ->each(function (StandingFundingAddress $address) use ($admission, $eligibility, $dispatch, $provider, $limit, $report, &$examinedSkips, $dueBefore): bool {
                $binding = $address->campaignPaymentQrBinding;

                $reason = $binding === null ? 'binding_missing' : $eligibility->reason($binding);
                if ($reason !== null) {
                    $examinedSkips++;
                    $report->skip($reason, addressId: (int) $address->getKey());

                    return true;
                }

                $decision = $admission->admit($address, 'campaign_schedule', dueBefore: $dueBefore);

                if (! $decision->admitted) {
                    $examinedSkips++;
                    $report->skip($decision->reason, addressId: (int) $address->getKey());

                    if (in_array($decision->reason, ['runtime_disabled', 'backlog_ceiling'], true)) {
                        $report->skip('not_examined', max(0, $report->due - $report->admitted - $examinedSkips));

                        return false;
                    }

                    return true;
                }

                $report->admitted++;
                if ($dispatch->handle(new SyncStandingFundingAddressJob(
                    standingFundingAddressId: (int) $address->getKey(),
                    providerCode: $provider,
                    trigger: 'campaign_schedule',
                    runtimeGeneration: $decision->generation,
                    runReference: $decision->runReference,
                    leaseToken: $decision->leaseToken,
                ))) {
                    $report->queued++;
                } else {
                    $report->skip('queue_submission_uncertain', addressId: (int) $address->getKey());
                }

                if ($report->admitted >= $limit) {
                    $report->skip('batch_limit', max(0, $report->due - $report->admitted - $examinedSkips));
                }

                return $report->admitted < $limit;
            });

        $report->record();
        $this->components->info("Queued {$report->queued} campaign payment synchronization check(s).");

        return self::SUCCESS;
    }
}
