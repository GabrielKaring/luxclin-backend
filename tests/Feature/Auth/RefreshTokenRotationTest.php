<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\RefreshTokenRotationRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Client as PassportClient;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

/**
 * Cria um par access/refresh direto nas tabelas do Passport. O que está sob teste é o
 * rastreamento da cadeia, não a emissão — montar os pares à mão deixa os ids explícitos.
 */
function rotationPair(User $user, string $clientId, string $accessTokenId, string $refreshTokenId): void
{
    Passport::token()->forceCreate([
        'id' => $accessTokenId,
        'user_id' => $user->id,
        'client_id' => $clientId,
        'scopes' => ['*'],
        'revoked' => false,
        'expires_at' => now()->addHour(),
    ]);

    Passport::refreshToken()->forceCreate([
        'id' => $refreshTokenId,
        'access_token_id' => $accessTokenId,
        'revoked' => false,
        'expires_at' => now()->addDays(7),
    ]);
}

function rotationFamilyOf(string $refreshTokenId): ?string
{
    return DB::table('oauth_refresh_token_rotations')
        ->where('refresh_token_id', $refreshTokenId)
        ->value('family_id');
}

beforeEach(function (): void {
    $this->rotations = app(RefreshTokenRotationRepositoryInterface::class);

    $clinic = Clinic::factory()->create();
    $this->user = User::factory()->create(['clinic_id' => $clinic->id]);

    $this->client = PassportClient::forceCreate([
        'name' => 'Test Password Client',
        'secret' => null,
        'provider' => 'users',
        'redirect_uris' => [],
        'grant_types' => ['password', 'refresh_token'],
        'revoked' => false,
    ]);
});

it('abre uma família nova quando o token trocado nasceu de um login', function (): void {
    rotationPair($this->user, $this->client->id, 'access-0', 'refresh-0');
    rotationPair($this->user, $this->client->id, 'access-1', 'refresh-1');

    $this->rotations->record('refresh-0', 'access-1');

    expect(rotationFamilyOf('refresh-0'))->not->toBeNull();
});

it('mantém a mesma família ao longo de rotações encadeadas', function (): void {
    rotationPair($this->user, $this->client->id, 'access-0', 'refresh-0');
    rotationPair($this->user, $this->client->id, 'access-1', 'refresh-1');
    rotationPair($this->user, $this->client->id, 'access-2', 'refresh-2');

    $this->rotations->record('refresh-0', 'access-1');
    $this->rotations->record('refresh-1', 'access-2');

    expect(rotationFamilyOf('refresh-1'))->toBe(rotationFamilyOf('refresh-0'));
});

it('separa em famílias distintas duas sessões independentes do mesmo usuário', function (): void {
    rotationPair($this->user, $this->client->id, 'phone-access-0', 'phone-refresh-0');
    rotationPair($this->user, $this->client->id, 'phone-access-1', 'phone-refresh-1');
    rotationPair($this->user, $this->client->id, 'desk-access-0', 'desk-refresh-0');
    rotationPair($this->user, $this->client->id, 'desk-access-1', 'desk-refresh-1');

    $this->rotations->record('phone-refresh-0', 'phone-access-1');
    $this->rotations->record('desk-refresh-0', 'desk-access-1');

    expect(rotationFamilyOf('desk-refresh-0'))->not->toBe(rotationFamilyOf('phone-refresh-0'));
});

it('não encontra rotação para um refresh token que nunca foi trocado', function (): void {
    rotationPair($this->user, $this->client->id, 'access-0', 'refresh-0');

    expect($this->rotations->findByRefreshToken('refresh-0'))->toBeNull();
});

it('descreve a rotação em que o refresh token foi consumido', function (): void {
    Carbon::setTestNow('2026-08-17 10:00:00');

    rotationPair($this->user, $this->client->id, 'access-0', 'refresh-0');
    rotationPair($this->user, $this->client->id, 'access-1', 'refresh-1');

    $this->rotations->record('refresh-0', 'access-1');

    $rotation = $this->rotations->findByRefreshToken('refresh-0');

    expect($rotation->refreshTokenId)->toBe('refresh-0')
        ->and($rotation->accessTokenId)->toBe('access-1')
        ->and($rotation->rotatedAt->toDateTimeString())->toBe('2026-08-17 10:00:00');
});

