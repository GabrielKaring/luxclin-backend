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
            $table->timestamp('clinic_settings_confirmed_at')->nullable();
            $table->timestamp('setup_guide_completed_at')->nullable();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('setup_tour_completed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('setup_tour_completed_at');
        });

        Schema::table('clinics', function (Blueprint $table): void {
            $table->dropColumn(['clinic_settings_confirmed_at', 'setup_guide_completed_at']);
        });
    }
};
