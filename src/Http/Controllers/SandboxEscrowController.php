<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LBHurtado\XChange\Services\Reserve\AllocateSandboxEscrow;
use LBHurtado\XChange\Services\Reserve\ReserveIssuanceStatusPresenter;
use RuntimeException;

final class SandboxEscrowController
{
    public function __invoke(Request $request, string $reference, string $operation, AllocateSandboxEscrow $allocation, ReserveIssuanceStatusPresenter $presenter): JsonResponse
    {
        $peer = config('x-change.reserve_transfer.sandbox_peer');
        $token = $request->bearerToken();
        abort_unless($request->isSecure()
            && is_string($peer['identity'] ?? null)
            && is_string($peer['credential_digest'] ?? null)
            && is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token)
            && hash_equals($peer['credential_digest'], hash('sha256', $token)), 404);
        $capability = $request->header('X-Escrow-Allocation');
        abort_unless(is_string($capability) && preg_match('/\A[a-f0-9]{64}\z/', $capability), 404);

        try {
            $result = match ($operation) {
                'claim' => $allocation->claim($reference, $peer['identity'], $capability),
                'submit' => $presenter->present($allocation->authorizeSubmission($reference, $peer['identity'], $capability), includeVoucher: true),
                'status' => $presenter->present($allocation->status($reference, $peer['identity'], $capability), includeVoucher: true),
            };
        } catch (ModelNotFoundException|RuntimeException) {
            abort(404);
        }

        unset($result['status_url'], $result['check_url'], $result['escrow_check']);

        return response()->json($result)->header('Cache-Control', 'no-store');
    }
}
