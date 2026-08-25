<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const CHANGE_URL = '/api/v1/auth/change-password';

const CHANGE_OLD_PASSWORD = 'SenhaAtual@2026';

const CHANGE_NEW_PASSWORD = 'SenhaNova@2026';

const CHANGE_SUCCESS_MESSAGE = 'Senha alterada com sucesso. Entre novamente com a nova senha.';

/*
 * As sessões vêm de login de verdade, e não de `Passport::actingAs`: o token do
 * helper não tem linha em `oauth_access_tokens`, então passaria mesmo se nenhuma
 * sessão fosse revogada.
 */

/**
 * @return array{access_token: string, refresh_token: string, access_token_id: string}
 */
function changeSessionFor(string $email, string $password = CHANGE_OLD_PASSWORD): array
{
    app('auth')->forgetGuards();

    $data = test()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password])
        ->assertOk()
        ->json('data');

    $payload = explode('.', (string) $data['access_token'])[1];
    $decoded = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);

    return [
        'access_token' => $data['access_token'],
        'refresh_token' => $data['refresh_token'],
        'access_token_id' => $decoded['jti'],
    ];
}

/**
 * @param  array<string, mixed>  $payload
 */
function changePost(string $accessToken, array $payload): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($accessToken)->postJson(CHANGE_URL, $payload);
}

function changeDefaultPayload(string $password = CHANGE_NEW_PASSWORD): array
{
    return [
        'current_password' => CHANGE_OLD_PASSWORD,
        'password' => $password,
        'password_confirmation' => $password,
    ];
}

function changeCallMe(string $accessToken): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($accessToken)->getJson('/api/v1/me');
}

function changeLogin(string $email, string $password): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password]);
}

function changeRefresh(string $refreshToken): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/refresh', ['refresh_token' => $refreshToken]);
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-20 09:00:00');

    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    PassportProxyClient::configure();

    $this->user = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'ana@clinica.com',
        'password' => CHANGE_OLD_PASSWORD,
        'is_active' => true,
    ]);
});

// ─── Troca concluída ─────────────────────────────────────────────────────────

it('confirma a troca da senha da conta autenticada', function (): void {
    $sessao = changeSessionFor('ana@clinica.com');

    changePost($sessao['access_token'], changeDefaultPayload())
        ->assertOk()
        ->assertJsonPath('data.message', CHANGE_SUCCESS_MESSAGE)
        ->assertJsonStructure(['data' => ['message']]);
});

it('grava a nova senha em resumo e deixa de aceitar a anterior no login', function (): void {
    $sessao = changeSessionFor('ana@clinica.com');

    changePost($sessao['access_token'], changeDefaultPayload())->assertOk();

    $stored = (string) $this->user->fresh()->password;

    expect($stored)->not->toBe(CHANGE_NEW_PASSWORD)
        ->and(Hash::check(CHANGE_NEW_PASSWORD, $stored))->toBeTrue()
        ->and(Hash::check(CHANGE_OLD_PASSWORD, $stored))->toBeFalse();

    changeLogin('ana@clinica.com', CHANGE_NEW_PASSWORD)
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);

    changeLogin('ana@clinica.com', CHANGE_OLD_PASSWORD)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('aceita a nova senha no limite de oito caracteres', function (): void {
    $sessao = changeSessionFor('ana@clinica.com');

    changePost($sessao['access_token'], changeDefaultPayload('Oito@123'))->assertOk();

    changeLogin('ana@clinica.com', 'Oito@123')->assertOk();
});

// ─── Encerramento das sessões ────────────────────────────────────────────────

it('revoga o token que fez a troca, que deixa de abrir a próxima requisição', function (): void {
    $sessao = changeSessionFor('ana@clinica.com');

    changeCallMe($sessao['access_token'])->assertOk();

    changePost($sessao['access_token'], changeDefaultPayload())->assertOk();

    changeCallMe($sessao['access_token'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');

    $this->assertDatabaseHas('oauth_access_tokens', ['id' => $sessao['access_token_id'], 'revoked' => true]);
});

it('revoga também o refresh token da sessão que fez a troca', function (): void {
    $sessao = changeSessionFor('ana@clinica.com');

    changePost($sessao['access_token'], changeDefaultPayload())->assertOk();

    changeRefresh($sessao['refresh_token'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');

    $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $sessao['access_token_id'], 'revoked' => true]);
});

it('derruba as demais sessões abertas da conta ao trocar a senha', function (): void {
    $celular = changeSessionFor('ana@clinica.com');
    $desktop = changeSessionFor('ana@clinica.com');

    expect($celular['access_token_id'])->not->toBe($desktop['access_token_id']);

    changeCallMe($desktop['access_token'])->assertOk();

    changePost($celular['access_token'], changeDefaultPayload())->assertOk();

    expect(changeCallMe($celular['access_token'])->getStatusCode())->toBe(401)
        ->and(changeCallMe($desktop['access_token'])->getStatusCode())->toBe(401);

    foreach ([$celular, $desktop] as $aberta) {
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $aberta['access_token_id'], 'revoked' => true]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $aberta['access_token_id'], 'revoked' => true]);
    }

    changeRefresh($desktop['refresh_token'])->assertUnauthorized();
});

