<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Convites emitidos por link, guardados como hash: o valor em claro só existe no e-mail.
     *
     * O `context` na própria linha é o que impede que um convite emitido para um fim seja aceito
     * no outro — a checagem acontece na consulta, não na lembrança de quem escreve o endpoint.
     */
    public function up(): void
    {
        Schema::create('invitation_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('context', 40);
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();

            $table->index(['user_id', 'context']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitation_tokens');
    }
};
