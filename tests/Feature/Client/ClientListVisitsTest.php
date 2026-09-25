<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const LIST_CLINIC_TZ = 'America/Sao_Paulo';

function listMember(string $clinicId, string $role, array $attrs = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, 'is_active' => true, ...$attrs]);
    $user->assignRole($role);

    return $user;
}

function listVisit(User $client, User $professional, AppointmentStatus $status, CarbonImmutable $start, ?string $clinicId = null): Appointment
{
    return Appointment::factory()->create([
        'clinic_id' => $clinicId ?? $client->clinic_id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinicId ?? $client->clinic_id])->id,
        'starts_at' => $start,
        'ends_at' => $start->addMinutes(20),
        'status' => $status,
    ]);
}

function localInstant(string $datetime): CarbonImmutable
{
    return CarbonImmutable::parse($datetime, LIST_CLINIC_TZ)->utc();
}

function listedClient(array $items, User $client): array
{
    return collect($items)->firstWhere('id', $client->id);
}

beforeEach(function (): void {
    $this->travelTo(localInstant('2026-09-25 22:00:00'));

    $this->clinic = Clinic::factory()->create(['timezone' => LIST_CLINIC_TZ]);
    $this->admin = listMember($this->clinic->id, 'admin');
    $this->professional = listMember($this->clinic->id, 'professional');
});

