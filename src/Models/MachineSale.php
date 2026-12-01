<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Enums\MachineSaleStatus;

final class MachineSale extends Model
{
    protected $table = 'x_change_machine_sales';

    protected $fillable = [
        'partner_api_client_id',
        'environment',
        'device_no',
        'order_no',
        'merchant_no',
        'product_id',
        'product_name',
        'amount_minor',
        'currency',
        'purpose',
        'request_fingerprint',
        'callback_profile',
        'attach_hash',
        'voucher_id',
        'payment_attempt_id',
        'status',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'status' => MachineSaleStatus::class,
            'metadata' => 'array',
        ];
    }

    public function partnerApiClient(): BelongsTo
    {
        return $this->belongsTo(PartnerApiClient::class);
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    public function paymentAttempt(): BelongsTo
    {
        return $this->belongsTo(PaymentAttempt::class);
    }
}
