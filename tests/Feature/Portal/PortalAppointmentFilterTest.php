<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PortalFixtures;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    PortalFixtures::boot($this);
});

function portalAppointmentAt(
    string $startsAt,
    AppointmentStatus $status = AppointmentStatus::Pending,
    ?Procedure $procedure = null,
    ?User $client = null,
    ?User $professional = null,
): Appointment {
    /** @var TestCase $test */
    $test = test();

    $start = Carbon::parse($startsAt);

    return Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => ($client ?? $test->client)->id,
        'professional_id' => ($professional ?? $test->professional)->id,
        'procedure_id' => ($procedure ?? $test->procedure)->id,
        'starts_at' => $start,
        'ends_at' => $start->copy()->addHour(),
        'status' => $status,
    ]);
}

function portalExtraProfessional(): User
{
    /** @var TestCase $test */
    $test = test();

    app(PermissionRegistrar::class)->setPermissionsTeamId($test->clinic->id);

    $professional = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
    $professional->assignRole('professional');

    PortalFixtures::enableProfessional($test->procedure, $professional);

    return $professional;
}

function portalAppointmentAtWithId(string $id, string $startsAt, User $professional): Appointment
{
    /** @var TestCase $test */
    $test = test();

    $start = Carbon::parse($startsAt);

    return Appointment::factory()->create([
        'id' => $id,
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $professional->id,
        'procedure_id' => $test->procedure->id,
        'starts_at' => $start,
        'ends_at' => $start->copy()->addHour(),
        'status' => AppointmentStatus::Pending,
    ]);
}

function portalListedIds(array $json): array
{
    return array_column($json['data']['data'], 'id');
}

// ─── Recorte temporal (scope) ────────────────────────────────────────────────

it('devolve em scope=upcoming apenas os agendamentos futuros, do próximo em diante', function (): void {
    portalAppointmentAt('2026-09-01 09:00:00');
    $emBreve = portalAppointmentAt('2026-09-10 09:00:00');
    $maisTarde = portalAppointmentAt('2026-09-20 09:00:00');

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments?scope=upcoming')->assertOk();

    expect(portalListedIds($response->json()))->toBe([$emBreve->id, $maisTarde->id]);
});

it('devolve em scope=past apenas os agendamentos já ocorridos, do mais recente para o mais antigo', function (): void {
    $antigo = portalAppointmentAt('2026-09-01 09:00:00');
    $recente = portalAppointmentAt('2026-09-07 09:00:00');
    portalAppointmentAt('2026-09-20 09:00:00');

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments?scope=past')->assertOk();

    expect(portalListedIds($response->json()))->toBe([$recente->id, $antigo->id]);
});

it('devolve sem scope todos os agendamentos, do mais recente para o mais antigo', function (): void {
    $antigo = portalAppointmentAt('2026-09-01 09:00:00');
    $futuro = portalAppointmentAt('2026-09-20 09:00:00');
    $recente = portalAppointmentAt('2026-09-07 09:00:00');

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments')->assertOk();

    expect(portalListedIds($response->json()))->toBe([$futuro->id, $recente->id, $antigo->id]);
});

it('mostra ao titular o agendamento passado com o nome do profissional já desligado', function (): void {
    $atendido = portalAppointmentAt('2026-09-01 09:00:00', AppointmentStatus::Completed);
    $this->professional->delete();

    Passport::actingAs($this->client);

    $this->getJson('/api/v1/portal/appointments?scope=past')
        ->assertOk()
        ->assertJsonPath('data.data.0.id', $atendido->id)
        ->assertJsonPath('data.data.0.professional.name', $this->professional->name);
});

it('trata como futuro o agendamento que começa exatamente agora e como passado o que começou um segundo atrás', function (): void {
    $agora = portalAppointmentAt('2026-09-09 12:00:00');
    $recemComecado = portalAppointmentAt('2026-09-09 11:59:59', professional: portalExtraProfessional());

    Passport::actingAs($this->client);

    $futuros = $this->getJson('/api/v1/portal/appointments?scope=upcoming')->assertOk();
    $passados = $this->getJson('/api/v1/portal/appointments?scope=past')->assertOk();

    expect(portalListedIds($futuros->json()))->toBe([$agora->id])
        ->and(portalListedIds($passados->json()))->toBe([$recemComecado->id]);
});

