<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const PROFILE_SHOW_ENDPOINT = '/api/v1/portal/profile';

/**
 * O cliente do portal lê o próprio cadastro para abrir a tela de perfil já
 * preenchida. O alvo é sempre o usuário autenticado: não há id na entrada.
 */
beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->client = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
        'name' => 'Carla Nunes',
        'email' => 'carla.nunes@exemplo.com',
        'phone' => '(11) 91111-1111',
    ]);
    $this->client->assignRole('client');
});

/** Cria um usuário com o papel informado, na clínica indicada (padrão: a do teste). */
function portalReaderWithRole(string $role, ?Clinic $clinic = null, array $attributes = []): User
{
    $clinic ??= test()->clinic;

    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create([
        'clinic_id' => $clinic->id,
        'is_active' => true,
        ...$attributes,
    ]);
    $user->assignRole($role);

    return $user;
}

// ─── Leitura do próprio cadastro ─────────────────────────────────────────────

it('devolve o cadastro do cliente autenticado com o telefone atual preenchido e apenas id, nome, e-mail e telefone, sem senha, cpf, clínica nem cadastro clínico', function (): void {
    $this->client->forceFill([
        'cpf' => '39053344705',
        'birth_date' => '1990-05-10',
        'notes' => 'observação interna',
    ])->save();

    Passport::actingAs($this->client->fresh());

    $response = $this->getJson(PROFILE_SHOW_ENDPOINT);

    $response->assertOk()
        ->assertJsonPath('data.id', $this->client->id)
        ->assertJsonPath('data.name', 'Carla Nunes')
        ->assertJsonPath('data.email', 'carla.nunes@exemplo.com')
        ->assertJsonPath('data.phone', '(11) 91111-1111')
        ->assertJsonMissingPath('data.password')
        ->assertJsonMissingPath('data.cpf')
        ->assertJsonMissingPath('data.birth_date')
        ->assertJsonMissingPath('data.notes')
        ->assertJsonMissingPath('data.clinic_id');

    expect(array_keys($response->json('data')))
        ->toEqualCanonicalizing(['id', 'name', 'email', 'phone']);
});

it('devolve phone nulo para quem ainda não tem telefone cadastrado', function (): void {
    $this->client->forceFill(['phone' => null])->save();

    Passport::actingAs($this->client->fresh());

    $response = $this->getJson(PROFILE_SHOW_ENDPOINT)->assertOk();

    $response->assertJsonPath('data.phone', null);

    expect($response->json('data'))->toHaveKey('phone');
});

// ─── Alvo fixo: o próprio usuário autenticado ────────────────────────────────

it('ignora id de outro cliente enviado na query string', function (): void {
    $outroCliente = portalReaderWithRole('client', attributes: [
        'name' => 'Bruno Lima',
        'phone' => '(11) 92222-2222',
    ]);

    Passport::actingAs($this->client);

    $this->getJson(PROFILE_SHOW_ENDPOINT.'?id='.$outroCliente->id.'&user_id='.$outroCliente->id)
        ->assertOk()
        ->assertJsonPath('data.id', $this->client->id)
        ->assertJsonPath('data.name', 'Carla Nunes')
        ->assertJsonPath('data.phone', '(11) 91111-1111');
});

it('devolve o próprio cadastro sem vazar dado de cliente de outra clínica', function (): void {
    $outraClinica = Clinic::factory()->create();
    $forasteiro = portalReaderWithRole('client', $outraClinica, [
        'name' => 'Dora Prado',
        'email' => 'dora.prado@exemplo.com',
        'phone' => '(21) 94444-4444',
    ]);

    Passport::actingAs($this->client);

    $response = $this->getJson(PROFILE_SHOW_ENDPOINT)->assertOk();

    $response->assertJsonPath('data.id', $this->client->id);

    expect($response->json('data'))->not->toContain($forasteiro->id)
        ->and($response->json('data'))->not->toContain('dora.prado@exemplo.com')
        ->and($response->json('data'))->not->toContain('(21) 94444-4444');
});

it('recusa cliente de clínica que ainda não concluiu o cadastro', function (): void {
    $clinicaEmOnboarding = Clinic::factory()->create([
        'onboarding_step' => OnboardingStep::ClinicSetup,
    ]);
    $cliente = portalReaderWithRole('client', $clinicaEmOnboarding, ['phone' => '(11) 98080-8080']);

    Passport::actingAs($cliente);

    $this->getJson(PROFILE_SHOW_ENDPOINT)
        ->assertForbidden()
        ->assertJsonPath('code', 'ONBOARDING_INCOMPLETE');
});
