<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Services\Appointment\AppointmentLookupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');

    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');

    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $this->procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
    ]);

    // 13:00 UTC = 10:00 local (America/Sao_Paulo), dentro da janela 08:00–18:00
    // e com folga sobre a antecedência mínima de 1 hora.
    $this->slotStart = Carbon::now()->addDays(2)->setTime(13, 0);
});

/**
 * Dispara o POST de criação com os recursos informados.
 *
 * @param  array<string, mixed>  $overrides
 */
function createAppointment(array $overrides = []): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->postJson('/api/v1/appointments', array_merge([
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => $test->slotStart->toIso8601String(),
    ], $overrides));
}

// ─── Profissional: regra estrita ─────────────────────────────────────────────

it('cria o agendamento quando o profissional está habilitado ao procedimento', function (): void {
    $this->procedure->professionals()->attach($this->professional->id);

    createAppointment()->assertCreated();
});

it('recusa profissional sem vínculo com o procedimento', function (): void {
    createAppointment()
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('professional_id', 'details');

    $this->assertDatabaseCount('appointments', 0);
});

it('recusa profissional habilitado apenas em outro procedimento', function (): void {
    $outroProcedimento = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
    ]);
    $outroProcedimento->professionals()->attach($this->professional->id);

    createAppointment()
        ->assertUnprocessable()
        ->assertJsonValidationErrors('professional_id', 'details');
});

it('recusa profissional vinculado porém inativo', function (): void {
    $this->procedure->professionals()->attach($this->professional->id);
    $this->professional->update(['is_active' => false]);

    createAppointment()
        ->assertUnprocessable()
        ->assertJsonPath('details.professional_id', ['O profissional está inativo.']);

    $this->assertDatabaseCount('appointments', 0);
});

it('aceita professional_id em uuid maiúsculo quando o profissional está habilitado', function (): void {
    $this->procedure->professionals()->attach($this->professional->id);

    createAppointment(['professional_id' => Str::upper($this->professional->id)])
        ->assertCreated();
});

it('recusa professional_id fora do formato uuid com 422, não com erro de servidor', function (mixed $valor): void {
    createAppointment(['professional_id' => $valor])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('professional_id', 'details');
})->with([
    'texto solto' => 'abc',
    'uuid truncado' => '11111111-1111-4111-8111',
    'inteiro' => 42,
]);

it('recusa client_id fora do formato uuid com 422, não com erro de servidor', function (): void {
    createAppointment(['client_id' => 'abc'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('client_id', 'details');
});

it('recusa professional_id fora do formato uuid na disponibilidade com 422', function (): void {
    Passport::actingAs($this->receptionist);

    $this->getJson('/api/v1/appointments/availability?'.http_build_query([
        'professional_id' => 'abc',
        'procedure_id' => $this->procedure->id,
        'date' => $this->slotStart->format('Y-m-d'),
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('professional_id', 'details');
});

// ─── Escopo de clínica nos ids referenciados ─────────────────────────────────

it('recusa procedure_id de outra clínica na criação', function (): void {
    $outraClinica = Clinic::factory()->create();
    $procedimentoEstrangeiro = Procedure::factory()->create([
        'clinic_id' => $outraClinica->id,
        'duration_minutes' => 60,
        'equipment_id' => null,
    ]);
    $procedimentoEstrangeiro->professionals()->attach($this->professional->id);

    createAppointment(['procedure_id' => $procedimentoEstrangeiro->id])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('procedure_id', 'details');

    $this->assertDatabaseCount('appointments', 0);
});

it('recusa procedure_id de outra clínica na disponibilidade', function (): void {
    $outraClinica = Clinic::factory()->create();
    $procedimentoEstrangeiro = Procedure::factory()->create([
        'clinic_id' => $outraClinica->id,
        'duration_minutes' => 60,
    ]);

    Passport::actingAs($this->receptionist);

    $this->getJson('/api/v1/appointments/availability?'.http_build_query([
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedimentoEstrangeiro->id,
        'date' => $this->slotStart->format('Y-m-d'),
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('procedure_id', 'details');
});

it('recusa procedimento removido (soft-delete) da própria clínica', function (): void {
    $this->procedure->professionals()->attach($this->professional->id);
    $this->procedure->delete();

    createAppointment()
        ->assertUnprocessable()
        ->assertJsonValidationErrors('procedure_id', 'details');
});

// ─── Fronteira: inativo é assunto do Service, não da Rule ────────────────────

it('procedimento inativo da própria clínica recebe a mensagem do Service, não a genérica da Rule', function (): void {
    $this->procedure->professionals()->attach($this->professional->id);
    $this->procedure->update(['is_active' => false]);

    $response = createAppointment()
        ->assertUnprocessable()
        ->assertJsonValidationErrors('procedure_id', 'details');

    // `existsInClinic` de propósito não olha `is_active`: o recurso existe e é
    // da clínica, então quem reprova é o Service, com a mensagem específica.
    expect($response->json('details.procedure_id'))
        ->toBe(['Procedimento não encontrado ou inativo.']);
});

it('sala inativa da própria clínica recebe a mensagem do Service, não a genérica da Rule', function (): void {
    $this->procedure->professionals()->attach($this->professional->id);
    $this->room->update(['is_active' => false]);

    $response = createAppointment()
        ->assertUnprocessable()
        ->assertJsonValidationErrors('room_id', 'details');

    expect($response->json('details.room_id'))
        ->toBe(['Sala não encontrada ou inativa.']);
});

// ─── Sala: regra permissiva derivada do equipamento ──────────────────────────

it('procedimento sem equipamento aceita qualquer sala ativa da clínica', function (): void {
    $this->procedure->professionals()->attach($this->professional->id);
    $outraSala = Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    createAppointment(['room_id' => $outraSala->id])->assertCreated();
});

it('procedimento com equipamento portátil (sem sala) aceita qualquer sala ativa', function (): void {
    $equipamento = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => null]);
    EquipmentReservations::require($this->procedure, $equipamento);
    $this->procedure->professionals()->attach($this->professional->id);

    createAppointment()->assertCreated();
});

it('aceita a sala que abriga o equipamento exigido pelo procedimento', function (): void {
    $equipamento = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => $this->room->id]);
    EquipmentReservations::require($this->procedure, $equipamento);
    $this->procedure->professionals()->attach($this->professional->id);

    createAppointment()->assertCreated();
});

it('aceita room_id em uuid maiúsculo na sala que abriga o equipamento exigido', function (): void {
    $equipamento = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => $this->room->id]);
    EquipmentReservations::require($this->procedure, $equipamento);
    $this->procedure->professionals()->attach($this->professional->id);

    createAppointment(['room_id' => Str::upper($this->room->id)])->assertCreated();
});

it('recusa sala que não abriga o equipamento exigido pelo procedimento', function (): void {
    $equipamento = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => $this->room->id]);
    EquipmentReservations::require($this->procedure, $equipamento);
    $this->procedure->professionals()->attach($this->professional->id);

    $salaIncompativel = Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    createAppointment(['room_id' => $salaIncompativel->id])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('room_id', 'details');

    $this->assertDatabaseCount('appointments', 0);
});

