<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryInventoryOperationContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryInventoryPositionReadModelContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryOpeningCutoverContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionReadModelContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryAdjustmentData;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryRecognitionData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionDerecognitionData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionRecognitionData;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose;
use LBHurtado\XChange\Models\DisbursementReconciliation;
use LBHurtado\XChange\Models\PayCodeIssuanceFundingOrder;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Models\RevenueSweep;
use LBHurtado\XChange\Models\RevenueSweepRequest;
use LBHurtado\XJournal\Data\ExecutionActorData;
use LBHurtado\XJournal\Data\ExecutionJournalEntryData;
use LBHurtado\XJournal\Data\ExecutionReferenceData;
use LBHurtado\XJournal\Data\ExecutionSubjectData;
use LBHurtado\XJournal\Models\ExecutionJournalEntry;
use LBHurtado\XJournal\Services\ExecutionJournalRecorder;

final readonly class ApplyProductionTreasuryCutover
{
    private const Receipt = 'x-change:treasury:opening-cutover:netbank:0019:0068';

    public function __construct(
        private TreasuryFreshStartApply $preview,
        private ReverseSystemFundingPayCodeForCutover $fundingCodes,
        private CloseHeldReturnForCutover $heldReturns,
        private CloseStoredValueForCutover $storedValue,
        private CloseRejectedPayoutForCutover $rejectedPayouts,
        private CloseFundingResidualForCutover $fundingResiduals,
        private CloseDepletedBatchOrderForCutover $depletedOrders,
        private TreasuryOpeningCutoverContract $wallet,
        private TreasuryInventoryOperationContract $inventory,
        private TreasuryInventoryPositionReadModelContract $inventoryRead,
        private TreasuryPositionReadModelContract $positions,
        private ExecutionJournalRecorder $journal,
    ) {}

    /** @return array<string, mixed> */
    public function run(array $manifest, string $approvedDigest): array
    {
        $digest = hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR));
        if (! hash_equals($digest, $approvedDigest)) {
            throw new DomainException('The exact cutover manifest must match the reviewed SHA-256.');
        }
        $this->validate($manifest);

        return DB::transaction(function () use ($manifest, $digest): array {
            $this->fence();
            $receipt = ExecutionJournalEntry::query()->where('idempotency_key', self::Receipt)->first();
            if ($receipt !== null) {
                if (($receipt->payload['approval'] ?? null) !== $digest) {
                    throw new DomainException('The two-account cutover already completed under a different approval.');
                }

                return [...$receipt->payload, 'status' => 'replayed'];
            }

            $opening = $manifest['opening'];
            $report = $this->preview->run(
                $opening, $manifest['gqcc']['return'], $manifest['gqcc']['evidence'], false, $manifest['gqcc']['fee_evidence'],
            );
            if (($report['gqcc']['replayed'] ?? false) !== true || $report['bank_reads_verified'] !== true) {
                throw new DomainException('GQCC must already be retired and both bank readings must be verified.');
            }

            $plans = collect($opening['accounts'])->keyBy('role');
            foreach ($report['accounts'] as $account) {
                $checkpoint = $manifest['checkpoints'][$account['role']];
                if (! $account['target_available']
                    || $checkpoint['bank_minor'] !== $account['bank_available_minor']
                    || $checkpoint['inventory_minor'] !== $account['treasury_inventory_minor']) {
                    throw new DomainException('The reviewed bank or inventory checkpoint changed.');
                }
            }
            $shared = collect($report['accounts'])->firstWhere('role', 'shared');
            $residual = collect($shared['positions'])->first(
                fn (array $row): bool => $row['purpose'] === 'client_funds'
                    && $row['principal'] === $plans['shared']['residual_holder'],
            );
            $closedReturns = [];
            foreach ($manifest['held_returns'] ?? [] as $return) {
                $closedReturns[] = $this->heldReturns->run(
                    $return, $plans['shared']['connection'], $plans['dedicated']['connection'], $residual['position'], $digest,
                );
            }
            $closedOrders = [];
            foreach ($manifest['depleted_orders'] ?? [] as $entry) {
                $closedOrders[] = $this->depletedOrders->run($entry, $plans['shared']['connection'], $digest, $manifest['operator']);
            }
            $this->assertNoProviderWork($plans->pluck('connection')->all());

            $closedStoredValue = [];
            foreach ($manifest['stored_value'] ?? [] as $entry) {
                $closedStoredValue[] = $this->storedValue->run($entry, $plans['shared']['connection'], $digest);
            }

            $closedPayouts = [];
            foreach ($manifest['rejected_payouts'] ?? [] as $entry) {
                $closedPayouts[] = $this->rejectedPayouts->run(
                    $entry, $plans['shared']['connection'], $residual['position'], $digest,
                );
            }

            $closedResiduals = [];
            foreach ($manifest['funding_residuals'] ?? [] as $entry) {
                $closedResiduals[] = $this->fundingResiduals->run($entry, $plans['shared']['connection'], $digest);
            }

            $releases = [];
            foreach ($manifest['system_pay_codes'] as $code) {
                $releases[] = $this->fundingCodes->run($code, $plans['shared']['connection'], $digest);
            }

            $expected = array_column($manifest['adjustments'], null, 'position');
            foreach ($report['accounts'] as $account) {
                $connection = $plans[$account['role']]['connection'];
                $targets = array_column($account['positions'], 'target_minor', 'position');
                $current = $this->positions->forConnection('netbank', $connection, 'PHP');
                $adjustable = [
                    TreasuryPositionPurpose::ClientFunds,
                    TreasuryPositionPurpose::ProductRevenue,
                    TreasuryPositionPurpose::AccountFundingReserve,
                ];
                foreach ($current as $position) {
                    $row = $expected[$position->positionReference] ?? [];
                    $royaltyClosure = $position->purpose === TreasuryPositionPurpose::RoyaltyPayable
                        && isset($row['royalty_principal'])
                        && $row['closing_minor'] === 0;
                    if (! in_array($position->purpose, $adjustable, true) && ! $royaltyClosure
                        && $position->balanceMinor !== ($targets[$position->positionReference] ?? 0)) {
                        throw new DomainException('An obligation remains open in '.$position->positionReference.'. Resolve it before adjusting opening balances.');
                    }
                }
                foreach ($current as $position) {
                    $reference = $position->positionReference;
                    $target = $targets[$reference] ?? 0;
                    if ($position->balanceMinor === $target) {
                        continue;
                    }
                    $row = $expected[$reference] ?? null;
                    if ($row === null || $row['opening_minor'] !== $position->balanceMinor || $row['closing_minor'] !== $target) {
                        throw new DomainException('A position changed or has no exact reviewed opening adjustment.');
                    }
                    $this->postPosition($row, $digest);
                    unset($expected[$reference]);
                }
                $this->postInventory($account, $digest);
                $inventory = $this->inventoryRead->find($account['inventory_reference']);
                if ($inventory?->balanceMinor !== $account['bank_available_minor']) {
                    throw new DomainException('The closing inventory failed verification.');
                }
                foreach ($this->positions->forConnection('netbank', $connection, 'PHP') as $position) {
                    if ($position->balanceMinor !== ($targets[$position->positionReference] ?? 0)) {
                        throw new DomainException('The closing Client Funds and other positions failed verification.');
                    }
                }
            }
            if ($expected !== []) {
                throw new DomainException('The manifest contains an opening adjustment that was not applied.');
            }

            $result = [
                'status' => 'applied',
                'approval' => $digest,
                'checkpoints' => $manifest['checkpoints'],
                'reversed_pay_codes' => $releases,
                'closed_returns' => $closedReturns,
                'closed_orders' => $closedOrders,
                'closed_stored_value' => $closedStoredValue,
                'closed_payouts' => $closedPayouts,
                'closed_residuals' => $closedResiduals,
                'adjustments' => $manifest['adjustments'],
                'gqcc_retirement_reference' => $report['gqcc']['reference'],
                'gqcc_credit_minor' => 0,
                'historical_0019_shortfall_minor' => 642773,
            ];
            $this->journal->record(new ExecutionJournalEntryData(
                eventType: 'treasury.production_cutover.applied',
                occurredAt: CarbonImmutable::now(),
                actor: new ExecutionActorData(id: $manifest['operator'], type: 'operator'),
                subject: new ExecutionSubjectData(id: '0019:0068', type: 'treasury_opening_cutover'),
                references: new ExecutionReferenceData(correlationId: self::Receipt, externalReference: $digest),
                idempotencyKey: self::Receipt,
                payload: $result,
            ));

            return $result;
        });
    }

    private function fence(): void
    {
        $database = DB::connection();
        if ($database->getDriverName() === 'pgsql') {
            // Hold the accounting and claim write fence only for this bounded transaction.
            $tables = [
                'treasury_inventories', 'treasury_positions', 'treasury_position_operations',
                'treasury_allocations', 'treasury_allocation_operations',
                config('wallet.wallet.table', 'wallets'),
                'vouchers', 'voucher_claims', 'x_change_voucher_slice_executions', 'x_change_stored_value_holder_bindings',
                'x_change_reserve_transfers', 'disbursement_reconciliations',
                'x_change_pay_code_issuance_funding_orders', 'x_change_pay_code_issuance_funding_order_events',
                'x_change_issuance_batches', 'x_change_issuance_batch_items', 'x_change_checkouts',
                'x_change_checkout_refund_cases', 'x_change_revenue_sweeps', 'x_change_revenue_sweep_requests',
            ];
            $grammar = $database->getQueryGrammar();
            $quoted = array_map($grammar->wrapTable(...), $tables);
            DB::statement('LOCK TABLE '.implode(', ', $quoted).' IN SHARE ROW EXCLUSIVE MODE NOWAIT');

            return;
        }
        if (! app()->environment('testing') || $database->getDriverName() !== 'sqlite' || $database->getDatabaseName() !== ':memory:') {
            throw new DomainException('Production cutover requires the PostgreSQL accounting write fence.');
        }
    }

    /** @param list<string> $connections */
    private function assertNoProviderWork(array $connections): void
    {
        if (ReserveTransfer::query()->where('provider', 'netbank')
            ->where(fn ($query) => $query->whereIn('source_treasury_connection', $connections)
                ->orWhereIn('reserve_treasury_connection', $connections))
            ->whereNotIn('status', ['issued', 'returned', 'released'])->exists()
            || DisbursementReconciliation::query()->where('provider', 'netbank')
                ->whereIn('status', ['intent', 'pending', 'processing', 'unknown', 'submitted', 'indeterminate'])->exists()
            || PayCodeIssuanceFundingOrder::query()->whereIn('connection_reference', $connections)
                ->whereNotIn('status', ['issued', 'cancelled', 'expired'])->exists()
            || RevenueSweepRequest::query()->whereIn('status', ['queued', 'checking'])->exists()
            || RevenueSweep::query()->whereNotIn('status', ['posted', 'released', 'cancelled'])->exists()) {
            throw new DomainException('Open funding, payout, escrow return, or sweep work must be resolved before cutover.');
        }
    }

    private function postPosition(array $row, string $digest): void
    {
        $delta = $row['closing_minor'] - $row['opening_minor'];
        $reference = 'production-opening-position:'.hash('sha256', $digest.':'.$row['position']);
        $metadata = ['opening_approval' => $digest, 'disposition_evidence' => $row['evidence']];
        if (isset($row['royalty_principal'])) {
            if ($row['opening_minor'] <= 0 || $row['closing_minor'] !== 0) {
                throw new DomainException('A system royalty closure requires the full positive payable balance.');
            }
            $metadata['opening_disposition'] = 'system_royalty_closure';
            $metadata['expected_principal_reference'] = $row['royalty_principal'];
        }
        if ($delta > 0) {
            $this->wallet->creditOpeningPosition(new TreasuryPositionRecognitionData(
                $reference, $row['position'], $delta, 'PHP', $reference, $row['evidence'], metadata: $metadata,
            ));
        } else {
            $this->wallet->debitOpeningPosition(new TreasuryPositionDerecognitionData(
                $reference, $row['position'], -$delta, 'PHP', $reference, $row['evidence'], metadata: $metadata,
            ));
        }
    }

    private function postInventory(array $account, string $digest): void
    {
        $delta = $account['bank_available_minor'] - $account['treasury_inventory_minor'];
        $reference = 'production-opening-inventory:'.hash('sha256', $digest.':'.$account['account']);
        $metadata = ['opening_approval' => $digest, 'bank_observed_at' => $account['bank_observed_at']];
        if ($delta < 0) {
            $this->inventory->adjust(new TreasuryInventoryAdjustmentData(
                $reference, $account['inventory_reference'], $delta, 'PHP', 'requested', $reference,
                externalReference: $digest, metadata: $metadata,
            ));
        } elseif ($delta > 0) {
            $this->inventory->recognize(new TreasuryInventoryRecognitionData(
                $reference, $account['inventory_reference'], $account['resource'], $delta, 'PHP', 'requested', $reference,
                externalReference: $digest, metadata: $metadata,
            ));
        }
    }

    private function validate(array $manifest): void
    {
        $rules = [
            'plan' => 'required|array:opening,gqcc,checkpoints,system_pay_codes,held_returns,stored_value,rejected_payouts,funding_residuals,depleted_orders,adjustments,operator',
            'plan.opening' => 'required|array:mode,currency,accounts',
            'plan.gqcc' => 'required|array:return,evidence,fee_evidence',
            'plan.gqcc.return' => 'required|string|max:191',
            'plan.gqcc.evidence' => 'required|string|max:120',
            'plan.gqcc.fee_evidence' => 'required|string|max:120',
            'plan.operator' => 'required|string|max:120',
            'plan.checkpoints' => 'required|array:shared,dedicated',
            'plan.checkpoints.shared' => 'required|array:bank_minor,inventory_minor',
            'plan.checkpoints.dedicated' => 'required|array:bank_minor,inventory_minor',
            'plan.checkpoints.*.bank_minor' => 'required|integer:strict|min:0',
            'plan.checkpoints.*.inventory_minor' => 'required|integer:strict|min:0',
            'plan.system_pay_codes' => 'present|array|list',
            'plan.system_pay_codes.*' => 'required|array:voucher_id,code,reservation,amount_minor',
            'plan.system_pay_codes.*.voucher_id' => 'required|integer:strict|min:1|distinct:strict',
            'plan.system_pay_codes.*.code' => 'required|string|max:32|distinct:strict|not_in:GQCC',
            'plan.system_pay_codes.*.reservation' => 'required|string|max:191|distinct:strict',
            'plan.system_pay_codes.*.amount_minor' => 'required|integer:strict|min:1',
            'plan.held_returns' => 'sometimes|array|list',
            'plan.held_returns.*' => 'required|array:id,code,amount_minor,hold,evidence',
            'plan.held_returns.*.id' => 'required|integer:strict|min:1|distinct:strict',
            'plan.held_returns.*.code' => 'required|string|max:32|distinct:strict|not_in:GQCC',
            'plan.held_returns.*.amount_minor' => 'required|integer:strict|min:1',
            'plan.held_returns.*.hold' => 'required|string|max:191|distinct:strict',
            'plan.held_returns.*.evidence' => 'required|string|max:191',
            'plan.stored_value' => 'sometimes|array|list',
            'plan.stored_value.*' => 'required|array:id,code,amount_minor,principal,evidence',
            'plan.stored_value.*.id' => 'required|integer:strict|min:1|distinct:strict',
            'plan.stored_value.*.code' => 'required|string|max:32|distinct:strict|not_in:GQCC',
            'plan.stored_value.*.amount_minor' => 'required|integer:strict|min:1',
            'plan.stored_value.*.principal' => 'required|string|max:191',
            'plan.stored_value.*.evidence' => 'required|string|max:191',
            'plan.rejected_payouts' => 'sometimes|array|list',
            'plan.rejected_payouts.*' => 'required|array:id,code,amount_minor,transaction,hold,evidence',
            'plan.rejected_payouts.*.id' => 'required|integer:strict|min:1|distinct:strict',
            'plan.rejected_payouts.*.code' => 'required|string|max:32|distinct:strict|not_in:GQCC',
            'plan.rejected_payouts.*.amount_minor' => 'required|integer:strict|min:1',
            'plan.rejected_payouts.*.transaction' => 'required|string|max:191|distinct:strict',
            'plan.rejected_payouts.*.hold' => 'required|string|max:191|distinct:strict',
            'plan.rejected_payouts.*.evidence' => 'required|string|max:191',
            'plan.funding_residuals' => 'sometimes|array|list',
            'plan.funding_residuals.*' => 'required|array:operation_id,order,amount_minor,evidence',
            'plan.funding_residuals.*.operation_id' => 'required|integer:strict|min:1|distinct:strict',
            'plan.funding_residuals.*.order' => 'required|string|max:191|distinct:strict',
            'plan.funding_residuals.*.amount_minor' => 'required|integer:strict|min:1',
            'plan.funding_residuals.*.evidence' => 'required|string|max:191',
            'plan.depleted_orders' => 'sometimes|array|list',
            'plan.depleted_orders.*' => 'required|array:id,batch_id,draw_id,posting_id,amount_minor,evidence',
            'plan.depleted_orders.*.id' => 'required|integer:strict|min:1|distinct:strict',
            'plan.depleted_orders.*.batch_id' => 'required|integer:strict|min:1|distinct:strict',
            'plan.depleted_orders.*.draw_id' => 'required|integer:strict|min:1|distinct:strict',
            'plan.depleted_orders.*.posting_id' => 'required|integer:strict|min:1|distinct:strict',
            'plan.depleted_orders.*.amount_minor' => 'required|integer:strict|min:1',
            'plan.depleted_orders.*.evidence' => 'required|string|max:191',
            'plan.adjustments' => 'present|array|list',
            'plan.adjustments.*' => 'required|array:position,opening_minor,closing_minor,evidence,royalty_principal',
            'plan.adjustments.*.position' => 'required|string|max:191|distinct:strict',
            'plan.adjustments.*.opening_minor' => 'required|integer:strict|min:0',
            'plan.adjustments.*.closing_minor' => 'required|integer:strict|min:0',
            'plan.adjustments.*.evidence' => 'required|string|max:191',
            'plan.adjustments.*.royalty_principal' => 'sometimes|required|string|max:191',
        ];
        if (Validator::make(['plan' => $manifest], $rules)->fails()) {
            throw new DomainException('Invalid production opening manifest.');
        }
    }
}
