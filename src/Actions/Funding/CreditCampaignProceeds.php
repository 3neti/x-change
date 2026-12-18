<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\Funding;

use Illuminate\Support\Facades\DB;
use LBHurtado\EmiCore\Enums\FundingAddressPurpose;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryInventoryPositionReadModelContract;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose;
use LBHurtado\Wallet\Treasury\Models\TreasuryInventory;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\XChange\Contracts\TreasuryAccountPortfolioProvisioningContract;
use LBHurtado\XChange\Enums\AccountFundingReceiptStatus;
use LBHurtado\XChange\Exceptions\FundingSettlementDenied;
use LBHurtado\XChange\Models\AccountFundingReceipt;
use LBHurtado\XChange\Models\CampaignPaymentRecognition;
use LBHurtado\XChange\Models\FundingIntent;
use LBHurtado\XChange\Models\ObservedPaymentTransaction;
use LBHurtado\XChange\Models\StandingFundingAddress;
use LBHurtado\XChange\Services\Banking\AssignedFundingTreasuryConnection;
use LBHurtado\XChange\Services\CheckProviderSourceAccountReadiness;
use LBHurtado\XChange\Services\Funding\SharedFundingTreasuryConnection;
use LBHurtado\XChange\Services\Funding\StandingFundingAddressBindingResolver;

final readonly class CreditCampaignProceeds
{
    public function __construct(
        private AssignedFundingTreasuryConnection $connections,
        private SharedFundingTreasuryConnection $sharedConnection,
        private StandingFundingAddressBindingResolver $bindings,
        private TreasuryAccountPortfolioProvisioningContract $portfolios,
        private TreasuryInventoryPositionReadModelContract $inventories,
        private CheckProviderSourceAccountReadiness $balance,
        private SettleAccountFundingReceipt $settlement,
    ) {}

    public function handle(string $paymentReference, string $transactionId, int $amountMinor, ?Voucher $settlementVoucher = null): AccountFundingReceipt
    {
        return DB::transaction(function () use ($paymentReference, $transactionId, $amountMinor, $settlementVoucher): AccountFundingReceipt {
            $payment = CampaignPaymentRecognition::query()->where('reference', $paymentReference)->lockForUpdate()->sole();
            $binding = $payment->binding;
            if (is_array(data_get($binding?->permitted_payment_rules, 'settlement_pay_code'))
                && ($settlementVoucher === null || (string) DB::table('x_change_collection_payment_pay_codes')
                    ->where('recognition_id', $payment->getKey())->value('voucher_id') !== (string) $settlementVoucher->getKey())) {
                throw FundingSettlementDenied::because('the campaign proceeds must be applied through their settlement Pay Code');
            }

            $observation = $payment->canonicalObservation;
            $owner = $payment->ownerRecord();
            $address = StandingFundingAddress::query()->lockForUpdate()->findOrFail($binding?->standing_funding_address_id);
            $frozenBinding = $this->bindings->current($address);
            $snapshot = $frozenBinding->destinationSnapshot;
            $transactionKey = hash('sha256', "netbank\0".$transactionId);
            if ($payment->provider_code !== 'netbank' || $payment->currency !== 'PHP'
                || $payment->provider_status !== 'settled' || ! $payment->destination_verified
                || $payment->settled_at === null || $payment->net_amount_minor !== $amountMinor || $amountMinor <= 0
                || $observation?->provider_transaction_id !== $transactionId
                || $payment->provider_transaction_key !== $transactionKey
                || $address->purpose !== FundingAddressPurpose::Payment
                || $address->owner_type !== $owner->getMorphClass() || (string) $address->owner_id !== (string) $owner->getKey()
                || ! is_array($snapshot) || ! in_array(data_get($snapshot, 'mode'), ['dedicated', 'shared'], true)
                || $address->bindingRevisions()->count() > 1) {
                throw FundingSettlementDenied::because('the settled campaign payment does not match its frozen NetBank destination');
            }

            $existing = AccountFundingReceipt::query()->where('provider_transaction_key', $transactionKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->status === AccountFundingReceiptStatus::Settled
                    && $existing->wallet_transaction_id !== null
                    && $existing->net_amount_minor === $amountMinor
                    && data_get($existing->metadata, 'campaign_payment_reference') === $paymentReference) {
                    return $existing;
                }

                throw FundingSettlementDenied::because('the NetBank transaction already has a funding receipt');
            }

            if ($this->inventories->operationExists('funding-recognition:'.hash('sha256', 'netbank|'.$transactionId))
                || FundingIntent::query()->where('provider_code', 'netbank')->where('provider_transaction_id', $transactionId)->exists()
                || ObservedPaymentTransaction::query()->where('provider_code', 'netbank')->where('provider_transaction_hash', hash('sha256', $transactionId))->exists()) {
                throw FundingSettlementDenied::because('the NetBank transaction is already reserved or posted outside this campaign');
            }

            $dedicated = $snapshot['mode'] === 'dedicated';
            $connection = $dedicated
                ? $this->connections->resolve($owner, 'netbank', 'PHP', $snapshot)
                : $this->sharedConnection->resolve('netbank', 'PHP', $snapshot);
            $inventory = $dedicated
                ? TreasuryInventory::query()->where('inventory_reference', $connection->inventoryReference)->lockForUpdate()->sole()
                : null;
            $position = collect($this->portfolios->provision($owner, [$connection->reference])->positions)
                ->where('purpose', TreasuryPositionPurpose::ClientFunds)->sole();
            $ledgerUuid = TreasuryPosition::query()->where('position_reference', $position->positionReference)->sole()->internal_ledger_uuid;
            if ($inventory !== null) {
                $requiredMinor = max($inventory->balance_minor, $position->balanceMinor, 0) + $amountMinor;
                $balance = $this->balance->handle($requiredMinor, 'netbank', (string) $snapshot['bankAccountNumber']);
                if (($balance['ready'] ?? false) !== true || ($balance['checked'] ?? false) !== true
                    || ($balance['currency'] ?? null) !== 'PHP'
                    || ! is_int($balance['available_balance_minor'] ?? null)
                    || $balance['available_balance_minor'] < $requiredMinor) {
                    throw FundingSettlementDenied::because('the live dedicated bank balance cannot cover existing inventory and this credit');
                }
            }

            $receipt = AccountFundingReceipt::query()->create([
                'standing_funding_address_id' => $address->id,
                'standing_funding_address_binding_revision_id' => $frozenBinding->revisionId,
                'provider_funding_observation_id' => $observation->id,
                'provider_transaction_key' => $transactionKey,
                'provider_code' => 'netbank',
                'account_reference' => 'wallet:'.$ledgerUuid,
                'purpose' => FundingAddressPurpose::AccountFunding,
                'recognition_mode_snapshot' => $address->recognition_mode,
                'status' => AccountFundingReceiptStatus::Ready,
                'gross_amount_minor' => $payment->gross_amount_minor,
                'fee_amount_minor' => $payment->fee_amount_minor,
                'net_amount_minor' => $amountMinor,
                'currency' => 'PHP',
                'observed_at' => $payment->occurred_at,
                'verified_at' => now(),
                'metadata' => ['campaign_payment_reference' => $paymentReference],
            ]);

            return $this->settlement->handle($receipt, $payment);
        }, attempts: 5);
    }
}
