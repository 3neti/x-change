<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Inertia\Response;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\XChange\Enums\TreasuryOperatorCapability;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\Cockpit\TreasuryAccountGrantReadModel;
use LBHurtado\XChange\Services\Cockpit\TreasuryInstitutionFundClassificationReadModel;
use LBHurtado\XChange\Services\Cockpit\TreasuryReconciliationRunReadModel;
use LBHurtado\XChange\Services\Reserve\CheckReserveEscrow;
use LBHurtado\XChange\Services\Reserve\DirectEscrowActivationPolicy;
use LBHurtado\XChange\Services\Treasury\TreasuryOperatorAuthority;

final class CockpitTreasuryAccountGrantPageController extends Controller
{
    public function __construct(
        private readonly TreasuryOperatorAuthority $authority,
        private readonly CheckReserveEscrow $escrowChecks,
        private readonly DirectEscrowActivationPolicy $escrowPolicy,
        private readonly TreasuryAccountGrantReadModel $readModel,
        private readonly TreasuryInstitutionFundClassificationReadModel $institutionFunds,
        private readonly TreasuryReconciliationRunReadModel $reconciliation,
    ) {}

    public function __invoke(Request $request): Response
    {
        $operator = $request->user();
        abort_unless($operator instanceof Model
            && ($this->authority->allows($operator, TreasuryOperatorCapability::ViewAccountGrants)
                || $this->authority->allows($operator, TreasuryOperatorCapability::ViewInstitutionFunds)
                || $this->authority->allows($operator, TreasuryOperatorCapability::ViewReconciliation)), 404);

        $canConfirmEscrow = $this->authority->allows($operator, TreasuryOperatorCapability::ViewReconciliation)
            && $this->authority->allows($operator, TreasuryOperatorCapability::ConfirmOutboundEscrow);

        return Inertia::render('x-change/cockpit/TreasuryOperations', [
            'treasury_escrow' => $canConfirmEscrow ? [
                'available' => ! config('x-change.reserve_transfer.live_submission_enabled', false)
                    && ! config('x-change.reserve_transfer.returns_enabled', false),
                'confirmed_code' => $request->session()->get('treasury_escrow_confirmed_code'),
                'transfers' => $this->escrowTransfers(),
            ] : null,
            'treasury_account_grants' => $this->readModel->build($operator),
            'treasury_institution_funds' => $this->institutionFunds->build($operator),
            'treasury_reconciliation' => $this->reconciliation->build($operator),
            'treasury_account_grant_store_url' => route('x-change.cockpit.treasury.account-grants.store'),
            'treasury_institution_fund_store_url' => route(
                'x-change.cockpit.treasury.institution-funds.store',
            ),
            'treasury_reconciliation_store_url' => route(
                'x-change.cockpit.treasury.reconciliation.store',
            ),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function escrowTransfers(): array
    {
        return ReserveTransfer::query()->where('provider', 'netbank')->where('transfer_kind', 'issuance')
            ->where('manual_return', true)->whereNull('funding_order_id')->where('currency', 'PHP')
            ->whereIn('bank_account_link_id', config('x-change.reserve_transfer.manual_return_account_links', []))
            ->whereIn('status', ['pending', 'provider_settled', 'treasury_posted'])->whereNotNull('provider_transaction_id')
            ->latest('id')->limit(25)->get()->filter(fn (ReserveTransfer $transfer): bool => ctype_digit((string) $transfer->provider_transaction_id) && strlen((string) $transfer->provider_transaction_id) <= 32)
            ->map(function (ReserveTransfer $transfer): array {
                $request = AccountTransferRequestData::from($transfer->request_ciphertext);

                return [
                    'reference' => $transfer->reference,
                    'transaction_id' => $transfer->provider_transaction_id,
                    'amount' => number_format($transfer->amount_minor / 100, 2, '.', ''),
                    'source' => $request->sourceAccountNumber,
                    'destination' => $request->destinationAccountNumber,
                    'collect_confirmation_state' => data_get($transfer->collect_confirmation, 'state'),
                    'may_review_saved_credit' => $this->escrowPolicy->mayReviewSavedCredit($transfer),
                    'debit_verified' => $this->escrowChecks->debitVerifiedForCollect($transfer),
                    'collect_url' => 'https://virtual.netbank.ph/transactions/channel/live/collect/detail/'.$transfer->provider_transaction_id,
                    'confirm_url' => route('x-change.cockpit.treasury.escrow.confirm-collect', ['reference' => $transfer->reference]),
                ];
            })->values()->all();
    }
}
