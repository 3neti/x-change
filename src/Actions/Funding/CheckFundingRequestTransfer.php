<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\Funding;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LBHurtado\EmiCore\Actions\Funding\RecordProviderFundingObservation;
use LBHurtado\EmiCore\Contracts\ProviderFundingHistoryRequestFactory;
use LBHurtado\EmiCore\Data\Funding\ProviderFundingHistoryRequestData;
use LBHurtado\EmiCore\Exceptions\ProviderFundingNotObserved;
use LBHurtado\EmiCore\Exceptions\ProviderFundingVerificationIndeterminate;
use LBHurtado\EmiCore\Models\ProviderFundingObservation;
use LBHurtado\Voucher\Enums\VoucherState;
use LBHurtado\XChange\Actions\Payment\CompleteVoucherCollection;
use LBHurtado\XChange\Data\Funding\FundingTransferCheckResultData;
use LBHurtado\XChange\Data\Payment\ConfirmedVoucherCollectionData;
use LBHurtado\XChange\Enums\FundingRequestStatus;
use LBHurtado\XChange\Enums\FundingRequestType;
use LBHurtado\XChange\Enums\FundingTransferAmountReservationStatus;
use LBHurtado\XChange\Enums\FundingTransferWindow;
use LBHurtado\XChange\Enums\TreasuryOperatorCapability;
use LBHurtado\XChange\Models\FundingRequest;
use LBHurtado\XChange\Models\FundingRequestTransferMatch;
use LBHurtado\XChange\Models\FundingTransferAmountReservation;
use LBHurtado\XChange\Models\VoucherCollection;
use LBHurtado\XChange\Services\Funding\FundingInstructionFailureDetails;
use LBHurtado\XChange\Services\Funding\FundingProviderAdapterRegistry;
use LBHurtado\XChange\Services\Funding\FundingProviderDiagnosticJournal;
use LBHurtado\XChange\Services\Funding\FundingRequestWorkflowPublisher;
use LBHurtado\XChange\Services\Funding\StandingFundingRecognitionPolicy;
use LBHurtado\XChange\Services\Payment\ProviderVerificationBudget;
use LBHurtado\XChange\Services\Treasury\TreasuryOperatorAuthority;
use RuntimeException;
use Throwable;

