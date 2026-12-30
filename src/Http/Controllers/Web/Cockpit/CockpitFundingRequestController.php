<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use LBHurtado\XChange\Actions\Funding\AttachFundingRequestEvidence;
use LBHurtado\XChange\Actions\Funding\CreateFundingRequest;
use LBHurtado\XChange\Contracts\WalletAccessContract;
use LBHurtado\XChange\Data\Funding\CreateFundingRequestData;
use LBHurtado\XChange\Enums\FundingRequestType;
use LBHurtado\XChange\Enums\FundingTransferWindow;
use LBHurtado\XChange\Http\Requests\Web\Cockpit\CreateCockpitFundingRequestRequest;
use LBHurtado\XChange\Services\Funding\BankTransferFundingDestination;
use RuntimeException;

class CockpitFundingRequestController extends Controller
{
    public function __invoke(
        CreateCockpitFundingRequestRequest $request,
        WalletAccessContract $wallets,
        CreateFundingRequest $create,
        AttachFundingRequestEvidence $attachEvidence,
        BankTransferFundingDestination $destinations,
    ): RedirectResponse {
        $actor = $request->user();
        $account = $wallets->resolveForUser($actor);
        $validated = $request->validated();
        $fundingAccount = null;
        if ($validated['funding_type'] === FundingRequestType::BankTransfer->value) {
            $fundingAccount = $validated['funding_account'] ?? $destinations->defaultSelection($actor);
            if (! isset($validated['funding_account']) && $fundingAccount === 'shared'
                && ! config('x-change.funding.requests.bank_transfer.reserved_amounts.enabled', true)) {
                $fundingAccount = null;
            }
        }
        $fundingRequest = DB::transaction(function () use (
            $account,
            $actor,
            $attachEvidence,
            $create,
            $request,
            $validated,
            $fundingAccount,
        ) {
            $fundingRequest = $create->handle(new CreateFundingRequestData(
                accountReference: $this->accountReference($account),
                requesterType: $actor::class,
                requesterId: (string) $actor->getAuthIdentifier(),
                fundingType: FundingRequestType::from($validated['funding_type']),
                requestedValueMinor: (int) $validated['requested_value_minor'],
                currency: $validated['currency'],
                description: $validated['description'],
                idempotencyKey: $validated['idempotency_key'],
                externalReference: ($validated['external_reference'] ?? '') ?: null,
                occurredOn: isset($validated['occurred_on'])
                    ? new DateTimeImmutable($validated['occurred_on'])
                    : null,
                requesterNotes: ($validated['requester_notes'] ?? '') ?: null,
                transferWindow: isset($validated['transfer_window'])
                    ? FundingTransferWindow::from($validated['transfer_window'])
                    : null,
                fundingAccount: $fundingAccount,
            ));
            $evidence = $request->file('evidence_document');

            if ($evidence !== null) {
                $attachEvidence->handle(
                    fundingRequest: $fundingRequest,
                    file: $evidence,
                    documentType: (string) $validated['evidence_document_type'],
                    actor: $actor,
                );
            }

            return $fundingRequest;
        }, 3);
        $notice = 'Funding requested. Share the Pay Code if you want to follow up.';

        if ($fundingRequest->funding_type === FundingRequestType::BankTransfer) {
            $reservation = $fundingRequest->transferAmountReservation;
            $notice = $reservation === null
                ? 'Bank transfer request created. Transfer the requested amount, then check NetBank.'
                : sprintf(
                    'Transfer exactly %s to NetBank, then select Check NetBank. The full amount will be credited.',
                    Number::currency(
                        $reservation->expected_amount_minor / 100,
                        in: $fundingRequest->currency,
                        locale: 'en_PH',
                    ),
                );
        }

        return redirect()
            ->route('x-change.cockpit.funding.index', [
                'mode' => $fundingRequest->funding_type === FundingRequestType::BankTransfer
                    ? 'bank_transfer'
                    : 'pay_code',
            ])
            ->with(
                'funding_request_submitted_reference',
                $fundingRequest->reference,
            )
            ->with(
                'funding_notice',
                $notice,
            );
    }

    private function accountReference(mixed $account): string
    {
        $uuid = data_get($account, 'uuid');

        if (is_string($uuid) && trim($uuid) !== '') {
            return 'wallet:'.trim($uuid);
        }

        throw new RuntimeException('Funding Account reference could not be resolved.');
    }
}
