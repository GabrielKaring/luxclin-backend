<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Services\Auth\PasswordResetService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

/*
 * O consumo do token e a gravação da senha acontecem na mesma transação, então
 * duas requisições simultâneas só se enxergam depois do commit. Estes testes
 * precisam de dados commitados e de uma segunda conexão real — o que a transação
 * do RefreshDatabase impediria.
 */
uses(DatabaseTruncation::class);

const RACE_RESET_URL = '/api/v1/auth/reset-password';

const RACE_OLD_PASSWORD = 'SenhaAntiga@2026';

const RACE_WINNER_PASSWORD = 'SenhaDaVencedora@2026';

const RACE_LOSER_PASSWORD = 'SenhaDaPerdedora@2026';

/**
 * A requisição rival, rodando na conexão paralela e commitando na hora: é ela que
 * consome o token enquanto a requisição sob teste ainda está no meio da transação.
 */
function raceRivalReset(string $token, string $password): void
{
    $original = config('database.default');

    config(['database.default' => 'concurrent']);

    try {
        app(PasswordResetService::class)->resetPassword($token, $password);
    } finally {
        config(['database.default' => $original]);
    }
}

/**
 * Faz a rival commitar depois que a requisição sob teste já leu o link como
 * disponível e antes de ela travar o usuário. Mais tarde a rival esperaria na
 * trava, que só se solta no commit desta mesma requisição.
 */
function raceAfterTokenRead(string $token, string $password): void
{
    $jaCorreu = false;

    DB::connection()->beforeExecuting(function (string $query) use (&$jaCorreu, $token, $password): void {
        if ($jaCorreu || ! (str_contains($query, 'from "users"') && str_contains($query, 'for update'))) {
            return;
        }

        $jaCorreu = true;

        raceRivalReset($token, $password);
    });
}

function raceReset(string $token, string $password): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson(RACE_RESET_URL, [
        'token' => $token,
        'password' => $password,
        'password_confirmation' => $password,
    ]);
}

function raceLogin(string $password): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/login', ['email' => 'ana@clinica.com', 'password' => $password]);
}

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('A corrida depende do isolamento READ COMMITTED do PostgreSQL.');
    }

    config(['database.connections.concurrent' => config('database.connections.pgsql')]);

    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    PassportProxyClient::configure();

    $this->user = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'ana@clinica.com',
        'password' => RACE_OLD_PASSWORD,
        'is_active' => true,
    ]);

    app(InvitationTokenRepositoryInterface::class)->store(
        $this->user->id,
        InvitationContext::PASSWORD_RESET,
        'token-disputado',
        now()->addMinutes(15),
    );
});

afterEach(function (): void {
    if (DB::getDriverName() === 'pgsql') {
        $this->truncateTablesForAllConnections();
    }
});

it('grava a senha uma única vez quando duas redefinições disputam o mesmo link', function (): void {
    raceAfterTokenRead('token-disputado', RACE_WINNER_PASSWORD);

    raceReset('token-disputado', RACE_LOSER_PASSWORD)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite uma nova redefinição de senha.']);

    $senhaGravada = (string) $this->user->fresh()->password;

    expect(Hash::check(RACE_WINNER_PASSWORD, $senhaGravada))->toBeTrue()
        ->and(Hash::check(RACE_LOSER_PASSWORD, $senhaGravada))->toBeFalse()
        ->and(Hash::check(RACE_OLD_PASSWORD, $senhaGravada))->toBeFalse();

    $linhas = DB::table('invitation_tokens')->where('user_id', $this->user->id)->get();

    expect($linhas)->toHaveCount(1)
        ->and($linhas->sole()->used_at)->not->toBeNull();
});

it('deixa entrar apenas com a senha da redefinição que venceu a disputa', function (): void {
    raceAfterTokenRead('token-disputado', RACE_WINNER_PASSWORD);

    raceReset('token-disputado', RACE_LOSER_PASSWORD)->assertUnprocessable();

    raceLogin(RACE_WINNER_PASSWORD)
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);

    raceLogin(RACE_LOSER_PASSWORD)->assertUnauthorized()->assertJsonPath('code', 'INVALID_CREDENTIALS');
    raceLogin(RACE_OLD_PASSWORD)->assertUnauthorized()->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('não deixa a redefinição perdedora reabrir a sessão que a vencedora derrubou', function (): void {
    $sessao = raceLogin(RACE_OLD_PASSWORD)->assertOk()->json('data');

    $payload = explode('.', (string) $sessao['access_token'])[1];
    $accessTokenId = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true)['jti'];

    raceAfterTokenRead('token-disputado', RACE_WINNER_PASSWORD);

    raceReset('token-disputado', RACE_LOSER_PASSWORD)->assertUnprocessable();

    $this->assertDatabaseHas('oauth_access_tokens', ['id' => $accessTokenId, 'revoked' => true]);

    app('auth')->forgetGuards();

    expect($this->withToken((string) $sessao['access_token'])->getJson('/api/v1/me')->getStatusCode())->toBe(401);
});

it('recusa a segunda redefinição que chega depois de commitada a primeira', function (): void {
    raceRivalReset('token-disputado', RACE_WINNER_PASSWORD);

    raceReset('token-disputado', RACE_LOSER_PASSWORD)
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite uma nova redefinição de senha.']);

    expect(Hash::check(RACE_WINNER_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();
});
