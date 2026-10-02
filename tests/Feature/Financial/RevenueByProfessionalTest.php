<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const REVENUE_BY_PROFESSIONAL_URL = '/api/v1/financial/revenue-by-professional';

function byProfessionalMember(string $clinicId, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, ...$attributes]);
    $user->assignRole($role);

    return $user;
}

function byProfessionalAppointmentAt(
    string $clinicId,
    string $professionalId,
    float $price,
    string $localMoment,
    AppointmentStatus $status = AppointmentStatus::Completed,
): Appointment {
    $startsAt = CarbonImmutable::parse($localMoment, Clinic::query()->findOrFail($clinicId)->timezone)->utc();

    return Appointment::factory()->create([
        'clinic_id' => $clinicId,
        'professional_id' => $professionalId,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinicId]),
        'status' => $status,
        'price' => $price,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addMinute(),
        'cancelled_at' => $status === AppointmentStatus::Cancelled ? $startsAt : null,
    ]);
}

function byProfessionalCommission(Appointment $appointment, float $amount, string $period = '2026-05'): Commission
{
    return Commission::factory()->create([
        'clinic_id' => $appointment->clinic_id,
        'appointment_id' => $appointment->id,
        'professional_id' => $appointment->professional_id,
        'procedure_id' => $appointment->procedure_id,
        'price' => $appointment->price,
        'amount' => $amount,
        'period' => $period,
    ]);
}

function byProfessionalRow(array $rows, string $professionalId): array
{
    return collect($rows)->firstWhere('professional_id', $professionalId);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create(['uses_commission' => true]);

    $this->admin = byProfessionalMember($this->clinic->id, 'admin');
    $this->owner = byProfessionalMember($this->clinic->id, 'owner');
    $this->receptionist = byProfessionalMember($this->clinic->id, 'receptionist');
    $this->professional = byProfessionalMember($this->clinic->id, 'professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
});

it('devolve uma linha por profissional com exatamente identificador, nome, situação, sessões, faturamento e repasse, da maior receita para a menor e com empate por nome e depois por id', function (): void {
    $zeca = byProfessionalMember($this->clinic->id, 'professional', ['name' => 'Zeca']);
    $bia = byProfessionalMember($this->clinic->id, 'professional', ['name' => 'Bia']);
    $ana = byProfessionalMember($this->clinic->id, 'professional', ['name' => 'Ana']);
    $caioMaiorId = byProfessionalMember($this->clinic->id, 'professional', ['name' => 'Caio', 'id' => '01930000-0000-7000-8000-0000000000f0']);
    $caioMenorId = byProfessionalMember($this->clinic->id, 'professional', ['name' => 'Caio', 'id' => '01930000-0000-7000-8000-00000000000f']);

    $atendimento = byProfessionalAppointmentAt($this->clinic->id, $zeca->id, 600.25, '2026-05-04 09:00:00');
    byProfessionalAppointmentAt($this->clinic->id, $zeca->id, 299.75, '2026-05-05 09:00:00');
    byProfessionalCommission($atendimento, 60.03);
    byProfessionalAppointmentAt($this->clinic->id, $bia->id, 500.00, '2026-05-04 09:00:00');
    byProfessionalAppointmentAt($this->clinic->id, $ana->id, 500.00, '2026-05-04 09:00:00');
    byProfessionalAppointmentAt($this->clinic->id, $caioMaiorId->id, 100.00, '2026-05-04 09:00:00');
    byProfessionalAppointmentAt($this->clinic->id, $caioMenorId->id, 100.00, '2026-05-04 09:00:00');

    Passport::actingAs($this->admin);

    $rows = $this->getJson(REVENUE_BY_PROFESSIONAL_URL.'?period=2026-05')->assertOk()->json('data');

    expect(array_column($rows, 'professional_id'))->toBe([$zeca->id, $ana->id, $bia->id, $caioMenorId->id, $caioMaiorId->id])
        ->and(array_keys($rows[0]))->toBe(['professional_id', 'name', 'is_deleted', 'sessions', 'gross_revenue', 'commissions'])
        ->and($rows[0]['name'])->toBe('Zeca')
        ->and($rows[0]['is_deleted'])->toBeFalse()
        ->and($rows[0]['sessions'])->toBeInt()->toBe(2)
        ->and($rows[0]['gross_revenue'])->not->toBeString()
        ->and((float) $rows[0]['gross_revenue'])->toBe(900.0)
        ->and($rows[0]['commissions'])->not->toBeString()
        ->and((float) $rows[0]['commissions'])->toBe(60.03);
});

