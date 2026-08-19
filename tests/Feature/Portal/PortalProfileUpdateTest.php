<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const PROFILE_ENDPOINT = '/api/v1/portal/profile';

/**
 * O cliente do portal mantém o próprio cadastro. O alvo da escrita é sempre o
 * usuário autenticado: não há id na rota nem na entrada, e o único campo que
 * o portal aceita mexer é o telefone.
 */
beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->client = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
        'phone' => '(11) 91111-1111',
    ]);
    $this->client->assignRole('client');
});

/** Cria um usuário com o papel informado, na clínica indicada (padrão: a do teste). */
function portalUserWithRole(string $role, ?Clinic $clinic = null, array $attributes = []): User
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

// ─── Atualização do próprio telefone ─────────────────────────────────────────

it('atualiza o telefone do cliente autenticado e devolve o cadastro atualizado', function (): void {
    Passport::actingAs($this->client);

    $response = $this->patchJson(PROFILE_ENDPOINT, ['phone' => '(11) 98888-7777']);

    $response->assertOk()
        ->assertJsonPath('data.id', $this->client->id)
        ->assertJsonPath('data.phone', '(11) 98888-7777');

    expect($this->client->fresh()->phone)->toBe('(11) 98888-7777');
});

it('limpa o telefone quando o cliente envia phone nulo', function (): void {
    Passport::actingAs($this->client);

    $response = $this->patchJson(PROFILE_ENDPOINT, ['phone' => null]);

    $response->assertOk()->assertJsonPath('data.phone', null);

    expect($this->client->fresh()->phone)->toBeNull();
});

it('aceita telefone com exatamente 20 caracteres', function (): void {
    Passport::actingAs($this->client);

    $phone = str_repeat('9', 20);

    $this->patchJson(PROFILE_ENDPOINT, ['phone' => $phone])->assertOk();

    expect($this->client->fresh()->phone)->toBe($phone);
});

it('devolve apenas id, nome, e-mail e telefone, sem papéis, permissões ou clínica', function (): void {
    Passport::actingAs($this->client);

    $response = $this->patchJson(PROFILE_ENDPOINT, ['phone' => '(11) 97777-6666']);

    $response->assertOk()
        ->assertJsonStructure(['data' => ['id', 'name', 'email', 'phone']]);

    expect(array_keys($response->json('data')))
        ->toEqualCanonicalizing(['id', 'name', 'email', 'phone']);
});

// ─── Validação da entrada ────────────────────────────────────────────────────

it('recusa o corpo sem a chave phone, distinguindo omissão de limpeza', function (): void {
    Passport::actingAs($this->client);

    $response = $this->patchJson(PROFILE_ENDPOINT, []);

    $response->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['phone']]);

    expect($this->client->fresh()->phone)->toBe('(11) 91111-1111');
});

it('recusa telefone acima de 20 caracteres', function (): void {
    Passport::actingAs($this->client);

    $response = $this->patchJson(PROFILE_ENDPOINT, ['phone' => str_repeat('9', 21)]);

    $response->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['phone']]);

    expect($this->client->fresh()->phone)->toBe('(11) 91111-1111');
});

it('recusa telefone que não é string', function (): void {
    Passport::actingAs($this->client);

    $this->patchJson(PROFILE_ENDPOINT, ['phone' => ['(11) 98888-7777']])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['phone']]);
});

// ─── Alvo fixo: o próprio usuário autenticado ────────────────────────────────

it('ignora id enviado no corpo e altera apenas o próprio cadastro', function (): void {
    $outroCliente = portalUserWithRole('client', attributes: ['phone' => '(11) 92222-2222']);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($this->client);

    $response = $this->patchJson(PROFILE_ENDPOINT, [
        'id' => $outroCliente->id,
        'user_id' => $outroCliente->id,
        'email' => $outroCliente->email,
        'phone' => '(11) 93333-3333',
    ]);

    $response->assertOk()->assertJsonPath('data.id', $this->client->id);

    expect($this->client->fresh()->phone)->toBe('(11) 93333-3333')
        ->and($outroCliente->fresh()->phone)->toBe('(11) 92222-2222');
});

