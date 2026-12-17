<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Claim;

use Illuminate\Validation\Rule;
use LBHurtado\Contact\Models\Contact;
use LBHurtado\FormFlowManager\Data\FormFlowInstructionsData;
use LBHurtado\FormFlowManager\Services\DriverService;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Contracts\ClaimWorkflowResolverContract;
use LBHurtado\XChange\Data\Claim\CompiledVoucherClaimFlowData;
use LBHurtado\XChange\Services\Settlement\CampaignPaymentPayerName;
use LBHurtado\XChange\Services\Settlement\CampaignWalletPayerMobile;
use LBHurtado\XChange\Services\SettlementRailResolver;
use LBHurtado\XChange\Support\Auth\MobileNumber;
use LBHurtado\XChange\Support\Claim\ClaimExperiencePayload;
use LBHurtado\XChange\Support\Claim\FormFlowSplashSkipPolicy;

final class VoucherClaimFlowCompiler
{
    public function __construct(
        private readonly DriverService $drivers,
        private readonly CampaignPaymentFormFlowDriver $campaignPaymentDrivers,
        private readonly ClaimExperienceCompiler $experiences,
        private readonly ClaimWorkflowResolverContract $workflows,
        private readonly FormFlowClaimWorkflowMutator $formFlowWorkflows,
        private readonly FormFlowSplashSkipPolicy $splashPolicy,
        private readonly SettlementRailResolver $settlementRails,
        private readonly CampaignPaymentPayerName $payerNames,
        private readonly CampaignWalletPayerMobile $payerMobiles,
        private readonly ContactClaimProfile $contactProfiles,
    ) {}

    public function compile(
        Voucher $voucher,
        ?string $authenticatedMobile = null,
        ?float $payoutAmount = null,
    ): CompiledVoucherClaimFlowData {
        $experience = $this->experiences->compile($voucher);
        $workflow = $this->workflows->resolve($voucher);
        $payload = ClaimExperiencePayload::putIntoInstructions(
            (in_array($workflow->key, ['campaign.coverage-completion.v1', 'campaign.collection-payment-completion.v1'], true)
                ? $this->campaignPaymentDrivers
                : $this->drivers)->transform($voucher)->toArray(),
            $experience->toArray(),
        );
        $instructions = $this->formFlowWorkflows->apply(
            FormFlowInstructionsData::from($payload),
            $workflow,
            $authenticatedMobile,
            $this->settlementRails->forVoucher(
                $voucher,
                $payoutAmount ?? (float) data_get($voucher->instructions, 'cash.amount', 0),
            )->value,
        );

        $instructionPayload = $this->prefillCampaignPayerName($voucher, $instructions->toArray());
        $instructionPayload = $this->prefillContactProfile($voucher, $authenticatedMobile, $instructionPayload);
        $instructionPayload = $this->prepareSettlementAttestation($voucher, $instructionPayload);
        $instructionPayload = $this->prepareShirtDetails($voucher, $instructionPayload);
        $instructionPayload = $this->prepareDocuments($voucher, $instructionPayload);

        return new CompiledVoucherClaimFlowData(
            experience: $experience,
            workflow: $workflow,
            instructions: FormFlowInstructionsData::from(
                $this->splashPolicy->apply($instructionPayload),
            ),
        );
    }

