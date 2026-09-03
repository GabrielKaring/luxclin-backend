<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Services\Financial\CommissionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Recorte concedido a quem lê o financeiro
|--------------------------------------------------------------------------
|
| O que a borda pede e o que o domínio concede não são a mesma coisa: quem não
| enxerga o financeiro da clínica (financial.view-reports) lê apenas o próprio
| repasse, e o professional_id pedido é recolhido em silêncio para o dele — a
| tela do profissional não precisa conhecer a regra. Quem enxerga a clínica
| inteira tem o pedido preservado, inclusive o pedido vazio.
|
| Competência ausente é o mês corrente do calendário da CLÍNICA: às 22h de 31
| de maio em São Paulo o relógio UTC já virou junho, e o relatório do gestor
| não pode trocar de mês por isso.
|
*/

uses(RefreshDatabase::class);

function scopeMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId]);
    $user->assignRole($role);

    return $user;
}

function scopeFreeze(string $moment): void
{
    Carbon::setTestNow(Carbon::parse($moment, 'UTC'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse($moment, 'UTC'));
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->service = app(CommissionService::class);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

// ─── Recolhimento de quem não enxerga o financeiro da clínica ───────────────

it('recolhe o filtro para o próprio ator quando ele não enxerga o financeiro da clínica', function (string $role): void {
    $actor = scopeMember($this->clinic->id, $role);
    $colega = scopeMember($this->clinic->id, 'professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($actor);

    expect($this->service->scopeFor($actor, $colega->id, '2026-05')->professionalId)->toBe($actor->id);
})->with(['professional', 'receptionist']);

it('recolhe o filtro ausente para o próprio ator quando ele não enxerga o financeiro da clínica', function (): void {
    $actor = scopeMember($this->clinic->id, 'professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($actor);

    expect($this->service->scopeFor($actor, null, '2026-05')->professionalId)->toBe($actor->id);
});

it('recolhe para o próprio ator o filtro com uuid de outra clínica', function (): void {
    $actor = scopeMember($this->clinic->id, 'professional');
    $outra = Clinic::factory()->create();
    $deFora = scopeMember($outra->id, 'professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($actor);

    expect($this->service->scopeFor($actor, $deFora->id, '2026-05')->professionalId)->toBe($actor->id);
});

// ─── Pedido preservado para quem enxerga a clínica inteira ──────────────────

it('preserva o profissional pedido por quem enxerga o financeiro da clínica', function (string $role): void {
    $actor = scopeMember($this->clinic->id, $role);
    $profissional = scopeMember($this->clinic->id, 'professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($actor);

    expect($this->service->scopeFor($actor, $profissional->id, '2026-05')->professionalId)
        ->toBe($profissional->id);
})->with(['admin', 'owner']);

it('preserva o pedido sem filtro de quem enxerga o financeiro da clínica', function (): void {
    $actor = scopeMember($this->clinic->id, 'admin');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($actor);

    expect($this->service->scopeFor($actor, null, '2026-05')->professionalId)->toBeNull();
});

// ─── Competência ────────────────────────────────────────────────────────────

it('preserva a competência informada', function (): void {
    $actor = scopeMember($this->clinic->id, 'admin');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($actor);

    expect($this->service->scopeFor($actor, null, '2026-01')->period)->toBe('2026-01');
});

it('assume o mês corrente quando a competência não é informada', function (): void {
    scopeFreeze('2026-05-15 12:00:00');

    $actor = scopeMember($this->clinic->id, 'admin');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($actor);

    expect($this->service->scopeFor($actor, null, null)->period)->toBe('2026-05');
});

it('assume o mês do calendário da clínica, e não o do relógio UTC, quando a competência não é informada', function (): void {
    scopeFreeze('2026-06-01 01:00:00');

    $actor = scopeMember($this->clinic->id, 'admin');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($actor);

    expect($this->service->scopeFor($actor, null, null)->period)->toBe('2026-05');
});

it('assume o mês corrente também para quem só enxerga o próprio repasse', function (): void {
    scopeFreeze('2026-05-31 23:30:00');

    $actor = scopeMember($this->clinic->id, 'professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($actor);

    $scope = $this->service->scopeFor($actor, null, null);

    expect($scope->period)->toBe('2026-05')
        ->and($scope->professionalId)->toBe($actor->id);
});

it('vira a competência no primeiro instante do mês seguinte no calendário da clínica', function (): void {
    scopeFreeze('2026-06-01 03:00:00');

    $actor = scopeMember($this->clinic->id, 'admin');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($actor);

    expect($this->service->scopeFor($actor, null, null)->period)->toBe('2026-06');
});
