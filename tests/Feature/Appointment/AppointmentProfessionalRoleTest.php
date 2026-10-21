<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClinicRole;
use App\Models\Appointment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\Support\WeeklyScheduleFixtures;
use Tests\TestCase;

uses(RefreshDatabase::class);

const NOT_ATTENDING_REJECTION_MESSAGE = 'O usuário informado não atende nesta clínica.';

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-05 12:00:00');

    WeeklyScheduleFixtures::boot($this);
});

function enabledClinicMember(string $role): User
{
    /** @var TestCase $test */
    $test = test();

    $member = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
    $member->assignRole($role);
    $test->procedure->professionals()->attach($member->id);

    return $member;
}

function enabledClinicMemberWithProfile(ClinicRole $role): User
{
    /** @var TestCase $test */
    $test = test();

    $member = User::factory()->professional($test->clinic, $role)->create(['is_active' => true]);
    $test->procedure->professionals()->attach($member->id);

    return $member;
}

function storeAppointmentWithProfessional(User $professional): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->postJson('/api/v1/appointments', [
        'client_id' => $test->client->id,
        'professional_id' => $professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => '2026-08-06T10:00:00',
    ]);
}

function updateAppointmentToProfessional(User $professional): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    $appointment = Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => Carbon::parse('2026-08-06 13:00:00'),
        'ends_at' => Carbon::parse('2026-08-06 14:00:00'),
        'status' => AppointmentStatus::Pending,
    ]);

    Passport::actingAs($test->receptionist);

    return $test->putJson("/api/v1/appointments/{$appointment->id}", [
        'professional_id' => $professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => '2026-08-06T10:00:00',
    ]);
}

describe('perfil de quem atende no agendamento da recepção', function (): void {
    it('recusa na criação quem não tem perfil profissional, qualquer que seja o papel, mesmo habilitado ao procedimento', function (string $role): void {
        $response = storeAppointmentWithProfessional(enabledClinicMember($role))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        expect($response->json('details.professional_id'))->toBe([NOT_ATTENDING_REJECTION_MESSAGE]);
        $this->assertDatabaseCount('appointments', 0);
    })->with(['professional', 'owner', 'admin', 'client']);

    it('aceita na criação quem tem perfil profissional, qualquer que seja o papel', function (ClinicRole $role): void {
        $member = enabledClinicMemberWithProfile($role);

        storeAppointmentWithProfessional($member)->assertCreated();

        $this->assertDatabaseHas('appointments', ['professional_id' => $member->id]);
    })->with([ClinicRole::Receptionist, ClinicRole::Admin, ClinicRole::Owner]);

    it('recusa na edição a troca para quem não tem perfil profissional, mesmo habilitado ao procedimento', function (): void {
        $response = updateAppointmentToProfessional(enabledClinicMember('professional'))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        expect($response->json('details.professional_id'))->toBe([NOT_ATTENDING_REJECTION_MESSAGE]);
        expect(Appointment::sole()->professional_id)->toBe($this->professional->id);
    });
});
