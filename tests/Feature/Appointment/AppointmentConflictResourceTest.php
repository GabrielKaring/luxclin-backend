<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ConflictBlockedOperation;
use App\Enums\ResourceConflictKind;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ConflictBlockedEvent;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\ConflictBlockedEventRepositoryInterface;
use App\Services\Appointment\AppointmentResourceReservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;
use Tests\Support\FailingConflictBlockedEventRepository;
use Tests\Support\RaceLostRoomReservation;
use Tests\Support\UntypedConflictReservation;
use Tests\TestCase;

uses(RefreshDatabase::class);

const CONFLICT_TIMEZONE = 'America/Manaus';
const CONFLICT_DATE = '2026-09-10';

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    $this->clinic = Clinic::factory()->create(['timezone' => CONFLICT_TIMEZONE]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');

    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

    $this->professional = User::factory()->professional($this->clinic)->create(['is_active' => true, 'name' => 'Carolina Mendes']);

    $this->otherProfessional = User::factory()->professional($this->clinic)->create(['is_active' => true, 'name' => 'Beatriz Lima']);

    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 1']);
    $this->otherRoom = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 2']);

    $this->laser = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => null, 'name' => 'Laser 1']);
    $this->alexandrite = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => null, 'name' => 'Alexandrite']);
    $this->unrequested = Equipment::factory()->create(['clinic_id' => $this->clinic->id, 'room_id' => null, 'name' => 'Aaa Ultrassom']);

    $this->procedure = conflictProcedure();
});

function conflictProcedure(Equipment ...$equipment): Procedure
{
    /** @var TestCase $test */
    $test = test();

    $procedure = EquipmentReservations::require(Procedure::factory()->create([
        'clinic_id' => $test->clinic->id,
        'duration_minutes' => 60,
    ]), ...$equipment);

    $procedure->professionals()->attach([$test->professional->id, $test->otherProfessional->id]);

    return $procedure;
}

function conflictLocal(string $time): Carbon
{
    return Carbon::parse(CONFLICT_DATE.' '.$time, CONFLICT_TIMEZONE)->utc();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function conflictBooked(string $time, array $overrides = [], Equipment ...$equipment): Appointment
{
    /** @var TestCase $test */
    $test = test();

    $startsAt = conflictLocal($time);

    return EquipmentReservations::reserve(Appointment::factory()->create(array_merge([
        'clinic_id' => $test->clinic->id,
        'client_id' => User::factory()->create(['clinic_id' => $test->clinic->id])->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
        'status' => AppointmentStatus::Pending,
    ], $overrides)), ...$equipment);
}

/**
 * @param  array<string, mixed>  $payload
 */
function conflictRequest(?Appointment $editing, array $payload): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    $body = array_merge(['starts_at' => conflictLocal('10:30')->toIso8601String()], $payload);

    return $editing === null
        ? $test->postJson('/api/v1/appointments', ['client_id' => $test->client->id, ...$body])
        : $test->putJson("/api/v1/appointments/{$editing->id}", $body);
}

dataset('recursos ocupados', [
    'profissional' => [
        'professional',
        fn () => conflictBooked('11:00', ['room_id' => $this->otherRoom->id]),
        fn () => ['professional_id' => $this->professional->id, 'procedure_id' => $this->procedure->id, 'room_id' => $this->room->id],
        fn () => $this->professional,
        'Carolina Mendes já tem um agendamento das 11:00 às 12:00.',
    ],
    'sala' => [
        'room',
        fn () => conflictBooked('11:00', ['professional_id' => $this->otherProfessional->id]),
        fn () => ['professional_id' => $this->professional->id, 'procedure_id' => $this->procedure->id, 'room_id' => $this->room->id],
        fn () => $this->room,
        'Sala 1 está ocupada das 11:00 às 12:00.',
    ],
    'aparelho' => [
        'equipment',
        fn () => conflictBooked('11:00', ['professional_id' => $this->otherProfessional->id, 'room_id' => $this->otherRoom->id], $this->laser),
        fn () => ['professional_id' => $this->professional->id, 'procedure_id' => conflictProcedure($this->laser)->id, 'room_id' => $this->room->id],
        fn () => $this->laser,
        'Laser 1 está reservado das 11:00 às 12:00.',
    ],
]);

