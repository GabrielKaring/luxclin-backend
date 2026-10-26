<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\PlanCode;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use App\Services\Financial\CommissionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const COMMISSION_MODULE_SINCE = '2026-10-01 09:00:00';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-10-10 12:00:00', 'UTC'));
    config(['billing.enforce_modules' => true]);
});

function commissionModuleMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

it('gera comissão ao finalizar o prontuário só com o módulo financeiro e atendimento a partir do marco dele, salvo com a limitação desligada', function (PlanCode $plan, ?string $since, string $startsAt, bool $enforceModules, int $commissions): void {
    config(['billing.enforce_modules' => $enforceModules]);
    $clinic = Clinic::factory()->subscribed($plan)->create(['uses_commission' => true, 'financial_module_since' => $since]);
    $professional = commissionModuleMember($clinic, 'professional');
    $client = commissionModuleMember($clinic, 'client');
    $procedure = Procedure::factory()->create(['clinic_id' => $clinic->id, 'commission_type' => 'percentage', 'commission_value' => 10.00]);
    $start = CarbonImmutable::parse($startsAt, 'UTC');
    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'status' => AppointmentStatus::InProgress,
        'price' => 200.00,
        'starts_at' => $start,
        'ends_at' => $start->addHour(),
    ]);
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $clinic->id,
        'appointment_id' => $appointment->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
    ]);
    Passport::actingAs($professional);

    $response = $this->postJson("/api/v1/records/{$record->id}/finalize")->assertOk();

    expect($appointment->fresh()->status)->toBe(AppointmentStatus::Completed)
        ->and(Commission::query()->where('appointment_id', $appointment->id)->count())->toBe($commissions)
        ->and($response->json('data'))->toHaveKey('commission')
        ->and($response->json('data.commission.professional.id'))->toBe($commissions === 1 ? $professional->id : null)
        ->and($response->json('data.commission') === null)->toBe($commissions === 0);
})->with([
    'Profissional sem marco, atendimento antigo' => [PlanCode::Profissional, null, '2020-03-10 10:00:00', true, 1],
    'Profissional, atendimento no instante do marco' => [PlanCode::Profissional, COMMISSION_MODULE_SINCE, COMMISSION_MODULE_SINCE, true, 1],
    'Profissional, atendimento um minuto antes do marco' => [PlanCode::Profissional, COMMISSION_MODULE_SINCE, '2026-10-01 08:59:00', true, 0],
    'Essencial, atendimento recente' => [PlanCode::Essencial, null, '2026-10-05 10:00:00', true, 0],
    'Essencial com a limitação desligada' => [PlanCode::Essencial, null, '2026-09-01 10:00:00', false, 1],
]);

it('não rastreia nem fecha comissão da clínica no Essencial, mesmo com o uso de comissão ligado', function (): void {
    $clinic = Clinic::factory()->subscribed(PlanCode::Essencial)->create(['uses_commission' => true]);
    $commissions = app(CommissionService::class);

    expect($commissions->tracksCommissionIn($clinic->id, '2026-09'))->toBeFalse()
        ->and(fn () => $commissions->closePeriod($clinic->id, '2026-09'))
        ->toThrow(ValidationException::class, 'Esta clínica não trabalha com comissão.');
});
