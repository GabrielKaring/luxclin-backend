<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\Weekday;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;
use Tests\Support\PortalFixtures;
use Tests\Support\WeeklyScheduleFixtures;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * Horários livres do dia para o cliente agendar sozinho: o portal não pede
 * profissional, a clínica é que decide quem atenderia. A vitrine de horários e
 * a criação precisam concordar — horário oferecido aqui tem de ser aceito lá.
 */
const PORTAL_AVAILABILITY_URL = '/api/v1/portal/availability';

/** Mensagem única da recusa de procedimento fora do agendamento online. */
const PORTAL_AVAILABILITY_OFFLINE_MESSAGE = 'Este procedimento não está disponível para agendamento online.';

/** Dia consultado por padrão nos cenários: quinta-feira, inteiramente no futuro. */
const PORTAL_AVAILABILITY_DATE = '2026-09-10';

/**
 * Id fixo para o cenário de empate. Os uuid do projeto são ordenados por
 * criação, então o desempate só fica observável com o id definido à mão, na
 * contramão da ordem de cadastro.
 */
const PORTAL_AVAILABILITY_LOWER_ID = '00000000-0000-7000-8000-000000000001';

/**
 * Contexto do portal acrescido das salas ativas que a disponibilidade exige —
 * a grade só oferece o horário em que sobra sala para o atendimento.
 */
function bootPortalAvailability(array $clinicAttrs = [], int $durationMinutes = 60, int $roomCount = 1): void
{
    /** @var TestCase $test */
    $test = test();

    PortalFixtures::boot($test, $clinicAttrs, $durationMinutes);

    $test->rooms = [
        $test->room,
        ...Room::factory()->count($roomCount - 1)->create(['clinic_id' => $test->clinic->id])->all(),
    ];
}

/** GET da disponibilidade do portal com a query informada. */
function getPortalAvailabilityRaw(array $query, ?User $as = null): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    if ($as !== null) {
        Passport::actingAs($as);
    }

    return $test->getJson(PORTAL_AVAILABILITY_URL.'?'.http_build_query($query));
}

/** GET da disponibilidade como o cliente do fixture (ou outro informado). */
function getPortalAvailability(string $date = PORTAL_AVAILABILITY_DATE, ?string $procedureId = null, ?User $as = null): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    return getPortalAvailabilityRaw([
        'procedure_id' => $procedureId ?? $test->procedure->id,
        'date' => $date,
    ], $as ?? $test->client);
}

/** @return list<string> horários de início devolvidos, na ordem em que vieram */
function portalAvailabilityTimes(TestResponse $response): array
{
    return array_column($response->json('data'), 'starts_at');
}

/** @return list<string> ids dos profissionais devolvidos, na ordem em que vieram */
function portalAvailabilityProfessionalIds(TestResponse $response): array
{
    return array_column(array_column($response->json('data'), 'professional'), 'id');
}

/** Profissional ativo da clínica do fixture, já habilitado ao procedimento. */
function portalAvailabilityProfessional(array $overrides = []): User
{
    /** @var TestCase $test */
    $test = test();

    app(PermissionRegistrar::class)->setPermissionsTeamId($test->clinic->id);

    $professional = User::factory()->create([
        'clinic_id' => $test->clinic->id,
        'is_active' => true,
        ...$overrides,
    ]);
    $professional->assignRole('professional');

    PortalFixtures::enableProfessional($test->procedure, $professional);

    return $professional;
}

/** Ocupa a agenda da clínica no intervalo informado (relógio de parede em UTC). */
function bookPortalAvailabilitySlot(array $attrs, string $startsAtUtc = '2026-09-10 13:00:00', string $endsAtUtc = '2026-09-10 14:00:00'): Appointment
{
    /** @var TestCase $test */
    $test = test();

    return Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => null,
        'starts_at' => Carbon::parse($startsAtUtc, 'UTC'),
        'ends_at' => Carbon::parse($endsAtUtc, 'UTC'),
        'status' => AppointmentStatus::Pending,
        ...$attrs,
    ]);
}

beforeEach(function (): void {
    // 12:00 UTC = 09:00 em São Paulo, na quarta anterior ao dia consultado: o
    // corte de antecedência mínima não alcança nenhum horário de quinta.
    Carbon::setTestNow('2026-09-09 12:00:00');

    bootPortalAvailability();
});

// ─── Grade de horários livres do dia ─────────────────────────────────────────

