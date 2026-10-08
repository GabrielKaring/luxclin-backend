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

const REVENUE_BY_PROCEDURE_URL = '/api/v1/financial/revenue-by-procedure';

function byProcedureMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId]);
    $user->assignRole($role);

    return $user;
}

function byProcedureProcedure(string $clinicId, string $name, ?string $id = null): Procedure
{
    return Procedure::factory()->create(array_filter([
        'id' => $id,
        'clinic_id' => $clinicId,
        'name' => $name,
    ]));
}

/**
 * Instante do relógio da clínica devolvido em UTC, que é como starts_at é
 * gravado. A janela do mês é recortada no fuso da clínica, então é nele que o
 * horário do atendimento precisa nascer.
 */
function byProcedureLocal(string $clinicId, string $moment): CarbonImmutable
{
    return CarbonImmutable::parse($moment, Clinic::query()->findOrFail($clinicId)->timezone)->utc();
}

/**
 * Atendimento em horário comercial de um dia do mês — a tabela appointments tem
 * constraint de exclusão que proíbe sobreposição para o mesmo profissional,
 * então cada chamada avança uma hora dentro do dia.
 */
function byProcedureAppointment(
    string $clinicId,
    string $professionalId,
    string $procedureId,
    float $price,
    string $day = '2026-05-04',
    AppointmentStatus $status = AppointmentStatus::Completed,
): Appointment {
    static $used = [];

    $key = $day.'|'.$professionalId;
    $used[$key] = ($used[$key] ?? -1) + 1;

    $startsAt = byProcedureLocal($clinicId, $day.' 09:00:00')->addHours($used[$key]);

    return Appointment::factory()->create([
        'clinic_id' => $clinicId,
        'professional_id' => $professionalId,
        'procedure_id' => $procedureId,
        'status' => $status,
        'price' => $price,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
        'cancelled_at' => $status === AppointmentStatus::Cancelled ? $startsAt : null,
    ]);
}

/** Atendimento concluído em um instante exato do relógio da clínica — para as bordas da janela. */
function byProcedureAppointmentAt(string $clinicId, string $professionalId, string $procedureId, float $price, string $moment): Appointment
{
    $startsAt = byProcedureLocal($clinicId, $moment);

    return Appointment::factory()->create([
        'clinic_id' => $clinicId,
        'professional_id' => $professionalId,
        'procedure_id' => $procedureId,
        'status' => AppointmentStatus::Completed,
        'price' => $price,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addMinute(),
        'cancelled_at' => null,
    ]);
}

/** O relatório como mapa nome do procedimento => faturamento, já como float. */
function byProcedureRevenue(TestResponse $response): array
{
    $revenue = [];

    foreach ($response->json('data') as $row) {
        $revenue[$row['name']] = (float) $row['revenue'];
    }

    return $revenue;
}

/** Os nomes dos procedimentos, na ordem em que o endpoint os devolveu. */
function byProcedureNames(TestResponse $response): array
{
    return array_column($response->json('data'), 'name');
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();

    $this->admin = byProcedureMember($this->clinic->id, 'admin');
    $this->professional = byProcedureMember($this->clinic->id, 'professional');
    $this->colleague = byProcedureMember($this->clinic->id, 'professional');

    $this->otherProfessional = byProcedureMember($this->otherClinic->id, 'professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

// ─── Agrupamento e ordenação ────────────────────────────────────────────────

it('devolve uma linha por procedimento, do maior faturamento para o menor', function (): void {
    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');
    $botox = byProcedureProcedure($this->clinic->id, 'Botox');
    $massagem = byProcedureProcedure($this->clinic->id, 'Massagem');

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 300.00);
    byProcedureAppointment($this->clinic->id, $this->professional->id, $botox->id, 900.00);
    byProcedureAppointment($this->clinic->id, $this->professional->id, $massagem->id, 100.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk();

    expect(byProcedureNames($response))->toBe(['Botox', 'Limpeza de pele', 'Massagem']);
});

it('soma e conta em cada linha os atendimentos daquele procedimento, e não os do relatório inteiro', function (): void {
    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');
    $botox = byProcedureProcedure($this->clinic->id, 'Botox');

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 100.00);
    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 100.00);
    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 100.00);
    byProcedureAppointment($this->clinic->id, $this->professional->id, $botox->id, 900.00);

    Passport::actingAs($this->admin);

    $linhas = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk()->json('data');

    expect($linhas[0]['name'])->toBe('Botox')
        ->and($linhas[0]['appointments_count'])->toBe(1)
        ->and($linhas[1]['name'])->toBe('Limpeza de pele')
        ->and((float) $linhas[1]['revenue'])->toBe(300.0)
        ->and($linhas[1]['appointments_count'])->toBe(3);
});

