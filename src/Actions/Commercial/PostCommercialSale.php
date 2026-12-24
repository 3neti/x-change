<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\Commercial;

use Illuminate\Support\Facades\DB;
use JsonException;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionAllocationData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionCommercialChargeData;
use LBHurtado\XChange\Data\Commercial\CommercialAllocationDispositionPlanData;
use LBHurtado\XChange\Exceptions\CommercialSaleConflict;
use LBHurtado\XChange\Models\CommercialAllocation;
use LBHurtado\XChange\Models\CommercialRecipientDesignation;
use LBHurtado\XChange\Models\CommercialSale;
use LBHurtado\XChange\Services\Commercial\AutomaticRevenueSweep;
use LBHurtado\XChange\Services\Commercial\CommercialAccountingJournal;
use LBHurtado\XChange\Services\Commercial\CommercialBillableEventRecorder;
use LBHurtado\XChange\Services\Commercial\CommercialPartnerAttributionResolver;
use LBHurtado\XChange\Services\Commercial\CommercialRecipientDesignationAuthorityVerifier;
use LBHurtado\XCommerce\Data\CommercialAllocationLineData;
use LBHurtado\XCommerce\Data\CommercialSaleSnapshotData;
use LBHurtado\XCommerce\Enums\CommercialAllocationDestinationKind;
use LBHurtado\XProvisioning\Enums\CommercialSettlementDisposition;

