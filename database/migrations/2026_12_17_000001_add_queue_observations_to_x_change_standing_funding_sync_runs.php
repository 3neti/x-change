<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('x_change_standing_funding_sync_runs', function (Blueprint $table): void {
            $table->timestampTz('queue_acknowledged_at', 6)->nullable();
            $table->timestampTz('queue_submission_uncertain_at', 6)->nullable();
            $table->timestampTz('worker_picked_up_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('x_change_standing_funding_sync_runs', function (Blueprint $table): void {
            $table->dropColumn(['queue_acknowledged_at', 'queue_submission_uncertain_at', 'worker_picked_up_at']);
        });
    }
};
