<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const INDEX = 'activity_log_auth_email_fingerprint_index';

    /**
     * O resumo do e-mail mora dentro de `properties`, que não tem índice. Sem isto,
     * perguntar "quantas tentativas houve contra este endereço" varre uma tabela que
     * cresce uma linha por recusa de login — a trilha existiria sem ser consultável.
     *
     * Índice parcial porque só a trilha do login usa esta chave; o log que as traits
     * dos models produzem não tem `email_fingerprint` nenhum.
     */
    public function up(): void
    {
        DB::statement(sprintf(
            "CREATE INDEX %s ON %s ((properties->>'email_fingerprint')) WHERE log_name = 'auth'",
            self::INDEX,
            $this->table(),
        ));
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS '.self::INDEX);
    }

    private function table(): string
    {
        return (string) config('activitylog.table_name', 'activity_log');
    }
};
