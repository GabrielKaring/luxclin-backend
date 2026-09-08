<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const LOGIN_WAIT_PASSWORD = 'Password123';

const LOGIN_WAIT_WRONG_PASSWORD = 'SenhaErrada123';

function waitTestUser(string $email): User
{
    return User::factory()->create([
        'clinic_id' => test()->clinic->id,
        'email' => $email,
        'password' => LOGIN_WAIT_PASSWORD,
        'is_active' => true,
    ]);
}

function attemptLogin(string $email, string $password = LOGIN_WAIT_WRONG_PASSWORD)
{
    return test()->postJson('/api/v1/auth/login', [
        'email' => $email,
        'password' => $password,
    ]);
}

/** Leva a conta até o limiar: erros suficientes para a próxima tentativa cair na espera. */
function exhaustAttempts(string $email, int $times = 5): void
{
    for ($i = 0; $i < $times; $i++) {
        attemptLogin($email);
    }
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    PassportProxyClient::configure();

    $this->user = waitTestUser('vitima@luxclin.app.br');
});

// ─── Abertura da espera depois dos erros seguidos ─────────────────────────────

it('ainda responde 401 no quinto erro seguido da mesma conta', function (): void {
    exhaustAttempts('vitima@luxclin.app.br', 4);

    attemptLogin('vitima@luxclin.app.br')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('recusa a tentativa seguinte ao quinto erro com 429', function (): void {
    exhaustAttempts('vitima@luxclin.app.br');

    attemptLogin('vitima@luxclin.app.br')
        ->assertStatus(429)
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('informa no Retry-After os 60 segundos da primeira espera', function (): void {
    exhaustAttempts('vitima@luxclin.app.br');

    $response = attemptLogin('vitima@luxclin.app.br')->assertStatus(429);

    expect((int) $response->headers->get('Retry-After'))->toBe(60);
});

it('recusa também a senha correta enquanto a espera da conta durar', function (): void {
    exhaustAttempts('vitima@luxclin.app.br');

    attemptLogin('vitima@luxclin.app.br', LOGIN_WAIT_PASSWORD)
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('não emite tokens na resposta de espera', function (): void {
    exhaustAttempts('vitima@luxclin.app.br');

    attemptLogin('vitima@luxclin.app.br', LOGIN_WAIT_PASSWORD)
        ->assertStatus(429)
        ->assertJsonMissingPath('data');
});

// ─── Fim da espera ────────────────────────────────────────────────────────────

it('deixa o usuário legítimo entrar com a senha correta depois de cumprida a espera', function (): void {
    test()->freezeTime();

    exhaustAttempts('vitima@luxclin.app.br');
    attemptLogin('vitima@luxclin.app.br')->assertStatus(429);

    test()->travel(60)->seconds();

    attemptLogin('vitima@luxclin.app.br', LOGIN_WAIT_PASSWORD)
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);
});

it('volta a responder 401 ao erro seguinte depois de cumprida a espera', function (): void {
    test()->freezeTime();

    exhaustAttempts('vitima@luxclin.app.br');

    test()->travel(60)->seconds();

    attemptLogin('vitima@luxclin.app.br')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

// ─── Login bem-sucedido zera a contagem ───────────────────────────────────────

it('não soma os erros anteriores a um login bem-sucedido', function (): void {
    exhaustAttempts('vitima@luxclin.app.br', 4);

    attemptLogin('vitima@luxclin.app.br', LOGIN_WAIT_PASSWORD)->assertOk();

    exhaustAttempts('vitima@luxclin.app.br', 4);

    attemptLogin('vitima@luxclin.app.br')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

// ─── A recusa não conta o que sabe sobre a conta ──────────────────────────────

it('responde a e-mail inexistente exatamente como responde a senha errada', function (): void {
    $senhaErrada = attemptLogin('vitima@luxclin.app.br');
    $emailInexistente = attemptLogin('ninguem@luxclin.app.br');

    expect($emailInexistente->status())->toBe($senhaErrada->status())
        ->and($emailInexistente->json())->toBe($senhaErrada->json());
});

it('não revela na recusa quantas tentativas ainda restam', function (): void {
    exhaustAttempts('vitima@luxclin.app.br', 4);

    $primeira = attemptLogin('vitima@luxclin.app.br', LOGIN_WAIT_WRONG_PASSWORD.'x');

    expect($primeira->json())->toBe([
        'error' => true,
        'code' => 'INVALID_CREDENTIALS',
        'message' => 'As credenciais fornecidas estão incorretas.',
    ]);
});

it('impõe a espera também a e-mail que não existe no banco', function (): void {
    exhaustAttempts('ninguem@luxclin.app.br');

    attemptLogin('ninguem@luxclin.app.br')
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

// ─── Escopo da espera: conta, não origem ──────────────────────────────────────

it('não barra o login de outra conta enquanto uma espera está aberta', function (): void {
    waitTestUser('outra@luxclin.app.br');

    exhaustAttempts('vitima@luxclin.app.br');
    attemptLogin('vitima@luxclin.app.br')->assertStatus(429);

    attemptLogin('outra@luxclin.app.br', LOGIN_WAIT_PASSWORD)->assertOk();
});

it('mantém a espera da conta mesmo quando a tentativa vem de outro IP', function (): void {
    for ($i = 0; $i < 5; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$i]);
        attemptLogin('vitima@luxclin.app.br');
    }

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);

    attemptLogin('vitima@luxclin.app.br')
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('conta na mesma conta os erros escritos com caixa diferente no e-mail', function (): void {
    attemptLogin('Vitima@Luxclin.app.br');
    attemptLogin('VITIMA@LUXCLIN.APP.BR');
    attemptLogin('vitima@luxclin.app.br');
    attemptLogin('vItImA@luxclin.app.br');
    attemptLogin('VitiMA@LuxClin.app.br');

    attemptLogin('vitima@luxclin.app.br')
        ->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});
