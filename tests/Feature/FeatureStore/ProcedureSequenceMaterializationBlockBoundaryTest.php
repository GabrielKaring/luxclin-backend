<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\ProcedureSequence;
use App\Models\User;
use App\Services\Ml\FeatureMaterializationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

const BLOCK_BOUNDARY_BIRTH_DATE = '1995-01-01';
const BLOCK_BOUNDARY_CHUNK_SIZE = 1000;

function blockBoundaryClientId(int $index): string
{
    return sprintf('00000000-0000-4000-8000-%012d', $index);
}

function blockBoundaryProfessionalId(int $index): string
{
    return sprintf('00000000-0000-4000-9000-%012d', $index);
}

function insertBlockBoundaryClients(Clinic $clinic, int $count, CarbonImmutable $createdAt): void
{
    $roleId = Role::query()->where('name', 'client')->where('guard_name', 'api')->value('id');
    $timestamp = $createdAt->toDateTimeString();

    $users = [];
    $professionals = [];
    $roles = [];

    for ($i = 1; $i <= $count; $i++) {
        $id = blockBoundaryClientId($i);

        $users[] = [
            'id' => $id,
            'clinic_id' => $clinic->id,
            'name' => "Cliente {$i}",
            'birth_date' => BLOCK_BOUNDARY_BIRTH_DATE,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];

        $professionals[] = [
            'id' => blockBoundaryProfessionalId($i),
            'clinic_id' => $clinic->id,
            'name' => "Profissional {$i}",
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];

        $roles[] = [
            'role_id' => $roleId,
            'model_type' => User::class,
            'model_uuid' => $id,
            'clinic_id' => $clinic->id,
        ];
    }

    foreach (array_chunk($users, 500) as $chunk) {
        DB::table('users')->insert($chunk);
    }

    foreach (array_chunk($professionals, 500) as $chunk) {
        DB::table('users')->insert($chunk);
    }

    foreach (array_chunk($roles, 500) as $chunk) {
        DB::table('model_has_roles')->insert($chunk);
    }
}

/**
 * @param  list<int>  $clientIndexes
 */
function insertBlockBoundaryVisit(
    Clinic $clinic,
    array $clientIndexes,
    Procedure $procedure,
    CarbonImmutable $startsAt,
): void {
    $timestamp = now()->toDateTimeString();

    $rows = array_map(fn (int $index): array => [
        'id' => (string) Str::uuid(),
        'clinic_id' => $clinic->id,
        'client_id' => blockBoundaryClientId($index),
        'professional_id' => blockBoundaryProfessionalId($index),
        'procedure_id' => $procedure->id,
        'starts_at' => $startsAt->toDateTimeString(),
        'ends_at' => $startsAt->addMinutes(30)->toDateTimeString(),
        'status' => AppointmentStatus::Completed->value,
        'price' => 100,
        'created_at' => $timestamp,
        'updated_at' => $timestamp,
    ], $clientIndexes);

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('appointments')->insert($chunk);
    }
}

it('acumula coorte e contagens corretamente quando ela atravessa o corte de bloco de mil clientes', function (): void {
    $featureDate = CarbonImmutable::parse('2026-06-15');
    $anchor = $featureDate->subDays(300)->setTime(10, 0);
    $clinic = Clinic::factory()->create();
    $procedureX = Procedure::factory()->create(['clinic_id' => $clinic->id]);
    $procedureY = Procedure::factory()->create(['clinic_id' => $clinic->id]);
    $procedureZ = Procedure::factory()->create(['clinic_id' => $clinic->id]);

    $totalClients = BLOCK_BOUNDARY_CHUNK_SIZE + 1;
    insertBlockBoundaryClients($clinic, $totalClients, $anchor->subDays(30));

    $boundaryIndexes = [BLOCK_BOUNDARY_CHUNK_SIZE, BLOCK_BOUNDARY_CHUNK_SIZE + 1];
    $fillerIndexes = range(1, BLOCK_BOUNDARY_CHUNK_SIZE - 1);

    insertBlockBoundaryVisit($clinic, $fillerIndexes, $procedureZ, $anchor);
    insertBlockBoundaryVisit($clinic, $fillerIndexes, $procedureZ, $anchor->addDays(10));
    insertBlockBoundaryVisit($clinic, $boundaryIndexes, $procedureX, $anchor);
    insertBlockBoundaryVisit($clinic, $boundaryIndexes, $procedureY, $anchor->addDays(10));

    app(FeatureMaterializationService::class)->materializeForClinic($clinic->id, $featureDate, minHistoryDays: 0);

    $row = ProcedureSequence::query()
        ->where('clinic_id', $clinic->id)
        ->whereDate('feature_date', $featureDate->toDateString())
        ->whereNull('age_band')
        ->where('procedure_id', $procedureX->id)
        ->first();

    expect($row)->not->toBeNull()
        ->and($row->cohort_size)->toBe(2)
        ->and($row->band_size)->toBe($totalClients)
        ->and($row->next_procedures)->toEqual([
            [
                'procedure_id' => $procedureY->id,
                'patients_count' => 2,
                'band_count' => 2,
                'days_p25' => 10.0,
                'days_median' => 10.0,
                'days_p75' => 10.0,
            ],
        ]);
});
