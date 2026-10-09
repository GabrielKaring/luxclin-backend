<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cadastro público aceito, antes de existir clínica, usuário ou papel.
     *
     * Guarda o que o formulário informou e o aceite dos termos — data, versão do
     * documento e IP —, mais o hash do token de confirmação: o valor em claro só
     * existe no e-mail. A clínica nasce na confirmação, não aqui.
     */
    public function up(): void
    {
        Schema::create('clinic_registration_intents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('clinic_name');
            $table->string('owner_name');
            $table->string('email');
            $table->char('token_hash', 64)->unique();
            $table->string('terms_version', 40);
            $table->timestamp('terms_accepted_at');
            $table->string('terms_accepted_ip', 45);
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_registration_intents');
    }
};
