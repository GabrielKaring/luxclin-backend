<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;
use Tests\Support\PortalFixtures;

uses(RefreshDatabase::class);

/**
 * A permissão do portal vale para o grupo autenticado inteiro, e não só para a
 * leitura do cadastro: revogá-la tem de fechar também a escrita e o
 * agendamento. O registro fica fora do grupo — é o único caminho para o
 * paciente existir antes de ter papel.
 */
beforeEach(function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');

    PortalFixtures::boot($this);

    $this->appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => Carbon::now()->addDays(3),
        'ends_at' => Carbon::now()->addDays(3)->addMinutes(60),
        'status' => AppointmentStatus::Pending,
    ]);
});

/** Tira a permissão do portal do papel 'client'. */
function revokePortalPermission(): void
{
    app(PermissionRegistrar::class)->setPermissionsTeamId(test()->clinic->id);

    Role::findByName('client', 'api')->revokePermissionTo('patients.view-own-portal');

    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

/**
 * Método, URI e corpo de cada rota autenticada do portal.
 *
 * @return array{0: string, 1: string, 2: array<string, mixed>}
 */
function portalGroupRequest(string $route): array
{
    return match ($route) {
        'profile.show' => ['getJson', '/api/v1/portal/profile', []],
        'profile.update' => ['patchJson', '/api/v1/portal/profile', ['phone' => '(11) 98888-7777']],
        'procedures.index' => ['getJson', '/api/v1/portal/procedures', []],
        'availability' => ['getJson', '/api/v1/portal/availability?professional_id='.test()->professional->id
            .'&procedure_id='.test()->procedure->id
            .'&date='.Carbon::now()->addDays(2)->toDateString(), []],
        'appointments.index' => ['getJson', '/api/v1/portal/appointments', []],
        'appointments.store' => ['postJson', '/api/v1/portal/appointments', [
            'professional_id' => test()->professional->id,
            'procedure_id' => test()->procedure->id,
            'starts_at' => Carbon::now()->addDays(2)->toIso8601String(),
        ]],
        'appointments.cancel' => ['patchJson', '/api/v1/portal/appointments/'.test()->appointment->id.'/cancel', []],
    };
}

const PORTAL_GROUP_ROUTES = [
    'profile.show',
    'profile.update',
    'procedures.index',
    'availability',
    'appointments.index',
    'appointments.store',
    'appointments.cancel',
];

// ─── A permissão fecha o agendamento, não só o cadastro ──────────────────────

it('recusa a criação de agendamento a cliente sem a permissão do portal', function (): void {
    revokePortalPermission();

    Passport::actingAs($this->client->fresh());

    [$method, $uri, $payload] = portalGroupRequest('appointments.store');

    $this->{$method}($uri, $payload)
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');

    expect(Appointment::query()->where('client_id', $this->client->id)->count())->toBe(1);
});

it('recusa o cancelamento de agendamento a cliente sem a permissão do portal', function (): void {
    revokePortalPermission();

    Passport::actingAs($this->client->fresh());

    [$method, $uri, $payload] = portalGroupRequest('appointments.cancel');

    $this->{$method}($uri, $payload)
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');

    expect($this->appointment->fresh()->status)->toBe(AppointmentStatus::Pending);
});

it('recusa a escrita do próprio cadastro a cliente sem a permissão do portal', function (): void {
    $this->client->forceFill(['phone' => '(11) 91111-1111'])->save();

    revokePortalPermission();

    Passport::actingAs($this->client->fresh());

    [$method, $uri, $payload] = portalGroupRequest('profile.update');

    $this->{$method}($uri, $payload)
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');

    expect($this->client->fresh()->phone)->toBe('(11) 91111-1111');
});

it('recusa toda rota autenticada do portal a cliente sem a permissão', function (string $route): void {
    revokePortalPermission();

    Passport::actingAs($this->client->fresh());

    [$method, $uri, $payload] = portalGroupRequest($route);

    $this->{$method}($uri, $payload)
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
})->with(PORTAL_GROUP_ROUTES);

it('mantém aberta ao cliente com a permissão toda rota autenticada do portal', function (string $route): void {
    Passport::actingAs($this->client);

    [$method, $uri, $payload] = portalGroupRequest($route);

    $response = $this->{$method}($uri, $payload);

    expect($response->getStatusCode())->not->toBe(403);
})->with(PORTAL_GROUP_ROUTES);

// ─── Registro fora do grupo ──────────────────────────────────────────────────

it('mantém o registro público mesmo com a permissão revogada do papel client', function (): void {
    PassportProxyClient::configure();

    revokePortalPermission();

    $this->postJson('/api/v1/portal/register', [
        'clinic_id' => $this->clinic->id,
        'name' => 'Carla Nunes',
        'email' => 'carla.registro@exemplo.com',
        'cpf' => '39053344705',
        'phone' => '(11) 91111-1111',
        'password' => 'SenhaForte#2026',
        'password_confirmation' => 'SenhaForte#2026',
    ])->assertCreated();

    $this->assertDatabaseHas('users', [
        'email' => 'carla.registro@exemplo.com',
        'clinic_id' => $this->clinic->id,
    ]);
});