    /** @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function prepareDocuments(Voucher $voucher, array $payload): array
    {
        $fields = (array) data_get($voucher->metadata, 'instructions.inputs.fields', []);
        $fields = array_map(static fn (mixed $field): mixed => $field instanceof \BackedEnum ? $field->value : $field, $fields);
        $documents = data_get($voucher->metadata, 'instructions.inputs.documents');

        if (! in_array('documents', $fields, true) || ! is_array($documents) || $documents === []) {
            return $payload;
        }

        data_set($payload, 'metadata.voucher_code', strtoupper((string) $voucher->code));
        $payload['steps'][] = [
            'handler' => 'documents',
            'config' => ['step_name' => 'documents', 'documents' => $documents],
            'required' => true,
            'priority' => 100,
        ];

        return $payload;
    }

    private function prepareShirtDetails(Voucher $voucher, array $payload): array
    {
        $shirt = data_get($voucher->metadata, 'instructions.metadata.custom.collection_payment.shirt_claim');
        if (! is_array($shirt)) {
            return $payload;
        }

        foreach ($payload['steps'] as &$step) {
            if (data_get($step, 'config.step_name') !== 'bio_fields') {
                continue;
            }

            $step['config']['title'] = 'Shirt details';
            $step['config']['description'] = 'Choose the color and size for this payment.';
            foreach (['Color' => $shirt['colors'], 'Size' => $shirt['sizes']] as $label => $options) {
                $step['config']['fields'][] = [
                    'name' => strtolower($label),
                    'label' => $label,
                    'type' => 'select',
                    'required' => true,
                    'options' => $options,
                    'validation' => [(string) Rule::in($options)],
                    'default' => $shirt['default_'.strtolower($label)] ?? '',
                ];
            }
            $step['config']['fields'][] = [
                'name' => 'remarks',
                'label' => 'Remarks (optional)',
                'type' => 'textarea',
                'required' => false,
                'validation' => ['nullable', 'string', 'max:500'],
            ];
        }

        return $payload;
    }

    private function prepareSettlementAttestation(Voucher $voucher, array $payload): array
    {
        if (data_get($voucher->metadata, 'instructions.execution.schema') !== 'voucher.execution.v2'
            || data_get($voucher->metadata, 'instructions.execution.settlement.driver') !== 'philhealth-bst'
            || ! is_array(data_get($voucher->metadata, 'instructions.execution.events.attest'))) {
            return $payload;
        }

        foreach ($payload['steps'] ?? [] as $index => $step) {
            if (data_get($step, 'config.step_name') !== 'wallet_info') {
                continue;
            }

            $fields = (array) data_get($step, 'config.fields', []);
            data_set($payload, "steps.{$index}.config.fields", array_values(array_filter($fields,
                fn (array $field): bool => ! in_array($field['name'] ?? null, ['amount', 'settlement_rail', 'bank_code', 'account_number'], true))));
            data_set($payload, "steps.{$index}.config.title", 'Patient details');
            data_set($payload, "steps.{$index}.config.description", 'Enter your mobile number to continue.');
            unset($payload['steps'][$index]['config']['auto_sync']);
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function prefillCampaignPayerName(Voucher $voucher, array $payload): array
    {
        $requiredInputs = array_map(
            static fn (mixed $field): string => $field instanceof \BackedEnum ? (string) $field->value : (string) $field,
            (array) data_get($voucher->metadata, 'instructions.inputs.fields', []),
        );

        if (in_array('kyc', $requiredInputs, true)) {
            return $payload;
        }

        $name = $this->payerNames->forCompletionVoucher($voucher);

        if ($name === null) {
            return $payload;
        }

        foreach ((array) ($payload['steps'] ?? []) as $stepIndex => $step) {
            if (data_get($step, 'config.step_name') !== 'bio_fields') {
                continue;
            }

            foreach ((array) data_get($step, 'config.fields', []) as $fieldIndex => $field) {
                if (data_get($field, 'name') === 'full_name') {
                    data_set($payload, "steps.{$stepIndex}.config.fields.{$fieldIndex}.default", $name);
                    data_set($payload, "steps.{$stepIndex}.config.fields.{$fieldIndex}.help_text", 'Suggested from the payment sender. Confirm or edit your full name.');

                    return $payload;
                }
            }
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function prefillContactProfile(Voucher $voucher, ?string $authenticatedMobile, array $payload): array
    {
        $user = auth()->user();
        $userMobile = $user?->getAttribute('mobile');
        $verifiedMobile = $user?->getAttribute('mobile_verified_at') !== null
            && is_string($userMobile)
            && MobileNumber::normalize($authenticatedMobile) === MobileNumber::normalize($userMobile)
            ? $authenticatedMobile
            : null;
        $mobile = $this->payerMobiles->forCompletionVoucher($voucher) ?? $verifiedMobile;
        $contact = is_string($mobile) ? $this->contactProfiles->find($mobile) : null;

        if (! $contact instanceof Contact) {
            return $payload;
        }

        $hasKyc = in_array('kyc', (array) data_get($voucher->metadata, 'instructions.inputs.fields', []), true);
        $defaults = [
            'full_name' => $contact->name,
            'email' => $contact->email,
            'birth_date' => $contact->birth_date,
            'address' => $contact->address,
        ];

        foreach ((array) ($payload['steps'] ?? []) as $stepIndex => $step) {
            if (data_get($step, 'config.step_name') !== 'bio_fields') {
                continue;
            }

            foreach ((array) data_get($step, 'config.fields', []) as $fieldIndex => $field) {
                $fieldName = data_get($field, 'name');
                $value = $defaults[$fieldName] ?? null;

                if (! is_string($value) || trim($value) === '' || $hasKyc) {
                    continue;
                }

                data_set($payload, "steps.{$stepIndex}.config.fields.{$fieldIndex}.default", $value);
            }
        }

        return $payload;
    }
}