// ─── Situação (status) como eixo independente ────────────────────────────────

it('filtra por status sem scope atravessando passado e futuro', function (): void {
    $futuroCancelado = portalAppointmentAt('2026-09-12 09:00:00', AppointmentStatus::Cancelled);
    $passadoCancelado = portalAppointmentAt('2026-09-01 09:00:00', AppointmentStatus::Cancelled);
    portalAppointmentAt('2026-09-05 09:00:00', AppointmentStatus::Completed);

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments?status=cancelled')->assertOk();

    expect(portalListedIds($response->json()))->toBe([$futuroCancelado->id, $passadoCancelado->id]);
});

// ─── Procedimento ────────────────────────────────────────────────────────────

it('combina procedimento, recorte temporal e situação num único filtro', function (): void {
    $alvoProcedimento = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
        'available_online' => true,
    ]);

    $alvo = portalAppointmentAt('2026-09-02 09:00:00', AppointmentStatus::Completed, $alvoProcedimento);
    // Cada linha abaixo diverge do alvo em exatamente um eixo.
    portalAppointmentAt('2026-09-03 09:00:00', AppointmentStatus::Pending, $alvoProcedimento);
    portalAppointmentAt('2026-09-04 09:00:00', AppointmentStatus::Completed);
    portalAppointmentAt('2026-09-15 09:00:00', AppointmentStatus::Completed, $alvoProcedimento);

    Passport::actingAs($this->client);

    $response = $this
        ->getJson("/api/v1/portal/appointments?scope=past&status=completed&procedure_id={$alvoProcedimento->id}")
        ->assertOk();

    expect(portalListedIds($response->json()))->toBe([$alvo->id]);
});

it('recusa procedimento de outra clínica', function (): void {
    $procedimentoDeFora = Procedure::factory()->create([
        'clinic_id' => Clinic::factory()->create()->id,
        'duration_minutes' => 60,
        'available_online' => true,
    ]);

    Passport::actingAs($this->client);

    $response = $this->getJson("/api/v1/portal/appointments?procedure_id={$procedimentoDeFora->id}")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('procedure_id', 'details');

    expect($response->json('details.procedure_id'))
        ->toContain('O registro informado não pertence à sua clínica.');
});

// ─── Validação dos parâmetros ────────────────────────────────────────────────

it('recusa valores fora do contrato nos filtros', function (string $query, string $campo): void {
    Passport::actingAs($this->client);

    $this->getJson("/api/v1/portal/appointments?{$query}")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors($campo, 'details');
})->with([
    'recorte temporal inexistente' => ['scope=ontem', 'scope'],
    'situação inexistente' => ['status=finalizado', 'status'],
    'procedimento que não é uuid' => ['procedure_id=nao-e-uuid', 'procedure_id'],
    'página com zero itens' => ['per_page=0', 'per_page'],
    'página acima do teto' => ['per_page=51', 'per_page'],
    'itens por página não numérico' => ['per_page=todos', 'per_page'],
]);

// ─── Filtro em branco não filtra ─────────────────────────────────────────────

it('ignora os filtros enviados em branco e devolve todas as situações, passados, futuros e procedimentos, 15 por página', function (): void {
    $outro = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    $passadoConcluido = portalAppointmentAt('2026-09-01 09:00:00', AppointmentStatus::Completed);
    $futuroDoOutro = portalAppointmentAt('2026-09-20 09:00:00', procedure: $outro);

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments?scope=&status=&procedure_id=&per_page=')
        ->assertOk()
        ->assertJsonPath('data.per_page', 15);

    expect(portalListedIds($response->json()))->toBe([$futuroDoOutro->id, $passadoConcluido->id]);
});

