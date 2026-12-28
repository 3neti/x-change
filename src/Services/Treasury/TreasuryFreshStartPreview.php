<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use DomainException;
use Illuminate\Support\Facades\Validator;
use LBHurtado\PaymentGateway\Funding\NetbankFundingApiClient;
use LBHurtado\PaymentGateway\Support\NetbankTreasuryConnectionAccountResolver;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryInventoryPositionReadModelContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionReadModelContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionData;
use Throwable;

final readonly class TreasuryFreshStartPreview
{
    public function __construct(
        private TreasuryProviderConnectionCatalog $connections,
        private TreasuryPositionReadModelContract $positions,
        private TreasuryInventoryPositionReadModelContract $inventories,
        private NetbankFundingApiClient $bank,
    ) {}

    /** @return array<string, mixed> */
    public function validate(mixed $manifest): array
    {
        $validator = Validator::make(['plan' => $manifest], [
            'plan' => 'required|array:mode,currency,accounts',
            'plan.mode' => 'required|in:fresh_start_preview',
            'plan.currency' => 'required|in:PHP',
            'plan.accounts' => 'required|array|list|size:2',
            'plan.accounts.*' => 'required|array:account,role,connection,retain,residual_holder',
            'plan.accounts.*.account' => ['required', 'string', 'distinct:strict', 'regex:/^[0-9]{3}-[0-9]{3}-[0-9]{5}-[0-9]$/'],
            'plan.accounts.*.role' => 'required|in:shared,dedicated|distinct:strict',
            'plan.accounts.*.connection' => 'required|string|distinct:strict|max:191',
            'plan.accounts.*.retain' => 'present|array|list',
            'plan.accounts.*.retain.*' => 'required|array:principal,amount',
            'plan.accounts.*.retain.*.principal' => 'required|string|max:191',
            'plan.accounts.*.retain.*.amount' => ['required', 'string', 'regex:/^[0-9]{1,11}\.[0-9]{2}$/'],
            'plan.accounts.*.residual_holder' => 'required|string|max:191',
        ]);

        if ($validator->fails()) {
            throw new DomainException('Invalid fresh-start fields: '.implode(', ', array_keys($validator->errors()->toArray())).'.');
        }

        $scopes = [];
        $seenResources = [];
        foreach ($manifest['accounts'] as $plan) {
            $connection = $this->connections->active([$plan['connection']])[0];
            $account = NetbankTreasuryConnectionAccountResolver::resolve($connection->reference)['account_number'];
            $resource = $connection->settlementResourceReference;
            if ($connection->provider !== 'netbank' || $connection->currency !== 'PHP'
                || $connection->decimalPlaces !== 2 || isset($seenResources[$resource])
                || preg_replace('/\D/', '', $account) !== str_replace('-', '', $plan['account'])
                || ($plan['role'] === 'dedicated' && $plan['retain'] !== [])) {
                throw new DomainException('Fresh-start account scope does not match the configured Treasury and NetBank connection.');
            }
            $seenResources[$resource] = true;
            $scopes[] = [$plan, $account, $resource, $connection->inventoryReference];
        }

        $reports = [];
        foreach ($scopes as [$plan, $account, $resource, $inventory]) {
            $read = fn (): array => [
                'inventory' => $this->inventories->find($inventory)?->balanceMinor,
                'positions' => collect($this->positions->forConnection('netbank', $plan['connection'], 'PHP'))
                    ->map(static fn (TreasuryPositionData $p): array => [
                        'position' => $p->positionReference,
                        'principal' => $p->principalReference,
                        'purpose' => $p->purpose->value,
                        'resource' => $p->settlementResourceReference,
                        'amount_minor' => $p->balanceMinor,
                    ])->sortBy('position')->values()->all(),
            ];
            $before = $read();
            try {
                $response = $this->bank->balance($account);
                $bank = isset($response['raw']['available_balance'])
                    && ($response['currency'] ?? null) === 'PHP'
                    && is_int($response['available_balance'] ?? null)
                    && $response['available_balance'] >= 0
                    && filled($response['fetched_at'] ?? null)
                    ? $response['available_balance'] : null;
                $bankStatus = $bank === null ? 'available_balance_unverified' : 'observed';
                $bankAt = $bank === null ? null : $response['fetched_at'];
            } catch (Throwable) {
                $bank = null;
                $bankAt = null;
                $bankStatus = 'provider_unavailable';
            }

            $after = $read();
            if ($before !== $after) {
                $bank = null;
                $bankAt = null;
                $bankStatus = 'treasury_changed_during_bank_read';
            }

            $reports[] = $this->compare($plan, $resource, $after, $bank, $bankAt, $bankStatus) + ['inventory_reference' => $inventory, 'resource' => $resource];
        }

        return [
            'mode' => 'fresh_start_preview',
            'bank_reads_verified' => collect($reports)->every(fn (array $report): bool => $report['bank_status'] === 'observed'),
            'accounts' => $reports,
            'apply' => 'disabled',
        ];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $treasury
     * @return array<string, mixed>
     */
    private function compare(array $plan, string $resource, array $treasury, ?int $bank, ?string $bankAt, string $bankStatus): array
    {
        $positions = collect($treasury['positions']);
        $funds = $positions->where('purpose', 'client_funds');
        $targets = [$plan['residual_holder'] => null];

        foreach ($plan['retain'] as $row) {
            if (array_key_exists($row['principal'], $targets)) {
                throw new DomainException('A holder can appear only once per account.');
            }

            $targets[$row['principal']] = (int) str_replace('.', '', $row['amount']);
        }

        foreach (array_keys($targets) as $principal) {
            if ($funds->where('principal', $principal)->count() !== 1) {
                throw new DomainException('Every target holder must resolve to exactly one Client Funds position on the selected account.');
            }
        }

        $total = $positions->sum('amount_minor');
        $fixed = array_sum($targets);
        $ledgerMatches = $treasury['inventory'] === $total
            && $positions->every(fn (array $row): bool => $row['resource'] === $resource);
        $targetReady = $bank !== null && $bank >= $fixed && $ledgerMatches;
        $targets[$plan['residual_holder']] = $targetReady ? $bank - $fixed : null;
        $rows = $positions->map(function (array $row) use ($targets, $targetReady): array {
            $closing = $targetReady && $row['purpose'] === 'client_funds' ? ($targets[$row['principal']] ?? 0) : null;
            if ($targetReady && $row['purpose'] !== 'client_funds') {
                $closing = 0;
            }

            return [
                ...$row,
                'target_minor' => $closing,
                'change_minor' => $closing === null ? null : $closing - $row['amount_minor'],
                'requires_disposition' => $row['amount_minor'] !== 0 && ($closing === null || $row['amount_minor'] !== $closing),
            ];
        });

        return [
            'account' => $plan['account'],
            'role' => $plan['role'],
            'bank_status' => $bankStatus,
            'bank_available_minor' => $bank,
            'bank_observed_at' => $bankAt,
            'treasury_inventory_minor' => $treasury['inventory'],
            'treasury_positions_minor' => $total,
            'ledger_matches_inventory' => $ledgerMatches,
            'current_gap_minor' => $bank === null ? null : $total - $bank,
            'target_total_minor' => $targetReady ? $rows->sum('target_minor') : null,
            'target_available' => $targetReady,
            'positions' => $rows->filter(fn (array $row): bool => $row['purpose'] === 'client_funds' || $row['amount_minor'] !== 0)->values()->all(),
        ];
    }
}