it('devolve a lista inteira de procedimentos, sem cortar em cinco nem agrupar cauda', function (): void {
    foreach (range(1, 7) as $indice) {
        $procedimento = byProcedureProcedure($this->clinic->id, sprintf('Procedimento %02d', $indice));
        byProcedureAppointment($this->clinic->id, $this->professional->id, $procedimento->id, $indice * 100.00);
    }

    Passport::actingAs($this->admin);

    $response = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk();

    expect($response->json('data'))->toHaveCount(7)
        ->and(byProcedureNames($response))->not->toContain('outros')
        ->and(byProcedureNames($response)[0])->toBe('Procedimento 07')
        ->and(byProcedureNames($response)[6])->toBe('Procedimento 01');
});

it('ordena pelo nome os procedimentos que faturaram o mesmo valor', function (): void {
    $zeta = byProcedureProcedure($this->clinic->id, 'Zeta');
    $alfa = byProcedureProcedure($this->clinic->id, 'Alfa');
    $meio = byProcedureProcedure($this->clinic->id, 'Meio');

    byProcedureAppointment($this->clinic->id, $this->professional->id, $zeta->id, 500.00);
    byProcedureAppointment($this->clinic->id, $this->professional->id, $alfa->id, 500.00);
    byProcedureAppointment($this->clinic->id, $this->professional->id, $meio->id, 500.00);

    Passport::actingAs($this->admin);

    $response = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk();

    expect(byProcedureNames($response))->toBe(['Alfa', 'Meio', 'Zeta']);
});

it('ordena pelo identificador os procedimentos homônimos que faturaram o mesmo valor', function (): void {
    $maiorId = '01930000-0000-7000-8000-0000000000f0';
    $menorId = '01930000-0000-7000-8000-00000000000f';

    $primeiroCriado = byProcedureProcedure($this->clinic->id, 'Limpeza de pele', $maiorId);
    $segundoCriado = byProcedureProcedure($this->clinic->id, 'Limpeza de pele', $menorId);

    byProcedureAppointment($this->clinic->id, $this->professional->id, $primeiroCriado->id, 400.00);
    byProcedureAppointment($this->clinic->id, $this->professional->id, $segundoCriado->id, 400.00);

    Passport::actingAs($this->admin);

    $linhas = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk()->json('data');

    expect(array_column($linhas, 'procedure_id'))->toBe([$menorId, $maiorId]);
});

// ─── Formato de cada linha ──────────────────────────────────────────────────

it('devolve cada linha com identificador, nome, categoria, situação no catálogo, faturamento como número e quantidade como inteiro, e nada além disso', function (): void {
    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 320.50);
    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 79.50);

    Passport::actingAs($this->admin);

    $linhas = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonStructure(['data' => ['*' => ['procedure_id', 'name', 'category', 'is_deleted', 'revenue', 'appointments_count']]])
        ->json('data');

    expect(array_keys($linhas[0]))->toBe(['procedure_id', 'name', 'category', 'is_deleted', 'revenue', 'appointments_count'])
        ->and($linhas[0]['procedure_id'])->toBe($limpeza->id)
        ->and($linhas[0]['name'])->toBe('Limpeza de pele')
        ->and($linhas[0]['revenue'])->toBeNumeric()->not->toBeString()
        ->and($linhas[0]['appointments_count'])->toBeInt()->toBe(2)
        ->and((float) $linhas[0]['revenue'])->toBe(400.0);
});

