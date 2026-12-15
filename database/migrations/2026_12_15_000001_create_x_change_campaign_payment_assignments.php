<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('x_change_campaign_payment_assignments', function (Blueprint $table): void {
            $table->foreignId('recognition_id')->primary()
                ->constrained('x_change_campaign_payment_recognitions', 'id', 'campaign_payment_assignment_recognition_fk');
            $table->text('participant_name');
            $table->timestamp('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('x_change_campaign_payment_assignments');
    }
};
