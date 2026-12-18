<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Execution;

use Illuminate\Support\Facades\DB;
use LBHurtado\SettlementEnvelope\Services\EnvelopeService;
use LBHurtado\Voucher\Contracts\ExecutionDriverContract;
use LBHurtado\Voucher\Data\ExecutionContextData;
use LBHurtado\Voucher\Data\ExecutionResultData;
use LBHurtado\Voucher\Services\DefaultExecutionDriver;
use LBHurtado\XChange\Models\CampaignPaymentRecognition;
use LBHurtado\XChange\Services\Settlement\CampaignWalletPayerMobile;
use LBHurtado\XChange\Support\Auth\MobileNumber;

final readonly class CollectionPaymentCompletionExecutionDriver implements ExecutionDriverContract
{
    public const string Key = 'collection_payment_completion';

    public function __construct(private DefaultExecutionDriver $defaultDriver, private CampaignWalletPayerMobile $payerMobiles) {}

    public function key(): string
    {
        return self::Key;
    }

    public function execute(ExecutionContextData $context): ExecutionResultData
    {
        $name = data_get($context->meta, 'inputs.name');
        if ($context->voucher === null || ! is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 120) {
            return ExecutionResultData::failed($this->key(), 'invalid_collection_claim');
        }

        $shirt = data_get($context->voucher->metadata, 'instructions.metadata.custom.collection_payment.shirt_claim');
        $answers = null;
        if (is_array($shirt)) {
            $color = data_get($context->meta, 'inputs.color');
            $size = data_get($context->meta, 'inputs.size');
            $remarks = data_get($context->meta, 'inputs.remarks');
            if (! in_array($color, $shirt['colors'], true) || ! in_array($size, $shirt['sizes'], true)
                || ($remarks !== null && (! is_string($remarks) || mb_strlen($remarks) > 500))) {
                return ExecutionResultData::failed($this->key(), 'invalid_shirt_details');
            }

            $answers = ['color' => $color, 'size' => $size, 'remarks' => trim((string) $remarks)];
        }

        return DB::transaction(function () use ($context, $name, $answers): ExecutionResultData {
            $link = DB::table('x_change_collection_payment_pay_codes')->where('voucher_id', $context->voucher->getKey());
            $record = $link->lockForUpdate()->first();
            if ($record === null || $record->claimed_at !== null) {
                return ExecutionResultData::failed($this->key(), 'invalid_collection_claim');
            }

            $payment = CampaignPaymentRecognition::query()->findOrFail($record->recognition_id);
            $payerMobile = $this->payerMobiles->resolve($payment);
            $settlement = data_get($context->voucher->metadata, 'instructions.metadata.custom.collection_payment.settlement') === true;
            if (($settlement && $payerMobile === null)
                || ($payerMobile !== null && MobileNumber::normalize($context->contact?->mobile) !== $payerMobile)) {
                return ExecutionResultData::failed($this->key(), 'completion_mobile_mismatch');
            }

            $result = $this->defaultDriver->execute($context);
            if (! $result->successful) {
                return $result;
            }

            if ($settlement) {
                app(EnvelopeService::class)->updatePayload($context->voucher->envelope()->sole(), [
                    'survey' => ['answers' => ['name' => trim($name), ...($answers ?? [])]],
                ]);
            }

            DB::table('x_change_campaign_payment_assignments')->upsert([
                'recognition_id' => $payment->getKey(),
                'participant_name' => encrypt(trim($name)),
                'shirt_answers' => $answers === null ? null : encrypt($answers),
                'updated_at' => now(),
            ], ['recognition_id'], ['participant_name', 'shirt_answers', 'updated_at']);
            $link->update(['claimed_at' => now()]);

            return ExecutionResultData::succeeded($this->key(), ['payment_reference' => $payment->reference]);
        });
    }
}
