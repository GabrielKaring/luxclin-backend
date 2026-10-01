<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\CommissionStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use App\Services\Financial\CommissionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Resumo financeiro — GET /api/v1/financial/summary
|--------------------------------------------------------------------------
|
| Devolve faturamento bruto, comissões e lucro líquido de um mês de
| competência da clínica do usuário. O faturamento é o dos atendimentos
| concluídos no mês; a comissão, o repasse lançado para o mesmo mês. O período
| é opcional: ausente, o resumo é o do mês corrente; presente, precisa estar no
| formato YYYY-MM — fora dele a resposta é 422 com o envelope padrão, nunca um
| resumo zerado. A rota exige financial.view-reports, e essa recusa vem antes
| da validação.
|
*/

uses(RefreshDatabase::class);

const SUMMARY_URL = '/api/v1/financial/summary';

function summaryMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId]);
    $user->assignRole($role);

    return $user;
}

/**
 * Instante do relógio da clínica devolvido em UTC, que é como starts_at é
 * gravado. O mês de competência é recortado no fuso da clínica, então o
 * fixture precisa nascer nesse fuso — senão um atendimento da noite do dia 1º
 * cai no mês anterior e o faturamento deixa de descrever o mesmo mês da
 * comissão.
 */
function summaryLocal(string $clinicId, string $moment): CarbonImmutable
{
    return CarbonImmutable::parse($moment, Clinic::query()->findOrFail($clinicId)->timezone)->utc();
}

/**
 * Horário livre dentro do mês do período, no relógio da clínica: a tabela
 * appointments tem constraint de exclusão que proíbe sobreposição para o mesmo
 * profissional.
 */
function summarySlot(string $clinicId, string $professionalId, string $period): CarbonImmutable
{
    static $used = [];

    $key = $period.'|'.$professionalId;
    $used[$key] = ($used[$key] ?? -1) + 1;

    return summaryLocal($clinicId, $period.'-01 08:00:00')->addHours($used[$key]);
}

/**
 * Atendimento concluído no mês e a comissão que ele gera — em produção uma
 * comissão só nasce assim. Faturamento e repasse têm valores conhecidos, para
 * que os totais do resumo sejam exatos.
 */
function summaryCommission(string $clinicId, string $professionalId, string $period, float $price, float $amount, CommissionStatus $status = CommissionStatus::Open): Commission
{
    $appointment = summaryCompletedAppointment($clinicId, $professionalId, summarySlot($clinicId, $professionalId, $period), $price);

    return Commission::factory()->create([
        'clinic_id' => $clinicId,
        'appointment_id' => $appointment->id,
        'professional_id' => $professionalId,
        'period' => $period,
        'price' => $price,
        'amount' => $amount,
        'status' => $status,
        'paid_at' => $status === CommissionStatus::Paid ? now() : null,
    ]);
}

function summaryCompletedAppointment(string $clinicId, string $professionalId, CarbonImmutable $startsAt, float $price, ?CarbonImmutable $endsAt = null): Appointment
{
    return Appointment::factory()->create([
        'clinic_id' => $clinicId,
        'professional_id' => $professionalId,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinicId]),
        'status' => AppointmentStatus::Completed,
        'price' => $price,
        'starts_at' => $startsAt,
        'ends_at' => $endsAt ?? $startsAt->addHour(),
    ]);
}

/** Totais do resumo como float: o JSON entrega 100.0 como 100, e a comparação precisa ser numérica. */
function summaryTotals(TestResponse $response): array
{
    $data = $response->json('data');

    return [
        'period' => $data['period'],
        'gross_revenue' => (float) $data['gross_revenue'],
        'total_commissions' => (float) $data['total_commissions'],
        'net_profit' => (float) $data['net_profit'],
    ];
}

