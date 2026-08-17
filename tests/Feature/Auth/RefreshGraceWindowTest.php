<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Support\RefreshTokenPayload;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client as PassportClient;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function graceRefresh(object $test, string $refreshToken): TestResponse
{
    return $test->postJson('/api/v1/auth/refresh', ['refresh_token' => $refreshToken]);
}

/**
 * As requisições de um mesmo teste compartilham o container, e o guard do Passport guarda o
 * usuário já resolvido. Sem descartá-lo, uma segunda checagem responderia pela memória e diria
 * que o token continua bom mesmo depois de revogado no banco.
 */
function graceProfileStatus(object $test, string $accessToken): int
{
    app('auth')->forgetGuards();

    return $test->withToken($accessToken)->getJson('/api/v1/me')->getStatusCode();
}

function graceIssuedAccessTokenCount(): int
{
    return DB::table('oauth_access_tokens')->count();
}

it('tolera reapresentação do refresh token por dez segundos quando nada é configurado', function (): void {
    expect(config('auth.refresh_grace_seconds'))->toBe(10);
});

beforeEach(function (): void {
    $clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $client = PassportClient::forceCreate([
        'name' => 'Test Password Client',
        'secret' => null,
        'provider' => 'users',
        'redirect_uris' => [],
        'grant_types' => ['password', 'refresh_token'],
        'revoked' => false,
    ]);

    config(['services.passport.proxy_client_id' => $client->id]);

    $user = User::factory()->create([
        'clinic_id' => $clinic->id,
        'email' => 'grace@luxclin.com',
        'password' => 'Password123',
        'is_active' => true,
    ]);
    $user->assignRole('admin');

    $this->session = $this->postJson('/api/v1/auth/login', [
        'email' => 'grace@luxclin.com',
        'password' => 'Password123',
    ])->assertOk()->json('data');
});

it('devolve o par já emitido quando o mesmo refresh token volta dentro da janela', function (): void {
    $first = graceRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');
    $second = graceRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');

    expect($second['access_token'])->toBe($first['access_token'])
        ->and($second['refresh_token'])->toBe($first['refresh_token']);
});

it('não emite um terceiro par ao reapresentar o token dentro da janela', function (): void {
    graceRefresh($this, $this->session['refresh_token'])->assertOk();

    $afterFirst = graceIssuedAccessTokenCount();

    graceRefresh($this, $this->session['refresh_token'])->assertOk();

    expect(graceIssuedAccessTokenCount())->toBe($afterFirst);
});

it('não revoga o par já emitido ao reapresentar o token dentro da janela', function (): void {
    $first = graceRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');

    graceRefresh($this, $this->session['refresh_token'])->assertOk();

    expect(graceProfileStatus($this, $first['access_token']))->toBe(200);
});

it('mantém a sessão utilizável depois de duas renovações com o mesmo token', function (): void {
    graceRefresh($this, $this->session['refresh_token'])->assertOk();
    $second = graceRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');

    expect(graceProfileStatus($this, $second['access_token']))->toBe(200);

    $third = graceRefresh($this, $second['refresh_token'])->assertOk()->json('data');

    expect(graceProfileStatus($this, $third['access_token']))->toBe(200);
});

it('recusa o refresh token reapresentado depois que a janela passou', function (): void {
    graceRefresh($this, $this->session['refresh_token'])->assertOk();

    $this->travel(11)->seconds();

    graceRefresh($this, $this->session['refresh_token'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'REFRESH_TOKEN_REUSED');
});

it('invalida a cadeia inteira quando o token é reapresentado depois da janela', function (): void {
    $rotated = graceRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');

    expect(graceProfileStatus($this, $rotated['access_token']))->toBe(200);

    $this->travel(11)->seconds();

    graceRefresh($this, $this->session['refresh_token'])->assertUnauthorized();

    expect(graceProfileStatus($this, $rotated['access_token']))->toBe(401)
        ->and(graceRefresh($this, $rotated['refresh_token'])->getStatusCode())->toBe(401);
});

it('preserva as outras sessões do usuário ao invalidar a cadeia comprometida', function (): void {
    $other = $this->postJson('/api/v1/auth/login', [
        'email' => 'grace@luxclin.com',
        'password' => 'Password123',
    ])->assertOk()->json('data');

    graceRefresh($this, $this->session['refresh_token'])->assertOk();

    $this->travel(11)->seconds();

    graceRefresh($this, $this->session['refresh_token'])->assertUnauthorized();

    expect(graceProfileStatus($this, $other['access_token']))->toBe(200);
});

it('respeita a janela configurada em vez de um valor fixo', function (): void {
    config(['auth.refresh_grace_seconds' => 60]);

    graceRefresh($this, $this->session['refresh_token'])->assertOk();

    $this->travel(30)->seconds();

    graceRefresh($this, $this->session['refresh_token'])->assertOk();
});

it('recusa sem derrubar a sessão quando o par guardado some dentro da janela', function (): void {
    $rotated = graceRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');

    Cache::flush();

    graceRefresh($this, $this->session['refresh_token'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');

    expect(graceProfileStatus($this, $rotated['access_token']))->toBe(200);
});

it('espera a renovação concorrente em vez de disputar o mesmo token com ela', function (): void {
    $first = graceRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');

    $payload = RefreshTokenPayload::tryFrom(
        $this->session['refresh_token'],
        Passport::tokenEncryptionKey(app(Encrypter::class)),
    );

    Cache::lock('auth:refresh:lock:'.$payload->refreshTokenId, 30)->get();

    $second = graceRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');

    expect($second['access_token'])->toBe($first['access_token']);
});

it('recusa um refresh token que não abre', function (): void {
    graceRefresh($this, 'nao-e-um-token')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});
