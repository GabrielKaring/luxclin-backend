<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_link_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id');
            $table->uuid('client_id')->index();
            $table->string('name');
            $table->string('email');
            $table->string('phone', 20)->nullable();
            $table->string('password_hash')->nullable();
            $table->string('status', 16);
            $table->uuid('decided_by')->nullable()->index();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['clinic_id', 'status', 'created_at']);

            $table->foreign('clinic_id')->references('id')->on('clinics')->cascadeOnDelete();
            $table->foreign('client_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('decided_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_link_requests');
    }
};
