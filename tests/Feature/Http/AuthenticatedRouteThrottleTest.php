<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const AUTHENTICATED_WRITE_URL = '/api/v1/users';

const AUTHENTICATED_READ_URL = '/api/v1/me';

const AUTHENTICATED_WRITE_PER_MINUTE = 60;

function authenticatedThrottleMember(string $clinicId): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, 'is_active' => true]);
    $user->assignRole('admin');

    return $user;
}

function authenticatedThrottleWrite(): TestResponse
{
    return test()->postJson(AUTHENTICATED_WRITE_URL, []);
}

function authenticatedThrottleRead(): TestResponse
{
    return test()->getJson(AUTHENTICATED_READ_URL);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->user = authenticatedThrottleMember($this->clinic->id);
});

it('recusa com 429, no envelope padronizado e com Retry-After, a escrita que passa do teto por minuto', function (): void {
    Passport::actingAs($this->user);

    foreach (range(1, AUTHENTICATED_WRITE_PER_MINUTE) as $_) {
        authenticatedThrottleWrite();
    }

    $response = authenticatedThrottleWrite()->assertStatus(429);

    expect($response->json())->toBe([
        'error' => true,
        'code' => 'TOO_MANY_REQUESTS',
        'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.',
    ]);

    expect((int) $response->headers->get('Retry-After'))
        ->toBeGreaterThan(0)
        ->toBeLessThanOrEqual(60);
});

it('não gasta o teto de escrita de um usuário com as requisições de outro usuário', function (): void {
    $otherUser = authenticatedThrottleMember($this->clinic->id);

    Passport::actingAs($this->user);

    foreach (range(1, AUTHENTICATED_WRITE_PER_MINUTE) as $_) {
        authenticatedThrottleWrite();
    }

    authenticatedThrottleWrite()->assertStatus(429);

    Passport::actingAs($otherUser);

    authenticatedThrottleWrite()->assertStatus(422);
});

it('não bloqueia a leitura do mesmo usuário depois que a escrita estoura o teto', function (): void {
    config([
        'auth.route_throttle.write_per_minute' => 2,
        'auth.route_throttle.read_per_minute' => 2,
    ]);

    Passport::actingAs($this->user);

    authenticatedThrottleWrite()->assertStatus(422);
    authenticatedThrottleWrite()->assertStatus(422);

    authenticatedThrottleWrite()->assertStatus(429);

    authenticatedThrottleRead()->assertOk();
});

it('aplica o teto de escrita configurado, e não um valor travado na inicialização', function (): void {
    config(['auth.route_throttle.write_per_minute' => 2]);

    Passport::actingAs($this->user);

    authenticatedThrottleWrite()->assertStatus(422);
    authenticatedThrottleWrite()->assertStatus(422);

    authenticatedThrottleWrite()->assertStatus(429);
});

it('não aplica teto de rota autenticada à rota pública de health check', function (): void {
    foreach (range(1, AUTHENTICATED_WRITE_PER_MINUTE + 5) as $_) {
        test()->getJson('/api/health')->assertOk();
    }
});
