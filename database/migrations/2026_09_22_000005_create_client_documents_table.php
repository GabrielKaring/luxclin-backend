<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id')->index();
            $table->uuid('client_id');
            $table->uuid('uploaded_by')->nullable();
            $table->string('name');
            $table->string('category');
            $table->string('disk');
            $table->string('path');
            $table->string('mime_type');
            $table->unsignedBigInteger('size');
            $table->timestamps();

            $table->foreign('clinic_id')->references('id')->on('clinics')->cascadeOnDelete();
            $table->foreign('client_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('uploaded_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['clinic_id', 'client_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_documents');
    }
};
