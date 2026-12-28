<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionReleaseData;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;
use LBHurtado\XChange\Contracts\TreasuryFreshStartFixtureWriter;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Models\RevenueSweep;
use LBHurtado\XChange\Models\RevenueSweepRequest;
use LBHurtado\XChange\Services\Reserve\DurableReserveTransfer;
use LBHurtado\XChange\Services\Reserve\ReserveTransferJournal;
use LBHurtado\XChange\Services\VoucherLifecycleService;

final readonly class TreasuryFreshStartApply
{
    public function __construct(
        private TreasuryFreshStartPreview $preview,
        private DurableReserveTransfer $transfers,
        private TreasuryPositionOperationContract $positions,
        private ReserveTransferJournal $journal,
    ) {}

    /** @return array<string, mixed> */
    public function run(array $manifest, string $returnReference, string $evidence, bool $execute, ?string $feeEvidence = null, bool $retireOnly = false): array
    {
        if ($execute && (! $this->isFixtureDatabase() || ! app()->bound(TreasuryFreshStartFixtureWriter::class))) {
            throw new DomainException('Fresh-start execution is enabled only against the in-memory fixture database.');
        }
        if ($retireOnly && ($execute || ! preg_match('/\A[A-Za-z0-9._:-]{1,120}\z/', $feeEvidence ?? ''))) {
            throw new DomainException('GQCC-only retirement requires dated fee evidence and its own execution option.');
        }
        if (! preg_match('/\A[A-Za-z0-9._:-]{1,120}\z/', $evidence)) {
            throw new DomainException('Supply the reference to the approval and no-submission evidence.');
        }

        return DB::transaction(function () use ($manifest, $returnReference, $evidence, $execute, $feeEvidence, $retireOnly): array {
            $return = ReserveTransfer::query()->where('reference', $returnReference)->lockForUpdate()->firstOrFail();
            $origin = $return->originReserveTransfer()->firstOrFail();
            $voucher = Voucher::query()->lockForUpdate()->findOrFail($origin->voucher_id);
            $fee = RevenueSweepRequest::query()
                ->whereIn('commercial_sale_id', DB::table('x_change_commercial_sales')->select('id')
                    ->where('acceptance_event_reference', 'pay-code-issued:voucher:'.$voucher->id))
                ->lockForUpdate()->firstOrFail();

            if ($voucher->code !== 'GQCC' || $return->transfer_kind !== 'return'
                || $return->amount_minor !== 1700 || $return->currency !== 'PHP' || $return->fee_minor !== 0
                || $return->submitted_at !== null || $return->provider_transaction_id !== null
                || $return->provider_settled_at !== null || $return->treasury_posted_at !== null
                || $fee->amount_minor !== 950
                || RevenueSweep::query()->where('commercial_sale_id', $fee->commercial_sale_id)->exists()) {
                throw new DomainException('GQCC does not match the frozen unsubmitted return and unswept fee.');
            }

            if (($fee->submission_day !== null || $feeEvidence !== null)
                && ! preg_match('/\A[A-Za-z0-9._:-]{1,120}\z/', $feeEvidence ?? '')) {
                throw new DomainException('A dated GQCC fee attempt requires evidence that it stopped before bank submission.');
            }

            $terminalReason = $return->terminal_reason;
            if (! in_array($terminalReason, ['expired', 'cancelled'], true)
                || data_get($voucher->metadata, 'treasury.terminal_release.terminal_reason') !== $terminalReason) {
                throw new DomainException('GQCC must have a matching terminal reserve release before retirement.');
            }

            $this->transfers->assertFrozen($return);
            $this->transfers->assertHold($return);
            $hold = TreasuryPositionOperation::query()->with('destinationPosition')
                ->where('operation_reference', $return->hold_operation_reference)->firstOrFail();
            $approved = $manifest['opening_entries'] ?? null;
            if ($retireOnly && $approved !== null) {
                throw new DomainException('Use the opening-balance manifest without posting directives for GQCC-only retirement.');
            }
            $approvedRules = [
                'entries' => 'required|array:bank,positions',
                'entries.bank' => 'required|array:shared,dedicated',
                'entries.bank.shared' => 'required|integer|min:0',
                'entries.bank.dedicated' => 'required|integer|min:0',
                'entries.positions' => 'present|array|list',
                'entries.positions.*' => 'required|array:position,opening_minor,closing_minor,disposition',
                'entries.positions.*.position' => 'required|string|distinct:strict',
                'entries.positions.*.opening_minor' => 'required|integer|min:0',
                'entries.positions.*.closing_minor' => 'required|integer|min:0',
                'entries.positions.*.disposition' => 'required|string|max:191',
            ];
            if ($approved !== null && Validator::make(['entries' => $approved], $approvedRules)->fails()) {
                throw new DomainException('Invalid opening entries. Specify bank checkpoints and each position’s opening, closing, and disposition.');
            }
            $report = $this->preview->validate(array_diff_key($manifest, ['opening_entries' => true]));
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
            if ($retireOnly && ! $this->isFixtureDatabase()) {
                $this->assertPayoutRetirementScope($return, $voucher, $fee, $hold, $destination);
            }
            $reference = 'fresh-start-return:'.hash('sha256', $return->reference);
            $auditInputs = [array_diff_key($manifest, ['opening_entries' => true]), $returnReference, $evidence];
            if ($feeEvidence !== null) {
                $auditInputs[] = ['fee_submission_day' => $fee->submission_day, 'fee_no_submission_evidence' => $feeEvidence];
            }
            $audit = hash('sha256', json_encode($auditInputs, JSON_THROW_ON_ERROR));
            $reason = 'fresh_start_waived:'.$audit;
            $receipt = TreasuryPositionOperation::query()->with('destinationPosition')
                ->where('operation_reference', $reference)->first();
            $replay = $receipt !== null;
            if ($replay ? ($return->status !== 'released' || $fee->status !== 'closed_without_sweep'
                || $fee->reason !== $reason || $receipt->destinationPosition?->position_reference !== $destination
                || $voucher->state?->value !== $terminalReason || $voucher->closed_at === null)
                : ($return->status !== 'held' || $fee->status !== 'review_required')) {
                throw new DomainException('GQCC state does not match this cutover or its original receipt.');
            }

            $gqcc = $replay ? [] : [$source => -1700, $destination => 1700];
            $approvedRows = array_column($approved['positions'] ?? [], null, 'position');
            $postings = [];
            $ready = $report['bank_reads_verified'] && $accounts->every('target_available');
            foreach ($report['accounts'] as $account) {
                if ($approved !== null && $account['bank_available_minor'] !== $approved['bank'][$account['role']]) {
                    $ready = false;
                }
                foreach ($account['positions'] as $row) {
                    $position = $row['position'];
                    $opening = $row['amount_minor'] + ($gqcc[$position] ?? 0);
                    $closing = $row['target_minor'];
                    if ($closing === null || $opening === $closing) {
                        continue;
                    }
                    $entry = $approvedRows[$position] ?? [];
                    $ready = $ready && $opening >= 0
                        && $opening === ($entry['opening_minor'] ?? null)
                        && $closing === ($entry['closing_minor'] ?? null);
                    $postings[] = [
                        'account' => $account['account'],
                        'position' => $position,
                        'opening_minor' => $opening,
                        'closing_minor' => $closing,
                        'delta_minor' => $closing - $opening,
                        'disposition' => $entry['disposition'] ?? null,
                    ];
                    unset($approvedRows[$position]);
                }
            }
            $fullReplay = $replay && $postings === [];
            $ready = $ready && ($fullReplay || $approvedRows === []);
            if ($retireOnly) {
                $ready = $shared['ledger_matches_inventory'];
            }
            $report['apply'] = $ready ? 'fixture_ready' : 'blocked';
            $report['position_postings_after_gqcc'] = $postings;
            $report['inventory_postings'] = $accounts->map(fn (array $account): ?int => $account['current_gap_minor'] === null
                ? null : -$account['current_gap_minor'])->all();
            $report['gqcc'] = [
                'reference' => $reference,
                'evidence' => $evidence,
                'release_minor' => 1700,
                'source' => $source,
                'destination' => $destination,
                'fee_closed_without_posting_minor' => 950,
                'fee_submission_day' => $fee->submission_day,
                'fee_no_submission_evidence' => $feeEvidence,
                'voucher_terminal_state' => $terminalReason,
                'replayed' => $replay,
            ];

            if ((! $execute && ! $retireOnly) || ! $ready) {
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
                    metadata: [
                        'manifest_hash' => $audit,
                        'evidence' => $evidence,
                        'fee_submission_day' => $fee->submission_day,
                        'fee_no_submission_evidence' => $feeEvidence,
                    ],
                ));
                $return->forceFill(['status' => 'released'])->save();
                $this->journal->recordHoldRelease($return, 'fresh_start_cancelled_before_submission');
                $lifecycle = app(VoucherLifecycleService::class);
                $payload = ['reason' => 'Audited GQCC fresh-start retirement'];
                if ($terminalReason === 'expired') {
                    $lifecycle->expire($voucher->code, $payload);
                } else {
                    $lifecycle->cancel($voucher->code, $payload);
                }
                $fee->forceFill(['status' => 'closed_without_sweep', 'reason' => $reason, 'next_check_at' => null])->save();
            }
            if ($retireOnly) {
                $report['apply'] = $replay ? 'replayed' : 'gqcc_retired';

                return $report;
            }
            if (! $fullReplay) {
                $openingAudit = hash('sha256', json_encode([$audit, $approved], JSON_THROW_ON_ERROR));
                app(TreasuryFreshStartFixtureWriter::class)->post($report['accounts'], $postings, $openingAudit, $evidence);
            }
            $report['apply'] = $fullReplay ? 'replayed' : 'applied';

            return $report;
        }, attempts: 3);
    }

    private function isFixtureDatabase(): bool
    {
        $database = DB::connection();

        return app()->environment('testing') && $database->getDriverName() === 'sqlite'
            && $database->getDatabaseName() === ':memory:';
    }

    private function assertPayoutRetirementScope(
        ReserveTransfer $return,
        Voucher $voucher,
        RevenueSweepRequest $fee,
        TreasuryPositionOperation $hold,
        string $destination,
    ): void {
        $target = $hold->destinationPosition->newQuery()->where('position_reference', $destination)->firstOrFail();
        if ($return->id !== 26 || $voucher->id !== 295 || $fee->id !== 2 || $fee->commercial_sale_id !== 205
            || $fee->submission_day !== '2026-12-25' || $fee->checks !== 1 || $fee->next_check_at !== null
            || ($fee->status === 'review_required' && $fee->reason !== 'ErrorException')
            || $hold->id !== 123120 || $hold->destination_position_id !== 22
            || $target->id !== 27 || $target->connection_reference !== $return->source_treasury_connection) {
            throw new DomainException('GQCC-only retirement is restricted to the verified Payout records and destination.');
        }
    }
}
