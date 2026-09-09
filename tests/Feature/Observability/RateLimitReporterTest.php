<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const RATE_LIMIT_REPORTER_READ_PER_MINUTE = 2;

function rateLimitReporterMember(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function rateLimitReporterClientRoute(User $client): TestResponse
{
    return test()->getJson("/api/v1/clients/{$client->id}");
}

function rateLimitReporterMeRoute(): TestResponse
{
    return test()->getJson('/api/v1/me');
}

beforeEach(function (): void {
    config(['auth.route_throttle.read_per_minute' => RATE_LIMIT_REPORTER_READ_PER_MINUTE]);

    $this->clinic = Clinic::factory()->create();
    $this->admin = rateLimitReporterMember($this->clinic->id, 'admin');
    $this->client = rateLimitReporterMember($this->clinic->id, 'client');
});

it('grava no canal throttle a rota como padrão sem o id do cliente, junto com method, roles e clinic_id', function (): void {
    Passport::actingAs($this->admin);

    $reportedContext = null;

    Log::partialMock()->shouldReceive('channel')->once()->with('throttle')->andReturnSelf();
    Log::shouldReceive('warning')->once()
        ->withArgs(function (string $message, array $context) use (&$reportedContext): bool {
            $reportedContext = $context;

            return $message === 'Teto de requisição estourado.';
        });

    foreach (range(1, RATE_LIMIT_REPORTER_READ_PER_MINUTE) as $_) {
        rateLimitReporterClientRoute($this->client)->assertOk();
    }

    rateLimitReporterClientRoute($this->client)->assertStatus(429);

    expect($reportedContext)
        ->toHaveKeys(['method', 'route', 'roles', 'clinic_id'])
        ->and($reportedContext['method'])->toBe('GET')
        ->and($reportedContext['route'])->toContain('clients/{client}')
        ->and($reportedContext['route'])->not->toContain((string) $this->client->id)
        ->and($reportedContext['roles'])->toBe(['admin'])
        ->and($reportedContext['clinic_id'])->toBe($this->clinic->id);

    $flattenedContext = json_encode($reportedContext);

    expect($flattenedContext)
        ->not->toContain($this->client->email)
        ->not->toContain($this->client->name)
        ->not->toContain($this->admin->email)
        ->not->toContain((string) $this->admin->id);
});

it('reporta ao canal throttle com roles nulas e clinic_id nulo quando o teto estourado é de uma rota pública sem usuário autenticado', function (): void {
    PassportProxyClient::configure();

    $reportedContext = null;

    $realLogManager = app('log');
    $logMock = Mockery::mock($realLogManager)->makePartial();

    $throttleChannel = Mockery::mock();
    $throttleChannel->shouldReceive('warning')->once()
        ->withArgs(function (string $message, array $context) use (&$reportedContext): bool {
            $reportedContext = $context;

            return $message === 'Teto de requisição estourado.';
        });

    $logMock->shouldReceive('channel')->once()->with('throttle')->andReturn($throttleChannel);
    Log::swap($logMock);

    $attemptLogin = fn (): TestResponse => test()->postJson('/api/v1/auth/login', [
        'email' => 'nao-existe@example.com',
        'password' => 'senha-errada',
    ]);

    foreach (range(1, 30) as $_) {
        $attemptLogin();
    }

    $attemptLogin()->assertStatus(429);

    expect($reportedContext)
        ->toHaveKeys(['method', 'route', 'roles', 'clinic_id'])
        ->and($reportedContext['roles'])->toBeNull()
        ->and($reportedContext['clinic_id'])->toBeNull();
});

it('mantém a resposta 429 padronizada quando o canal de log lança exceção ao reportar o estouro', function (): void {
    Passport::actingAs($this->admin);

    Log::partialMock()->shouldReceive('channel')->once()->with('throttle')
        ->andThrow(new RuntimeException('canal de log indisponível'));
    Log::shouldReceive('warning')->once()
        ->with('Não foi possível reportar o estouro de teto.', Mockery::type('array'));

    foreach (range(1, RATE_LIMIT_REPORTER_READ_PER_MINUTE) as $_) {
        rateLimitReporterClientRoute($this->client)->assertOk();
    }

    $response = rateLimitReporterClientRoute($this->client);

    $response->assertStatus(429);

    expect($response->json())->toBe([
        'error' => true,
        'code' => 'TOO_MANY_REQUESTS',
        'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.',
    ]);

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
});

it('escreve uma única linha no canal throttle quando o mesmo teto estoura duas vezes seguidas dentro da janela de deduplicação', function (): void {
    $this->travelTo('2026-01-01 00:00:00');

    Passport::actingAs($this->admin);

    Log::partialMock()->shouldReceive('channel')->once()->with('throttle')->andReturnSelf();
    Log::shouldReceive('warning')->once()->with('Teto de requisição estourado.', Mockery::type('array'));

    foreach (range(1, RATE_LIMIT_REPORTER_READ_PER_MINUTE) as $_) {
        rateLimitReporterClientRoute($this->client)->assertOk();
    }

    rateLimitReporterClientRoute($this->client)->assertStatus(429);
    rateLimitReporterClientRoute($this->client)->assertStatus(429);
});

it('volta a escrever no canal throttle depois que a janela de deduplicação passa', function (): void {
    $this->travelTo('2026-01-01 00:00:00');

    Passport::actingAs($this->admin);

    Log::partialMock()->shouldReceive('channel')->twice()->with('throttle')->andReturnSelf();
    Log::shouldReceive('warning')->twice()->with('Teto de requisição estourado.', Mockery::type('array'));

    foreach (range(1, RATE_LIMIT_REPORTER_READ_PER_MINUTE) as $_) {
        rateLimitReporterClientRoute($this->client)->assertOk();
    }

    rateLimitReporterClientRoute($this->client)->assertStatus(429);
    rateLimitReporterClientRoute($this->client)->assertStatus(429);

    $this->travelTo('2026-01-01 00:01:01');

    foreach (range(1, RATE_LIMIT_REPORTER_READ_PER_MINUTE) as $_) {
        rateLimitReporterClientRoute($this->client)->assertOk();
    }

    rateLimitReporterClientRoute($this->client)->assertStatus(429);
});

it('não repete o aviso de canal indisponível quando o segundo estouro cai na mesma janela de deduplicação', function (): void {
    Passport::actingAs($this->admin);

    Log::partialMock()->shouldReceive('channel')->once()->with('throttle')
        ->andThrow(new RuntimeException('canal de log indisponível'));
    Log::shouldReceive('warning')->once()
        ->with('Não foi possível reportar o estouro de teto.', Mockery::type('array'));

    foreach (range(1, RATE_LIMIT_REPORTER_READ_PER_MINUTE) as $_) {
        rateLimitReporterClientRoute($this->client)->assertOk();
    }

    rateLimitReporterClientRoute($this->client)->assertStatus(429);
    rateLimitReporterClientRoute($this->client)->assertStatus(429);
});

it('separa a chave de deduplicação entre dois usuários autenticados que estouram o mesmo teto na mesma origem', function (): void {
    $secondAdmin = rateLimitReporterMember($this->clinic->id, 'admin');

    $realLogManager = app('log');
    $logMock = Mockery::mock($realLogManager)->makePartial();

    $throttleChannel = Mockery::mock();
    $throttleChannel->shouldReceive('warning')->twice()->with('Teto de requisição estourado.', Mockery::type('array'));

    $logMock->shouldReceive('channel')->twice()->with('throttle')->andReturn($throttleChannel);
    Log::swap($logMock);

    Passport::actingAs($this->admin);

    foreach (range(1, RATE_LIMIT_REPORTER_READ_PER_MINUTE) as $_) {
        rateLimitReporterClientRoute($this->client)->assertOk();
    }

    rateLimitReporterClientRoute($this->client)->assertStatus(429);

    Passport::actingAs($secondAdmin);

    foreach (range(1, RATE_LIMIT_REPORTER_READ_PER_MINUTE) as $_) {
        rateLimitReporterClientRoute($this->client)->assertOk();
    }

    rateLimitReporterClientRoute($this->client)->assertStatus(429);
});

it('grava clinic_id nulo sem quebrar quando o usuário autenticado não pertence a nenhuma clínica', function (): void {
    $orphan = User::factory()->create(['clinic_id' => null, 'is_active' => true]);

    Passport::actingAs($orphan);

    $reportedContext = null;

    Log::partialMock()->shouldReceive('channel')->once()->with('throttle')->andReturnSelf();
    Log::shouldReceive('warning')->once()
        ->withArgs(function (string $message, array $context) use (&$reportedContext): bool {
            $reportedContext = $context;

            return true;
        });

    foreach (range(1, RATE_LIMIT_REPORTER_READ_PER_MINUTE) as $_) {
        rateLimitReporterMeRoute()->assertOk();
    }

    rateLimitReporterMeRoute()->assertStatus(429);

    expect($reportedContext['clinic_id'])->toBeNull()
        ->and($reportedContext['roles'])->toBe([]);
});
