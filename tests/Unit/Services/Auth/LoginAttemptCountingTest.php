<?php

declare(strict_types=1);

use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;
use App\Services\Auth\AuthService;
use App\Services\Auth\LoginThrottleService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Response;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Mockery\MockInterface;
use Tests\Support\InMemoryLoginAuditLogRepository;

/** Faz o servidor OAuth recusar toda emissão com o erro informado. */
function oauthRefusesWith(string $error, int $status = 400): void
{
    test()->mock(AccessTokenController::class, function (MockInterface $mock) use ($error, $status): void {
        $mock->shouldReceive('issueToken')->andReturn(
            new Response(json_encode(['error' => $error]), $status, ['Content-Type' => 'application/json'])
        );
    });
}

/** Tentativas de login recusadas, o suficiente para abrir a espera se elas contarem. */
function refusedLogins(string $email, int $times = 5): void
{
    $service = app(AuthService::class);

    for ($i = 0; $i < $times; $i++) {
        try {
            $service->login($email, 'qualquer-senha');
        } catch (HttpResponseException) {
            // A recusa é o esperado; o que se observa é o efeito na contagem.
        }
    }
}

function waitOf(string $email): int
{
    return app(LoginThrottleService::class)->remainingWaitSeconds($email);
}

beforeEach(function (): void {
    // Sem trait de banco aqui: a trilha real gravaria linhas que nenhum rollback desfaz.
    app()->instance(LoginAuditLogRepositoryInterface::class, new InMemoryLoginAuditLogRepository);
});

// ─── Recusa por credencial conta como tentativa ───────────────────────────────

it('conta como tentativa a recusa por credencial inválida', function (): void {
    oauthRefusesWith('invalid_grant');

    refusedLogins('conta@luxclin.app.br');

    expect(waitOf('conta@luxclin.app.br'))->toBeGreaterThan(0);
});

it('conta como tentativa a recusa que o servidor OAuth não identifica', function (): void {
    oauthRefusesWith('erro_desconhecido');

    refusedLogins('conta@luxclin.app.br');

    expect(waitOf('conta@luxclin.app.br'))->toBeGreaterThan(0);
});

// ─── Erro de configuração não custa tentativa ao usuário ──────────────────────

it('não conta como tentativa o erro de configuração do servidor OAuth', function (string $error): void {
    oauthRefusesWith($error);

    refusedLogins('conta@luxclin.app.br', 10);

    expect(waitOf('conta@luxclin.app.br'))->toBe(0);
})->with(['invalid_client', 'unsupported_grant_type', 'server_error']);

// ─── A recusa é sempre a mesma para quem está do outro lado ───────────────────

it('responde credencial inválida seja qual for o erro do servidor OAuth', function (string $error): void {
    oauthRefusesWith($error);

    try {
        app(AuthService::class)->login('conta@luxclin.app.br', 'qualquer-senha');
    } catch (HttpResponseException $e) {
        expect($e->getResponse()->getStatusCode())->toBe(401)
            ->and(json_decode($e->getResponse()->getContent(), true)['code'])->toBe('INVALID_CREDENTIALS');

        return;
    }

    test()->fail('O login recusado pelo servidor OAuth deveria ter respondido credencial inválida.');
})->with(['invalid_grant', 'invalid_client', 'server_error', 'erro_desconhecido']);
