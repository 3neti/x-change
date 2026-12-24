<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Commercial;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\DB;
use LBHurtado\EmiCore\Contracts\AccountTransferProvider;
use LBHurtado\EmiCore\Data\Providers\AccountTransferRequestData;
use LBHurtado\EmiCore\Enums\AccountTransferStatus;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\XChange\Models\CommercialSale;
use LBHurtado\XChange\Models\RevenueSweep;
use LBHurtado\XChange\Models\RevenueSweepRequest;
use RuntimeException;

final class AutomaticRevenueSweep
{
    private const Policy = 'x-change.commercial.automatic_revenue_sweep';

    /** Called inside the sale's initial posting transaction. */
    public function capture(CommercialSale $sale): void
    {
        $policy = config(self::Policy);
        if (! in_array($policy['mode'] ?? null, ['active', 'observe'], true)
            || $sale->status !== 'posted' || $sale->currency !== 'PHP'
            || ! preg_match('/^pay-code-issued:voucher:[1-9][0-9]*$/D', $sale->acceptance_event_reference)
            || empty($policy['version']) || empty($policy['operator_reference'])) {
            return;
        }
        $effectiveAt = $this->policyEffectiveAt($policy['effective_at'] ?? null);
        if ($effectiveAt === null || $sale->accepted_at->lt($effectiveAt)) {
            return;
        }
        $route = $policy['route'] ?? [];
        $source = $route['source_position'] ?? '';
        $amount = (int) $sale->sweepableRevenueAllocations($source)->sum('amount_minor');
        if ($amount === 0) {
            return;
        }
        DB::transaction(function () use ($policy, $route, $source, $amount, $sale): void {
            TreasuryPosition::where('position_reference', $source)->lockForUpdate()->sole();
            $day = $sale->posted_at->setTimezone('Asia/Manila')->toDateString();
            $used = RevenueSweepRequest::where('budget_date', $day)
                ->when($policy['mode'] === 'observe', fn ($query) => $query->where('status', 'observed')->whereNull('reason'),
                    fn ($query) => $query->whereNotIn('status', ['observed', 'limit_review']))
                ->lockForUpdate()->pluck('amount_minor')->sum();
            $withinLimit = $amount <= (int) ($policy['per_sweep_minor'] ?? 0)
                && $used + $amount <= (int) ($policy['daily_minor'] ?? 0);
            RevenueSweepRequest::firstOrCreate(['commercial_sale_id' => $sale->id], [
                'policy_version' => $policy['version'],
                'route' => [
                    ...$route,
                    'operator_reference' => $policy['operator_reference'],
                    'daily_minor' => (int) ($policy['daily_minor'] ?? 0),
                    'per_sweep_minor' => (int) ($policy['per_sweep_minor'] ?? 0),
                    'effective_at' => $policy['effective_at'],
                ],
                'budget_date' => $day, 'amount_minor' => $amount,
                'status' => $policy['mode'] === 'observe' ? 'observed' : ($withinLimit ? 'queued' : 'limit_review'),
                'reason' => $withinLimit ? null : 'commissioned_limit', 'next_check_at' => $policy['mode'] === 'active' && $withinLimit ? now() : null,
            ]);
        });
    }

    private function policyEffectiveAt(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '' || str_contains($value, "\0")) {
            return null;
        }

