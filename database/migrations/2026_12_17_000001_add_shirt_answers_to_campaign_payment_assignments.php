<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('x_change_campaign_payment_assignments', function (Blueprint $table): void {
            $table->text('shirt_answers')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('x_change_campaign_payment_assignments', function (Blueprint $table): void {
            $table->dropColumn('shirt_answers');
        });
    }
};
