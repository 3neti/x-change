<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\Campaigns;

use Illuminate\Support\Facades\Log;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Actions\Feedback\DeliverAndJournalFeedback;
use LBHurtado\XChange\Models\CampaignPaymentRecognition;
use LBHurtado\XChange\Models\SettledPaymentProcess;
use LBHurtado\XChange\Services\Feedback\QueuedEngageSparkSmsFeedbackChannelDriver;
use LBHurtado\XChange\Services\Settlement\CampaignWalletPayerMobile;
use LBHurtado\XFeedback\Contracts\FeedbackChannelRegistryContract;
use LBHurtado\XFeedback\Data\FeedbackChannelData;
use LBHurtado\XFeedback\Data\FeedbackIntentData;
use LBHurtado\XFeedback\Data\FeedbackMessageData;
use LBHurtado\XFeedback\Data\FeedbackRecipientData;
use LBHurtado\XFeedback\Services\PaymentSmsContent;
use RuntimeException;

final readonly class SendCollectionPaymentClaimSms
{
    public function __construct(
        private DeliverAndJournalFeedback $feedback,
        private FeedbackChannelRegistryContract $channels,
        private CampaignWalletPayerMobile $payerMobile,
        private PaymentSmsContent $content,
    ) {}

    public function handle(CampaignPaymentRecognition $payment, Voucher $voucher): void
    {
        if (data_get($payment->binding?->permitted_payment_rules, 'claim_delivery') === 'share_only') {
            return;
        }

        $process = SettledPaymentProcess::query()
            ->where('payment_type', 'campaign_payment_recognition')
            ->where('payment_id', $payment->getKey())
            ->first();

        if ($process === null || ! $process->sms_enabled_snapshot) {
            return;
        }

        $mobile = $this->payerMobile->resolve($payment);
        if ($mobile === null) {
            Log::info('Collection payment has no supported wallet mobile for SMS.', [
                'recognition_reference' => $payment->reference,
            ]);

            return;
        }

        if (! $this->channels->driver('sms') instanceof QueuedEngageSparkSmsFeedbackChannelDriver) {
            throw new RuntimeException('Collection claim SMS requires the queued SMS driver.');
        }

        $url = route('x-change.claim.show', ['code' => $voucher->code]);
        $prompt = data_get($voucher->metadata, 'instructions.metadata.custom.collection_payment.shirt_claim') === null
            ? 'Enter the name for this payment: '
            : 'Enter the name and shirt details for this payment: ';
        $reference = 'collection-payment-claim:'.$payment->reference;
        $result = $this->feedback->handle(
            intent: FeedbackIntentData::forEvent(
                key: 'campaign.collection.claim',
                eventType: 'campaign.collection.claim.ready',
                message: new FeedbackMessageData(
                    title: 'Payment confirmed',
                    body: $this->content->campaign($payment->gross_amount_minor, $prompt.$url),
                ),
                recipients: [new FeedbackRecipientData(
                    type: 'campaign_payer',
                    id: $payment->reference,
                    phone: $mobile,
                )],
                channels: [new FeedbackChannelData(key: 'sms')],
                source: 'x-change.campaign.payment',
                correlationId: $reference,
                causationId: $payment->reference,
                subjectType: 'campaign_payment_recognition',
                subjectId: $payment->reference,
            ),
            channel: 'sms',
            runReference: $reference,
            send: true,
        );

        if (! in_array($result->status, ['queued', 'sent', 'delivered'], true)) {
            throw new RuntimeException('Collection claim SMS delivery was not accepted.');
        }

        $process->forceFill(['sms_status' => $result->status])->save();
    }
}