dataset('operações', [
    'criação' => [false],
    'edição do agendamento que ocupa o mesmo recurso logo antes' => [true],
]);

it('identifica no 409 o recurso ocupado e o horário que o ocupa, no fuso da clínica, mantendo as sugestões', function (
    string $kind,
    Closure $occupy,
    Closure $payload,
    Closure $resource,
    string $message,
    bool $editing,
): void {
    $blocking = $occupy->call($this);
    $body = $payload->call($this);
    $expected = $resource->call($this);

    $edited = $editing
        ? conflictBooked('10:00', [
            'client_id' => $this->client->id,
            'professional_id' => $body['professional_id'],
            'room_id' => $body['room_id'],
            'procedure_id' => $body['procedure_id'],
        ], ...Procedure::findOrFail($body['procedure_id'])->equipment->all())
        : null;

    $response = conflictRequest($edited, $body)
        ->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonPath('conflict', $kind)
        ->assertJsonPath('message', $message)
        ->assertJsonPath('resource', [
            'id' => $expected->id,
            'name' => $expected->name,
            'starts_at' => $blocking->starts_at->toISOString(),
            'ends_at' => $blocking->ends_at->toISOString(),
        ]);

    expect($response->json('suggestions'))->not->toBeEmpty();
})->with('recursos ocupados')->with('operações');

it('registra a recusa com a operação, quem pediu, o recurso ocupado e o horário pedido', function (
    string $kind,
    Closure $occupy,
    Closure $payload,
    Closure $resource,
    string $message,
    bool $editing,
): void {
    $occupy->call($this);
    $body = $payload->call($this);

    $edited = $editing
        ? conflictBooked('10:00', [
            'client_id' => $this->client->id,
            'professional_id' => $body['professional_id'],
            'room_id' => $body['room_id'],
            'procedure_id' => $body['procedure_id'],
        ], ...Procedure::findOrFail($body['procedure_id'])->equipment->all())
        : null;

    conflictRequest($edited, $body)->assertStatus(409);

    $event = ConflictBlockedEvent::query()->sole();

    expect($event->clinic_id)->toBe($this->clinic->id)
        ->and($event->actor_id)->toBe($this->receptionist->id)
        ->and($event->operation)->toBe($editing ? ConflictBlockedOperation::Update : ConflictBlockedOperation::Create)
        ->and($event->kind)->toBe(ResourceConflictKind::from($kind))
        ->and($event->resource_id)->toBe($resource->call($this)->id)
        ->and($event->requested_starts_at->toISOString())->toBe(conflictLocal('10:30')->toISOString());
})->with('recursos ocupados')->with('operações');

