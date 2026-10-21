<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ResourceConflictKind;
use App\Exceptions\ResourceConflictException;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\ProfessionalAbsence;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function conflictMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function appointmentFor(User $professional, AppointmentStatus $status, string $startsAtUtc, int $minutes = 60): Appointment
{
    $start = CarbonImmutable::parse($startsAtUtc, 'UTC');

    return Appointment::factory()->create([
        'clinic_id' => $professional->clinic_id,
        'professional_id' => $professional->id,
        'client_id' => User::factory()->create(['clinic_id' => $professional->clinic_id])->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $professional->clinic_id])->id,
        'status' => $status,
        'starts_at' => $start,
        'ends_at' => $start->addMinutes($minutes),
    ]);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-29 12:00:00', 'UTC'));

    $this->clinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->admin = conflictMember($this->clinic, 'admin');
    $this->professional = User::factory()->professional($this->clinic)->create(['is_active' => true]);

    $this->absencePeriod = ['starts_at' => '2026-10-05 08:00:00', 'ends_at' => '2026-10-05 18:00:00', 'reason' => 'Férias'];
});

it('responde 409 com a contagem exata dos agendamentos pendentes ou confirmados do profissional no período, sem gravar', function (): void {
    appointmentFor($this->professional, AppointmentStatus::Pending, '2026-10-05 11:00:00');
    appointmentFor($this->professional, AppointmentStatus::Confirmed, '2026-10-05 20:30:00');
    appointmentFor($this->professional, AppointmentStatus::Confirmed, '2026-10-05 10:00:00');
    appointmentFor($this->professional, AppointmentStatus::Completed, '2026-10-05 12:00:00');
    appointmentFor($this->professional, AppointmentStatus::InProgress, '2026-10-05 13:00:00');
    appointmentFor($this->professional, AppointmentStatus::Cancelled, '2026-10-05 14:00:00');
    appointmentFor($this->professional, AppointmentStatus::NoShow, '2026-10-05 15:00:00');
    appointmentFor(User::factory()->professional($this->clinic)->create(['is_active' => true]), AppointmentStatus::Confirmed, '2026-10-05 16:00:00');

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/professionals/{$this->professional->id}/absences", $this->absencePeriod)
        ->assertConflict()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonPath('conflict', 'appointments')
        ->assertJsonPath('appointments_count', 2);

    expect(ProfessionalAbsence::query()->count())->toBe(0);
});

it('marca a ausência quando no período só há agendamentos encerrados, descartados ou de outro profissional', function (): void {
    appointmentFor($this->professional, AppointmentStatus::Completed, '2026-10-05 12:00:00');
    appointmentFor($this->professional, AppointmentStatus::InProgress, '2026-10-05 13:00:00');
    appointmentFor($this->professional, AppointmentStatus::Cancelled, '2026-10-05 14:00:00');
    appointmentFor($this->professional, AppointmentStatus::NoShow, '2026-10-05 15:00:00');
    appointmentFor($this->professional, AppointmentStatus::Confirmed, '2026-10-05 21:00:00');
    appointmentFor(User::factory()->professional($this->clinic)->create(['is_active' => true]), AppointmentStatus::Confirmed, '2026-10-05 16:00:00');

    Passport::actingAs($this->admin);

    $this->postJson("/api/v1/professionals/{$this->professional->id}/absences", $this->absencePeriod)
        ->assertCreated();
});

it('responde 409 ao mover a ausência para cima de agendamento aberto, mantendo o período anterior', function (): void {
    $absence = ProfessionalAbsence::factory()->create([
        'clinic_id' => $this->clinic->id,
        'user_id' => $this->professional->id,
        'starts_at' => CarbonImmutable::parse('2026-10-01 11:00:00', 'UTC'),
        'ends_at' => CarbonImmutable::parse('2026-10-01 21:00:00', 'UTC'),
    ]);
    appointmentFor($this->professional, AppointmentStatus::Confirmed, '2026-10-05 15:00:00');

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/professionals/{$this->professional->id}/absences/{$absence->id}", $this->absencePeriod)
        ->assertConflict()
        ->assertJsonPath('conflict', 'appointments')
        ->assertJsonPath('appointments_count', 1);

    expect($absence->fresh()->starts_at->utc()->toDateTimeString())->toBe('2026-10-01 11:00:00');
});

it('preserva a contagem de agendamentos ao anexar sugestões ao conflito', function (): void {
    $conflict = (new ResourceConflictException('Conflito.', ResourceConflictKind::Appointments, appointmentsCount: 3))
        ->withSuggestions(['2026-10-05T08:00:00-03:00']);

    expect($conflict->appointmentsCount)->toBe(3)
        ->and($conflict->suggestions)->toBe(['2026-10-05T08:00:00-03:00']);
});
