<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const REVENUE_DAILY_URL = '/api/v1/financial/revenue-daily';

function revenueMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId]);
    $user->assignRole($role);

    return $user;
}

/**
 * Instante do relógio da clínica devolvido em UTC, que é como starts_at é
 * gravado. O dia da série é recortado no fuso da clínica, então é nele que o
 * horário do atendimento precisa nascer.
 */
function revenueLocal(string $clinicId, string $moment): CarbonImmutable
{
    return CarbonImmutable::parse($moment, Clinic::query()->findOrFail($clinicId)->timezone)->utc();
}

/**
 * Atendimento concluído em um dia do mês, em horário comercial — a tabela
 * appointments tem constraint de exclusão que proíbe sobreposição para o mesmo
 * profissional, então cada chamada avança uma hora dentro do dia.
 */
function revenueCompleted(string $clinicId, string $professionalId, string $day, float $price, AppointmentStatus $status = AppointmentStatus::Completed): Appointment
{
    static $used = [];

    $key = $day.'|'.$professionalId;
    $used[$key] = ($used[$key] ?? -1) + 1;

    $startsAt = revenueLocal($clinicId, $day.' 09:00:00')->addHours($used[$key]);

    return Appointment::factory()->create([
        'clinic_id' => $clinicId,
        'professional_id' => $professionalId,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinicId]),
        'status' => $status,
        'price' => $price,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
        'cancelled_at' => $status === AppointmentStatus::Cancelled ? $startsAt : null,
    ]);
}

/** A série como mapa dia => faturamento, com os valores já como float. */
function revenueSeries(TestResponse $response): array
{
    $series = [];

    foreach ($response->json('data') as $point) {
        $series[$point['date']] = (float) $point['revenue'];
    }

    return $series;
}

/** As datas da série, na ordem em que o endpoint as devolveu. */
function revenueDates(TestResponse $response): array
{
    return array_column($response->json('data'), 'date');
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();

    $this->admin = revenueMember($this->clinic->id, 'admin');
    $this->owner = revenueMember($this->clinic->id, 'owner');
    $this->professional = revenueMember($this->clinic->id, 'professional');
    $this->receptionist = revenueMember($this->clinic->id, 'receptionist');
    $this->colleague = revenueMember($this->clinic->id, 'professional');

    $this->otherProfessional = revenueMember($this->otherClinic->id, 'professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

// ─── A série cobre o mês inteiro, um ponto por dia ──────────────────────────

it('devolve um ponto para cada dia do mês, qualquer que seja o tamanho do mês', function (string $period, int $dias, string $ultimoDia): void {
    Passport::actingAs($this->admin);

    $response = $this->getJson(REVENUE_DAILY_URL.'?period='.$period)->assertOk();

    $datas = revenueDates($response);

    expect($datas)->toHaveCount($dias)
        ->and($datas[0])->toBe($period.'-01')
        ->and(end($datas))->toBe($ultimoDia);
})->with([
    'mês de 31 dias' => ['2026-01', 31, '2026-01-31'],
    'mês de 30 dias' => ['2026-04', 30, '2026-04-30'],
    'fevereiro de ano comum' => ['2026-02', 28, '2026-02-28'],
    'fevereiro de ano bissexto' => ['2028-02', 29, '2028-02-29'],
]);

it('devolve as datas em ordem cronológica, sem repetir nem pular dia', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->getJson(REVENUE_DAILY_URL.'?period=2026-04')->assertOk();

    $datas = revenueDates($response);
    $esperadas = array_map(
        fn (int $dia): string => sprintf('2026-04-%02d', $dia),
        range(1, 30),
    );

    expect($datas)->toBe($esperadas);
});

it('devolve cada ponto com data e faturamento, e nada além disso', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-04-10', 200.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(REVENUE_DAILY_URL.'?period=2026-04')
        ->assertOk()
        ->assertJsonStructure(['data' => ['*' => ['date', 'revenue']]]);

    expect(array_keys($response->json('data.0')))->toBe(['date', 'revenue']);
});