/** Quebra das comissões do período: o total e as duas situações, como float. */
function summaryCommissionTotals(TestResponse $response): array
{
    $data = $response->json('data');

    return [
        'total_commissions' => (float) $data['total_commissions'],
        'paid_commissions' => (float) $data['paid_commissions'],
        'open_commissions' => (float) $data['open_commissions'],
    ];
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();

    $this->admin = summaryMember($this->clinic->id, 'admin');
    $this->owner = summaryMember($this->clinic->id, 'owner');
    $this->professional = summaryMember($this->clinic->id, 'professional');
    $this->receptionist = summaryMember($this->clinic->id, 'receptionist');

    $this->colleague = summaryMember($this->clinic->id, 'professional');

    $this->otherProfessional = summaryMember($this->otherClinic->id, 'professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

// ─── Período ausente: mês corrente ──────────────────────────────────────────

it('resume o mês corrente quando o período é omitido', function (): void {
    Carbon::setTestNow('2026-05-15 10:00:00');

    summaryCommission($this->clinic->id, $this->professional->id, '2026-05', 400.00, 40.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL)->assertOk();

    expect(summaryTotals($response))->toBe([
        'period' => '2026-05',
        'gross_revenue' => 400.0,
        'total_commissions' => 40.0,
        'net_profit' => 360.0,
    ]);
});

it('não soma no mês corrente o que pertence a outro mês de competência', function (): void {
    Carbon::setTestNow('2026-05-15 10:00:00');

    summaryCommission($this->clinic->id, $this->professional->id, '2026-05', 400.00, 40.00);
    summaryCommission($this->clinic->id, $this->professional->id, '2026-06', 900.00, 90.00);
    summaryCommission($this->clinic->id, $this->professional->id, '2026-04', 700.00, 70.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL)->assertOk();

    expect(summaryTotals($response))->toBe([
        'period' => '2026-05',
        'gross_revenue' => 400.0,
        'total_commissions' => 40.0,
        'net_profit' => 360.0,
    ]);
});

it('mantém o mês corrente no último dia do mês', function (): void {
    Carbon::setTestNow('2026-01-31 23:59:59');

    summaryCommission($this->clinic->id, $this->professional->id, '2026-01', 200.00, 20.00);
    summaryCommission($this->clinic->id, $this->professional->id, '2026-02', 800.00, 80.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL)->assertOk();

    expect(summaryTotals($response))->toMatchArray([
        'period' => '2026-01',
        'gross_revenue' => 200.0,
    ]);
});

it('trata o período vazio como ausente e resume o mês corrente', function (): void {
    Carbon::setTestNow('2026-05-15 10:00:00');

    summaryCommission($this->clinic->id, $this->professional->id, '2026-05', 400.00, 40.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=')->assertOk();

    expect(summaryTotals($response))->toMatchArray([
        'period' => '2026-05',
        'gross_revenue' => 400.0,
    ]);
});

// ─── Período explícito ──────────────────────────────────────────────────────

it('resume exatamente o período informado, e não o mês corrente', function (): void {
    Carbon::setTestNow('2026-05-15 10:00:00');

    summaryCommission($this->clinic->id, $this->professional->id, '2026-05', 400.00, 40.00);
    summaryCommission($this->clinic->id, $this->professional->id, '2026-03', 1000.00, 150.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-03')->assertOk();

    expect(summaryTotals($response))->toBe([
        'period' => '2026-03',
        'gross_revenue' => 1000.0,
        'total_commissions' => 150.0,
        'net_profit' => 850.0,
    ]);
});

it('soma todas as comissões do período informado', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 300.50, 30.05);
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 199.50, 19.95);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07')->assertOk();

    expect(summaryTotals($response))->toBe([
        'period' => '2026-07',
        'gross_revenue' => 500.0,
        'total_commissions' => 50.0,
        'net_profit' => 450.0,
    ]);
});

it('soma no total do período a comissão paga junto da aberta, preservando os centavos', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 400.00, 33.33);
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 600.00, 66.67, CommissionStatus::Paid);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07')->assertOk();

    expect(summaryTotals($response))->toBe([
        'period' => '2026-07',
        'gross_revenue' => 1000.0,
        'total_commissions' => 100.0,
        'net_profit' => 900.0,
    ]);
});

