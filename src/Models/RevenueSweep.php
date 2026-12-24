<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Models;

use Illuminate\Database\Eloquent\Model;

final class RevenueSweep extends Model
{
    protected $table = 'x_change_revenue_sweeps';

    protected $fillable = ['commercial_sale_id', 'reference', 'terms', 'status', 'provider_transaction_id'];

    protected $hidden = ['terms'];

    protected function casts(): array
    {
        return ['terms' => 'encrypted:array'];
    }
}