it('não altera cadastro de cliente de outra clínica citado no corpo', function (): void {
    $outraClinica = Clinic::factory()->create();
    $forasteiro = portalUserWithRole('client', $outraClinica, ['phone' => '(21) 94444-4444']);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    Passport::actingAs($this->client);

    $this->patchJson(PROFILE_ENDPOINT, [
        'id' => $forasteiro->id,
        'phone' => '(11) 95555-5555',
    ])->assertOk();

    expect($forasteiro->fresh()->phone)->toBe('(21) 94444-4444')
        ->and($forasteiro->fresh()->clinic_id)->toBe($outraClinica->id);
});

// ─── Mass assignment ─────────────────────────────────────────────────────────

it('não altera clinic_id, is_active, email, senha, cpf nem nome enviados junto do telefone', function (): void {
    $outraClinica = Clinic::factory()->create();

    $original = [
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
        'email' => 'cliente.original@exemplo.com',
        'cpf' => '39053344705',
        'name' => 'Nome Original',
    ];

    $this->client->forceFill([...$original, 'password' => Hash::make('senha-original')])->save();

    Passport::actingAs($this->client->fresh());

    $this->patchJson(PROFILE_ENDPOINT, [
        'phone' => '(11) 96666-5555',
        'clinic_id' => $outraClinica->id,
        'is_active' => false,
        'email' => 'invasor@exemplo.com',
        'password' => 'senha-nova-do-invasor',
        'cpf' => '11144477735',
        'name' => 'Nome Do Invasor',
    ])->assertOk();

    $recarregado = $this->client->fresh();

    expect($recarregado->phone)->toBe('(11) 96666-5555')
        ->and($recarregado->clinic_id)->toBe($original['clinic_id'])
        ->and($recarregado->is_active)->toBeTrue()
        ->and($recarregado->email)->toBe($original['email'])
        ->and($recarregado->cpf)->toBe($original['cpf'])
        ->and($recarregado->name)->toBe($original['name'])
        ->and(Hash::check('senha-original', $recarregado->password))->toBeTrue();
});

it('não altera campos sensíveis do cadastro clínico enviados no corpo', function (): void {
    $this->client->forceFill([
        'birth_date' => '1990-05-10',
        'notes' => 'observação original',
        'anonymized_at' => null,
    ])->save();

    Passport::actingAs($this->client->fresh());

    $this->patchJson(PROFILE_ENDPOINT, [
        'phone' => '(11) 90000-0000',
        'birth_date' => '2000-01-01',
        'notes' => 'observação injetada',
        'anonymized_at' => '2020-01-01 00:00:00',
    ])->assertOk();

    $recarregado = $this->client->fresh();

    expect($recarregado->birth_date->toDateString())->toBe('1990-05-10')
        ->and($recarregado->notes)->toBe('observação original')
        ->and($recarregado->anonymized_at)->toBeNull();
});

// ─── Autenticação e autorização ──────────────────────────────────────────────

it('recusa requisição não autenticada', function (): void {
    $this->patchJson(PROFILE_ENDPOINT, ['phone' => '(11) 98888-7777'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');
});

it('recusa usuário interno da clínica', function (string $role): void {
    $usuario = portalUserWithRole($role, attributes: ['phone' => '(11) 97070-7070']);

    Passport::actingAs($usuario);

    $this->patchJson(PROFILE_ENDPOINT, ['phone' => '(11) 91234-5678'])
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');

    expect($usuario->fresh()->phone)->toBe('(11) 97070-7070');
})->with(['owner', 'admin', 'professional', 'receptionist']);

it('recusa cliente de clínica que ainda não concluiu o cadastro', function (): void {
    $clinicaEmOnboarding = Clinic::factory()->create([
        'onboarding_step' => OnboardingStep::ClinicSetup,
    ]);
    $cliente = portalUserWithRole('client', $clinicaEmOnboarding, ['phone' => '(11) 98080-8080']);

    Passport::actingAs($cliente);

    $this->patchJson(PROFILE_ENDPOINT, ['phone' => '(11) 91234-5678'])
        ->assertForbidden()
        ->assertJsonPath('code', 'ONBOARDING_INCOMPLETE');

    expect($cliente->fresh()->phone)->toBe('(11) 98080-8080');
});
