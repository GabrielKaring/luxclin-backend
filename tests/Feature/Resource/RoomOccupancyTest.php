<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicBusinessHour;
use App\Models\MaintenanceWindow;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const OCCUPANCY_URL = '/api/v1/rooms/occupancy';
const ROOM_OCCUPANCY_TIMEZONE = 'America/Sao_Paulo';

function occupancyClinic(bool $openToday = true): Clinic
{
    $clinic = Clinic::factory()->create(['timezone' => ROOM_OCCUPANCY_TIMEZONE]);

    ClinicBusinessHour::query()
        ->where('clinic_id', $clinic->id)
        ->update([
            'is_open' => $openToday,
            'opening_time' => $openToday ? '08:00:00' : null,
            'closing_time' => $openToday ? '18:00:00' : null,
        ]);

    return $clinic;
}

function occupancyAdmin(Clinic $clinic): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $admin = User::factory()->create(['clinic_id' => $clinic->id]);
    $admin->assignRole('admin');

    return $admin;
}

function occupancyBooking(Clinic $clinic, Room $room, string $from, string $to, AppointmentStatus $status = AppointmentStatus::Confirmed): Appointment
{
    return Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id]),
        'room_id' => $room->id,
        'status' => $status,
        'starts_at' => CarbonImmutable::parse($from, $clinic->timezone)->utc(),
        'ends_at' => CarbonImmutable::parse($to, $clinic->timezone)->utc(),
        'cancelled_at' => $status === AppointmentStatus::Cancelled
            ? CarbonImmutable::parse($from, $clinic->timezone)->utc()
            : null,
    ]);
}

beforeEach(function (): void {
    $this->clinic = occupancyClinic();
    $this->admin = occupancyAdmin($this->clinic);

    $this->travelTo(CarbonImmutable::parse('2026-06-15 10:00:00', ROOM_OCCUPANCY_TIMEZONE)->utc());
});

