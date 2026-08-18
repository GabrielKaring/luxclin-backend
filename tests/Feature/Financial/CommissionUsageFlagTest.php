<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\CommissionStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Configuração de comissão nas respostas do financeiro
|--------------------------------------------------------------------------
|
| O extrato (meta) e o resumo financeiro dizem se a clínica trabalha com
| comissão. Sem esse campo, um período sem nenhum lançamento é indistinguível
| de uma clínica que não usa comissão: em ambos os casos os totais são zero.
| O campo vem da clínica do usuário autenticado, não do conteúdo do período.
|
*/

uses(RefreshDatabase::class);

const FLAG_EXTRACT_URL = '/api/v1/commissions';
const FLAG_SUMMARY_URL = '/api/v1/financial/summary';
const FLAG_CLOSE_URL = '/api/v1/commissions/close';

function flagMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId]);
    $user->assignRole($role);

    return $user;
}

/** Atendimento concluído — a origem do faturamento do resumo. */
function flagCompletedAppointment(string $clinicId, string $professionalId, string $startsAt, float $price): Appointment
{
    $inicio = CarbonImmutable::parse($startsAt);

    return Appointment::factory()->create([
        'clinic_id' => $clinicId,
        'professional_id' => $professionalId,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinicId]),
        'status' => AppointmentStatus::Completed,
        'price' => $price,
        'starts_at' => $inicio,
        'ends_at' => $inicio->addHour(),
    ]);
}

/**
 * Comissão em aberto e o atendimento concluído que a originou: com a flag
 * ligada os dois nascem juntos, e o resumo lê um valor de cada lado.
 */
function flagCommission(string $clinicId, string $professionalId, string $period, float $price, float $amount): Commission
{
    static $used = [];

    $key = $period.'|'.$professionalId;
    $used[$key] = ($used[$key] ?? -1) + 1;

    // O mês de competência é recortado no fuso da clínica: o horário nasce no
    // relógio dela e só então vira o instante UTC que starts_at guarda.
    $startsAt = CarbonImmutable::createFromFormat('!Y-m', $period, Clinic::query()->findOrFail($clinicId)->timezone)
        ->setTime(8, 0)
        ->addHours($used[$key])
        ->utc();

    $appointment = flagCompletedAppointment($clinicId, $professionalId, $startsAt->toDateTimeString(), $price);

    return Commission::factory()->create([
        'clinic_id' => $clinicId,
        'appointment_id' => $appointment->id,
        'professional_id' => $professionalId,
        'period' => $period,
        'price' => $price,
        'amount' => $amount,
        'status' => CommissionStatus::Open,
        'paid_at' => null,
    ]);
}

// ─── Extrato de comissões ───────────────────────────────────────────────────

