<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ml_feature_snapshots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id');
            $table->uuid('client_id')->index();
            $table->date('feature_date');
            $table->string('feature_version');
            $table->unsignedInteger('history_days');
            $table->jsonb('feature_values');
            $table->timestamps();

            $table->foreign('clinic_id')->references('id')->on('clinics')->cascadeOnDelete();
            $table->foreign('client_id')->references('id')->on('users')->cascadeOnDelete();

            $table->unique(['clinic_id', 'client_id', 'feature_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ml_feature_snapshots');
    }
};
