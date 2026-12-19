<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Campaigns;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use LBHurtado\XChange\Contracts\AuditLoggerContract;
use LBHurtado\XChange\Enums\CampaignPaymentAmountMode;
use LBHurtado\XChange\Models\CampaignPaymentQrBinding;

final class EnableCampaignSettlementPayCodesCommand extends Command
{
    protected $signature = 'xchange:campaigns:enable-settlement-pay-codes
        {binding : Exact campaign payment QR binding reference}
        {amount-minor : Expected fixed PHP amount in minor units}
        {--confirm : Confirm future payments will issue Settlement Pay Codes}';

    protected $description = 'Enable Settlement Pay Codes for future payments on an existing campaign QR';

    public function handle(AuditLoggerContract $audit): int
    {
        $amount = (string) $this->argument('amount-minor');
        if (! $this->option('confirm') || ! ctype_digit($amount) || (int) $amount <= 0) {
            $this->components->error('A positive expected amount and --confirm are required.');

            return self::INVALID;
        }

        $bindingReference = (string) $this->argument('binding');
        $effectiveAt = DB::transaction(function () use ($bindingReference, $amount, $audit): ?string {
            $binding = CampaignPaymentQrBinding::query()->where('reference', $bindingReference)->lockForUpdate()->first();
            if ($binding === null || $binding->provider_code !== 'netbank' || $binding->currency !== 'PHP'
                || $binding->amount_mode !== CampaignPaymentAmountMode::Fixed || $binding->fixed_amount_minor !== (int) $amount
                || ! is_array(data_get($binding->permitted_payment_rules, 'shirt_claim'))
                || data_get($binding->permitted_payment_rules, 'settlement_pay_code') !== null) {
                return null;
            }

            $cutovers = DB::table('x_change_campaign_settlement_cutovers');
            $existing = (clone $cutovers)->where('binding_id', $binding->getKey())->value('effective_at');
            if ($existing !== null) {
                return (string) $existing;
            }

            $effectiveAt = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
            $cutovers->insert(['binding_id' => $binding->getKey(), 'effective_at' => $effectiveAt]);
            $audit->log('campaign.payment.settlement_cutover_enabled', [
                'binding_reference' => $binding->reference,
                'campaign_reference' => $binding->campaign->reference,
                'effective_at_utc' => $effectiveAt,
                'amount_minor' => $binding->fixed_amount_minor,
            ]);

            return $effectiveAt;
        }, attempts: 5);

        if ($effectiveAt === null) {
            $this->components->error('The binding must be a fixed-amount NetBank PHP shirt campaign with matching amount and legacy issuance rules.');

            return self::FAILURE;
        }

        $this->components->info("Settlement Pay Code cutover for [{$bindingReference}] begins after {$effectiveAt} UTC.");

        return self::SUCCESS;
    }
}
