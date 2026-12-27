<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use DomainException;
use Illuminate\Support\Facades\DB;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionReleaseData;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Models\RevenueSweep;
use LBHurtado\XChange\Models\RevenueSweepRequest;
use LBHurtado\XChange\Services\Reserve\DurableReserveTransfer;
use LBHurtado\XChange\Services\Reserve\ReserveTransferJournal;

final readonly class TreasuryFreshStartApply
{
    public function __construct(
        private TreasuryFreshStartPreview $preview,
        private DurableReserveTransfer $transfers,
        private TreasuryPositionOperationContract $positions,
        private ReserveTransferJournal $journal,
    ) {}

    /** @return array<string, mixed> */
    public function run(array $manifest, string $returnReference, string $evidence, bool $execute): array
    {
        if ($execute && ! app()->environment('testing')) {
            throw new DomainException('Fresh-start execution is enabled only in the test environment.');
        }
        if (! preg_match('/\A[A-Za-z0-9._:-]{1,120}\z/', $evidence)) {
            throw new DomainException('Supply the reference to the approval and no-submission evidence.');
        }

        return DB::transaction(function () use ($manifest, $returnReference, $evidence, $execute): array {
            $return = ReserveTransfer::query()->where('reference', $returnReference)->lockForUpdate()->firstOrFail();
            $origin = $return->originReserveTransfer()->firstOrFail();
            $voucher = Voucher::query()->findOrFail($origin->voucher_id);
            $fee = RevenueSweepRequest::query()
                ->whereIn('commercial_sale_id', DB::table('x_change_commercial_sales')->select('id')
                    ->where('acceptance_event_reference', 'pay-code-issued:voucher:'.$voucher->id))
                ->lockForUpdate()->firstOrFail();

            if ($voucher->code !== 'GQCC' || $return->transfer_kind !== 'return'
                || $return->amount_minor !== 1700 || $return->currency !== 'PHP' || $return->fee_minor !== 0
                || $return->submitted_at !== null || $return->provider_transaction_id !== null
                || $return->provider_settled_at !== null || $return->treasury_posted_at !== null
                || $fee->amount_minor !== 950 || $fee->submission_day !== null
                || RevenueSweep::query()->where('commercial_sale_id', $fee->commercial_sale_id)->exists()) {
                throw new DomainException('GQCC does not match the frozen unsubmitted return and unswept fee.');
            }

            $this->transfers->assertFrozen($return);
            $this->transfers->assertHold($return);
            $hold = TreasuryPositionOperation::query()->with('destinationPosition')
                ->where('operation_reference', $return->hold_operation_reference)->firstOrFail();
            $report = $this->preview->validate($manifest);
            $accounts = collect($report['accounts'])->keyBy('role');
            $shared = $accounts['shared'];
            $dedicated = $accounts['dedicated'];
            $plan = collect($manifest['accounts'])->keyBy('role');
            if ($shared['account'] !== '113-001-00001-9' || $dedicated['account'] !== '113-001-00006-8'
                || $plan['shared']['connection'] !== $return->source_treasury_connection
                || $plan['dedicated']['connection'] !== $return->reserve_treasury_connection) {
                throw new DomainException('The cutover accounts must match the frozen GQCC return.');
            }

            $source = $hold->destinationPosition->position_reference;
            $destination = collect($shared['positions'])->first(fn (array $row): bool => $row['purpose'] === 'client_funds'
                && $row['principal'] === $plan['shared']['residual_holder'])['position'];
            $reference = 'fresh-start-return:'.hash('sha256', $return->reference);
            $audit = hash('sha256', json_encode([$manifest, $returnReference, $evidence], JSON_THROW_ON_ERROR));
            $reason = 'fresh_start_waived:'.$audit;
            $receipt = TreasuryPositionOperation::query()->with('destinationPosition')
                ->where('operation_reference', $reference)->first();
            $replay = $receipt !== null;
            if ($replay ? ($return->status !== 'released' || $fee->status !== 'closed_without_sweep'
                || $fee->reason !== $reason || $receipt->destinationPosition?->position_reference !== $destination)
                : ($return->status !== 'held' || $fee->status !== 'review_required')) {
                throw new DomainException('GQCC state does not match this cutover or its original receipt.');
            }

            $expected = $replay ? [] : [$source => -1700, $destination => 1700];
            $changes = collect($report['accounts'])->flatMap(fn (array $account): array => $account['positions'])
                ->filter(fn (array $row): bool => $row['change_minor'] !== 0)->pluck('change_minor', 'position')->all();
            ksort($expected);
            ksort($changes);
            $ready = $report['bank_reads_verified'] && $accounts->every('target_available') && $changes === $expected;
            $report['apply'] = $ready ? 'fixture_ready' : 'blocked';
            $report['gqcc'] = [
                'reference' => $reference,
                'evidence' => $evidence,
                'release_minor' => 1700,
                'source' => $source,
                'destination' => $destination,
                'fee_closed_without_posting_minor' => 950,
                'replayed' => $replay,
            ];

            if (! $execute || ! $ready) {
                return $report;
            }
            if (! $replay) {
                $this->positions->release(new TreasuryPositionReleaseData(
                    operationReference: $reference,
                    sourcePositionReference: $source,
                    destinationPositionReference: $destination,
                    amountMinor: 1700,
                    currency: 'PHP',
                    idempotencyKey: $reference,
                    externalReference: 'reserve-transfer:'.$return->reference,
                    metadata: ['manifest_hash' => $audit, 'evidence' => $evidence],
                ));
                $return->forceFill(['status' => 'released'])->save();
                $this->journal->recordHoldRelease($return, 'fresh_start_cancelled_before_submission');
                $fee->forceFill(['status' => 'closed_without_sweep', 'reason' => $reason, 'next_check_at' => null])->save();
            }
            $report['apply'] = $replay ? 'replayed' : 'applied';

            return $report;
        }, attempts: 3);
    }
}