/**
 * 0,10 + 0,20 é o par que a aritmética de ponto flutuante devolve como
 * 0.30000000000000004: o total precisa chegar ao cliente em centavos exatos.
 */
it('devolve o total em centavos exatos quando a soma escorrega no ponto flutuante', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-08', 1.00, 0.10);
    summaryCommission($this->clinic->id, $this->professional->id, '2026-08', 2.00, 0.20);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-08')->assertOk();

    expect(summaryTotals($response))->toBe([
        'period' => '2026-08',
        'gross_revenue' => 3.0,
        'total_commissions' => 0.3,
        'net_profit' => 2.7,
    ]);
});

/**
 * O total é do período inteiro, não de uma primeira fatia dele: o extrato
 * pagina de 20 em 20, e um total que herdasse esse recorte pararia em 20
 * comissões.
 */
it('soma o período inteiro quando ele tem mais comissões do que uma página do extrato', function (): void {
    for ($i = 0; $i < 25; $i++) {
        summaryCommission($this->clinic->id, $this->professional->id, '2026-10', 10.00, 4.44);
    }

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-10')->assertOk();

    expect(summaryTotals($response))->toBe([
        'period' => '2026-10',
        'gross_revenue' => 250.0,
        'total_commissions' => 111.0,
        'net_profit' => 139.0,
    ]);
});

it('conta o faturamento do período mesmo com a comissão já paga', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 600.00, 60.00, CommissionStatus::Paid);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07')->assertOk();

    expect(summaryTotals($response))->toMatchArray([
        'gross_revenue' => 600.0,
        'total_commissions' => 60.0,
    ]);
});

it('devolve o resumo zerado para um período sem nenhuma comissão', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2020-01')
        ->assertOk()
        ->assertJsonStructure(['data' => ['period', 'gross_revenue', 'total_commissions', 'net_profit']]);

    expect(summaryTotals($response))->toBe([
        'period' => '2020-01',
        'gross_revenue' => 0.0,
        'total_commissions' => 0.0,
        'net_profit' => 0.0,
    ]);
});

it('aceita os meses de borda do ano', function (string $period): void {
    Passport::actingAs($this->admin);

    $this->getJson(SUMMARY_URL.'?period='.$period)
        ->assertOk()
        ->assertJsonPath('data.period', $period);
})->with(['2026-01', '2026-12']);

// ─── Faturamento: atendimentos concluídos do mês ────────────────────────────

it('fatura apenas o atendimento concluído, ignorando o que não foi atendido', function (): void {
    $inicio = CarbonImmutable::parse('2026-04-06 08:00:00');

    summaryCompletedAppointment($this->clinic->id, $this->professional->id, $inicio, 300.00);

    $naoFaturam = [
        [AppointmentStatus::Pending, 1000.00],
        [AppointmentStatus::Confirmed, 2000.00],
        [AppointmentStatus::InProgress, 4000.00],
        [AppointmentStatus::Cancelled, 8000.00],
        [AppointmentStatus::NoShow, 16000.00],
    ];

    $hora = 1;

    foreach ($naoFaturam as [$status, $price]) {
        $startsAt = $inicio->addHours($hora++);

        Appointment::factory()->create([
            'clinic_id' => $this->clinic->id,
            'professional_id' => $this->professional->id,
            'procedure_id' => Procedure::factory()->create(['clinic_id' => $this->clinic->id]),
            'status' => $status,
            'price' => $price,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHour(),
            'cancelled_at' => $status === AppointmentStatus::Cancelled ? $startsAt : null,
        ]);
    }

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-04')->assertOk();

    expect(summaryTotals($response))->toBe([
        'period' => '2026-04',
        'gross_revenue' => 300.0,
        'total_commissions' => 0.0,
        'net_profit' => 300.0,
    ]);
});

