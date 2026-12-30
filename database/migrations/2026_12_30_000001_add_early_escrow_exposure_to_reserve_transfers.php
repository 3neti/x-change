<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('x_change_reserve_transfers', function (Blueprint $table): void {
            $table->unsignedBigInteger('early_escrow_resource_id')->nullable();
            $table->string('early_escrow_credit_state', 24)->nullable();
            $table->index(['early_escrow_resource_id', 'early_escrow_credit_state'], 'reserve_early_escrow_exposure_idx');
        });
    }

    public function down(): void
    {
        Schema::table('x_change_reserve_transfers', function (Blueprint $table): void {
            $table->dropIndex('reserve_early_escrow_exposure_idx');
            $table->dropColumn(['early_escrow_resource_id', 'early_escrow_credit_state']);
        });
    }
};
