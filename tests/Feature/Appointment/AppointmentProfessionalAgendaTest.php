<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\EquipmentReservations;

uses(RefreshDatabase::class);

const PROFESSIONAL_AGENDA_DAY = '2026-07-10';

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');

    $this->colleague = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->colleague->assignRole('professional');

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');

    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    $this->appointmentOf = fn (User $professional, int $localHour = 10, AppointmentStatus $status = AppointmentStatus::Pending): Appointment => Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'professional_id' => $professional->id,
        'procedure_id' => $this->procedure->id,
        'room_id' => $this->room->id,
        'starts_at' => CarbonImmutable::parse(PROFESSIONAL_AGENDA_DAY.' 00:00', 'America/Sao_Paulo')->setHour($localHour)->utc(),
        'ends_at' => CarbonImmutable::parse(PROFESSIONAL_AGENDA_DAY.' 00:00', 'America/Sao_Paulo')->setHour($localHour + 1)->utc(),
        'status' => $status,
    ]);
});

describe('GET /api/v1/appointments', function (): void {
    it('lista ao profissional sem a agenda da clínica só os próprios agendamentos do dia, em qualquer status', function (): void {
        $own = collect(AppointmentStatus::cases())->values()->map(
            fn (AppointmentStatus $status, int $index): string => ($this->appointmentOf)($this->professional, 8 + $index, $status)->id,
        );
        ($this->appointmentOf)($this->colleague, 16);

        Passport::actingAs($this->professional);

        $ids = $this->getJson('/api/v1/appointments?date='.PROFESSIONAL_AGENDA_DAY)
            ->assertOk()
            ->json('data.*.id');

        expect($ids)->toEqualCanonicalizing($own->all());
    });

    it('ignora o profissional pedido na query e devolve ao profissional sem a agenda da clínica a própria agenda', function (): void {
        $own = ($this->appointmentOf)($this->professional);
        ($this->appointmentOf)($this->colleague, 16);

        Passport::actingAs($this->professional);

        $this->getJson('/api/v1/appointments?'.http_build_query(['date' => PROFESSIONAL_AGENDA_DAY, 'professional_id' => $this->colleague->id]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id);
    });

    it('lista à recepção o agendamento do profissional e do cliente desligados com o nome de cada um', function (): void {
        $appointment = ($this->appointmentOf)($this->colleague);
        $this->colleague->delete();
        $this->client->delete();

        Passport::actingAs($this->receptionist);

        $this->getJson('/api/v1/appointments?date='.PROFESSIONAL_AGENDA_DAY)
            ->assertOk()
            ->assertJsonPath('data.0.id', $appointment->id)
            ->assertJsonPath('data.0.professional', ['id' => $this->colleague->id, 'name' => $this->colleague->name])
            ->assertJsonPath('data.0.client', ['id' => $this->client->id, 'name' => $this->client->name]);
    });
});

describe('GET /api/v1/appointments/{id}', function (): void {
    it('detalha o próprio agendamento ao profissional com cliente, profissional, procedimento, sala e equipamentos', function (): void {
        $equipment = Equipment::factory()->create(['clinic_id' => $this->clinic->id]);
        $appointment = EquipmentReservations::reserve(($this->appointmentOf)($this->professional), $equipment);

        Passport::actingAs($this->professional);

        $this->getJson("/api/v1/appointments/{$appointment->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $appointment->id)
            ->assertJsonPath('data.client.id', $this->client->id)
            ->assertJsonPath('data.professional.id', $this->professional->id)
            ->assertJsonPath('data.procedure.id', $this->procedure->id)
            ->assertJsonPath('data.room.id', $this->room->id)
            ->assertJsonPath('data.equipment_ids', [$equipment->id]);
    });

    it('detalha à recepção o agendamento do profissional e do cliente desligados com o nome de cada um', function (): void {
        $appointment = ($this->appointmentOf)($this->colleague);
        $this->colleague->delete();
        $this->client->delete();

        Passport::actingAs($this->receptionist);

        $this->getJson("/api/v1/appointments/{$appointment->id}")
            ->assertOk()
            ->assertJsonPath('data.professional', ['id' => $this->colleague->id, 'name' => $this->colleague->name])
            ->assertJsonPath('data.client', ['id' => $this->client->id, 'name' => $this->client->name]);
    });

    it('detalha à recepção, que tem a agenda da clínica, o agendamento de qualquer profissional', function (): void {
        $appointment = ($this->appointmentOf)($this->colleague);

        Passport::actingAs($this->receptionist);

        $this->getJson("/api/v1/appointments/{$appointment->id}")
            ->assertOk()
            ->assertJsonPath('data.professional.id', $this->colleague->id);
    });

    it('responde como inexistente ao profissional sem a agenda da clínica que pede o agendamento de um colega', function (): void {
        $appointment = ($this->appointmentOf)($this->colleague);

        Passport::actingAs($this->professional);

        $this->getJson("/api/v1/appointments/{$appointment->id}")
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });

    it('responde como inexistente à recepção para agendamento que não existe ou é de outra clínica', function (Closure $target): void {
        Passport::actingAs($this->receptionist);

        $this->getJson('/api/v1/appointments/'.$target())
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    })->with([
        'inexistente' => fn (): string => (string) Str::uuid(),
        'de outra clínica' => fn (): string => Appointment::factory()->create([
            'clinic_id' => Clinic::factory()->create()->id,
        ])->id,
    ]);
});

it('recusa a agenda a quem não tem nem a agenda da clínica nem a própria', function (Closure $path): void {
    Role::query()
        ->where('clinic_id', $this->clinic->id)
        ->where('name', 'professional')
        ->sole()
        ->revokePermissionTo('appointments.view-own');
    $appointment = ($this->appointmentOf)($this->professional);

    Passport::actingAs($this->professional->fresh());

    $this->getJson($path($appointment))
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
})->with([
    'listagem' => fn (Appointment $appointment): string => '/api/v1/appointments?date='.PROFESSIONAL_AGENDA_DAY,
    'detalhe' => fn (Appointment $appointment): string => "/api/v1/appointments/{$appointment->id}",
]);