it('devolve ao cliente a grade inteira do dia atendido quando nada está ocupado', function (): void {
    $times = portalAvailabilityTimes(getPortalAvailability()->assertOk());

    // Janela 08:00–18:00, procedimento de 60 min, passo de 30 min.
    expect($times)->toHaveCount(19)
        ->and($times[0])->toBe('2026-09-10T11:00:00.000000Z')
        ->and(end($times))->toBe('2026-09-10T20:00:00.000000Z');
});

it('limita o item da grade a horário e ao profissional que atenderia, com id e nome, sem outros dados do usuário', function (): void {
    $this->professional->forceFill(['name' => 'Ana Lima'])->save();

    $item = getPortalAvailability()->assertOk()->json('data.0');

    expect(array_keys($item))->toBe(['starts_at', 'professional'])
        ->and(array_keys($item['professional']))->toBe(['id', 'name'])
        ->and($item['professional']['id'])->toBe($this->professional->id)
        ->and($item['professional']['name'])->toBe('Ana Lima');
});

// ─── Profissional, sala e equipamento entram na conta ────────────────────────

it('retira da grade os horários que se sobrepõem ao compromisso do único profissional', function (): void {
    bootPortalAvailability(roomCount: 2);

    // 13:00–14:00 UTC = 10:00–11:00 em São Paulo; com duas salas, a causa da
    // remoção só pode ser o profissional.
    bookPortalAvailabilitySlot(['room_id' => $this->rooms[0]->id]);

    $times = portalAvailabilityTimes(getPortalAvailability()->assertOk());

    expect($times)
        ->not->toContain('2026-09-10T12:30:00.000000Z')
        ->not->toContain('2026-09-10T13:00:00.000000Z')
        ->not->toContain('2026-09-10T13:30:00.000000Z')
        ->toContain('2026-09-10T12:00:00.000000Z')
        ->toContain('2026-09-10T14:00:00.000000Z');
});

it('retira da grade o horário sem sala livre, ainda que o profissional esteja disponível', function (): void {
    $ocupante = portalAvailabilityProfessional(['name' => 'Zulmira Rocha']);
    $this->procedure->professionals()->detach($ocupante->id);

    bookPortalAvailabilitySlot([
        'professional_id' => $ocupante->id,
        'room_id' => $this->rooms[0]->id,
    ]);

    $times = portalAvailabilityTimes(getPortalAvailability()->assertOk());

    expect($times)
        ->not->toContain('2026-09-10T13:00:00.000000Z')
        ->toContain('2026-09-10T14:00:00.000000Z');
});

it('retira da grade o horário em que o equipamento do procedimento já está em uso', function (): void {
    bootPortalAvailability(roomCount: 2);

    $equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id]);
    EquipmentReservations::require($this->procedure, $equipment);

    $outro = portalAvailabilityProfessional(['name' => 'Zulmira Rocha']);
    $this->procedure->professionals()->detach($outro->id);

    EquipmentReservations::reserve(bookPortalAvailabilitySlot([
        'professional_id' => $outro->id,
        'room_id' => $this->rooms[1]->id,
    ]), $equipment);

    $times = portalAvailabilityTimes(getPortalAvailability()->assertOk());

    expect($times)
        ->not->toContain('2026-09-10T13:00:00.000000Z')
        ->toContain('2026-09-10T14:00:00.000000Z');
});

it('ignora na grade o agendamento cancelado, que devolveu o horário à agenda', function (): void {
    bookPortalAvailabilitySlot([
        'room_id' => $this->rooms[0]->id,
        'status' => AppointmentStatus::Cancelled,
        'cancelled_at' => now(),
    ]);

    expect(portalAvailabilityTimes(getPortalAvailability()->assertOk()))
        ->toContain('2026-09-10T13:00:00.000000Z');
});

it('não deixa a agenda de outra clínica ocupar horário na grade do cliente', function (): void {
    $vizinha = Clinic::factory()->create();

    Appointment::factory()->create([
        'clinic_id' => $vizinha->id,
        'client_id' => User::factory()->create(['clinic_id' => $vizinha->id])->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $vizinha->id])->id,
        'room_id' => null,
        'starts_at' => Carbon::parse('2026-09-10 13:00:00', 'UTC'),
        'ends_at' => Carbon::parse('2026-09-10 14:00:00', 'UTC'),
        'status' => AppointmentStatus::Pending,
    ]);

    expect(portalAvailabilityTimes(getPortalAvailability()->assertOk()))
        ->toContain('2026-09-10T13:00:00.000000Z');
});

// ─── Antecedência mínima com o relógio congelado ─────────────────────────────

