<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\Commercial;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\XChange\Models\CommercialSale;
use LBHurtado\XChange\Models\RevenueSweep;
use LBHurtado\XChange\Models\RevenueSweepRequest;
use LBHurtado\XChange\Services\Commercial\SweepProductRevenue;
use LBHurtado\XJournal\Data\ExecutionActorData;
use LBHurtado\XJournal\Data\ExecutionJournalEntryData;
use LBHurtado\XJournal\Data\ExecutionReferenceData;
use LBHurtado\XJournal\Data\ExecutionSubjectData;
use LBHurtado\XJournal\Services\ExecutionJournalRecorder;
use RuntimeException;

final readonly class RecoverIncompleteSweepRoute
{
    public function __construct(private SweepProductRevenue $sweeps, private ExecutionJournalRecorder $journal) {}

    /** Approval makes the existing request eligible for the normal financial worker. */
    public function approve(Authenticatable $actor, int $requestId, int $saleId, int $amountMinor, string $approvalReference): void
    {
        Gate::forUser($actor)->authorize('x-change.recovery.manage');
        if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:-]{3,99}$/D', $approvalReference)) {
            throw new RuntimeException('A scoped approval reference is required.');
        }

        DB::transaction(function () use ($actor, $requestId, $saleId, $amountMinor, $approvalReference): void {
            $request = RevenueSweepRequest::lockForUpdate()->findOrFail($requestId);
            $policy = config('x-change.commercial.automatic_revenue_sweep');
            if ($request->status !== 'review_required' || $request->reason !== 'ErrorException'
                || (int) $request->checks !== 1 || $request->next_check_at !== null
                || (int) $request->commercial_sale_id !== $saleId || $amountMinor !== $request->amount_minor || $amountMinor <= 0
                || $policy['mode'] !== 'active' || $policy['version'] !== $request->policy_version
                || $amountMinor > min($policy['per_sweep_minor'], $request->route['per_sweep_minor'])) {
                throw new RuntimeException('The sweep request is ineligible for this recovery.');
            }
            $sale = CommercialSale::lockForUpdate()->findOrFail($saleId);
            $route = $request->route;
            foreach (['source_account', 'destination_account', 'source_position', 'destination_position', 'held_position'] as $key) {
                if (blank($route[$key] ?? null) || $route[$key] !== ($policy['route'][$key] ?? null)) {
                    throw new RuntimeException('The commissioned sweep route has changed.');
                }
            }
            if ($sale->status !== 'posted' || $sale->currency !== 'PHP'
                || $route['source_account'] !== '113-001-00006-8' || $route['destination_account'] !== '113-001-00001-9'
                || array_intersect(['customer', 'source_name', 'destination_name', 'bank_code'], array_keys($route)) !== []
                || RevenueSweep::where('commercial_sale_id', $saleId)->exists()
                || (int) $sale->sweepableRevenueAllocations($route['source_position'])->sum('amount_minor') !== $amountMinor) {
                throw new RuntimeException('The original pre-submission failure cannot be established.');
            }
            $this->sweeps->resolveAutomaticBankRoute($sale, $route,
                TreasuryPosition::where('position_reference', $route['source_position'])->sole(),
                TreasuryPosition::where('position_reference', $route['destination_position'])->sole());

            $this->journal->record(new ExecutionJournalEntryData(
                eventType: 'revenue_sweep.route_recovery_approved', occurredAt: now(),
                actor: new ExecutionActorData(id: (string) $actor->getAuthIdentifier(), type: $actor::class),
                subject: new ExecutionSubjectData(id: (string) $requestId, type: 'revenue_sweep_request'),
                references: new ExecutionReferenceData(correlationId: $sale->reference, executionId: (string) $requestId),
                idempotencyKey: 'x-change:revenue-sweep:route-recovery:'.$requestId,
                payload: ['approval_reference' => $approvalReference, 'previous_status' => $request->status,
                    'previous_reason' => $request->reason, 'amount_minor' => $amountMinor, 'sale_id' => $saleId,
                    'policy_version' => $request->policy_version, 'reason' => 'missing_bank_route_fields'],
            ));
            $request->update(['status' => 'queued', 'reason' => null, 'next_check_at' => now()]);
        }, 3);
    }
}
