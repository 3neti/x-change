<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\Funding;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LBHurtado\EmiCore\Contracts\DirectQrFundingInstructionIssuer;
use LBHurtado\EmiCore\Data\Funding\FundingDestinationData;
use LBHurtado\EmiCore\Data\Funding\FundingInstructionRequestData;
use LBHurtado\EmiCore\Data\Funding\FundingInstructionsData;
use LBHurtado\XChange\Contracts\BankingAccountSelectorContract;
use LBHurtado\XChange\Contracts\FundingAccountCreditContract;
use LBHurtado\XChange\Contracts\FundingDestinationResolverContract;
use LBHurtado\XChange\Enums\FundingIntentPurpose;
use LBHurtado\XChange\Enums\FundingIntentStatus;
use LBHurtado\XChange\Exceptions\FundingDestinationUnavailable;
use LBHurtado\XChange\Exceptions\FundingIntentTransitionDenied;
use LBHurtado\XChange\Models\FundingIntent;
use LBHurtado\XChange\Services\Banking\AssignedFundingTreasuryConnection;
use LBHurtado\XChange\Services\Funding\FreshFundingBoundary;
use LBHurtado\XChange\Services\Funding\FundingProviderAdapterRegistry;
use LBHurtado\XChange\Services\Funding\OnDemandFundingInstructionIssuer;
use LBHurtado\XChange\Services\Funding\ReserveNetbankVca;
use LBHurtado\XChange\Support\Funding\FundingDestinationSnapshot;
use LogicException;

class IssueFundingInstructions
{
    public function __construct(
        private readonly FundingProviderAdapterRegistry $providers,
        private readonly FundingDestinationResolverContract $destinations,
        private readonly OnDemandFundingInstructionIssuer $onDemandInstructions,
    ) {}

    public function handle(FundingIntent $intent, string $actorType, string $actorId): FundingIntent
    {
        $actorType = trim($actorType);
        $actorId = trim($actorId);

        if ($actorType === '' || $actorId === '') {
            throw new InvalidArgumentException('Actor identity is required to issue funding instructions.');
        }

        return Cache::lock(
            'x-change:funding-instructions:'.$intent->getKey(),
            (int) config('x-change.funding.instruction_lock_seconds', 30),
        )->block(
            (int) config('x-change.funding.instruction_lock_wait_seconds', 5),
            fn (): FundingIntent => $this->issue($intent, $actorType, $actorId),
        );
    }

    private function issue(FundingIntent $intent, string $actorType, string $actorId): FundingIntent
    {
        $current = FundingIntent::query()->findOrFail($intent->getKey());

        if ($current->status === FundingIntentStatus::AwaitingFunds) {
            return $current->load('events');
        }

        $dedicated = $current->provider_code === 'netbank'
            && data_get($current->destination_snapshot_ciphertext, 'mode') === 'dedicated';
        if ($dedicated && (! (bool) config('x-change.funding.dedicated_netbank_vca_enabled', false)
            || ($current->purpose === FundingIntentPurpose::OnDemandIssuance
                && ! (bool) config('x-change.issuance_funding.on_demand.assigned_netbank_enabled', false)))) {
            throw new FundingDestinationUnavailable('Funding to this NetBank account is not available yet.');
        }

        $mode = $dedicated ? data_get($current->destination_snapshot_ciphertext, 'metadata.netbank_instruction_mode', 'registered_vca') : 'registered_vca';
        if (! in_array($mode, ['registered_vca', 'direct_qr'], true)
            || ($mode === 'direct_qr' && ! (bool) config('x-change.funding.dedicated_netbank_direct_qr_enabled', false))) {
            throw new FundingDestinationUnavailable('The selected account funding mode is unavailable.');
        }

        if ($current->status !== FundingIntentStatus::PendingInstructions) {
            throw FundingIntentTransitionDenied::from($current->status, FundingIntentStatus::AwaitingFunds);
        }

        $reservedAddress = $dedicated ? $this->reserveDedicatedAddress($current) : null;
        $request = new FundingInstructionRequestData(
            provider: $current->provider_code,
            fundingReference: $current->reference,
            amountMinor: $current->expected_amount_minor,
            currency: $current->currency,
            accountReference: $current->account_reference,
            expiresAt: $current->expires_at === null
                ? null
                : DateTimeImmutable::createFromInterface($current->expires_at),
            metadata: [
                'funding_intent_reference' => $current->reference,
                ...($reservedAddress === null ? [] : ['reserved_vca_reference' => substr($reservedAddress, 5)]),
            ],
            destination: $this->destination($current),
        );
        if ($current->purpose === FundingIntentPurpose::OnDemandIssuance && $dedicated) {
            $adapter = $this->providers->for($current->provider_code);
            if ($mode !== 'direct_qr' || ! $adapter instanceof DirectQrFundingInstructionIssuer) {
                throw new FundingDestinationUnavailable('The selected provider cannot create direct QR instructions.');
            }
            $instructions = $adapter->createDirectQrFundingInstructions($request);
        } elseif ($current->purpose === FundingIntentPurpose::OnDemandIssuance) {
            $instructions = $this->onDemandInstructions->create($current, $request);
        } else {
            $adapter = $this->providers->for($current->provider_code);
            if ($mode === 'direct_qr') {
                if (! $adapter instanceof DirectQrFundingInstructionIssuer) {
                    throw new FundingDestinationUnavailable('The selected provider cannot create direct QR instructions.');
                }
                $instructions = $adapter->createDirectQrFundingInstructions($request);
            } else {
                $instructions = $adapter->createFundingInstructions($request);
            }
        }

        $this->assertInstructionsMatch($current, $instructions);
        if ($reservedAddress !== null && (! hash_equals($reservedAddress, (string) $instructions->fundingAddress)
            || ! hash_equals($reservedAddress, $instructions->providerReference))) {
            throw new InvalidArgumentException('The provider returned a different funding address than the reserved address.');
        }

        return DB::transaction(function () use ($current, $instructions, $actorType, $actorId, $mode): FundingIntent {
            $locked = FundingIntent::query()->lockForUpdate()->findOrFail($current->getKey());

            if ($locked->status === FundingIntentStatus::AwaitingFunds) {
                return $locked->load('events');
            }

            if ($locked->status !== FundingIntentStatus::PendingInstructions) {
                throw FundingIntentTransitionDenied::from($locked->status, FundingIntentStatus::AwaitingFunds);
            }

            $fundingAddress = trim((string) $instructions->fundingAddress);
            $providerReferenceHash = $this->referenceHash($instructions->providerReference);
            $fundingAddressHash = $this->referenceHash($fundingAddress);
            $nextVersion = $locked->version + 1;
            $issuedAt = now();

            $locked->forceFill([
                'status' => FundingIntentStatus::AwaitingFunds,
                'metadata' => [...($locked->metadata ?? []), 'direct_qr_monitor' => $mode === 'direct_qr'],
                'version' => $nextVersion,
                'provider_reference' => 'sha256:'.$providerReferenceHash,
                'provider_request_id' => $instructions->providerReference,
                'funding_address_ciphertext' => $fundingAddress,
                'funding_address_hash' => $fundingAddressHash,
                'instructions_ciphertext' => $this->instructionPayload($instructions),
                'instructions_created_at' => $issuedAt,
                'expires_at' => $instructions->expiresAt ?? $locked->expires_at,
            ])->saveQuietly();

            $locked->events()->create([
                'sequence' => $nextVersion,
                'event_type' => 'provider_instructions_created',
                'from_status' => FundingIntentStatus::PendingInstructions,
                'to_status' => FundingIntentStatus::AwaitingFunds,
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'evidence_reference' => null,
                'metadata' => [
                    'provider' => $instructions->provider,
                    'provider_reference_hash' => $providerReferenceHash,
                    'expires_at' => $instructions->expiresAt?->format(DATE_ATOM),
                ],
                'occurred_at' => $issuedAt,
            ]);

            return $locked->refresh()->load('events');
        }, 3);
    }

