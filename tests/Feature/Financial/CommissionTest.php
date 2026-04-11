<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use App\Services\Financial\CommissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->service = app(CommissionService::class);

    $this->clinic = Clinic::factory()->create();

    // Com teams:true, o PermissionRegistrar precisa do team context para assignRole
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->admin->assignRole('admin');

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->professional->assignRole('professional');

    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->client->assignRole('client');
});

// ─── generateForAppointment ───────────────────────────────────────────────────

it('gera comissão percentual ao concluir agendamento', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id'        => $this->clinic->id,
        'price'            => 200.00,
        'commission_type'  => 'percentage',
        'commission_value' => 10,
    ]);

    $appointment = Appointment::factory()->create([
        'clinic_id'       => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id'       => $this->client->id,
        'procedure_id'    => $procedure->id,
        'price'           => 200.00,
        'status'          => Appointment::STATUS_COMPLETED,
        'starts_at'       => now()->subHour(),
        'ends_at'         => now(),
    ]);

    $commission = $this->service->generateForAppointment($appointment);

    expect($commission->amount)->toEqual('20.00')
        ->and($commission->commission_type)->toBe('percentage')
        ->and($commission->status)->toBe('open')
        ->and($commission->period)->toBe(now()->format('Y-m'));
});

it('gera comissão de valor fixo', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id'        => $this->clinic->id,
        'price'            => 300.00,
        'commission_type'  => 'fixed',
        'commission_value' => 50.00,
    ]);

    $appointment = Appointment::factory()->create([
        'clinic_id'       => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id'       => $this->client->id,
        'procedure_id'    => $procedure->id,
        'price'           => 300.00,
        'status'          => Appointment::STATUS_COMPLETED,
        'starts_at'       => now()->subHour(),
        'ends_at'         => now(),
    ]);

    $commission = $this->service->generateForAppointment($appointment);

    expect($commission->amount)->toEqual('50.00');
});

it('lança exceção ao tentar gerar comissão para agendamento não concluído', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    $appointment = Appointment::factory()->create([
        'clinic_id'       => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id'       => $this->client->id,
        'procedure_id'    => $procedure->id,
        'status'          => Appointment::STATUS_PENDING,
    ]);

    expect(fn () => $this->service->generateForAppointment($appointment))
        ->toThrow(\DomainException::class);
});

it('é idempotente: não duplica comissão para o mesmo agendamento', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id'        => $this->clinic->id,
        'commission_type'  => 'fixed',
        'commission_value' => 30,
    ]);

    $appointment = Appointment::factory()->create([
        'clinic_id'       => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id'       => $this->client->id,
        'procedure_id'    => $procedure->id,
        'status'          => Appointment::STATUS_COMPLETED,
        'starts_at'       => now()->subHour(),
        'ends_at'         => now(),
    ]);

    $this->service->generateForAppointment($appointment);
    $this->service->generateForAppointment($appointment);

    expect(Commission::withoutGlobalScopes()->where('appointment_id', $appointment->id)->count())->toBe(1);
});

// ─── closePeriod ─────────────────────────────────────────────────────────────

it('fecha período com sucesso e retorna resumo', function (): void {
    $period    = now()->format('Y-m');
    $procedure = Procedure::factory()->create([
        'clinic_id'        => $this->clinic->id,
        'commission_type'  => 'fixed',
        'commission_value' => 50,
    ]);

    $appointment = Appointment::factory()->create([
        'clinic_id'       => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id'       => $this->client->id,
        'procedure_id'    => $procedure->id,
        'price'           => 200.00,
        'status'          => Appointment::STATUS_COMPLETED,
        'starts_at'       => now()->subHour(),
        'ends_at'         => now(),
    ]);

    Commission::factory()->create([
        'clinic_id'       => $this->clinic->id,
        'appointment_id'  => $appointment->id,
        'professional_id' => $this->professional->id,
        'procedure_id'    => $procedure->id,
        'amount'          => 50.00,
        'period'          => $period,
        'status'          => 'open',
    ]);

    $result = $this->service->closePeriod($this->clinic->id, $period);

    expect($result['total_commissions'])->toBe(1)
        ->and($result['total_amount'])->toBe(50.0)
        ->and($result['professionals_count'])->toBe(1);

    expect(Commission::withoutGlobalScopes()
        ->where('period', $period)
        ->where('status', 'paid')
        ->count()
    )->toBe(1);
});

it('retorna 409 ao tentar fechar período já fechado', function (): void {
    $period = now()->format('Y-m');

    Commission::factory()->create([
        'clinic_id'       => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'procedure_id'    => Procedure::factory()->create(['clinic_id' => $this->clinic->id])->id,
        'appointment_id'  => Appointment::factory()->create([
            'clinic_id'       => $this->clinic->id,
            'professional_id' => $this->professional->id,
            'client_id'       => $this->client->id,
            'procedure_id'    => Procedure::factory()->create(['clinic_id' => $this->clinic->id])->id,
        ])->id,
        'period' => $period,
        'status' => 'paid',
        'paid_at' => now(),
    ]);

    expect(fn () => $this->service->closePeriod($this->clinic->id, $period))
        ->toThrow(\DomainException::class, 'Period already closed');
});

it('retorna 422 ao fechar período sem atendimentos completed', function (): void {
    expect(fn () => $this->service->closePeriod($this->clinic->id, '2020-01'))
        ->toThrow(\UnderflowException::class, 'No completed appointments in this period');
});

// ─── HTTP Endpoints ───────────────────────────────────────────────────────────

it('GET /api/v1/commissions retorna lista para admin', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson('/api/v1/commissions')
        ->assertOk()
        ->assertJsonStructure(['data']);
});

it('GET /api/v1/commissions retorna 403 para não-admin', function (): void {
    Passport::actingAs($this->professional);

    $this->getJson('/api/v1/commissions')
        ->assertForbidden();
});

it('GET /api/v1/financial/summary retorna resumo para admin', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson('/api/v1/financial/summary')
        ->assertOk()
        ->assertJsonStructure(['data' => ['period', 'gross_revenue', 'total_commissions', 'net_profit']]);
});

it('POST /api/v1/commissions/close retorna 409 para período já fechado', function (): void {
    Passport::actingAs($this->admin);

    $period    = '2025-01';
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $appt      = Appointment::factory()->create([
        'clinic_id'       => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id'       => $this->client->id,
        'procedure_id'    => $procedure->id,
    ]);

    Commission::factory()->create([
        'clinic_id'       => $this->clinic->id,
        'appointment_id'  => $appt->id,
        'professional_id' => $this->professional->id,
        'procedure_id'    => $procedure->id,
        'period'          => $period,
        'status'          => 'paid',
        'paid_at'         => now(),
    ]);

    $this->postJson('/api/v1/commissions/close', ['period' => $period])
        ->assertStatus(409)
        ->assertJson(['message' => 'Period already closed']);
});

it('POST /api/v1/commissions/close retorna 422 para período sem atendimentos', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/commissions/close', ['period' => '2020-01'])
        ->assertStatus(422);
});

it('POST /api/v1/commissions/close retorna 403 para professional', function (): void {
    Passport::actingAs($this->professional);

    $this->postJson('/api/v1/commissions/close', ['period' => now()->format('Y-m')])
        ->assertForbidden();
});