it('não alcança a sessão de outra conta ao trocar a senha', function (): void {
    $outra = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'bruno@clinica.com',
        'password' => CHANGE_OLD_PASSWORD,
        'is_active' => true,
    ]);

    $sessaoDaAna = changeSessionFor('ana@clinica.com');
    $sessaoDoBruno = changeSessionFor('bruno@clinica.com');

    changePost($sessaoDaAna['access_token'], changeDefaultPayload())->assertOk();

    changeCallMe($sessaoDoBruno['access_token'])
        ->assertOk()
        ->assertJsonPath('data.id', $outra->id);

    $this->assertDatabaseHas('oauth_access_tokens', ['id' => $sessaoDoBruno['access_token_id'], 'revoked' => false]);

    expect(Hash::check(CHANGE_OLD_PASSWORD, (string) $outra->fresh()->password))->toBeTrue();

    changeRefresh($sessaoDoBruno['refresh_token'])->assertOk();
});

it('deixa a conta abrir sessão nova com a senha trocada', function (): void {
    $antiga = changeSessionFor('ana@clinica.com');

    changePost($antiga['access_token'], changeDefaultPayload())->assertOk();

    $nova = changeSessionFor('ana@clinica.com', CHANGE_NEW_PASSWORD);

    expect($nova['access_token_id'])->not->toBe($antiga['access_token_id']);

    changeCallMe($nova['access_token'])
        ->assertOk()
        ->assertJsonPath('data.id', $this->user->id);
});

// ─── Prova de posse da senha atual ───────────────────────────────────────────

