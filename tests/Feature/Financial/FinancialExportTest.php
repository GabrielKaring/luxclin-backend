<?php

declare(strict_types=1);

use App\DTOs\Financial\FinancialExport;
use App\Enums\AppointmentStatus;
use App\Enums\CommissionStatus;
use App\Enums\CommissionType;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use App\Services\Financial\CommissionService;
use App\Services\Financial\FinancialExportService;
use App\Services\Financial\FinancialReportService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Exportação do relatório financeiro do período em planilha
|--------------------------------------------------------------------------
|
| O arquivo tem quatro blocos — resumo, extrato de comissões, faturamento por
| dia e faturamento por procedimento — e todos descrevem o MESMO recorte:
| mesma competência, mesmo profissional. Nenhum número é recalculado aqui: os
| valores são os que o painel mostra, porque arquivo do contador que discorda
| da tela do gestor não serve para nenhum dos dois.
|
| Quem não enxerga o financeiro da clínica exporta apenas o próprio: pedir o
| relatório de um colega devolve o dele mesmo, nos quatro blocos. E uuid de
| gente de outra clínica não vira nome no cabeçalho.
|
*/

uses(RefreshDatabase::class);

function exportMember(string $clinicId, string $role, ?string $name = null): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(array_filter([
        'clinic_id' => $clinicId,
        'name' => $name,
    ]));
    $user->assignRole($role);

    return $user;
}

/**
 * Atendimento concluído com a comissão correspondente — é o par que sustenta o
 * relatório: o faturamento vem do atendimento, o repasse vem da comissão.
 *
 * O instante chega no relógio da clínica e é gravado em UTC, que é como
 * starts_at vive no banco. A competência da comissão segue o calendário local,
 * como o domínio a define.
 *
 * @param  array<string, mixed>  $commission
 */
function exportSale(
    Clinic $clinic,
    User $professional,
    Procedure $procedure,
    float $price,
    string $localMoment,
    array $commission = [],
): Commission {
    $startsAt = CarbonImmutable::parse($localMoment, $clinic->timezone)->utc();

    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addMinutes(30),
        'status' => AppointmentStatus::Completed,
        'price' => $price,
    ]);

    return Commission::factory()->create([
        'clinic_id' => $clinic->id,
        'appointment_id' => $appointment->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'commission_type' => CommissionType::Percentage,
        'commission_value' => 10,
        'price' => $price,
        'amount' => round($price * 0.1, 2),
        'period' => $startsAt->setTimezone($clinic->timezone)->format('Y-m'),
        ...$commission,
    ]);
}

function exportVisit(
    Clinic $clinic,
    User $professional,
    Procedure $procedure,
    float $price,
    CarbonImmutable $startsAt,
    AppointmentStatus $status = AppointmentStatus::Completed,
): Appointment {
    return Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'starts_at' => $startsAt->utc(),
        'ends_at' => $startsAt->utc()->addMinutes(30),
        'status' => $status,
        'price' => $price,
    ]);
}

function exportProcedure(string $clinicId, string $name): Procedure
{
    return Procedure::factory()->create(['clinic_id' => $clinicId, 'name' => $name]);
}

/** Dinheiro como a planilha pt-BR o lê: vírgula decimal, sem milhar nem moeda. */
function exportMoney(float $amount): string
{
    return number_format($amount, 2, ',', '');
}

/** @return list<string> */
function exportLines(FinancialExport $export): array
{
    $contents = str_starts_with($export->contents, "\xEF\xBB\xBF")
        ? substr($export->contents, 3)
        : $export->contents;

    return explode("\r\n", rtrim($contents, "\r\n"));
}

/**
 * Linhas de cada bloco, sem as linhas em branco que os separam. O título do
 * bloco abre o próximo grupo e não entra nas linhas dele.
 *
 * @return array{resumo: list<string>, extrato: list<string>, atendimentos: list<string>, dia: list<string>, procedimento: list<string>}
 */
function exportBlocks(FinancialExport $export): array
{
    $titles = [
        'Extrato de comissões' => 'extrato',
        'Atendimentos do período' => 'atendimentos',
        'Faturamento por dia' => 'dia',
        'Faturamento por procedimento' => 'procedimento',
    ];

    $blocks = ['resumo' => [], 'extrato' => [], 'atendimentos' => [], 'dia' => [], 'procedimento' => []];
    $current = 'resumo';

    foreach (exportLines($export) as $line) {
        if ($line === '') {
            continue;
        }

        if (isset($titles[$line])) {
            $current = $titles[$line];

            continue;
        }

        $blocks[$current][] = $line;
    }

    return $blocks;
}