it('responde o mesmo 409 com sugestões e registra a falha no log quando não consegue gravar a recusa', function (): void {
    $this->app->instance(ConflictBlockedEventRepositoryInterface::class, new FailingConflictBlockedEventRepository);
    Log::spy();

    conflictBooked('11:00', ['room_id' => $this->otherRoom->id]);

    $response = conflictRequest(null, [
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
    ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonPath('conflict', 'professional')
        ->assertJsonPath('message', 'Carolina Mendes já tem um agendamento das 11:00 às 12:00.')
        ->assertJsonPath('resource.id', $this->professional->id);

    expect($response->json('suggestions'))->not->toBeEmpty();

    Log::shouldHaveReceived('error')->once();
});

it('registra sem recurso a recusa cujo ocupante já não está lá quando a agenda vai apontá-lo', function (): void {
    $this->app->bind(AppointmentResourceReservation::class, RaceLostRoomReservation::class);

    conflictRequest(null, [
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
    ])
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'room')
        ->assertJsonMissingPath('resource');

    $event = ConflictBlockedEvent::query()->sole();

    expect($event->kind)->toBe(ResourceConflictKind::Room)
        ->and($event->resource_id)->toBeNull()
        ->and($event->actor_id)->toBe($this->receptionist->id);
});

it('recusa como erro interno, sem registrar, o conflito sem tipo vindo da reserva', function (): void {
    $this->app->bind(AppointmentResourceReservation::class, UntypedConflictReservation::class);
    $this->withoutExceptionHandling();

    expect(fn () => conflictRequest(null, [
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
    ]))->toThrow(LogicException::class);

    expect(ConflictBlockedEvent::query()->count())->toBe(0);
});

it('aponta a reserva de início mais cedo quando mais de uma bloqueia o horário', function (string $kind, Closure $occupyAt, Closure $payload, string $message): void {
    $occupyAt->call($this, '11:00');
    $occupyAt->call($this, '10:00');

    conflictRequest(null, $payload->call($this))
        ->assertStatus(409)
        ->assertJsonPath('conflict', $kind)
        ->assertJsonPath('message', $message)
        ->assertJsonPath('resource.starts_at', conflictLocal('10:00')->toISOString());
})->with([
    'profissional' => [
        'professional',
        fn (string $time) => conflictBooked($time, ['room_id' => Room::factory()->create(['clinic_id' => $this->clinic->id])->id]),
        fn () => ['professional_id' => $this->professional->id, 'procedure_id' => $this->procedure->id, 'room_id' => $this->room->id],
        'Carolina Mendes já tem um agendamento das 10:00 às 11:00.',
    ],
    'aparelho' => [
        'equipment',
        fn (string $time) => conflictBooked($time, [
            'professional_id' => User::factory()->create(['clinic_id' => $this->clinic->id])->id,
            'room_id' => Room::factory()->create(['clinic_id' => $this->clinic->id])->id,
        ], $this->laser),
        fn () => ['professional_id' => $this->professional->id, 'procedure_id' => conflictProcedure($this->laser)->id, 'room_id' => $this->room->id],
        'Laser 1 está reservado das 10:00 às 11:00.',
    ],
]);

it('desempata pelo nome o aparelho pedido apontado entre reservas de mesmo início', function (Closure $occupy): void {
    $occupy->call($this);

    conflictRequest(null, [
        'professional_id' => $this->professional->id,
        'procedure_id' => conflictProcedure($this->laser, $this->alexandrite)->id,
        'room_id' => $this->room->id,
    ])
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'equipment')
        ->assertJsonPath('resource.id', $this->alexandrite->id)
        ->assertJsonPath('message', 'Alexandrite está reservado das 10:00 às 11:00.');
})->with([
    'uma reserva ocupando os dois aparelhos' => [
        fn () => conflictBooked('10:00', ['professional_id' => $this->otherProfessional->id, 'room_id' => $this->otherRoom->id], $this->laser, $this->alexandrite),
    ],
    'duas reservas de mesmo início, um aparelho cada' => [
        function (): void {
            conflictBooked('10:00', ['professional_id' => $this->otherProfessional->id, 'room_id' => $this->otherRoom->id], $this->laser);
            conflictBooked('10:00', [
                'professional_id' => User::factory()->create(['clinic_id' => $this->clinic->id])->id,
                'room_id' => Room::factory()->create(['clinic_id' => $this->clinic->id])->id,
            ], $this->alexandrite);
        },
    ],
    'reserva que também ocupa um aparelho não pedido de nome menor' => [
        fn () => conflictBooked('10:00', ['professional_id' => $this->otherProfessional->id, 'room_id' => $this->otherRoom->id], $this->unrequested, $this->alexandrite),
    ],
]);