it('fecha a soma do faturamento e do repasse por profissional com o resumo financeiro do mesmo período', function (): void {
    $colega = byProfessionalMember($this->clinic->id, 'professional');

    byProfessionalCommission(byProfessionalAppointmentAt($this->clinic->id, $this->professional->id, 320.50, '2026-05-04 09:00:00'), 32.05);
    byProfessionalCommission(byProfessionalAppointmentAt($this->clinic->id, $this->professional->id, 79.50, '2026-05-20 09:00:00'), 7.95);
    byProfessionalCommission(byProfessionalAppointmentAt($this->clinic->id, $colega->id, 1000.00, '2026-05-10 09:00:00'), 150.00);
    byProfessionalAppointmentAt($this->clinic->id, $colega->id, 999.00, '2026-05-11 09:00:00', AppointmentStatus::Cancelled);
    byProfessionalCommission(byProfessionalAppointmentAt($this->clinic->id, $colega->id, 800.00, '2026-04-10 09:00:00'), 80.00, '2026-04');

    Passport::actingAs($this->owner);

    $rows = $this->getJson(REVENUE_BY_PROFESSIONAL_URL.'?period=2026-05')->assertOk()->json('data');
    $summary = $this->getJson('/api/v1/financial/summary?period=2026-05')->assertOk()->json('data');

    expect(round(array_sum(array_column($rows, 'gross_revenue')), 2))->toBe(round((float) $summary['gross_revenue'], 2))
        ->and(round(array_sum(array_column($rows, 'commissions')), 2))->toBe(round((float) $summary['total_commissions'], 2))
        ->and((float) $summary['gross_revenue'])->toBe(1400.0)
        ->and((float) $summary['total_commissions'])->toBe(190.0);
});

it('devolve repasse zero, e não nulo, ao profissional que concluiu atendimento sem comissão lançada na clínica que trabalha com comissão', function (): void {
    byProfessionalAppointmentAt($this->clinic->id, $this->professional->id, 250.00, '2026-05-04 09:00:00');

    Passport::actingAs($this->admin);

    $rows = $this->getJson(REVENUE_BY_PROFESSIONAL_URL.'?period=2026-05')->assertOk()->json('data');

    expect($rows[0]['commissions'])->not->toBeNull()
        ->and((float) $rows[0]['commissions'])->toBe(0.0);
});

it('devolve o repasse gravado, e zero a quem não tem comissão, no mês com histórico da clínica que não trabalha com comissão', function (): void {
    $semComissao = Clinic::factory()->create(['uses_commission' => false]);
    $admin = byProfessionalMember($semComissao->id, 'admin');
    $profissional = byProfessionalMember($semComissao->id, 'professional');
    $colega = byProfessionalMember($semComissao->id, 'professional');

    byProfessionalCommission(byProfessionalAppointmentAt($semComissao->id, $profissional->id, 400.00, '2026-05-04 09:00:00'), 40.00);
    byProfessionalAppointmentAt($semComissao->id, $colega->id, 300.00, '2026-05-04 09:00:00');

    Passport::actingAs($admin);

    $rows = $this->getJson(REVENUE_BY_PROFESSIONAL_URL.'?period=2026-05')->assertOk()->json('data');

    expect(byProfessionalRow($rows, $profissional->id)['commissions'])->not->toBeNull()
        ->and((float) byProfessionalRow($rows, $profissional->id)['commissions'])->toBe(40.0)
        ->and(byProfessionalRow($rows, $colega->id)['commissions'])->not->toBeNull()
        ->and((float) byProfessionalRow($rows, $colega->id)['commissions'])->toBe(0.0);
});

it('trata a comissão de R$ 0,00 gravada no mês como histórico na clínica que não trabalha com comissão', function (): void {
    $semComissao = Clinic::factory()->create(['uses_commission' => false]);
    $admin = byProfessionalMember($semComissao->id, 'admin');
    $profissional = byProfessionalMember($semComissao->id, 'professional');

    byProfessionalCommission(byProfessionalAppointmentAt($semComissao->id, $profissional->id, 400.00, '2026-05-04 09:00:00'), 0.00);

    Passport::actingAs($admin);

    $rows = $this->getJson(REVENUE_BY_PROFESSIONAL_URL.'?period=2026-05')->assertOk()->json('data');

    expect($rows[0]['commissions'])->not->toBeNull()
        ->and((float) $rows[0]['commissions'])->toBe(0.0);
});

it('devolve repasse nulo na clínica que não trabalha com comissão no mês sem comissão gravada nela', function (string $origem): void {
    $semComissao = Clinic::factory()->create(['uses_commission' => false]);
    $admin = byProfessionalMember($semComissao->id, 'admin');
    $profissional = byProfessionalMember($semComissao->id, 'professional');

    byProfessionalAppointmentAt($semComissao->id, $profissional->id, 300.00, '2026-05-04 09:00:00');

    if ($origem === 'outro mês') {
        byProfessionalCommission(byProfessionalAppointmentAt($semComissao->id, $profissional->id, 400.00, '2026-04-04 09:00:00'), 40.00, '2026-04');
    } else {
        $deFora = byProfessionalMember($this->clinic->id, 'professional');
        byProfessionalCommission(byProfessionalAppointmentAt($this->clinic->id, $deFora->id, 400.00, '2026-05-04 09:00:00'), 40.00);
    }

    Passport::actingAs($admin);

    $rows = $this->getJson(REVENUE_BY_PROFESSIONAL_URL.'?period=2026-05')->assertOk()->json('data');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['commissions'])->toBeNull();
})->with(['comissão da própria clínica em outro mês' => 'outro mês', 'comissão de outra clínica no mesmo mês' => 'outra clínica']);

