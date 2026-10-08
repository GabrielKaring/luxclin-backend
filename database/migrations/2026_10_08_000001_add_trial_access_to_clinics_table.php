<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinics', function (Blueprint $table): void {
            $table->string('access_status')->default('active');
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('trial_deletion_warned_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clinics', function (Blueprint $table): void {
            $table->dropColumn(['access_status', 'trial_ends_at', 'trial_deletion_warned_at']);
        });
    }
};
