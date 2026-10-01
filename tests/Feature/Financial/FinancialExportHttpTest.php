<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\CommissionType;
use App\Enums\OnboardingStep;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const EXPORT_URL = '/api/v1/financial/export';

const EXPORT_BOM = "\xEF\xBB\xBF";

function exportHttpMember(string $clinicId, string $role, ?string $name = null): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(array_filter([
        'clinic_id' => $clinicId,
        'name' => $name,
        'is_active' => true,
    ]));
    $user->assignRole($role);

    return $user;
}

function exportHttpSale(Clinic $clinic, User $professional, Procedure $procedure, float $price, string $localMoment): Commission
{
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
    ]);
}

function exportHttpBody(TestResponse $response): string
{
    $contents = (string) $response->getContent();

    return str_starts_with($contents, EXPORT_BOM) ? substr($contents, 3) : $contents;
}

/** @return list<string> */
function exportHttpLines(TestResponse $response): array
{
    return explode("\r\n", rtrim(exportHttpBody($response), "\r\n"));
}

function exportHttpFilename(TestResponse $response): ?string
{
    $disposition = $response->headers->get('Content-Disposition') ?? '';

    return preg_match('/filename="?([^";]+)"?/', $disposition, $matches) === 1
        ? $matches[1]
        : null;
}

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-05-20 12:00:00');

    $this->clinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->otherClinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);

    $this->owner = exportHttpMember($this->clinic->id, 'owner', 'Otávio Dono');
    $this->admin = exportHttpMember($this->clinic->id, 'admin', 'Ana Gestora');
    $this->professional = exportHttpMember($this->clinic->id, 'professional', 'Bruno Esteticista');
    $this->colleague = exportHttpMember($this->clinic->id, 'professional', 'Carla Fisioterapeuta');
    $this->receptionist = exportHttpMember($this->clinic->id, 'receptionist', 'Rita Recepção');

    $this->otherProfessional = exportHttpMember($this->otherClinic->id, 'professional', 'Zelda de Outra Clínica');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->limpeza = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Limpeza de Pele']);
    $this->massagem = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Massagem Relaxante']);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

// ─── Quem pode baixar o relatório ───────────────────────────────────────────

it('entrega o download a quem enxerga o financeiro da clínica', function (string $actor): void {
    Passport::actingAs($this->{$actor});

    $this->get(EXPORT_URL.'?period=2026-05')->assertOk();
})->with(['owner', 'admin']);

it('recusa o download a papel autenticado sem a visão do financeiro da clínica', function (string $actor): void {
    Passport::actingAs($this->{$actor});

    $this->get(EXPORT_URL.'?period=2026-05')
        ->assertForbidden()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'FORBIDDEN');
})->with(['professional', 'receptionist']);

it('devolve o envelope de erro em JSON, e não um CSV, ao recusar o download', function (): void {
    Passport::actingAs($this->professional);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertForbidden();

    expect($response->headers->get('Content-Type'))->toContain('application/json')
        ->and($response->headers->get('Content-Disposition'))->toBeNull()
        ->and((string) $response->getContent())->not->toStartWith(EXPORT_BOM);
});

it('exige autenticação para baixar o relatório', function (): void {
    $this->get(EXPORT_URL.'?period=2026-05')
        ->assertUnauthorized()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'UNAUTHENTICATED');
});

it('recusa o download enquanto o cadastro da clínica não termina', function (): void {
    $pending = Clinic::factory()->create([
        'timezone' => 'America/Sao_Paulo',
        'onboarding_step' => OnboardingStep::ClinicSetup,
        'onboarding_completed_at' => null,
    ]);

    Passport::actingAs(exportHttpMember($pending->id, 'owner'));

    $this->get(EXPORT_URL.'?period=2026-05')
        ->assertForbidden()
        ->assertJsonPath('code', 'ONBOARDING_INCOMPLETE')
        ->assertJsonPath('onboarding_step', OnboardingStep::ClinicSetup->value);
});

// ─── Filtros recusados antes de virar arquivo ───────────────────────────────

it('recusa competência fora do formato YYYY-MM', function (string $period): void {
    Passport::actingAs($this->admin);

    $this->get(EXPORT_URL.'?period='.$period)
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['period']]);
})->with([
    'mês inexistente' => '2026-13',
    'mês zero' => '2026-00',
    'só o ano' => '2026',
    'texto' => 'abc',
    'ordem invertida' => '05-2026',
    'dia a mais' => '2026-05-01',
]);

it('recusa professional_id que não é uuid', function (): void {
    Passport::actingAs($this->admin);

    $this->get(EXPORT_URL.'?period=2026-05&professional_id=nao-e-uuid')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['professional_id']]);
});

it('não recusa o uuid de profissional de outra clínica: entrega o arquivo com o recorte vazio', function (): void {
    exportHttpSale($this->otherClinic, $this->otherProfessional, Procedure::factory()->create([
        'clinic_id' => $this->otherClinic->id,
        'name' => 'Procedimento da Outra Clínica',
    ]), 500.0, '2026-05-08 09:00');

    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05&professional_id='.$this->otherProfessional->id)->assertOk();

    expect(exportHttpBody($response))
        ->not->toContain('Zelda de Outra Clínica')
        ->not->toContain('Procedimento da Outra Clínica')
        ->and(exportHttpLines($response))->not->toContain('Faturamento bruto;500,00');
});

