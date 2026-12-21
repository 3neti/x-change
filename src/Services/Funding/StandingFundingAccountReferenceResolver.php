<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Funding;

use Illuminate\Database\Eloquent\Model;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\XChange\Contracts\FundingAccountCreditContract;
use LBHurtado\XChange\Exceptions\FundingDestinationUnavailable;
use LBHurtado\XChange\Models\FundingDestinationPreference;
use LBHurtado\XChange\Services\Banking\AssignedBankTreasuryConnection;
use LBHurtado\XChange\Services\Banking\SharedBankTreasuryConnection;
use RuntimeException;

final readonly class StandingFundingAccountReferenceResolver
{
    public function __construct(
        private FundingAccountCreditContract $accounts,
        private AssignedBankTreasuryConnection $assigned,
        private SharedBankTreasuryConnection $shared,
    ) {}

    public function resolve(Model $owner, string $provider, string $currency): string
    {
        $provider = mb_strtolower(trim($provider));
        $currency = mb_strtoupper(trim($currency));
        $preference = $provider === 'netbank' ? FundingDestinationPreference::query()
            ->whereMorphedTo('owner', $owner)->where('provider_code', $provider)->first() : null;
        $dedicated = $preference?->mode === 'dedicated';
        try {
            $connection = $dedicated
                ? $this->assigned->resolve($owner, (int) $preference->provider_account_link_id)
                : $this->shared->resolveIfAccountsAssigned($provider, $currency);
        } catch (RuntimeException $exception) {
            throw new FundingDestinationUnavailable('The selected funding account Treasury connection is unavailable.', previous: $exception);
        }

        $positions = TreasuryPosition::query()
            ->whereMorphedTo('principal', $owner)
            ->where('provider', $provider)
            ->where('currency', $currency)
            ->where('purpose', TreasuryPositionPurpose::ClientFunds)
            ->where('status', 'active')
            ->when($connection, fn ($query) => $query->where('connection_reference', $connection->reference))
            ->get();

        if ($positions->count() > 1) {
            throw new FundingDestinationUnavailable(
                'The Account has more than one compatible Client Funds Position.',
            );
        }

        if ($positions->count() === 1) {
            $reference = $this->walletReference(
                (string) $positions->sole()->internal_ledger_uuid,
            );
            $account = $this->accounts->resolve($reference);

            if (! $this->belongsTo($account, $owner)) {
                throw new FundingDestinationUnavailable(
                    'The Client Funds Position ledger does not belong to the Account holder.',
                );
            }

            return $reference;
        }

        if ($dedicated) {
            throw new FundingDestinationUnavailable('The selected funding account has no active Client Funds Position.');
        }

        if (method_exists($owner, 'wallets')) {
            $wallet = $owner->wallets()->where('slug', 'platform')->first();
            $uuid = data_get($wallet, 'uuid');

            if (is_string($uuid) && trim($uuid) !== '') {
                return $this->walletReference($uuid);
            }
        }

        throw new FundingDestinationUnavailable(
            'The Account has no stable Client Funds ledger for its Standing Funding Address.',
        );
    }

    private function walletReference(string $uuid): string
    {
        $uuid = trim($uuid);

        if ($uuid === '') {
            throw new FundingDestinationUnavailable(
                'The Client Funds Position has no stable internal ledger reference.',
            );
        }

        return 'wallet:'.$uuid;
    }

    private function belongsTo(object $account, Model $owner): bool
    {
        $holder = data_get($account, 'holder');

        return $holder instanceof Model
            && $holder::class === $owner::class
            && (string) $holder->getKey() === (string) $owner->getKey();
    }
}