it('resume o mês curto pedido mesmo quando hoje é um dia que ele não tem', function (): void {
    Carbon::setTestNow('2026-03-31 12:00:00');

    summaryCompletedAppointment($this->clinic->id, $this->professional->id, summaryLocal($this->clinic->id, '2026-02-01 00:00:00'), 100.00);
    summaryCompletedAppointment($this->clinic->id, $this->professional->id, summaryLocal($this->clinic->id, '2026-02-28 23:00:00'), 50.00);
    summaryCompletedAppointment($this->clinic->id, $this->professional->id, summaryLocal($this->clinic->id, '2026-03-01 00:00:00'), 900.00);

    Passport::actingAs($this->admin);

    $fevereiro = $this->getJson(SUMMARY_URL.'?period=2026-02')->assertOk();

    expect(summaryTotals($fevereiro)['gross_revenue'])->toBe(150.0);

    $marco = $this->getJson(SUMMARY_URL.'?period=2026-03')->assertOk();

    expect(summaryTotals($marco)['gross_revenue'])->toBe(900.0);
});

it('fatura o atendimento do último instante do mês e não o da virada', function (): void {
    summaryCompletedAppointment(
        $this->clinic->id,
        $this->professional->id,
        summaryLocal($this->clinic->id, '2026-02-28 23:59:59'),
        70.00,
        summaryLocal($this->clinic->id, '2026-03-01 00:00:00'),
    );
    summaryCompletedAppointment($this->clinic->id, $this->professional->id, summaryLocal($this->clinic->id, '2026-03-01 00:00:00'), 500.00);

    Passport::actingAs($this->admin);

    $fevereiro = $this->getJson(SUMMARY_URL.'?period=2026-02')->assertOk();

    expect(summaryTotals($fevereiro)['gross_revenue'])->toBe(70.0);

    $marco = $this->getJson(SUMMARY_URL.'?period=2026-03')->assertOk();

    expect(summaryTotals($marco)['gross_revenue'])->toBe(500.0);
});

it('fatura o mesmo valor que a soma das comissões na clínica que trabalha com comissão', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'commission_type' => 'percentage',
        'commission_value' => 15.00,
    ]);

    $precos = [120.00, 350.00, 80.00];
    $hora = 8;

    foreach ($precos as $price) {
        $startsAt = CarbonImmutable::parse('2026-09-10 00:00:00')->addHours($hora++);

        $appointment = Appointment::factory()->create([
            'clinic_id' => $this->clinic->id,
            'professional_id' => $this->professional->id,
            'procedure_id' => $procedure->id,
            'status' => AppointmentStatus::Completed,
            'price' => $price,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHour(),
        ]);

        app(CommissionService::class)->generateForAppointment($appointment);
    }

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-09')->assertOk();

    $somaDasComissoes = (float) Commission::query()->where('period', '2026-09')->sum('price');

    expect(summaryTotals($response))->toBe([
        'period' => '2026-09',
        'gross_revenue' => 550.0,
        'total_commissions' => 82.5,
        'net_profit' => 467.5,
    ])->and($somaDasComissoes)->toBe(550.0);
});

// ─── Período inválido: 422, nunca resumo zerado ─────────────────────────────

it('devolve 422 com o envelope padrão quando o período está fora do formato YYYY-MM', function (string $period): void {
    Passport::actingAs($this->admin);

    $this->getJson(SUMMARY_URL.'?period='.urlencode($period))
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.period.0', 'O período deve estar no formato YYYY-MM (ex.: 2026-05).');
})->with(['2026-13', '2026-00', '2026-1', '05/2026', 'abc', '2026-05-01', '2026']);

it('não devolve resumo algum quando o período é recusado pela validação', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-12', 400.00, 40.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-13')->assertUnprocessable();

    expect($response->json('data'))->toBeNull();
});

