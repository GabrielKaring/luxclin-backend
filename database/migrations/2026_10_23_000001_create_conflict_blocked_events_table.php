<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conflict_blocked_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id');
            $table->uuid('actor_id')->nullable();
            $table->string('operation', 16);
            $table->string('kind', 16);
            $table->uuid('resource_id')->nullable();
            $table->timestamp('requested_starts_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['clinic_id', 'created_at']);

            $table->foreign('clinic_id')->references('id')->on('clinics')->cascadeOnDelete();
            $table->foreign('actor_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conflict_blocked_events');
    }
};
