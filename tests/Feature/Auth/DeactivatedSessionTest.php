<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\TokenRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FailingSessionRevocationTokenRepository;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const DEACTIVATED_SESSION_PASSWORD = 'SenhaAtual@2026';

const DEACTIVATED_SESSION_EMAIL = 'bruna@clinica.com';

/**
 * @return array{access_token: string, refresh_token: string, access_token_id: string}
 */
function deactivatedSessionLogin(string $email = DEACTIVATED_SESSION_EMAIL): array
{
    app('auth')->forgetGuards();
    test()->flushHeaders();

    $data = test()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => DEACTIVATED_SESSION_PASSWORD])
        ->assertOk()
        ->json('data');

    $payload = explode('.', (string) $data['access_token'])[1];
    $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);

    return [
        'access_token' => $data['access_token'],
        'refresh_token' => $data['refresh_token'],
        'access_token_id' => $claims['jti'],
    ];
}

function deactivatedSessionGet(string $uri, string $accessToken): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($accessToken)->getJson($uri);
}

function deactivatedSessionRefresh(string $refreshToken): TestResponse
{
    app('auth')->forgetGuards();
    test()->flushHeaders();

    return test()->postJson('/api/v1/auth/refresh', ['refresh_token' => $refreshToken]);
}

function deactivatedSessionAsAdmin(string $method, string $uri, array $body = []): TestResponse
{
    app('auth')->forgetGuards();
    test()->flushHeaders();
    Passport::actingAs(test()->admin);

    return test()->json($method, $uri, $body);
}

function deactivatedSessionTeamMember(string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId(test()->clinic->id);

    if ($role === 'professional') {
        return User::factory()->professional(test()->clinic)->create([
            'email' => DEACTIVATED_SESSION_EMAIL,
            'password' => DEACTIVATED_SESSION_PASSWORD,
            'is_active' => true,
        ]);
    }

    $user = User::factory()->create([
        'clinic_id' => test()->clinic->id,
        'email' => DEACTIVATED_SESSION_EMAIL,
        'password' => DEACTIVATED_SESSION_PASSWORD,
        'is_active' => true,
    ]);
    $user->assignRole($role);

    return $user;
}

function deactivatedSessionUserBody(bool $isActive): array
{
    return ['name' => 'Bruna Recepção', 'role' => 'receptionist', 'is_active' => $isActive];
}

function deactivatedSessionProfessionalBody(bool $isActive): array
{
    return [
        'name' => 'Bruna Lima',
        'job_title' => 'Esteticista',
        'council_registration' => 'CRBM 12',
        'procedure_ids' => [],
        'is_active' => $isActive,
    ];
}

function deactivatedSessionAssertRevoked(array $session): void
{
    expect(DB::table('oauth_access_tokens')->where('id', $session['access_token_id'])->value('revoked'))->toBeTrue()
        ->and(DB::table('oauth_refresh_tokens')->where('access_token_id', $session['access_token_id'])->value('revoked'))->toBeTrue();
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-16 10:00:00');
    Notification::fake();

    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    PassportProxyClient::configure();

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');
});

dataset('caminhos de desativação', [
    'PUT /users com is_active falso' => [
        'receptionist', 'PUT', '/api/v1/users/%s', fn (): array => deactivatedSessionUserBody(false), '/api/v1/me',
    ],
    'PUT /professionals com corpo só de status' => [
        'professional', 'PUT', '/api/v1/professionals/%s', fn (): array => ['is_active' => false], '/api/v1/me',
    ],
    'PUT /professionals com corpo completo' => [
        'professional', 'PUT', '/api/v1/professionals/%s', fn (): array => deactivatedSessionProfessionalBody(false), '/api/v1/me',
    ],
    'DELETE /clients do cliente do portal' => [
        'client', 'DELETE', '/api/v1/clients/%s', fn (): array => [], '/api/v1/portal/profile',
    ],
]);

describe('desativação derruba a sessão', function (): void {
    it('recusa com 401 o access token e o refresh token emitidos antes da desativação', function (string $role, string $method, string $uri, Closure $body, string $protectedUri): void {
        $target = deactivatedSessionTeamMember($role);
        $session = deactivatedSessionLogin();

        deactivatedSessionGet($protectedUri, $session['access_token'])->assertOk();

        deactivatedSessionAsAdmin($method, sprintf($uri, $target->id), $body())->assertSuccessful();

        expect($target->fresh()->is_active)->toBeFalse();

        deactivatedSessionGet($protectedUri, $session['access_token'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');

        deactivatedSessionRefresh($session['refresh_token'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_CREDENTIALS')
            ->assertJsonMissingPath('data');

        deactivatedSessionAssertRevoked($session);
    })->with('caminhos de desativação');

    it('mantém a conta ativa e a sessão de pé quando a revogação das sessões falha', function (string $role, string $method, string $uri, Closure $body, string $protectedUri): void {
        $target = deactivatedSessionTeamMember($role);
        $session = deactivatedSessionLogin();
        app()->bind(TokenRepositoryInterface::class, FailingSessionRevocationTokenRepository::class);

        deactivatedSessionAsAdmin($method, sprintf($uri, $target->id), $body())->assertServerError();

        expect($target->fresh()->is_active)->toBeTrue();

        deactivatedSessionGet($protectedUri, $session['access_token'])->assertOk();
    })->with('caminhos de desativação');

    it('não devolve a sessão antiga ao reativar a conta, e o login novo entra', function (): void {
        $target = deactivatedSessionTeamMember('receptionist');
        $session = deactivatedSessionLogin();

        deactivatedSessionAsAdmin('PUT', "/api/v1/users/{$target->id}", deactivatedSessionUserBody(false))->assertOk();
        deactivatedSessionAsAdmin('PUT', "/api/v1/users/{$target->id}", deactivatedSessionUserBody(true))->assertOk();

        expect($target->fresh()->is_active)->toBeTrue();

        deactivatedSessionGet('/api/v1/me', $session['access_token'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');

        deactivatedSessionRefresh($session['refresh_token'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_CREDENTIALS');

        $nova = deactivatedSessionLogin();

        deactivatedSessionGet('/api/v1/me', $nova['access_token'])
            ->assertOk()
            ->assertJsonPath('data.id', $target->id);
    });
});

describe('conta inativa com token ainda válido', function (): void {
    it('trata como não autenticado o access token de conta inativa mesmo sem revogação', function (): void {
        $target = deactivatedSessionTeamMember('receptionist');
        $session = deactivatedSessionLogin();

        $target->forceFill(['is_active' => false])->save();

        expect(DB::table('oauth_access_tokens')->where('id', $session['access_token_id'])->value('revoked'))->toBeFalse();

        deactivatedSessionGet('/api/v1/me', $session['access_token'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('recusa o refresh token ainda não revogado de conta inativa ou removida', function (Closure $tornarInacessivel): void {
        $target = deactivatedSessionTeamMember('receptionist');
        $session = deactivatedSessionLogin();

        $tornarInacessivel($target);

        deactivatedSessionRefresh($session['refresh_token'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_CREDENTIALS')
            ->assertJsonMissingPath('data');
    })->with([
        'inativa' => [fn (User $user) => $user->forceFill(['is_active' => false])->save()],
        'removida' => [fn (User $user) => $user->delete()],
    ]);
});
