<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Os equipamentos do procedimento vivem em procedure_equipment e a reserva
     * do agendamento em appointment_equipment; as colunas 1:1 saem. A
     * constraint antiga cairia junto com a coluna, mas sai pelo nome para o
     * down, que a recria, ter o par explícito.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE appointments DROP CONSTRAINT IF EXISTS appointments_equipment_no_overlap');
        }

        Schema::table('appointments', function (Blueprint $table): void {
            $table->dropForeign(['equipment_id']);
            $table->dropColumn('equipment_id');
        });

        Schema::table('procedures', function (Blueprint $table): void {
            $table->dropForeign(['equipment_id']);
            $table->dropColumn('equipment_id');
        });
    }

    public function down(): void
    {
        Schema::table('procedures', function (Blueprint $table): void {
            $table->uuid('equipment_id')->nullable()->after('is_active')->index();
            $table->foreign('equipment_id')->references('id')->on('equipment')->nullOnDelete();
        });

        Schema::table('appointments', function (Blueprint $table): void {
            $table->uuid('equipment_id')->nullable()->after('room_id')->index();
            $table->foreign('equipment_id')->references('id')->on('equipment')->nullOnDelete();
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(
            'ALTER TABLE appointments ADD CONSTRAINT appointments_equipment_no_overlap '.
            'EXCLUDE USING gist (equipment_id WITH =, tsrange(starts_at, ends_at) WITH &&) '.
            "WHERE (equipment_id IS NOT NULL AND deleted_at IS NULL AND status::text NOT IN ('cancelled','no_show'))"
        );
    }
};
