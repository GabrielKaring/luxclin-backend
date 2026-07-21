<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_subject_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id')->index();
            $table->uuid('client_id')->index();
            $table->enum('type', ['export', 'deletion']);
            $table->enum('status', ['pending', 'completed'])->default('pending');
            $table->uuid('executed_by')->nullable()->index();
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();

            $table->foreign('clinic_id')->references('id')->on('clinics')->cascadeOnDelete();
            $table->foreign('client_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('executed_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_subject_requests');
    }
};