it('devolve 422 quando o período chega como array', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson(SUMMARY_URL.'?period[]=2026-05')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

// ─── Autorização antes da validação ─────────────────────────────────────────

it('devolve 403, e não 422, ao profissional que envia um período inválido', function (): void {
    Passport::actingAs($this->professional);

    $this->getJson(SUMMARY_URL.'?period=2026-13')
        ->assertForbidden()
        ->assertJson(['error' => true, 'code' => 'FORBIDDEN']);
});

it('devolve 403 ao papel sem financial.view-reports mesmo com período válido', function (string $role): void {
    Passport::actingAs($this->{$role});

    $this->getJson(SUMMARY_URL.'?period=2026-05')
        ->assertForbidden()
        ->assertJson(['error' => true, 'code' => 'FORBIDDEN']);
})->with(['professional', 'receptionist']);

it('devolve 401 para requisição não autenticada', function (): void {
    $this->getJson(SUMMARY_URL)
        ->assertUnauthorized()
        ->assertJson(['error' => true, 'code' => 'UNAUTHENTICATED']);
});

it('abre o resumo ao owner', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 100.00, 10.00);

    Passport::actingAs($this->owner);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07')->assertOk();

    expect(summaryTotals($response)['gross_revenue'])->toBe(100.0);
});

// ─── Isolamento entre clínicas ──────────────────────────────────────────────

it('não soma no resumo a comissão de outra clínica', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 100.00, 10.00);
    summaryCommission($this->otherClinic->id, $this->otherProfessional->id, '2026-07', 5000.00, 500.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07')->assertOk();

    expect(summaryTotals($response))->toBe([
        'period' => '2026-07',
        'gross_revenue' => 100.0,
        'total_commissions' => 10.0,
        'net_profit' => 90.0,
    ]);
});

it('devolve resumo zerado à clínica sem comissões enquanto outra clínica fatura no mesmo período', function (): void {
    summaryCommission($this->otherClinic->id, $this->otherProfessional->id, '2026-07', 5000.00, 500.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07')->assertOk();

    expect(summaryTotals($response)['gross_revenue'])->toBe(0.0);
});

// ─── Comissões pagas e em aberto como valores distintos ─────────────────────

it('separa as comissões pagas das em aberto, e a soma das duas é o total do período', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 500.00, 50.00, CommissionStatus::Paid);
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 300.00, 30.00, CommissionStatus::Paid);
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 200.00, 20.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07')->assertOk();

    $totais = summaryCommissionTotals($response);

    expect($totais)->toBe([
        'total_commissions' => 100.0,
        'paid_commissions' => 80.0,
        'open_commissions' => 20.0,
    ])->and($totais['paid_commissions'] + $totais['open_commissions'])->toBe($totais['total_commissions']);
});

it('devolve tudo em aberto quando o período ainda não foi fechado', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 500.00, 50.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07')->assertOk();

    expect(summaryCommissionTotals($response))->toBe([
        'total_commissions' => 50.0,
        'paid_commissions' => 0.0,
        'open_commissions' => 50.0,
    ]);
});

it('devolve tudo como pago quando todas as comissões do período já foram quitadas', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 500.00, 50.00, CommissionStatus::Paid);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07')->assertOk();

    expect(summaryCommissionTotals($response))->toBe([
        'total_commissions' => 50.0,
        'paid_commissions' => 50.0,
        'open_commissions' => 0.0,
    ]);
});

it('devolve pagas e em aberto zeradas no período sem nenhuma comissão', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2020-01')
        ->assertOk()
        ->assertJsonStructure(['data' => ['period', 'gross_revenue', 'total_commissions', 'paid_commissions', 'open_commissions', 'net_profit', 'uses_commission']]);

    expect(summaryCommissionTotals($response))->toBe([
        'total_commissions' => 0.0,
        'paid_commissions' => 0.0,
        'open_commissions' => 0.0,
    ]);
});

/**
 * 0,10 + 0,20 é o par que a aritmética de ponto flutuante devolve como
 * 0.30000000000000004: cada fatia precisa chegar em centavos exatos, e a soma
 * delas continuar batendo com o total.
 */
it('devolve as duas fatias em centavos exatos quando a soma escorrega no ponto flutuante', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-08', 1.00, 0.10, CommissionStatus::Paid);
    summaryCommission($this->clinic->id, $this->professional->id, '2026-08', 2.00, 0.20, CommissionStatus::Paid);
    summaryCommission($this->clinic->id, $this->professional->id, '2026-08', 3.00, 0.30);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-08')->assertOk();

    expect(summaryCommissionTotals($response))->toBe([
        'total_commissions' => 0.6,
        'paid_commissions' => 0.3,
        'open_commissions' => 0.3,
    ]);
});

