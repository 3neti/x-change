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
            $table->boolean('manual_return')->default(false);
            $table->unique(['provider', 'provider_transaction_id'], 'reserve_provider_transaction_unique');
            $table->unique('origin_reserve_transfer_id', 'reserve_origin_return_unique');
        });
    }

    public function down(): void
    {
        Schema::table('x_change_reserve_transfers', function (Blueprint $table): void {
            $table->dropUnique('reserve_provider_transaction_unique');
            $table->dropUnique('reserve_origin_return_unique');
            $table->dropColumn('manual_return');
        });
    }
};