it('devolve o faturamento em centavos exatos quando a soma escorrega no ponto flutuante', function (): void {
    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 0.10);
    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 0.20);

    Passport::actingAs($this->admin);

    $linhas = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk()->json('data');

    expect((float) $linhas[0]['revenue'])->toBe(0.3);
});

// ─── O que entra no faturamento ─────────────────────────────────────────────

it('ignora no valor e na contagem o atendimento cancelado do procedimento que também teve atendimento concluído', function (): void {
    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 150.00);
    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 999.00, '2026-05-04', AppointmentStatus::Cancelled);
    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 999.00, '2026-05-04', AppointmentStatus::NoShow);

    Passport::actingAs($this->admin);

    $linhas = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk()->json('data');

    expect($linhas)->toHaveCount(1)
        ->and((float) $linhas[0]['revenue'])->toBe(150.0)
        ->and($linhas[0]['appointments_count'])->toBe(1);
});

it('fatura o preço cobrado no atendimento, e não o preço de tabela do procedimento', function (): void {
    $limpeza = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'name' => 'Limpeza de pele',
        'price' => 500.00,
    ]);

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 120.00);

    Passport::actingAs($this->admin);

    $linhas = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk()->json('data');

    expect((float) $linhas[0]['revenue'])->toBe(120.0);
});

// ─── Janela do período ──────────────────────────────────────────────────────

it('fatura no mês local o atendimento da noite do último dia, que em UTC já é o mês seguinte', function (): void {
    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');

    $atendimento = byProcedureAppointmentAt($this->clinic->id, $this->professional->id, $limpeza->id, 700.00, '2026-05-31 21:00:00');

    Passport::actingAs($this->admin);

    $linhas = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk()->json('data');

    expect($atendimento->fresh()->starts_at->utc()->toDateTimeString())->toBe('2026-06-01 00:00:00')
        ->and($linhas)->toHaveCount(1)
        ->and((float) $linhas[0]['revenue'])->toBe(700.0);

    $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-06')
        ->assertOk()
        ->assertExactJson(['data' => []]);
});

it('fatura do primeiro instante do período e deixa de fora o último instante do mês anterior e o primeiro do mês seguinte', function (): void {
    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');

    byProcedureAppointmentAt($this->clinic->id, $this->colleague->id, $limpeza->id, 700.00, '2026-04-30 23:59:59');
    byProcedureAppointmentAt($this->clinic->id, $this->professional->id, $limpeza->id, 250.00, '2026-05-01 00:00:00');
    byProcedureAppointmentAt($this->clinic->id, $this->professional->id, $limpeza->id, 900.00, '2026-06-01 00:00:00');

    Passport::actingAs($this->admin);

    $linhas = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk()->json('data');

    expect($linhas)->toHaveCount(1)
        ->and((float) $linhas[0]['revenue'])->toBe(250.0)
        ->and($linhas[0]['appointments_count'])->toBe(1);
});

// ─── Recorte por profissional ───────────────────────────────────────────────

it('recorta o relatório pelo profissional selecionado', function (): void {
    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');
    $botox = byProcedureProcedure($this->clinic->id, 'Botox');

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 300.00);
    byProcedureAppointment($this->clinic->id, $this->colleague->id, $limpeza->id, 800.00);
    byProcedureAppointment($this->clinic->id, $this->colleague->id, $botox->id, 500.00);

    Passport::actingAs($this->admin);

    $linhas = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05&professional_id='.$this->professional->id)
        ->assertOk()
        ->json('data');

    expect($linhas)->toHaveCount(1)
        ->and($linhas[0]['name'])->toBe('Limpeza de pele')
        ->and((float) $linhas[0]['revenue'])->toBe(300.0)
        ->and($linhas[0]['appointments_count'])->toBe(1);
});

it('trata o profissional vazio como ausente e descreve a clínica inteira', function (): void {
    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 300.00);
    byProcedureAppointment($this->clinic->id, $this->colleague->id, $limpeza->id, 800.00);

    Passport::actingAs($this->admin);

    $linhas = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05&professional_id=')->assertOk()->json('data');

    expect((float) $linhas[0]['revenue'])->toBe(1100.0);
});