    private function reserveDedicatedAddress(FundingIntent $intent): string
    {
        $snapshot = $intent->destination_snapshot_ciphertext;
        $holder = data_get(app(FundingAccountCreditContract::class)->resolve($intent->account_reference), 'holder');
        $linkId = data_get($snapshot, 'metadata.assigned_bank_account_link_id');
        $alias = data_get($snapshot, 'routingAlias');
        if (! $holder instanceof Model || ! is_array($snapshot) || ! is_int($linkId) || ! is_string($alias)) {
            throw new FundingDestinationUnavailable('The selected funding account details are unavailable.');
        }
        app(BankingAccountSelectorContract::class)->select($holder, 'netbank', 'funding', $linkId);
        app(FreshFundingBoundary::class)->assertEligible($intent);
        app(AssignedFundingTreasuryConnection::class)->resolve($holder, 'netbank', $intent->currency, $snapshot);

        return app(ReserveNetbankVca::class)->reserve($intent, $alias);
    }

    private function assertInstructionsMatch(
        FundingIntent $intent,
        FundingInstructionsData $instructions,
    ): void {
        if (strtolower(trim($instructions->provider)) !== $intent->provider_code
            || $instructions->amountMinor !== $intent->expected_amount_minor
            || strtoupper(trim($instructions->currency)) !== $intent->currency) {
            throw new InvalidArgumentException('Provider funding instructions do not match the Funding Intent.');
        }

        if (trim($instructions->providerReference) === '' || trim((string) $instructions->fundingAddress) === '') {
            throw new InvalidArgumentException('Provider funding instructions require a reference and funding address.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function instructionPayload(FundingInstructionsData $instructions): array
    {
        return [
            'provider' => $instructions->provider,
            'amount_minor' => $instructions->amountMinor,
            'currency' => $instructions->currency,
            'expires_at' => $instructions->expiresAt?->format(DATE_ATOM),
            'funding_address' => $instructions->fundingAddress,
            'action_url' => $instructions->actionUrl,
            'display_data' => $instructions->displayData,
            'qr_code' => $instructions->qrCode === null
                ? null
                : [
                    'mime_type' => $instructions->qrCode->mimeType,
                    'base64_payload' => $instructions->qrCode->base64Payload,
                    'qr_mode' => $instructions->qrCode->qrMode,
                    'transaction_type' => $instructions->qrCode->transactionType,
                    'embedded_amount' => $instructions->qrCode->embeddedAmount,
                    'provider_generated' => $instructions->qrCode->providerGenerated,
                    'display_content' => $instructions->qrCode->displayContent === null ? null : [
                        'format' => $instructions->qrCode->displayContent->format->value,
                        'value' => $instructions->qrCode->displayContent->value,
                        'provider_generated' => $instructions->qrCode->displayContent->providerGenerated,
                    ],
                ],
        ];
    }

    private function referenceHash(string $value): string
    {
        $key = config('x-change.funding.reference_hash_key') ?: config('app.key');

        if (! is_string($key) || trim($key) === '') {
            throw new LogicException('A Funding reference hash key must be configured.');
        }

        return hash_hmac('sha256', $value, $key);
    }

    private function destination(FundingIntent $intent): FundingDestinationData
    {
        $snapshot = $intent->destination_snapshot_ciphertext;

        return is_array($snapshot)
            ? FundingDestinationSnapshot::toData($snapshot)
            : $this->destinations->shared($intent->provider_code, $intent->account_reference);
    }
}
