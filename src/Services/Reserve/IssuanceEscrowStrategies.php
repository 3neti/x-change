<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Reserve;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use LBHurtado\XChange\Contracts\ProviderRuntimeSettingsResolverContract;
use LBHurtado\XChange\Models\FundingDestinationPreference;

final class IssuanceEscrowStrategies
{
    public function forIssuer(Model $issuer, array $instructions): IssuanceEscrowStrategy
    {
        $provider = app(ProviderRuntimeSettingsResolverContract::class)->provider();
        $dedicated = FundingDestinationPreference::query()->whereMorphedTo('owner', $issuer)
            ->where('provider_code', $provider)->where('mode', 'dedicated')->exists();

        $strategy = $this->forSource($dedicated, $instructions);
        if ($strategy instanceof DedicatedIssuanceEscrow && $provider !== 'netbank') {
            throw ValidationException::withMessages(['provider' => 'Dedicated escrow is unavailable for this provider.']);
        }

        return $strategy;
    }

    public function forSource(bool $dedicated, array $instructions): IssuanceEscrowStrategy
    {
        return $dedicated && ! in_array(data_get($instructions, 'voucher_type'), ['payable', 'settlement'], true)
            ? app(DedicatedIssuanceEscrow::class) : app(SharedIssuanceEscrow::class);
    }
}
