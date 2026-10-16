<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trial_fingerprints', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('kind', 16);
            $table->char('digest', 64);
            $table->uuid('origin_clinic_id');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['kind', 'digest', 'origin_clinic_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trial_fingerprints');
    }
};
