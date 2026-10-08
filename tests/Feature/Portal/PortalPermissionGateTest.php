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

// ─── A permissão fecha o agendamento, não só o cadastro ──────────────────────

it('recusa a criação de agendamento a cliente sem a permissão do portal', function (): void {
    revokePortalPermission();

    Passport::actingAs($this->client->fresh());

    $this->postJson('/api/v1/portal/appointments', [
        'professional_id' => $this->professional->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => Carbon::now()->addDays(2)->toIso8601String(),
    ])
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');

    expect(Appointment::query()->where('client_id', $this->client->id)->count())->toBe(1);
});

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
