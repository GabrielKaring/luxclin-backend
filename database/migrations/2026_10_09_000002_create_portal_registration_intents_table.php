<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_registration_intents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id');
            $table->string('name');
            $table->string('email');
            $table->char('cpf', 11);
            $table->string('phone', 20)->nullable();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->foreign('clinic_id')->references('id')->on('clinics')->cascadeOnDelete();
            $table->unique(['clinic_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_registration_intents');
    }
};
