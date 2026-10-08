<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const SETPWD_URL = '/api/v1/auth/set-password';

const SETPWD_EMAIL = 'convidado@luxclin.app.br';

const SETPWD_PASSWORD = 'senhaEscolhida@2026';

function setPwdPost(array $payload): TestResponse
{
    return test()->postJson(SETPWD_URL, $payload);
}

function setPwdWith(string $email, string $password = SETPWD_PASSWORD, ?string $confirmation = null): TestResponse
{
    return setPwdPost([
        'token' => test()->token,
        'email' => $email,
        'password' => $password,
        'password_confirmation' => $confirmation ?? $password,
    ]);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    PassportProxyClient::configure();

    $this->user = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => SETPWD_EMAIL,
        'email_verified_at' => null,
        'is_active' => true,
    ]);

    $this->token = Password::broker('invites')->createToken($this->user);
});

it('aceita o e-mail com espaços nas pontas e conclui a definição de senha, respondendo sem envelope', function (): void {
    $response = setPwdWith('  '.strtoupper(SETPWD_EMAIL).'  ')->assertOk();

    expect($response->json())->toBe(['message' => 'Senha definida com sucesso.']);

    expect(Hash::check(SETPWD_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue()
        ->and($this->user->fresh()->email_verified_at)->not->toBeNull();

    $this->postJson('/api/v1/auth/login', ['email' => SETPWD_EMAIL, 'password' => SETPWD_PASSWORD])
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);
});

it('recusa o payload inválido do convite sem consumir o token nem tocar a senha', function (array $payload, array $campos): void {
    $senhaAntes = (string) $this->user->fresh()->password;

    setPwdPost(array_merge(['token' => $this->token], $payload))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => $campos]);

    expect((string) $this->user->fresh()->password)->toBe($senhaAntes)
        ->and($this->user->fresh()->email_verified_at)->toBeNull()
        ->and(DB::table('password_reset_tokens')->where('email', SETPWD_EMAIL)->count())->toBe(1);

    setPwdWith(SETPWD_EMAIL)->assertOk();
})->with([
    'e-mail sem arroba' => [
        ['email' => 'convidado.luxclin.app.br', 'password' => SETPWD_PASSWORD, 'password_confirmation' => SETPWD_PASSWORD],
        ['email'],
    ],
    'confirmação divergente' => [
        ['email' => SETPWD_EMAIL, 'password' => SETPWD_PASSWORD, 'password_confirmation' => 'outraSenha@2026'],
        ['password'],
    ],
]);

it('não deixa o convite servir duas vezes', function (): void {
    setPwdWith(SETPWD_EMAIL)->assertOk();

    setPwdWith(SETPWD_EMAIL, 'outraSenhaAinda@2026')
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);

    expect(Hash::check(SETPWD_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();
});

it('não aceita o convite de um e-mail para definir a senha de outra conta', function (): void {
    $outro = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'outro@luxclin.app.br',
        'email_verified_at' => null,
        'is_active' => true,
    ]);

    $senhaDoOutro = (string) $outro->password;

    setPwdWith('outro@luxclin.app.br')
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);

    expect((string) $outro->fresh()->password)->toBe($senhaDoOutro)
        ->and($outro->fresh()->email_verified_at)->toBeNull();
});

it('recusa o convite de um e-mail que não tem conta', function (): void {
    setPwdWith('ninguem@luxclin.app.br')
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);

    expect($this->user->fresh()->email_verified_at)->toBeNull();
});