/**
 * Linhas de dados de um bloco: a primeira linha é o cabeçalho de colunas.
 *
 * @return list<string>
 */
function exportDataRows(FinancialExport $export, string $block): array
{
    return array_values(array_slice(exportBlocks($export)[$block], 1));
}

function exportPeriodFor(User $actor, ?string $professionalId = null, ?string $period = null): FinancialExport
{
    Passport::actingAs($actor);
    app(PermissionRegistrar::class)->setPermissionsTeamId($actor->clinic_id);

    return app(FinancialExportService::class)->exportPeriod($actor, $professionalId, $period);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->admin = exportMember($this->clinic->id, 'admin', 'Ana Gestora');
    $this->professional = exportMember($this->clinic->id, 'professional', 'Bruno Esteticista');
    $this->colleague = exportMember($this->clinic->id, 'professional', 'Carla Fisioterapeuta');

    $this->limpeza = exportProcedure($this->clinic->id, 'Limpeza de Pele');
    $this->massagem = exportProcedure($this->clinic->id, 'Massagem Relaxante');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

// ─── Estrutura do arquivo ───────────────────────────────────────────────────

it('escreve os quatro blocos na ordem do relatório', function (): void {
    $lines = exportLines(exportPeriodFor($this->admin, null, '2026-05'));

    $position = fn (string $title): int|false => array_search($title, $lines, true);

    expect($position('Relatório financeiro'))->toBe(0)
        ->and($position('Extrato de comissões'))->toBeGreaterThan($position('Relatório financeiro'))
        ->and($position('Faturamento por dia'))->toBeGreaterThan($position('Extrato de comissões'))
        ->and($position('Faturamento por procedimento'))->toBeGreaterThan($position('Faturamento por dia'));
});

it('separa cada bloco do seguinte por uma linha em branco', function (string $title): void {
    $lines = exportLines(exportPeriodFor($this->admin, null, '2026-05'));

    $index = (int) array_search($title, $lines, true);

    expect($lines[$index - 1])->toBe('');
})->with(['Extrato de comissões', 'Faturamento por dia', 'Faturamento por procedimento']);

it('nomeia o arquivo com a competência exportada', function (): void {
    expect(exportPeriodFor($this->admin, null, '2026-05')->filename)
        ->toBe('relatorio-financeiro-2026-05.csv');
});

it('escreve a competência do resumo em mm/aaaa', function (): void {
    expect(exportBlocks(exportPeriodFor($this->admin, null, '2026-05'))['resumo'])
        ->toContain('Competência;05/2026');
});

it('declara no cabeçalho que o relatório é da clínica inteira quando não há filtro', function (): void {
    expect(exportBlocks(exportPeriodFor($this->admin, null, '2026-05'))['resumo'])
        ->toContain('Profissional;Todos');
});

it('escreve os cinco rótulos do resumo com os nomes da tela', function (string $label): void {
    $resumo = implode("\n", exportBlocks(exportPeriodFor($this->admin, null, '2026-05'))['resumo']);

    expect($resumo)->toContain($label.';');
})->with([
    'Faturamento bruto',
    'Comissões do período',
    'Comissões pagas',
    'Comissões em aberto',
    'Resultado líquido',
]);

it('nomeia as colunas de cada bloco', function (string $block, string $header): void {
    expect(exportBlocks(exportPeriodFor($this->admin, null, '2026-05'))[$block][0])->toBe($header);
})->with([
    ['extrato', 'Data;Procedimento;Profissional;Valor cobrado;Comissão combinada;Valor creditado'],
    ['dia', 'Data;Faturamento'],
    ['procedimento', 'Procedimento;Faturamento;Atendimentos'],
]);

// ─── Os números são os do painel, sem recálculo paralelo ────────────────────

it('escreve no resumo os mesmos números que o resumo do painel', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00', [
        'status' => CommissionStatus::Paid,
        'paid_at' => CarbonImmutable::parse('2026-06-05 12:00'),
    ]);
    exportSale($this->clinic, $this->colleague, $this->massagem, 150.55, '2026-05-06 10:00');

    $resumo = exportBlocks(exportPeriodFor($this->admin, null, '2026-05'))['resumo'];
    $summary = app(CommissionService::class)->getSummary($this->clinic->id, '2026-05', null);

    expect($summary['gross_revenue'])->toBe(450.55)
        ->and($resumo)->toContain('Faturamento bruto;'.exportMoney($summary['gross_revenue']))
        ->toContain('Comissões do período;'.exportMoney($summary['total_commissions']))
        ->toContain('Comissões pagas;'.exportMoney($summary['paid_commissions']))
        ->toContain('Comissões em aberto;'.exportMoney($summary['open_commissions']))
        ->toContain('Resultado líquido;'.exportMoney($summary['net_profit']));
});