it('não soma nas fatias pagas e em aberto a comissão de outra clínica', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 100.00, 10.00);
    summaryCommission($this->otherClinic->id, $this->otherProfessional->id, '2026-07', 5000.00, 500.00, CommissionStatus::Paid);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07')->assertOk();

    expect(summaryCommissionTotals($response))->toBe([
        'total_commissions' => 10.0,
        'paid_commissions' => 0.0,
        'open_commissions' => 10.0,
    ]);
});

// ─── Filtro por profissional ────────────────────────────────────────────────

it('recorta faturamento, comissões e lucro líquido pelo profissional selecionado', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 500.00, 50.00);
    summaryCommission($this->clinic->id, $this->colleague->id, '2026-07', 900.00, 90.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07&professional_id='.$this->professional->id)->assertOk();

    expect(summaryTotals($response))->toBe([
        'period' => '2026-07',
        'gross_revenue' => 500.0,
        'total_commissions' => 50.0,
        'net_profit' => 450.0,
    ]);
});

it('descreve a clínica inteira quando nenhum profissional é selecionado', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 500.00, 50.00);
    summaryCommission($this->clinic->id, $this->colleague->id, '2026-07', 900.00, 90.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07')->assertOk();

    expect(summaryTotals($response))->toBe([
        'period' => '2026-07',
        'gross_revenue' => 1400.0,
        'total_commissions' => 140.0,
        'net_profit' => 1260.0,
    ]);
});

it('trata o profissional vazio como ausente e descreve a clínica inteira', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 500.00, 50.00);
    summaryCommission($this->clinic->id, $this->colleague->id, '2026-07', 900.00, 90.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07&professional_id=')->assertOk();

    expect(summaryTotals($response)['gross_revenue'])->toBe(1400.0);
});

it('recorta também as comissões pagas e em aberto pelo profissional selecionado', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 500.00, 50.00, CommissionStatus::Paid);
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 200.00, 20.00);
    summaryCommission($this->clinic->id, $this->colleague->id, '2026-07', 900.00, 90.00, CommissionStatus::Paid);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07&professional_id='.$this->professional->id)->assertOk();

    expect(summaryCommissionTotals($response))->toBe([
        'total_commissions' => 70.0,
        'paid_commissions' => 50.0,
        'open_commissions' => 20.0,
    ]);
});

it('recorta o faturamento do profissional mesmo no atendimento que não gerou comissão', function (): void {
    summaryCompletedAppointment($this->clinic->id, $this->professional->id, CarbonImmutable::parse('2026-07-06 08:00:00'), 250.00);
    summaryCompletedAppointment($this->clinic->id, $this->colleague->id, CarbonImmutable::parse('2026-07-06 08:00:00'), 1000.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07&professional_id='.$this->professional->id)->assertOk();

    expect(summaryTotals($response))->toBe([
        'period' => '2026-07',
        'gross_revenue' => 250.0,
        'total_commissions' => 0.0,
        'net_profit' => 250.0,
    ]);
});

it('recorta o mês corrente pelo profissional quando o período é omitido', function (): void {
    Carbon::setTestNow('2026-05-15 10:00:00');

    summaryCommission($this->clinic->id, $this->professional->id, '2026-05', 400.00, 40.00);
    summaryCommission($this->clinic->id, $this->colleague->id, '2026-05', 700.00, 70.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?professional_id='.$this->professional->id)->assertOk();

    expect(summaryTotals($response))->toBe([
        'period' => '2026-05',
        'gross_revenue' => 400.0,
        'total_commissions' => 40.0,
        'net_profit' => 360.0,
    ]);
});

it('devolve resumo zerado, e não recusa a requisição, para profissional de outra clínica', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 500.00, 50.00);
    summaryCommission($this->otherClinic->id, $this->otherProfessional->id, '2026-07', 5000.00, 500.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07&professional_id='.$this->otherProfessional->id)->assertOk();

    expect(summaryTotals($response))->toBe([
        'period' => '2026-07',
        'gross_revenue' => 0.0,
        'total_commissions' => 0.0,
        'net_profit' => 0.0,
    ]);
});

it('devolve resumo zerado para um profissional que não existe', function (): void {
    summaryCommission($this->clinic->id, $this->professional->id, '2026-07', 500.00, 50.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07&professional_id=01930000-0000-7000-8000-00000000dead')->assertOk();

    expect(summaryTotals($response)['gross_revenue'])->toBe(0.0);
});

it('devolve 422 com o envelope padrão quando o profissional não é um uuid', function (string $professionalId): void {
    Passport::actingAs($this->admin);

    $this->getJson(SUMMARY_URL.'?period=2026-07&professional_id='.urlencode($professionalId))
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['professional_id']]);
})->with(['nao-e-uuid', '123', '01930000-0000-7000-8000']);