it('recusa a troca quando a senha atual informada está errada', function (): void {
    $sessao = changeSessionFor('ana@clinica.com');

    changePost($sessao['access_token'], [
        'current_password' => 'SenhaQueNaoE@2026',
        'password' => CHANGE_NEW_PASSWORD,
        'password_confirmation' => CHANGE_NEW_PASSWORD,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.current_password', ['A senha informada está incorreta.']);

    expect(Hash::check(CHANGE_OLD_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();

    changeLogin('ana@clinica.com', CHANGE_NEW_PASSWORD)->assertUnauthorized();
    changeLogin('ana@clinica.com', CHANGE_OLD_PASSWORD)->assertOk();
});

it('mantém a sessão de pé quando a senha atual informada está errada', function (): void {
    $sessao = changeSessionFor('ana@clinica.com');

    changePost($sessao['access_token'], [
        'current_password' => 'SenhaQueNaoE@2026',
        'password' => CHANGE_NEW_PASSWORD,
        'password_confirmation' => CHANGE_NEW_PASSWORD,
    ])->assertUnprocessable();

    changeCallMe($sessao['access_token'])->assertOk();

    $this->assertDatabaseHas('oauth_access_tokens', ['id' => $sessao['access_token_id'], 'revoked' => false]);
});

it('não aceita a senha atual de outra conta como prova de posse', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'bruno@clinica.com',
        'password' => 'SenhaDoBruno@2026',
        'is_active' => true,
    ]);

    $sessaoDaAna = changeSessionFor('ana@clinica.com');

    changePost($sessaoDaAna['access_token'], [
        'current_password' => 'SenhaDoBruno@2026',
        'password' => CHANGE_NEW_PASSWORD,
        'password_confirmation' => CHANGE_NEW_PASSWORD,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('details.current_password', ['A senha informada está incorreta.']);

    expect(Hash::check(CHANGE_OLD_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();
});

it('recusa a nova senha igual à atual', function (): void {
    $sessao = changeSessionFor('ana@clinica.com');

    changePost($sessao['access_token'], [
        'current_password' => CHANGE_OLD_PASSWORD,
        'password' => CHANGE_OLD_PASSWORD,
        'password_confirmation' => CHANGE_OLD_PASSWORD,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.password', ['A nova senha precisa ser diferente da atual.']);

    changeCallMe($sessao['access_token'])->assertOk();
});

// ─── Payload recusado ────────────────────────────────────────────────────────

it('recusa o payload inválido apontando o campo e preservando a senha', function (array $payload, array $campos): void {
    $sessao = changeSessionFor('ana@clinica.com');

    changePost($sessao['access_token'], $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => $campos]);

    expect(Hash::check(CHANGE_OLD_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();

    changeCallMe($sessao['access_token'])->assertOk();
})->with([
    'sem nada' => [[], ['current_password', 'password']],
    'senha atual ausente' => [
        ['password' => CHANGE_NEW_PASSWORD, 'password_confirmation' => CHANGE_NEW_PASSWORD],
        ['current_password'],
    ],
    'senha atual vazia' => [
        ['current_password' => '', 'password' => CHANGE_NEW_PASSWORD, 'password_confirmation' => CHANGE_NEW_PASSWORD],
        ['current_password'],
    ],
    'nova senha ausente' => [
        ['current_password' => CHANGE_OLD_PASSWORD],
        ['password'],
    ],
    'nova senha com sete caracteres' => [
        ['current_password' => CHANGE_OLD_PASSWORD, 'password' => 'Sete123', 'password_confirmation' => 'Sete123'],
        ['password'],
    ],
    'confirmação ausente' => [
        ['current_password' => CHANGE_OLD_PASSWORD, 'password' => CHANGE_NEW_PASSWORD],
        ['password'],
    ],
    'confirmação divergente' => [
        ['current_password' => CHANGE_OLD_PASSWORD, 'password' => CHANGE_NEW_PASSWORD, 'password_confirmation' => 'OutraSenha@2026'],
        ['password'],
    ],
]);

it('explica em português o que fazer quando o campo obrigatório falta', function (): void {
    $sessao = changeSessionFor('ana@clinica.com');

    changePost($sessao['access_token'], [])
        ->assertUnprocessable()
        ->assertJsonPath('details.current_password', ['A senha atual é obrigatória.'])
        ->assertJsonPath('details.password', ['A nova senha é obrigatória.']);

    changePost($sessao['access_token'], [
        'current_password' => CHANGE_OLD_PASSWORD,
        'password' => CHANGE_NEW_PASSWORD,
        'password_confirmation' => 'divergente@2026',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('details.password', ['A confirmação não corresponde à nova senha.']);
});

it('troca a senha de quem está autenticado, e não a de quem vier no payload', function (): void {
    $outra = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'bruno@clinica.com',
        'password' => CHANGE_OLD_PASSWORD,
        'is_active' => true,
    ]);

    $sessaoDaAna = changeSessionFor('ana@clinica.com');

    changePost($sessaoDaAna['access_token'], [
        'email' => 'bruno@clinica.com',
        'user_id' => $outra->id,
        'current_password' => CHANGE_OLD_PASSWORD,
        'password' => CHANGE_NEW_PASSWORD,
        'password_confirmation' => CHANGE_NEW_PASSWORD,
    ])->assertOk();

    expect(Hash::check(CHANGE_NEW_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue()
        ->and(Hash::check(CHANGE_OLD_PASSWORD, (string) $outra->fresh()->password))->toBeTrue();

    changeLogin('bruno@clinica.com', CHANGE_NEW_PASSWORD)->assertUnauthorized();
});

// ─── Borda fechada a quem não está autenticado ───────────────────────────────

it('recusa a troca sem autenticação', function (): void {
    $this->postJson(CHANGE_URL, changeDefaultPayload())
        ->assertUnauthorized()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'UNAUTHENTICATED');

    expect(Hash::check(CHANGE_OLD_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();
});

it('recusa a troca com token que já foi revogado', function (): void {
    $sessao = changeSessionFor('ana@clinica.com');

    app('auth')->forgetGuards();
    $this->withToken($sessao['access_token'])->postJson('/api/v1/auth/logout')->assertOk();

    changePost($sessao['access_token'], changeDefaultPayload())->assertUnauthorized();

    expect(Hash::check(CHANGE_OLD_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();
});

// ─── Aviso por e-mail ────────────────────────────────────────────────────────

it('avisa por e-mail a conta cuja senha foi trocada', function (): void {
    $sessao = changeSessionFor('ana@clinica.com');

    Notification::fake();

    changePost($sessao['access_token'], changeDefaultPayload())->assertOk();

    Notification::assertSentToTimes($this->user, PasswordChangedNotification::class, 1);
});

it('aponta o aviso para a recuperação de senha do frontend, sem link de uso único', function (): void {
    $sessao = changeSessionFor('ana@clinica.com');

    Notification::fake();

    changePost($sessao['access_token'], changeDefaultPayload())->assertOk();

    Notification::assertSentTo(
        $this->user,
        PasswordChangedNotification::class,
        function (PasswordChangedNotification $notification): bool {
            $url = (string) $notification->toMail()->actionUrl;

            expect($url)->toBe(rtrim((string) config('app.frontend_url'), '/').'/forgot-password')
                ->and($url)->not->toContain('token');

            return true;
        },
    );
});

it('não leva a senha, nem o resumo dela, para dentro do aviso', function (): void {
    $sessao = changeSessionFor('ana@clinica.com');

    Notification::fake();

    changePost($sessao['access_token'], changeDefaultPayload())->assertOk();

    $resumo = (string) $this->user->fresh()->password;

    Notification::assertSentTo(
        $this->user,
        PasswordChangedNotification::class,
        function (PasswordChangedNotification $notification) use ($resumo): bool {
            $conteudo = (string) $notification->toMail()->render();

            expect($conteudo)->toContain(rtrim((string) config('app.frontend_url'), '/').'/forgot-password')
                ->and($conteudo)->not->toContain(CHANGE_NEW_PASSWORD)
                ->and($conteudo)->not->toContain(CHANGE_OLD_PASSWORD)
                ->and($conteudo)->not->toContain($resumo);

            return true;
        },
    );
});

it('não avisa a conta vizinha ao trocar a senha', function (): void {
    $outra = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'bruno@clinica.com',
        'password' => CHANGE_OLD_PASSWORD,
        'is_active' => true,
    ]);

    $sessao = changeSessionFor('ana@clinica.com');

    Notification::fake();

    changePost($sessao['access_token'], changeDefaultPayload())->assertOk();

    Notification::assertNotSentTo($outra, PasswordChangedNotification::class);
});

it('não avisa quando a troca é recusada', function (array $payload): void {
    $sessao = changeSessionFor('ana@clinica.com');

    Notification::fake();

    changePost($sessao['access_token'], $payload)->assertUnprocessable();

    Notification::assertNotSentTo($this->user, PasswordChangedNotification::class);
})->with([
    'senha atual errada' => [[
        'current_password' => 'SenhaQueNaoE@2026',
        'password' => CHANGE_NEW_PASSWORD,
        'password_confirmation' => CHANGE_NEW_PASSWORD,
    ]],
    'nova senha igual à atual' => [[
        'current_password' => CHANGE_OLD_PASSWORD,
        'password' => CHANGE_OLD_PASSWORD,
        'password_confirmation' => CHANGE_OLD_PASSWORD,
    ]],
    'confirmação divergente' => [[
        'current_password' => CHANGE_OLD_PASSWORD,
        'password' => CHANGE_NEW_PASSWORD,
        'password_confirmation' => 'OutraSenha@2026',
    ]],
    'payload vazio' => [[]],
]);

it('não avisa quando a troca é recusada por falta de autenticação', function (): void {
    Notification::fake();

    $this->postJson(CHANGE_URL, changeDefaultPayload())->assertUnauthorized();

    Notification::assertNotSentTo($this->user, PasswordChangedNotification::class);
});

// ─── Quem usa o portal ───────────────────────────────────────────────────────

it('troca a senha do papel client pela mesma borda', function (): void {
    $cliente = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'paciente@email.com',
        'password' => CHANGE_OLD_PASSWORD,
        'is_active' => true,
    ]);
    $cliente->assignRole('client');

    $sessao = changeSessionFor('paciente@email.com');

    changePost($sessao['access_token'], changeDefaultPayload())
        ->assertOk()
        ->assertJsonPath('data.message', CHANGE_SUCCESS_MESSAGE);

    expect(changeCallMe($sessao['access_token'])->getStatusCode())->toBe(401);

    changeLogin('paciente@email.com', CHANGE_NEW_PASSWORD)->assertOk();
});
