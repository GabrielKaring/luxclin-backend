<?php

declare(strict_types=1);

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

it('atualiza o telefone do cliente autenticado e devolve o cadastro atualizado só com id, nome, e-mail e telefone', function (): void {
    Passport::actingAs($this->client);

    $response = $this->patchJson(PROFILE_ENDPOINT, ['phone' => '(11) 98888-7777']);

    $response->assertOk()
        ->assertJsonPath('data.id', $this->client->id)
        ->assertJsonPath('data.phone', '(11) 98888-7777');

    expect($this->client->fresh()->phone)->toBe('(11) 98888-7777')
        ->and(array_keys($response->json('data')))->toEqualCanonicalizing(['id', 'name', 'email', 'phone']);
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

// ─── Mass assignment ─────────────────────────────────────────────────────────

it('não altera clinic_id, is_active, email, senha, cpf, nome nem o cadastro clínico enviados junto do telefone', function (): void {
    $outraClinica = Clinic::factory()->create();

    $original = [
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
        'email' => 'cliente.original@exemplo.com',
        'cpf' => '39053344705',
        'name' => 'Nome Original',
    ];

    $this->client->forceFill([
        ...$original,
        'password' => Hash::make('senha-original'),
        'birth_date' => '1990-05-10',
        'notes' => 'observação original',
        'anonymized_at' => null,
    ])->save();

    Passport::actingAs($this->client->fresh());

    $this->patchJson(PROFILE_ENDPOINT, [
        'phone' => '(11) 96666-5555',
        'clinic_id' => $outraClinica->id,
        'is_active' => false,
        'email' => 'invasor@exemplo.com',
        'password' => 'senha-nova-do-invasor',
        'cpf' => '11144477735',
        'name' => 'Nome Do Invasor',
        'birth_date' => '2000-01-01',
        'notes' => 'observação injetada',
        'anonymized_at' => '2020-01-01 00:00:00',
    ])->assertOk();

    $recarregado = $this->client->fresh();

    expect($recarregado->phone)->toBe('(11) 96666-5555')
        ->and($recarregado->clinic_id)->toBe($original['clinic_id'])
        ->and($recarregado->is_active)->toBeTrue()
        ->and($recarregado->email)->toBe($original['email'])
        ->and($recarregado->cpf)->toBe($original['cpf'])
        ->and($recarregado->name)->toBe($original['name'])
        ->and(Hash::check('senha-original', $recarregado->password))->toBeTrue()
        ->and($recarregado->birth_date->toDateString())->toBe('1990-05-10')
        ->and($recarregado->notes)->toBe('observação original')
        ->and($recarregado->anonymized_at)->toBeNull();
});
