<?php

declare(strict_types=1);

namespace App\OAuth\Grants;

use App\Enums\InvitationContext;
use App\Models\User;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use DateInterval;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AbstractGrant;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\RequestAccessTokenEvent;
use League\OAuth2\Server\RequestEvent;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Troca o convite de onboarding por uma sessão.
 *
 * É um grant, e não emissão avulsa de token, para que a sessão do owner nasça
 * igual à de qualquer login: mesmo par de access e refresh, mesma rotação, mesma
 * expiração. O convite é a credencial — o owner ainda não tem senha.
 */
class ClinicOnboardingGrant extends AbstractGrant
{
    public function __construct(
        private readonly InvitationTokenRepositoryInterface $invitations,
        private readonly UserRepositoryInterface $users,
        RefreshTokenRepositoryInterface $refreshTokenRepository,
    ) {
        $this->setRefreshTokenRepository($refreshTokenRepository);
    }

    /**
     * @throws OAuthServerException
     */
    public function respondToAccessTokenRequest(
        ServerRequestInterface $request,
        ResponseTypeInterface $responseType,
        DateInterval $accessTokenTTL,
    ): ResponseTypeInterface {
        $token = $this->getRequestParameter('token', $request);

        if (! is_string($token) || $token === '') {
            throw OAuthServerException::invalidRequest('token');
        }

        $client = $this->validateClient($request);
        $context = InvitationContext::CLINIC_ONBOARDING;

        $owner = $this->ownerOf($this->invitations->findPendingUserId($token, $context));

        if ($owner === null || ! $owner->is_active) {
            throw OAuthServerException::invalidGrant('Convite inválido, expirado ou já utilizado.');
        }

        if ($this->invitations->consume($token, $context) === null) {
            throw OAuthServerException::invalidGrant('Convite inválido, expirado ou já utilizado.');
        }

        $userId = $owner->id;

        $scopes = $this->scopeRepository->finalizeScopes(
            $this->validateScopes(''),
            $this->getIdentifier(),
            $client,
            $userId,
        );

        $accessToken = $this->issueAccessToken($accessTokenTTL, $client, $userId, $scopes);
        $refreshToken = $this->issueRefreshToken($accessToken);

        $this->getEmitter()->emit(
            new RequestAccessTokenEvent(RequestEvent::ACCESS_TOKEN_ISSUED, $request, $accessToken)
        );

        $responseType->setAccessToken($accessToken);
        $responseType->setRefreshToken($refreshToken);

        return $responseType;
    }

    private function ownerOf(?string $userId): ?User
    {
        return $userId === null ? null : $this->users->find($userId);
    }

    public function getIdentifier(): string
    {
        return 'clinic_onboarding';
    }
}