final readonly class PostCommercialSale
{
    public function __construct(
        private TreasuryPositionOperationContract $positionOperations,
        private CommercialAccountingJournal $journal,
        private CommercialPartnerAttributionResolver $partners,
        private CommercialBillableEventRecorder $billableEvents,
        private ApplyCommercialAllocationDisposition $dispositions,
        private CommercialRecipientDesignationAuthorityVerifier $designationAuthority,
    ) {}

    /**
     * @param  array<string, string>  $destinationPositionReferences
     * @param  array<string, CommercialAllocationDispositionPlanData>  $dispositionPlans
     *
     * @throws JsonException
     */
    public function execute(
        CommercialSaleSnapshotData $snapshot,
        string $sourceClientFundsPositionReference,
        string $commercialClearingPositionReference,
        array $destinationPositionReferences,
        array $dispositionPlans = [],
        bool $deferCharge = false,
    ): CommercialSale {
        $this->assertDispositionPlans($snapshot, $dispositionPlans);
        $snapshotArray = $snapshot->toArray();
        $partnerAttributions = $this->partners->forSnapshot($snapshot);
        $snapshotArray['partner_governance'] = $partnerAttributions;
        $dispositionEvidence = collect($dispositionPlans)
            ->mapWithKeys(static fn (CommercialAllocationDispositionPlanData $plan): array => [
                $plan->policyRuleReference => $plan->evidence(),
            ])
            ->sortKeys()
            ->all();
        $snapshotArray['recipient_designation_governance'] = $dispositionEvidence;
        if ($deferCharge) {
            $snapshotArray['collection_disposition_plans'] = collect($dispositionPlans)
                ->map(static fn (CommercialAllocationDispositionPlanData $plan): array => [
                    ...get_object_vars($plan),
                    'disposition' => $plan->disposition->value,
                ])->all();
        }
        $snapshotHash = hash(
            'sha256',
            json_encode($snapshotArray, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );

        return DB::transaction(function () use (
            $deferCharge,
            $commercialClearingPositionReference,
            $destinationPositionReferences,
            $dispositionPlans,
            $dispositionEvidence,
            $snapshot,
            $snapshotArray,
            $snapshotHash,
            $partnerAttributions,
            $sourceClientFundsPositionReference,
        ): CommercialSale {
            $sale = CommercialSale::query()
                ->where('reference', $snapshot->reference)
                ->orWhere('acceptance_event_reference', $snapshot->acceptanceEventReference)
                ->lockForUpdate()
                ->first();

            if ($sale !== null) {
                $this->assertReplayMatches($sale, $snapshotHash);
                $this->assertPositionsMatch(
                    $sale,
                    $sourceClientFundsPositionReference,
                    $commercialClearingPositionReference,
                );

                if ($sale->status === 'posted') {
                    return $sale->load(['allocations', 'billableEvents']);
                }
            } else {
                $sale = CommercialSale::query()->create([
                    'reference' => $snapshot->reference,
                    'acceptance_event_reference' => $snapshot->acceptanceEventReference,
                    'source_commercial_event_reference' => $snapshot->quoteSnapshot->sourceCommercialEventReference,
                    'buyer_reference' => $snapshot->buyerReference,
                    'quote_reference' => $snapshot->quoteSnapshot->reference,
                    'catalog_reference' => $snapshot->quoteSnapshot->catalogSnapshot->reference,
                    'catalog_version' => $snapshot->quoteSnapshot->catalogSnapshot->version,
                    'waterfall_policy_reference' => $snapshot->quoteSnapshot->waterfallPolicySnapshot->reference,
                    'waterfall_policy_version' => $snapshot->quoteSnapshot->waterfallPolicySnapshot->version,
                    'attribution_reference' => $snapshot->quoteSnapshot->attributionSnapshot->reference,
                    'attribution_version' => $snapshot->quoteSnapshot->attributionSnapshot->version,
                    'currency' => $snapshot->quoteSnapshot->currency,
                    'total_price_minor' => $snapshot->quoteSnapshot->totalPriceMinor,
                    'snapshot_hash' => $snapshotHash,
                    'snapshot' => $snapshotArray,
                    'source_client_funds_position_reference' => $sourceClientFundsPositionReference,
                    'commercial_clearing_position_reference' => $commercialClearingPositionReference,
                    'status' => 'accepted',
                    'accepted_at' => $snapshot->acceptedAt,
                ]);

                $this->createAllocations(
                    $sale,
                    $snapshot,
                    $destinationPositionReferences,
                    $partnerAttributions,
                    $dispositionEvidence,
                );
            }

            $this->billableEvents->recordForSale($sale, $snapshot);
            if ($deferCharge) {
                return $sale->load(['allocations', 'billableEvents']);
            }

            return $this->settleAccepted($sale, $dispositionPlans);
        }, attempts: 5);
    }

    /** @param array<string, CommercialAllocationDispositionPlanData>|null $dispositionPlans */
    public function settleAccepted(CommercialSale $sale, ?array $dispositionPlans = null): CommercialSale
    {
        return DB::transaction(function () use ($sale, $dispositionPlans): CommercialSale {
            $sale = CommercialSale::query()->lockForUpdate()->findOrFail($sale->getKey());
            if ($sale->status === 'posted') {
                return $sale->load(['allocations', 'billableEvents']);
            }
            if ($sale->status !== 'accepted') {
                throw new CommercialSaleConflict('Only an accepted sale can be collected.');
            }
            $dispositionPlans ??= collect(data_get($sale->snapshot, 'collection_disposition_plans', []))
                ->map(static function (array $plan): CommercialAllocationDispositionPlanData {
                    $plan['disposition'] = CommercialSettlementDisposition::from($plan['disposition']);

                    return new CommercialAllocationDispositionPlanData(...$plan);
                })->all();
            $this->assertCurrentDispositionAuthorities($dispositionPlans);

            $scope = hash('sha256', $sale->reference);
            $chargeOperationReference = null;

            if ($sale->total_price_minor > 0) {
                $charge = $this->positionOperations->charge(
                    new TreasuryPositionCommercialChargeData(
                        operationReference: 'commercial-charge:'.$scope,
                        sourcePositionReference: $sale->source_client_funds_position_reference,
                        destinationPositionReference: $sale->commercial_clearing_position_reference,
                        amountMinor: $sale->total_price_minor,
                        currency: $sale->currency,
                        idempotencyKey: 'commercial-charge-key:'.$scope,
                        externalReference: $sale->reference,
                        metadata: [
                            'source' => 'x_change_commercial_sale',
                            'commercial_sale_reference' => $sale->reference,
                            'quote_reference' => $sale->quote_reference,
                        ],
                    ),
                );
                $chargeOperationReference = $charge->operationReference;
            }

            $allocations = $sale->allocations()->lockForUpdate()->get();

            foreach ($allocations as $allocation) {
                if ($allocation->status === 'posted') {
                    continue;
                }

                $operationReference = null;

                if ($allocation->amount_minor > 0) {
                    $allocationScope = hash('sha256', $sale->reference.'|'.$allocation->policy_rule_reference);
                    $operation = $this->positionOperations->allocate(
                        new TreasuryPositionAllocationData(
                            operationReference: 'commercial-allocation:'.$allocationScope,
                            sourcePositionReference: $sale->commercial_clearing_position_reference,
                            destinationPositionReference: $allocation->destination_position_reference,
                            amountMinor: $allocation->amount_minor,
                            currency: $allocation->currency,
                            idempotencyKey: 'commercial-allocation-key:'.$allocationScope,
                            externalReference: $sale->reference,
                            metadata: [
                                'source' => 'x_change_commercial_waterfall',
                                'commercial_sale_reference' => $sale->reference,
                                'policy_rule_reference' => $allocation->policy_rule_reference,
                                'category' => $allocation->category,
                                'recipient_reference' => $allocation->recipient_reference,
                                'commercial_partner_id' => $allocation->commercial_partner_id,
                                'commercial_partner_revision_id' => $allocation->commercial_partner_revision_id,
                            ],
                        ),
                    );
                    $operationReference = $operation->operationReference;
                }

                CommercialAllocation::query()
                    ->whereKey($allocation->getKey())
                    ->update([
                        'status' => 'posted',
                        'treasury_operation_reference' => $operationReference,
                        'updated_at' => now(),
                    ]);
                $allocation->forceFill([
                    'status' => 'posted',
                    'treasury_operation_reference' => $operationReference,
                ]);

                $plan = $dispositionPlans[$allocation->policy_rule_reference] ?? null;

                if ($plan instanceof CommercialAllocationDispositionPlanData) {
                    $this->dispositions->execute($allocation, $plan);
                }
            }

            CommercialSale::query()
                ->whereKey($sale->getKey())
                ->update([
                    'status' => 'posted',
                    'charge_operation_reference' => $chargeOperationReference,
                    'posted_at' => now(),
                    'updated_at' => now(),
                ]);

            $this->billableEvents->markPostedForSale($sale);

            $posted = $sale->fresh(['allocations.disposition', 'billableEvents']);
            $this->journal->recordSalePosted($posted);
            app(AutomaticRevenueSweep::class)->capture($posted);

            return $posted;
        }, attempts: 5);
    }

    /**
     * @param  array<string, string>  $destinationPositionReferences
     * @param  array<string, array<string, mixed>>  $partnerAttributions
     * @param  array<string, array<string, mixed>>  $dispositionEvidence
     */
    private function createAllocations(
        CommercialSale $sale,
        CommercialSaleSnapshotData $snapshot,
        array $destinationPositionReferences,
        array $partnerAttributions,
        array $dispositionEvidence,
    ): void {
        $plan = $snapshot->quoteSnapshot->allocationPlan;

        if ($plan->allocationBaseMinor !== $snapshot->quoteSnapshot->totalPriceMinor
            || $plan->totalAllocatedMinor() !== $snapshot->quoteSnapshot->totalPriceMinor) {
            throw new CommercialSaleConflict('The commercial allocation plan does not conserve the quoted total.');
        }

        foreach ($plan->lines as $line) {
            $destination = trim((string) ($destinationPositionReferences[$line->policyRuleReference] ?? ''));

            if ($destination === '') {
                throw new CommercialSaleConflict(
                    "No Treasury destination is configured for waterfall rule [{$line->policyRuleReference}].",
                );
            }

            $this->createAllocation(
                $sale,
                $line,
                $destination,
                $partnerAttributions[$line->policyRuleReference] ?? null,
                $dispositionEvidence[$line->policyRuleReference] ?? null,
            );
        }
    }

    private function createAllocation(
        CommercialSale $sale,
        CommercialAllocationLineData $line,
        string $destinationPositionReference,
        ?array $partnerAttribution,
        ?array $dispositionEvidence,
    ): void {
        CommercialAllocation::query()->create([
            'commercial_sale_id' => $sale->getKey(),
            'commercial_partner_id' => $partnerAttribution['commercial_partner_id'] ?? null,
            'commercial_partner_revision_id' => $partnerAttribution['commercial_partner_revision_id'] ?? null,
            'legacy_partner_reference' => ($partnerAttribution['status'] ?? null) === 'legacy_unresolved'
                ? $line->recipientReference
                : null,
            'sequence' => $line->sequence,
            'policy_rule_reference' => $line->policyRuleReference,
            'line_type' => $line->lineType->value,
            'category' => $line->category,
            'recipient_reference' => $line->recipientReference,
            'destination_position_reference' => $destinationPositionReference,
            'amount_minor' => $line->amountMinor,
            'currency' => $line->currency,
            'status' => 'planned',
            'metadata' => [
                'commercial_sale_reference' => $sale->reference,
                'partner_governance' => $partnerAttribution,
                'component_reference' => $line->componentReference,
                'component_schedule_reference' => $line->componentScheduleReference,
                'component_schedule_version' => $line->componentScheduleVersion,
                'component_rule_reference' => $line->componentRuleReference,
                'destination_kind' => $line->destinationKind?->value,
                'participant_role' => $line->participantRole,
                'agreement_reference' => $line->agreementReference,
                'designation_reference' => $line->designationReference,
                'tax_policy_reference' => $line->taxPolicyReference,
                'unit_amount_minor' => $line->unitAmountMinor,
                'quantity' => $line->quantity,
                'parent_policy_rule_reference' => $line->parentPolicyRuleReference,
                'gross_amount_minor' => $line->grossAmountMinor,
                'tax_profile_version' => $line->taxProfileVersion,
                'tax_profile_snapshot_hash' => $line->taxProfileSnapshotHash,
                'recipient_designation_governance' => $dispositionEvidence,
            ],
        ]);
    }

    private function assertReplayMatches(CommercialSale $sale, string $snapshotHash): void
    {
        if (! hash_equals($sale->snapshot_hash, $snapshotHash)) {
            throw new CommercialSaleConflict(
                'The commercial acceptance reference was replayed with a different immutable sale snapshot.',
            );
        }
    }

    /** @param array<string, CommercialAllocationDispositionPlanData> $plans */
    private function assertCurrentDispositionAuthorities(array $plans): void
    {
        foreach ($plans as $plan) {
            $designation = CommercialRecipientDesignation::query()
                ->where('designation_reference', $plan->designationReference)
                ->currentlyEffective()
                ->lockForUpdate()
                ->first();

            if (! $designation instanceof CommercialRecipientDesignation) {
                throw new CommercialSaleConflict(
                    "Commercial Recipient Designation [{$plan->designationReference}] is no longer active.",
                );
            }

            $this->designationAuthority->assertValid($designation);
            $accountHash = filled($designation->settlement_account_reference)
                ? hash('sha256', trim((string) $designation->settlement_account_reference))
                : null;
            $principalHash = filled($designation->settlement_principal_reference)
                ? hash('sha256', trim((string) $designation->settlement_principal_reference))
                : null;

            if (! hash_equals((string) $designation->authority_hash, $plan->authorityHash)
                || $designation->authority_reference !== $plan->authorityReference
                || $designation->settlement_disposition !== $plan->disposition->value
                || $accountHash !== $plan->accountReferenceHash
                || $principalHash !== $plan->principalReferenceHash) {
                throw new CommercialSaleConflict(
                    'Commercial settlement authority changed before the allocation was posted.',
                );
            }
        }
    }

    /** @param array<string, CommercialAllocationDispositionPlanData> $plans */
    private function assertDispositionPlans(CommercialSaleSnapshotData $snapshot, array $plans): void
    {
        $expected = [];

        foreach ($snapshot->quoteSnapshot->allocationPlan->lines as $line) {
            if ($line->destinationKind === CommercialAllocationDestinationKind::ExternalRecipient) {
                $expected[$line->policyRuleReference] = true;
            }
        }

        foreach ($plans as $key => $plan) {
            if (! $plan instanceof CommercialAllocationDispositionPlanData
                || $key !== $plan->policyRuleReference
                || ! isset($expected[$key])) {
                throw new CommercialSaleConflict(
                    'Commercial disposition plans must correspond exactly to governed external-recipient allocations.',
                );
            }
        }

        if (count($expected) !== count($plans)) {
            throw new CommercialSaleConflict(
                'Every governed external-recipient allocation requires frozen settlement disposition authority.',
            );
        }
    }

    private function assertPositionsMatch(
        CommercialSale $sale,
        string $sourceClientFundsPositionReference,
        string $commercialClearingPositionReference,
    ): void {
        if ($sale->source_client_funds_position_reference !== $sourceClientFundsPositionReference
            || $sale->commercial_clearing_position_reference !== $commercialClearingPositionReference) {
            throw new CommercialSaleConflict(
                'The commercial sale was replayed against different Treasury Positions.',
            );
        }
    }
}