// ─── Como o arquivo chega ao navegador ──────────────────────────────────────

it('anuncia o corpo como CSV em UTF-8', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('text/csv; charset=utf-8');
});

it('entrega o arquivo como anexo, e não para exibição no navegador', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();

    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment');
});

it('entrega o nome do arquivo sem aspas, do jeito que o navegador o salva', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();

    expect($response->headers->get('Content-Disposition'))
        ->toBe('attachment; filename=relatorio-financeiro-2026-05.csv');
});

it('anuncia no nome do arquivo a competência baixada', function (string $period): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period='.$period)->assertOk();

    expect(exportHttpFilename($response))->toBe("relatorio-financeiro-{$period}.csv");
})->with(['2026-05', '2026-12', '2025-01']);

it('nomeia o arquivo com o mês corrente da clínica quando nenhuma competência é pedida', function (): void {
    CarbonImmutable::setTestNow('2026-05-31 12:00:00');

    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL)->assertOk();

    expect(exportHttpFilename($response))->toBe('relatorio-financeiro-2026-05.csv');
});

it('abre o corpo da resposta com o BOM UTF-8 que a planilha precisa para ler os acentos', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();

    expect(substr((string) $response->getContent(), 0, 3))->toBe(EXPORT_BOM);
});

it('não repete o BOM depois do primeiro byte do arquivo', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();

    expect(substr_count((string) $response->getContent(), EXPORT_BOM))->toBe(1);
});

it('preserva o acento do conteúdo no corpo entregue', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();

    expect(exportHttpBody($response))->toContain('Comissões do período;');
});

it('separa as colunas por ponto e vírgula no arquivo entregue', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();

    expect(exportHttpLines($response))->toContain('Competência;05/2026');
});

it('termina as linhas do arquivo entregue em CRLF', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();

    $body = exportHttpBody($response);

    expect($body)->toEndWith("\r\n")
        ->and(preg_match('/[^\r]\n/', $body))->toBe(0);
});

it('entrega a planilha, e não JSON, no corpo do download', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();

    expect(exportHttpLines($response)[0])->toBe('Relatório financeiro');
});

// ─── O arquivo baixado descreve o recorte pedido ────────────────────────────

it('baixa apenas os atendimentos da competência pedida', function (): void {
    exportHttpSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');
    exportHttpSale($this->clinic, $this->professional, $this->massagem, 700.0, '2026-04-28 09:00');

    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();
    $body = exportHttpBody($response);

    expect(exportHttpLines($response))->toContain('Faturamento bruto;300,00')
        ->and($body)->toContain('Limpeza de Pele')
        ->and($body)->not->toContain('Massagem Relaxante');
});

it('baixa apenas os atendimentos do profissional filtrado', function (): void {
    exportHttpSale($this->clinic, $this->professional, $this->limpeza, 300.0, '2026-05-04 09:00');
    exportHttpSale($this->clinic, $this->colleague, $this->massagem, 150.0, '2026-05-06 10:00');

    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05&professional_id='.$this->colleague->id)->assertOk();
    $body = exportHttpBody($response);

    expect($body)->toContain('Carla Fisioterapeuta')
        ->and($body)->not->toContain('Bruno Esteticista')
        ->and(exportHttpLines($response))->toContain('Faturamento bruto;150,00');
});

it('nomeia no cabeçalho o profissional filtrado do arquivo baixado', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05&professional_id='.$this->colleague->id)->assertOk();

    expect(exportHttpLines($response))->toContain('Profissional;Carla Fisioterapeuta');
});

it('declara o arquivo sem filtro como o da clínica inteira', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();

    expect(exportHttpLines($response))->toContain('Profissional;Todos');
});

it('não vaza no download o atendimento de outra clínica na mesma competência', function (): void {
    exportHttpSale($this->otherClinic, $this->otherProfessional, Procedure::factory()->create([
        'clinic_id' => $this->otherClinic->id,
        'name' => 'Drenagem da Outra Clínica',
    ]), 900.0, '2026-05-11 09:00');

    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();
    $body = exportHttpBody($response);

    expect($body)->not->toContain('Drenagem da Outra Clínica')
        ->and($body)->not->toContain('Zelda de Outra Clínica')
        ->and(exportHttpLines($response))->toContain('Faturamento bruto;0,00');
});

it('baixa a planilha com os blocos vazios, e não um erro, na competência sem movimento', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2025-01')->assertOk();
    $lines = exportHttpLines($response);

    expect($lines)->toContain('Extrato de comissões')
        ->toContain('Faturamento por dia')
        ->toContain('Faturamento por procedimento')
        ->toContain('Faturamento bruto;0,00');
});

it('entrega o CSV com os atendimentos à gestão da clínica que não remunera por comissão', function (): void {
    $semComissao = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo', 'uses_commission' => false]);

    Passport::actingAs(exportHttpMember($semComissao->id, 'owner'));

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('text/csv; charset=utf-8')
        ->and(exportHttpLines($response))->toContain('Atendimentos do período')
        ->not->toContain('Extrato de comissões');
});
