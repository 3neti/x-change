<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LBHurtado\EmiCore\Contracts\AccountTransferProvider;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\Reserve\AdvanceReserveBackedIssuance;
use LBHurtado\XChange\Services\Reserve\ReserveIssuanceStatusPresenter;

final class CockpitReserveEscrowCheckController
{
    public function __invoke(Request $request, string $reference, AdvanceReserveBackedIssuance $advance, ReserveIssuanceStatusPresenter $presenter): JsonResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof Model && config('x-change.reserve_transfer.enabled', false), 404);
        $transfer = ReserveTransfer::query()->whereMorphedTo('owner', $owner)
            ->where('transfer_kind', 'issuance')->where('reference', $reference)->firstOrFail();
        abort_unless(filled($transfer->provider_transaction_id)
            && in_array($transfer->status, ['pending', 'provider_settled', 'treasury_posted', 'issued'], true), 409);

        if ($transfer->status !== 'issued') {
            $providerClass = $transfer->sandbox_allocation !== null
                ? 'emi.account-transfer.two-ledger.netbank'
                : (config('x-change.reserve_transfer.provider_class') ?: config('emi.account_transfer_providers.'.$transfer->provider));
            $provider = is_string($providerClass) && (class_exists($providerClass) || app()->bound($providerClass)) ? app($providerClass) : null;
            abort_unless($provider instanceof AccountTransferProvider && $provider->providerCode() === $transfer->provider, 503);
            $transfer = $advance->advanceSubmitted($transfer, $owner, $provider, operator: true);
        }

        return response()->json($presenter->present($transfer, includeVoucher: true))->header('Cache-Control', 'no-store');
    }
}
