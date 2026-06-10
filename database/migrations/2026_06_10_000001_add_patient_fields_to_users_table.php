<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->date('birth_date')->nullable()->after('phone');
            $table->string('gender', 20)->nullable()->after('birth_date');
            $table->text('notes')->nullable()->after('gender');
            $table->string('guardian_name')->nullable()->after('notes');
            $table->string('guardian_cpf', 14)->nullable()->after('guardian_name');

            // Pacientes cadastrados pela recepção podem não ter acesso ao portal,
            // portanto e-mail e senha passam a ser opcionais.
            $table->string('email')->nullable()->change();
            $table->string('password')->nullable()->change();

            // CPF deixa de ser único globalmente para ser único por clínica.
            $table->dropUnique('users_cpf_unique');
            $table->unique(['clinic_id', 'cpf']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['clinic_id', 'cpf']);
            $table->unique('cpf');

            $table->string('email')->nullable(false)->change();
            $table->string('password')->nullable(false)->change();

            $table->dropColumn([
                'birth_date',
                'gender',
                'notes',
                'guardian_name',
                'guardian_cpf',
            ]);
        });
    }
};
