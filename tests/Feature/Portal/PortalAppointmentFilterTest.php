<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\OnboardingStep;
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

it('trata como futuro o agendamento que começa exatamente agora', function (): void {
    $agora = portalAppointmentAt('2026-09-09 12:00:00');

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments?scope=upcoming')->assertOk();

    expect(portalListedIds($response->json()))->toBe([$agora->id]);
});

it('não devolve em scope=past o agendamento que começa exatamente agora', function (): void {
    portalAppointmentAt('2026-09-09 12:00:00');

    Passport::actingAs($this->client);

    $this->getJson('/api/v1/portal/appointments?scope=past')
        ->assertOk()
        ->assertJsonPath('data.total', 0);
});

it('trata como passado o agendamento que começou um segundo atrás', function (): void {
    $recemComecado = portalAppointmentAt('2026-09-09 11:59:59');

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments?scope=past')->assertOk();

    expect(portalListedIds($response->json()))->toBe([$recemComecado->id]);
});

// ─── Situação (status) como eixo independente ────────────────────────────────

it('exclui de scope=past com status=completed o atendimento passado que ninguém fechou', function (): void {
    $realizado = portalAppointmentAt('2026-09-05 09:00:00', AppointmentStatus::Completed);
    portalAppointmentAt('2026-09-07 09:00:00', AppointmentStatus::Pending);

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments?scope=past&status=completed')->assertOk();

    expect(portalListedIds($response->json()))->toBe([$realizado->id]);
});

it('combina status com scope=upcoming sem trazer futuro de outra situação', function (): void {
    $confirmado = portalAppointmentAt('2026-09-11 09:00:00', AppointmentStatus::Confirmed);
    portalAppointmentAt('2026-09-12 09:00:00', AppointmentStatus::Pending);
    portalAppointmentAt('2026-09-01 09:00:00', AppointmentStatus::Confirmed);

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments?scope=upcoming&status=confirmed')->assertOk();

    expect(portalListedIds($response->json()))->toBe([$confirmado->id]);
});

it('filtra por status sem scope atravessando passado e futuro', function (): void {
    $futuroCancelado = portalAppointmentAt('2026-09-12 09:00:00', AppointmentStatus::Cancelled);
    $passadoCancelado = portalAppointmentAt('2026-09-01 09:00:00', AppointmentStatus::Cancelled);
    portalAppointmentAt('2026-09-05 09:00:00', AppointmentStatus::Completed);

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments?status=cancelled')->assertOk();

    expect(portalListedIds($response->json()))->toBe([$futuroCancelado->id, $passadoCancelado->id]);
});

// ─── Procedimento ────────────────────────────────────────────────────────────

it('restringe a listagem ao procedimento informado', function (): void {
    $outroProcedimento = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
        'available_online' => true,
    ]);

    $doProcedimento = portalAppointmentAt('2026-09-12 09:00:00', AppointmentStatus::Pending, $outroProcedimento);
    portalAppointmentAt('2026-09-13 09:00:00');

    Passport::actingAs($this->client);

    $response = $this->getJson("/api/v1/portal/appointments?procedure_id={$outroProcedimento->id}")->assertOk();

    expect(portalListedIds($response->json()))->toBe([$doProcedimento->id]);
});

it('combina procedimento, recorte temporal e situação num único filtro', function (): void {
    $alvoProcedimento = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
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

it('recusa procedure_id que não é uuid', function (): void {
    Passport::actingAs($this->client);

    $this->getJson('/api/v1/portal/appointments?procedure_id=nao-e-uuid')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('procedure_id', 'details');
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
    'recorte temporal com caixa trocada' => ['scope=UPCOMING', 'scope'],
    'situação inexistente' => ['status=finalizado', 'status'],
    'situação com caixa trocada' => ['status=PENDING', 'status'],
    'situação com o rótulo em português' => ['status=pendente', 'status'],
    'página com zero itens' => ['per_page=0', 'per_page'],
    'página acima do teto' => ['per_page=51', 'per_page'],
    'itens por página negativo' => ['per_page=-1', 'per_page'],
    'itens por página não numérico' => ['per_page=todos', 'per_page'],
]);

// ─── Cadastro da clínica inacabado ───────────────────────────────────────────

it('recusa o histórico ao cliente de clínica que ainda não concluiu o cadastro', function (): void {
    PortalFixtures::boot($this, ['onboarding_step' => OnboardingStep::ClinicSetup]);

    portalAppointmentAt('2026-09-10 09:00:00');

    Passport::actingAs($this->client);

    $this->getJson('/api/v1/portal/appointments?scope=upcoming')
        ->assertForbidden()
        ->assertJsonPath('code', 'ONBOARDING_INCOMPLETE');
});

// ─── Filtro em branco não filtra ─────────────────────────────────────────────

it('ignora o filtro de situação enviado em branco e devolve todas as situações', function (): void {
    $pendente = portalAppointmentAt('2026-09-10 09:00:00');
    $concluido = portalAppointmentAt('2026-09-01 09:00:00', AppointmentStatus::Completed);

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments?status=')->assertOk();

    expect(portalListedIds($response->json()))
        ->toHaveCount(2)
        ->toContain($pendente->id)
        ->toContain($concluido->id);
});

it('ignora o recorte temporal enviado em branco e devolve passados e futuros', function (): void {
    $passado = portalAppointmentAt('2026-09-01 09:00:00');
    $futuro = portalAppointmentAt('2026-09-20 09:00:00');

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments?scope=')->assertOk();

    expect(portalListedIds($response->json()))->toBe([$futuro->id, $passado->id]);
});

it('ignora o procedimento enviado em branco e devolve todos os procedimentos', function (): void {
    $outro = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'equipment_id' => null]);

    $doFixture = portalAppointmentAt('2026-09-10 09:00:00');
    $doOutro = portalAppointmentAt('2026-09-11 09:00:00', procedure: $outro);

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments?procedure_id=')->assertOk();

    expect(portalListedIds($response->json()))
        ->toContain($doFixture->id)
        ->toContain($doOutro->id);
});

