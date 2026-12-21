<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\Funding;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LBHurtado\EmiCore\Data\Funding\FundingDestinationData;
use LBHurtado\EmiCore\Enums\FundingAddressPurpose;
use LBHurtado\XChange\Contracts\AuditLoggerContract;
use LBHurtado\XChange\Data\Funding\NetbankReusableFundingAddressData;
use LBHurtado\XChange\Enums\FundingAddressStatus;
use LBHurtado\XChange\Enums\FundingRecognitionMode;
use LBHurtado\XChange\Exceptions\StandingFundingAddressConflict;
use LBHurtado\XChange\Models\StandingFundingAddress;
use LBHurtado\XChange\Services\Funding\FundingQrMerchantProfileResolver;
use LBHurtado\XChange\Services\Funding\StandingFundingAccountReferenceResolver;
use LBHurtado\XChange\Services\Funding\StandingFundingAddressBindingResolver;
use LBHurtado\XChange\Services\Funding\StandingFundingDestinationResolver;
use LBHurtado\XChange\Services\Funding\StandingFundingProfileResolver;

final class GenerateNetbankReusableFundingAddress
{
    public function __construct(
        private readonly StandingFundingAccountReferenceResolver $accounts,
        private readonly StandingFundingDestinationResolver $destinations,
        private readonly StandingFundingProfileResolver $profile,
        private readonly ProvisionStandingFundingAddress $provision,
        private readonly FundingQrMerchantProfileResolver $merchantProfiles,
        private readonly AuditLoggerContract $audit,
        private readonly StandingFundingAddressBindingResolver $bindings,
        private readonly ActivateStandingFundingAddressBindingMigration $bindingMigration,
    ) {}

    public function handle(Model $owner): NetbankReusableFundingAddressData
    {
        $this->assertEnabled();
        $accountReference = $this->accounts->resolve($owner, 'netbank', 'PHP');
        $destination = $this->destinations->resolve($owner, $accountReference);
        $existingAddress = $this->existingAddress($owner, $destination);

        if ($existingAddress instanceof StandingFundingAddress
            && ! hash_equals(
                $this->bindings->current($existingAddress)->accountReference,
                $accountReference,
            )
            && ($destination->mode === 'dedicated' || $existingAddress->receipts()->exists())) {
            if ($destination->mode !== 'dedicated') {
                throw StandingFundingAddressConflict::migrationRequired($existingAddress->reference);
            }

            $this->bindingMigration->forDedicatedOwner($existingAddress, $owner, $accountReference);
        }

        $mode = FundingRecognitionMode::tryFrom((string) config(
            'x-change.funding.standing_addresses.default_recognition_mode',
            FundingRecognitionMode::ObserveOnly->value,
        )) ?? FundingRecognitionMode::ObserveOnly;
        $provisioned = $this->provision->handle(
            owner: $owner,
            accountReference: $accountReference,
            provider: 'netbank',
            purpose: FundingAddressPurpose::AccountFunding,
            recognitionMode: $mode,
            currency: 'PHP',
            destination: $destination,
            routingReference: $this->routingReference(
                $owner,
                $accountReference,
                $existingAddress,
            ),
            qrMerchant: $this->merchantProfiles->resolve($owner),
        );
        $address = $provisioned->address;
        $providerAddress = $provisioned->providerAddress;

        $this->audit->log('funding.standing_address.qr_issued', [
            'actor_type' => $owner::class,
            'actor_id' => (string) $owner->getKey(),
            'standing_funding_address_reference' => $address->reference,
            'provider' => 'netbank',
            'purpose' => $address->purpose->value,
            'recognition_mode' => $address->recognition_mode->value,
            'funding_intent_created' => false,
            'automatic_credit_enabled' => $address->recognition_mode === FundingRecognitionMode::Automatic,
        ]);

        return new NetbankReusableFundingAddressData(
            reference: $address->reference,
            provider: $providerAddress->provider,
            fundingAddress: $providerAddress->fundingAddress,
            maskedFundingAddress: '•••• '.Str::substr($providerAddress->fundingAddress, -6),
            purpose: $address->purpose->value,
            recognitionMode: $address->recognition_mode->value,
            status: $address->status->value,
            currency: $providerAddress->currency,
            institution: (string) data_get($providerAddress->displayData, 'institution', 'NetBank'),
            merchantName: (string) data_get($providerAddress->displayData, 'merchant_name', ''),
            qrCode: 'data:'.$providerAddress->qrCode->mimeType.';base64,'.$providerAddress->qrCode->base64Payload,
            qrMode: $providerAddress->qrCode->qrMode,
            transactionType: $providerAddress->qrCode->transactionType,
            embeddedAmount: $providerAddress->qrCode->embeddedAmount,
            providerGenerated: $providerAddress->qrCode->providerGenerated,
            temporary: false,
            fundingIntentCreated: false,
            automaticCreditEnabled: $address->recognition_mode === FundingRecognitionMode::Automatic,
            minimumAmountMinor: $address->minimum_amount_minor,
            maximumAmountMinor: $address->maximum_amount_minor,
            dailyLimitMinor: $address->daily_limit_minor,
        );
    }

    private function routingReference(
        Model $owner,
        string $accountReference,
        ?StandingFundingAddress $existingAddress,
    ): ?string {
        $profile = $this->profile->forOwner('netbank', $owner, validateReadiness: false);
        if (! $profile->requiresVerifiedMobile) {
            return null;
        }

        if ($existingAddress instanceof StandingFundingAddress
            && hash_equals(
                $this->bindings->current($existingAddress)->accountReference,
                $accountReference,
            )) {
            return null;
        }

        if ($owner->getAttribute('mobile_verified_at') === null) {
            throw ValidationException::withMessages([
                'standing_funding_address' => 'Verify the Account mobile before creating this funding address.',
            ]);
        }

        if ($profile->routingReference === null) {
            throw ValidationException::withMessages([
                'standing_funding_address' => 'A valid verified Philippine mobile is required.',
            ]);
        }

        return $profile->routingReference;
    }

    private function existingAddress(Model $owner, FundingDestinationData $destination): ?StandingFundingAddress
    {
        $addresses = StandingFundingAddress::query()
            ->whereMorphedTo('owner', $owner)
            ->where('provider_code', 'netbank')
            ->where('purpose', FundingAddressPurpose::AccountFunding)
            ->where('currency', 'PHP')
            ->where('status', FundingAddressStatus::Active)
            ->when($destination->mode !== 'dedicated', fn ($query) => $query->where('derivation_scheme', 'netbank-mobile-v1'))
            ->get()
            ->filter(function (StandingFundingAddress $address) use ($destination): bool {
                $snapshot = $this->bindings->current($address)->destinationSnapshot;
                if ($destination->mode !== 'dedicated') {
                    return data_get($snapshot, 'mode', 'shared') !== 'dedicated';
                }

                return data_get($snapshot, 'mode') === 'dedicated'
                    && data_get($snapshot, 'metadata.assigned_bank_account_link_id') === data_get($destination->metadata, 'assigned_bank_account_link_id');
            });

        if ($addresses->count() > 1) {
            throw StandingFundingAddressConflict::alreadyBound();
        }

        return $addresses->first();
    }

    private function assertEnabled(): void
    {
        if (! (bool) config('x-change.funding.standing_addresses.enabled', false)) {
            throw ValidationException::withMessages([
                'standing_funding_address' => 'Standing Funding Addresses are disabled.',
            ]);
        }
    }
}