it('começa a grade de hoje no primeiro horário que respeita a antecedência mínima', function (): void {
    // 12:20 UTC = 09:20 em São Paulo; o corte de uma hora cai às 10:20 locais.
    Carbon::setTestNow('2026-09-10 12:20:00');

    $times = portalAvailabilityTimes(getPortalAvailability()->assertOk());

    expect($times[0])->toBe('2026-09-10T13:30:00.000000Z')
        ->and($times)->not->toContain('2026-09-10T13:00:00.000000Z')
        ->and($times)->not->toContain('2026-09-10T11:00:00.000000Z');
});

it('mantém na grade o horário que cai exatamente sobre o corte de antecedência', function (): void {
    // 12:00 UTC = 09:00 em São Paulo; o corte cai às 10:00 locais, em cima do slot.
    Carbon::setTestNow('2026-09-10 12:00:00');

    expect(portalAvailabilityTimes(getPortalAvailability()->assertOk())[0])
        ->toBe('2026-09-10T13:00:00.000000Z');
});

// ─── Dia fechado devolve lista vazia, não erro ───────────────────────────────

it('devolve lista vazia com 200 quando a clínica não atende no dia consultado', function (): void {
    WeeklyScheduleFixtures::close($this->clinic, Weekday::Thursday);

    getPortalAvailability()->assertOk()->assertExactJson(['data' => []]);
});

it('respeita a janela própria do dia consultado na grade semanal', function (): void {
    WeeklyScheduleFixtures::open($this->clinic, Weekday::Thursday, '09:00', '12:00');

    $times = portalAvailabilityTimes(getPortalAvailability()->assertOk());

    expect($times)->toBe([
        '2026-09-10T12:00:00.000000Z',
        '2026-09-10T12:30:00.000000Z',
        '2026-09-10T13:00:00.000000Z',
        '2026-09-10T13:30:00.000000Z',
        '2026-09-10T14:00:00.000000Z',
    ]);
});

it('lê o dia consultado no fuso da clínica, não no do servidor', function (): void {
    bootPortalAvailability(['timezone' => 'Asia/Tokyo']);

    $times = portalAvailabilityTimes(getPortalAvailability()->assertOk());

    expect($times[0])->toBe('2026-09-09T23:00:00.000000Z')
        ->and(end($times))->toBe('2026-09-10T08:00:00.000000Z');
});

// ─── Escolha determinística do profissional ──────────────────────────────────

it('escolhe o menor id entre profissionais de nome idêntico, ignorando a ordem de cadastro', function (): void {
    $this->professional->forceFill(['name' => 'Ana Lima'])->save();

    // Cadastrado depois, mas com id menor: só o desempate por id o traz à frente.
    $gemeo = portalAvailabilityProfessional(['name' => 'Ana Lima', 'id' => PORTAL_AVAILABILITY_LOWER_ID]);

    expect($gemeo->id < $this->professional->id)->toBeTrue()
        ->and(portalAvailabilityProfessionalIds(getPortalAvailability()->assertOk()))
        ->each->toBe($gemeo->id);
});

it('passa o horário ao segundo profissional quando o primeiro da ordem está ocupado e mantém a grade em ordem cronológica', function (): void {
    bootPortalAvailability(roomCount: 2);

    $this->professional->forceFill(['name' => 'Ana Lima'])->save();
    $segundo = portalAvailabilityProfessional(['name' => 'Zoraide Souza']);

    bookPortalAvailabilitySlot(['room_id' => $this->rooms[0]->id]);

    $response = getPortalAvailability()->assertOk();

    $data = collect($response->json('data'))
        ->firstWhere('starts_at', '2026-09-10T13:00:00.000000Z');

    $times = portalAvailabilityTimes($response);
    $sorted = $times;
    usort($sorted, fn (string $a, string $b): int => Carbon::parse($a) <=> Carbon::parse($b));

    expect($data)->not->toBeNull()
        ->and($data['professional']['id'])->toBe($segundo->id)
        ->and($times)->toBe($sorted);
});

it('devolve grade vazia quando nenhum profissional ativo realiza o procedimento', function (): void {
    $this->procedure->professionals()->detach();

    getPortalAvailability()->assertOk()->assertExactJson(['data' => []]);
});

it('devolve grade vazia quando o único profissional habilitado está inativo', function (): void {
    $this->professional->forceFill(['is_active' => false])->save();

    getPortalAvailability()->assertOk()->assertExactJson(['data' => []]);
});

// ─── Procedimento fora do agendamento online ─────────────────────────────────

