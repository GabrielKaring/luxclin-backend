<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\CommissionStatus;
use App\Enums\CommissionType;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use App\Services\Financial\CommissionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->service = app(CommissionService::class);
    $this->closeUrl = '/api/v1/commissions/close';

    $this->clinic = Clinic::factory()->create();

    // Com teams:true, o PermissionRegistrar precisa do team context para assignRole
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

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
        'clinic_id' => $this->clinic->id,
        'price' => 200.00,
        'commission_type' => 'percentage',
        'commission_value' => 10,
    ]);

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id' => $this->client->id,
        'procedure_id' => $procedure->id,
        'price' => 200.00,
        'status' => AppointmentStatus::Completed,
        'starts_at' => now()->subHour(),
        'ends_at' => now(),
    ]);

    $commission = $this->service->generateForAppointment($appointment);

    expect($commission->amount)->toEqual('20.00')
        ->and($commission->commission_type)->toBe(CommissionType::Percentage)
        ->and($commission->status)->toBe(CommissionStatus::Open)
        ->and($commission->period)->toBe(now()->format('Y-m'));
});

it('gera comissão de valor fixo', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'price' => 300.00,
        'commission_type' => 'fixed',
        'commission_value' => 50.00,
    ]);

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id' => $this->client->id,
        'procedure_id' => $procedure->id,
        'price' => 300.00,
        'status' => AppointmentStatus::Completed,
        'starts_at' => now()->subHour(),
        'ends_at' => now(),
    ]);

    $commission = $this->service->generateForAppointment($appointment);

    expect($commission->amount)->toEqual('50.00');
});

it('lança exceção ao tentar gerar comissão para agendamento não concluído', function (): void {
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id' => $this->client->id,
        'procedure_id' => $procedure->id,
        'status' => AppointmentStatus::Pending,
    ]);

    expect(fn () => $this->service->generateForAppointment($appointment))
        ->toThrow(DomainException::class);
});

it('é idempotente: não duplica comissão para o mesmo agendamento', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => 'fixed',
        'commission_value' => 30,
    ]);

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id' => $this->client->id,
        'procedure_id' => $procedure->id,
        'status' => AppointmentStatus::Completed,
        'starts_at' => now()->subHour(),
        'ends_at' => now(),
    ]);

    $this->service->generateForAppointment($appointment);
    $this->service->generateForAppointment($appointment);

    expect(Commission::withoutGlobalScopes()->where('appointment_id', $appointment->id)->count())->toBe(1);
});

// ─── Competência da comissão no fuso da clínica ──────────────────────────────

it('lança a comissão no mês local do atendimento noturno, que em UTC já é o mês seguinte', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => 'fixed',
        'commission_value' => 30,
    ]);

    $inicio = CarbonImmutable::parse('2026-05-31 21:00:00', $this->clinic->timezone)->utc();

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id' => $this->client->id,
        'procedure_id' => $procedure->id,
        'price' => 200.00,
        'status' => AppointmentStatus::Completed,
        'starts_at' => $inicio,
        'ends_at' => $inicio->addHour(),
    ]);

    $commission = $this->service->generateForAppointment($appointment);

    expect($appointment->fresh()->starts_at->utc()->toDateTimeString())->toBe('2026-06-01 00:00:00')
        ->and($commission->period)->toBe('2026-05');
});

it('lança a comissão no mês local mesmo quando o instante UTC já pertence ao mês seguinte na virada do ano', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => 'fixed',
        'commission_value' => 30,
    ]);

    $inicio = CarbonImmutable::parse('2026-12-31 22:00:00', $this->clinic->timezone)->utc();

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id' => $this->client->id,
        'procedure_id' => $procedure->id,
        'price' => 200.00,
        'status' => AppointmentStatus::Completed,
        'starts_at' => $inicio,
        'ends_at' => $inicio->addHour(),
    ]);

    $commission = $this->service->generateForAppointment($appointment);

    expect($appointment->fresh()->starts_at->utc()->toDateTimeString())->toBe('2027-01-01 01:00:00')
        ->and($commission->period)->toBe('2026-12');
});

it('segue o fuso da própria clínica ao lançar a competência da comissão', function (): void {
    $manaus = Clinic::factory()->create(['timezone' => 'America/Manaus']);

    app(PermissionRegistrar::class)->setPermissionsTeamId($manaus->id);

    $profissional = User::factory()->create(['clinic_id' => $manaus->id]);
    $profissional->assignRole('professional');

    $procedure = Procedure::factory()->create([
        'clinic_id' => $manaus->id,
        'commission_type' => 'fixed',
        'commission_value' => 30,
    ]);

    // 2026-06-01 02:00 UTC: 31/05 em Manaus (UTC-4), 1º de junho em São Paulo.
    $inicio = CarbonImmutable::parse('2026-06-01 02:00:00', 'UTC');

    $appointment = Appointment::factory()->create([
        'clinic_id' => $manaus->id,
        'professional_id' => $profissional->id,
        'procedure_id' => $procedure->id,
        'price' => 200.00,
        'status' => AppointmentStatus::Completed,
        'starts_at' => $inicio,
        'ends_at' => $inicio->addHour(),
    ]);

    expect($this->service->generateForAppointment($appointment)->period)->toBe('2026-05');
});

