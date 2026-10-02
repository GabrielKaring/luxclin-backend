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
use App\Services\Pdf\Contracts\PdfRendererInterface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakePdfRenderer;

uses(RefreshDatabase::class);

const FINANCIAL_PDF_URL = '/api/v1/financial/export';

const FINANCIAL_PDF_PER_MINUTE = 5;

const FINANCIAL_PDF_COMMISSION_REFUSAL = 'O relatório em PDF está disponível apenas para clínica que não trabalha com comissão.';

function financialPdfMember(string $clinicId, string $role, string $name): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, 'name' => $name, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function financialPdfVisit(Clinic $clinic, User $professional, Procedure $procedure, float $price, string $localMoment, AppointmentStatus $status = AppointmentStatus::Completed): Appointment
{
    $startsAt = CarbonImmutable::parse($localMoment, $clinic->timezone)->utc();

    return Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addMinutes(30),
        'status' => $status,
        'price' => $price,
    ]);
}

/** @return array<string, list<string>> */
function financialPdfCsvBlocks(TestResponse $response): array
{
    $titles = [
        'Extrato de comissões' => 'extrato',
        'Atendimentos do período' => 'atendimentos',
        'Faturamento por dia' => 'dia',
        'Faturamento por procedimento' => 'procedimento',
    ];

    $blocks = ['resumo' => [], 'extrato' => [], 'atendimentos' => [], 'dia' => [], 'procedimento' => []];
    $current = 'resumo';
    $body = ltrim((string) $response->getContent(), "\xEF\xBB\xBF");

    foreach (explode("\r\n", rtrim($body, "\r\n")) as $line) {
        if ($line === '') {
            continue;
        }

        if (isset($titles[$line])) {
            $current = $titles[$line];

            continue;
        }

        $blocks[$current][] = $line;
    }

    foreach (['extrato', 'atendimentos', 'dia', 'procedimento'] as $table) {
        $blocks[$table] = array_slice($blocks[$table], 1);
    }

    return $blocks;
}

function financialPdfPlainMoney(string $brl): string
{
    return str_replace(['R$ ', '.'], '', $brl);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-10 12:00:00', 'UTC'));

    $this->renderer = new FakePdfRenderer;
    $this->app->instance(PdfRendererInterface::class, $this->renderer);

    $this->clinic = Clinic::factory()->create(['name' => 'Clínica Serena', 'timezone' => 'America/Sao_Paulo', 'uses_commission' => false]);
    $this->gestora = financialPdfMember($this->clinic->id, 'admin', 'Helena Gestora');
    $this->igor = financialPdfMember($this->clinic->id, 'professional', 'Igor Massagista');
    $this->julia = financialPdfMember($this->clinic->id, 'professional', 'Júlia Podóloga');

    $this->drenagem = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Drenagem Linfática']);
    $this->peeling = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Peeling']);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
});

