<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\CommissionType;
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

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-05-20 12:00:00');

    $this->clinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);

    $this->admin = exportHttpMember($this->clinic->id, 'admin', 'Ana Gestora');
    $this->professional = exportHttpMember($this->clinic->id, 'professional', 'Bruno Esteticista');
    $this->colleague = exportHttpMember($this->clinic->id, 'professional', 'Carla Fisioterapeuta');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->limpeza = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Limpeza de Pele']);
    $this->massagem = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Massagem Relaxante']);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

// ─── Filtros recusados antes de virar arquivo ───────────────────────────────

it('recusa competência fora do formato YYYY-MM', function (): void {
    Passport::actingAs($this->admin);

    $this->get(EXPORT_URL.'?period=2026-13')
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['period']]);
});

// ─── Como o arquivo chega ao navegador ──────────────────────────────────────

it('anuncia o corpo como CSV em UTF-8', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('text/csv; charset=utf-8');
});

it('entrega o nome do arquivo sem aspas, com a competência baixada e não a corrente, do jeito que o navegador o salva', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2025-01')->assertOk();

    expect($response->headers->get('Content-Disposition'))
        ->toBe('attachment; filename=relatorio-financeiro-2025-01.csv');
});

it('abre o corpo da resposta com o BOM UTF-8 que a planilha precisa para ler os acentos, sem repeti-lo depois', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->get(EXPORT_URL.'?period=2026-05')->assertOk();

    expect(substr((string) $response->getContent(), 0, 3))->toBe(EXPORT_BOM)
        ->and(substr_count((string) $response->getContent(), EXPORT_BOM))->toBe(1);
});

// ─── O arquivo baixado descreve o recorte pedido ────────────────────────────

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
