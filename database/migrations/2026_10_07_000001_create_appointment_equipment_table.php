<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cada equipamento reservado pelo agendamento, com o período e a ocupação
     * replicados do agendamento: a EXCLUDE não aceita subquery, então a
     * predicate não consegue ler o status na tabela pai.
     */
    public function up(): void
    {
        Schema::create('appointment_equipment', function (Blueprint $table): void {
            $table->uuid('appointment_id');
            $table->uuid('equipment_id');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->boolean('occupies_agenda');

            $table->primary(['appointment_id', 'equipment_id']);

            $table->foreign('appointment_id')->references('id')->on('appointments')->cascadeOnDelete();
            $table->foreign('equipment_id')->references('id')->on('equipment');
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        DB::statement(
            'ALTER TABLE appointment_equipment ADD CONSTRAINT appointment_equipment_no_overlap '.
            'EXCLUDE USING gist (equipment_id WITH =, tsrange(starts_at, ends_at) WITH &&) '.
            'WHERE (occupies_agenda)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_equipment');
    }
};
