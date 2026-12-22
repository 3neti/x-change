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
            $table->text('sandbox_allocation')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('x_change_reserve_transfers', function (Blueprint $table): void {
            $table->dropColumn('sandbox_allocation');
        });
    }
};