it('conta só os atendimentos concluídos, omite quem não concluiu nenhum e mantém o profissional excluído marcado como excluído', function (): void {
    $excluido = byProfessionalMember($this->clinic->id, 'professional');
    $semConcluido = byProfessionalMember($this->clinic->id, 'professional');

    byProfessionalAppointmentAt($this->clinic->id, $this->professional->id, 200.00, '2026-05-04 09:00:00');
    byProfessionalAppointmentAt($this->clinic->id, $this->professional->id, 900.00, '2026-05-04 10:00:00', AppointmentStatus::Confirmed);
    byProfessionalAppointmentAt($this->clinic->id, $this->professional->id, 900.00, '2026-05-04 11:00:00', AppointmentStatus::NoShow);
    byProfessionalAppointmentAt($this->clinic->id, $this->professional->id, 900.00, '2026-05-04 12:00:00', AppointmentStatus::Cancelled);
    byProfessionalAppointmentAt($this->clinic->id, $excluido->id, 700.00, '2026-05-04 09:00:00');
    byProfessionalAppointmentAt($this->clinic->id, $semConcluido->id, 900.00, '2026-05-04 09:00:00', AppointmentStatus::Confirmed);
    $excluido->delete();

    Passport::actingAs($this->admin);

    $rows = $this->getJson(REVENUE_BY_PROFESSIONAL_URL.'?period=2026-05')->assertOk()->json('data');

    expect(array_column($rows, 'professional_id'))->toBe([$excluido->id, $this->professional->id])
        ->and(byProfessionalRow($rows, $excluido->id)['is_deleted'])->toBeTrue()
        ->and((float) byProfessionalRow($rows, $excluido->id)['gross_revenue'])->toBe(700.0)
        ->and(byProfessionalRow($rows, $this->professional->id)['is_deleted'])->toBeFalse()
        ->and(byProfessionalRow($rows, $this->professional->id)['sessions'])->toBe(1)
        ->and((float) byProfessionalRow($rows, $this->professional->id)['gross_revenue'])->toBe(200.0);
});

it('recorta o mês no fuso da clínica, incluindo a primeira e a última hora locais e excluindo as vizinhas', function (): void {
    byProfessionalAppointmentAt($this->clinic->id, $this->professional->id, 1.00, '2026-04-30 23:59:00');
    byProfessionalAppointmentAt($this->clinic->id, $this->professional->id, 10.00, '2026-05-01 00:00:00');
    byProfessionalAppointmentAt($this->clinic->id, $this->professional->id, 100.00, '2026-05-31 23:58:00');
    byProfessionalAppointmentAt($this->clinic->id, $this->professional->id, 1000.00, '2026-06-01 00:00:00');

    Passport::actingAs($this->admin);

    $rows = $this->getJson(REVENUE_BY_PROFESSIONAL_URL.'?period=2026-05')->assertOk()->json('data');

    expect($rows[0]['sessions'])->toBe(2)
        ->and((float) $rows[0]['gross_revenue'])->toBe(110.0);
});

it('não traz atendimento nem profissional de outra clínica', function (): void {
    $outra = Clinic::factory()->create(['uses_commission' => true]);
    $estranho = byProfessionalMember($outra->id, 'professional');
    byProfessionalCommission(byProfessionalAppointmentAt($outra->id, $estranho->id, 5000.00, '2026-05-04 09:00:00'), 500.00);

    byProfessionalAppointmentAt($this->clinic->id, $this->professional->id, 100.00, '2026-05-04 09:00:00');

    Passport::actingAs($this->admin);

    $rows = $this->getJson(REVENUE_BY_PROFESSIONAL_URL.'?period=2026-05')->assertOk()->json('data');

    expect(array_column($rows, 'professional_id'))->toBe([$this->professional->id])
        ->and((float) $rows[0]['commissions'])->toBe(0.0);
});

it('devolve lista vazia no mês sem atendimento concluído', function (string $role): void {
    byProfessionalAppointmentAt($this->clinic->id, $this->professional->id, 100.00, '2026-04-10 09:00:00');

    Passport::actingAs($this->{$role});

    $this->getJson(REVENUE_BY_PROFESSIONAL_URL.'?period=2026-05')
        ->assertOk()
        ->assertExactJson(['data' => []]);
})->with(['admin', 'owner']);

it('recusa com 403 FORBIDDEN o papel sem acesso aos relatórios financeiros', function (string $role): void {
    Passport::actingAs($this->{$role});

    $this->getJson(REVENUE_BY_PROFESSIONAL_URL.'?period=2026-05')
        ->assertForbidden()
        ->assertJson(['error' => true, 'code' => 'FORBIDDEN']);
})->with(['receptionist', 'professional']);

it('recusa com 401 a requisição sem token', function (): void {
    $this->getJson(REVENUE_BY_PROFESSIONAL_URL.'?period=2026-05')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');
});

it('recusa com 422 o período fora do formato ano-mês', function (string $period): void {
    Passport::actingAs($this->admin);

    $this->getJson(REVENUE_BY_PROFESSIONAL_URL.'?period='.$period)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['period']]);
})->with(['2026-13', '05-2026', 'abc']);
