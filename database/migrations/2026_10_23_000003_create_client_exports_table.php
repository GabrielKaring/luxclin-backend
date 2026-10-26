<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_exports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id');
            $table->uuid('requested_by');
            $table->string('status', 16);
            $table->boolean('full_identity');
            $table->string('disk');
            $table->string('path')->nullable();
            $table->unsignedInteger('row_count')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['clinic_id', 'requested_by', 'created_at']);

            $table->foreign('clinic_id')->references('id')->on('clinics')->cascadeOnDelete();
            $table->foreign('requested_by')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_exports');
    }
};
