<?php

declare(strict_types=1);

use App\Enums\PlanCode;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const COMMISSION_FORECAST_DAY = '2026-10-05';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-10-10 12:00:00', 'UTC'));
    config(['billing.enforce_modules' => true]);
});

function commissionForecastAppointment(Clinic $clinic): array
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $receptionist = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $receptionist->assignRole('receptionist');

    $professional = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $professional->assignRole('professional');

    $client = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $client->assignRole('client');

    $startsAt = CarbonImmutable::parse(COMMISSION_FORECAST_DAY.' 13:00:00', 'UTC');

    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id])->id,
        'room_id' => Room::factory()->create(['clinic_id' => $clinic->id])->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
    ]);

    return [$receptionist, $appointment];
}

it('diz no detalhe do agendamento se finalizar o atendimento vai lançar comissão', function (PlanCode $plan, bool $usesCommission, ?string $financialSince, bool $expected): void {
    $clinic = Clinic::factory()->subscribed($plan)->create([
        'timezone' => 'America/Sao_Paulo',
        'uses_commission' => $usesCommission,
        'financial_module_since' => $financialSince,
    ]);
    [$receptionist, $appointment] = commissionForecastAppointment($clinic);

    Passport::actingAs($receptionist);

    $response = $this->getJson("/api/v1/appointments/{$appointment->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $appointment->id);

    expect($response->json('data.generates_commission'))->toBe($expected);
})->with([
    'clínica com comissão e plano com financeiro' => [PlanCode::Profissional, true, null, true],
    'clínica sem comissão' => [PlanCode::Profissional, false, null, false],
    'plano sem o módulo financeiro' => [PlanCode::Essencial, true, null, false],
    'atendimento anterior ao início do módulo financeiro' => [PlanCode::Profissional, true, '2026-10-05 13:01:00', false],
]);

it('não traz a previsão de comissão na listagem da agenda', function (): void {
    $clinic = Clinic::factory()->subscribed(PlanCode::Profissional)->create([
        'timezone' => 'America/Sao_Paulo',
        'uses_commission' => true,
    ]);
    [$receptionist, $appointment] = commissionForecastAppointment($clinic);

    Passport::actingAs($receptionist);

    $this->getJson('/api/v1/appointments?date='.COMMISSION_FORECAST_DAY)
        ->assertOk()
        ->assertJsonPath('data.0.id', $appointment->id)
        ->assertJsonMissingPath('data.0.generates_commission');
});
