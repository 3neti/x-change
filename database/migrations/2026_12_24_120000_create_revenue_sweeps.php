<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('x_change_revenue_sweeps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commercial_sale_id')->unique()->constrained('x_change_commercial_sales')->restrictOnDelete();
            $table->string('reference', 36)->unique();
            $table->text('terms');
            $table->string('status', 32);
            $table->string('provider_transaction_id')->nullable()->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('x_change_revenue_sweeps');
    }
};