it('devolve lista vazia, e não recusa a requisição, para profissional de outra clínica', function (): void {
    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');
    $outroProcedimento = byProcedureProcedure($this->otherClinic->id, 'Limpeza de pele');

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 300.00);
    byProcedureAppointment($this->otherClinic->id, $this->otherProfessional->id, $outroProcedimento->id, 5000.00);

    Passport::actingAs($this->admin);

    $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05&professional_id='.$this->otherProfessional->id)
        ->assertOk()
        ->assertExactJson(['data' => []]);
});

// ─── Isolamento entre clínicas ──────────────────────────────────────────────

it('não deixa o procedimento homônimo de outra clínica entrar no relatório', function (): void {
    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');
    $limpezaDaOutra = byProcedureProcedure($this->otherClinic->id, 'Limpeza de pele');

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 300.00);
    byProcedureAppointment($this->otherClinic->id, $this->otherProfessional->id, $limpezaDaOutra->id, 5000.00);

    Passport::actingAs($this->admin);

    $linhas = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk()->json('data');

    expect($linhas)->toHaveCount(1)
        ->and($linhas[0]['procedure_id'])->toBe($limpeza->id)
        ->and((float) $linhas[0]['revenue'])->toBe(300.0)
        ->and($linhas[0]['appointments_count'])->toBe(1);
});

// ─── Procedimento removido do catálogo ──────────────────────────────────────

/**
 * Excluir o procedimento do catálogo não apaga o histórico: o atendimento já
 * concluído continua faturado e nomeado, ou o gráfico somaria menos que o
 * faturamento bruto exibido ao lado, sem pista nenhuma para o usuário.
 */
it('mantém no relatório, com o nome e a categoria, e marcado como excluído, o procedimento excluído do catálogo depois do atendimento', function (): void {
    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');
    $limpeza->update(['category' => 'body']);

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 300.00);

    $limpeza->delete();

    Passport::actingAs($this->admin);

    $linhas = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk()->json('data');

    expect($linhas)->toHaveCount(1)
        ->and($linhas[0]['procedure_id'])->toBe($limpeza->id)
        ->and($linhas[0]['name'])->toBe('Limpeza de pele')
        ->and($linhas[0]['category'])->toBe('body')
        ->and($linhas[0]['is_deleted'])->toBeTrue()
        ->and((float) $linhas[0]['revenue'])->toBe(300.0)
        ->and($linhas[0]['appointments_count'])->toBe(1);
});

it('traz em cada linha a categoria atual do procedimento, e nula para o que não tem categoria', function (): void {
    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');
    $avulso = byProcedureProcedure($this->clinic->id, 'Avulso');

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 300.00);
    byProcedureAppointment($this->clinic->id, $this->professional->id, $avulso->id, 100.00);

    $limpeza->update(['category' => 'technology']);

    Passport::actingAs($this->admin);

    $categorias = array_column(
        $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk()->json('data'),
        'category',
        'name',
    );

    expect($categorias)->toBe(['Limpeza de pele' => 'technology', 'Avulso' => null]);
});

/** O procedimento desativado ainda está no catálogo: parar de agendá-lo não é apagá-lo. */
it('marca como não excluído o procedimento apenas desativado no catálogo', function (): void {
    $limpeza = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'name' => 'Limpeza de pele',
        'is_active' => false,
    ]);

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 300.00);

    Passport::actingAs($this->admin);

    $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')
        ->assertOk()
        ->assertJsonPath('data.0.is_deleted', false);
});

/**
 * Recriar no catálogo um procedimento excluído deixa duas linhas de mesmo nome
 * no gráfico: sem a situação no catálogo, o gestor não sabe qual é o histórico.
 */
