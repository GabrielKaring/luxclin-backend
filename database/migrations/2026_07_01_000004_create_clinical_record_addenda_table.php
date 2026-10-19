<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adendos de prontuário: registros finalizados são imutáveis (CA05);
     * qualquer complemento posterior é adicionado como adendo rastreável.
     */
    public function up(): void
    {
        Schema::create('clinical_record_addenda', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id')->index();
            $table->uuid('clinical_record_id')->index();
            $table->uuid('author_id')->index();
            $table->text('notes');
            $table->timestamps();

            $table->foreign('clinic_id')->references('id')->on('clinics')->cascadeOnDelete();
            $table->foreign('clinical_record_id')->references('id')->on('clinical_records')->cascadeOnDelete();
            $table->foreign('author_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinical_record_addenda');
    }
};
