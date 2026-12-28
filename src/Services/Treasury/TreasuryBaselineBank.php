<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use DomainException;
use LBHurtado\XChange\Services\CheckProviderSourceAccountReadiness;

final readonly class TreasuryBaselineBank
{
    public function __construct(private CheckProviderSourceAccountReadiness $readiness) {}

    public function account(string $connection): string
    {
        $accounts = config('payment-gateway.netbank.funding.treasury_connection_accounts', []);
        if (! is_array($accounts) || (array_key_exists($connection, $accounts) && ! is_array($accounts[$connection]))) {
            throw new DomainException('The configured Treasury bank account map is invalid.');
        }
        $account = $accounts[$connection]['account_number'] ?? null;
        if ($account === null && $connection === 'netbank-primary' && ! array_key_exists($connection, $accounts)) {
            $account = config('payment-gateway.netbank.funding.corporate_account_number');
        }
        if (! is_string($account) || trim($account) === '') {
            throw new DomainException('The Treasury connection has no configured bank account.');
        }

        return trim($account);
    }

    /** @return array<string, mixed> */
    public function read(string $account): array
    {
        $balance = $this->readiness->handle(null, 'netbank', $account);
        if (! ($balance['checked'] ?? false) || ! ($balance['ready'] ?? false)) {
            throw new DomainException('The selected bank account balance is unavailable.');
        }

        // The readiness adapter checks the raw available field only for this evidence source.
        if (($balance['freshness_source'] ?? null) !== 'authenticated_response_fetch_time') {
            throw new DomainException('The provider did not verify an explicitly reported available balance.');
        }

        return $balance;
    }
}
