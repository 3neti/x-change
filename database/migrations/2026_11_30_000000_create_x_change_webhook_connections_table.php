<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('x_change_webhook_connections', function (Blueprint $table): void {
            $table->id();
            $table->string('owner_type');
            $table->string('owner_id');
            $table->string('key', 120);
            $table->string('name', 160);
            $table->text('base_url');
            $table->string('status', 24)->default('active');
            $table->string('auth_type', 32)->default('none');
            $table->text('secret')->nullable();
            $table->json('supported_events');
            $table->json('supported_methods');
            $table->json('default_headers')->nullable();
            $table->unsignedInteger('configuration_version')->default(1);
            $table->timestampTz('rotated_at')->nullable();
            $table->json('metadata')->nullable();
            $table->string('created_by_type')->nullable();
            $table->string('created_by_id')->nullable();
            $table->timestampsTz();

            $table->unique(['owner_type', 'owner_id', 'key']);
            $table->index(['owner_type', 'owner_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('x_change_webhook_connections');
    }
};