it('mantém o dia sem atendimento como zero entre dois dias com movimento', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-01', 100.00);
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-03', 320.50);

    Passport::actingAs($this->admin);

    $response = $this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk();

    $pontos = $response->json('data');

    expect($pontos[0]['date'])->toBe('2026-05-01')
        ->and((float) $pontos[0]['revenue'])->toBe(100.0)
        ->and($pontos[1]['date'])->toBe('2026-05-02')
        ->and((float) $pontos[1]['revenue'])->toBe(0.0)
        ->and($pontos[2]['date'])->toBe('2026-05-03')
        ->and((float) $pontos[2]['revenue'])->toBe(320.5);
});

/** O SUM do banco volta como string: o cliente precisa receber número, não texto. */
it('devolve o faturamento do dia como número, nunca como string', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-03', 320.50);

    Passport::actingAs($this->admin);

    $pontos = $this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk()->json('data');

    expect($pontos[2]['revenue'])->toBeNumeric()->not->toBeString()
        ->and($pontos[0]['revenue'])->toBeNumeric()->not->toBeString();
});

it('devolve a série completa zerada, e não uma lista vazia, no mês sem nenhum atendimento concluído', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->getJson(REVENUE_DAILY_URL.'?period=2026-06')->assertOk();

    $serie = revenueSeries($response);

    expect($serie)->toHaveCount(30)
        ->and(array_unique(array_values($serie)))->toBe([0.0]);
});

it('zera todos os dias do mês menos aquele em que houve atendimento', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-15', 450.00);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());

    expect($serie['2026-05-15'])->toBe(450.0)
        ->and(array_sum($serie))->toBe(450.0)
        ->and($serie['2026-05-01'])->toBe(0.0)
        ->and($serie['2026-05-31'])->toBe(0.0);
});

it('fatura o primeiro e o último dia do mês na própria posição da série', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-04-01', 60.00);
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-04-30', 90.00);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-04')->assertOk());

    expect($serie['2026-04-01'])->toBe(60.0)
        ->and($serie['2026-04-30'])->toBe(90.0)
        ->and(array_sum($serie))->toBe(150.0);
});

// ─── O que entra no faturamento do dia ──────────────────────────────────────

it('soma no mesmo dia todos os atendimentos concluídos daquele dia', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-07', 120.00);
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-07', 80.50);
    revenueCompleted($this->clinic->id, $this->colleague->id, '2026-05-07', 200.00);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());

    expect($serie['2026-05-07'])->toBe(400.5);
});

it('devolve o faturamento do dia em centavos exatos quando a soma escorrega no ponto flutuante', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-07', 0.10);
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-07', 0.20);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());

    expect($serie['2026-05-07'])->toBe(0.3);
});

it('não fatura o atendimento que não foi concluído', function (AppointmentStatus $status): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-07', 999.00, $status);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());

    expect($serie['2026-05-07'])->toBe(0.0)
        ->and(array_sum($serie))->toBe(0.0);
})->with([
    AppointmentStatus::Pending,
    AppointmentStatus::Confirmed,
    AppointmentStatus::InProgress,
    AppointmentStatus::Cancelled,
    AppointmentStatus::NoShow,
]);

it('fatura só o atendimento concluído no dia em que o cancelado divide a agenda', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-07', 150.00);
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-07', 999.00, AppointmentStatus::Cancelled);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());

    expect($serie['2026-05-07'])->toBe(150.0);
});

it('não deixa o atendimento de outro mês entrar na série do período pedido', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-04-30', 700.00);
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-10', 250.00);
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-06-01', 900.00);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());

    expect($serie)->toHaveCount(31)
        ->and($serie['2026-05-10'])->toBe(250.0)
        ->and(array_sum($serie))->toBe(250.0);
});

// ─── Recorte por profissional ───────────────────────────────────────────────

it('recorta a série pelo profissional selecionado', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-04', 300.00);
    revenueCompleted($this->clinic->id, $this->colleague->id, '2026-05-04', 800.00);
    revenueCompleted($this->clinic->id, $this->colleague->id, '2026-05-05', 500.00);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05&professional_id='.$this->professional->id)->assertOk());

    expect($serie['2026-05-04'])->toBe(300.0)
        ->and($serie['2026-05-05'])->toBe(0.0)
        ->and(array_sum($serie))->toBe(300.0);
});