// ─── Paginação ───────────────────────────────────────────────────────────────

it('respeita o per_page informado', function (): void {
    portalAppointmentAt('2026-09-10 09:00:00');
    portalAppointmentAt('2026-09-11 09:00:00');
    portalAppointmentAt('2026-09-12 09:00:00');

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments?per_page=2')
        ->assertOk()
        ->assertJsonPath('data.per_page', 2)
        ->assertJsonPath('data.total', 3)
        ->assertJsonPath('data.last_page', 2);

    expect($response->json('data.data'))->toHaveCount(2);
});

it('aceita o teto de 50 itens por página', function (): void {
    Passport::actingAs($this->client);

    $this->getJson('/api/v1/portal/appointments?per_page=50')
        ->assertOk()
        ->assertJsonPath('data.per_page', 50);
});

it('desempata agendamentos de mesmo horário por id, sem repetir nem perder entre páginas', function (): void {
    $outroProfissional = portalExtraProfessional();

    $idMenor = '01900000-0000-7000-8000-0000000000aa';
    $idMaior = '01900000-0000-7000-8000-0000000000bb';

    // O de id maior entra primeiro de propósito: sem desempate explícito o
    // banco devolve os empates na ordem de inserção, e a página 1 traz o
    // registro que deveria estar na página 2.
    portalAppointmentAtWithId($idMaior, '2026-09-12 09:00:00', $this->professional);
    portalAppointmentAtWithId($idMenor, '2026-09-12 09:00:00', $outroProfissional);

    Passport::actingAs($this->client);

    $paginaUm = $this->getJson('/api/v1/portal/appointments?per_page=1&page=1')
        ->assertOk()
        ->assertJsonPath('data.total', 2);
    $paginaDois = $this->getJson('/api/v1/portal/appointments?per_page=1&page=2')
        ->assertOk()
        ->assertJsonPath('data.total', 2);

    expect(portalListedIds($paginaUm->json()))->toBe([$idMenor])
        ->and(portalListedIds($paginaDois->json()))->toBe([$idMaior]);
});

// ─── Isolamento por cliente ──────────────────────────────────────────────────

it('nunca devolve agendamento de outro cliente da mesma clínica', function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $outroCliente = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $outroCliente->assignRole('client');

    portalAppointmentAt('2026-09-12 09:00:00', AppointmentStatus::Pending, null, $outroCliente);
    portalAppointmentAt('2026-09-02 09:00:00', AppointmentStatus::Completed, null, $outroCliente);

    Passport::actingAs($this->client);

    $this->getJson('/api/v1/portal/appointments')
        ->assertOk()
        ->assertJsonPath('data.total', 0);
});

it('nunca devolve agendamento de cliente de outra clínica ao filtrar por procedimento', function (): void {
    $outraClinica = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($outraClinica->id);
    $clienteDeFora = User::factory()->create(['clinic_id' => $outraClinica->id, 'is_active' => true]);
    $clienteDeFora->assignRole('client');
    $profissionalDeFora = User::factory()->create(['clinic_id' => $outraClinica->id, 'is_active' => true]);
    $profissionalDeFora->assignRole('professional');
    $procedimentoDeFora = Procedure::factory()->create([
        'clinic_id' => $outraClinica->id,
        'duration_minutes' => 60,
        'available_online' => true,
    ]);

    Appointment::factory()->create([
        'clinic_id' => $outraClinica->id,
        'client_id' => $clienteDeFora->id,
        'professional_id' => $profissionalDeFora->id,
        'procedure_id' => $procedimentoDeFora->id,
        'starts_at' => Carbon::parse('2026-09-12 09:00:00'),
        'ends_at' => Carbon::parse('2026-09-12 10:00:00'),
        'status' => AppointmentStatus::Pending,
    ]);

    Passport::actingAs($this->client);

    $this->getJson('/api/v1/portal/appointments?scope=upcoming')
        ->assertOk()
        ->assertJsonPath('data.total', 0);
});
