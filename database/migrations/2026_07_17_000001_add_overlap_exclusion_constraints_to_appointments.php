<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Constraints que impedem sobreposição de horário por recurso.
     *
     * @var array<string, string>
     */
    private const CONSTRAINTS = [
        'appointments_professional_no_overlap' => 'professional_id',
        'appointments_room_no_overlap' => 'room_id',
        'appointments_equipment_no_overlap' => 'equipment_id',
    ];

    /**
     * Impede overbooking no nível do banco.
     *
     * A checagem prévia do agendamento roda um SELECT ... FOR UPDATE que não
     * trava nada justamente quando o horário está livre: sem linha existente
     * para travar, duas transações simultâneas passam pela verificação e ambas
     * inserem. As constraints abaixo fecham essa janela — o range [inicio, fim)
     * reproduz a mesma semântica de sobreposição usada na consulta.
     *
     * A predicate precisa espelhar exatamente o que a aplicação considera
     * ocupado: agendamento cancelado, no_show ou removido libera o horário. Sem
     * o recorte de deleted_at o banco recusaria horários que a consulta mostra
     * como livres.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        foreach (self::CONSTRAINTS as $name => $column) {
            DB::statement(
                "ALTER TABLE appointments ADD CONSTRAINT {$name} ".
                "EXCLUDE USING gist ({$column} WITH =, tsrange(starts_at, ends_at) WITH &&) ".
                "WHERE ({$column} IS NOT NULL AND deleted_at IS NULL ".
                "AND status::text NOT IN ('cancelled','no_show'))"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (array_keys(self::CONSTRAINTS) as $name) {
            DB::statement("ALTER TABLE appointments DROP CONSTRAINT IF EXISTS {$name}");
        }
    }
};