it('descreve a clínica inteira quando nenhum profissional é selecionado', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-04', 300.00);
    revenueCompleted($this->clinic->id, $this->colleague->id, '2026-05-04', 800.00);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());

    expect($serie['2026-05-04'])->toBe(1100.0);
});

it('trata o profissional vazio como ausente e descreve a clínica inteira', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-04', 300.00);
    revenueCompleted($this->clinic->id, $this->colleague->id, '2026-05-04', 800.00);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05&professional_id=')->assertOk());

    expect($serie['2026-05-04'])->toBe(1100.0);
});

it('devolve a série zerada, e não recusa a requisição, para profissional de outra clínica', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-04', 300.00);
    revenueCompleted($this->otherClinic->id, $this->otherProfessional->id, '2026-05-04', 5000.00);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05&professional_id='.$this->otherProfessional->id)->assertOk());

    expect($serie)->toHaveCount(31)
        ->and(array_sum($serie))->toBe(0.0);
});

it('devolve a série zerada para um profissional que não existe', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-04', 300.00);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05&professional_id=01930000-0000-7000-8000-00000000dead')->assertOk());

    expect(array_sum($serie))->toBe(0.0);
});

// ─── Isolamento entre clínicas ──────────────────────────────────────────────

it('não deixa o atendimento de outra clínica entrar na série', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-04', 300.00);
    revenueCompleted($this->otherClinic->id, $this->otherProfessional->id, '2026-05-04', 5000.00);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());

    expect($serie['2026-05-04'])->toBe(300.0)
        ->and(array_sum($serie))->toBe(300.0);
});

it('devolve a série zerada à clínica sem atendimentos enquanto outra fatura no mesmo período', function (): void {
    revenueCompleted($this->otherClinic->id, $this->otherProfessional->id, '2026-05-04', 5000.00);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());

    expect($serie)->toHaveCount(31)
        ->and(array_sum($serie))->toBe(0.0);
});

// ─── Período ausente: mês corrente ──────────────────────────────────────────

it('devolve a série do mês corrente quando o período é omitido', function (): void {
    Carbon::setTestNow('2026-05-15 10:00:00');

    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-12', 400.00);
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-04-12', 700.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(REVENUE_DAILY_URL)->assertOk();
    $serie = revenueSeries($response);

    expect(revenueDates($response)[0])->toBe('2026-05-01')
        ->and($serie)->toHaveCount(31)
        ->and($serie['2026-05-12'])->toBe(400.0)
        ->and(array_sum($serie))->toBe(400.0);
});

it('devolve a série do mês corrente inteira mesmo no último dia do mês', function (): void {
    Carbon::setTestNow('2026-01-31 23:00:00');

    revenueCompleted($this->clinic->id, $this->professional->id, '2026-01-31', 250.00);
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-02-01', 900.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(REVENUE_DAILY_URL)->assertOk();
    $serie = revenueSeries($response);

    expect(revenueDates($response))->toHaveCount(31)
        ->and(revenueDates($response)[0])->toBe('2026-01-01')
        ->and($serie['2026-01-31'])->toBe(250.0)
        ->and(array_sum($serie))->toBe(250.0);
});

it('devolve a série completa de fevereiro quando o mês corrente é fevereiro', function (): void {
    Carbon::setTestNow('2026-02-28 10:00:00');

    Passport::actingAs($this->admin);

    $datas = revenueDates($this->getJson(REVENUE_DAILY_URL)->assertOk());

    expect($datas)->toHaveCount(28)
        ->and($datas[27])->toBe('2026-02-28');
});

it('trata o período vazio como ausente e devolve a série do mês corrente', function (): void {
    Carbon::setTestNow('2026-05-15 10:00:00');

    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-12', 400.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(REVENUE_DAILY_URL.'?period=')->assertOk();

    expect(revenueDates($response)[0])->toBe('2026-05-01')
        ->and(revenueSeries($response)['2026-05-12'])->toBe(400.0);
});