it('nomeia na recusa o primeiro equipamento em ordem alfabética entre os que ficam fora da sala', function (): void {
    $ultrassom = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => $this->room->id, 'name' => 'Ultrassom']);
    $laser = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => $this->room->id, 'name' => 'Laser']);
    EquipmentReservations::require($this->procedure, $ultrassom, $laser);
    $this->procedure->professionals()->attach($this->professional->id);

    $salaIncompativel = Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    createAppointment(['room_id' => $salaIncompativel->id])
        ->assertUnprocessable()
        ->assertJsonPath('details.room_id', ['A sala selecionada não é compatível com o equipamento Laser.']);
});

it('recusa toda sala quando os equipamentos exigidos ficam fixos em salas diferentes', function (): void {
    $outraSala = Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $laser = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => $this->room->id, 'name' => 'Laser']);
    $ultrassom = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => $outraSala->id, 'name' => 'Ultrassom']);
    EquipmentReservations::require($this->procedure, $laser, $ultrassom);
    $this->procedure->professionals()->attach($this->professional->id);

    createAppointment(['room_id' => $this->room->id])
        ->assertUnprocessable()
        ->assertJsonPath('details.room_id', ['A sala selecionada não é compatível com o equipamento Ultrassom.']);

    createAppointment(['room_id' => $outraSala->id])
        ->assertUnprocessable()
        ->assertJsonPath('details.room_id', ['A sala selecionada não é compatível com o equipamento Laser.']);

    $this->assertDatabaseCount('appointments', 0);
});

it('recusa em room_id quando a sala do equipamento está inativa, pela checagem de sala ativa', function (): void {
    $salaInativa = Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false]);
    $equipamento = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => $salaInativa->id]);
    EquipmentReservations::require($this->procedure, $equipamento);
    $this->procedure->professionals()->attach($this->professional->id);

    $response = createAppointment(['room_id' => $salaInativa->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('room_id', 'details');

    // A sala inativa é barrada antes da compatibilidade: a mensagem é a do
    // check de sala ativa, não a de incompatibilidade com o equipamento.
    expect($response->json('details.room_id.0'))->toBe('Sala não encontrada ou inativa.');

    // E o lookup, coerentemente, não oferece nenhuma sala para o procedimento.
    expect(app(AppointmentLookupService::class)->roomsForProcedure($this->receptionist, $this->procedure->id))
        ->toBeEmpty();
});

// ─── Paridade lookup × validação ─────────────────────────────────────────────

