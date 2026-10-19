<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ml_procedure_sequences', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id');
            $table->date('feature_date');
            $table->string('feature_version');
            $table->unsignedSmallInteger('age_band')->nullable();
            $table->uuid('procedure_id');
            $table->unsignedSmallInteger('horizon_days');
            $table->unsignedInteger('cohort_size');
            $table->unsignedInteger('band_size');
            $table->jsonb('next_procedures');
            $table->timestamps();

            $table->foreign('clinic_id')->references('id')->on('clinics')->cascadeOnDelete();
            $table->foreign('procedure_id')->references('id')->on('procedures')->cascadeOnDelete();

            $table->unique(['clinic_id', 'feature_date', 'age_band', 'procedure_id'])->nullsNotDistinct();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ml_procedure_sequences');
    }
};
