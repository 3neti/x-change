<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Models;

use Illuminate\Database\Eloquent\Model;

final class RevenueSweepRequest extends Model
{
    protected $table = 'x_change_revenue_sweep_requests';

    protected $guarded = [];

    protected $hidden = ['route'];

    /** @return array<string, int|string|null>|null */
    public static function forVoucher(int $voucherId): ?array
    {
        $row = self::query()
            ->join('x_change_commercial_sales as sale', 'sale.id', '=', 'x_change_revenue_sweep_requests.commercial_sale_id')
            ->leftJoin('x_change_revenue_sweeps as sweep', 'sweep.commercial_sale_id', '=', 'sale.id')
            ->where('sale.acceptance_event_reference', 'pay-code-issued:voucher:'.$voucherId)
            ->first(['x_change_revenue_sweep_requests.status', 'x_change_revenue_sweep_requests.amount_minor',
                'x_change_revenue_sweep_requests.reason', 'sweep.reference', 'sweep.provider_transaction_id']);

        return $row?->only(['status', 'amount_minor', 'reason', 'reference', 'provider_transaction_id']);
    }

    protected function casts(): array
    {
        return ['route' => 'encrypted:array', 'amount_minor' => 'integer', 'checks' => 'integer'];
    }
}
