<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * O Passport não liga uma rotação à anterior: cada refresh token só conhece o access token que
     * o acompanha, e não o token de que nasceu. Esta tabela guarda esse elo. Ela responde a duas
     * perguntas que as tabelas do Passport não respondem: se um refresh token revogado morreu por
     * rotação (sinal de roubo) ou por logout (sessão encerrada de propósito), e quais tokens
     * pertencem à mesma cadeia e portanto caem juntos quando o roubo é detectado.
     *
     * Sem chave estrangeira para `oauth_refresh_tokens` de propósito: o `passport:purge` apaga
     * tokens revogados, e um cascade levaria junto exatamente as linhas que sustentam a detecção.
     */
    public function up(): void
    {
        Schema::create('oauth_refresh_token_rotations', function (Blueprint $table): void {
            $table->char('refresh_token_id', 80)->primary();
            $table->uuid('family_id')->index();
            $table->char('access_token_id', 80)->index();
            $table->timestamp('rotated_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oauth_refresh_token_rotations');
    }

    public function getConnection(): ?string
    {
        return $this->connection ?? config('passport.connection');
    }
};
