<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');

    $this->colleague = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->colleague->assignRole('professional');

    $client = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $room = Room::factory()->create(['clinic_id' => $this->clinic->id]);

    $this->appointmentOf = fn (User $professional, AppointmentStatus $status = AppointmentStatus::Pending): Appointment => Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'room_id' => $room->id,
        'status' => $status,
    ]);

    $this->clinicRole = fn (string $name): Role => Role::query()
        ->where('clinic_id', $this->clinic->id)
        ->where('name', $name)
        ->sole();
});

it('deixa o profissional iniciar o atendimento do próprio agendamento', function (): void {
    $appointment = ($this->appointmentOf)($this->professional);

    Passport::actingAs($this->professional);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/check-in")
        ->assertOk()
        ->assertJsonPath('data.status', AppointmentStatus::InProgress->value);

    expect($appointment->fresh()->status)->toBe(AppointmentStatus::InProgress);
});

it('responde como inexistente ao profissional que tenta iniciar o atendimento de um colega, qualquer que seja o status, sem alterá-lo', function (AppointmentStatus $status): void {
    $appointment = ($this->appointmentOf)($this->colleague, $status);

    Passport::actingAs($this->professional);

    $this->patchJson("/api/v1/appointments/{$appointment->id}/check-in")
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    expect($appointment->fresh()->status)->toBe($status);
})->with([
    'pendente' => AppointmentStatus::Pending,
    'confirmado' => AppointmentStatus::Confirmed,
    'já em atendimento' => AppointmentStatus::InProgress,
]);

it('deixa o profissional iniciar o atendimento de um colega quando a clínica concede a agenda da clínica ao papel', function (): void {
    ($this->clinicRole)('professional')->givePermissionTo('appointments.view-all');
    $appointment = ($this->appointmentOf)($this->colleague);

    Passport::actingAs($this->professional->fresh());

    $this->patchJson("/api/v1/appointments/{$appointment->id}/check-in")
        ->assertOk()
        ->assertJsonPath('data.status', AppointmentStatus::InProgress->value);
});

it('responde como inexistente à recepção que tem check-in mas perdeu a agenda da clínica, no agendamento de outro profissional', function (): void {
    ($this->clinicRole)('receptionist')->revokePermissionTo('appointments.view-all');
    $receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $receptionist->assignRole('receptionist');
    $appointment = ($this->appointmentOf)($this->colleague);

    Passport::actingAs($receptionist->fresh());

    $this->patchJson("/api/v1/appointments/{$appointment->id}/check-in")
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    expect($appointment->fresh()->status)->toBe(AppointmentStatus::Pending);
});