describe('GET /api/v1/rooms/occupancy', function (): void {
    it('divide o minuto ocupado pelo expediente de cada sala ativa', function (): void {
        $sala1 = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 1']);
        $sala2 = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 2']);

        occupancyBooking($this->clinic, $sala1, '2026-06-15 08:00:00', '2026-06-15 13:00:00');
        occupancyBooking($this->clinic, $sala2, '2026-06-15 08:00:00', '2026-06-15 09:00:00');

        Passport::actingAs($this->admin);

        $this->getJson(OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonPath('data.date', '2026-06-15')
            ->assertJsonPath('data.available_minutes', 1200)
            ->assertJsonPath('data.busy_minutes', 360)
            ->assertJsonPath('data.rate', 30)
            ->assertJsonPath('data.rooms.0.name', 'Sala 1')
            ->assertJsonPath('data.rooms.0.rate', 50)
            ->assertJsonPath('data.rooms.1.name', 'Sala 2')
            ->assertJsonPath('data.rooms.1.rate', 10);
    });

    it('recorta pelo fechamento o atendimento que atravessa o fim do expediente', function (): void {
        $sala = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 1']);

        occupancyBooking($this->clinic, $sala, '2026-06-15 17:00:00', '2026-06-15 20:00:00');

        Passport::actingAs($this->admin);

        $this->getJson(OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonPath('data.busy_minutes', 60)
            ->assertJsonPath('data.rooms.0.rate', 10);
    });

    it('não devolve taxa em dia fechado, em vez de afirmar clínica vazia', function (): void {
        $this->clinic = occupancyClinic(openToday: false);
        $this->admin = occupancyAdmin($this->clinic);
        Room::factory()->create(['clinic_id' => $this->clinic->id]);

        Passport::actingAs($this->admin);

        $this->getJson(OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonPath('data.rate', null)
            ->assertJsonPath('data.available_minutes', 0)
            ->assertJsonPath('data.busy_minutes', 0);
    });

    it('não devolve taxa quando a clínica não tem grade de funcionamento', function (): void {
        ClinicBusinessHour::query()->where('clinic_id', $this->clinic->id)->delete();
        Room::factory()->create(['clinic_id' => $this->clinic->id]);

        Passport::actingAs($this->admin);

        $this->getJson(OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonPath('data.rate', null)
            ->assertJsonPath('data.available_minutes', 0)
            ->assertJsonPath('data.rooms.0.rate', null);

        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.today.occupancy.rate', null);
    });

    it('ignora o que libera a agenda e o atendimento sem sala', function (): void {
        $sala = Room::factory()->create(['clinic_id' => $this->clinic->id]);

        occupancyBooking($this->clinic, $sala, '2026-06-15 08:00:00', '2026-06-15 12:00:00', AppointmentStatus::Cancelled);

        Appointment::factory()->create([
            'clinic_id' => $this->clinic->id,
            'procedure_id' => Procedure::factory()->create(['clinic_id' => $this->clinic->id]),
            'room_id' => null,
            'status' => AppointmentStatus::Confirmed,
            'starts_at' => CarbonImmutable::parse('2026-06-15 08:00:00', ROOM_OCCUPANCY_TIMEZONE)->utc(),
            'ends_at' => CarbonImmutable::parse('2026-06-15 12:00:00', ROOM_OCCUPANCY_TIMEZONE)->utc(),
        ]);

        Passport::actingAs($this->admin);

        $this->getJson(OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonPath('data.busy_minutes', 0)
            ->assertJsonPath('data.rate', 0);
    });

    it('nomeia quem está na sala agora e deixa nulo o que está livre', function (): void {
        $ocupada = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 1']);
        Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 2']);

        $emCurso = occupancyBooking($this->clinic, $ocupada, '2026-06-15 09:30:00', '2026-06-15 11:15:00', AppointmentStatus::InProgress);

        Passport::actingAs($this->admin);

        $this->getJson(OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonPath('data.rooms.0.in_use.appointment_id', $emCurso->id)
            ->assertJsonPath('data.rooms.0.in_use.client_name', $emCurso->client->name)
            ->assertJsonPath('data.rooms.0.in_use.professional_name', $emCurso->professional->name)
            ->assertJsonPath('data.rooms.1.in_use', null);
    });

    it('não conta sala inativa no denominador', function (): void {
        Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 1']);
        Room::factory()->inactive()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 2']);

        Passport::actingAs($this->admin);

        $this->getJson(OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonPath('data.available_minutes', 600)
            ->assertJsonCount(1, 'data.rooms');
    });

    it('marca a sala parada agora com a previsão de retorno e conta as paradas do mês', function (): void {
        $parada = Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 1']);
        Room::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Sala 2']);

        MaintenanceWindow::factory()->create([
            'clinic_id' => $this->clinic->id,
            'maintainable_type' => Room::class,
            'maintainable_id' => $parada->id,
            'starts_at' => CarbonImmutable::parse('2026-06-15 08:00:00', ROOM_OCCUPANCY_TIMEZONE)->utc(),
            'ends_at' => CarbonImmutable::parse('2026-06-18 18:00:00', ROOM_OCCUPANCY_TIMEZONE)->utc(),
        ]);

        MaintenanceWindow::factory()->create([
            'clinic_id' => $this->clinic->id,
            'maintainable_type' => Room::class,
            'maintainable_id' => $parada->id,
            'starts_at' => CarbonImmutable::parse('2026-06-25 08:00:00', ROOM_OCCUPANCY_TIMEZONE)->utc(),
            'ends_at' => CarbonImmutable::parse('2026-06-26 18:00:00', ROOM_OCCUPANCY_TIMEZONE)->utc(),
        ]);

        Passport::actingAs($this->admin);

        $this->getJson(OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonPath('data.maintenance_upcoming', 1)
            ->assertJsonPath('data.rooms.1.maintenance', null)
            ->assertJsonPath('data.rooms.0.maintenance.notes', null);
    });

    it('não entrega a ocupação de outra clínica', function (): void {
        $outra = occupancyClinic();
        $sala = Room::factory()->create(['clinic_id' => $outra->id]);
        occupancyBooking($outra, $sala, '2026-06-15 08:00:00', '2026-06-15 12:00:00');

        Room::factory()->create(['clinic_id' => $this->clinic->id]);

        Passport::actingAs($this->admin);

        $this->getJson(OCCUPANCY_URL)
            ->assertOk()
            ->assertJsonCount(1, 'data.rooms')
            ->assertJsonPath('data.busy_minutes', 0);
    });

    it('recusa quem não administra a clínica', function (string $role): void {
        Passport::actingAs(occupancyMemberWithRole($this->clinic, $role));

        $this->getJson(OCCUPANCY_URL)->assertForbidden();
    })->with(['professional', 'receptionist']);
});

function occupancyMemberWithRole(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id]);
    $user->assignRole($role);

    return $user;
}
