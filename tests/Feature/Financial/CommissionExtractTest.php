<?php

declare(strict_types=1);

use App\Enums\CommissionStatus;
use App\Enums\CommissionType;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Extrato de comissões: envelope de resource paginado + totais do período
|--------------------------------------------------------------------------
|
| GET /api/v1/commissions devolve {data: [...], meta: {...}, links: {...}}.
| Em `meta` convivem a paginação e os totais do período: `period` (o mês
| efetivamente aplicado), `total_amount`, `commissions_count`, `period_status`
| e `paid_at`. Os totais descrevem o CONJUNTO FILTRADO INTEIRO, não a página,
| e respeitam o isolamento por clínica e a visão restrita do profissional.
|
| Sem `period` na query o extrato é o do mês corrente — daí o tempo congelado
| nos testes que exercitam esse default.
|
*/

uses(RefreshDatabase::class);

const EXTRACT_URL = '/api/v1/commissions';

function extractMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId]);
    $user->assignRole($role);

    return $user;
}

/**
 * Comissão com procedimento, agendamento e profissional próprios da clínica —
 * é o que permite conferir os campos derivados de relacionamento na linha.
 *
 * @param  array<string, mixed>  $attributes
 */
function extractCommission(Clinic $clinic, User $professional, array $attributes = []): Commission
{
    $procedure = Procedure::factory()->create(['clinic_id' => $clinic->id]);

    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
    ]);

    return Commission::factory()->create([
        'clinic_id' => $clinic->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'appointment_id' => $appointment->id,
        ...$attributes,
    ]);
}

/**
 * Total do período já decodificado. JSON não distingue 200 de 200.0, então a
 * comparação é numérica — o que importa é o valor somado, não a marca de tipo
 * que a serialização apaga.
 */
function extractTotalAmount(TestResponse $response): float
{
    return (float) $response->json('meta.total_amount');
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    $this->admin = extractMember($this->clinic->id, 'admin');
    $this->professional = extractMember($this->clinic->id, 'professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
});

// ─── Envelope da resposta ───────────────────────────────────────────────────

it('devolve as comissões direto em data, os links da página e a paginação e os totais do período convivendo no mesmo meta', function (): void {
    $commission = extractCommission($this->clinic, $this->professional, ['period' => '2026-05']);

    Passport::actingAs($this->admin);

    $this->getJson(EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $commission->id)
        ->assertJsonStructure(['links' => ['first', 'last', 'prev', 'next']])
        ->assertJsonStructure(['meta' => [
            'current_page', 'per_page', 'total',
            'period', 'total_amount', 'commissions_count', 'period_status', 'paid_at',
        ]]);
});

// ─── Linha do extrato ───────────────────────────────────────────────────────

it('traz na linha do extrato o nome do procedimento, o nome do profissional e a data do atendimento', function (): void {
    $procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'name' => 'Limpeza de pele profunda',
    ]);

    $startsAt = Carbon::parse('2026-05-14 13:30:00');

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]);

    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedure->id,
        'appointment_id' => $appointment->id,
        'period' => '2026-05',
    ]);

    Passport::actingAs($this->admin);

    $this->getJson(EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonPath('data.0.procedure_name', 'Limpeza de pele profunda')
        ->assertJsonPath('data.0.professional_name', $this->professional->name)
        ->assertJsonPath('data.0.appointment_date', $startsAt->toISOString());
});

