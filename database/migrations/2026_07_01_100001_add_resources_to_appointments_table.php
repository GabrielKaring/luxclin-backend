<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * US-BE-007 — Agendamento com validação simultânea de recursos.
     *
     * Adiciona os vínculos de sala e equipamento ao agendamento (para a
     * validação tríplice profissional + sala + equipamento), os campos de
     * cancelamento (motivo + marcação de cancelamento tardio, RN04) e o
     * status 'in_progress' ao enum (RN03).
     */
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table): void {
            $table->uuid('room_id')->nullable()->after('procedure_id')->index();
            $table->uuid('equipment_id')->nullable()->after('room_id')->index();
            $table->text('cancellation_reason')->nullable()->after('cancelled_at');
            $table->boolean('late_cancellation')->default(false)->after('cancellation_reason');

            $table->foreign('room_id')->references('id')->on('rooms')->nullOnDelete();
            $table->foreign('equipment_id')->references('id')->on('equipment')->nullOnDelete();
        });

        // O enum de status é uma CHECK constraint no PostgreSQL; adiciona 'in_progress'.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE appointments DROP CONSTRAINT IF EXISTS appointments_status_check');
            DB::statement(
                'ALTER TABLE appointments ADD CONSTRAINT appointments_status_check '.
                "CHECK (status::text = ANY (ARRAY['pending','confirmed','in_progress','completed','cancelled','no_show']::text[]))"
            );
        }
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table): void {
            $table->dropForeign(['room_id']);
            $table->dropForeign(['equipment_id']);
            $table->dropColumn(['room_id', 'equipment_id', 'cancellation_reason', 'late_cancellation']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE appointments DROP CONSTRAINT IF EXISTS appointments_status_check');
            DB::statement(
                'ALTER TABLE appointments ADD CONSTRAINT appointments_status_check '.
                "CHECK (status::text = ANY (ARRAY['pending','confirmed','completed','cancelled','no_show']::text[]))"
            );
        }
    }
};