// ─── Coerência com o resumo do painel ───────────────────────────────────────

it('devolve uma série cuja soma bate com o faturamento bruto do resumo do mesmo período', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-04', 300.00);
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-04', 120.50);
    revenueCompleted($this->clinic->id, $this->colleague->id, '2026-05-19', 800.00);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());
    $resumo = $this->getJson('/api/v1/financial/summary?period=2026-05')->assertOk();

    expect(array_sum($serie))->toBe((float) $resumo->json('data.gross_revenue'));
});

it('devolve uma série cuja soma bate com o resumo também sob o filtro por profissional', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-04', 300.00);
    revenueCompleted($this->clinic->id, $this->colleague->id, '2026-05-19', 800.00);

    Passport::actingAs($this->admin);

    $filtro = '?period=2026-05&professional_id='.$this->professional->id;

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.$filtro)->assertOk());
    $resumo = $this->getJson('/api/v1/financial/summary'.$filtro)->assertOk();

    expect(array_sum($serie))->toBe((float) $resumo->json('data.gross_revenue'))
        ->and(array_sum($serie))->toBe(300.0);
});

// ─── Validação dos filtros ──────────────────────────────────────────────────

it('devolve 422 com o envelope padrão quando o período está fora do formato YYYY-MM', function (string $period): void {
    Passport::actingAs($this->admin);

    $this->getJson(REVENUE_DAILY_URL.'?period='.urlencode($period))
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.period.0', 'O período deve estar no formato YYYY-MM (ex.: 2026-05).');
})->with(['2026-13', '2026-00', '2026-1', '05/2026', 'abc', '2026-05-01', '2026']);

it('não devolve série alguma quando o período é recusado pela validação', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-04', 300.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(REVENUE_DAILY_URL.'?period=2026-13')->assertUnprocessable();

    expect($response->json('data'))->toBeNull();
});

it('devolve 422 quando o período chega como array', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson(REVENUE_DAILY_URL.'?period[]=2026-05')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

it('devolve 422 com o envelope padrão quando o profissional não é um uuid', function (string $professionalId): void {
    Passport::actingAs($this->admin);

    $this->getJson(REVENUE_DAILY_URL.'?period=2026-05&professional_id='.urlencode($professionalId))
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['professional_id']]);
})->with(['nao-e-uuid', '123', '01930000-0000-7000-8000']);

it('devolve 422 quando o profissional chega como array', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson(REVENUE_DAILY_URL.'?professional_id[]='.$this->professional->id)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

it('aceita os meses de borda do ano', function (string $period): void {
    Passport::actingAs($this->admin);

    $datas = revenueDates($this->getJson(REVENUE_DAILY_URL.'?period='.$period)->assertOk());

    expect($datas[0])->toBe($period.'-01');
})->with(['2026-01', '2026-12']);

// ─── Autorização ────────────────────────────────────────────────────────────

it('devolve 403 ao papel sem financial.view-reports', function (string $role): void {
    Passport::actingAs($this->{$role});

    $this->getJson(REVENUE_DAILY_URL.'?period=2026-05')
        ->assertForbidden()
        ->assertJson(['error' => true, 'code' => 'FORBIDDEN']);
})->with(['professional', 'receptionist']);

it('devolve 403, e não 422, ao papel sem financial.view-reports que envia período inválido', function (): void {
    Passport::actingAs($this->professional);

    $this->getJson(REVENUE_DAILY_URL.'?period=2026-13')
        ->assertForbidden()
        ->assertJson(['error' => true, 'code' => 'FORBIDDEN']);
});

it('devolve 401 para requisição não autenticada', function (): void {
    $this->getJson(REVENUE_DAILY_URL)
        ->assertUnauthorized()
        ->assertJson(['error' => true, 'code' => 'UNAUTHENTICATED']);
});

it('abre o faturamento diário ao owner', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-04', 300.00);

    Passport::actingAs($this->owner);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());

    expect($serie['2026-05-04'])->toBe(300.0);
});

