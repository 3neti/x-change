<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Number;
use LBHurtado\XChange\Actions\Funding\GenerateNetbankReusableFundingAddress;
use LBHurtado\XChange\Actions\Funding\InspectNetbankReusableFundingAddressHistory;
use LBHurtado\XChange\Actions\Funding\ReadNetbankReusableFundingReceiptHistory;
use LBHurtado\XChange\Data\Funding\NetbankReusableFundingObservationData;
use LBHurtado\XChange\Exceptions\FundingDestinationUnavailable;
use LBHurtado\XChange\Exceptions\StandingFundingAddressConflict;
use LBHurtado\XChange\Http\Requests\Web\Cockpit\AccessCockpitStandingFundingAddressRequest;

final class CockpitNetbankStandingFundingAddressController extends Controller
{
    public function store(
        AccessCockpitStandingFundingAddressRequest $request,
        GenerateNetbankReusableFundingAddress $generate,
        ReadNetbankReusableFundingReceiptHistory $receipts,
    ): JsonResponse {
        try {
            $address = $generate->handle($request->user());
        } catch (StandingFundingAddressConflict $exception) {
            return response()->json([
                'schema' => 'x-change.cockpit.standing-funding-address-error.v1',
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
                'retryable' => false,
                'operator_reference' => $exception->operatorReference,
            ], 409)->withHeaders($this->sensitiveHeaders());
        } catch (FundingDestinationUnavailable $exception) {
            return response()->json([
                'schema' => 'x-change.cockpit.standing-funding-address-error.v1',
                'code' => 'funding_destination_unavailable',
                'message' => $exception->getMessage(),
                'retryable' => false,
            ], 422)->withHeaders($this->sensitiveHeaders());
        }

        $history = $receipts->handle($request->user(), $address->reference);

        return response()->json([
            'schema' => 'x-change.cockpit.standing-funding-address.v1',
            'address' => [
                'reference' => $address->reference,
                'provider' => $address->provider,
                'funding_address' => $address->fundingAddress,
                'masked_funding_address' => $address->maskedFundingAddress,
                'purpose' => $address->purpose,
                'recognition_mode' => $address->recognitionMode,
                'status' => $address->status,
                'currency' => $address->currency,
                'institution' => $address->institution,
                'merchant_name' => $address->merchantName,
                'qr_code' => $address->qrCode,
                'qr_mode' => $address->qrMode,
                'transaction_type' => $address->transactionType,
                'embedded_amount' => $address->embeddedAmount,
                'provider_generated' => $address->providerGenerated,
                'temporary' => $address->temporary,
                'funding_intent_created' => $address->fundingIntentCreated,
                'automatic_credit_enabled' => $address->automaticCreditEnabled,
                'minimum_amount_minor' => $address->minimumAmountMinor,
                'maximum_amount_minor' => $address->maximumAmountMinor,
                'daily_limit_minor' => $address->dailyLimitMinor,
            ],
            'persisted_history' => [
                'observations' => array_map(
                    $this->serializeObservation(...),
                    $history->observations,
                ),
                'last_checked_at' => $history->lastCheckedAt,
                'provider_calls' => false,
            ],
        ])->withHeaders($this->sensitiveHeaders());
    }

    public function history(
        AccessCockpitStandingFundingAddressRequest $request,
        InspectNetbankReusableFundingAddressHistory $inspect,
    ): JsonResponse {
        $history = $inspect->handle($request->user());
        $observations = array_map(
            $this->serializeObservation(...),
            $history->observations,
        );

        return response()->json([
            'schema' => 'x-change.cockpit.standing-funding-history.v1',
            'observations' => $observations,
            'checked_at' => now()->toIso8601String(),
            'balance_changed' => $history->sync->applied > 0,
            'funding_intent_created' => false,
            'sync' => [
                'observed' => $history->sync->observed,
                'settled' => $history->sync->settled,
                'applied' => $history->sync->applied,
                'awaiting_approval' => $history->sync->awaitingApproval,
                'suspense' => $history->sync->suspense,
            ],
        ])->withHeaders($this->sensitiveHeaders());
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    private function serializeObservation(
        NetbankReusableFundingObservationData $observation,
    ): array {
        return [
            'reference' => $observation->reference,
            'gross_amount_minor' => $observation->grossAmountMinor,
            'fee_amount_minor' => $observation->feeAmountMinor,
            'net_amount_minor' => $observation->netAmountMinor,
            'currency' => $observation->currency,
            'status' => $observation->recognitionStatus,
            'provider_status' => $observation->providerStatus,
            'applied' => $observation->applied,
            'applied_amount_minor' => $observation->appliedAmountMinor,
            'applied_amount' => Number::currency(
                $observation->appliedAmountMinor / 100,
                in: $observation->currency,
            ),
            'applied_at' => $observation->appliedAt,
            'provisional' => $observation->provisional,
            'occurred_at' => $observation->occurredAt,
            'provider_settled_at' => $observation->providerSettledAt,
            'can_approve' => $observation->canApprove,
            'approval_reference' => $observation->approvalReference,
            'gross_amount' => Number::currency(
                $observation->grossAmountMinor / 100,
                in: $observation->currency,
            ),
            'net_amount' => Number::currency(
                $observation->netAmountMinor / 100,
                in: $observation->currency,
            ),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function sensitiveHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
        ];
    }
}
