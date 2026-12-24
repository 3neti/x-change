<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('x_change_revenue_sweep_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commercial_sale_id')->unique()->constrained('x_change_commercial_sales')->restrictOnDelete();
            $table->string('policy_version');
            $table->text('route');
            $table->unsignedBigInteger('amount_minor');
            $table->date('budget_date')->index();
            $table->date('submission_day')->nullable()->index();
            $table->string('status', 32);
            $table->string('reason')->nullable();
            $table->unsignedInteger('checks')->default(0);
            $table->timestamp('next_check_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_check_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('x_change_revenue_sweep_requests');
    }
};