it('traz na linha do extrato os identificadores e os valores da comissão', function (): void {
    $commission = extractCommission($this->clinic, $this->professional, [
        'period' => '2026-05',
        'price' => 200.00,
        'commission_type' => CommissionType::Percentage,
        'commission_value' => 15.00,
        'amount' => 30.00,
    ]);

    Passport::actingAs($this->admin);

    $response = $this->getJson(EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonPath('data.0.id', $commission->id)
        ->assertJsonPath('data.0.period', '2026-05')
        ->assertJsonPath('data.0.procedure_id', $commission->procedure_id)
        ->assertJsonPath('data.0.appointment_id', $commission->appointment_id)
        ->assertJsonPath('data.0.professional_id', $this->professional->id);

    expect((float) $response->json('data.0.price'))->toBe(200.00)
        ->and((float) $response->json('data.0.commission_value'))->toBe(15.00)
        ->and((float) $response->json('data.0.amount'))->toBe(30.00)
        ->and($response->json('data.0.created_at'))->not->toBeNull();
});

it('mostra ao profissional com os padrões do papel o preço e o valor da própria comissão', function (): void {
    extractCommission($this->clinic, $this->professional, [
        'period' => '2026-05',
        'price' => 200.00,
        'amount' => 30.00,
    ]);

    Passport::actingAs($this->professional);

    $response = $this->getJson(EXTRACT_URL.'?period=2026-05')->assertOk();

    expect((float) $response->json('data.0.price'))->toBe(200.00)
        ->and((float) $response->json('data.0.amount'))->toBe(30.00);
});

it('entrega o status e o tipo da comissão como string na linha do extrato', function (): void {
    extractCommission($this->clinic, $this->professional, [
        'period' => '2026-05',
        'status' => CommissionStatus::Paid,
        'paid_at' => Carbon::parse('2026-06-01 09:00:00'),
        'commission_type' => CommissionType::Fixed,
    ]);

    Passport::actingAs($this->admin);

    $this->getJson(EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonPath('data.0.status', 'paid')
        ->assertJsonPath('data.0.commission_type', 'fixed')
        ->assertJsonPath('data.0.paid_at', Carbon::parse('2026-06-01 09:00:00')->toISOString());
});

it('devolve paid_at nulo na linha da comissão ainda aberta', function (): void {
    extractCommission($this->clinic, $this->professional, [
        'period' => '2026-05',
        'status' => CommissionStatus::Open,
        'paid_at' => null,
    ]);

    Passport::actingAs($this->admin);

    $this->getJson(EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonPath('data.0.paid_at', null);
});

it('não expõe o clinic_id nem nenhum dado do cliente do atendimento na linha do extrato', function (): void {
    $client = extractMember($this->clinic->id, 'client');

    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'client_id' => $client->id,
        'procedure_id' => $procedure->id,
    ]);

    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedure->id,
        'appointment_id' => $appointment->id,
        'period' => '2026-05',
    ]);

    Passport::actingAs($this->admin);

    $this->getJson(EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonMissingPath('data.0.clinic_id')
        ->assertJsonMissingPath('data.0.client')
        ->assertJsonMissingPath('data.0.client_id')
        ->assertJsonMissingPath('data.0.client_name')
        ->assertJsonMissingPath('data.0.appointment');
});

// ─── Relacionamento ausente (registro removido) ─────────────────────────────

