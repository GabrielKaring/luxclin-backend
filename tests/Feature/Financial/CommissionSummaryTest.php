<?php

declare(strict_types=1);

use App\Enums\CommissionStatus;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\User;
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
| competência da clínica do usuário. O período é opcional: ausente, o resumo
| é o do mês corrente; presente, precisa estar no formato YYYY-MM — fora dele
| a resposta é 422 com o envelope padrão, nunca um resumo zerado. A rota
| exige financial.view-reports, e essa recusa vem antes da validação.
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

/** Comissão de valores conhecidos, para que os totais do resumo sejam exatos. */
function summaryCommission(string $clinicId, string $professionalId, string $period, float $price, float $amount, CommissionStatus $status = CommissionStatus::Open): Commission
{
    return Commission::factory()->create([
        'clinic_id' => $clinicId,
        'professional_id' => $professionalId,
        'period' => $period,
        'price' => $price,
        'amount' => $amount,
        'status' => $status,
        'paid_at' => $status === CommissionStatus::Paid ? now() : null,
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

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();

    $this->admin = summaryMember($this->clinic->id, 'admin');
    $this->owner = summaryMember($this->clinic->id, 'owner');
    $this->professional = summaryMember($this->clinic->id, 'professional');
    $this->receptionist = summaryMember($this->clinic->id, 'receptionist');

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
    summaryCommission($this->clinic->id, $this->professional->id, '2026-13', 400.00, 40.00);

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
