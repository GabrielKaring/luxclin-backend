<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'users_clinic_id_cpf_unique';

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(self::INDEX);
        });

        DB::statement('CREATE UNIQUE INDEX '.self::INDEX.' ON users (clinic_id, cpf) WHERE deleted_at IS NULL');
    }

    // Falha se a clínica já tiver uma ficha excluída e outra não excluída com o mesmo CPF.
    public function down(): void
    {
        DB::statement('DROP INDEX '.self::INDEX);

        Schema::table('users', function (Blueprint $table): void {
            $table->unique(['clinic_id', 'cpf']);
        });
    }
};
