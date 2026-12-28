<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use DomainException;
use Illuminate\Support\Facades\DB;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Models\DisbursementReconciliation;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Models\VoucherBankSource;

final class TreasuryBaseline
{
    private const Obligations = ['pay_code_reserve', 'beneficiary_payout_payable'];

    /** @return array<string, mixed> */
    public function capture(
        TreasuryBaselineManifest $manifest,
        TreasuryProviderConnectionCatalog $catalog,
        TreasuryBaselineBank $bank,
    ): array {
        $scope = $manifest->data['scope'];
        $connection = $catalog->active([$scope['connection']])[0];
        if ($connection->provider !== 'netbank'
            || $connection->settlementResourceReference !== $scope['resource']
            || $connection->currency !== $scope['currency']
            || $connection->decimalPlaces !== 2) {
            throw new DomainException('The manifest scope does not match the configured NetBank Treasury connection.');
        }

        $account = $bank->account($connection->reference);
        if (preg_replace('/\D/', '', $account) !== preg_replace('/\D/', '', $scope['account'])) {
            throw new DomainException('The manifest account does not match the configured NetBank account.');
        }

        $before = $this->readTreasury($scope);
        try {
            $balance = $bank->read($account);
        } finally {
            if ($before !== $this->readTreasury($scope)) {
                throw new DomainException('Treasury changed during the bank read. Capture again.');
            }
        }

        if (($balance['currency'] ?? null) !== $scope['currency']
            || ! is_int($balance['available_balance_minor'] ?? null)
            || ! is_int($balance['balance_minor'] ?? null)
            || ! is_string($balance['fetched_at'] ?? $balance['as_of'] ?? null)) {
            throw new DomainException('NetBank did not return the required balance evidence for the manifest currency.');
        }

        return [
            'schema' => 'x-change.treasury-baseline.v2',
            'manifest' => $manifest->data,
            ...$scope,
            'observed_at' => $balance['fetched_at'] ?? $balance['as_of'],
            'bank_as_of' => $balance['as_of'] ?? null,
            'bank_available_minor' => $balance['available_balance_minor'],
            'bank_booked_minor' => $balance['balance_minor'],
            'bank_available_source' => 'reported_available',
            'adoption_status' => 'observation_only_pending_cutoff_reconciliation',
            ...$before,
        ];
    }

