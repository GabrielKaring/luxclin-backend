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
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\AuthenticatedProfile;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

function graceRefresh(object $test, string $refreshToken): TestResponse
{
    return $test->postJson('/api/v1/auth/refresh', ['refresh_token' => $refreshToken]);
}

function graceIssuedAccessTokenCount(): int
{
    return DB::table('oauth_access_tokens')->count();
}

beforeEach(function (): void {
    $clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    PassportProxyClient::configure();

    $user = User::factory()->create([
        'clinic_id' => $clinic->id,
        'email' => 'grace@luxclin.app.br',
        'password' => 'Password123',
        'is_active' => true,
    ]);
    $user->assignRole('admin');

    $this->session = $this->postJson('/api/v1/auth/login', [
        'email' => 'grace@luxclin.app.br',
        'password' => 'Password123',
    ])->assertOk()->json('data');
});

it('devolve o par já emitido, sem emitir outro nem revogá-lo, quando o mesmo refresh token volta dentro da janela, e a sessão segue renovável', function (): void {
    $first = graceRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');

    $afterFirst = graceIssuedAccessTokenCount();

    $second = graceRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');

    expect($second['access_token'])->toBe($first['access_token'])
        ->and($second['refresh_token'])->toBe($first['refresh_token'])
        ->and(graceIssuedAccessTokenCount())->toBe($afterFirst)
        ->and(AuthenticatedProfile::statusFor($this, $first['access_token']))->toBe(200);

    $third = graceRefresh($this, $second['refresh_token'])->assertOk()->json('data');

    expect(AuthenticatedProfile::statusFor($this, $third['access_token']))->toBe(200);
});

it('recusa por reuso e invalida a cadeia inteira quando o token é reapresentado depois da janela padrão de dez segundos', function (): void {
    $rotated = graceRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');

    expect(AuthenticatedProfile::statusFor($this, $rotated['access_token']))->toBe(200);

    $this->travel(11)->seconds();

    graceRefresh($this, $this->session['refresh_token'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'REFRESH_TOKEN_REUSED');

    expect(AuthenticatedProfile::statusFor($this, $rotated['access_token']))->toBe(401)
        ->and(graceRefresh($this, $rotated['refresh_token'])->getStatusCode())->toBe(401);
});

it('preserva as outras sessões do usuário ao invalidar a cadeia comprometida', function (): void {
    $other = $this->postJson('/api/v1/auth/login', [
        'email' => 'grace@luxclin.app.br',
        'password' => 'Password123',
    ])->assertOk()->json('data');

    graceRefresh($this, $this->session['refresh_token'])->assertOk();

    $this->travel(11)->seconds();

    graceRefresh($this, $this->session['refresh_token'])->assertUnauthorized();

    expect(AuthenticatedProfile::statusFor($this, $other['access_token']))->toBe(200);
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

    expect(AuthenticatedProfile::statusFor($this, $rotated['access_token']))->toBe(200);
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