it('escreve no bloco diário a mesma série que o faturamento por dia do painel', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');
    exportSale($this->clinic, $this->colleague, $this->massagem, 120.0, '2026-05-20 10:00');

    $rows = exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'dia');

    $expected = array_map(
        fn (array $day): string => CarbonImmutable::createFromFormat('!Y-m-d', $day['date'])->format('d/m/Y')
            .';'.exportMoney($day['revenue']),
        app(FinancialReportService::class)->getDailyRevenue($this->clinic->id, '2026-05', null),
    );

    expect($rows)->toBe($expected)
        ->and($rows)->toContain('04/05/2026;300,00')
        ->toContain('20/05/2026;120,00');
});

it('escreve no bloco por procedimento as mesmas linhas que o painel', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');
    exportSale($this->clinic, $this->professional, $this->limpeza, 200.0, '2026-05-05 09:00');
    exportSale($this->clinic, $this->colleague, $this->massagem, 120.0, '2026-05-06 10:00');

    $rows = exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'procedimento');

    $expected = array_map(
        fn (array $procedure): string => $procedure['name']
            .';'.exportMoney($procedure['revenue'])
            .';'.$procedure['appointments_count'],
        app(FinancialReportService::class)->getRevenueByProcedure($this->clinic->id, '2026-05', null),
    );

    expect($rows)->toBe($expected)
        ->and($rows)->toBe(['Limpeza de Pele;500,00;2', 'Massagem Relaxante;120,00;1']);
});

it('escreve no resumo o número que o serviço de comissões apura, sem apurá-lo de novo', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');

    $commissions = Mockery::mock(app(CommissionService::class))->makePartial();
    $commissions->shouldReceive('getSummary')->andReturn([
        'period' => '2026-05',
        'gross_revenue' => 1111.11,
        'total_commissions' => 222.22,
        'paid_commissions' => 100.0,
        'open_commissions' => 122.22,
        'net_profit' => 888.89,
        'uses_commission' => true,
    ]);

    $this->instance(CommissionService::class, $commissions);

    expect(exportBlocks(exportPeriodFor($this->admin, null, '2026-05'))['resumo'])
        ->toContain('Faturamento bruto;1111,11')
        ->toContain('Comissões do período;222,22')
        ->toContain('Comissões pagas;100,00')
        ->toContain('Comissões em aberto;122,22')
        ->toContain('Resultado líquido;888,89');
});

it('escreve as duas leituras analíticas como o serviço de relatórios as devolve, sem apurá-las de novo', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');

    $reports = Mockery::mock(app(FinancialReportService::class))->makePartial();
    $reports->shouldReceive('getDailyRevenue')->andReturn([
        ['date' => '2026-05-09', 'revenue' => 777.77],
    ]);
    $reports->shouldReceive('getRevenueByProcedure')->andReturn([
        ['procedure_id' => 'x', 'name' => 'Peeling', 'is_deleted' => false, 'revenue' => 999.99, 'appointments_count' => 7],
    ]);

    $this->instance(FinancialReportService::class, $reports);

    $export = exportPeriodFor($this->admin, null, '2026-05');

    expect(exportDataRows($export, 'dia'))->toBe(['09/05/2026;777,77'])
        ->and(exportDataRows($export, 'procedimento'))->toBe(['Peeling;999,99;7']);
});

// ─── Filtro por profissional ────────────────────────────────────────────────

it('traz no extrato apenas as comissões do profissional filtrado', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');
    exportSale($this->clinic, $this->colleague, $this->massagem, 150.0, '2026-05-05 10:00');

    $rows = exportDataRows(exportPeriodFor($this->admin, $this->professional->id, '2026-05'), 'extrato');

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toContain('Bruno Esteticista')
        ->and($rows[0])->not->toContain('Carla Fisioterapeuta');
});

