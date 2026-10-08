<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Commission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Acesso ao extrato de comissões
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

    $this->admin = commissionAccessMember($this->clinic->id, 'admin');
    $this->professional = commissionAccessMember($this->clinic->id, 'professional');
    $this->colleague = commissionAccessMember($this->clinic->id, 'professional');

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

// ─── O profissional só enxerga as próprias comissões ─────────────────────────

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

// ─── Isolamento entre clínicas ───────────────────────────────────────────────

it('devolve lista vazia ao admin que filtra por profissional de outra clínica', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/commissions?professional_id='.$this->otherProfessional->id)
        ->assertOk();

    expect(listedCommissionIds($response))->toBe([]);
});

// ─── Visão de gestão (owner/admin) preservada ───────────────────────────────

it('devolve todas as comissões da clínica, e nenhuma de outra, ao papel de gestão sem filtro', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/commissions')->assertOk();

    expect(listedCommissionIds($response))->toBe(
        collect([$this->ownCommission->id, $this->colleagueCommission->id])->sort()->values()->all()
    );
});

it('aplica o filtro por professional_id de um colega para o papel de gestão', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/commissions?professional_id='.$this->colleague->id)
        ->assertOk();

    expect(listedCommissionIds($response))->toBe([$this->colleagueCommission->id]);
});