it('recusa a consulta de disponibilidade de procedimento com available_online = false com a mesma mensagem que a criação dá', function (): void {
    $this->procedure->forceFill(['available_online' => false])->save();

    $response = getPortalAvailability()
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('procedure_id', 'details');

    Passport::actingAs($this->client);

    $daCriacao = $this->postJson('/api/v1/portal/appointments', [
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => '2026-09-10T10:00:00',
    ])->assertUnprocessable()->json('details.procedure_id.0');

    expect($response->json('details.procedure_id.0'))->toBe(PORTAL_AVAILABILITY_OFFLINE_MESSAGE)
        ->and($daCriacao)->toBe(PORTAL_AVAILABILITY_OFFLINE_MESSAGE);
});

it('recusa a disponibilidade de procedimento inativo com a mensagem de inexistente', function (): void {
    $this->procedure->forceFill(['is_active' => false])->save();

    expect(getPortalAvailability()->assertUnprocessable()->json('details.procedure_id.0'))
        ->toBe('Procedimento não encontrado ou inativo.');
});

// ─── Isolamento entre clínicas ───────────────────────────────────────────────

it('não alcança pela disponibilidade o procedimento agendável de outra clínica', function (): void {
    $vizinha = Clinic::factory()->create();

    $estrangeiro = Procedure::factory()->create([
        'clinic_id' => $vizinha->id,
        'is_active' => true,
        'available_online' => true,
    ]);

    $response = getPortalAvailability(procedureId: $estrangeiro->id)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');

    expect($response->json('details.procedure_id.0'))
        ->toBe('O registro informado não pertence à sua clínica.')
        ->and($response->json('data'))->toBeNull();
});

it('devolve a cada cliente a grade montada com os profissionais da própria clínica', function (): void {
    $primeiraClinica = $this->clinic->id;
    $primeiroProfissional = $this->professional->id;
    $primeiroCliente = $this->client;
    $primeiroProcedimento = $this->procedure->id;

    bootPortalAvailability();

    expect(portalAvailabilityProfessionalIds(getPortalAvailability()->assertOk()))
        ->each->toBe($this->professional->id)
        ->and($this->clinic->id)->not->toBe($primeiraClinica);

    expect(portalAvailabilityProfessionalIds(
        getPortalAvailability(procedureId: $primeiroProcedimento, as: $primeiroCliente)->assertOk()
    ))->each->toBe($primeiroProfissional);
});

// ─── Quem pode consultar ─────────────────────────────────────────────────────

it('recusa com 401 a consulta de disponibilidade sem autenticação', function (): void {
    getPortalAvailabilityRaw([
        'procedure_id' => $this->procedure->id,
        'date' => PORTAL_AVAILABILITY_DATE,
    ])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');
});

// ─── Validação da entrada ────────────────────────────────────────────────────

it('recusa a consulta de disponibilidade com entrada inválida', function (array $query, string|array $campo): void {
    getPortalAvailabilityRaw($query, test()->client)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors($campo, 'details');
})->with([
    'sem procedimento nem data' => [fn (): array => [], ['procedure_id', 'date']],
    'procedimento sem formato de uuid' => [fn (): array => ['procedure_id' => 'nao-e-uuid', 'date' => PORTAL_AVAILABILITY_DATE], 'procedure_id'],
    'data em formato brasileiro' => [fn (): array => ['procedure_id' => test()->procedure->id, 'date' => '10/09/2026'], 'date'],
]);

// ─── A grade e a criação não divergem ────────────────────────────────────────

it('aceita na criação o primeiro horário que a disponibilidade ofereceu e agenda nesse mesmo instante', function (): void {
    $slot = getPortalAvailability()->assertOk()->json('data.0');

    Passport::actingAs($this->client);

    $this->postJson('/api/v1/portal/appointments', [
        'professional_id' => $slot['professional']['id'],
        'procedure_id' => $this->procedure->id,
        'starts_at' => $slot['starts_at'],
    ])->assertCreated()->assertJsonPath('data.starts_at', $slot['starts_at']);
});

it('aceita na criação o último horário que a disponibilidade ofereceu', function (): void {
    $data = getPortalAvailability()->assertOk()->json('data');
    $slot = end($data);

    Passport::actingAs($this->client);

    $this->postJson('/api/v1/portal/appointments', [
        'professional_id' => $slot['professional']['id'],
        'procedure_id' => $this->procedure->id,
        'starts_at' => $slot['starts_at'],
    ])->assertCreated();
});