it('resume no filtro apenas o faturamento do profissional filtrado', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');
    exportSale($this->clinic, $this->colleague, $this->massagem, 150.0, '2026-05-05 10:00');

    expect(exportBlocks(exportPeriodFor($this->admin, $this->professional->id, '2026-05'))['resumo'])
        ->toContain('Faturamento bruto;300,00')
        ->toContain('Comissões do período;30,00');
});

it('nomeia no cabeçalho o profissional filtrado', function (): void {
    expect(exportBlocks(exportPeriodFor($this->admin, $this->colleague->id, '2026-05'))['resumo'])
        ->toContain('Profissional;Carla Fisioterapeuta');
});

it('conta no faturamento diário apenas os dias do profissional filtrado', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');
    exportSale($this->clinic, $this->colleague, $this->massagem, 150.0, '2026-05-05 10:00');

    $rows = exportDataRows(exportPeriodFor($this->admin, $this->professional->id, '2026-05'), 'dia');

    expect($rows)->toContain('04/05/2026;300,00')
        ->toContain('05/05/2026;0,00');
});

it('traz no faturamento por procedimento apenas o que o profissional filtrado atendeu', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');
    exportSale($this->clinic, $this->colleague, $this->massagem, 150.0, '2026-05-05 10:00');

    expect(exportDataRows(exportPeriodFor($this->admin, $this->professional->id, '2026-05'), 'procedimento'))
        ->toBe(['Limpeza de Pele;300,00;1']);
});

// ─── Profissional que pede o relatório de um colega recebe o próprio ────────

it('recolhe o extrato para o próprio profissional quando ele filtra por um colega', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');
    exportSale($this->clinic, $this->colleague, $this->massagem, 150.0, '2026-05-05 10:00');

    $rows = exportDataRows(exportPeriodFor($this->professional, $this->colleague->id, '2026-05'), 'extrato');

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toContain('Bruno Esteticista')
        ->and($rows[0])->not->toContain('Carla Fisioterapeuta');
});

it('recolhe o resumo para o próprio profissional quando ele filtra por um colega', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');
    exportSale($this->clinic, $this->colleague, $this->massagem, 150.0, '2026-05-05 10:00');

    expect(exportBlocks(exportPeriodFor($this->professional, $this->colleague->id, '2026-05'))['resumo'])
        ->toContain('Faturamento bruto;300,00');
});

it('nomeia no cabeçalho o próprio profissional quando ele filtra por um colega', function (): void {
    $resumo = exportBlocks(exportPeriodFor($this->professional, $this->colleague->id, '2026-05'))['resumo'];

    expect($resumo)->toContain('Profissional;Bruno Esteticista')
        ->and(implode("\n", $resumo))->not->toContain('Carla Fisioterapeuta');
});

it('recolhe o faturamento diário para o próprio profissional quando ele filtra por um colega', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');
    exportSale($this->clinic, $this->colleague, $this->massagem, 150.0, '2026-05-05 10:00');

    $rows = exportDataRows(exportPeriodFor($this->professional, $this->colleague->id, '2026-05'), 'dia');

    expect($rows)->toContain('04/05/2026;300,00')
        ->toContain('05/05/2026;0,00');
});

it('recolhe o faturamento por procedimento para o próprio profissional quando ele filtra por um colega', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');
    exportSale($this->clinic, $this->colleague, $this->massagem, 150.0, '2026-05-05 10:00');

    expect(exportDataRows(exportPeriodFor($this->professional, $this->colleague->id, '2026-05'), 'procedimento'))
        ->toBe(['Limpeza de Pele;300,00;1']);
});

// ─── Isolamento entre clínicas ──────────────────────────────────────────────

it('não revela no cabeçalho o nome de profissional de outra clínica', function (): void {
    $outra = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $deFora = exportMember($outra->id, 'professional', 'Diana Intrusa');

    $resumo = exportBlocks(exportPeriodFor($this->admin, $deFora->id, '2026-05'))['resumo'];

    expect($resumo)->toContain('Profissional;Profissional não encontrado')
        ->and(implode("\n", $resumo))->not->toContain('Diana Intrusa');
});

it('não traz no extrato comissão de profissional de outra clínica', function (): void {
    $outra = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $deFora = exportMember($outra->id, 'professional', 'Diana Intrusa');
    exportSale($outra, $deFora, exportProcedure($outra->id, 'Drenagem'), 900.0, '2026-05-04 09:00');

    expect(exportDataRows(exportPeriodFor($this->admin, $deFora->id, '2026-05'), 'extrato'))->toBe([]);
});

