<?php

declare(strict_types=1);

use App\Services\Auth\AuthService;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Mockery\MockInterface;

it('AuthService::login lança ValidationException para erro invalid_credentials', function (): void {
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
        ->toThrow(ValidationException::class);
});

it('AuthService::login lança ValidationException com hint credentials', function (): void {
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
        ->toThrow(ValidationException::class);
});

it('AuthService::login lança ValidationException genérica para outros erros de token', function (): void {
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
        ->toThrow(ValidationException::class);
});

it('AuthService::refresh lança ValidationException para erro de refresh token', function (): void {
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
        ->toThrow(ValidationException::class);
});
