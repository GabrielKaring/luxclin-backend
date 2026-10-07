<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function dropLegacyEquipmentColumnsMigration(): Migration
{
    return require database_path('migrations/2026_10_07_000002_drop_equipment_id_from_appointments_and_procedures.php');
}

function pgConstraintExists(string $name): bool
{
    return DB::table('pg_constraint')->where('conname', $name)->exists();
}

/**
 * @return array{nullable: bool, foreign_table: ?string}|null
 */
function legacyEquipmentColumn(string $table): ?array
{
    $column = collect(Schema::getColumns($table))->firstWhere('name', 'equipment_id');

    if ($column === null) {
        return null;
    }

    $foreignKey = collect(Schema::getForeignKeys($table))->first(fn (array $key): bool => $key['columns'] === ['equipment_id']);

    return ['nullable' => $column['nullable'], 'foreign_table' => $foreignKey['foreign_table'] ?? null];
}

describe('migration que tira equipment_id de agendamentos e procedimentos', function (): void {
    beforeEach(function (): void {
        dropLegacyEquipmentColumnsMigration()->down();
    });

    it('o down devolve as colunas nullable com FK para equipment e a exclusão antiga por equipamento', function (): void {
        expect(legacyEquipmentColumn('appointments'))->toBe(['nullable' => true, 'foreign_table' => 'equipment'])
            ->and(legacyEquipmentColumn('procedures'))->toBe(['nullable' => true, 'foreign_table' => 'equipment'])
            ->and(pgConstraintExists('appointments_equipment_no_overlap'))->toBeTrue();
    });

    it('o up remove as colunas com as FKs e a exclusão antiga, mantendo a exclusão da tabela de reserva', function (): void {
        dropLegacyEquipmentColumnsMigration()->up();

        expect(legacyEquipmentColumn('appointments'))->toBeNull()
            ->and(legacyEquipmentColumn('procedures'))->toBeNull()
            ->and(pgConstraintExists('appointments_equipment_no_overlap'))->toBeFalse()
            ->and(pgConstraintExists('appointment_equipment_no_overlap'))->toBeTrue();
    });
});