it('não soma no resumo o faturamento de outra clínica', function (): void {
    $outra = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $deFora = exportMember($outra->id, 'professional', 'Diana Intrusa');
    exportSale($outra, $deFora, exportProcedure($outra->id, 'Drenagem'), 900.0, '2026-05-04 09:00');

    expect(exportBlocks(exportPeriodFor($this->admin, null, '2026-05'))['resumo'])
        ->toContain('Faturamento bruto;0,00');
});

it('não escreve em bloco nenhum o procedimento de outra clínica', function (): void {
    $outra = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $deFora = exportMember($outra->id, 'professional', 'Diana Intrusa');
    exportSale($outra, $deFora, exportProcedure($outra->id, 'Drenagem Intrusa'), 900.0, '2026-05-04 09:00');

    expect(exportPeriodFor($this->admin, null, '2026-05')->contents)->not->toContain('Drenagem Intrusa');
});

// ─── Período sem movimento ──────────────────────────────────────────────────

it('escreve os quatro blocos no período sem nenhum atendimento concluído', function (string $title): void {
    expect(exportLines(exportPeriodFor($this->admin, null, '2026-05')))->toContain($title);
})->with([
    'Relatório financeiro',
    'Extrato de comissões',
    'Faturamento por dia',
    'Faturamento por procedimento',
]);

it('zera os cinco números do resumo no período sem movimento', function (): void {
    expect(exportBlocks(exportPeriodFor($this->admin, null, '2026-05'))['resumo'])
        ->toContain('Faturamento bruto;0,00')
        ->toContain('Comissões do período;0,00')
        ->toContain('Comissões pagas;0,00')
        ->toContain('Comissões em aberto;0,00')
        ->toContain('Resultado líquido;0,00');
});

it('não escreve linha de comissão no extrato do período sem movimento', function (): void {
    expect(exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'extrato'))->toBe([]);
});

it('não escreve linha de procedimento no período sem movimento', function (): void {
    expect(exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'procedimento'))->toBe([]);
});

it('escreve o faturamento diário do período sem movimento só com o cabeçalho', function (): void {
    expect(exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'dia'))->toBe([]);
});

it('informa no resumo que o período não teve nenhum atendimento concluído', function (): void {
    expect(exportBlocks(exportPeriodFor($this->admin, null, '2026-05'))['resumo'])
        ->toContain('Observação;Nenhum atendimento concluído neste período.');
});

it('escreve a observação do período vazio logo depois do profissional do recorte', function (): void {
    $resumo = exportBlocks(exportPeriodFor($this->admin, null, '2026-05'))['resumo'];

    $profissional = (int) array_search('Profissional;Todos', $resumo, true);

    expect($resumo[$profissional + 1])->toBe('Observação;Nenhum atendimento concluído neste período.');
});

it('escreve cada tabela do período sem movimento com o cabeçalho e nenhuma linha', function (string $block, string $header): void {
    $lines = exportBlocks(exportPeriodFor($this->admin, null, '2026-05'))[$block];

    expect($lines)->toBe([$header]);
})->with([
    ['extrato', 'Data;Procedimento;Profissional;Valor cobrado;Comissão combinada;Valor creditado'],
    ['dia', 'Data;Faturamento'],
    ['procedimento', 'Procedimento;Faturamento;Atendimentos'],
]);

// ─── Movimento é atendimento concluído, não faturamento ─────────────────────

it('não escreve a observação do período vazio quando o único atendimento concluído foi gratuito', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 0.0, '2026-05-04 09:00', ['amount' => 0.0]);

    expect(implode("\n", exportBlocks(exportPeriodFor($this->admin, null, '2026-05'))['resumo']))
        ->not->toContain('Observação');
});

it('escreve a série diária completa do mês quando o único atendimento concluído foi gratuito', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 0.0, '2026-05-04 09:00', ['amount' => 0.0]);

    $rows = exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'dia');

    expect($rows)->toHaveCount(31)
        ->and($rows[0])->toBe('01/05/2026;0,00')
        ->and($rows[3])->toBe('04/05/2026;0,00')
        ->and($rows[30])->toBe('31/05/2026;0,00');
});

it('conta o atendimento gratuito como movimento no faturamento por procedimento', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 0.0, '2026-05-04 09:00', ['amount' => 0.0]);

    expect(exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'procedimento'))
        ->toBe(['Limpeza de Pele;0,00;1']);
});

