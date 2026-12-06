<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Exceptions\TreasuryInvariantViolation;
use LBHurtado\XChange\Enums\TreasuryOperatorCapability;
use LBHurtado\XChange\Models\TreasuryOperatorAuthorization;
use LBHurtado\XChange\Services\Treasury\TreasuryOperatorAuthority;

final class CockpitTreasuryPricingSubsidyCorrectionController
{
    public function __invoke(
        Request $request,
        TreasuryOperatorAuthority $authority,
        TreasuryPositionOperationContract $positions,
    ): JsonResponse {
        $executor = $request->user();
        abort_unless($executor instanceof Model, 403);
        $authority->assertAllows($executor, TreasuryOperatorCapability::ExecuteReconciliation);

        $input = $request->validate([
            'source_position_reference' => ['required', 'string', 'max:191'],
            'recognition_id' => ['required', 'integer', 'min:1'],
            'allocation_id' => ['required', 'integer', 'min:1'],
        ]);
        $source = $input['source_position_reference'];
        $recognition = (int) $input['recognition_id'];
        $allocation = (int) $input['allocation_id'];
        $scope = 'pricing-subsidy:'.hash('sha256', json_encode(
            [$source, $recognition, $allocation],
            JSON_THROW_ON_ERROR,
        ));

        return DB::transaction(function () use ($authority, $positions, $executor, $scope, $source, $recognition, $allocation): JsonResponse {
            $grants = TreasuryOperatorAuthorization::query()
                ->whereIn('authorization_reference', [
                    $scope.':'.TreasuryOperatorCapability::ApproveReconciliation->value,
                    $scope.':'.TreasuryOperatorCapability::ExecuteReconciliation->value,
                ])
                ->currentlyValid()
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('capability');

            $execution = $grants->get(TreasuryOperatorCapability::ExecuteReconciliation->value);
            $approval = $grants->get(TreasuryOperatorCapability::ApproveReconciliation->value);
            $approver = $approval?->operator;
            abort_unless(
                $execution?->operator?->is($executor)
                && $approver instanceof Model
                && ! $approver->is($executor)
                && $authority->allows($approver, TreasuryOperatorCapability::ApproveReconciliation),
                403,
            );

            abort_unless(method_exists($positions, 'correctPricingSubsidy')
                && is_callable([$positions, 'correctPricingSubsidy']), 503, 'The wallet correction runtime is unavailable.');

            try {
                $result = $positions->correctPricingSubsidy($source, $recognition, $allocation, $scope);
            } catch (TreasuryInvariantViolation) {
                abort(409, 'The Treasury position or historical subsidy evidence does not permit this correction.');
            }

            return response()->json([
                'operation_reference' => $result->operationReference,
                'amount_minor' => $result->amountMinor,
                'currency' => $result->currency,
            ]);
        }, attempts: 3);
    }
}
