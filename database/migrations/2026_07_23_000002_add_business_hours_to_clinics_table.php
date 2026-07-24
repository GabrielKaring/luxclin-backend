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
            $table->string('timezone', 64)->default('America/Sao_Paulo')->after('phone');
            $table->time('opening_time')->default('08:00')->after('timezone');
            $table->time('closing_time')->default('18:00')->after('opening_time');
        });
    }

    public function down(): void
    {
        Schema::table('clinics', function (Blueprint $table): void {
            $table->dropColumn(['timezone', 'opening_time', 'closing_time']);
        });
    }
};