// ─── Período com movimento ──────────────────────────────────────────────────

it('não escreve a observação do período vazio quando houve atendimento concluído', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');

    expect(implode("\n", exportBlocks(exportPeriodFor($this->admin, null, '2026-05'))['resumo']))
        ->not->toContain('Observação');
});

it('mantém no bloco diário do período com movimento os dias sem faturamento', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');

    $rows = exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'dia');

    expect($rows)->toHaveCount(31)
        ->and($rows[3])->toBe('04/05/2026;300,00')
        ->and($rows[0])->toBe('01/05/2026;0,00')
        ->and($rows[30])->toBe('31/05/2026;0,00');
});

// ─── Comissão que sobreviveu ao atendimento ─────────────────────────────────
//
// Nada em produção revoga a comissão quando o atendimento sai do período, então
// o extrato pode ter linha num período que não tem atendimento concluído. O
// arquivo diz as duas coisas ao mesmo tempo, e ambas são verdade: o período não
// teve atendimento concluído (por isso a observação e o bruto em zero) e existe
// um repasse combinado a pagar (por isso a linha do extrato, travada abaixo em
// "deixa a data em branco quando o atendimento da comissão foi removido").

it('trata como período sem movimento o mês cuja única comissão perdeu o atendimento', function (): void {
    $commission = exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');

    $commission->appointment->delete();

    $blocks = exportBlocks(exportPeriodFor($this->admin, null, '2026-05'));

    expect($blocks['resumo'])->toContain('Observação;Nenhum atendimento concluído neste período.')
        ->toContain('Faturamento bruto;0,00')
        ->and($blocks['dia'])->toBe(['Data;Faturamento']);
});

// ─── Linha do extrato ───────────────────────────────────────────────────────

it('escreve a linha do extrato com data, procedimento, profissional, valor cobrado, comissão combinada e crédito', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');

    expect(exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'extrato'))
        ->toBe(['04/05/2026;Limpeza de Pele;Bruno Esteticista;300,00;10%;30,00']);
});

it('escreve a comissão combinada percentual com o símbolo de porcentagem', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00', [
        'commission_type' => CommissionType::Percentage,
        'commission_value' => 20,
        'amount' => 60.0,
    ]);

    expect(exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'extrato')[0])
        ->toContain(';20%;');
});

it('escreve a comissão combinada percentual quebrada sem casa decimal sobrando', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00', [
        'commission_type' => CommissionType::Percentage,
        'commission_value' => 12.5,
        'amount' => 37.5,
    ]);

    expect(exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'extrato')[0])
        ->toContain(';12,5%;');
});

it('escreve a comissão combinada fixa em dinheiro, sem símbolo de porcentagem', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00', [
        'commission_type' => CommissionType::Fixed,
        'commission_value' => 45,
        'amount' => 45.0,
    ]);

    $row = exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'extrato')[0];

    expect($row)->toBe('04/05/2026;Limpeza de Pele;Bruno Esteticista;300,00;45,00;45,00')
        ->and($row)->not->toContain('%');
});

// ─── Registro removido continua identificável ───────────────────────────────

it('marca no extrato o procedimento excluído do catálogo', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');

    $this->limpeza->delete();

    expect(exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'extrato')[0])
        ->toContain('Limpeza de Pele (excluído do catálogo)');
});

it('marca com o mesmo rótulo o procedimento excluído no faturamento por procedimento', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');

    $this->limpeza->delete();

    expect(exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'procedimento'))
        ->toBe(['Limpeza de Pele (excluído do catálogo);300,00;1']);
});

it('marca no extrato o profissional desligado da clínica', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');

    $this->professional->delete();

    expect(exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'extrato')[0])
        ->toContain('Bruno Esteticista (desligado)');
});

it('mantém no extrato o valor da comissão cujo procedimento saiu do catálogo', function (): void {
    exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');

    $this->limpeza->delete();

    expect(exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'extrato')[0])
        ->toEndWith(';300,00;10%;30,00');
});

it('deixa a data em branco quando o atendimento da comissão foi removido', function (): void {
    $commission = exportSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');

    $commission->appointment->delete();

    expect(exportDataRows(exportPeriodFor($this->admin, null, '2026-05'), 'extrato'))
        ->toBe([';Limpeza de Pele;Bruno Esteticista;300,00;10%;30,00']);
});