final readonly class CheckFundingRequestTransfer
{
    public function __construct(
        private FundingProviderAdapterRegistry $providers,
        private RecordProviderFundingObservation $recordObservation,
        private StandingFundingRecognitionPolicy $recognitionPolicy,
        private CompleteVoucherCollection $completeCollection,
        private FundingRequestWorkflowPublisher $workflow,
        private FundingProviderDiagnosticJournal $diagnosticJournal,
        private TreasuryOperatorAuthority $operatorAuthority,
    ) {}

    public function handle(FundingRequest $fundingRequest, bool $acquireProviderBudget = false): FundingTransferCheckResultData
    {
        return $this->withRequestLock($fundingRequest, fn () => $this->check($fundingRequest, $acquireProviderBudget));
    }

    private function withRequestLock(FundingRequest $fundingRequest, callable $callback): FundingTransferCheckResultData
    {
        $lock = Cache::lock(
            'x-change:funding-request:provider-check:'.$fundingRequest->getKey(),
            max(1, (int) config('x-change.funding.requests.bank_transfer.reconciliation_lock_seconds', 120)),
        );

        if (! $lock->get()) {
            return new FundingTransferCheckResultData(
                status: 'checking_in_progress',
                message: 'A NetBank check is already in progress.',
                credited: false,
            );
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    public function recoverLateNetbankTransfer(
        FundingRequest $fundingRequest,
        string $transactionId,
        CarbonImmutable $bankTime,
        string $operatorId,
        string $reason,
        bool $commit,
    ): FundingTransferCheckResultData {
        if (! ctype_digit($transactionId) || strlen($transactionId) > 32 || trim($reason) === '' || mb_strlen($reason) > 500) {
            throw new RuntimeException('A NetBank transaction ID and a concise audit reason are required.');
        }

        return $this->withRequestLock($fundingRequest, function () use ($fundingRequest, $transactionId, $bankTime, $operatorId, $reason, $commit) {
            $request = $fundingRequest->fresh(['transferMatch.providerFundingObservation', 'transferAmountReservation']);
            $operatorClass = config('x-change.onboarding.issuer_model') ?: config('auth.providers.users.model');
            $operator = is_string($operatorClass) && is_subclass_of($operatorClass, Model::class)
                ? $operatorClass::query()->find($operatorId)
                : null;
            if (! $operator instanceof Model || ! $operator instanceof Authenticatable
                || ! $this->operatorAuthority->allows($operator, TreasuryOperatorCapability::ExecuteReconciliation)
            ) {
                throw new RuntimeException('A Treasury operator authorized to execute reconciliations is required.');
            }
            $reservation = $request->transferAmountReservation;

            if ($request->funding_type !== FundingRequestType::BankTransfer || $reservation?->provider_code !== 'netbank') {
                throw new RuntimeException('A reserved NetBank Bank Transfer request is required.');
            }

            if ($request->transferMatch !== null) {
                if ($request->transferMatch->providerFundingObservation?->provider_transaction_id !== $transactionId) {
                    throw new RuntimeException('This request is already matched to another transfer.');
                }

                return new FundingTransferCheckResultData(
                    status: $request->status === FundingRequestStatus::Completed ? 'already_credited' : 'already_matched',
                    message: 'This NetBank transaction is already linked to this request.',
                    credited: false,
                    providerTransactionId: $transactionId,
                );
            }

            $skew = max(0, (int) config('x-change.funding.requests.bank_transfer.clock_skew_seconds', 120));
            $deadline = $reservation->expires_at->utc()->addSeconds($skew);
            if (! in_array($request->status, [FundingRequestStatus::Submitted, FundingRequestStatus::UnderReview], true)
                || ! in_array($reservation->status, [FundingTransferAmountReservationStatus::Reserved, FundingTransferAmountReservationStatus::Expired], true)
                || $bankTime->lessThanOrEqualTo($deadline)
                || $bankTime->greaterThan(now())
            ) {
                throw new RuntimeException('The request and bank timestamp are ineligible for late-transfer recovery.');
            }

            $adapter = $this->providers->for('netbank');
            if (! $adapter instanceof ProviderFundingHistoryRequestFactory) {
                throw new RuntimeException('NetBank account history is unavailable.');
            }

            $verification = $adapter->createFundingHistoryRequest(new ProviderFundingHistoryRequestData(
                provider: 'netbank',
                reference: 'funding-request:'.$request->reference,
                connectionReference: $reservation->connection_reference,
                expectedAmountMinor: $reservation->expected_amount_minor,
                currency: $request->currency,
                observedAfter: $bankTime->subMinute()->toDateTimeImmutable(),
                observedBefore: $bankTime->addMinute()->toDateTimeImmutable(),
            ));
            if ($verification === null || ! $this->matchesReservedDestination($request, (string) $verification->destination?->fingerprint)) {
                throw new RuntimeException('NetBank could not resolve the reserved destination.');
            }

            if (! app(ProviderVerificationBudget::class)->acquire('netbank')['allowed']) {
                throw new RuntimeException('NetBank verification budget is unavailable. Retry this recovery later.');
            }

            $evidence = $adapter->verifyFunding($verification);
            if ($evidence->provider !== 'netbank'
                || $evidence->providerTransactionId !== $transactionId
                || $evidence->netAmountMinor !== $reservation->expected_amount_minor
                || $evidence->currency !== $request->currency
                || strtolower($evidence->providerStatus) !== 'settled'
                || ($evidence->metadata['destination_verified'] ?? false) !== true
                || ! $this->matchesReservedAccount($reservation, $evidence->providerAccountReference)
                || $evidence->occurredAt === null
                || ! $bankTime->equalTo($evidence->occurredAt)
            ) {
                throw new RuntimeException('NetBank evidence does not match the supplied transaction and reserved destination.');
            }

            $transactionLock = Cache::lock('x-change:late-netbank-transfer:'.$transactionId, 120);
            if (! $transactionLock->get()) {
                throw new RuntimeException('Another recovery is already using this NetBank transaction.');
            }

            try {
                return DB::transaction(function () use ($request, $reservation, $evidence, $transactionId, $bankTime, $deadline, $skew, $operator, $reason, $commit) {
                    $locked = FundingRequest::query()->lockForUpdate()->findOrFail($request->getKey());
                    if ($locked->version !== $request->version) {
                        throw new RuntimeException('The Funding Request changed during verification. Reload it before retrying.');
                    }

                    $existing = ProviderFundingObservation::query()->where('provider_code', 'netbank')
                        ->where('provider_transaction_id', $transactionId)->exists();
                    $collected = VoucherCollection::query()->where('provider', 'netbank')
                        ->where('provider_transaction_id', $transactionId)->exists();
                    $competing = FundingTransferAmountReservation::query()
                        ->where('funding_request_id', '!=', $locked->getKey())
                        ->where('provider_code', 'netbank')
                        ->where('connection_reference', $reservation->connection_reference)
                        ->where('currency', $reservation->currency)
                        ->where('expected_amount_minor', $reservation->expected_amount_minor)
                        ->where('reserved_at', '<=', $bankTime->addSeconds($skew)->utc())
                        ->where('expires_at', '>=', $bankTime->subSeconds($skew)->utc())
                        ->exists();
                    if ($existing || $collected || $competing) {
                        throw new RuntimeException('NetBank evidence is already recorded or could belong to another request. Review is required.');
                    }

                    if (! $commit) {
                        return new FundingTransferCheckResultData(
                            status: 'preview_ready',
                            message: 'Exact settled late transfer verified. Commit credits this original request once.',
                            credited: false,
                            providerTransactionId: $transactionId,
                        );
                    }

                    $evidence->metadata = array_merge($evidence->metadata, [
                        'connection_reference' => $reservation->connection_reference,
                        'funding_request_reference' => $locked->reference,
                        'late_transfer_recovery' => true,
                    ]);
                    $observation = $this->recordObservation->handle($evidence);
                    $match = $this->reserveMatch(
                        $locked,
                        $observation,
                        $reservation->connection_reference,
                        FundingTransferWindow::Recent,
                        $bankTime->subMinute(),
                        $bankTime->addMinute(),
                    );
                    if ($match === null) {
                        throw new RuntimeException('The provider transfer could not be reserved exclusively for this request.');
                    }

                    return $this->creditAutomatically(
                        $locked,
                        $match,
                        $observation,
                        'netbank',
                        $reservation->connection_reference,
                        [
                            'operator_type' => $operator->getMorphClass(),
                            'operator_id' => (string) $operator->getKey(),
                            'reason' => trim($reason),
                            'bank_time' => $bankTime->toIso8601String(),
                            'original_match_deadline' => $deadline->toIso8601String(),
                        ],
                    );
                }, 3);
            } finally {
                $transactionLock->release();
            }
        });
    }

    private function check(FundingRequest $fundingRequest, bool $acquireProviderBudget): FundingTransferCheckResultData
    {
        $request = $fundingRequest->fresh([
            'voucher',
            'transferMatch.providerFundingObservation',
            'transferAmountReservation',
        ]);

        if ($request->funding_type !== FundingRequestType::BankTransfer) {
            throw new RuntimeException(
                'Only bank-transfer Funding Requests may be checked against provider evidence.',
            );
        }

        if ($request->status === FundingRequestStatus::Completed) {
            $collection = VoucherCollection::query()
                ->where('voucher_id', $request->voucher_id)
                ->where('execution_driver', 'x_change_provider_funding')
                ->first();

            return new FundingTransferCheckResultData(
                status: 'already_credited',
                message: 'This transfer was already credited exactly once.',
                credited: false,
                providerTransactionId: $collection?->provider_transaction_id,
            );
        }

        if (
            $request->status === FundingRequestStatus::PayCodeIssued
            && $request->transferMatch instanceof FundingRequestTransferMatch
            && $request->transferMatch->providerFundingObservation instanceof ProviderFundingObservation
        ) {
            return $this->creditAutomatically(
                $request,
                $request->transferMatch,
                $request->transferMatch->providerFundingObservation,
                $request->transferMatch->provider_code,
                $request->transferMatch->connection_reference,
            );
        }

        if (
            $request->status === FundingRequestStatus::AwaitingApproval
            && $request->transferMatch instanceof FundingRequestTransferMatch
        ) {
            return new FundingTransferCheckResultData(
                status: 'approval_required',
                message: 'Transfer found. Its age requires system approval before crediting.',
                credited: false,
                providerTransactionId: $request->transferMatch
                    ->providerFundingObservation
                    ?->provider_transaction_id,
            );
        }

        if (! in_array($request->status, [
            FundingRequestStatus::Submitted,
            FundingRequestStatus::UnderReview,
        ], true)) {
            throw new RuntimeException(
                'This Funding Request is not eligible for provider verification.',
            );
        }

        $provider = mb_strtolower((string) config(
            'x-change.funding.requests.bank_transfer.provider',
            'netbank',
        ));
        $connectionReference = (string) config(
            'x-change.funding.requests.bank_transfer.connection_reference',
            'netbank-primary',
        );
        $automaticCreditWindowMinutes = max(1, (int) config(
            'x-change.funding.requests.bank_transfer.automatic_credit_window_minutes',
            10,
        ));
        $clockSkewSeconds = max(0, (int) config(
            'x-change.funding.requests.bank_transfer.clock_skew_seconds',
            120,
        ));
        $now = CarbonImmutable::instance(now());
        $reservation = $request->transferAmountReservation;
        $provider = $reservation?->provider_code ?? $provider;
        $connectionReference = $reservation?->connection_reference ?? $connectionReference;
        $expectedAmountMinor = $reservation
            ?->expected_amount_minor ?? $request->requested_value_minor;
        $window = FundingTransferWindow::tryFrom((string) data_get(
            $request->metadata,
            'transfer_window',
            FundingTransferWindow::Recent->value,
        )) ?? FundingTransferWindow::Recent;
        $searchStartedAt = $reservation instanceof FundingTransferAmountReservation
            ? $this->reservationInstant($reservation, 'reserved_at')
                ->subSeconds($clockSkewSeconds)
            : $window->startsAt($now, $automaticCreditWindowMinutes);
        $searchEndedAt = $reservation instanceof FundingTransferAmountReservation
            ? $this->reservationInstant($reservation, 'expires_at')
                ->addSeconds($clockSkewSeconds)
            : $now->addSeconds($clockSkewSeconds);
        $databaseSearchStartedAt = $searchStartedAt->utc();
        $databaseSearchEndedAt = $searchEndedAt->utc();
        if ($acquireProviderBudget && ! app(ProviderVerificationBudget::class)->acquire($provider)['allowed']) {
            return new FundingTransferCheckResultData(
                status: 'provider_rate_limited',
                message: 'NetBank checks are busy. Try again shortly.',
                credited: false,
            );
        }

        $providerLookupFailure = $this->refreshProviderEvidence(
            request: $request,
            provider: $provider,
            connectionReference: $connectionReference,
            expectedAmountMinor: $expectedAmountMinor,
            observedAfter: $searchStartedAt,
            observedBefore: $searchEndedAt,
        );
        if ($providerLookupFailure !== null) {
            $failure = $providerLookupFailure;
            $this->diagnosticJournal->record(
                event: 'check_failed',
                requestReference: $request->reference,
                orderReference: data_get($request->metadata, 'funding_order_reference'),
                intentReference: data_get($request->metadata, 'funding_intent_reference'),
                diagnostics: $failure,
            );
        }
        $destinationAccount = $this->reservedAccountReference($reservation);
        $observations = ProviderFundingObservation::query()
            ->where('provider_code', $provider)
            ->where('net_amount_minor', $expectedAmountMinor)
            ->where('currency', $request->currency)
            ->when($destinationAccount !== null, fn ($query) => $query->where('provider_account_reference', $destinationAccount))
            ->whereBetween('occurred_at', [
                $databaseSearchStartedAt,
                $databaseSearchEndedAt,
            ])
            ->whereNotIn(
                'id',
                FundingRequestTransferMatch::query()
                    ->select('provider_funding_observation_id'),
            )
            ->whereNotIn(
                'provider_transaction_id',
                VoucherCollection::query()
                    ->where('provider', $provider)
                    ->whereNotNull('provider_transaction_id')
                    ->select('provider_transaction_id'),
            )
            ->latest('occurred_at')
            ->limit(20)
            ->get()
            ->filter(fn (ProviderFundingObservation $observation): bool => $this->recognitionPolicy
                ->accepts($observation))
            ->filter(fn (ProviderFundingObservation $observation): bool => data_get(
                $observation->metadata,
                'destination_verified',
            ) === true
                && data_get($observation->metadata, 'connection_reference')
                    === $connectionReference)
            ->values();

        if ($observations->count() !== 1) {
            $this->recordCheckEvent(
                $request,
                $observations->isEmpty()
                    ? 'provider_check_awaiting_evidence'
                    : 'provider_check_ambiguous',
                [
                    'provider' => $provider,
                    'connection_reference' => $connectionReference,
                    'match_count' => $observations->count(),
                    'transfer_window' => $window->value,
                    'search_started_at' => $searchStartedAt->toIso8601String(),
                    'search_ended_at' => $searchEndedAt->toIso8601String(),
                    'requested_amount_minor' => $request->requested_value_minor,
                    'matching_adjustment_minor' => $reservation
                        ?->matching_adjustment_minor,
                    'expected_amount_minor' => $expectedAmountMinor,
                    'sender_reference_used_as_authority' => false,
                    'provider_lookup_failure_type' => $providerLookupFailure['classification'] ?? null,
                    'balance_changed' => false,
                ],
            );
            $this->workflow->publish($request->refresh());

            return new FundingTransferCheckResultData(
                status: $observations->isEmpty()
                    ? 'awaiting_provider_evidence'
                    : 'review_required',
                message: $observations->isEmpty()
                    ? 'No exact receiver-side provider record is available yet.'
                    : 'More than one provider transfer matches. System review is required.',
                credited: false,
            );
        }

        $observation = $observations->sole();
        $match = $this->reserveMatch(
            $request,
            $observation,
            $connectionReference,
            $window,
            $searchStartedAt,
            $searchEndedAt,
        );

        if (! $match instanceof FundingRequestTransferMatch) {
            return new FundingTransferCheckResultData(
                status: 'review_required',
                message: 'This provider transfer is already reserved for another request.',
                credited: false,
            );
        }

        $occurredAt = $this->observationInstant($observation);
        $automatic = (string) config(
            'x-change.funding.requests.bank_transfer.verification_mode',
            'provider_verified_auto',
        ) === 'provider_verified_auto'
            && $occurredAt !== null
            && $occurredAt->greaterThanOrEqualTo(
                $reservation instanceof FundingTransferAmountReservation
                    ? $searchStartedAt
                    : $now->subMinutes($automaticCreditWindowMinutes),
            )
            && $occurredAt->lessThanOrEqualTo($searchEndedAt);

        if (! $automatic) {
            return $this->stageForApproval(
                $request,
                $match,
                $observation,
                $provider,
                $connectionReference,
                $automaticCreditWindowMinutes,
            );
        }

        return $this->creditAutomatically(
            $request,
            $match,
            $observation,
            $provider,
            $connectionReference,
        );
    }

    private function refreshProviderEvidence(
        FundingRequest $request,
        string $provider,
        string $connectionReference,
        int $expectedAmountMinor,
        CarbonImmutable $observedAfter,
        CarbonImmutable $observedBefore,
    ): ?array {
        if (! (bool) config(
            'x-change.funding.requests.bank_transfer.provider_history_enabled',
            true,
        )) {
            return null;
        }

        try {
            $adapter = $this->providers->for($provider);
            if (! $adapter instanceof ProviderFundingHistoryRequestFactory) {
                return [
                    'operation' => 'retrieve-vca-transactions',
                    'http_status' => null,
                    'classification' => 'invalid_response',
                    'retryable' => false,
                ];
            }
            $verification = $adapter->createFundingHistoryRequest(new ProviderFundingHistoryRequestData(
                provider: $provider,
                reference: 'funding-request:'.$request->reference,
                connectionReference: $connectionReference,
                expectedAmountMinor: $expectedAmountMinor,
                currency: $request->currency,
                observedAfter: $observedAfter->toDateTimeImmutable(),
                observedBefore: $observedBefore->toDateTimeImmutable(),
            ));
            if ($verification === null || ! $this->matchesReservedDestination($request, (string) $verification->destination?->fingerprint)) {
                return [
                    'operation' => 'retrieve-vca-transactions',
                    'http_status' => null,
                    'classification' => 'invalid_response',
                    'retryable' => false,
                ];
            }
            $observation = $adapter->verifyFunding($verification);
            $observation->metadata = array_merge(
                $observation->metadata,
                [
                    'connection_reference' => $connectionReference,
                    'funding_request_reference' => $request->reference,
                ],
            );
            $this->recordObservation->handle($observation);

            return null;
        } catch (ProviderFundingNotObserved) {
            return null;
        } catch (ProviderFundingVerificationIndeterminate $exception) {
            return [
                'operation' => 'retrieve-vca-transactions',
                'http_status' => null,
                'classification' => 'matching_failure',
                'retryable' => true,
            ];
        } catch (Throwable $exception) {
            $failure = FundingInstructionFailureDetails::from($exception);

            return $failure->safeDiagnostics();
        }
    }

    private function reservedAccountReference(?FundingTransferAmountReservation $reservation): ?string
    {
        $snapshot = data_get($reservation?->metadata, 'bank_destination');

        return $snapshot === null ? null : 'sha256:'.hash('sha256', decrypt($snapshot)['account_number']);
    }

    private function matchesReservedAccount(FundingTransferAmountReservation $reservation, ?string $actual): bool
    {
        $expected = $this->reservedAccountReference($reservation);

        return $expected === null || $expected === $actual;
    }

    private function matchesReservedDestination(FundingRequest $request, string $fingerprint): bool
    {
        $snapshot = data_get($request->transferAmountReservation?->metadata, 'bank_destination');

        return $snapshot === null || hash_equals(decrypt($snapshot)['fingerprint'], $fingerprint);
    }

    private function reserveMatch(
        FundingRequest $request,
        ProviderFundingObservation $observation,
        string $connectionReference,
        FundingTransferWindow $window,
        CarbonImmutable $searchStartedAt,
        CarbonImmutable $searchEndedAt,
    ): ?FundingRequestTransferMatch {
        try {
            return DB::transaction(
                fn (): FundingRequestTransferMatch => FundingRequestTransferMatch::query()
                    ->create([
                        'funding_request_id' => $request->getKey(),
                        'provider_funding_observation_id' => $observation->getKey(),
                        'provider_code' => $observation->provider_code,
                        'connection_reference' => $connectionReference,
                        'amount_minor' => $observation->net_amount_minor,
                        'currency' => $observation->currency,
                        'status' => 'matched',
                        'matched_at' => now(),
                        'metadata' => [
                            'transfer_window' => $window->value,
                            'search_started_at' => $searchStartedAt->toIso8601String(),
                            'search_ended_at' => $searchEndedAt->toIso8601String(),
                            'sender_reference_used_as_authority' => false,
                            'transfer_amount_reservation_id' => $request
                                ->transferAmountReservation?->getKey(),
                        ],
                    ]),
                3,
            );
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function stageForApproval(
        FundingRequest $request,
        FundingRequestTransferMatch $match,
        ProviderFundingObservation $observation,
        string $provider,
        string $connectionReference,
        int $automaticCreditWindowMinutes,
    ): FundingTransferCheckResultData {
        $prepared = DB::transaction(function () use (
            $request,
            $match,
            $observation,
            $provider,
            $connectionReference,
            $automaticCreditWindowMinutes,
        ): FundingRequest {
            $locked = FundingRequest::query()
                ->with(['voucher', 'transferAmountReservation'])
                ->lockForUpdate()
                ->findOrFail($request->getKey());
            $from = $locked->status;
            $metadata = is_array($locked->metadata) ? $locked->metadata : [];
            data_set($metadata, 'provider_transfer_match', [
                'id' => $match->getKey(),
                'provider_funding_observation_id' => $observation->getKey(),
                'automatic_credit_eligible' => false,
                'automatic_credit_window_minutes' => $automaticCreditWindowMinutes,
            ]);
            $locked->forceFill([
                'status' => FundingRequestStatus::AwaitingApproval,
                'approved_value_minor' => $locked->transferAmountReservation
                    ?->expected_amount_minor ?? $locked->requested_value_minor,
                'connection_reference' => $connectionReference,
                'evidence_reference' => $provider.':'.$observation->provider_transaction_id,
                'reviewed_by_type' => 'system',
                'reviewed_by_id' => 'provider-verification',
                'reviewed_at' => now(),
                'metadata' => $metadata,
                'version' => $locked->version + 1,
            ])->saveQuietly();
            $locked->voucher->forceFill([
                'state' => VoucherState::LOCKED,
            ])->saveQuietly();
            $match->forceFill([
                'status' => 'awaiting_approval',
            ])->saveQuietly();
            $this->markReservationMatched($locked->transferAmountReservation);
            $this->recordCheckEvent(
                $locked,
                'provider_transfer_matched_for_approval',
                [
                    'provider' => $provider,
                    'connection_reference' => $connectionReference,
                    'provider_funding_observation_id' => $observation->getKey(),
                    'automatic_credit_window_minutes' => $automaticCreditWindowMinutes,
                    'requested_amount_minor' => $locked->requested_value_minor,
                    'matching_adjustment_minor' => $locked
                        ->transferAmountReservation?->matching_adjustment_minor,
                    'expected_amount_minor' => $locked
                        ->transferAmountReservation?->expected_amount_minor
                        ?? $locked->requested_value_minor,
                    'balance_changed' => false,
                ],
                $from,
                FundingRequestStatus::AwaitingApproval,
            );
            $locked->notices()->create([
                'recipient_type' => $locked->requester_type,
                'recipient_id' => $locked->requester_id,
                'notice_type' => 'provider_transfer_approval_required',
                'title' => 'Transfer found',
                'message' => 'The transfer is reserved and awaiting system approval.',
                'action' => [
                    'type' => 'view_reviewed_funding_pay_code',
                    'funding_request_reference' => $locked->reference,
                ],
            ]);

            return $locked->refresh();
        }, 3);
        $this->workflow->publish($prepared);

        return new FundingTransferCheckResultData(
            status: 'approval_required',
            message: 'Transfer found. Its age requires system approval before crediting.',
            credited: false,
            providerTransactionId: $observation->provider_transaction_id,
        );
    }

    private function creditAutomatically(
        FundingRequest $request,
        FundingRequestTransferMatch $match,
        ProviderFundingObservation $observation,
        string $provider,
        string $connectionReference,
        ?array $lateRecovery = null,
    ): FundingTransferCheckResultData {
        $prepared = DB::transaction(function () use (
            $request,
            $match,
            $observation,
            $provider,
            $connectionReference,
            $lateRecovery,
        ): FundingRequest {
            $locked = FundingRequest::query()
                ->with(['voucher', 'transferAmountReservation'])
                ->lockForUpdate()
                ->findOrFail($request->getKey());
            $from = $locked->status;
            $locked->forceFill([
                'status' => FundingRequestStatus::PayCodeIssued,
                'approved_value_minor' => $locked->transferAmountReservation
                    ?->expected_amount_minor ?? $locked->requested_value_minor,
                'connection_reference' => $connectionReference,
                ...($lateRecovery === null ? [] : [
                    'reviewed_by_type' => $lateRecovery['operator_type'],
                    'reviewed_by_id' => $lateRecovery['operator_id'],
                    'evidence_reference' => $provider.':'.$observation->provider_transaction_id,
                ]),
                'reviewed_at' => now(),
                'approved_at' => now(),
                'version' => $locked->version + 1,
            ])->saveQuietly();
            $locked->voucher->forceFill([
                'state' => VoucherState::ACTIVE,
            ])->saveQuietly();
            $this->markReservationMatched($locked->transferAmountReservation);
            $this->recordCheckEvent(
                $locked,
                $lateRecovery === null ? 'provider_transfer_verified' : 'late_provider_transfer_verified',
                [
                    'provider' => $provider,
                    'connection_reference' => $connectionReference,
                    'provider_funding_observation_id' => $observation->getKey(),
                    'transfer_match_id' => $match->getKey(),
                    'automatic_credit_eligible' => $lateRecovery === null,
                    ...($lateRecovery === null ? [] : ['late_transfer_recovery' => $lateRecovery]),
                    'requested_amount_minor' => $locked->requested_value_minor,
                    'matching_adjustment_minor' => $locked
                        ->transferAmountReservation?->matching_adjustment_minor,
                    'expected_amount_minor' => $locked
                        ->transferAmountReservation?->expected_amount_minor
                        ?? $locked->requested_value_minor,
                    'balance_changed' => false,
                ],
                $from,
                FundingRequestStatus::PayCodeIssued,
            );

            return $locked->refresh('voucher');
        }, 3);

        $this->completeCollection->handle(
            $prepared->voucher,
            new ConfirmedVoucherCollectionData(
                amountMinor: (int) $prepared->approved_value_minor,
                currency: $prepared->currency,
                executionDriver: 'x_change_provider_funding',
                authority: 'provider_transaction_history',
                authorityReference: $provider.':'.$observation->provider_transaction_id,
                idempotencyKey: 'provider-funding-request:'.$prepared->reference,
                provider: $provider,
                providerReference: $observation->provider_operation_id,
                providerTransactionId: $observation->provider_transaction_id,
                metadata: [
                    'provider_funding_observation_id' => $observation->getKey(),
                    'funding_request_reference' => $prepared->reference,
                    'transfer_match_id' => $match->getKey(),
                    'requested_amount_minor' => $prepared->requested_value_minor,
                    'matching_adjustment_minor' => $prepared
                        ->transferAmountReservation?->matching_adjustment_minor,
                    'expected_amount_minor' => $prepared->approved_value_minor,
                    'funding_treasury_connection_reference' => $connectionReference,
                ],
            ),
        );
        $completed = DB::transaction(function () use (
            $prepared,
            $match,
        ): FundingRequest {
            $locked = FundingRequest::query()
                ->with('transferAmountReservation')
                ->lockForUpdate()
                ->findOrFail($prepared->getKey());

            if ($locked->status !== FundingRequestStatus::Completed) {
                $from = $locked->status;
                $locked->forceFill([
                    'status' => FundingRequestStatus::Completed,
                    'completed_at' => now(),
                    'version' => $locked->version + 1,
                ])->saveQuietly();
                $match->forceFill([
                    'status' => 'credited',
                    'credited_at' => now(),
                ])->saveQuietly();
                $this->markReservationCredited(
                    $locked->transferAmountReservation,
                );
                $this->recordCheckEvent(
                    $locked,
                    'provider_transfer_credited',
                    [
                        'transfer_match_id' => $match->getKey(),
                        'requested_amount_minor' => $locked->requested_value_minor,
                        'matching_adjustment_minor' => $locked
                            ->transferAmountReservation?->matching_adjustment_minor,
                        'credited_amount_minor' => $locked->approved_value_minor,
                        'balance_changed' => true,
                    ],
                    $from,
                    FundingRequestStatus::Completed,
                );
            }

            return $locked->refresh();
        }, 3);
        $this->workflow->publish($completed);

        return new FundingTransferCheckResultData(
            status: 'credited',
            message: 'NetBank transfer verified and credited exactly once.',
            credited: true,
            providerTransactionId: $observation->provider_transaction_id,
        );
    }

    private function markReservationMatched(
        ?FundingTransferAmountReservation $reservation,
    ): void {
        if (! $reservation instanceof FundingTransferAmountReservation) {
            return;
        }

        $reservation->forceFill([
            'status' => FundingTransferAmountReservationStatus::Matched,
            'matched_at' => $reservation->matched_at ?? now(),
        ])->saveQuietly();
    }

    private function markReservationCredited(
        ?FundingTransferAmountReservation $reservation,
    ): void {
        if (! $reservation instanceof FundingTransferAmountReservation) {
            return;
        }

        $reuseDelaySeconds = max(0, (int) config(
            'x-change.funding.requests.bank_transfer.reserved_amounts.reuse_delay_seconds',
            3600,
        ));
        $reservation->forceFill([
            'status' => FundingTransferAmountReservationStatus::Credited,
            'credited_at' => $reservation->credited_at ?? now(),
            'reusable_after' => now()->addSeconds($reuseDelaySeconds),
        ])->saveQuietly();
    }

    private function reservationInstant(
        FundingTransferAmountReservation $reservation,
        string $attribute,
    ): CarbonImmutable {
        return CarbonImmutable::parse(
            (string) $reservation->getRawOriginal($attribute),
            (string) config('app.timezone', 'UTC'),
        );
    }

    private function observationInstant(
        ProviderFundingObservation $observation,
    ): ?CarbonImmutable {
        $occurredAt = $observation->getRawOriginal('occurred_at');

        if (! is_string($occurredAt) || trim($occurredAt) === '') {
            return null;
        }

        return CarbonImmutable::parse($occurredAt, 'UTC');
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordCheckEvent(
        FundingRequest $request,
        string $eventType,
        array $metadata,
        ?FundingRequestStatus $from = null,
        ?FundingRequestStatus $to = null,
    ): void {
        $request->events()->create([
            'sequence' => ((int) $request->events()->max('sequence')) + 1,
            'event_type' => $eventType,
            'from_status' => $from ?? $request->status,
            'to_status' => $to ?? $request->status,
            'actor_type' => 'system',
            'actor_id' => 'provider-verification',
            'metadata' => $metadata,
            'occurred_at' => now(),
        ]);
    }
}
