<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Vincula profissionais aos procedimentos que executam, para que o
     * agendamento possa filtrar a lista de profissionais por procedimento.
     * O isolamento de tenant vem das duas pontas (users e procedures
     * carregam clinic_id), como no pivô procedure_equipment.
     */
    public function up(): void
    {
        Schema::create('procedure_professional', function (Blueprint $table): void {
            $table->uuid('procedure_id');
            $table->uuid('user_id');

            $table->primary(['procedure_id', 'user_id']);

            $table->foreign('procedure_id')->references('id')->on('procedures')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('procedure_professional');
    }
};
