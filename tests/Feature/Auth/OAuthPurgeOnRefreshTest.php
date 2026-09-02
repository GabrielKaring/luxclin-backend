<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\TokenRepositoryInterface;
use App\Support\RefreshTokenPayload;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Mockery\MockInterface;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

function purgeRefresh(object $test, string $refreshToken): TestResponse
{
    return $test->postJson('/api/v1/auth/refresh', ['refresh_token' => $refreshToken]);
}

function purgeSeedAccessToken(string $id, CarbonInterface $expiresAt): void
{
    DB::table('oauth_access_tokens')->insert([
        'id' => $id,
        'user_id' => (string) Str::uuid(),
        'client_id' => (string) Str::uuid(),
        'name' => null,
        'scopes' => '[]',
        'revoked' => false,
        'created_at' => now(),
        'updated_at' => now(),
        'expires_at' => $expiresAt,
    ]);
}

function purgeAccessTokenExists(string $id): bool
{
    return DB::table('oauth_access_tokens')->where('id', $id)->exists();
}

function purgeRotationLockKey(string $refreshToken): string
{
    $payload = RefreshTokenPayload::tryFrom($refreshToken, Passport::tokenEncryptionKey(app(Encrypter::class)));

    return 'auth:refresh:lock:'.$payload->refreshTokenId;
}

beforeEach(function (): void {
    $clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    PassportProxyClient::configure();

    User::factory()->create([
        'clinic_id' => $clinic->id,
        'email' => 'purge@luxclin.com',
        'password' => 'Password123',
        'is_active' => true,
    ])->assignRole('admin');

    $this->session = $this->postJson('/api/v1/auth/login', [
        'email' => 'purge@luxclin.com',
        'password' => 'Password123',
    ])->assertOk()->json('data');
});

it('apaga na renovação apenas o que passou da janela de retenção', function (): void {
    purgeSeedAccessToken('token-alem-da-retencao', now()->subHours(200));
    purgeSeedAccessToken('token-dentro-da-retencao', now()->subHour());

    purgeRefresh($this, $this->session['refresh_token'])->assertOk();

    expect(purgeAccessTokenExists('token-alem-da-retencao'))->toBeFalse()
        ->and(purgeAccessTokenExists('token-dentro-da-retencao'))->toBeTrue();
});

it('expurga com a trava da rotação já liberada', function (): void {
    $lockKey = purgeRotationLockKey($this->session['refresh_token']);
    $rotationLockWasFree = null;

    $this->mock(TokenRepositoryInterface::class, function (MockInterface $mock) use ($lockKey, &$rotationLockWasFree): void {
        $mock->shouldReceive('purgeExpiredBefore')->once()->andReturnUsing(function () use ($lockKey, &$rotationLockWasFree): void {
            $lock = Cache::lock($lockKey, 5);
            $rotationLockWasFree = $lock->get();

            if ($rotationLockWasFree) {
                $lock->release();
            }
        });
    });

    purgeRefresh($this, $this->session['refresh_token'])->assertOk();

    expect($rotationLockWasFree)->toBeTrue();
});

it('devolve o par novo e registra aviso quando o expurgo falha', function (): void {
    $failure = new RuntimeException('banco indisponível');

    $this->mock(TokenRepositoryInterface::class, function (MockInterface $mock) use ($failure): void {
        $mock->shouldReceive('purgeExpiredBefore')->once()->andThrow($failure);
    });

    Log::spy();

    $data = purgeRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');

    expect($data['access_token'])->not->toBe($this->session['access_token']);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => ($context['exception'] ?? null) === $failure)
        ->once();
});

it('não expurga quando a renovação desiste de esperar pela trava da rotação', function (): void {
    purgeSeedAccessToken('token-alem-da-retencao', now()->subHours(200));

    Cache::lock(purgeRotationLockKey($this->session['refresh_token']), 30)->get();

    purgeRefresh($this, $this->session['refresh_token'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');

    expect(purgeAccessTokenExists('token-alem-da-retencao'))->toBeTrue();
});

describe('intervalo mínimo entre expurgos', function (): void {
    it('não repete o expurgo na renovação seguinte', function (int $minutes): void {
        config(['auth.oauth_purge.min_interval_minutes' => $minutes]);

        $rotated = purgeRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');

        purgeSeedAccessToken('token-alem-da-retencao', now()->subHours(200));

        purgeRefresh($this, $rotated['refresh_token'])->assertOk();

        expect(purgeAccessTokenExists('token-alem-da-retencao'))->toBeTrue();
    })->with(['padrão de uma hora' => 60, 'zero cai no piso de um minuto' => 0]);

    it('volta a expurgar na renovação seguinte ao intervalo', function (int $minutes, int $secondsAhead): void {
        config(['auth.oauth_purge.min_interval_minutes' => $minutes]);

        $rotated = purgeRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');

        purgeSeedAccessToken('token-alem-da-retencao', now()->subHours(200));

        $this->travel($secondsAhead)->seconds();

        purgeRefresh($this, $rotated['refresh_token'])->assertOk();

        expect(purgeAccessTokenExists('token-alem-da-retencao'))->toBeFalse();
    })->with(['padrão de uma hora' => [60, 3601], 'zero cai no piso de um minuto' => [0, 61]]);
});
