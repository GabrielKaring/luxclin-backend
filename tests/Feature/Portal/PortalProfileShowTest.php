<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Role;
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

it('devolve o cadastro do cliente autenticado com o telefone atual preenchido', function (): void {
    Passport::actingAs($this->client);

    $response = $this->getJson(PROFILE_SHOW_ENDPOINT);

    $response->assertOk()
        ->assertJsonPath('data.id', $this->client->id)
        ->assertJsonPath('data.name', 'Carla Nunes')
        ->assertJsonPath('data.email', 'carla.nunes@exemplo.com')
        ->assertJsonPath('data.phone', '(11) 91111-1111');
});

it('envelopa a leitura em data', function (): void {
    Passport::actingAs($this->client);

    $this->getJson(PROFILE_SHOW_ENDPOINT)
        ->assertOk()
        ->assertJsonStructure(['data' => ['id', 'name', 'email', 'phone']]);
});

it('devolve apenas id, nome, e-mail e telefone, sem papéis, permissões ou clínica', function (): void {
    Passport::actingAs($this->client);

    $response = $this->getJson(PROFILE_SHOW_ENDPOINT)->assertOk();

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

it('não expõe senha, cpf nem qualquer campo do cadastro clínico', function (): void {
    $this->client->forceFill([
        'cpf' => '39053344705',
        'birth_date' => '1990-05-10',
        'notes' => 'observação interna',
    ])->save();

    Passport::actingAs($this->client->fresh());

    $this->getJson(PROFILE_SHOW_ENDPOINT)
        ->assertOk()
        ->assertJsonMissingPath('data.password')
        ->assertJsonMissingPath('data.cpf')
        ->assertJsonMissingPath('data.birth_date')
        ->assertJsonMissingPath('data.notes')
        ->assertJsonMissingPath('data.clinic_id');
});

it('não deixa rastro de escrita: a leitura não altera o cadastro', function (): void {
    Passport::actingAs($this->client);

    $this->getJson(PROFILE_SHOW_ENDPOINT)->assertOk();

    $recarregado = $this->client->fresh();

    expect($recarregado->phone)->toBe('(11) 91111-1111')
        ->and($recarregado->name)->toBe('Carla Nunes')
        ->and($recarregado->email)->toBe('carla.nunes@exemplo.com');
});

// ─── Alvo fixo: o próprio usuário autenticado ────────────────────────────────

it('devolve a cada cliente da mesma clínica o seu próprio cadastro', function (): void {
    $outroCliente = portalReaderWithRole('client', attributes: [
        'name' => 'Bruno Lima',
        'email' => 'bruno.lima@exemplo.com',
        'phone' => '(11) 92222-2222',
    ]);

    Passport::actingAs($this->client);

    $this->getJson(PROFILE_SHOW_ENDPOINT)
        ->assertOk()
        ->assertJsonPath('data.id', $this->client->id)
        ->assertJsonPath('data.phone', '(11) 91111-1111');

    Passport::actingAs($outroCliente);

    $this->getJson(PROFILE_SHOW_ENDPOINT)
        ->assertOk()
        ->assertJsonPath('data.id', $outroCliente->id)
        ->assertJsonPath('data.phone', '(11) 92222-2222');
});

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

it('não expõe rota de leitura do cadastro de um id específico', function (): void {
    $outroCliente = portalReaderWithRole('client', attributes: ['phone' => '(11) 92222-2222']);

    Passport::actingAs($this->client);

    $this->getJson(PROFILE_SHOW_ENDPOINT.'/'.$outroCliente->id)->assertNotFound();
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

it('devolve ao cliente de outra clínica o cadastro da própria clínica', function (): void {
    $outraClinica = Clinic::factory()->create();
    $forasteiro = portalReaderWithRole('client', $outraClinica, [
        'phone' => '(21) 94444-4444',
    ]);

    Passport::actingAs($forasteiro);

    $this->getJson(PROFILE_SHOW_ENDPOINT)
        ->assertOk()
        ->assertJsonPath('data.id', $forasteiro->id)
        ->assertJsonPath('data.phone', '(21) 94444-4444');
});

// ─── Simetria com a atualização ──────────────────────────────────────────────

it('devolve na leitura seguinte o telefone gravado pela atualização', function (): void {
    Passport::actingAs($this->client);

    $this->getJson(PROFILE_SHOW_ENDPOINT)
        ->assertOk()
        ->assertJsonPath('data.phone', '(11) 91111-1111');

    $this->patchJson(PROFILE_SHOW_ENDPOINT, ['phone' => '(11) 98888-7777'])->assertOk();

    $this->getJson(PROFILE_SHOW_ENDPOINT)
        ->assertOk()
        ->assertJsonPath('data.phone', '(11) 98888-7777');
});

it('devolve phone nulo na leitura seguinte à limpeza do telefone', function (): void {
    Passport::actingAs($this->client);

    $this->patchJson(PROFILE_SHOW_ENDPOINT, ['phone' => null])->assertOk();

    $this->getJson(PROFILE_SHOW_ENDPOINT)
        ->assertOk()
        ->assertJsonPath('data.phone', null);
});

// ─── Autenticação e autorização ──────────────────────────────────────────────

it('recusa requisição não autenticada', function (): void {
    $this->getJson(PROFILE_SHOW_ENDPOINT)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');
});

it('recusa usuário interno da clínica', function (string $role): void {
    $usuario = portalReaderWithRole($role, attributes: ['phone' => '(11) 97070-7070']);

    Passport::actingAs($usuario);

    $this->getJson(PROFILE_SHOW_ENDPOINT)
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
})->with(['owner', 'admin', 'professional', 'receptionist']);

it('recusa usuário sem papel nenhum', function (): void {
    $semPapel = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
    ]);

    Passport::actingAs($semPapel);

    $this->getJson(PROFILE_SHOW_ENDPOINT)
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
});

it('recusa cliente sem a permissão de leitura do próprio cadastro', function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    Role::findByName('client', 'api')->revokePermissionTo('patients.view-own-portal');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    Passport::actingAs($this->client->fresh());

    $this->getJson(PROFILE_SHOW_ENDPOINT)
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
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