it('devolve procedure_name nulo para o procedimento removido e o nome do profissional desligado em professional_name', function (): void {
    $leaver = extractMember($this->clinic->id, 'professional');
    $commission = extractCommission($this->clinic, $leaver, ['period' => '2026-05']);

    Procedure::withoutGlobalScopes()->findOrFail($commission->procedure_id)->delete();
    $leaver->delete();

    Passport::actingAs($this->admin);

    $this->getJson(EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonPath('data.0.id', $commission->id)
        ->assertJsonPath('data.0.procedure_name', null)
        ->assertJsonPath('data.0.procedure_id', $commission->procedure_id)
        ->assertJsonPath('data.0.professional_name', $leaver->name);
});

// ─── Totais sobre o conjunto filtrado, não sobre a página ───────────────────

it('conta no meta todas as comissões do período, e não apenas as da página', function (): void {
    foreach (range(1, 25) as $ignored) {
        extractCommission($this->clinic, $this->professional, [
            'period' => '2026-05',
            'amount' => 10.00,
        ]);
    }

    Passport::actingAs($this->admin);

    $response = $this->getJson(EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonCount(20, 'data')
        ->assertJsonPath('meta.commissions_count', 25);

    expect(extractTotalAmount($response))->toBe(250.0);
});

it('soma no meta valores com centavos sem perder precisão', function (): void {
    foreach ([10.10, 20.25, 30.33] as $amount) {
        extractCommission($this->clinic, $this->professional, [
            'period' => '2026-05',
            'amount' => $amount,
        ]);
    }

    Passport::actingAs($this->admin);

    $response = $this->getJson(EXTRACT_URL.'?period=2026-05')->assertOk();

    expect(extractTotalAmount($response))->toBe(60.68)
        ->and($response->json('meta.commissions_count'))->toBe(3);
});

// ─── Isolamento entre clínicas nos agregados ────────────────────────────────

it('não soma no total do extrato as comissões de outra clínica no mesmo período', function (): void {
    extractCommission($this->clinic, $this->professional, ['period' => '2026-05', 'amount' => 100.00]);
    extractCommission($this->clinic, $this->professional, ['period' => '2026-05', 'amount' => 100.00]);

    $otherClinic = Clinic::factory()->create();
    $otherProfessional = extractMember($otherClinic->id, 'professional');

    foreach (range(1, 3) as $ignored) {
        extractCommission($otherClinic, $otherProfessional, ['period' => '2026-05', 'amount' => 1000.00]);
    }

    Passport::actingAs($this->admin);

    $response = $this->getJson(EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonPath('meta.commissions_count', 2);

    expect(extractTotalAmount($response))->toBe(200.0);
});

// ─── period_status e paid_at ────────────────────────────────────────────────

it('mantém o período aberto e sem data de pagamento quando não há nenhuma comissão', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->getJson(EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonPath('meta.period_status', 'open')
        ->assertJsonPath('meta.paid_at', null)
        ->assertJsonPath('meta.commissions_count', 0);

    expect(extractTotalAmount($response))->toBe(0.0);
});

it('mantém o período aberto quando ainda existe comissão em aberto ao lado de comissões pagas', function (): void {
    extractCommission($this->clinic, $this->professional, [
        'period' => '2026-05',
        'status' => CommissionStatus::Paid,
        'paid_at' => Carbon::parse('2026-06-01 10:00:00'),
    ]);

    extractCommission($this->clinic, $this->professional, [
        'period' => '2026-05',
        'status' => CommissionStatus::Open,
        'paid_at' => null,
    ]);

    Passport::actingAs($this->admin);

    $this->getJson(EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonPath('meta.period_status', 'open')
        ->assertJsonPath('meta.paid_at', null);
});

it('marca o período como pago, com a data de pagamento mais recente do conjunto, quando todas as comissões estão pagas', function (): void {
    extractCommission($this->clinic, $this->professional, [
        'period' => '2026-05',
        'status' => CommissionStatus::Paid,
        'paid_at' => Carbon::parse('2026-06-01 10:00:00'),
    ]);

    $lastPaidAt = Carbon::parse('2026-06-03 18:45:00');

    extractCommission($this->clinic, $this->professional, [
        'period' => '2026-05',
        'status' => CommissionStatus::Paid,
        'paid_at' => $lastPaidAt,
    ]);

    Passport::actingAs($this->admin);

    $this->getJson(EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonPath('meta.period_status', 'paid')
        ->assertJsonPath('meta.paid_at', $lastPaidAt->toISOString());
});

// ─── Default de mês corrente ────────────────────────────────────────────────

it('aplica o mês corrente como período e devolve apenas as comissões dele quando a query não informa period', function (): void {
    $this->travelTo(Carbon::parse('2026-05-14 09:00:00'));

    $doMesCorrente = extractCommission($this->clinic, $this->professional, [
        'period' => '2026-05',
        'amount' => 40.00,
    ]);

    extractCommission($this->clinic, $this->professional, [
        'period' => '2026-04',
        'amount' => 900.00,
    ]);

    Passport::actingAs($this->admin);

    $response = $this->getJson(EXTRACT_URL)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $doMesCorrente->id)
        ->assertJsonPath('meta.period', '2026-05')
        ->assertJsonPath('meta.commissions_count', 1);

    expect(extractTotalAmount($response))->toBe(40.0);
});

it('devolve extrato vazio no mês corrente quando as comissões são todas de outros meses', function (): void {
    $this->travelTo(Carbon::parse('2026-03-01 00:00:00', $this->clinic->timezone));

    extractCommission($this->clinic, $this->professional, ['period' => '2026-02', 'amount' => 300.00]);

    Passport::actingAs($this->admin);

    $response = $this->getJson(EXTRACT_URL)
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.period', '2026-03')
        ->assertJsonPath('meta.commissions_count', 0);

    expect(extractTotalAmount($response))->toBe(0.0);
});

it('assume como mês corrente o mês do relógio da clínica, e não o do relógio UTC', function (): void {
    // 2026-06-01 01:00 UTC ainda é 31 de maio para a clínica em UTC-3.
    $this->travelTo(Carbon::parse('2026-06-01 01:00:00', 'UTC'));

    extractCommission($this->clinic, $this->professional, ['period' => '2026-05', 'amount' => 55.00]);

    Passport::actingAs($this->admin);

    $response = $this->getJson(EXTRACT_URL)
        ->assertOk()
        ->assertJsonPath('meta.period', '2026-05')
        ->assertJsonPath('meta.commissions_count', 1);

    expect(extractTotalAmount($response))->toBe(55.0);
});

// ─── Visão do profissional sobre o envelope novo ────────────────────────────

it('apura os totais do extrato do profissional somente sobre as próprias comissões', function (): void {
    $colleague = extractMember($this->clinic->id, 'professional');

    extractCommission($this->clinic, $this->professional, ['period' => '2026-05', 'amount' => 100.00]);
    extractCommission($this->clinic, $colleague, ['period' => '2026-05', 'amount' => 500.00]);
    extractCommission($this->clinic, $colleague, ['period' => '2026-05', 'amount' => 500.00]);

    Passport::actingAs($this->professional);

    $response = $this->getJson(EXTRACT_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.commissions_count', 1);

    expect(extractTotalAmount($response))->toBe(100.0);
});

it('não marca o período como pago para o profissional cujas comissões estão pagas mas as do colega não', function (): void {
    $colleague = extractMember($this->clinic->id, 'professional');

    extractCommission($this->clinic, $this->professional, [
        'period' => '2026-05',
        'status' => CommissionStatus::Paid,
        'paid_at' => Carbon::parse('2026-06-01 10:00:00'),
    ]);

    extractCommission($this->clinic, $colleague, [
        'period' => '2026-05',
        'status' => CommissionStatus::Open,
    ]);

    Passport::actingAs($this->admin);

    $this->getJson(EXTRACT_URL.'?period=2026-05&professional_id='.$this->professional->id)
        ->assertOk()
        ->assertJsonPath('meta.period_status', 'paid')
        ->assertJsonPath('meta.paid_at', Carbon::parse('2026-06-01 10:00:00')->toISOString());
});
