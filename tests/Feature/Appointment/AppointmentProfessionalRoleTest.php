<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\Support\WeeklyScheduleFixtures;
use Tests\TestCase;

uses(RefreshDatabase::class);

const ROLE_REJECTION_MESSAGE = 'O usuário informado não possui o papel necessário nesta clínica.';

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
        'equipment_id' => null,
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

describe('papel de quem atende no agendamento da recepção', function (): void {
    it('recusa na criação quem não atende, mesmo habilitado ao procedimento', function (string $role): void {
        $response = storeAppointmentWithProfessional(enabledClinicMember($role))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        expect($response->json('details.professional_id'))->toBe([ROLE_REJECTION_MESSAGE]);
        $this->assertDatabaseCount('appointments', 0);
    })->with(['admin', 'receptionist', 'client']);

    it('aceita o owner como profissional na criação', function (): void {
        $owner = enabledClinicMember('owner');

        storeAppointmentWithProfessional($owner)->assertCreated();

        $this->assertDatabaseHas('appointments', ['professional_id' => $owner->id]);
    });

    it('recusa na edição a troca para quem não atende, mesmo habilitado ao procedimento', function (string $role): void {
        $response = updateAppointmentToProfessional(enabledClinicMember($role))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        expect($response->json('details.professional_id'))->toBe([ROLE_REJECTION_MESSAGE]);
        expect(Appointment::sole()->professional_id)->toBe($this->professional->id);
    })->with(['admin', 'receptionist', 'client']);

    it('aceita na edição a troca para o owner', function (): void {
        $owner = enabledClinicMember('owner');

        updateAppointmentToProfessional($owner)
            ->assertOk()
            ->assertJsonPath('data.professional_id', $owner->id);
    });
});