it('distingue pela situação no catálogo as duas linhas homônimas do procedimento excluído e do recriado', function (): void {
    $excluido = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');
    $recriado = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');

    byProcedureAppointment($this->clinic->id, $this->professional->id, $excluido->id, 900.00);
    byProcedureAppointment($this->clinic->id, $this->professional->id, $recriado->id, 300.00);

    $excluido->delete();

    Passport::actingAs($this->admin);

    $linhas = $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk()->json('data');

    expect($linhas)->toHaveCount(2)
        ->and(array_column($linhas, 'name'))->toBe(['Limpeza de pele', 'Limpeza de pele'])
        ->and($linhas[0]['procedure_id'])->toBe($excluido->id)
        ->and($linhas[0]['is_deleted'])->toBeTrue()
        ->and((float) $linhas[0]['revenue'])->toBe(900.0)
        ->and($linhas[1]['procedure_id'])->toBe($recriado->id)
        ->and($linhas[1]['is_deleted'])->toBeFalse()
        ->and((float) $linhas[1]['revenue'])->toBe(300.0);
});

// ─── Período ausente: mês corrente ──────────────────────────────────────────

it('devolve o relatório do mês corrente quando o período é omitido ou vazio', function (): void {
    Carbon::setTestNow('2026-05-15 10:00:00');

    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');
    $botox = byProcedureProcedure($this->clinic->id, 'Botox');

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 400.00, '2026-05-12');
    byProcedureAppointment($this->clinic->id, $this->professional->id, $botox->id, 700.00, '2026-04-12');

    Passport::actingAs($this->admin);

    $linhas = $this->getJson(REVENUE_BY_PROCEDURE_URL)->assertOk()->json('data');

    expect($linhas)->toHaveCount(1)
        ->and($linhas[0]['name'])->toBe('Limpeza de pele')
        ->and((float) $linhas[0]['revenue'])->toBe(400.0);

    $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Limpeza de pele');
});

// ─── Coerência com o resto do painel ────────────────────────────────────────

it('devolve um relatório cuja soma bate com o faturamento bruto do resumo do mesmo período', function (): void {
    $limpeza = byProcedureProcedure($this->clinic->id, 'Limpeza de pele');
    $botox = byProcedureProcedure($this->clinic->id, 'Botox');

    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 300.00, '2026-05-04');
    byProcedureAppointment($this->clinic->id, $this->professional->id, $limpeza->id, 120.50, '2026-05-04');
    byProcedureAppointment($this->clinic->id, $this->colleague->id, $botox->id, 800.00, '2026-05-19');

    Passport::actingAs($this->admin);

    $relatorio = byProcedureRevenue($this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05')->assertOk());
    $resumo = $this->getJson('/api/v1/financial/summary?period=2026-05')->assertOk();

    expect(array_sum($relatorio))->toBe((float) $resumo->json('data.gross_revenue'))
        ->and(array_sum($relatorio))->toBe(1220.5);
});

// ─── Validação dos filtros ──────────────────────────────────────────────────

it('devolve 422 com o envelope padrão quando o período está fora do formato YYYY-MM', function (string $period): void {
    Passport::actingAs($this->admin);

    $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period='.urlencode($period))
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.period.0', 'O período deve estar no formato YYYY-MM (ex.: 2026-05).');
})->with(['2026-13']);

it('devolve 422 com o envelope padrão quando o profissional não é um uuid', function (string $professionalId): void {
    Passport::actingAs($this->admin);

    $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-05&professional_id='.urlencode($professionalId))
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['professional_id']]);
})->with(['nao-e-uuid']);

// ─── Autorização ────────────────────────────────────────────────────────────

it('devolve 403, e não 422, ao papel sem financial.view-reports que envia período inválido', function (): void {
    Passport::actingAs($this->professional);

    $this->getJson(REVENUE_BY_PROCEDURE_URL.'?period=2026-13')
        ->assertForbidden()
        ->assertJson(['error' => true, 'code' => 'FORBIDDEN']);
});

it('devolve 401 para requisição não autenticada', function (): void {
    $this->getJson(REVENUE_BY_PROCEDURE_URL)
        ->assertUnauthorized()
        ->assertJson(['error' => true, 'code' => 'UNAUTHENTICATED']);
});
