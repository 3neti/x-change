<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('x_change_machine_sales', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_api_client_id')->constrained('x_change_partner_api_clients')->restrictOnDelete();
            $table->string('environment', 32);
            $table->string('device_no', 190);
            $table->string('order_no', 190);
            $table->string('merchant_no', 190);
            $table->string('product_id', 190);
            $table->string('product_name', 255);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('purpose', 255);
            $table->char('request_fingerprint', 64);
            $table->string('callback_profile', 120);
            $table->char('attach_hash', 64)->nullable();
            $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->restrictOnDelete();
            $table->foreignId('payment_attempt_id')->nullable()->constrained('x_change_payment_attempts')->restrictOnDelete();
            $table->string('status', 64)->index();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(
                ['partner_api_client_id', 'environment', 'device_no', 'order_no'],
                'xchg_machine_sale_external_order_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('x_change_machine_sales');
    }
};
