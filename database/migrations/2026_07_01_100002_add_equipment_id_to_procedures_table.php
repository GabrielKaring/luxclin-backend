<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * US-BE-007 — Vincula o equipamento necessário ao procedimento.
     *
     * O payload de agendamento (CA01) não informa o equipamento; ele é
     * derivado do procedimento. Nem todo procedimento exige equipamento,
     * por isso o vínculo é opcional (ex.: um laser para depilação).
     */
    public function up(): void
    {
        Schema::table('procedures', function (Blueprint $table): void {
            $table->uuid('equipment_id')->nullable()->after('is_active')->index();

            $table->foreign('equipment_id')->references('id')->on('equipment')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('procedures', function (Blueprint $table): void {
            $table->dropForeign(['equipment_id']);
            $table->dropColumn('equipment_id');
        });
    }
};
