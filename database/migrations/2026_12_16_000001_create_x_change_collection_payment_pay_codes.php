<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use LBHurtado\Voucher\Models\Voucher;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('x_change_collection_payment_pay_codes', function (Blueprint $table): void {
            $table->foreignId('recognition_id')->primary()
                ->constrained('x_change_campaign_payment_recognitions', 'id', 'collection_pay_code_recognition_fk');
            $table->foreignId('voucher_id')->unique()->constrained((new Voucher)->getTable());
            $table->timestamp('claimed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('x_change_collection_payment_pay_codes');
    }
};