it('marca no extrato a clínica que trabalha com comissão, com ou sem lançamento no período', function (): void {
    $clinic = Clinic::factory()->create(['uses_commission' => true]);
    $professional = flagMember($clinic->id, 'professional');

    flagCommission($clinic->id, $professional->id, '2026-05', 500.00, 50.00);

    Passport::actingAs(flagMember($clinic->id, 'admin'));

    $this->getJson(FLAG_EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonStructure(['meta' => ['period', 'total_amount', 'commissions_count', 'period_status', 'paid_at', 'uses_commission']])
        ->assertJsonPath('meta.uses_commission', true)
        ->assertJsonPath('meta.commissions_count', 1);

    $this->getJson(FLAG_EXTRACT_URL.'?period=2026-06')
        ->assertOk()
        ->assertJsonPath('meta.uses_commission', true)
        ->assertJsonPath('meta.commissions_count', 0);
});

it('distingue no extrato vazio a clínica sem comissão da clínica que só não teve lançamento no período', function (): void {
    $withoutCommission = Clinic::factory()->create(['uses_commission' => false]);
    $withCommission = Clinic::factory()->create(['uses_commission' => true]);

    $adminWithout = flagMember($withoutCommission->id, 'admin');
    $adminWith = flagMember($withCommission->id, 'admin');

    Passport::actingAs($adminWithout);

    $response = $this->getJson(FLAG_EXTRACT_URL.'?period=2026-05')->assertOk();

    expect($response->json('data'))->toBe([])
        ->and($response->json('meta.uses_commission'))->toBeFalse()
        ->and($response->json('meta.commissions_count'))->toBe(0)
        ->and((float) $response->json('meta.total_amount'))->toBe(0.0)
        ->and($response->json('meta.period_status'))->toBe('open');

    Passport::actingAs($adminWith);

    $this->getJson(FLAG_EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonPath('meta.uses_commission', true)
        ->assertJsonPath('meta.commissions_count', 0);
});

it('entrega ao profissional a configuração de comissão no próprio extrato', function (): void {
    $clinic = Clinic::factory()->create(['uses_commission' => false]);
    $professional = flagMember($clinic->id, 'professional');

    flagCommission($clinic->id, $professional->id, '2026-05', 500.00, 50.00);

    Passport::actingAs($professional);

    $this->getJson(FLAG_EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonPath('meta.uses_commission', false)
        ->assertJsonPath('meta.commissions_count', 1);
});

// ─── Resumo financeiro ──────────────────────────────────────────────────────

it('marca no resumo a clínica que trabalha com comissão, com ou sem lançamento no período', function (): void {
    $clinic = Clinic::factory()->create(['uses_commission' => true]);
    $professional = flagMember($clinic->id, 'professional');

    flagCommission($clinic->id, $professional->id, '2026-05', 500.00, 50.00);

    Passport::actingAs(flagMember($clinic->id, 'owner'));

    $comFaturamento = $this->getJson(FLAG_SUMMARY_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonStructure(['data' => ['period', 'gross_revenue', 'total_commissions', 'net_profit', 'uses_commission']])
        ->assertJsonPath('data.uses_commission', true);

    expect((float) $comFaturamento->json('data.gross_revenue'))->toBe(500.0);

    $semLancamento = $this->getJson(FLAG_SUMMARY_URL.'?period=2026-06')
        ->assertOk()
        ->assertJsonPath('data.uses_commission', true);

    expect((float) $semLancamento->json('data.gross_revenue'))->toBe(0.0)
        ->and((float) $semLancamento->json('data.total_commissions'))->toBe(0.0);
});

it('distingue no resumo zerado a clínica sem comissão da clínica que só não teve lançamento no período', function (): void {
    $withoutCommission = Clinic::factory()->create(['uses_commission' => false]);
    $withCommission = Clinic::factory()->create(['uses_commission' => true]);

    Passport::actingAs(flagMember($withoutCommission->id, 'admin'));

    $response = $this->getJson(FLAG_SUMMARY_URL.'?period=2026-05')->assertOk();

    expect($response->json('data.uses_commission'))->toBeFalse()
        ->and((float) $response->json('data.gross_revenue'))->toBe(0.0)
        ->and((float) $response->json('data.total_commissions'))->toBe(0.0);

    Passport::actingAs(flagMember($withCommission->id, 'admin'));

    $this->getJson(FLAG_SUMMARY_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonPath('data.uses_commission', true);
});

// ─── Fechamento de período ──────────────────────────────────────────────────

it('recusa o fechamento de período na clínica que não trabalha com comissão, mesmo havendo comissão em aberto', function (): void {
    $clinic = Clinic::factory()->create(['uses_commission' => false]);
    $professional = flagMember($clinic->id, 'professional');

    $aberta = flagCommission($clinic->id, $professional->id, '2026-05', 500.00, 50.00);

    Passport::actingAs(flagMember($clinic->id, 'admin'));

    $this->postJson(FLAG_CLOSE_URL, ['period' => '2026-05'])
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.period', ['Esta clínica não trabalha com comissão.']);

    $relida = $aberta->fresh();

    expect($relida->status)->toBe(CommissionStatus::Open)
        ->and($relida->paid_at)->toBeNull();
});

it('fecha o período da clínica que trabalha com comissão', function (): void {
    $clinic = Clinic::factory()->create(['uses_commission' => true]);
    $professional = flagMember($clinic->id, 'professional');

    $aberta = flagCommission($clinic->id, $professional->id, '2026-05', 500.00, 50.00);

    Passport::actingAs(flagMember($clinic->id, 'admin'));

    $this->postJson(FLAG_CLOSE_URL, ['period' => '2026-05'])
        ->assertOk()
        ->assertJsonPath('data.total_commissions', 1);

    expect($aberta->fresh()->status)->toBe(CommissionStatus::Paid);
});

it('mostra o faturamento dos atendimentos na clínica que não trabalha com comissão', function (): void {
    $clinic = Clinic::factory()->create(['uses_commission' => false]);
    $professional = flagMember($clinic->id, 'professional');

    // A clínica que remunera por salário fixo não gera comissão nenhuma: o
    // faturamento do resumo só pode vir dos atendimentos concluídos.
    flagCompletedAppointment($clinic->id, $professional->id, '2026-05-04 09:00:00', 250.00);
    flagCompletedAppointment($clinic->id, $professional->id, '2026-05-04 11:00:00', 150.00);
    flagCompletedAppointment($clinic->id, $professional->id, '2026-06-04 09:00:00', 9000.00);

    Passport::actingAs(flagMember($clinic->id, 'admin'));

    $response = $this->getJson(FLAG_SUMMARY_URL.'?period=2026-05')->assertOk();

    expect(Commission::count())->toBe(0)
        ->and($response->json('data.uses_commission'))->toBeFalse()
        ->and((float) $response->json('data.gross_revenue'))->toBe(400.0)
        ->and((float) $response->json('data.total_commissions'))->toBe(0.0)
        ->and((float) $response->json('data.net_profit'))->toBe(400.0);
});
