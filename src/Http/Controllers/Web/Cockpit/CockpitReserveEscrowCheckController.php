<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
        $transfer = $advance->checkSubmitted($transfer, $owner);

        return response()->json($presenter->present($transfer, includeVoucher: true))->header('Cache-Control', 'no-store');
    }
}
