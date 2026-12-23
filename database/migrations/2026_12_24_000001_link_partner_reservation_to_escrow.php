<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('x_change_partner_issuance_reservations', function (Blueprint $table): void {
            $table->foreignId('reserve_transfer_id')->nullable()->unique('partner_reservation_escrow_unique')->constrained('x_change_reserve_transfers', indexName: 'partner_reservation_escrow_fk')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('x_change_partner_issuance_reservations', function (Blueprint $table): void {
            $table->dropForeign('partner_reservation_escrow_fk')->columns(['reserve_transfer_id']);
            $table->dropUnique('partner_reservation_escrow_unique');
            $table->dropColumn('reserve_transfer_id');
        });
    }
};
