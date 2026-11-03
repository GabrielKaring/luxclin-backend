<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ONE_ACTIVE_PER_CLINIC = 'client_imports_one_active_per_clinic';

    public function up(): void
    {
        Schema::create('client_imports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id');
            $table->uuid('requested_by');
            $table->string('status', 16);
            $table->string('disk');
            $table->json('header');
            $table->json('mapping');
            $table->string('default_gender', 16)->nullable();
            $table->unsignedInteger('total_rows');
            $table->unsignedInteger('processed_rows')->default(0);
            $table->json('totals')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['requested_by', 'created_at']);

            $table->foreign('clinic_id')->references('id')->on('clinics')->cascadeOnDelete();
            $table->foreign('requested_by')->references('id')->on('users')->cascadeOnDelete();
        });

        DB::statement(
            'CREATE UNIQUE INDEX '.self::ONE_ACTIVE_PER_CLINIC
            ." ON client_imports (clinic_id) WHERE status IN ('analyzing', 'importing')"
        );

        Schema::create('client_import_rows', function (Blueprint $table): void {
            $table->id();
            $table->uuid('client_import_id');
            $table->uuid('clinic_id');
            $table->unsignedInteger('line');
            $table->json('values');
            $table->string('cpf', 11)->nullable();
            $table->json('payload');
            $table->string('status', 16);
            $table->json('errors');
            $table->json('warnings');
            $table->uuid('client_id')->nullable();
            $table->timestamps();

            $table->unique(['client_import_id', 'line']);
            $table->index(['client_import_id', 'cpf']);
            $table->index(['client_import_id', 'status', 'line']);

            $table->foreign('client_import_id')->references('id')->on('client_imports')->cascadeOnDelete();
            $table->foreign('clinic_id')->references('id')->on('clinics')->cascadeOnDelete();
            $table->foreign('client_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_import_rows');
        Schema::dropIfExists('client_imports');
    }
};