// ─── Fuso da clínica ────────────────────────────────────────────────────────

it('escreve no extrato a data do atendimento no calendário da clínica, não no relógio UTC', function (): void {
    $clinic = $this->clinic;
    $startsAt = CarbonImmutable::parse('2026-08-01 02:30', 'UTC');

    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->limpeza->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addMinutes(30),
        'status' => AppointmentStatus::Completed,
        'price' => 300.0,
    ]);

    Commission::factory()->create([
        'clinic_id' => $clinic->id,
        'appointment_id' => $appointment->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->limpeza->id,
        'price' => 300.0,
        'commission_value' => 10,
        'amount' => 30.0,
        'period' => '2026-07',
    ]);

    expect(exportDataRows(exportPeriodFor($this->admin, null, '2026-07'), 'extrato')[0])
        ->toStartWith('31/07/2026;');
});

it('lança o atendimento da madrugada na competência do calendário da clínica', function (): void {
    $startsAt = CarbonImmutable::parse('2026-08-01 02:30', 'UTC');

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->limpeza->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addMinutes(30),
        'status' => AppointmentStatus::Completed,
        'price' => 300.0,
    ]);

    Passport::actingAs($this->admin);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    expect(app(CommissionService::class)->generateForAppointment($appointment)->period)->toBe('2026-07');
});

it('não lista no relatório de agosto a comissão do atendimento que a clínica viveu em julho', function (): void {
    $startsAt = CarbonImmutable::parse('2026-08-01 02:30', 'UTC');

    $appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->limpeza->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addMinutes(30),
        'status' => AppointmentStatus::Completed,
        'price' => 300.0,
    ]);

    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $appointment->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->limpeza->id,
        'price' => 300.0,
        'commission_value' => 10,
        'amount' => 30.0,
        'period' => '2026-07',
    ]);

    expect(exportDataRows(exportPeriodFor($this->admin, null, '2026-08'), 'extrato'))->toBe([]);
});

// ─── Competência ausente ────────────────────────────────────────────────────

it('exporta o mês corrente da clínica quando a competência não é informada', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-15 12:00', 'UTC'));

    $export = exportPeriodFor($this->admin, null, null);

    expect($export->filename)->toBe('relatorio-financeiro-2026-09.csv')
        ->and(exportBlocks($export)['resumo'])->toContain('Competência;09/2026');
});