describe('GET /api/v1/financial/export?format=pdf — clínica sem comissão', function (): void {
    it('entrega o relatório como anexo PDF nomeado pela competência', function (): void {
        Passport::actingAs($this->gestora);

        $response = $this->get(FINANCIAL_PDF_URL.'?period=2026-05&format=pdf')->assertOk();

        expect($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename=relatorio-financeiro-2026-05.pdf')
            ->and($response->getContent())->toBe(FakePdfRenderer::CONTENTS)
            ->and($this->renderer->renders())->toHaveCount(1)
            ->and($this->renderer->renders()[0]['view'])->toBe('pdf.financial-report');
    });

    it('traz no PDF o mesmo resumo, atendimentos e faturamentos do CSV do mesmo período e filtro', function (?string $filtro, int $atendimentos): void {
        financialPdfVisit($this->clinic, $this->igor, $this->drenagem, 1250.5, '2026-05-04 09:00');
        financialPdfVisit($this->clinic, $this->julia, $this->peeling, 89.9, '2026-05-15 11:00');
        financialPdfVisit($this->clinic, $this->igor, $this->peeling, 150.0, '2026-05-20 14:00');
        financialPdfVisit($this->clinic, $this->igor, $this->drenagem, 999.0, '2026-05-22 10:00', AppointmentStatus::Cancelled);
        financialPdfVisit($this->clinic, $this->igor, $this->drenagem, 777.0, '2026-06-01 09:00');

        Passport::actingAs($this->gestora);
        $query = '?period=2026-05'.($filtro === null ? '' : '&professional_id='.$this->{$filtro}->id);

        $csv = financialPdfCsvBlocks($this->get(FINANCIAL_PDF_URL.$query)->assertOk());
        $this->get(FINANCIAL_PDF_URL.$query.'&format=pdf')->assertOk();
        $pdf = $this->renderer->lastData();

        expect($pdf['clinic']['name'])->toBe('Clínica Serena')
            ->and($pdf['period'])->toBe('05/2026')
            ->and($pdf['notice'])->toBeNull()
            ->and($pdf['appointments'])->toHaveCount($atendimentos)
            ->and($csv['resumo'])->toContain('Profissional;'.$pdf['professional'])
            ->toContain('Faturamento bruto;'.financialPdfPlainMoney($pdf['summary']['gross_revenue']))
            ->toContain('Resultado líquido;'.financialPdfPlainMoney($pdf['summary']['net_profit']))
            ->and(array_map(
                fn (array $row): string => implode(';', [$row['date'], $row['procedure'], $row['professional'], financialPdfPlainMoney($row['price'])]),
                $pdf['appointments'],
            ))->toBe($csv['atendimentos'])
            ->and(array_map(
                fn (array $row): string => $row['date'].';'.financialPdfPlainMoney($row['revenue']),
                $pdf['daily_revenue'],
            ))->toBe($csv['dia'])
            ->and(array_map(
                fn (array $row): string => implode(';', [$row['name'], financialPdfPlainMoney($row['revenue']), $row['appointments_count']]),
                $pdf['procedures'],
            ))->toBe($csv['procedimento']);
    })->with([
        'clínica inteira' => [null, 3],
        'profissional filtrado' => ['igor', 2],
    ]);

    it('traz no CSV e no PDF do mês com comissão gravada as comissões no resumo e o extrato no lugar dos atendimentos', function (): void {
        $visita = financialPdfVisit($this->clinic, $this->igor, $this->drenagem, 1000.0, '2026-05-04 09:00');
        financialPdfVisit($this->clinic, $this->julia, $this->peeling, 200.0, '2026-05-06 10:00');
        Commission::factory()->create([
            'clinic_id' => $this->clinic->id,
            'appointment_id' => $visita->id,
            'professional_id' => $this->igor->id,
            'procedure_id' => $this->drenagem->id,
            'period' => '2026-05',
            'commission_type' => CommissionType::Percentage,
            'commission_value' => 10,
            'price' => 1000.0,
            'amount' => 100.0,
            'status' => CommissionStatus::Open,
        ]);

        Passport::actingAs($this->gestora);

        $csvResponse = $this->get(FINANCIAL_PDF_URL.'?period=2026-05')->assertOk();
        $csv = financialPdfCsvBlocks($csvResponse);
        $this->get(FINANCIAL_PDF_URL.'?period=2026-05&format=pdf')->assertOk();
        $pdf = $this->renderer->lastData();
        $html = view('pdf.financial-report', $pdf)->render();

        expect($csv['resumo'])->toContain('Faturamento bruto;1200,00')
            ->toContain('Comissões do período;100,00')
            ->toContain('Comissões pagas;0,00')
            ->toContain('Comissões em aberto;100,00')
            ->toContain('Resultado líquido;1100,00')
            ->and($csv['extrato'])->toBe(['04/05/2026;Drenagem Linfática;Igor Massagista;1000,00;10%;100,00'])
            ->and($csvResponse->getContent())->not->toContain('Atendimentos do período')
            ->and(array_map(
                fn (array $row): string => implode(';', [$row['date'], $row['procedure'], $row['professional'], financialPdfPlainMoney($row['price']), $row['agreed_commission'], financialPdfPlainMoney($row['amount'])]),
                $pdf['commissions'],
            ))->toBe($csv['extrato'])
            ->and(financialPdfPlainMoney($pdf['summary']['net_profit']))->toBe('1100,00')
            ->and($html)->toContain('Comissões do período')
            ->toContain('Comissões pagas')
            ->toContain('Comissões em aberto')
            ->toContain('Extrato de comissões')
            ->toContain('Comissão combinada')
            ->toContain('Valor creditado')
            ->not->toContain('Atendimentos do período');
    });

    it('mantém o formato com comissão no mês com histórico ao filtrar o profissional que não tem comissão gravada nele', function (): void {
        $visita = financialPdfVisit($this->clinic, $this->igor, $this->drenagem, 1000.0, '2026-05-04 09:00');
        financialPdfVisit($this->clinic, $this->julia, $this->peeling, 200.0, '2026-05-06 10:00');
        Commission::factory()->create([
            'clinic_id' => $this->clinic->id,
            'appointment_id' => $visita->id,
            'professional_id' => $this->igor->id,
            'procedure_id' => $this->drenagem->id,
            'period' => '2026-05',
            'price' => 1000.0,
            'amount' => 100.0,
        ]);

        Passport::actingAs($this->gestora);
        $query = '?period=2026-05&professional_id='.$this->julia->id;

        $csvResponse = $this->get(FINANCIAL_PDF_URL.$query)->assertOk();
        $csv = financialPdfCsvBlocks($csvResponse);
        $this->get(FINANCIAL_PDF_URL.$query.'&format=pdf')->assertOk();
        $html = view('pdf.financial-report', $this->renderer->lastData())->render();

        expect($csv['resumo'])->toContain('Faturamento bruto;200,00')
            ->toContain('Comissões do período;0,00')
            ->toContain('Resultado líquido;200,00')
            ->and($csv['extrato'])->toBe([])
            ->and($csvResponse->getContent())->toContain('Extrato de comissões')
            ->not->toContain('Atendimentos do período')
            ->and($html)->toContain('Extrato de comissões')
            ->not->toContain('Atendimentos do período');
    });

    it('mantém o PDF sem comissão e com os atendimentos no mês sem comissão gravada, mesmo com comissão em outro mês', function (): void {
        $visita = financialPdfVisit($this->clinic, $this->igor, $this->drenagem, 1000.0, '2026-04-04 09:00');
        financialPdfVisit($this->clinic, $this->julia, $this->peeling, 200.0, '2026-05-06 10:00');
        Commission::factory()->create([
            'clinic_id' => $this->clinic->id,
            'appointment_id' => $visita->id,
            'professional_id' => $this->igor->id,
            'procedure_id' => $this->drenagem->id,
            'period' => '2026-04',
            'price' => 1000.0,
            'amount' => 100.0,
        ]);

        Passport::actingAs($this->gestora);

        $this->get(FINANCIAL_PDF_URL.'?period=2026-05&format=pdf')->assertOk();
        $pdf = $this->renderer->lastData();
        $html = view('pdf.financial-report', $pdf)->render();

        expect($pdf['appointments'])->toHaveCount(1)
            ->and($pdf['summary']['net_profit'])->toBe($pdf['summary']['gross_revenue'])
            ->and($html)->toContain('Atendimentos do período')
            ->not->toContain('omiss');
    });

    it('gera o PDF do período sem atendimento com a mesma observação do CSV', function (): void {
        Passport::actingAs($this->gestora);

        $csv = financialPdfCsvBlocks($this->get(FINANCIAL_PDF_URL.'?period=2026-05')->assertOk());
        $this->get(FINANCIAL_PDF_URL.'?period=2026-05&format=pdf')->assertOk();
        $pdf = $this->renderer->lastData();

        expect($pdf['notice'])->toBe('Nenhum atendimento concluído neste período.')
            ->and($csv['resumo'])->toContain('Observação;'.$pdf['notice'])
            ->and($pdf['appointments'])->toBe([])
            ->and($pdf['daily_revenue'])->toBe([]);
    });

    it('não revela no PDF o nome do profissional de outra clínica pedido pelo uuid', function (): void {
        $outra = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo', 'uses_commission' => false]);
        $intrusa = financialPdfMember($outra->id, 'professional', 'Diana Intrusa');
        financialPdfVisit($outra, $intrusa, Procedure::factory()->create(['clinic_id' => $outra->id, 'name' => 'Drenagem Intrusa']), 900.0, '2026-05-04 09:00');
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

        Passport::actingAs($this->gestora);

        $this->get(FINANCIAL_PDF_URL.'?period=2026-05&format=pdf&professional_id='.$intrusa->id)->assertOk();
        $pdf = $this->renderer->lastData();

        expect($pdf['professional'])->toBe('Profissional não encontrado')
            ->and($pdf['appointments'])->toBe([])
            ->and(json_encode($pdf, JSON_UNESCAPED_UNICODE))->not->toContain('Diana Intrusa')
            ->not->toContain('Drenagem Intrusa');
    });

    it('gera um PDF de verdade pelo renderizador registrado, com e sem movimento', function (bool $comMovimento): void {
        $this->app->forgetInstance(PdfRendererInterface::class);

        if ($comMovimento) {
            financialPdfVisit($this->clinic, $this->igor, $this->drenagem, 300.0, '2026-05-04 09:00');
        }

        Passport::actingAs($this->gestora);

        expect($this->get(FINANCIAL_PDF_URL.'?period=2026-05&format=pdf')->assertOk()->getContent())->toStartWith('%PDF');
    })->with(['com movimento' => true, 'sem movimento' => false]);

    it('recusa com 429 o PDF além do limite por minuto do usuário', function (): void {
        Passport::actingAs($this->gestora);

        foreach (range(1, FINANCIAL_PDF_PER_MINUTE) as $_) {
            $this->get(FINANCIAL_PDF_URL.'?period=2026-05&format=pdf')->assertOk();
        }

        $this->getJson(FINANCIAL_PDF_URL.'?period=2026-05&format=pdf')->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');

        expect($this->renderer->renders())->toHaveCount(FINANCIAL_PDF_PER_MINUTE);
    });
});

describe('GET /api/v1/financial/export — escolha do formato', function (): void {
    it('recusa com 422 em format o PDF da clínica que trabalha com comissão, sem gerar documento', function (): void {
        $comComissao = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo', 'uses_commission' => true]);
        Passport::actingAs(financialPdfMember($comComissao->id, 'owner', 'Otávio Dono'));

        $this->getJson(FINANCIAL_PDF_URL.'?period=2026-05&format=pdf')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.format.0', FINANCIAL_PDF_COMMISSION_REFUSAL);

        expect($this->renderer->renders())->toBe([]);
    });

    it('recusa com 422 de validação o formato fora de csv e pdf', function (string $format): void {
        Passport::actingAs($this->gestora);

        $response = $this->getJson(FINANCIAL_PDF_URL.'?period=2026-05&format='.$format)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['details' => ['format']]);

        expect($response->json('details.format.0'))->not->toBe(FINANCIAL_PDF_COMMISSION_REFUSAL)
            ->and($this->renderer->renders())->toBe([]);
    })->with(['xls', 'PDF']);

    it('entrega com format=csv o mesmo arquivo de quando o formato não é pedido', function (): void {
        $comComissao = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo', 'uses_commission' => true]);
        Passport::actingAs(financialPdfMember($comComissao->id, 'owner', 'Otávio Dono'));

        $padrao = $this->get(FINANCIAL_PDF_URL.'?period=2026-05')->assertOk();
        $explicito = $this->get(FINANCIAL_PDF_URL.'?period=2026-05&format=csv')->assertOk();

        expect($explicito->headers->get('Content-Type'))->toBe('text/csv; charset=utf-8')
            ->and($explicito->headers->get('Content-Disposition'))->toBe('attachment; filename=relatorio-financeiro-2026-05.csv')
            ->and($explicito->getContent())->toBe($padrao->getContent())
            ->and($this->renderer->renders())->toBe([]);
    });
});
