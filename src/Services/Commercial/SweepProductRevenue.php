<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Commercial;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LBHurtado\EmiCore\Contracts\IdempotentAccountTransferProvider;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\EmiCore\Enums\AccountTransferStatus;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryInventoryOperationContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryRevenueSweepContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryReclassificationData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionReservationData;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionOperationType;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;
use LBHurtado\XChange\Models\CommercialSale;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Models\RevenueSweep;
use LBHurtado\XChange\Services\Reserve\DurableReserveTransfer;
use RuntimeException;

final readonly class SweepProductRevenue
{
    public function __construct(private TreasuryRevenueSweepContract $positions, private TreasuryInventoryOperationContract $inventories) {}

    public function prepare(CommercialSale $sale, ?array $route = null, ?int $expectedAmountMinor = null): RevenueSweep
    {
        return DB::transaction(function () use ($sale, $route, $expectedAmountMinor): RevenueSweep {
            $sale = CommercialSale::query()->lockForUpdate()->findOrFail($sale->getKey());
            if ($existing = RevenueSweep::where('commercial_sale_id', $sale->id)->first()) {
                return $existing;
            }
            $route ??= config('x-change.commercial.revenue_sweep.route');
            if (! is_array($route) || $sale->status !== 'posted' || $sale->currency !== 'PHP') {
                throw new RuntimeException('A commissioned route and posted PHP sale are required.');
            }
            $source = TreasuryPosition::where('position_reference', $route['source_position'])->sole();
            $dest = TreasuryPosition::where('position_reference', $route['destination_position'])->sole();
            if ($source->purpose !== TreasuryPositionPurpose::ProductRevenue || $dest->purpose !== $source->purpose
                || $source->status !== 'active' || $dest->status !== 'active' || $source->provider !== 'netbank' || $dest->provider !== $source->provider
                || $source->principal_type !== $dest->principal_type || $source->principal_id !== $dest->principal_id
                || $source->principal_reference !== $dest->principal_reference || $source->currency !== $sale->currency
                || $dest->currency !== $source->currency || $source->settlement_resource_id === $dest->settlement_resource_id
                || $source->connection_reference === $dest->connection_reference) {
                throw new RuntimeException('Incompatible revenue sweep positions.');
            }
            $amount = 0;
            $allocations = $expectedAmountMinor === null
                ? $sale->allocations()->where('destination_position_reference', $source->position_reference)
                : $sale->sweepableRevenueAllocations($source->position_reference);
            foreach ($allocations->get() as $line) {
                $op = TreasuryPositionOperation::where('operation_reference', $line->treasury_operation_reference)->sole();
                if ($line->status !== 'posted' || $line->disposition()->exists() || $line->currency !== $source->currency
                    || $op->status !== 'committed' || $op->operation_type !== TreasuryPositionOperationType::Allocation
                    || $op->external_reference !== $sale->reference || $op->sourcePosition?->position_reference !== $sale->commercial_clearing_position_reference
                    || $op->destination_position_id !== $source->id || $op->amount_minor !== $line->amount_minor || $op->currency !== $line->currency) {
                    throw new RuntimeException('The revenue allocation is ineligible.');
                }
                $amount += $line->amount_minor;
            }
            if ($expectedAmountMinor !== null && $amount !== $expectedAmountMinor) {
                throw new RuntimeException('Allocated revenue differs from the commissioned amount.');
            }
            if ($expectedAmountMinor !== null) {
                $route = $this->resolveAutomaticBankRoute($sale, $route, $source, $dest);
            }
            $reference = (string) Str::uuid();
            $request = new AccountTransferRequestData($source->provider, $reference, $reference, $route['source_account'], $route['customer'],
                $route['destination_account'], $amount, $sale->currency, $route['source_name'], $route['destination_name'], $route['bank_code']);
            $terms = ['request' => $request->toArray(), 'source' => $source->position_reference, 'held' => $route['held_position'],
                'destination' => $dest->position_reference, 'source_inventory' => $source->settlementResource->inventories()->sole()->inventory_reference,
                'destination_inventory' => $dest->settlementResource->inventories()->sole()->inventory_reference, 'fee_policy' => 'separately_invoiced', 'automatic' => $expectedAmountMinor !== null];
            $sweep = RevenueSweep::create(['commercial_sale_id' => $sale->id, 'reference' => $reference, 'terms' => $terms, 'status' => 'held']);
            $this->positions->holdRevenueSweep($this->movement($sweep, 'hold', $terms['source'], $terms['held']));

            return $sweep;
        });
    }

    /** @internal Resolve bank details without reserving funds or calling the provider. */
    public function resolveAutomaticBankRoute(CommercialSale $sale, array $route, TreasuryPosition $source, TreasuryPosition $destination): array
    {
        $bankFields = ['customer', 'source_name', 'destination_name', 'bank_code'];
        if (count(array_filter($bankFields, fn (string $key): bool => is_string($route[$key] ?? null) && trim($route[$key]) !== '')) === count($bankFields)) {
            return $route;
        }

        if (! preg_match('/^pay-code-issued:voucher:([1-9][0-9]*)$/D', $sale->acceptance_event_reference, $match)) {
            throw new RuntimeException('The issued reserve for this revenue allocation is unavailable.');
        }

        $reserve = ReserveTransfer::query()->where('voucher_id', $match[1])->where('transfer_kind', 'issuance')
            ->where('provider', $source->provider)->where('currency', $sale->currency)->where('status', 'issued')
            ->where('source_treasury_connection', $source->connection_reference)
            ->where('reserve_treasury_connection', $destination->connection_reference)
            ->whereNotNull('provider_settled_at')->whereNotNull('treasury_posted_at')->whereNotNull('issued_at')->sole();
        app(DurableReserveTransfer::class)->assertFrozen($reserve);
        $issued = AccountTransferRequestData::from($reserve->request_ciphertext);
        foreach (['source_account' => $issued->sourceAccountNumber, 'destination_account' => $issued->destinationAccountNumber] as $key => $account) {
            if (str_replace('-', '', $account) !== str_replace('-', '', $route[$key])) {
                throw new RuntimeException('The issued reserve differs from the commissioned sweep route.');
            }
        }
        $details = ['customer' => $issued->sourceCustomerId, 'source_name' => $issued->sourceName,
            'destination_name' => $issued->destinationName, 'bank_code' => $issued->destinationBankCode];
        foreach ($details as $key => $value) {
            if (isset($route[$key]) && $route[$key] !== $value) {
                throw new RuntimeException('The commissioned bank details conflict with the issued reserve.');
            }
        }

        return [...$route, ...$details];
    }

    public function advance(RevenueSweep $sweep, IdempotentAccountTransferProvider $provider): RevenueSweep
    {
        $sweep->refresh();
        if ($sweep->status === 'posted' || $sweep->status === 'review_required') {
            return $sweep;
        }
        $request = AccountTransferRequestData::from($sweep->terms['request']);
        if (($sweep->terms['automatic'] ?? false) && $provider !== app('emi.account-transfer.two-ledger.netbank')) {
            throw new RuntimeException('Automatic sweeps require verification against both bank ledgers.');
        }
        if ($provider->providerCode() !== $request->provider || DB::transactionLevel() > 0) {
            throw new RuntimeException('Sweep submission requires the commissioned provider outside a database transaction.');
        }
        if ($sweep->provider_transaction_id === null) {
            $claimed = RevenueSweep::whereKey($sweep->id)->where('status', 'held')->update(['status' => 'submitting']);
            if (! $claimed && (($sweep->terms['automatic'] ?? false) || $sweep->status !== 'submitting')) {
                return $sweep->refresh();
            }
            $result = $provider->submit($request);
            if (blank($result->providerTransactionId)) {
                if ($result->status === AccountTransferStatus::Rejected) {
                    RevenueSweep::whereKey($sweep->id)->whereNull('provider_transaction_id')->update(['status' => 'review_required']);
                }

                return $sweep->refresh();
            }
            $sweep = DB::transaction(function () use ($sweep, $result): RevenueSweep {
                $row = RevenueSweep::lockForUpdate()->findOrFail($sweep->id);
                if ($row->provider_transaction_id !== null && $row->provider_transaction_id !== $result->providerTransactionId) {
                    throw new RuntimeException('Conflicting bank identity for an idempotent sweep.');
                }
                if ($row->status === 'submitting') {
                    $row->update(['provider_transaction_id' => $result->providerTransactionId, 'status' => 'pending']);
                }

                return $row;
            });
        }
        if ($sweep->status !== 'pending') {
            return $sweep;
        }
        $result = $provider->checkStatus($sweep->provider_transaction_id);
        if (in_array($result->status, [AccountTransferStatus::Pending, AccountTransferStatus::Uncertain], true)) {
            return $sweep;
        }

        return DB::transaction(function () use ($sweep, $request, $result): RevenueSweep {
            $row = RevenueSweep::lockForUpdate()->findOrFail($sweep->id);
            if ($row->status !== 'pending') {
                return $row;
            }
            $e = $result->evidence;
            if ($result->status !== AccountTransferStatus::Settled || $result->providerTransactionId !== $row->provider_transaction_id
                || ! $e || $e->reference !== $request->reference || $e->sourceAccountNumber !== $request->sourceAccountNumber
                || $e->destinationAccountNumber !== $request->destinationAccountNumber || $e->sourceCustomerId !== $request->sourceCustomerId
                || $e->currency !== $request->currency || $e->amountMinor !== $request->amountMinor || $e->feeMinor !== 0 || $e->rail !== 'DIRECT') {
                $row->update(['status' => 'review_required']);

                return $row;
            }
            $terms = $row->terms;
            $key = $row->reference.':inventory';
            $this->inventories->reclassify(new TreasuryInventoryReclassificationData($key, $terms['source_inventory'], $terms['destination_inventory'],
                $request->amountMinor, $request->currency, 'requested', $key, externalReference: $row->reference));
            $this->positions->settleRevenueSweep($this->movement($row, 'settle', $terms['held'], $terms['destination']));
            $row->update(['status' => 'posted']);

            return $row;
        });
    }

    private function movement(RevenueSweep $row, string $operation, string $source, string $destination): TreasuryPositionReservationData
    {
        $key = $row->reference.':'.$operation;
        $request = AccountTransferRequestData::from($row->terms['request']);

        return new TreasuryPositionReservationData($key, $source, $destination, $request->amountMinor, $request->currency, $key, $row->reference);
    }
}
