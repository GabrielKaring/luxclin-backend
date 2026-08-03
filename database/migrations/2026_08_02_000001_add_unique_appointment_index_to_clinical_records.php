<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const UNIQUE_INDEX = 'clinical_records_appointment_id_unique';

    /**
     * Garante no banco a regra de um prontuário por atendimento.
     *
     * O índice é parcial (deleted_at IS NULL) porque a tabela usa soft delete:
     * um registro removido não deve impedir que o atendimento receba outro
     * prontuário. O índice comum de appointment_id continua existindo — o
     * parcial não serve às buscas que não implicam o predicate, como a
     * verificação do cascade da chave estrangeira.
     */
    public function up(): void
    {
        DB::statement(
            'CREATE UNIQUE INDEX '.self::UNIQUE_INDEX.' ON clinical_records (appointment_id) WHERE deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS '.self::UNIQUE_INDEX);
    }
};
