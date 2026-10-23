<?php

declare(strict_types=1);

use App\Exceptions\ResourceConflictException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Exceptions;
use League\OAuth2\Server\Exception\OAuthServerException;

it('não reporta ResourceConflictException, porque conflito de agenda é fluxo normal de uso', function (): void {
    $handler = app(ExceptionHandler::class);

    expect($handler->shouldReport(new ResourceConflictException('conflito de horário')))->toBeFalse();
});

it('reporta OAuthServerException só quando não é token recusado', function (Closure $exception, bool $reported): void {
    expect(app(ExceptionHandler::class)->shouldReport($exception()))->toBe($reported);
})->with([
    'access_denied' => [fn () => OAuthServerException::accessDenied('token inválido'), false],
    'invalid_grant' => [fn () => OAuthServerException::invalidGrant('refresh revogado'), true],
    'server_error' => [fn () => OAuthServerException::serverError('falha do servidor de autorização'), true],
]);

it('responde 401 UNAUTHENTICATED a token inválido em rota autenticada sem reportar a recusa', function (): void {
    Exceptions::fake();

    $this->withToken('token-que-nao-e-um-jwt')
        ->getJson('/api/v1/me')
        ->assertUnauthorized()
        ->assertExactJson(['error' => true, 'code' => 'UNAUTHENTICATED', 'message' => 'Não autenticado.']);

    Exceptions::assertNothingReported();
});
