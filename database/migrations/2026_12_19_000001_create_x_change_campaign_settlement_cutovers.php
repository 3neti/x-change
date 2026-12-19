<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('x_change_campaign_settlement_cutovers', function (Blueprint $table): void {
            $table->foreignId('binding_id')->primary()
                ->constrained('x_change_campaign_payment_qr_bindings', 'id', 'campaign_settlement_cutover_binding_fk');
            $table->timestamp('effective_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('x_change_campaign_settlement_cutovers');
    }
};
