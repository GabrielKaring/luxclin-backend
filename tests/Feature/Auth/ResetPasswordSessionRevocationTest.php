<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const REVOKE_RESET_URL = '/api/v1/auth/reset-password';

const REVOKE_OLD_PASSWORD = 'SenhaAntiga@2026';

const REVOKE_NEW_PASSWORD = 'SenhaNova@2026';

/*
 * As sessões são abertas por login de verdade, e não com `Passport::actingAs`: o
 * token do helper não tem linha em `oauth_access_tokens`, então passaria mesmo se
 * nada fosse revogado.
 */

/**
 * @return array{access_token: string, refresh_token: string, access_token_id: string}
 */
function revokeSessionFor(string $email, string $password = REVOKE_OLD_PASSWORD): array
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

function revokeCallMe(string $accessToken): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($accessToken)->getJson('/api/v1/me');
}

function revokeRefresh(string $refreshToken): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/refresh', ['refresh_token' => $refreshToken]);
}

function revokeIssueToken(User $user, string $token): void
{
    app(InvitationTokenRepositoryInterface::class)->store(
        $user->id,
        InvitationContext::PASSWORD_RESET,
        $token,
        now()->addMinutes(15),
    );
}

function revokeReset(string $token): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson(REVOKE_RESET_URL, [
        'token' => $token,
        'password' => REVOKE_NEW_PASSWORD,
        'password_confirmation' => REVOKE_NEW_PASSWORD,
    ]);
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-20 09:00:00');

    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    PassportProxyClient::configure();

    $this->user = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'ana@clinica.com',
        'password' => REVOKE_OLD_PASSWORD,
        'is_active' => true,
    ]);
});

it('derruba as duas sessões abertas da conta ao redefinir a senha', function (): void {
    $celular = revokeSessionFor('ana@clinica.com');
    $desktop = revokeSessionFor('ana@clinica.com');

    expect($celular['access_token_id'])->not->toBe($desktop['access_token_id']);

    revokeCallMe($celular['access_token'])->assertOk();
    revokeCallMe($desktop['access_token'])->assertOk();

    revokeIssueToken($this->user, 'token-valido');
    revokeReset('token-valido')->assertOk();

    expect(revokeCallMe($celular['access_token'])->getStatusCode())->toBe(401)
        ->and(revokeCallMe($desktop['access_token'])->getStatusCode())->toBe(401);

    revokeRefresh($celular['refresh_token'])->assertUnauthorized()->assertJsonPath('code', 'INVALID_CREDENTIALS');
    revokeRefresh($desktop['refresh_token'])->assertUnauthorized()->assertJsonPath('code', 'INVALID_CREDENTIALS');

    foreach ([$celular, $desktop] as $sessao) {
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $sessao['access_token_id'], 'revoked' => true]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $sessao['access_token_id'], 'revoked' => true]);
    }
});

it('não alcança a sessão de outra conta ao redefinir a senha', function (): void {
    $outra = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'bruno@clinica.com',
        'password' => REVOKE_OLD_PASSWORD,
        'is_active' => true,
    ]);

    $sessaoDaAna = revokeSessionFor('ana@clinica.com');
    $sessaoDoBruno = revokeSessionFor('bruno@clinica.com');

    revokeIssueToken($this->user, 'token-da-ana');
    revokeReset('token-da-ana')->assertOk();

    expect(revokeCallMe($sessaoDaAna['access_token'])->getStatusCode())->toBe(401);

    revokeCallMe($sessaoDoBruno['access_token'])
        ->assertOk()
        ->assertJsonPath('data.id', $outra->id);

    $this->assertDatabaseHas('oauth_access_tokens', ['id' => $sessaoDoBruno['access_token_id'], 'revoked' => false]);
    $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $sessaoDoBruno['access_token_id'], 'revoked' => false]);

    revokeRefresh($sessaoDoBruno['refresh_token'])->assertOk();
});

it('derruba também a sessão nascida da renovação do token', function (): void {
    $original = revokeSessionFor('ana@clinica.com');

    $renovada = revokeRefresh($original['refresh_token'])->assertOk()->json('data');

    $payload = explode('.', (string) $renovada['access_token'])[1];
    $renovadaId = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true)['jti'];

    revokeCallMe($renovada['access_token'])->assertOk();

    revokeIssueToken($this->user, 'token-valido');
    revokeReset('token-valido')->assertOk();

    expect(revokeCallMe($renovada['access_token'])->getStatusCode())->toBe(401);

    $this->assertDatabaseHas('oauth_access_tokens', ['id' => $renovadaId, 'revoked' => true]);
    $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $renovadaId, 'revoked' => true]);
});

it('deixa a conta abrir sessão nova com a senha redefinida', function (): void {
    $antiga = revokeSessionFor('ana@clinica.com');

    revokeIssueToken($this->user, 'token-valido');
    revokeReset('token-valido')->assertOk();

    $nova = revokeSessionFor('ana@clinica.com', REVOKE_NEW_PASSWORD);

    expect($nova['access_token_id'])->not->toBe($antiga['access_token_id']);

    revokeCallMe($nova['access_token'])
        ->assertOk()
        ->assertJsonPath('data.id', $this->user->id);
});

it('mantém as sessões de pé quando o link é recusado', function (): void {
    $celular = revokeSessionFor('ana@clinica.com');
    $desktop = revokeSessionFor('ana@clinica.com');

    revokeReset('token-que-nunca-existiu')->assertUnprocessable();

    revokeCallMe($celular['access_token'])->assertOk();
    revokeCallMe($desktop['access_token'])->assertOk();

    foreach ([$celular, $desktop] as $sessao) {
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $sessao['access_token_id'], 'revoked' => false]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $sessao['access_token_id'], 'revoked' => false]);
    }
});
