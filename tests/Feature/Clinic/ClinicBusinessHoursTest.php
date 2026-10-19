<?php

declare(strict_types=1);

use App\Models\Clinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * Retorna apenas a parte HH:MM de um valor de coluna `time` do Postgres,
 * que volta no formato "HH:MM:SS".
 */
function hhmm(string $time): string
{
    return substr($time, 0, 5);
}

describe('Clínica — janela única de funcionamento', function (): void {
    describe('defaults no nível do banco', function (): void {
        it('clínica pré-existente inserida sem os campos herda os defaults da migration', function (): void {
            // Inserção direta, ignorando os defaults do model/factory, para simular
            // uma clínica criada antes da migration da janela — os defaults precisam
            // vir do banco, não do código de aplicação.
            $id = (string) Str::uuid();

            DB::table('clinics')->insert([
                'id' => $id,
                'name' => 'Clínica Legada',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $clinic = Clinic::query()->findOrFail($id);

            expect($clinic->timezone)->toBe('America/Sao_Paulo')
                ->and(hhmm($clinic->opening_time))->toBe('08:00')
                ->and(hhmm($clinic->closing_time))->toBe('18:00');
        });
    });
});