    /**
     * @param  array<string, string>  $scope
     * @return array<string, mixed>
     */
    private function readTreasury(array $scope): array
    {
        $resource = DB::table('treasury_settlement_resources')
            ->where('resource_reference', $scope['resource'])->where('currency', $scope['currency'])->value('id');
        $inventory = DB::table('treasury_inventories')->where('settlement_resource_id', $resource)
            ->where('currency', $scope['currency'])->orderBy('id')->get(['inventory_reference', 'balance_minor', 'version']);

        if ($inventory->isEmpty()) {
            throw new DomainException('No Treasury inventory exists for the manifest scope.');
        }

        $walletTable = config('wallet.wallet.table', 'wallets');
        $positions = DB::table('treasury_positions as position')
            ->leftJoin($walletTable.' as ledger', 'position.internal_ledger_id', '=', 'ledger.id')
            ->where('position.settlement_resource_id', $resource)->where('position.currency', $scope['currency'])
            ->orderBy('position.id')
            ->get(['position.id', 'position.position_reference', 'position.principal_reference',
                'position.connection_reference', 'position.purpose', 'position.internal_ledger_id',
                'position.internal_ledger_uuid', 'ledger.balance']);

        if ($positions->contains(fn ($position) => $position->balance === null)) {
            throw new DomainException('A Treasury position has no backing ledger.');
        }

        $obligations = $positions->whereIn('purpose', self::Obligations)->keyBy('id');
        $ids = $obligations->keys();
        $movementScope = DB::table('treasury_position_operations')->where('currency', $scope['currency'])
            ->where('status', 'committed')
            ->where(fn ($query) => $query->whereIn('source_position_id', $ids)->orWhereIn('destination_position_id', $ids));
        $movements = (clone $movementScope)->orderBy('id')
            ->get(['id', 'source_position_id', 'destination_position_id', 'amount_minor', 'operation_reference', 'external_reference', 'metadata']);
        $storedValueVouchers = DB::table('treasury_allocation_operations as movement')
            ->join('treasury_allocations as allocation', 'allocation.id', '=', 'movement.allocation_id')
            ->join('x_change_stored_value_holder_bindings as binding', 'binding.allocation_reference', '=', 'allocation.allocation_reference')
            ->where('movement.status', 'committed')
            ->whereIn('movement.position_operation_id', $movementScope->select('id'))
            ->get(['movement.position_operation_id', 'binding.voucher_id', 'allocation.reserve_position_id'])
            ->groupBy('position_operation_id')
            ->map(fn ($rows) => $rows->count() === 1 ? $rows->first() : null);

        $transfers = ReserveTransfer::query()->where('provider', 'netbank')->where('currency', $scope['currency'])
            ->where(fn ($query) => $query->where('source_treasury_connection', $scope['connection'])
                ->orWhere('reserve_treasury_connection', $scope['connection']))
            ->orderBy('id')->get(['id', 'reference', 'voucher_id', 'origin_reserve_transfer_id', 'transfer_kind',
                'source_treasury_connection', 'reserve_treasury_connection', 'status', 'amount_minor',
                'provider_transaction_id', 'hold_operation_reference', 'treasury_posted_at']);
        $transfersById = $transfers->keyBy('id');
        $transfersByReference = $transfers->keyBy(fn ($transfer) => 'reserve-transfer:'.$transfer->reference);
        $issuedTransfers = $transfers->where('transfer_kind', 'issuance')->whereNotNull('voucher_id')
            ->keyBy(fn ($transfer) => 'reserve-transfer-reserve:'.hash('sha256', $transfer->reference));

        $rows = [];
        $unattributed = [];
        foreach ($movements as $movement) {
            $metadata = json_decode($movement->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $transfer = $transfersByReference->get($movement->external_reference);
            $origin = $transfersById->get($transfer?->origin_reserve_transfer_id);
            $storedValue = $storedValueVouchers->get($movement->id);
            $storedValueVoucherId = $storedValue !== null
                && in_array($storedValue->reserve_position_id, [$movement->source_position_id, $movement->destination_position_id], true)
                ? $storedValue->voucher_id : null;
            $voucherId = filter_var(
                $metadata['pay_code_id']
                    ?? $issuedTransfers->get($movement->operation_reference)?->voucher_id
                    ?? $transfer?->voucher_id
                    ?? $origin?->voucher_id
                    ?? $storedValueVoucherId,
                FILTER_VALIDATE_INT,
            );
            $legs = [
                [$movement->source_position_id, -(int) $movement->amount_minor],
                [$movement->destination_position_id, (int) $movement->amount_minor],
            ];

            foreach ($legs as [$positionId, $amount]) {
                if (! $obligations->has($positionId)) {
                    continue;
                }

                $reference = $obligations[$positionId]->position_reference;
                if ($voucherId === false || $voucherId <= 0) {
                    $unattributed[$reference] = ($unattributed[$reference] ?? 0) + $amount;

                    continue;
                }

                $row = &$rows[$voucherId][$reference];
                $row ??= ['balance_minor' => 0, 'operations' => []];
                $row['balance_minor'] += $amount;
                $row['operations'][] = [
                    'operation_reference' => $movement->operation_reference,
                    'external_reference' => $movement->external_reference,
                    'delta_minor' => $amount,
                ];
                unset($row);
            }
        }

        $open = collect($rows)->map(fn ($entries) => collect($entries)
            ->filter(fn ($entry) => $entry['balance_minor'] !== 0)->all())->filter();
        $vouchers = Voucher::query()->whereKey($open->keys()->all())->get()->keyBy('id');

        $sources = VoucherBankSource::query()->whereIn('voucher_id', $open->keys())->get()->keyBy('voucher_id');

        return [
            'inventory' => $inventory->map(fn ($row) => [
                'reference' => $row->inventory_reference,
                'balance_minor' => (int) $row->balance_minor,
                'version' => (int) $row->version,
            ])->all(),
            'positions' => $positions->map(fn ($row) => [
                'reference' => $row->position_reference,
                'owner_reference' => $row->principal_reference,
                'connection' => $row->connection_reference,
                'purpose' => $row->purpose,
                'ledger_id' => (int) $row->internal_ledger_id,
                'ledger_uuid' => $row->internal_ledger_uuid,
                'balance_minor' => (int) $row->balance,
            ])->all(),
            'pay_codes' => $open->map(function ($entries, $voucherId) use ($vouchers, $sources): array {
                $voucher = $vouchers->get($voucherId);
                $source = $sources->get($voucherId)?->source_ciphertext;

                return [
                    'voucher_id' => $voucherId,
                    'code' => $voucher?->code,
                    'status' => $voucher?->display_status,
                    'expires_at' => $voucher?->expires_at?->toIso8601String(),
                    'payout_connection' => data_get($source, 'treasury_connection_reference')
                        ?? data_get($voucher?->metadata, 'treasury.pay_code_reservation.connection_reference'),
                    'frozen_payout_source' => $source === null ? null : [
                        'provider' => $source['provider'] ?? null,
                        'account_suffix' => substr(preg_replace('/\D/', '', (string) ($source['account_number'] ?? '')), -4),
                        'resource' => $source['treasury_resource_reference'] ?? null,
                    ],
                    'positions' => $entries,
                ];
            })->values()->all(),
            'unattributed_obligation_minor' => $unattributed,
            'escrow_transfers_requiring_review' => $transfers
                ->whereNotIn('status', ['issued', 'returned', 'released'])
                ->map(fn ($row) => [
                    ...$row->getAttributes(),
                    'affects_bank_available' => 'unverified',
                    'disposition' => 'match_exact_debit_and_credit_before_clearing',
                ])->values()->all(),
            'payout_attempts_requiring_review' => DisbursementReconciliation::query()
                ->whereIn('voucher_id', $open->keys())->where('currency', $scope['currency'])
                ->where(fn ($query) => $query->whereIn('status', ['pending', 'processing', 'unknown', 'failed'])->orWhere('needs_review', true))
                ->orderBy('id')->get(['id', 'voucher_id', 'status', 'amount', 'provider_reference', 'provider_transaction_id', 'transaction_uuid'])
                ->map(fn ($row) => [
                    ...$row->getAttributes(),
                    'affects_bank_available' => 'unverified',
                    'disposition' => 'match_provider_evidence_before_clearing',
                ])->all(),
        ];
    }

    /** @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    public function verify(array $snapshot, ?TreasuryBaselineManifest $expected = null): array
    {
        $manifest = TreasuryBaselineManifest::from($snapshot['manifest'] ?? null);
        if ($expected !== null && $expected->data != $manifest->data) {
            throw new DomainException('The snapshot does not match the supplied baseline manifest.');
        }

        $scope = $manifest->data['scope'];
        if (($snapshot['schema'] ?? null) !== 'x-change.treasury-baseline.v2'
            || array_intersect_key($snapshot, $scope) != $scope
            || ! is_int($snapshot['bank_available_minor'] ?? null)
            || ! is_int($snapshot['bank_booked_minor'] ?? null)
            || ! is_array($snapshot['positions'] ?? null)
            || ! is_array($snapshot['inventory'] ?? null)
            || $snapshot['inventory'] === []
            || ! is_array($snapshot['pay_codes'] ?? null)
            || ! is_array($snapshot['unattributed_obligation_minor'] ?? null)
            || ! is_array($snapshot['payout_attempts_requiring_review'] ?? null)
            || ! is_array($snapshot['escrow_transfers_requiring_review'] ?? null)) {
            throw new DomainException('The baseline has an invalid schema, scope, or historical checkpoint.');
        }

        $positions = collect($snapshot['positions'])->keyBy('reference');
        $inventory = array_sum(array_column($snapshot['inventory'], 'balance_minor'));
        $positionTotal = $positions->sum('balance_minor');
        $exceptions = [];
        $byPosition = [];
        $seen = [];
        $vouchers = [];

        if ($positions->count() !== count($snapshot['positions']) || $inventory !== $positionTotal) {
            $exceptions[] = 'Inventory does not tie to unique Treasury positions.';
        }

        foreach ($snapshot['pay_codes'] as $voucher) {
            $id = $voucher['voucher_id'];
            if (isset($vouchers[$id]) || ! filled($voucher['code'])) {
                $exceptions[] = "Missing or duplicate Pay Code for voucher {$id}.";
            }
            $vouchers[$id] = true;

            foreach ($voucher['positions'] as $reference => $entry) {
                $position = $positions->get($reference);
                if (! in_array($position['purpose'] ?? null, self::Obligations, true)
                    || $entry['balance_minor'] <= 0
                    || array_sum(array_column($entry['operations'], 'delta_minor')) !== $entry['balance_minor']) {
                    $exceptions[] = "Invalid Pay Code balance for voucher {$id} at {$reference}.";
                }

                foreach ($entry['operations'] as $operation) {
                    $key = $reference.'|'.$operation['operation_reference'];
                    if (isset($seen[$key])) {
                        $exceptions[] = "Repeated operation at {$reference}.";
                    }
                    $seen[$key] = true;
                }

                $byPosition[$reference] = ($byPosition[$reference] ?? 0) + $entry['balance_minor'];
            }
        }

        foreach ($positions->whereIn('purpose', self::Obligations) as $reference => $position) {
            if (($byPosition[$reference] ?? 0) !== $position['balance_minor']
                || ($snapshot['unattributed_obligation_minor'][$reference] ?? 0) !== 0) {
                $exceptions[] = "Unreconciled Pay Code obligations at {$reference}.";
            }
        }

        $clientFunds = $positions->where('purpose', 'client_funds')->sum('balance_minor');
        $reserve = $positions->where('purpose', 'pay_code_reserve')->sum('balance_minor');
        $payables = $positions->where('purpose', 'beneficiary_payout_payable')->sum('balance_minor');

        return [
            'snapshot_integrity' => $exceptions === [],
            'exceptions' => $exceptions,
            'client_funds_minor' => $clientFunds,
            'pay_code_reserve_minor' => $reserve,
            'beneficiary_payables_minor' => $payables,
            'inventory_minor' => $inventory,
            'positions_minor' => $positionTotal,
            'bank_coverage' => match (true) {
                $snapshot['bank_available_minor'] < $positionTotal => 'shortfall',
                ($snapshot['bank_available_source'] ?? null) !== 'reported_available' => 'available_balance_unverified',
                default => 'covered',
            },
            'current_shortfall_minor' => max(0, $positionTotal - $snapshot['bank_available_minor']),
            'protected_obligations_shortfall_minor' => max(0, $clientFunds + $reserve + $payables - $snapshot['bank_available_minor']),
            'historical_shortfall_open_minor' => $manifest->data['historical_checkpoint']['open_shortfall_minor'],
            'in_flight_review_count' => count($snapshot['payout_attempts_requiring_review'])
                + count($snapshot['escrow_transfers_requiring_review']),
            'adoption_status' => 'observation_only_pending_cutoff_reconciliation',
        ];
    }
}
