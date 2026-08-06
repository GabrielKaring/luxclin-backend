<?php

declare(strict_types=1);

use App\Enums\CommissionStatus;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Validação de entrada do módulo financeiro (LUX-164, CA 07)
|--------------------------------------------------------------------------
|
| Os filtros do extrato e o período do fechamento são validados quanto ao
| FORMATO no FormRequest, devolvendo 422 com o envelope padrão. Quem pode
| filtrar por quem, e se o profissional filtrado existe, é regra do
| CommissionService: profissional inexistente ou de outra clínica devolve
| 200 com lista vazia, nunca 422.
|
*/

uses(RefreshDatabase::class);

/** Uuid v4 sintaticamente válido que não corresponde a nenhum registro. */
const UNKNOWN_UUID = '9f1c0e2a-4b3d-4f6a-8c1e-2b7d5a9e0f31';

beforeEach(function (): void {
    $this->indexUrl = '/api/v1/commissions';
    $this->closeUrl = '/api/v1/commissions/close';

    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->admin->assignRole('admin');

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->professional->assignRole('professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->otherClinic->id);

    $this->otherProfessional = User::factory()->create(['clinic_id' => $this->otherClinic->id]);
    $this->otherProfessional->assignRole('professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
});

// ─── GET /commissions — period inválido ─────────────────────────────────────

it('devolve 422 na listagem quando o period está fora do formato YYYY-MM', function (string $period): void {
    Passport::actingAs($this->admin);

    $this->getJson($this->indexUrl.'?period='.urlencode($period))
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['period']]);
})->with(['2026/05', 'maio', '2026-5', '05-2026', '2026-05-01']);

it('devolve 422 na listagem quando o mês do period está fora da faixa de 01 a 12', function (string $period): void {
    Passport::actingAs($this->admin);

    $this->getJson($this->indexUrl.'?period='.$period)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
})->with(['2026-13', '2026-00']);

it('devolve 422 na listagem quando o period chega como array', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson($this->indexUrl.'?period[]=2026-05')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

// ─── GET /commissions — professional_id inválido ────────────────────────────

it('devolve 422 na listagem quando o professional_id não é um uuid', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson($this->indexUrl.'?professional_id=abc')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['professional_id']]);
});

it('devolve 422, e não erro de servidor, quando o professional_id chega como array', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson($this->indexUrl.'?professional_id[]='.$this->professional->id)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

// ─── GET /commissions — o que NÃO pode virar 422 ────────────────────────────

it('devolve 200 na listagem quando nenhum filtro é enviado', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson($this->indexUrl)->assertOk();
});

it('devolve 200 na listagem para um period bem formado', function (string $period): void {
    Passport::actingAs($this->admin);

    $this->getJson($this->indexUrl.'?period='.$period)->assertOk();
})->with(['2026-01', '2026-05', '2026-12']);

it('devolve 200 com lista vazia para um professional_id válido que não existe', function (): void {
    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->admin);

    $response = $this->getJson($this->indexUrl.'?professional_id='.UNKNOWN_UUID)->assertOk();

    expect($response->json('data.data'))->toBe([]);
});

it('devolve 200 com lista vazia, e não 422, para um professional_id de outra clínica', function (): void {
    Commission::factory()->create([
        'clinic_id' => $this->otherClinic->id,
        'professional_id' => $this->otherProfessional->id,
    ]);

    Passport::actingAs($this->admin);

    $response = $this->getJson($this->indexUrl.'?professional_id='.$this->otherProfessional->id)->assertOk();

    expect($response->json('data.data'))->toBe([]);
});

it('aplica o filtro de period aceito à listagem', function (): void {
    $inPeriod = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'period' => '2026-05',
    ]);

    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'period' => '2026-06',
    ]);

    Passport::actingAs($this->admin);

    $response = $this->getJson($this->indexUrl.'?period=2026-05')->assertOk();

    expect(collect($response->json('data.data'))->pluck('id')->all())->toBe([$inPeriod->id]);
});

// ─── POST /commissions/close — period ───────────────────────────────────────

/**
 * A comissão aberta gravada no mesmo período é o que separa a recusa de
 * formato da recusa "sem atendimentos no período": sem ela, o fechamento
 * devolveria 422 pelo Service mesmo que a validação tivesse deixado passar.
 */
it('devolve 422 no fechamento quando o mês do period está fora da faixa de 01 a 12', function (string $period): void {
    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'period' => $period,
        'status' => CommissionStatus::Open,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson($this->closeUrl, ['period' => $period])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.period.0', 'O período deve estar no formato YYYY-MM (ex.: 2026-05).');
})->with(['2026-13', '2026-00']);

it('não marca como paga a comissão de um período recusado pela validação de formato', function (): void {
    $commission = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'period' => '2026-13',
        'status' => CommissionStatus::Open,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson($this->closeUrl, ['period' => '2026-13'])->assertUnprocessable();

    expect($commission->fresh()->status)->toBe(CommissionStatus::Open);
});

it('devolve 422 no fechamento quando o period está fora do formato YYYY-MM', function (mixed $period): void {
    Passport::actingAs($this->admin);

    $this->postJson($this->closeUrl, ['period' => $period])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
})->with([
    '2026/05',
    'maio',
    '2026-5',
    fn () => ['2026-05'],
]);

it('devolve 422 no fechamento quando o period é omitido', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson($this->closeUrl, [])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['period']]);
});

it('fecha o período normalmente para um period bem formado', function (): void {
    Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'amount' => 50.00,
        'period' => '2026-05',
        'status' => CommissionStatus::Open,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson($this->closeUrl, ['period' => '2026-05'])
        ->assertOk()
        ->assertJson(['data' => [
            'total_commissions' => 1,
            'total_amount' => 50.0,
            'professionals_count' => 1,
        ]]);
});

it('marca a comissão do período como paga após o fechamento com period bem formado', function (): void {
    $commission = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'period' => '2026-05',
        'status' => CommissionStatus::Open,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson($this->closeUrl, ['period' => '2026-05'])->assertOk();

    expect($commission->fresh()->status)->toBe(CommissionStatus::Paid);
});
