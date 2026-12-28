<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use Bavix\Wallet\Models\Wallet;
use DomainException;
use Illuminate\Support\Facades\DB;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryInventoryOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryAdjustmentData;
use LBHurtado\Wallet\Treasury\Data\TreasuryInventoryRecognitionData;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionOperationType;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;

final readonly class TreasuryFreshStartFixturePostings
{
    public function __construct(private TreasuryInventoryOperationContract $inventory) {}

    public function isFixtureDatabase(): bool
    {
        $database = DB::connection();

        return app()->environment('testing') && $database->getDriverName() === 'sqlite'
            && $database->getDatabaseName() === ':memory:';
    }

    public function post(array $accounts, array $postings, string $audit, string $evidence): void
    {
        if (! $this->isFixtureDatabase() || DB::transactionLevel() === 0) {
            throw new DomainException('Opening entries require an isolated fixture transaction.');
        }

        foreach ($postings as $posting) {
            $position = TreasuryPosition::query()->where('position_reference', $posting['position'])->lockForUpdate()->firstOrFail();
            $wallet = Wallet::query()->lockForUpdate()->findOrFail($position->internal_ledger_id);
            if ((int) $wallet->balance !== $posting['opening_minor']) {
                throw new DomainException('A Treasury position changed after validation.');
            }
            $credit = $posting['delta_minor'] > 0;
            $amount = abs($posting['delta_minor']);
            $reference = 'fresh-start-position:'.hash('sha256', $audit.':'.$posting['position']);
            $metadata = ['manifest_hash' => $audit, 'evidence' => $evidence, 'disposition' => $posting['disposition']];
            $transaction = $credit ? $wallet->deposit($amount, $metadata, true) : $wallet->withdraw($amount, $metadata, true);
            TreasuryPositionOperation::query()->create([
                'operation_reference' => $reference,
                'idempotency_key' => $reference,
                'request_hash' => hash('sha256', json_encode($posting, JSON_THROW_ON_ERROR)),
                'operation_type' => $credit ? TreasuryPositionOperationType::Recognition : TreasuryPositionOperationType::Derecognition,
                'amount_minor' => $amount,
                'currency' => 'PHP',
                'external_reference' => $evidence,
                'status' => 'committed',
                'metadata' => $metadata,
                ...($credit ? [
                    'destination_position_id' => $position->id,
                    'destination_transaction_id' => $transaction->id,
                    'destination_transaction_uuid' => $transaction->uuid,
                ] : [
                    'source_position_id' => $position->id,
                    'source_transaction_id' => $transaction->id,
                    'source_transaction_uuid' => $transaction->uuid,
                ]),
            ]);
        }

        foreach ($accounts as $account) {
            $delta = -$account['current_gap_minor'];
            $reference = 'fresh-start-inventory:'.hash('sha256', $audit.':'.$account['account']);
            $metadata = ['manifest_hash' => $audit, 'source' => 'opening_bank_checkpoint'];
            if ($delta < 0) {
                $this->inventory->adjust(new TreasuryInventoryAdjustmentData(
                    $reference, $account['inventory_reference'], $delta, 'PHP', 'requested', $reference,
                    externalReference: $evidence, metadata: $metadata,
                ));
            } elseif ($delta > 0) {
                $this->inventory->recognize(new TreasuryInventoryRecognitionData(
                    $reference, $account['inventory_reference'], $account['resource'], $delta, 'PHP',
                    'requested', $reference, externalReference: $evidence, metadata: $metadata,
                ));
            }
        }
    }
}
