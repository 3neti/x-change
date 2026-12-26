<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use DomainException;
use Illuminate\Support\Facades\DB;
use LBHurtado\PaymentGateway\Funding\NetbankFundingApiClient;
use LBHurtado\PaymentGateway\Support\NetbankTreasuryConnectionAccountResolver;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Models\DisbursementReconciliation;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Models\VoucherBankSource;

final class TreasuryBaseline
{
    public const Account = '113-001-00001-9';

    private const Connection = 'netbank-primary';

    private const Resource = 'resource:netbank:corporate-vca';

    private const Obligations = ['pay_code_reserve', 'beneficiary_payout_payable'];

    private const Historical = [
        'cutoff' => '2026-12-26T09:01:12+08:00',
        'bank_available_minor' => 672291,
        'treasury_minor' => 1315064,
        'open_shortfall_minor' => 642773,
        'gqcc' => [
            'request_id' => 2,
            'sale_id' => 205,
            'voucher_id' => 295,
            'last_known_status' => 'review_required',
            'recovery_paused' => true,
            'amount_minor' => 950,
            'opening_cash_minor' => 0,
            'separate_principal_transaction' => '530071807',
        ],
    ];

    /** @return array<string, mixed> */
    public function capture(NetbankFundingApiClient $bank): array
    {
        $account = NetbankTreasuryConnectionAccountResolver::resolve(self::Connection)['account_number'];

        if (preg_replace('/\D/', '', $account) !== '113001000019') {
            throw new DomainException('The primary Treasury connection must resolve to NetBank 0019.');
        }

        $before = $this->readTreasury();
        $balance = $bank->balance($account);
        $after = $this->readTreasury();

        if ($before !== $after) {
            throw new DomainException('Treasury changed during the bank read. Capture again.');
        }

        if (($balance['currency'] ?? null) !== 'PHP'
            || ! is_int($balance['available_balance'] ?? null)
            || ! is_int($balance['balance'] ?? null)
            || ! is_string($balance['fetched_at'] ?? null)) {
            throw new DomainException('NetBank did not return the required PHP balance evidence.');
        }

        return [
            'schema' => 'x-change.treasury-baseline.v1',
            'account' => self::Account,
            'resource' => self::Resource,
            'currency' => 'PHP',
            'observed_at' => $balance['fetched_at'],
            'bank_as_of' => $balance['as_of'] ?? null,
            'bank_available_minor' => $balance['available_balance'],
            'bank_booked_minor' => $balance['balance'],
            'bank_available_source' => isset($balance['raw']['available_balance']) ? 'reported_available' : 'booked_fallback',
            'historical_checkpoint' => self::Historical,
            'authority_note' => 'Users with two accounts are authorized to move funds to 0019. Attribute each later movement to its initiating account and provider transaction.',
            'adoption_status' => 'observation_only_pending_cutoff_reconciliation',
            'spending_rule' => 'Protect existing obligations before allowing new issuance. This report does not authorize spending.',
            ...$after,
        ];
    }

    /** @return array<string, mixed> */
    private function readTreasury(): array
    {
        $resource = DB::table('treasury_settlement_resources')
            ->where('resource_reference', self::Resource)->where('currency', 'PHP')->value('id');
        $inventory = DB::table('treasury_inventories')->where('settlement_resource_id', $resource)
            ->where('currency', 'PHP')->orderBy('id')->get(['inventory_reference', 'balance_minor', 'version']);

        if ($inventory->isEmpty()) {
            throw new DomainException('No PHP Treasury inventory exists for NetBank 0019.');
        }

        $walletTable = config('wallet.wallet.table', 'wallets');
        $positions = DB::table('treasury_positions as position')
            ->leftJoin($walletTable.' as ledger', 'position.internal_ledger_id', '=', 'ledger.id')
            ->where('position.settlement_resource_id', $resource)->where('position.currency', 'PHP')
            ->orderBy('position.id')
            ->get(['position.id', 'position.position_reference', 'position.principal_reference',
                'position.connection_reference', 'position.purpose', 'position.internal_ledger_id',
                'position.internal_ledger_uuid', 'ledger.balance']);

        if ($positions->contains(fn ($position) => $position->balance === null)) {
            throw new DomainException('A Treasury position has no backing ledger.');
        }

        $obligations = $positions->whereIn('purpose', self::Obligations)->keyBy('id');
        $ids = $obligations->keys();
        $movements = DB::table('treasury_position_operations')->where('currency', 'PHP')
            ->where('status', 'committed')
            ->where(fn ($query) => $query->whereIn('source_position_id', $ids)->orWhereIn('destination_position_id', $ids))
            ->orderBy('id')
            ->get(['source_position_id', 'destination_position_id', 'amount_minor', 'operation_reference', 'external_reference', 'metadata']);

        $transfers = ReserveTransfer::query()->where('provider', 'netbank')->where('currency', 'PHP')
            ->where(fn ($query) => $query->where('source_treasury_connection', self::Connection)
                ->orWhere('reserve_treasury_connection', self::Connection))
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
            $voucherId = filter_var(
                $metadata['pay_code_id']
                    ?? $issuedTransfers->get($movement->operation_reference)?->voucher_id
                    ?? $transfer?->voucher_id
                    ?? $origin?->voucher_id,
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
                ->whereIn('voucher_id', $open->keys())->where('currency', 'PHP')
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
    public function verify(array $snapshot): array
    {
        if (($snapshot['schema'] ?? null) !== 'x-change.treasury-baseline.v1'
            || ($snapshot['account'] ?? null) !== self::Account
            || ($snapshot['resource'] ?? null) !== self::Resource
            || ($snapshot['currency'] ?? null) !== 'PHP'
            || ($snapshot['historical_checkpoint'] ?? null) !== self::Historical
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
            'historical_shortfall_open_minor' => self::Historical['open_shortfall_minor'],
            'in_flight_review_count' => count($snapshot['payout_attempts_requiring_review'])
                + count($snapshot['escrow_transfers_requiring_review']),
            'adoption_status' => 'observation_only_pending_cutoff_reconciliation',
        ];
    }
}