it('revoga todos os pares da cadeia comprometida', function (): void {
    rotationPair($this->user, $this->client->id, 'access-0', 'refresh-0');
    rotationPair($this->user, $this->client->id, 'access-1', 'refresh-1');
    rotationPair($this->user, $this->client->id, 'access-2', 'refresh-2');

    $this->rotations->record('refresh-0', 'access-1');
    $this->rotations->record('refresh-1', 'access-2');

    $this->rotations->revokeFamily(rotationFamilyOf('refresh-0'));

    expect(Passport::token()->newQuery()->whereKey('access-1')->value('revoked'))->toBeTrue()
        ->and(Passport::token()->newQuery()->whereKey('access-2')->value('revoked'))->toBeTrue()
        ->and(Passport::refreshToken()->newQuery()->whereKey('refresh-1')->value('revoked'))->toBeTrue()
        ->and(Passport::refreshToken()->newQuery()->whereKey('refresh-2')->value('revoked'))->toBeTrue();
});

it('não derruba as outras sessões do usuário ao invalidar uma cadeia', function (): void {
    rotationPair($this->user, $this->client->id, 'phone-access-0', 'phone-refresh-0');
    rotationPair($this->user, $this->client->id, 'phone-access-1', 'phone-refresh-1');
    rotationPair($this->user, $this->client->id, 'desk-access-0', 'desk-refresh-0');
    rotationPair($this->user, $this->client->id, 'desk-access-1', 'desk-refresh-1');

    $this->rotations->record('phone-refresh-0', 'phone-access-1');
    $this->rotations->record('desk-refresh-0', 'desk-access-1');

    $this->rotations->revokeFamily(rotationFamilyOf('phone-refresh-0'));

    expect(Passport::token()->newQuery()->whereKey('desk-access-1')->value('revoked'))->toBeFalse()
        ->and(Passport::refreshToken()->newQuery()->whereKey('desk-refresh-1')->value('revoked'))->toBeFalse();
});

it('descarta as rotações velhas e preserva as que ainda podem ser reapresentadas', function (): void {
    Carbon::setTestNow('2026-08-01 10:00:00');
    rotationPair($this->user, $this->client->id, 'old-access-0', 'old-refresh-0');
    rotationPair($this->user, $this->client->id, 'old-access-1', 'old-refresh-1');
    $this->rotations->record('old-refresh-0', 'old-access-1');

    Carbon::setTestNow('2026-08-17 10:00:00');
    rotationPair($this->user, $this->client->id, 'new-access-0', 'new-refresh-0');
    rotationPair($this->user, $this->client->id, 'new-access-1', 'new-refresh-1');
    $this->rotations->record('new-refresh-0', 'new-access-1');

    $this->rotations->pruneRotatedBefore(Carbon::parse('2026-08-10 10:00:00'));

    expect($this->rotations->findByRefreshToken('old-refresh-0'))->toBeNull()
        ->and($this->rotations->findByRefreshToken('new-refresh-0'))->not->toBeNull();
});

it('deixa para a execução seguinte a poda que passar do teto de cinco mil linhas', function (): void {
    $cutoff = now();

    $rows = collect(range(1, 5001))->map(fn (int $index): array => [
        'refresh_token_id' => sprintf('refresh-velho-%05d', $index),
        'family_id' => (string) Str::uuid(),
        'access_token_id' => sprintf('access-velho-%05d', $index),
        'rotated_at' => now()->subMonth(),
    ]);

    $rows->chunk(1000)->each(fn ($chunk) => DB::table('oauth_refresh_token_rotations')->insert($chunk->all()));

    $this->rotations->pruneRotatedBefore($cutoff);

    expect(DB::table('oauth_refresh_token_rotations')->count())->toBe(1);

    $this->rotations->pruneRotatedBefore($cutoff);

    expect(DB::table('oauth_refresh_token_rotations')->count())->toBe(0);
});