        $parts = date_parse($value);
        if ($parts['error_count'] || $parts['warning_count'] || isset($parts['relative'])
            || $parts['year'] === false || $parts['month'] === false || $parts['day'] === false) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    public function process(int $id): void
    {
        $request = DB::transaction(function () use ($id): ?RevenueSweepRequest {
            $row = RevenueSweepRequest::whereKey($id)->whereIn('status', ['queued', 'checking'])
                ->where('next_check_at', '<=', now())->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            $claimed = RevenueSweepRequest::whereKey($row->id)->where('checks', $row->checks)
                ->where('next_check_at', '<=', now())->update(['checks' => $row->checks + 1, 'next_check_at' => now()->addMinutes(5)]);
            if (! $claimed) {
                return null;
            }
            $row->refresh();

            return $row;
        });
        if (! $request) {
            return;
        }
        try {
            $sweep = RevenueSweep::where('commercial_sale_id', $request->commercial_sale_id)->first();
            if ($sweep && ! ($sweep->terms['automatic'] ?? false)) {
                throw new RuntimeException('Manual sweep exists.');
            }
            if (! $sweep || $sweep->status === 'held') {
                if (config(self::Policy.'.mode') !== 'active') {
                    return;
                }
                $route = $request->route;
                if (($route['source_account'] ?? '') !== '113-001-00006-8' || ($route['destination_account'] ?? '') !== '113-001-00001-9') {
                    throw new RuntimeException('Invalid commissioned account pair.');
                }
                if (! $this->reserveSubmissionBudget($request)) {
                    return;
                }
                $service = app(SweepProductRevenue::class);
                $sweep ??= $service->prepare(CommercialSale::findOrFail($request->commercial_sale_id), $route, $request->amount_minor);
            }
            if (! ($sweep->terms['automatic'] ?? false)) {
                throw new RuntimeException('Manual sweep exists.');
            }
            $sweep = app(SweepProductRevenue::class)->advance($sweep, app('emi.account-transfer.two-ledger.netbank'));
            if ($sweep->status === 'pending' && $this->hasDeductedFee($sweep)) {
                RevenueSweep::whereKey($sweep->id)->where('status', 'pending')->update(['status' => 'review_required']);
                $sweep->refresh();
            }
            [$status, $reason] = match ($sweep->status) {
                'posted' => ['posted', null],
                'submitting' => ['review_required', 'unknown_submission'],
                'review_required' => ['review_required', 'settlement_evidence'],
                default => ['checking', $request->checks >= 10 ? 'settlement_overdue' : 'awaiting_settlement'],
            };
            RevenueSweepRequest::whereKey($id)->where('checks', $request->checks)->update(['status' => $status, 'reason' => $reason,
                'next_check_at' => $status === 'checking' ? now()->addMinutes(min(60, 2 ** min(6, $request->checks - 1))) : null]);
        } catch (\Throwable $e) {
            $uncertain = RevenueSweep::where('commercial_sale_id', $request->commercial_sale_id)
                ->where('status', 'submitting')->exists();
            RevenueSweepRequest::whereKey($id)->where('checks', $request->checks)->update([
                'status' => 'review_required',
                'reason' => $uncertain ? 'unknown_submission' : class_basename($e),
                'next_check_at' => null,
            ]);
        }
    }

    /** A single-ledger observation may stop a sweep, but cannot authorize settlement. */
    private function hasDeductedFee(RevenueSweep $sweep): bool
    {
        $binding = config('emi.account_transfer_providers.netbank');
        if (! is_string($binding) || $binding === '') {
            return false;
        }
        $reader = app($binding);
        if (! $reader instanceof AccountTransferProvider || $reader->providerCode() !== 'netbank') {
            return false;
        }
        $result = $reader->checkStatus($sweep->provider_transaction_id);
        $evidence = $result->evidence;
        $request = AccountTransferRequestData::from($sweep->terms['request']);

        return $result->status === AccountTransferStatus::Settled
            && $result->providerTransactionId === $sweep->provider_transaction_id
            && $evidence?->reference === $request->reference && $evidence->currency === $request->currency
            && $evidence->sourceAccountNumber === $request->sourceAccountNumber
            && $evidence->destinationAccountNumber === $request->destinationAccountNumber
            && $evidence->amountMinor === $request->amountMinor && $evidence->feeMinor > 0;
    }

    private function reserveSubmissionBudget(RevenueSweepRequest $request): bool
    {
        return DB::transaction(function () use ($request): bool {
            TreasuryPosition::where('position_reference', $request->route['source_position'])->lockForUpdate()->sole();
            $today = now('Asia/Manila')->toDateString();
            $used = RevenueSweepRequest::where('submission_day', $today)->where('id', '!=', $request->id)
                ->lockForUpdate()->pluck('amount_minor')->sum();
            if ($used + $request->amount_minor > min($request->route['daily_minor'], (int) config(self::Policy.'.daily_minor'))) {
                $request->update(['status' => 'limit_review', 'reason' => 'submission_day_limit', 'next_check_at' => null]);

                return false;
            }
            $request->update(['submission_day' => $today]);

            return true;
        });
    }
}
