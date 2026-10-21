<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClinicalRecordStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\ClinicalRecordRepositoryInterface;
use App\Repositories\Eloquent\ClinicalRecordRepository;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

uses(TruncatesDatabase::class);

const RECORD_RACE_LOCK_NOT_AVAILABLE = '55P03';
const RECORD_RACE_ORIGINAL_NOTES = 'Evolução registrada na sessão.';

function recordRaceMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function recordRaceRivalWrites(string $recordId, array $changes): ?string
{
    try {
        $rival = DB::connection('concurrent');
        $rival->statement("set lock_timeout = '500ms'");
        $rival->table('clinical_records')->where('id', $recordId)->update($changes);

        return null;
    } catch (QueryException $e) {
        return (string) ($e->errorInfo[0] ?? $e->getCode());
    }
}

function recordRaceFinalizedRow(): array
{
    return ['status' => ClinicalRecordStatus::Finalized->value, 'finalized_at' => '2026-01-05 09:00:00'];
}

function recordRaceRivalWritesAt(string $hook, array $changes, stdClass $outcome): void
{
    app()->bind(ClinicalRecordRepositoryInterface::class, fn () => new class($hook, $changes, $outcome) extends ClinicalRecordRepository
    {
        public function __construct(
            private readonly string $hook,
            private readonly array $changes,
            private readonly stdClass $outcome,
        ) {}

        public function find(string $id): ClinicalRecord
        {
            $record = parent::find($id);
            $this->race('find', $id);

            return $record;
        }

        public function update(ClinicalRecord $record, array $data): ClinicalRecord
        {
            $this->race('update', $record->id);

            return parent::update($record, $data);
        }

        private function race(string $at, string $id): void
        {
            if ($at !== $this->hook || $this->outcome->raced) {
                return;
            }

            $this->outcome->raced = true;
            $this->outcome->rivalError = recordRaceRivalWrites($id, $this->changes);
        }
    });
}

function recordRaceOutcome(): stdClass
{
    $outcome = new stdClass;
    $outcome->raced = false;
    $outcome->rivalError = 'não disputou';

    return $outcome;
}

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('O FOR UPDATE só serializa de verdade no PostgreSQL.');
    }

    config(['database.connections.concurrent' => config('database.connections.pgsql')]);

    $this->clinic = Clinic::factory()->create(['uses_commission' => true]);
    $this->professional = recordRaceMember($this->clinic, 'professional');
    $this->client = recordRaceMember($this->clinic, 'client');

    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => 'percentage',
        'commission_value' => 10.00,
    ]);

    $startsAt = CarbonImmutable::parse('2026-01-05 08:00:00');

    $this->appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedure->id,
        'status' => AppointmentStatus::InProgress,
        'price' => 200.00,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
    ]);

    $this->record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'notes' => RECORD_RACE_ORIGINAL_NOTES,
    ]);

    Passport::actingAs($this->professional);
});

describe('estado mudado por outra requisição entre a autorização e a gravação', function (): void {
    it('recusa a finalização com 422 sob notes quando a evolução foi apagada, sem concluir o atendimento nem creditar comissão', function (): void {
        $outcome = recordRaceOutcome();
        recordRaceRivalWritesAt('find', ['notes' => null], $outcome);

        $this->postJson("/api/v1/records/{$this->record->id}/finalize")
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.notes', ['Registre a evolução da sessão antes de finalizar.']);

        expect($outcome->rivalError)->toBeNull()
            ->and($this->record->fresh())
            ->status->toBe(ClinicalRecordStatus::Draft)
            ->finalized_at->toBeNull()
            ->and($this->appointment->fresh()->status)->toBe(AppointmentStatus::InProgress);

        $this->assertDatabaseCount('commissions', 0);
    });

    it('responde 409 à segunda finalização sem concluir o atendimento nem creditar outra comissão', function (): void {
        $outcome = recordRaceOutcome();
        recordRaceRivalWritesAt('find', recordRaceFinalizedRow(), $outcome);

        $this->postJson("/api/v1/records/{$this->record->id}/finalize")
            ->assertStatus(409)
            ->assertJsonPath('code', 'RESOURCE_CONFLICT');

        expect($outcome->rivalError)->toBeNull()
            ->and($this->appointment->fresh()->status)->toBe(AppointmentStatus::InProgress);

        $this->assertDatabaseCount('commissions', 0);
    });

    it('responde 409 à edição de prontuário recém-finalizado sem alterar a evolução', function (): void {
        $outcome = recordRaceOutcome();
        recordRaceRivalWritesAt('find', recordRaceFinalizedRow(), $outcome);

        $this->putJson("/api/v1/records/{$this->record->id}", ['notes' => 'Edição que chegou atrasada.'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'RESOURCE_CONFLICT');

        expect($outcome->rivalError)->toBeNull()
            ->and($this->record->fresh()->notes)->toBe(RECORD_RACE_ORIGINAL_NOTES);
    });
});

it('trava a linha do prontuário até gravar, barrando a requisição rival que mexeria nele', function (array $rivalChanges, Closure $send, Closure $assertRecord): void {
    $outcome = recordRaceOutcome();
    recordRaceRivalWritesAt('update', $rivalChanges, $outcome);

    $send($this)->assertOk();

    expect($outcome->rivalError)->toBe(RECORD_RACE_LOCK_NOT_AVAILABLE);

    $assertRecord($this->record->fresh());
})->with([
    'finalização contra quem apaga a evolução' => [
        ['notes' => null],
        fn (TestCase $test): TestResponse => $test->postJson("/api/v1/records/{$test->record->id}/finalize"),
        fn (ClinicalRecord $record) => expect($record)
            ->status->toBe(ClinicalRecordStatus::Finalized)
            ->notes->toBe(RECORD_RACE_ORIGINAL_NOTES),
    ],
    'edição contra quem finaliza' => [
        recordRaceFinalizedRow(),
        fn (TestCase $test): TestResponse => $test->putJson("/api/v1/records/{$test->record->id}", ['notes' => 'Evolução revisada.']),
        fn (ClinicalRecord $record) => expect($record)
            ->status->toBe(ClinicalRecordStatus::Draft)
            ->notes->toBe('Evolução revisada.'),
    ],
]);