it('devolve 422 quando o profissional chega como array', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson(SUMMARY_URL.'?professional_id[]='.$this->professional->id)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

it('devolve 403 ao papel sem financial.view-reports que filtra por profissional', function (string $role): void {
    Passport::actingAs($this->{$role});

    $this->getJson(SUMMARY_URL.'?period=2026-07&professional_id='.$this->professional->id)
        ->assertForbidden()
        ->assertJson(['error' => true, 'code' => 'FORBIDDEN']);
})->with(['professional', 'receptionist']);

// ─── Clínica que não trabalha com comissão ──────────────────────────────────

it('zera as duas fatias de comissão e o líquido acompanha o faturamento na clínica sem comissão', function (): void {
    $semComissao = Clinic::factory()->create(['uses_commission' => false]);
    $profissional = summaryMember($semComissao->id, 'professional');
    $admin = summaryMember($semComissao->id, 'admin');

    summaryCompletedAppointment($semComissao->id, $profissional->id, CarbonImmutable::parse('2026-07-06 08:00:00'), 640.00);

    Passport::actingAs($admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07')
        ->assertOk()
        ->assertJsonPath('data.uses_commission', false);

    expect(summaryTotals($response))->toBe([
        'period' => '2026-07',
        'gross_revenue' => 640.0,
        'total_commissions' => 0.0,
        'net_profit' => 640.0,
    ])->and(summaryCommissionTotals($response))->toBe([
        'total_commissions' => 0.0,
        'paid_commissions' => 0.0,
        'open_commissions' => 0.0,
    ]);
});

it('não desconta do líquido a comissão gravada antes de a clínica desligar o recurso', function (): void {
    $clinica = Clinic::factory()->create(['uses_commission' => true]);
    $profissional = summaryMember($clinica->id, 'professional');
    $admin = summaryMember($clinica->id, 'admin');

    summaryCommission($clinica->id, $profissional->id, '2026-07', 500.00, 50.00, CommissionStatus::Paid);
    summaryCommission($clinica->id, $profissional->id, '2026-07', 300.00, 30.00);

    $clinica->update(['uses_commission' => false]);

    Passport::actingAs($admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07')
        ->assertOk()
        ->assertJsonPath('data.uses_commission', false);

    expect($response->json('data.total_commissions'))->toBeNumeric()
        ->and($response->json('data.paid_commissions'))->toBeNumeric()
        ->and($response->json('data.open_commissions'))->toBeNumeric()
        ->and(summaryCommissionTotals($response))->toBe([
            'total_commissions' => 0.0,
            'paid_commissions' => 0.0,
            'open_commissions' => 0.0,
        ])
        ->and(summaryTotals($response)['gross_revenue'])->toBe(800.0)
        ->and(summaryTotals($response)['net_profit'])->toBe(800.0);
});

it('recorta o faturamento por profissional também na clínica sem comissão', function (): void {
    $semComissao = Clinic::factory()->create(['uses_commission' => false]);
    $profissional = summaryMember($semComissao->id, 'professional');
    $colega = summaryMember($semComissao->id, 'professional');
    $admin = summaryMember($semComissao->id, 'admin');

    summaryCompletedAppointment($semComissao->id, $profissional->id, CarbonImmutable::parse('2026-07-06 08:00:00'), 640.00);
    summaryCompletedAppointment($semComissao->id, $colega->id, CarbonImmutable::parse('2026-07-06 08:00:00'), 360.00);

    Passport::actingAs($admin);

    $response = $this->getJson(SUMMARY_URL.'?period=2026-07&professional_id='.$profissional->id)->assertOk();

    expect(summaryTotals($response)['gross_revenue'])->toBe(640.0);
});

// ─── Competência no fuso da clínica ─────────────────────────────────────────

it('fatura no mês local o atendimento da noite do último dia, que em UTC já é o mês seguinte', function (): void {
    summaryCompletedAppointment(
        $this->clinic->id,
        $this->professional->id,
        summaryLocal($this->clinic->id, '2026-05-31 21:00:00'),
        480.00,
    );

    Passport::actingAs($this->admin);

    $maio = $this->getJson(SUMMARY_URL.'?period=2026-05')->assertOk();
    $junho = $this->getJson(SUMMARY_URL.'?period=2026-06')->assertOk();

    expect(summaryTotals($maio)['gross_revenue'])->toBe(480.0)
        ->and(summaryTotals($junho)['gross_revenue'])->toBe(0.0);
});

it('grava em UTC o atendimento da noite do último dia do mês local', function (): void {
    $appointment = summaryCompletedAppointment(
        $this->clinic->id,
        $this->professional->id,
        summaryLocal($this->clinic->id, '2026-05-31 21:00:00'),
        480.00,
    );

    expect($appointment->fresh()->starts_at->utc()->toDateTimeString())->toBe('2026-06-01 00:00:00');
});

it('deixa de fora do mês local o atendimento cuja meia-noite UTC ainda é o mês anterior na clínica', function (): void {
    summaryCompletedAppointment(
        $this->clinic->id,
        $this->professional->id,
        CarbonImmutable::parse('2026-05-01 00:00:00', 'UTC'),
        310.00,
    );

    Passport::actingAs($this->admin);

    $maio = $this->getJson(SUMMARY_URL.'?period=2026-05')->assertOk();
    $abril = $this->getJson(SUMMARY_URL.'?period=2026-04')->assertOk();

    expect(summaryTotals($maio)['gross_revenue'])->toBe(0.0)
        ->and(summaryTotals($abril)['gross_revenue'])->toBe(310.0);
});

it('recorta a competência pelo fuso da própria clínica, e não por um fuso fixo', function (): void {
    $manaus = Clinic::factory()->create(['timezone' => 'America/Manaus']);
    $profissional = summaryMember($manaus->id, 'professional');
    $admin = summaryMember($manaus->id, 'admin');

    // 2026-06-01 02:00 UTC: 31/05 23:00 em Manaus (UTC-4), mas já 1º de junho
    // em São Paulo (UTC-3).
    summaryCompletedAppointment(
        $manaus->id,
        $profissional->id,
        CarbonImmutable::parse('2026-06-01 02:00:00', 'UTC'),
        260.00,
    );

    Passport::actingAs($admin);

    $maio = $this->getJson(SUMMARY_URL.'?period=2026-05')->assertOk();
    $junho = $this->getJson(SUMMARY_URL.'?period=2026-06')->assertOk();

    expect(summaryTotals($maio)['gross_revenue'])->toBe(260.0)
        ->and(summaryTotals($junho)['gross_revenue'])->toBe(0.0);
});

it('assume o mês corrente do relógio da clínica, e não o do relógio UTC', function (): void {
    Carbon::setTestNow('2026-06-01 01:00:00');

    summaryCompletedAppointment(
        $this->clinic->id,
        $this->professional->id,
        summaryLocal($this->clinic->id, '2026-05-10 09:00:00'),
        150.00,
    );

    Passport::actingAs($this->admin);

    $response = $this->getJson(SUMMARY_URL)->assertOk();

    expect(summaryTotals($response))->toMatchArray([
        'period' => '2026-05',
        'gross_revenue' => 150.0,
    ]);
});
