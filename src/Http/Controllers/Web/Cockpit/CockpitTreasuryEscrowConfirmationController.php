<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use LBHurtado\XChange\Enums\TreasuryOperatorCapability;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\Reserve\ConfirmManualOutboundReserve;
use LBHurtado\XChange\Services\Treasury\TreasuryOperatorAuthority;
use RuntimeException;

final class CockpitTreasuryEscrowConfirmationController
{
    public function __invoke(Request $request, string $reference, TreasuryOperatorAuthority $authority, ConfirmManualOutboundReserve $confirm): RedirectResponse
    {
        $operator = $request->user();
        abort_unless($operator instanceof Model, 403);
        $authority->assertAllows($operator, TreasuryOperatorCapability::ViewReconciliation);
        $authority->assertAllows($operator, TreasuryOperatorCapability::ConfirmOutboundEscrow);
        $input = $request->validate([
            'transaction_id' => ['required', 'string', 'regex:/\A[0-9]{1,32}\z/'],
            'amount' => ['required', 'string', 'regex:/\A[0-9]{1,12}(?:\.[0-9]{1,2})?\z/'],
            'destination' => ['required', 'string', 'max:32', 'regex:/\A[0-9]+(?:-[0-9]+)*\z/'],
            'collect_confirmed' => ['accepted'],
        ]);
        $transfer = ReserveTransfer::query()->where('provider', 'netbank')->where('transfer_kind', 'issuance')
            ->where('reference', $reference)->firstOrFail();

        [$whole, $fraction] = array_pad(explode('.', $input['amount'], 2), 2, '');
        $amountMinor = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        try {
            $voucher = $confirm->confirmFromCockpit($transfer, $operator, $input['transaction_id'], $amountMinor, $input['destination']);
        } catch (RuntimeException $exception) {
            report($exception);

            throw ValidationException::withMessages(['collect_confirmed' => 'The escrow confirmation could not be completed. Verify the matching Collect credit and that new submissions and automatic returns are off.']);
        }

        return redirect()->route('x-change.cockpit.treasury.account-grants.index')
            ->with('treasury_escrow_confirmed_code', (string) $voucher->code);
    }
}