it('aceita toda sala oferecida pelo lookup para procedimento sem equipamento', function (): void {
    $this->procedure->professionals()->attach($this->professional->id);
    Room::factory()->count(2)->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $oferecidas = app(AppointmentLookupService::class)
        ->roomsForProcedure($this->receptionist, $this->procedure->id);

    expect($oferecidas)->toHaveCount(3);

    // Horário distinto por sala para isolar a compatibilidade de conflitos de
    // agenda do profissional.
    foreach ($oferecidas->values() as $index => $sala) {
        createAppointment([
            'room_id' => $sala->id,
            'starts_at' => $this->slotStart->copy()->addHours($index)->toIso8601String(),
        ])->assertCreated();
    }
});

it('aceita a única sala oferecida pelo lookup e recusa qualquer outra', function (): void {
    $equipamento = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => $this->room->id]);
    EquipmentReservations::require($this->procedure, $equipamento);
    $this->procedure->professionals()->attach($this->professional->id);

    $foraDaLista = Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $oferecidas = app(AppointmentLookupService::class)
        ->roomsForProcedure($this->receptionist, $this->procedure->id);

    expect($oferecidas->pluck('id')->all())->toBe([$this->room->id]);

    createAppointment(['room_id' => $this->room->id])->assertCreated();

    createAppointment([
        'room_id' => $foraDaLista->id,
        'starts_at' => $this->slotStart->copy()->addHours(2)->toIso8601String(),
    ])->assertUnprocessable()->assertJsonValidationErrors('room_id', 'details');
});

it('aceita todo profissional oferecido pelo lookup do procedimento', function (): void {
    $segundo = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $segundo->assignRole('professional');
    $this->procedure->professionals()->attach([$this->professional->id, $segundo->id]);

    $oferecidos = app(AppointmentLookupService::class)
        ->professionalsForProcedure($this->receptionist, $this->procedure->id);

    expect($oferecidos)->toHaveCount(2);

    foreach ($oferecidos->values() as $index => $profissional) {
        createAppointment([
            'professional_id' => $profissional->id,
            'starts_at' => $this->slotStart->copy()->addHours($index)->toIso8601String(),
        ])->assertCreated();
    }
});

// ─── Ordem das validações ────────────────────────────────────────────────────

it('reporta a antecedência mínima antes da incompatibilidade de recursos', function (): void {
    // Profissional sem vínculo E horário com menos de 1h: o erro precisa ser o
    // de antecedência, que é validado primeiro.
    createAppointment(['starts_at' => Carbon::now()->addMinutes(30)->toIso8601String()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details')
        ->assertJsonMissingPath('details.professional_id');
});

it('reporta o procedimento inativo antes da incompatibilidade de recursos', function (): void {
    $this->procedure->update(['is_active' => false]);

    createAppointment()
        ->assertUnprocessable()
        ->assertJsonValidationErrors('procedure_id', 'details')
        ->assertJsonMissingPath('details.professional_id');
});

it('reporta o profissional antes da sala quando ambos são incompatíveis', function (): void {
    $equipamento = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => $this->room->id]);
    EquipmentReservations::require($this->procedure, $equipamento);

    $salaIncompativel = Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    createAppointment(['room_id' => $salaIncompativel->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('professional_id', 'details')
        ->assertJsonMissingPath('details.room_id');
});

// ─── hasProfessional: isolamento de tenant ───────────────────────────────────

it('hasProfessional recusa profissional de outra clínica mesmo com o vínculo no pivô', function (): void {
    $outraClinica = Clinic::factory()->create();
    $estrangeiro = User::factory()->create(['clinic_id' => $outraClinica->id, 'is_active' => true]);

    // Vínculo forçado direto no pivô: o repositório precisa reafirmar a clínica.
    $this->procedure->professionals()->attach($estrangeiro->id);

    expect(app(ProcedureRepositoryInterface::class)->hasProfessional($this->procedure, $estrangeiro->id))
        ->toBeFalse();
});

it('hasProfessional aceita profissional ativo da própria clínica', function (): void {
    $this->procedure->professionals()->attach($this->professional->id);

    expect(app(ProcedureRepositoryInterface::class)->hasProfessional($this->procedure, $this->professional->id))
        ->toBeTrue();
});

it('hasProfessional aceita profissional inativo vinculado da própria clínica', function (): void {
    $this->procedure->professionals()->attach($this->professional->id);
    $this->professional->update(['is_active' => false]);

    expect(app(ProcedureRepositoryInterface::class)->hasProfessional($this->procedure, $this->professional->id))
        ->toBeTrue();
});

it('hasProfessional recusa profissional sem vínculo no pivô', function (): void {
    expect(app(ProcedureRepositoryInterface::class)->hasProfessional($this->procedure, $this->professional->id))
        ->toBeFalse();
});
