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

describe('Clinic — janela de funcionamento (CP1)', function (): void {
    describe('defaults no nível do banco (CA 01)', function (): void {
        it('clínica pré-existente inserida sem os campos herda os defaults da migration', function (): void {
            // Inserção direta, ignorando os defaults do model/factory, para simular
            // uma clínica criada antes da migration da LUX-149 — os defaults precisam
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

    describe('mass-assignment dos três campos', function (): void {
        it('persiste timezone, opening_time e closing_time informados via create', function (): void {
            $clinic = Clinic::create([
                'name' => 'Clínica Custom',
                'timezone' => 'America/Manaus',
                'opening_time' => '07:30',
                'closing_time' => '19:30',
            ]);

            $fresh = $clinic->fresh();

            expect($fresh->timezone)->toBe('America/Manaus')
                ->and(hhmm($fresh->opening_time))->toBe('07:30')
                ->and(hhmm($fresh->closing_time))->toBe('19:30');

            $this->assertDatabaseHas('clinics', [
                'id' => $clinic->id,
                'timezone' => 'America/Manaus',
            ]);
        });

        it('expõe os três campos como fillable (sem MassAssignmentException)', function (): void {
            $clinic = new Clinic;

            expect($clinic->getFillable())
                ->toContain('timezone')
                ->toContain('opening_time')
                ->toContain('closing_time');
        });
    });

    describe('factory', function (): void {
        it('gera os defaults previsíveis quando nenhum valor é informado', function (): void {
            $clinic = Clinic::factory()->create()->fresh();

            expect($clinic->timezone)->toBe('America/Sao_Paulo')
                ->and(hhmm($clinic->opening_time))->toBe('08:00')
                ->and(hhmm($clinic->closing_time))->toBe('18:00');
        });

        it('permite sobrescrever os defaults com valores custom', function (): void {
            $clinic = Clinic::factory()->create([
                'timezone' => 'Europe/Lisbon',
                'opening_time' => '09:00',
                'closing_time' => '17:00',
            ])->fresh();

            expect($clinic->timezone)->toBe('Europe/Lisbon')
                ->and(hhmm($clinic->opening_time))->toBe('09:00')
                ->and(hhmm($clinic->closing_time))->toBe('17:00');
        });
    });
});
