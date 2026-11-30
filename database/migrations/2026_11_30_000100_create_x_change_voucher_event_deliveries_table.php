<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('x_change_voucher_event_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->unsignedBigInteger('voucher_id');
            $table->unsignedBigInteger('collection_id');
            $table->unsignedBigInteger('webhook_connection_id');
            $table->string('event_type', 120);
            $table->string('method', 8);
            $table->string('path', 500)->nullable();
            $table->text('body');
            $table->unsignedInteger('connection_version');
            $table->string('status', 24)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('available_at');
            $table->uuid('lease_token')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->string('last_error')->nullable();
            $table->timestampsTz();

            $table->unique(['collection_id', 'webhook_connection_id', 'event_type']);
            $table->index(['status', 'available_at']);
            $table->index(['voucher_id', 'event_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('x_change_voucher_event_deliveries');
    }
};
