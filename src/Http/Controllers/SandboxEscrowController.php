<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LBHurtado\XChange\Services\Reserve\AdvanceReserveBackedIssuance;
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
            $record = match ($operation) {
                'claim' => $allocation->claim($reference, $peer['identity'], $capability),
                'submit' => $allocation->authorizeSubmission($reference, $peer['identity'], $capability),
                'status', 'check-escrow' => $allocation->status($reference, $peer['identity'], $capability),
            };
        } catch (ModelNotFoundException|RuntimeException) {
            abort(404);
        }

        if ($operation === 'claim') {
            return response()->json($record)->header('Cache-Control', 'no-store');
        }

        if ($operation === 'check-escrow') {
            abort_unless(isset($record->sandbox_allocation['submission_authorized_at'])
                && ! config('x-change.reserve_transfer.live_submission_enabled')
                && ! config('x-change.reserve_transfer.returns_enabled'), 409);
            $record = app(AdvanceReserveBackedIssuance::class)->checkSubmitted($record, $record->owner);
        }

        $result = $presenter->present($record, includeVoucher: true);
        $result['can_check_escrow'] = filled($result['check_url']);
        unset($result['status_url'], $result['check_url'], $result['escrow_check']);

        return response()->json($result)->header('Cache-Control', 'no-store');
    }
}
