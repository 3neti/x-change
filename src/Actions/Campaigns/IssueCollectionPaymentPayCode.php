<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\Campaigns;

use Illuminate\Support\Facades\DB;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Contracts\PayCodeIssuanceContract;
use LBHurtado\XChange\Models\CampaignPaymentRecognition;
use LBHurtado\XChange\Services\Campaigns\CollectionShirtClaim;
use LBHurtado\XChange\Services\Commercial\PayCodeCommercialQuoteService;
use LBHurtado\XChange\Services\Settlement\CampaignWalletPayerMobile;
use LBHurtado\XFeedback\Models\FeedbackDeliveryRecord;

final readonly class IssueCollectionPaymentPayCode
{
    public function __construct(
        private PayCodeIssuanceContract $issuance,
        private CampaignWalletPayerMobile $payerMobiles,
        private PayCodeCommercialQuoteService $quotes,
    ) {}

    public function handle(CampaignPaymentRecognition $payment): ?Voucher
    {
        return DB::transaction(function () use ($payment): ?Voucher {
            $payment = CampaignPaymentRecognition::query()->lockForUpdate()->findOrFail($payment->getKey());
            $link = DB::table('x_change_collection_payment_pay_codes')->where('recognition_id', $payment->getKey());
            $voucherId = $link->value('voucher_id');
            if ($voucherId !== null) {
                return Voucher::query()->findOrFail($voucherId);
            }

            if (DB::table('x_change_campaign_payment_assignments')->where('recognition_id', $payment->getKey())->exists()
                || FeedbackDeliveryRecord::query()->where('correlation_id', 'collection-payment-claim:'.$payment->reference)->exists()) {
                return null;
            }

            $mobile = $this->payerMobiles->resolve($payment);
            $shirt = data_get($payment->binding?->permitted_payment_rules, 'shirt_claim');
            $instructions = CollectionShirtClaim::instructions($payment->currency, $mobile, [
                'reference' => $payment->reference,
                'amount_minor' => $payment->gross_amount_minor,
                'currency' => $payment->currency,
                ...($shirt === null ? [] : ['shirt_claim' => $shirt]),
            ]);
            if ($shirt !== null) {
                CollectionShirtClaim::quote($instructions, $this->quotes);
            }

            $issued = $this->issuance->issue($payment->ownerRecord(), $instructions);

            $voucher = Voucher::query()->findOrFail($issued['voucher_id']);
            $link->insert(['recognition_id' => $payment->getKey(), 'voucher_id' => $voucher->getKey()]);

            return $voucher;
        }, attempts: 5);
    }
}
