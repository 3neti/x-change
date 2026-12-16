<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\Campaigns;

use Illuminate\Support\Facades\DB;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Contracts\PayCodeIssuanceContract;
use LBHurtado\XChange\Models\CampaignPaymentRecognition;
use LBHurtado\XChange\Services\Execution\CollectionPaymentCompletionExecutionDriver;
use LBHurtado\XChange\Services\Settlement\CampaignWalletPayerMobile;
use LBHurtado\XFeedback\Models\FeedbackDeliveryRecord;

final readonly class IssueCollectionPaymentPayCode
{
    public function __construct(
        private PayCodeIssuanceContract $issuance,
        private CampaignWalletPayerMobile $payerMobiles,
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
            $validation = ['country' => 'PH'];
            if ($mobile !== null) {
                $validation['mobile'] = $mobile;
            }

            $issued = $this->issuance->issue($payment->ownerRecord(), [
                'cash' => ['amount' => 0, 'currency' => $payment->currency, 'validation' => $validation],
                'inputs' => ['fields' => $mobile === null ? ['name', 'otp'] : ['name']],
                'count' => 1,
                'prefix' => 'COLL',
                'mask' => '********',
                'voucher_type' => 'redeemable',
                'execution' => [
                    'schema' => 'voucher.execution.v1',
                    'driver' => CollectionPaymentCompletionExecutionDriver::Key,
                    'metadata' => ['post_redemption' => ['mode' => 'execution_only']],
                ],
                'metadata' => ['flow_type' => 'disbursable', 'custom' => [
                    'collection_payment' => [
                        'reference' => $payment->reference,
                        'amount_minor' => $payment->gross_amount_minor,
                        'currency' => $payment->currency,
                    ],
                ]],
            ]);

            $voucher = Voucher::query()->findOrFail($issued['voucher_id']);
            $link->insert(['recognition_id' => $payment->getKey(), 'voucher_id' => $voucher->getKey()]);

            return $voucher;
        }, attempts: 5);
    }
}
