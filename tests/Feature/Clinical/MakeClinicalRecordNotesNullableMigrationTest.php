<?php

declare(strict_types=1);

use App\Models\ClinicalRecord;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function clinicalNotesNullableMigration(): Migration
{
    return require database_path('migrations/2026_10_21_000001_make_notes_nullable_on_clinical_records_table.php');
}

function clinicalNotesColumnIsNullable(): bool
{
    return collect(Schema::getColumns('clinical_records'))->firstWhere('name', 'notes')['nullable'];
}

function clinicalNotesOf(ClinicalRecord $record): ?string
{
    return DB::table('clinical_records')->where('id', $record->id)->value('notes');
}

describe('migration que torna a evolução do prontuário opcional', function (): void {
    it('o down troca a evolução nula por vazia, preserva a escrita e volta a exigir a coluna', function (): void {
        $blank = ClinicalRecord::factory()->create(['notes' => null]);
        $written = ClinicalRecord::factory()->create(['notes' => 'Evolução registrada.']);

        clinicalNotesNullableMigration()->down();

        expect(clinicalNotesColumnIsNullable())->toBeFalse()
            ->and(clinicalNotesOf($blank))->toBe('')
            ->and(clinicalNotesOf($written))->toBe('Evolução registrada.');

        expect(fn () => DB::table('clinical_records')->where('id', $written->id)->update(['notes' => null]))
            ->toThrow(QueryException::class);
    });
});
