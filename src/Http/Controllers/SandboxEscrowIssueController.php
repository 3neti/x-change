<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers;

use Bavix\Wallet\Exceptions\BalanceIsEmpty;
use Bavix\Wallet\Exceptions\InsufficientFunds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LBHurtado\XChange\Actions\PayCode\EstimatePayCodeCost;
use LBHurtado\XChange\Jobs\Reserve\AdvanceReserveIssuanceJob;
use LBHurtado\XChange\Models\ProviderAccountLink;
use LBHurtado\XChange\Services\Reserve\AllocateSandboxEscrow;

final class SandboxEscrowIssueController
{
    public function __invoke(Request $request, string $operation, EstimatePayCodeCost $pricing, AllocateSandboxEscrow $allocations): JsonResponse
    {
        $peer = config('x-change.reserve_transfer.sandbox_peer');
        $pilot = config('x-change.reserve_transfer.immediate_submission');
        $credential = $request->bearerToken();
        $actor = $request->header('X-Sandbox-Owner');
        abort_unless($request->isSecure() && is_string($credential) && preg_match('/^[a-f0-9]{64}$/D', $credential)
            && hash_equals((string) ($peer['credential_digest'] ?? ''), hash('sha256', $credential))
            && filled($peer['identity'] ?? null) && filled($actor) && $actor === ($peer['auto_actor_id'] ?? null)
            && filled($peer['auto_account_link_id'] ?? null) && $peer['auto_account_link_id'] === ($pilot['account_link_id'] ?? null)
            && ($pilot['enabled'] ?? false), 404);
        $terms = $request->validate([
            'order' => [$operation === 'issue' ? 'required' : 'prohibited', 'uuid'],
            'principal_minor' => ['required', 'integer', 'min:1', 'max:9007199254740991'],
            'fee_minor' => [$operation === 'issue' ? 'required' : 'prohibited', 'integer', 'min:0'],
        ]);
        $principal = (int) $terms['principal_minor'];
        $instructions = ['cash' => ['amount' => $principal / 100, 'currency' => 'PHP', 'fee_strategy' => 'absorb'],
            'count' => 1, 'provider' => 'netbank', 'inputs' => ['fields' => ['selfie', 'signature'], 'requirements' => []],
            'feedback' => [], 'execution' => ['schema' => 'voucher.execution.v2', 'driver' => 'default']];
        if ($operation === 'quote') {
            $quote = $pricing->handle($instructions);

            return response()->json(['principal_minor' => $principal, 'fee_minor' => $quote->customer_charge_minor])->header('Cache-Control', 'no-store');
        }

        $capability = $request->header('X-Escrow-Allocation');
        abort_unless(is_string($capability) && preg_match('/^[a-f0-9]{64}$/D', $capability), 404);
        try {
            $reference = DB::transaction(function () use ($peer, $pilot, $actor, $capability, $principal, $terms, $instructions, $allocations): string {
                $link = ProviderAccountLink::query()->lockForUpdate()->findOrFail($peer['auto_account_link_id']);
                $owner = $link->owner;
                abort_unless($owner && $link->isReady() && (string) $owner->getKey() === $pilot['owner_id'], 403);
                $reserve = $allocations->hold($owner, (int) $link->getKey(), $peer['identity'], $capability, (int) $terms['fee_minor'],
                    $instructions, 'peer:'.$peer['identity'].':owner:'.$actor, $principal, peerOrder: $terms['order']);
                if (! isset($reserve->sandbox_allocation['submission_authorized_at'])) {
                    $allocations->claim($reserve->reference, $peer['identity'], $capability);
                    $allocations->authorizeSubmission($reserve->reference, $peer['identity'], $capability);
                    DB::afterCommit(static fn () => AdvanceReserveIssuanceJob::dispatch($reserve->getKey()));
                }

                return $reserve->reference;
            }, attempts: 3);
        } catch (BalanceIsEmpty|InsufficientFunds) {
            return response()->json(['message' => 'Available Client Funds cannot cover the principal and fee.'], 422);
        } catch (\RuntimeException $failure) {
            if ($failure->getMessage() === 'The issuance key is already bound to different instructions.') {
                abort(409, 'This issuance already has different terms.');
            }
            if ($failure->getMessage() !== 'The accepted sandbox issuance fee has changed.') {
                throw $failure;
            }

            return response()->json(['message' => 'The issuance fee changed. Check the quote again.'], 422);
        }

        return response()->json(['reference' => $reference])->header('Cache-Control', 'no-store');
    }
}
