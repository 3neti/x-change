<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Exceptions\TreasuryInvariantViolation;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;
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
        abort_unless(
            $executor instanceof Model && (
                $authority->allows($executor, TreasuryOperatorCapability::ExecuteReconciliation)
                || $authority->allows($executor, TreasuryOperatorCapability::ExecuteSingleOperatorPricingSubsidy)
            ),
            403,
        );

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
            $singleOperator = config('x-change.treasury.single_operator_pricing_subsidy_scope') === $scope;
            $capability = $singleOperator
                ? TreasuryOperatorCapability::ExecuteSingleOperatorPricingSubsidy
                : TreasuryOperatorCapability::ExecuteReconciliation;
            $authority->assertAllows($executor, $capability);

            $executionReference = $scope.':'.$capability->value;
            $references = $singleOperator
                ? [$executionReference]
                : [$executionReference, $scope.':'.TreasuryOperatorCapability::ApproveReconciliation->value];

            $grants = TreasuryOperatorAuthorization::query()
                ->whereIn('authorization_reference', $references)
                ->currentlyValid()
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('capability');

            $execution = $grants->get($capability->value);
            abort_unless($execution?->operator?->is($executor), 403);

            $authorizationReference = $scope;
            if ($singleOperator) {
                $entry = TreasuryPositionOperation::query()->lockForUpdate()->findOrFail($recognition);
                abort_unless(
                    $entry->amount_minor === 450 && $entry->currency === 'PHP',
                    409,
                    'The single-operator authorization covers exactly PHP 4.50.',
                );

                $authorizationReference = $executionReference.':grant:'.$execution->getKey()
                    .':operator:'.$executor->getKey();
            } else {
                $approver = $grants->get(TreasuryOperatorCapability::ApproveReconciliation->value)?->operator;
                abort_unless(
                    $approver instanceof Model
                    && ! $approver->is($executor)
                    && $authority->allows($approver, TreasuryOperatorCapability::ApproveReconciliation),
                    403,
                );
            }

            abort_unless(method_exists($positions, 'correctPricingSubsidy')
                && is_callable([$positions, 'correctPricingSubsidy']), 503, 'The wallet correction runtime is unavailable.');

            try {
                $result = $positions->correctPricingSubsidy($source, $recognition, $allocation, $authorizationReference);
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
