<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Funding;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use LBHurtado\EmiCore\Contracts\ProviderFundingHistoryRequestFactory;
use LBHurtado\EmiCore\Data\Funding\ProviderFundingHistoryRequestData;
use LBHurtado\XChange\Models\FundingDestinationPreference;
use LBHurtado\XChange\Models\ProviderAccountLink;
use LBHurtado\XChange\Services\Banking\AssignedBankTreasuryConnection;
use RuntimeException;

final readonly class BankTransferFundingDestination
{
    public function __construct(
        private AssignedBankTreasuryConnection $assigned,
        private FundingProviderAdapterRegistry $providers,
    ) {}

    public function defaultSelection(Model $owner): string
    {
        $preference = FundingDestinationPreference::query()->whereMorphedTo('owner', $owner)
            ->where('provider_code', 'netbank')->first();

        return $preference?->mode === 'dedicated'
            ? (string) $preference->provider_account_link_id : 'shared';
    }

    /** @return array{connection: string, account_number: string, account_name: string, fingerprint: string} */
    public function resolve(Model $owner, ?string $selection): array
    {
        $selection ??= $this->defaultSelection($owner);

        $provider = (string) config('x-change.funding.requests.bank_transfer.provider', 'netbank');
        $connection = (string) config('x-change.funding.requests.bank_transfer.connection_reference', 'netbank-primary');

        try {
            $link = null;
            if ($selection !== 'shared') {
                $link = ProviderAccountLink::query()->whereMorphedTo('owner', $owner)
                    ->where('provider', 'netbank')->where('topology', 'dedicated')->find($selection);
                if ($provider !== 'netbank' || ! $link?->isReady()) {
                    throw new RuntimeException('Unavailable account.');
                }
                $connection = $this->assigned->resolve($owner, (int) $link->getKey())->reference;
            }

            $adapter = $this->providers->for($provider);
            $destination = $adapter instanceof ProviderFundingHistoryRequestFactory
                ? $adapter->createFundingHistoryRequest(new ProviderFundingHistoryRequestData(
                    provider: $provider,
                    reference: 'funding-request:destination',
                    connectionReference: $connection,
                    expectedAmountMinor: 1,
                    currency: 'PHP',
                    observedAfter: now()->toDateTimeImmutable(),
                    observedBefore: now()->addMinute()->toDateTimeImmutable(),
                ))?->destination
                : null;
            $number = preg_replace('/\D+/', '', (string) $destination?->bankAccountNumber);
            if ($number === '' || ($link !== null && $number !== preg_replace(
                '/\D+/', '', (string) data_get($link->routing_profile_ciphertext, 'bank_account_number'),
            ))) {
                throw new RuntimeException('Unavailable bank routing.');
            }

            return [
                'connection' => $connection,
                'account_number' => (string) $destination->bankAccountNumber,
                'account_name' => (string) $destination->bankAccountName,
                'fingerprint' => $destination->fingerprint,
            ];
        } catch (RuntimeException) {
            throw ValidationException::withMessages([
                'funding_account' => 'Bank transfer is unavailable for the selected account.',
            ]);
        }
    }
}
