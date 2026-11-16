<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const LOGIN_TIMING_PASSWORD = 'Password123';

function loginTimingUser(string $email, bool $active): User
{
    return User::factory()->create([
        'clinic_id' => test()->clinic->id,
        'email' => $email,
        'password' => LOGIN_TIMING_PASSWORD,
        'is_active' => $active,
    ]);
}

function hashChecksOfLogin(string $email, string $password): int
{
    $real = app('hash');
    $checks = 0;

    $counting = Mockery::mock(HashManager::class, [app()])->makePartial();
    $counting->shouldReceive('check')->andReturnUsing(function (...$arguments) use ($real, &$checks): bool {
        $checks++;

        return $real->check(...$arguments);
    });

    Hash::swap($counting);

    try {
        test()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password])->assertUnauthorized();
    } finally {
        Hash::swap($real);
    }

    return $checks;
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    PassportProxyClient::configure();

    loginTimingUser('ativa@luxclin.app.br', active: true);
});

it('confere uma senha no login recusado de conta inexistente ou inativa, como na senha errada de conta ativa', function (Closure $attempt): void {
    $wrongPasswordOfActive = hashChecksOfLogin('ativa@luxclin.app.br', 'SenhaErrada123');

    expect($wrongPasswordOfActive)->toBe(1)
        ->and($attempt())->toBe($wrongPasswordOfActive);
})->with([
    'e-mail sem conta' => fn (): int => hashChecksOfLogin('ninguem@luxclin.app.br', 'SenhaErrada123'),
    'conta inativa com a senha certa' => function (): int {
        loginTimingUser('inativa@luxclin.app.br', active: false);

        return hashChecksOfLogin('inativa@luxclin.app.br', LOGIN_TIMING_PASSWORD);
    },
]);
