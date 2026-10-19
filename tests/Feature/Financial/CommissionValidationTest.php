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
| Validação de entrada do módulo financeiro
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

beforeEach(function (): void {
    $this->indexUrl = '/api/v1/commissions';
    $this->closeUrl = '/api/v1/commissions/close';

    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->admin->assignRole('admin');

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->professional->assignRole('professional');
});

// ─── GET /commissions — period inválido ─────────────────────────────────────

it('devolve 422 na listagem quando o mês do period está fora da faixa de 01 a 12', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson($this->indexUrl.'?period=2026-13')
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['period']]);
});

// ─── POST /commissions/close — period ───────────────────────────────────────

/**
 * A comissão aberta gravada no mesmo período é o que separa a recusa de
 * formato da recusa "sem atendimentos no período": sem ela, o fechamento
 * devolveria 422 pelo Service mesmo que a validação tivesse deixado passar.
 */
it('devolve 422 no fechamento quando o mês do period está fora da faixa de 01 a 12, sem marcar como paga a comissão aberta dele', function (): void {
    $commission = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
        'period' => '2026-13',
        'status' => CommissionStatus::Open,
    ]);

    Passport::actingAs($this->admin);

    $this->postJson($this->closeUrl, ['period' => '2026-13'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.period.0', 'O período deve estar no formato YYYY-MM (ex.: 2026-05).');

    expect($commission->fresh()->status)->toBe(CommissionStatus::Open);
});

it('devolve 422 no fechamento quando o period é omitido', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson($this->closeUrl, [])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['period']]);
});