describe('GET /api/v1/clients — sessões e última visita', function (): void {
    it('conta só os concluídos não excluídos, com a última visita em ISO UTC igual à do resumo, e zera quem não tem concluído', function (): void {
        $patient = listMember($this->clinic->id, 'client', ['name' => 'Ana']);
        listVisit($patient, $this->professional, AppointmentStatus::Completed, CarbonImmutable::parse('2026-06-01 13:00:00', 'UTC'));
        listVisit($patient, $this->professional, AppointmentStatus::Completed, CarbonImmutable::parse('2026-07-10 14:15:00', 'UTC'));
        listVisit($patient, $this->professional, AppointmentStatus::Cancelled, CarbonImmutable::parse('2026-08-01 13:00:00', 'UTC'));
        listVisit($patient, $this->professional, AppointmentStatus::Pending, CarbonImmutable::parse('2026-08-02 13:00:00', 'UTC'));
        listVisit($patient, $this->professional, AppointmentStatus::Completed, CarbonImmutable::parse('2026-08-03 13:00:00', 'UTC'))->delete();

        $withoutCompleted = listMember($this->clinic->id, 'client', ['name' => 'Bia']);
        listVisit($withoutCompleted, $this->professional, AppointmentStatus::Cancelled, CarbonImmutable::parse('2026-07-01 13:00:00', 'UTC'));

        Passport::actingAs($this->admin);

        $items = $this->getJson('/api/v1/clients')->assertOk()->json('data');
        $summary = $this->getJson("/api/v1/clients/{$patient->id}/summary")->assertOk()->json('data');

        expect(listedClient($items, $patient))
            ->completed_sessions->toBe(2)
            ->last_visit->toBe('2026-07-10T14:15:00.000000Z')
            ->and(listedClient($items, $patient)['completed_sessions'])->toBe($summary['completed_sessions'])
            ->and(listedClient($items, $patient)['last_visit'])->toBe($summary['last_visit'])
            ->and(listedClient($items, $withoutCompleted))
            ->completed_sessions->toBe(0)
            ->last_visit->toBeNull();
    });

    it('não soma nos agregados atendimento do mesmo paciente registrado em outra clínica', function (): void {
        $patient = listMember($this->clinic->id, 'client');
        listVisit($patient, $this->professional, AppointmentStatus::Completed, CarbonImmutable::parse('2026-06-01 13:00:00', 'UTC'));

        $otherClinic = Clinic::factory()->create();
        listVisit($patient, listMember($otherClinic->id, 'professional'), AppointmentStatus::Completed, CarbonImmutable::parse('2026-09-20 13:00:00', 'UTC'), $otherClinic->id);

        Passport::actingAs($this->admin);

        expect(listedClient($this->getJson('/api/v1/clients')->assertOk()->json('data'), $patient))
            ->completed_sessions->toBe(1)
            ->last_visit->toBe('2026-06-01T13:00:00.000000Z')
            ->is_new->toBeFalse();
    });

    it('mantém o número de consultas constante com o volume de pacientes, em mais de uma página', function (): void {
        $countQueries = function (string $url): int {
            Passport::actingAs($this->admin);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $seed = function (int $patients): void {
            foreach (range(1, $patients) as $_) {
                $patient = listMember($this->clinic->id, 'client');
                $professional = listMember($this->clinic->id, 'professional');
                listVisit($patient, $professional, AppointmentStatus::Completed, CarbonImmutable::parse('2026-06-01 13:00:00', 'UTC'));
                listVisit($patient, $professional, AppointmentStatus::Completed, CarbonImmutable::parse('2026-09-20 13:00:00', 'UTC'));
            }
        };

        $seed(1);
        $countQueries('/api/v1/clients');
        $baseline = $countQueries('/api/v1/clients');

        $seed(19);

        expect($countQueries('/api/v1/clients'))->toBe($baseline)
            ->and($countQueries('/api/v1/clients?page=2'))->toBe($baseline);
    });
});

describe('GET /api/v1/clients — selo de paciente novo', function (): void {
    it('decide is_new pela primeira sessão concluída e, sem ela, pelo cadastro', function (?string $firstCompletedLocal, string $createdLocal, bool $expected): void {
        $patient = listMember($this->clinic->id, 'client', ['created_at' => localInstant($createdLocal)]);
        listVisit($patient, $this->professional, AppointmentStatus::Cancelled, localInstant('2026-09-20 10:00:00'));

        if ($firstCompletedLocal !== null) {
            listVisit($patient, $this->professional, AppointmentStatus::Completed, localInstant($firstCompletedLocal));
            listVisit($patient, $this->professional, AppointmentStatus::Completed, localInstant('2026-09-24 10:00:00'));
        }

        Passport::actingAs($this->admin);

        expect(listedClient($this->getJson('/api/v1/clients')->assertOk()->json('data'), $patient)['is_new'])->toBe($expected);
    })->with([
        'primeira concluída recente e cadastro antigo' => ['2026-09-10 10:00:00', '2025-01-10 10:00:00', true],
        'sem concluída e cadastro recente' => [null, '2026-09-10 10:00:00', true],
        'sem concluída e cadastro antigo' => [null, '2025-01-10 10:00:00', false],
        'primeira concluída antiga e cadastro recente' => ['2026-05-10 10:00:00', '2026-09-20 10:00:00', false],
    ]);

    it('inclui o 30º dia antes de hoje e exclui o 31º contando no fuso da clínica, não em UTC', function (): void {
        $inside = listMember($this->clinic->id, 'client', ['created_at' => localInstant('2025-01-10 10:00:00')]);
        listVisit($inside, $this->professional, AppointmentStatus::Completed, localInstant('2026-08-26 00:00:00'));

        $outside = listMember($this->clinic->id, 'client', ['created_at' => localInstant('2025-01-10 10:00:00')]);
        listVisit($outside, $this->professional, AppointmentStatus::Completed, localInstant('2026-08-25 23:30:00'));

        Passport::actingAs($this->admin);

        $items = $this->getJson('/api/v1/clients')->assertOk()->json('data');

        expect(listedClient($items, $inside)['is_new'])->toBeTrue()
            ->and(listedClient($items, $outside)['is_new'])->toBeFalse();
    });
});

it('GET /api/v1/clients/{client} devolve exatamente as chaves do cadastro, sem os campos da listagem', function (): void {
    $patient = listMember($this->clinic->id, 'client');
    listVisit($patient, $this->professional, AppointmentStatus::Completed, CarbonImmutable::parse('2026-09-20 13:00:00', 'UTC'));

    Passport::actingAs($this->admin);

    expect(array_keys($this->getJson("/api/v1/clients/{$patient->id}")->assertOk()->json('data')))->toEqualCanonicalizing([
        'id', 'full_name', 'cpf', 'phone', 'email', 'birth_date', 'age', 'gender', 'notes',
        'guardian_name', 'guardian_cpf', 'is_active', 'is_vip', 'created_at', 'updated_at',
    ]);
});
