<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A migration de criação foi apagada com o pacote, mas as tabelas seguem no banco e no dump.
    public function up(): void
    {
        Schema::dropIfExists('pulse_aggregates');
        Schema::dropIfExists('pulse_entries');
        Schema::dropIfExists('pulse_values');
    }

    public function down(): void
    {
        // Irreversível de propósito: recriar as tabelas exigiria o pacote de volta.
    }
};
