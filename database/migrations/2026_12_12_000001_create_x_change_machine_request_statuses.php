<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('x_change_machine_request_statuses', function (Blueprint $table): void {
            $table->foreignId('partner_api_client_id')->constrained('x_change_partner_api_clients')->cascadeOnDelete();
            $table->string('environment', 32);
            $table->string('device_id', 190);
            $table->string('order_reference', 190);
            $table->string('outcome', 32);
            $table->timestamp('received_at');
            $table->primary(['partner_api_client_id', 'environment', 'device_id'], 'xchg_machine_request_status_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('x_change_machine_request_statuses');
    }
};
