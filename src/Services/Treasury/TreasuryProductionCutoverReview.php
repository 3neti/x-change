<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use DomainException;

final class TreasuryProductionCutoverReview
{
    private const Dispositions = [
        'active_pay_code' => 'Retire the code and reverse its exact reservation to the frozen funding source. System-funded codes need a governed return to the account-funding reserve.',
        'held_return' => 'Verify the frozen return was never submitted. Record the authorized destination and the audited hold release.',
        'stored_value' => 'Complete an authorized holder settlement or carry forward the backing until the holder obligation is satisfied.',
        'failed_beneficiary_payout' => 'Verify the provider rejection and record the beneficiary settlement or authorized release of the payable.',
        'funding_residual' => 'Match the exact funding order and owner. Release the residual through the funding lifecycle.',
        'public_issuance_funds' => 'Close the associated public issuance reservations and document the disposition of unused funding.',
        'account_funding_reserve' => 'Reconcile open funding orders and document the return or reclassification of unused platform capital.',
        'royalty_payable' => 'Record settlement to the royalty holder or a documented waiver by that holder.',
        'product_revenue' => 'Record the approved accounting reclassification or write-down against the cutover evidence.',
        'client_funds' => 'Record the approved balance adjustment for the exact owner and account.',
    ];

    private const Purposes = [
        'active_pay_code' => 'pay_code_reserve',
        'held_return' => 'pay_code_reserve',
        'stored_value' => 'pay_code_reserve',
        'failed_beneficiary_payout' => 'beneficiary_payout_payable',
        'funding_residual' => 'pay_code_reserve',
        'public_issuance_funds' => 'client_funds',
        'account_funding_reserve' => 'account_funding_reserve',
        'royalty_payable' => 'royalty_payable',
        'product_revenue' => 'product_revenue',
        'client_funds' => 'client_funds',
    ];

    /**
     * Produce a review artifact from the live opening preview and individually identified obligations.
     *
     * @param  array<string, mixed>  $preview
     * @param  list<array{position: string, kind: string, records: list<array{reference: string, amount_minor: int}>}>  $obligations
     * @return array<string, mixed>
     */
    public function build(array $preview, array $obligations): array
    {
        if (($preview['bank_reads_verified'] ?? false) !== true
            || ($preview['gqcc']['replayed'] ?? false) !== true
            || count($preview['accounts'] ?? []) !== 2) {
            throw new DomainException('A production review needs both verified bank balances and the existing GQCC retirement receipt.');
        }

        $expectedAccounts = ['113-001-00001-9' => 'shared', '113-001-00006-8' => 'dedicated'];
        $accounts = [];
        $positions = [];
        foreach ($preview['accounts'] as $account) {
            $number = $account['account'];
            if (($expectedAccounts[$number] ?? null) !== $account['role'] || isset($accounts[$number])
                || $account['target_available'] !== true || $account['bank_status'] !== 'observed'
                || $account['ledger_matches_inventory'] !== true
                || $account['target_total_minor'] !== $account['bank_available_minor']) {
                throw new DomainException('The two account checkpoints do not match the Payout cutover scope.');
            }
            $rows = collect($account['positions']);
            if ($rows->sum('amount_minor') !== $account['treasury_inventory_minor']
                || $rows->sum('target_minor') !== $account['bank_available_minor']) {
                throw new DomainException('Cutover position totals do not match their account checkpoints.');
            }

            $accounts[$number] = [
                'observed_at' => $account['bank_observed_at'],
                'inventory_reference' => $account['inventory_reference'],
                'opening_inventory_minor' => $account['treasury_inventory_minor'],
                'closing_inventory_minor' => $account['bank_available_minor'],
                'inventory_delta_minor' => $account['bank_available_minor'] - $account['treasury_inventory_minor'],
            ];
            foreach ($rows as $row) {
                if (isset($positions[$row['position']]) || $row['amount_minor'] < 0 || $row['target_minor'] < 0
                    || $row['resource'] !== $account['resource']) {
                    throw new DomainException('The cutover contains an invalid or duplicate position.');
                }
                $positions[$row['position']] = [
                    'account' => $number,
                    'position' => $row['position'],
                    'purpose' => $row['purpose'],
                    'opening_minor' => $row['amount_minor'],
                    'closing_minor' => $row['target_minor'],
                    'proposed_delta_minor' => $row['target_minor'] - $row['amount_minor'],
                ];
            }
        }

        $covered = [];
        $references = [];
        $review = [];
        foreach ($obligations as $group) {
            $position = $positions[$group['position']] ?? null;
            $action = self::Dispositions[$group['kind']] ?? null;
            if ($position === null || $position['proposed_delta_minor'] >= 0 || $action === null
                || self::Purposes[$group['kind']] !== $position['purpose'] || $group['records'] === []) {
                throw new DomainException('Each obligation group needs a reducing position, a disposition, and individual records.');
            }
            foreach ($group['records'] as $record) {
                $reference = $record['reference'];
                $amount = $record['amount_minor'];
                if (blank($reference) || isset($references[$reference]) || ! is_int($amount) || $amount <= 0) {
                    throw new DomainException('Obligation records must have unique references and exact positive amounts.');
                }
                $references[$reference] = true;
                $covered[$position['position']] = ($covered[$position['position']] ?? 0) + $amount;
                $review[] = [
                    'account' => $position['account'],
                    'position' => $position['position'],
                    'reference' => $reference,
                    'amount_minor' => $amount,
                    'closure' => $action,
                    'status' => 'requires_verified_disposition',
                ];
            }
        }

        $unmatched = [];
        foreach ($positions as $key => $row) {
            $reduction = max(0, -$row['proposed_delta_minor']);
            $unmatchedAmount = $reduction - ($covered[$key] ?? 0);
            if ($unmatchedAmount < 0) {
                throw new DomainException('Identified obligations exceed their position reduction.');
            }
            if ($unmatchedAmount > 0) {
                $unmatched[$key] = $unmatchedAmount;
            }
        }

        return [
            'mode' => 'production_cutover_review',
            'accounts' => $accounts,
            'postings' => array_values(array_filter($positions, fn (array $row): bool => $row['proposed_delta_minor'] !== 0)),
            'obligations' => $review,
            'unmatched_reductions_minor' => $unmatched,
            'gqcc' => ['retirement_reference' => $preview['gqcc']['reference'], 'additional_credit_minor' => 0],
            'apply' => 'blocked_pending_production_writer_and_review',
        ];
    }
}
