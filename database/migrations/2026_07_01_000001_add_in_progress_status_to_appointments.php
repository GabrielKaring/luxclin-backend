<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Adiciona o status 'in_progress' ao enum de agendamentos.
     *
     * O prontuário (US-BE-008) só pode ser aberto quando o atendimento está
     * 'in_progress' ou 'completed'. O enum é implementado como CHECK constraint
     * no PostgreSQL, por isso a alteração é feita via SQL bruto.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE appointments DROP CONSTRAINT IF EXISTS appointments_status_check');
        DB::statement(
            'ALTER TABLE appointments ADD CONSTRAINT appointments_status_check '.
            "CHECK (status::text = ANY (ARRAY['pending','confirmed','in_progress','completed','cancelled','no_show']::text[]))"
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE appointments DROP CONSTRAINT IF EXISTS appointments_status_check');
        DB::statement(
            'ALTER TABLE appointments ADD CONSTRAINT appointments_status_check '.
            "CHECK (status::text = ANY (ARRAY['pending','confirmed','completed','cancelled','no_show']::text[]))"
        );
    }
};
