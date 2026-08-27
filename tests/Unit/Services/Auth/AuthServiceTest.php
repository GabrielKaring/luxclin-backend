<?php

declare(strict_types=1);

use App\Repositories\Contracts\LoginAuditLogRepositoryInterface;
use App\Services\Auth\AuthService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Response;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Mockery\MockInterface;
use Tests\Support\InMemoryLoginAuditLogRepository;

beforeEach(function (): void {
    // Sem trait de banco aqui: a trilha real gravaria linhas que nenhum rollback desfaz.
    app()->instance(LoginAuditLogRepositoryInterface::class, new InMemoryLoginAuditLogRepository);
});

it('AuthService::login lança HttpResponseException para erro invalid_credentials', function (): void {
    $this->mock(AccessTokenController::class, function (MockInterface $mock): void {
        $mock->shouldReceive('issueToken')->andReturn(
            new Response(
                json_encode(['error' => 'invalid_credentials', 'hint' => '', 'message' => 'invalid']),
                401,
                ['Content-Type' => 'application/json']
            )
        );
    });

    $service = app(AuthService::class);

    expect(fn () => $service->login('test@test.com', 'wrong'))
        ->toThrow(HttpResponseException::class);
});

it('AuthService::login lança HttpResponseException com hint credentials', function (): void {
    $this->mock(AccessTokenController::class, function (MockInterface $mock): void {
        $mock->shouldReceive('issueToken')->andReturn(
            new Response(
                json_encode(['error' => 'invalid_grant', 'hint' => 'Check the credentials were correct']),
                400,
                ['Content-Type' => 'application/json']
            )
        );
    });

    $service = app(AuthService::class);

    expect(fn () => $service->login('test@test.com', 'wrong'))
        ->toThrow(HttpResponseException::class);
});

it('AuthService::login lança HttpResponseException genérica para outros erros de token', function (): void {
    $this->mock(AccessTokenController::class, function (MockInterface $mock): void {
        $mock->shouldReceive('issueToken')->andReturn(
            new Response(
                json_encode(['error' => 'server_error', 'hint' => '']),
                500,
                ['Content-Type' => 'application/json']
            )
        );
    });

    $service = app(AuthService::class);

    expect(fn () => $service->login('test@test.com', 'pass'))
        ->toThrow(HttpResponseException::class);
});

it('AuthService::refresh lança HttpResponseException para erro de refresh token', function (): void {
    $this->mock(AccessTokenController::class, function (MockInterface $mock): void {
        $mock->shouldReceive('issueToken')->andReturn(
            new Response(
                json_encode(['error' => 'invalid_grant', 'hint' => 'Token expired']),
                400,
                ['Content-Type' => 'application/json']
            )
        );
    });

    $service = app(AuthService::class);

    expect(fn () => $service->refresh('fake-refresh-token'))
        ->toThrow(HttpResponseException::class);
});
