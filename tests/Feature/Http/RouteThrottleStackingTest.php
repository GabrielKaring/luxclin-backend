<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const STACKING_UPLOAD_PER_MINUTE = 20;

const STACKING_EXPORT_PER_MINUTE = 5;

function stackingMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function stackingUploadAttempt(Appointment $appointment, ClinicalRecord $record): TestResponse
{
    return test()->postJson(
        "/api/v1/appointments/{$appointment->id}/records/{$record->id}/photos",
        [],
    );
}

function stackingExportAttempt(): TestResponse
{
    return test()->getJson('/api/v1/financial/export?period=2026-05');
}

beforeEach(function (): void {
    Storage::fake('clinical');
    config(['clinical.disk' => 'clinical']);

    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->professional = stackingMember($this->clinic->id, 'professional');
    $this->admin = stackingMember($this->clinic->id, 'admin');
    $this->client = stackingMember($this->clinic->id, 'client');
    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    $this->appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'status' => AppointmentStatus::Completed,
    ]);

    $this->record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $this->appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);
});

it('barra o upload clínico em 20 por minuto, antes do teto de escrita de 60', function (): void {
    Passport::actingAs($this->professional);

    foreach (range(1, STACKING_UPLOAD_PER_MINUTE) as $_) {
        stackingUploadAttempt($this->appointment, $this->record)->assertStatus(422);
    }

    stackingUploadAttempt($this->appointment, $this->record)->assertStatus(429);
});

it('barra a exportação financeira em 5 por minuto, mesmo abaixo do teto de escrita de 60', function (): void {
    Passport::actingAs($this->admin);

    foreach (range(1, STACKING_EXPORT_PER_MINUTE) as $_) {
        stackingExportAttempt()->assertOk();
    }

    stackingExportAttempt()->assertStatus(429);
});

it('libera a exportação de novo assim que o minuto vira, sem esperar a janela da hora', function (): void {
    $this->travelTo('2026-05-20 12:00:00');

    Passport::actingAs($this->admin);

    foreach (range(1, STACKING_EXPORT_PER_MINUTE) as $_) {
        stackingExportAttempt()->assertOk();
    }

    stackingExportAttempt()->assertStatus(429);

    $this->travelTo('2026-05-20 12:01:01');

    stackingExportAttempt()->assertOk();
});

it('acumula o teto de hora da exportação através de minutos distintos, e não reseta a cada janela de minuto', function (): void {
    $this->travelTo('2026-05-20 12:00:00');

    Passport::actingAs($this->admin);

    $exportPerHour = 30;
    $minutesNeeded = intdiv($exportPerHour, STACKING_EXPORT_PER_MINUTE);

    foreach (range(1, $minutesNeeded) as $minute) {
        $this->travelTo("2026-05-20 12:0{$minute}:00");

        foreach (range(1, STACKING_EXPORT_PER_MINUTE) as $_) {
            stackingExportAttempt()->assertOk();
        }
    }

    $this->travelTo('2026-05-20 12:07:00');

    stackingExportAttempt()->assertStatus(429);
});

it('não gasta o orçamento da exportação financeira ao estourar o teto de upload clínico do mesmo usuário', function (): void {
    Passport::actingAs($this->admin);

    foreach (range(1, STACKING_UPLOAD_PER_MINUTE) as $_) {
        stackingUploadAttempt($this->appointment, $this->record);
    }

    stackingUploadAttempt($this->appointment, $this->record)->assertStatus(429);

    stackingExportAttempt()->assertOk();
});