it('cai no padrão de 15 itens quando per_page vem em branco', function (): void {
    Passport::actingAs($this->client);

    $this->getJson('/api/v1/portal/appointments?per_page=')
        ->assertOk()
        ->assertJsonPath('data.per_page', 15);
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

it('pagina de 15 em 15 quando per_page não é informado', function (): void {
    Passport::actingAs($this->client);

    $this->getJson('/api/v1/portal/appointments')
        ->assertOk()
        ->assertJsonPath('data.per_page', 15);
});

it('preserva o filtro ao avançar de página', function (): void {
    portalAppointmentAt('2026-09-01 09:00:00');
    $primeiroFuturo = portalAppointmentAt('2026-09-10 09:00:00');
    $segundoFuturo = portalAppointmentAt('2026-09-11 09:00:00');

    Passport::actingAs($this->client);

    $this->getJson('/api/v1/portal/appointments?scope=upcoming&per_page=1&page=1')
        ->assertOk()
        ->assertJsonPath('data.total', 2)
        ->assertJsonPath('data.data.0.id', $primeiroFuturo->id);

    $this->getJson('/api/v1/portal/appointments?scope=upcoming&per_page=1&page=2')
        ->assertOk()
        ->assertJsonPath('data.total', 2)
        ->assertJsonPath('data.data.0.id', $segundoFuturo->id);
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

it('nunca devolve agendamento de outro cliente sob filtro', function (string $query): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $outroCliente = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $outroCliente->assignRole('client');

    portalAppointmentAt('2026-09-12 09:00:00', AppointmentStatus::Pending, null, $outroCliente);
    portalAppointmentAt('2026-09-02 09:00:00', AppointmentStatus::Completed, null, $outroCliente);

    Passport::actingAs($this->client);

    $this->getJson("/api/v1/portal/appointments?{$query}")
        ->assertOk()
        ->assertJsonPath('data.total', 0);
})->with([
    'futuros' => ['scope=upcoming'],
    'passados' => ['scope=past'],
    'realizados' => ['status=completed'],
]);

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

// ─── Contrato do item listado sob filtro ─────────────────────────────────────

it('entrega a duração do procedimento no item listado', function (): void {
    portalAppointmentAt('2026-09-12 09:00:00');

    Passport::actingAs($this->client);

    $this->getJson('/api/v1/portal/appointments?scope=upcoming')
        ->assertOk()
        ->assertJsonPath('data.data.0.procedure.duration_minutes', $this->procedure->duration_minutes);
});

it('não vaza campo interno do agendamento sob filtro', function (): void {
    portalAppointmentAt('2026-09-12 09:00:00');

    Passport::actingAs($this->client);

    $response = $this->getJson('/api/v1/portal/appointments?scope=upcoming&status=pending')->assertOk();

    expect(array_keys($response->json('data.data.0')))
        ->toEqualCanonicalizing(['id', 'status', 'starts_at', 'ends_at', 'price', 'procedure', 'professional']);
});

// ─── Autorização ─────────────────────────────────────────────────────────────

it('recusa o filtro para usuário sem papel de cliente', function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $recepcao = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $recepcao->assignRole('receptionist');

    Passport::actingAs($recepcao);

    $this->getJson('/api/v1/portal/appointments?scope=upcoming')
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
});

it('recusa o filtro sem autenticação', function (): void {
    $this->getJson('/api/v1/portal/appointments?scope=upcoming')
        ->assertUnauthorized();
});
