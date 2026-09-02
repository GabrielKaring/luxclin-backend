<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\RefreshTokenRotationRepositoryInterface;
use App\Repositories\Contracts\TokenRepositoryInterface;
use App\Support\RefreshTokenPayload;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Mockery\MockInterface;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\AuthenticatedProfile;
use Tests\Support\HookedRotationRepository;
use Tests\Support\OAuthTokenRow;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

function purgeRefresh(object $test, string $refreshToken): TestResponse
{
    return $test->postJson('/api/v1/auth/refresh', ['refresh_token' => $refreshToken]);
}

function purgeSeedAccessToken(string $id, CarbonInterface $expiresAt): void
{
    OAuthTokenRow::insert('oauth_access_tokens', $id, $expiresAt);
}

function purgeAccessTokenExists(string $id): bool
{
    return OAuthTokenRow::exists('oauth_access_tokens', $id);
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

describe('janela de retenção', function (): void {
    it('apaga a linha do lado de fora da janela e retém a de dentro', function (?int $retentionHours, int $expiredMinutes, int $retainedMinutes): void {
        if ($retentionHours !== null) {
            config(['auth.oauth_purge.retention_hours' => $retentionHours]);
        }

        purgeSeedAccessToken('token-fora-da-janela', now()->subMinutes($expiredMinutes));
        purgeSeedAccessToken('token-dentro-da-janela', now()->subMinutes($retainedMinutes));

        purgeRefresh($this, $this->session['refresh_token'])->assertOk();

        expect(purgeAccessTokenExists('token-fora-da-janela'))->toBeFalse()
            ->and(purgeAccessTokenExists('token-dentro-da-janela'))->toBeTrue();
    })->with([
        'padrão de 168 horas' => [null, 169 * 60, 167 * 60],
        'reconfigurada para 1 hora' => [1, 120, 30],
    ]);

    it('corta em agora, e nunca no futuro, quando a retenção não é positiva', function (int $retentionHours): void {
        config(['auth.oauth_purge.retention_hours' => $retentionHours]);

        purgeSeedAccessToken('token-vencido', now()->subMinute());
        purgeSeedAccessToken('token-ainda-valido', now()->addHour());

        purgeRefresh($this, $this->session['refresh_token'])->assertOk();

        expect(purgeAccessTokenExists('token-vencido'))->toBeFalse()
            ->and(purgeAccessTokenExists('token-ainda-valido'))->toBeTrue();
    })->with(['zero' => 0, 'negativa' => -24]);
});

it('recusa por reuso e derruba a cadeia inteira depois de o expurgo ter passado', function (): void {
    purgeSeedAccessToken('token-vencido', now()->subHours(200));

    $first = purgeRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');
    $second = purgeRefresh($this, $first['refresh_token'])->assertOk()->json('data');

    $this->travel((int) config('auth.refresh_grace_seconds') + 1)->seconds();

    app(TokenRepositoryInterface::class)->purgeExpiredBefore(now());

    expect(purgeAccessTokenExists('token-vencido'))->toBeFalse()
        ->and(AuthenticatedProfile::statusFor($this, $second['access_token']))->toBe(200);

    purgeRefresh($this, $this->session['refresh_token'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'REFRESH_TOKEN_REUSED');

    expect(AuthenticatedProfile::statusFor($this, $second['access_token']))->toBe(401)
        ->and(purgeRefresh($this, $second['refresh_token'])->getStatusCode())->toBe(401);
});

it('derruba a cadeia inteira no reuso mesmo com o expurgo caindo entre a revogação e a herança da família', function (): void {
    $purgesDuringRotation = 0;

    app()->instance(RefreshTokenRotationRepositoryInterface::class, new HookedRotationRepository(
        app(RefreshTokenRotationRepositoryInterface::class),
        beforeRecord: function () use (&$purgesDuringRotation): void {
            $purgesDuringRotation++;

            app(TokenRepositoryInterface::class)->purgeExpiredBefore(now());
        },
    ));

    $first = purgeRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');
    $second = purgeRefresh($this, $first['refresh_token'])->assertOk()->json('data');

    $this->travel((int) config('auth.refresh_grace_seconds') + 1)->seconds();

    expect(AuthenticatedProfile::statusFor($this, $second['access_token']))->toBe(200);

    purgeRefresh($this, $this->session['refresh_token'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'REFRESH_TOKEN_REUSED');

    expect(AuthenticatedProfile::statusFor($this, $second['access_token']))->toBe(401)
        ->and($purgesDuringRotation)->toBe(2);
});

it('devolve o par novo e registra aviso quando a poda das rotações falha', function (): void {
    $failure = new RuntimeException('poda das rotações indisponível');

    app()->instance(RefreshTokenRotationRepositoryInterface::class, new HookedRotationRepository(
        app(RefreshTokenRotationRepositoryInterface::class),
        beforePrune: fn () => throw $failure,
    ));

    Log::spy();

    $data = purgeRefresh($this, $this->session['refresh_token'])->assertOk()->json('data');

    expect($data['access_token'])->not->toBe($this->session['access_token']);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => ($context['exception'] ?? null) === $failure)
        ->once();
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
