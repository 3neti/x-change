<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class MachineSaleAuthorizationOutbox extends Model
{
    protected $table = 'x_change_machine_sale_authorization_outbox';

    protected $fillable = [
        'machine_sale_id',
        'status',
        'attempts',
        'last_error_class',
        'delivered_at',
    ];

    protected static function booted(): void
    {
        self::creating(function (self $outbox): void {
            $outbox->reference ??= (string) Str::ulid();
        });
    }

    protected function casts(): array
    {
        return ['attempts' => 'integer', 'delivered_at' => 'immutable_datetime'];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(MachineSale::class, 'machine_sale_id');
    }
}
