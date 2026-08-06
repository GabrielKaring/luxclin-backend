<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Commission;
use App\Models\User;
use App\Services\Financial\CommissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Acesso ao extrato de comissões (LUX-164)
|--------------------------------------------------------------------------
|
| GET /api/v1/commissions é aberto a quem tem financial.view-own-commissions
| (owner, admin e professional). Quem NÃO tem financial.view-reports enxerga
| exclusivamente as próprias comissões — o professional_id recebido é
| ignorado, não recusado. O resumo financeiro e o fechamento do período
| seguem restritos a financial.view-reports (owner e admin).
|
*/

uses(RefreshDatabase::class);

function commissionAccessMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

/** Ids das comissões devolvidas na página, ordenados para comparação estável. */
function listedCommissionIds(TestResponse $response): array
{
    return collect($response->json('data'))
        ->pluck('id')
        ->sort()
        ->values()
        ->all();
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();

    $this->owner = commissionAccessMember($this->clinic->id, 'owner');
    $this->admin = commissionAccessMember($this->clinic->id, 'admin');
    $this->professional = commissionAccessMember($this->clinic->id, 'professional');
    $this->colleague = commissionAccessMember($this->clinic->id, 'professional');
    $this->receptionist = commissionAccessMember($this->clinic->id, 'receptionist');
    $this->client = commissionAccessMember($this->clinic->id, 'client');

    $this->otherProfessional = commissionAccessMember($this->otherClinic->id, 'professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->ownCommission = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->professional->id,
    ]);

    $this->colleagueCommission = Commission::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $this->colleague->id,
    ]);

    $this->otherClinicCommission = Commission::factory()->create([
        'clinic_id' => $this->otherClinic->id,
        'professional_id' => $this->otherProfessional->id,
    ]);
});

// ─── CA 03 — o profissional passou a ter acesso ao próprio extrato ───────────

it('devolve 200 na listagem de comissões para o papel professional', function (): void {
    Passport::actingAs($this->professional);

    $this->getJson('/api/v1/commissions')->assertOk();
});

// ─── CA 04 — o profissional só enxerga as próprias comissões ────────────────

it('devolve ao profissional apenas as próprias comissões quando nenhum filtro é enviado', function (): void {
    Passport::actingAs($this->professional);

    $response = $this->getJson('/api/v1/commissions')->assertOk();

    expect(listedCommissionIds($response))->toBe([$this->ownCommission->id]);
});

it('ignora o professional_id de um colega e devolve ao profissional apenas as próprias comissões', function (): void {
    Passport::actingAs($this->professional);

    $response = $this->getJson('/api/v1/commissions?professional_id='.$this->colleague->id)->assertOk();

    expect(listedCommissionIds($response))->toBe([$this->ownCommission->id]);
});

it('não devolve a comissão do colega ao profissional que filtra pelo id dele', function (): void {
    Passport::actingAs($this->professional);

    $response = $this->getJson('/api/v1/commissions?professional_id='.$this->colleague->id)->assertOk();

    expect(listedCommissionIds($response))->not->toContain($this->colleagueCommission->id);
});

it('devolve lista vazia, e não erro, para o profissional sem nenhuma comissão', function (): void {
    $newcomer = commissionAccessMember($this->clinic->id, 'professional');

    Passport::actingAs($newcomer);

    $response = $this->getJson('/api/v1/commissions')->assertOk();

    expect(listedCommissionIds($response))->toBe([]);
});

// ─── CA 08 — gestão financeira continua fechada ao profissional ─────────────

it('devolve 403 com código FORBIDDEN ao profissional que acessa o resumo financeiro', function (): void {
    Passport::actingAs($this->professional);

    $this->getJson('/api/v1/financial/summary')
        ->assertForbidden()
        ->assertJson(['error' => true, 'code' => 'FORBIDDEN']);
});

it('devolve 403 com código FORBIDDEN ao profissional que tenta fechar o período', function (): void {
    Passport::actingAs($this->professional);

    $this->postJson('/api/v1/commissions/close', ['period' => now()->format('Y-m')])
        ->assertForbidden()
        ->assertJson(['error' => true, 'code' => 'FORBIDDEN']);
});

// ─── Papéis sem financial.view-own-commissions seguem barrados ──────────────

it('devolve 403 na listagem de comissões para papel sem a permissão', function (string $role): void {
    Passport::actingAs($this->{$role});

    $this->getJson('/api/v1/commissions')
        ->assertForbidden()
        ->assertJson(['error' => true, 'code' => 'FORBIDDEN']);
})->with(['receptionist', 'client']);

// ─── CA 09 — isolamento entre clínicas ──────────────────────────────────────

it('não devolve comissão de outra clínica na listagem sem filtro', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/commissions')->assertOk();

    expect(listedCommissionIds($response))->not->toContain($this->otherClinicCommission->id);
});

it('devolve lista vazia ao admin que filtra por profissional de outra clínica', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/commissions?professional_id='.$this->otherProfessional->id)
        ->assertOk();

    expect(listedCommissionIds($response))->toBe([]);
});

it('devolve ao profissional apenas as próprias comissões quando ele filtra por profissional de outra clínica', function (): void {
    Passport::actingAs($this->professional);

    $response = $this->getJson('/api/v1/commissions?professional_id='.$this->otherProfessional->id)
        ->assertOk();

    expect(listedCommissionIds($response))->toBe([$this->ownCommission->id]);
});

// ─── Visão de gestão (owner/admin) preservada ───────────────────────────────

it('devolve todas as comissões da clínica ao papel de gestão sem filtro', function (string $role): void {
    Passport::actingAs($this->{$role});

    $response = $this->getJson('/api/v1/commissions')->assertOk();

    expect(listedCommissionIds($response))->toBe(
        collect([$this->ownCommission->id, $this->colleagueCommission->id])->sort()->values()->all()
    );
})->with(['owner', 'admin']);

it('aplica o filtro por professional_id de um colega para o papel de gestão', function (string $role): void {
    Passport::actingAs($this->{$role});

    $response = $this->getJson('/api/v1/commissions?professional_id='.$this->colleague->id)
        ->assertOk();

    expect(listedCommissionIds($response))->toBe([$this->colleagueCommission->id]);
})->with(['owner', 'admin']);

// ─── Regra no Service, sem passar pelo ciclo HTTP ───────────────────────────

it('força o professional_id para o próprio id quando o ator não tem a visão de gestão', function (): void {
    Passport::actingAs($this->professional);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $result = app(CommissionService::class)->list($this->professional, $this->colleague->id);

    expect($result->commissions->pluck('id')->all())->toBe([$this->ownCommission->id]);
});

it('respeita o professional_id informado quando o ator tem a visão de gestão', function (): void {
    Passport::actingAs($this->admin);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $result = app(CommissionService::class)->list($this->admin, $this->colleague->id);

    expect($result->commissions->pluck('id')->all())->toBe([$this->colleagueCommission->id]);
});
