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
            $table->boolean('notify_appointment_reminder')->default(true)->after('uses_commission');
            $table->boolean('notify_appointment_confirmation')->default(true)->after('notify_appointment_reminder');
            $table->boolean('notify_schedule_review')->default(true)->after('notify_appointment_confirmation');
        });
    }

    public function down(): void
    {
        Schema::table('clinics', function (Blueprint $table): void {
            $table->dropColumn([
                'notify_appointment_reminder',
                'notify_appointment_confirmation',
                'notify_schedule_review',
            ]);
        });
    }
};