// ─── O dia da série é o dia do relógio da clínica ───────────────────────────

it('lança no dia local o atendimento da noite do último dia do mês, que em UTC já é o mês seguinte', function (): void {
    $noturno = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $this->clinic->id]),
        'status' => AppointmentStatus::Completed,
        'price' => 480.00,
        'starts_at' => revenueLocal($this->clinic->id, '2026-05-31 21:00:00'),
        'ends_at' => revenueLocal($this->clinic->id, '2026-05-31 22:00:00'),
    ]);

    Passport::actingAs($this->admin);

    $maio = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());
    $junho = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-06')->assertOk());

    expect($noturno->fresh()->starts_at->utc()->toDateTimeString())->toBe('2026-06-01 00:00:00')
        ->and($maio['2026-05-31'])->toBe(480.0)
        ->and($junho['2026-06-01'])->toBe(0.0);
});

it('lança no dia local o atendimento da noite, e não no dia seguinte em UTC', function (): void {
    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-04', 120.00);

    $noturno = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $this->clinic->id]),
        'status' => AppointmentStatus::Completed,
        'price' => 200.00,
        'starts_at' => revenueLocal($this->clinic->id, '2026-05-04 22:00:00'),
        'ends_at' => revenueLocal($this->clinic->id, '2026-05-04 23:00:00'),
    ]);

    Passport::actingAs($this->admin);

    $serie = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());

    expect($noturno->fresh()->starts_at->utc()->toDateTimeString())->toBe('2026-05-05 01:00:00')
        ->and($serie['2026-05-04'])->toBe(320.0)
        ->and($serie['2026-05-05'])->toBe(0.0);
});

it('deixa de fora da série o atendimento cuja meia-noite UTC ainda é o mês anterior na clínica', function (): void {
    Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $this->clinic->id]),
        'status' => AppointmentStatus::Completed,
        'price' => 310.00,
        'starts_at' => CarbonImmutable::parse('2026-05-01 00:00:00', 'UTC'),
        'ends_at' => CarbonImmutable::parse('2026-05-01 01:00:00', 'UTC'),
    ]);

    Passport::actingAs($this->admin);

    $maio = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());
    $abril = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-04')->assertOk());

    expect($maio['2026-05-01'])->toBe(0.0)
        ->and(array_sum($maio))->toBe(0.0)
        ->and($abril['2026-04-30'])->toBe(310.0);
});

it('recorta o dia da série pelo fuso da própria clínica, e não por um fuso fixo', function (): void {
    $manaus = Clinic::factory()->create(['timezone' => 'America/Manaus']);
    $profissional = revenueMember($manaus->id, 'professional');
    $admin = revenueMember($manaus->id, 'admin');

    // 2026-05-05 02:00 UTC: ainda dia 4 em Manaus (UTC-4), já dia 4 às 23h em
    // São Paulo (UTC-3) — o teste separa os dois em 2026-06-01 02:00.
    Appointment::factory()->create([
        'clinic_id' => $manaus->id,
        'professional_id' => $profissional->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $manaus->id]),
        'status' => AppointmentStatus::Completed,
        'price' => 260.00,
        'starts_at' => CarbonImmutable::parse('2026-06-01 02:00:00', 'UTC'),
        'ends_at' => CarbonImmutable::parse('2026-06-01 03:00:00', 'UTC'),
    ]);

    Passport::actingAs($admin);

    $maio = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-05')->assertOk());
    $junho = revenueSeries($this->getJson(REVENUE_DAILY_URL.'?period=2026-06')->assertOk());

    expect($maio['2026-05-31'])->toBe(260.0)
        ->and(array_sum($junho))->toBe(0.0);
});

it('assume como mês corrente o mês do relógio da clínica, e não o do relógio UTC', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-06-01 01:00:00', 'UTC'));

    revenueCompleted($this->clinic->id, $this->professional->id, '2026-05-12', 150.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(REVENUE_DAILY_URL)->assertOk();

    expect(revenueDates($response)[0])->toBe('2026-05-01')
        ->and(revenueSeries($response)['2026-05-12'])->toBe(150.0);
});