describe('clínica que não remunera por comissão', function (): void {
    beforeEach(function (): void {
        $this->semComissao = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo', 'uses_commission' => false]);
        $this->gestora = exportMember($this->semComissao->id, 'admin', 'Helena Gestora');
        $this->igor = exportMember($this->semComissao->id, 'professional', 'Igor Massagista');
        $this->julia = exportMember($this->semComissao->id, 'professional', 'Júlia Podóloga');

        $this->drenagem = exportProcedure($this->semComissao->id, 'Drenagem Linfática');
        $this->peeling = exportProcedure($this->semComissao->id, 'Peeling');

        app(PermissionRegistrar::class)->setPermissionsTeamId($this->semComissao->id);
    });

    $local = fn (string $moment): CarbonImmutable => CarbonImmutable::parse($moment, 'America/Sao_Paulo');

    it('não escreve linha de comissão em parte alguma do arquivo e mantém faturamento bruto e resultado líquido no resumo', function () use ($local): void {
        exportVisit($this->semComissao, $this->igor, $this->drenagem, 300.0, $local('2026-05-04 09:00'));

        $export = exportPeriodFor($this->gestora, null, '2026-05');

        expect(exportBlocks($export)['resumo'])->toBe([
            'Relatório financeiro',
            'Competência;05/2026',
            'Profissional;Todos',
            'Faturamento bruto;300,00',
            'Resultado líquido;300,00',
        ])->and($export->contents)->not->toContain('omiss');
    });

    it('lista no lugar do extrato um atendimento concluído do mês por linha, em ordem de data', function () use ($local): void {
        exportVisit($this->semComissao, $this->igor, $this->peeling, 150.0, $local('2026-05-20 14:00'));
        exportVisit($this->semComissao, $this->julia, $this->drenagem, 300.0, $local('2026-05-04 09:00'));
        exportVisit($this->semComissao, $this->igor, $this->drenagem, 999.0, $local('2026-05-10 09:00'), AppointmentStatus::Cancelled);
        exportVisit($this->semComissao, $this->igor, $this->drenagem, 888.0, $local('2026-05-12 09:00'), AppointmentStatus::Confirmed);
        exportVisit($this->semComissao, $this->igor, $this->drenagem, 777.0, $local('2026-06-01 09:00'));
        exportVisit($this->semComissao, $this->igor, $this->drenagem, 666.0, $local('2026-04-30 18:00'));

        expect(exportBlocks(exportPeriodFor($this->gestora, null, '2026-05'))['atendimentos'])->toBe([
            'Data;Procedimento;Profissional;Valor cobrado',
            '04/05/2026;Drenagem Linfática;Júlia Podóloga;300,00',
            '20/05/2026;Peeling;Igor Massagista;150,00',
        ]);
    });

    it('lança o atendimento da noite de virada de mês no mês e no dia do calendário da clínica', function (): void {
        exportVisit($this->semComissao, $this->igor, $this->peeling, 150.0, CarbonImmutable::parse('2026-06-01 02:30', 'UTC'));
        exportVisit($this->semComissao, $this->igor, $this->drenagem, 300.0, CarbonImmutable::parse('2026-05-01 02:00', 'UTC'));

        expect(exportDataRows(exportPeriodFor($this->gestora, null, '2026-05'), 'atendimentos'))
            ->toBe(['31/05/2026;Peeling;Igor Massagista;150,00']);
    });

    it('soma nos atendimentos listados exatamente o faturamento bruto do resumo', function (?string $filtro) use ($local): void {
        exportVisit($this->semComissao, $this->igor, $this->drenagem, 120.35, $local('2026-05-04 09:00'));
        exportVisit($this->semComissao, $this->igor, $this->peeling, 89.9, $local('2026-05-15 11:00'));
        exportVisit($this->semComissao, $this->julia, $this->drenagem, 300.0, $local('2026-05-22 16:00'));

        $export = exportPeriodFor($this->gestora, $filtro === null ? null : $this->{$filtro}->id, '2026-05');

        $cents = fn (string $money): int => (int) round(((float) str_replace(',', '.', $money)) * 100);
        $listed = array_sum(array_map(
            fn (string $row): int => $cents(substr($row, strrpos($row, ';') + 1)),
            exportDataRows($export, 'atendimentos'),
        ));
        $gross = collect(exportBlocks($export)['resumo'])->first(fn (string $line): bool => str_starts_with($line, 'Faturamento bruto;'));

        expect($listed)->toBeGreaterThan(0)
            ->and($listed)->toBe($cents(substr($gross, strlen('Faturamento bruto;'))));
    })->with(['clínica inteira' => null, 'profissional filtrado' => 'igor']);

    it('não lista atendimento de outra clínica nem revela o nome do profissional dela pedido pelo uuid', function () use ($local): void {
        $outra = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo', 'uses_commission' => false]);
        $deFora = exportMember($outra->id, 'professional', 'Diana Intrusa');
        exportVisit($outra, $deFora, exportProcedure($outra->id, 'Drenagem Intrusa'), 900.0, $local('2026-05-04 09:00'));

        $export = exportPeriodFor($this->gestora, $deFora->id, '2026-05');

        expect(exportDataRows($export, 'atendimentos'))->toBe([])
            ->and(exportBlocks($export)['resumo'])->toContain('Profissional;Profissional não encontrado')
            ->and($export->contents)->not->toContain('Diana Intrusa')
            ->not->toContain('Drenagem Intrusa');
    });

    it('marca no atendimento o procedimento excluído do catálogo e o profissional desligado', function () use ($local): void {
        exportVisit($this->semComissao, $this->igor, $this->drenagem, 300.0, $local('2026-05-04 09:00'));

        $this->drenagem->delete();
        $this->igor->delete();

        expect(exportDataRows(exportPeriodFor($this->gestora, null, '2026-05'), 'atendimentos'))
            ->toBe(['04/05/2026;Drenagem Linfática (excluído do catálogo);Igor Massagista (desligado);300,00']);
    });

    it('mantém a observação do período vazio e escreve os atendimentos só com o cabeçalho', function (): void {
        $blocks = exportBlocks(exportPeriodFor($this->gestora, null, '2026-05'));

        expect($blocks['resumo'])->toContain('Observação;Nenhum atendimento concluído neste período.')
            ->and($blocks['atendimentos'])->toBe(['Data;Procedimento;Profissional;Valor cobrado']);
    });
});