// ─── closePeriod ─────────────────────────────────────────────────────────────

it('fecha período com sucesso e retorna resumo', function (): void {
    $period = now()->format('Y-m');
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => 'fixed',
        'commission_value' => 50,
    ]);

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id' => $this->client->id,
        'procedure_id' => $procedure->id,
        'price' => 200.00,
        'status' => AppointmentStatus::Completed,
        'starts_at' => now()->subHour(),
        'ends_at' => now(),
    ]);

    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $appointment->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedure->id,
        'amount' => 50.00,
        'period' => $period,
        'status' => 'open',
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

it('conta no segundo fechamento apenas as comissões que ainda estavam abertas', function (): void {
    $period = '2026-05';

    $this->travelTo('2026-05-10 12:00:00');

    $jaPaga = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'amount' => 50.00,
        'period' => $period,
        'status' => CommissionStatus::Open,
    ]);

    $this->service->closePeriod($this->clinic->id, $period);

    $pagaEm = $jaPaga->fresh()->paid_at;

    $outroProfissional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $outroProfissional->assignRole('professional');

    $this->travelTo('2026-06-02 09:00:00');

    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'amount' => 30.00,
        'period' => $period,
        'status' => CommissionStatus::Open,
    ]);

    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $outroProfissional->id,
        'amount' => 45.00,
        'period' => $period,
        'status' => CommissionStatus::Open,
    ]);

    $result = $this->service->closePeriod($this->clinic->id, $period);

    expect($result['total_commissions'])->toBe(2)
        ->and($result['total_amount'])->toBe(75.0)
        ->and($result['professionals_count'])->toBe(2);

    $reledaJaPaga = $jaPaga->fresh();

    expect($reledaJaPaga->status)->toBe(CommissionStatus::Paid)
        ->and($reledaJaPaga->paid_at->equalTo($pagaEm))->toBeTrue();
});

it('recusa o fechamento de período sem nenhuma comissão em aberto', function (): void {
    expect(fn () => $this->service->closePeriod($this->clinic->id, '2020-01'))
        ->toThrow(ValidationException::class);
});

// ─── HTTP Endpoints ───────────────────────────────────────────────────────────

it('GET /api/v1/commissions retorna lista para admin', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson('/api/v1/commissions')
        ->assertOk()
        ->assertJsonStructure(['data']);
});

it('GET /api/v1/commissions retorna 200 e apenas as próprias comissões para professional', function (): void {
    $ownCommission = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
    ]);

    $colleague = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $colleague->assignRole('professional');

    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $colleague->id,
    ]);

    Passport::actingAs($this->professional);

    $response = $this->getJson('/api/v1/commissions')->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$ownCommission->id]);
});

it('GET /api/v1/commissions retorna 403 para papel sem financial.view-own-commissions', function (): void {
    Passport::actingAs($this->client);

    $this->getJson('/api/v1/commissions')
        ->assertForbidden()
        ->assertJson(['error' => true, 'code' => 'FORBIDDEN']);
});

it('GET /api/v1/financial/summary retorna resumo para admin', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson('/api/v1/financial/summary')
        ->assertOk()
        ->assertJsonStructure(['data' => ['period', 'gross_revenue', 'total_commissions', 'net_profit']]);
});

it('POST /api/v1/commissions/close fecha o que entrou depois em período já fechado antes', function (): void {
    Passport::actingAs($this->admin);

    $period = '2025-01';
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);
    $appt = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id' => $this->client->id,
        'procedure_id' => $procedure->id,
    ]);

    $jaPaga = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $appt->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedure->id,
        'amount' => 70.00,
        'period' => $period,
        'status' => CommissionStatus::Paid,
        'paid_at' => '2025-02-05 10:00:00',
    ]);

    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedure->id,
        'amount' => 120.00,
        'period' => $period,
        'status' => CommissionStatus::Open,
    ]);

    $response = $this->postJson($this->closeUrl, ['period' => $period])->assertOk();

    expect($response->json('data.total_commissions'))->toBe(1)
        ->and((float) $response->json('data.total_amount'))->toBe(120.0)
        ->and($response->json('data.professionals_count'))->toBe(1);

    $reledaJaPaga = $jaPaga->fresh();

    expect($reledaJaPaga->status)->toBe(CommissionStatus::Paid)
        ->and($reledaJaPaga->paid_at->toDateTimeString())->toBe('2025-02-05 10:00:00');
});

it('POST /api/v1/commissions/close retorna 422 quando não há comissão em aberto no período', function (): void {
    Passport::actingAs($this->admin);

    // A mesma recusa cobre período vazio e período todo pago, então a frase
    // não pode voltar a falar de atendimento concluído: eles podem existir.
    $this->postJson($this->closeUrl, ['period' => '2020-01'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.period', ['Não há comissão em aberto neste período.']);
});

it('POST /api/v1/commissions/close retorna 403 para professional', function (): void {
    Passport::actingAs($this->professional);

    $this->postJson($this->closeUrl, ['period' => now()->format('Y-m')])
        ->assertForbidden();
});
