<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Repositories\Eloquent\TokenRepository;
use RuntimeException;

/** Revogação de sessões que falha antes de gravar qualquer token; não reproduz falha no meio da revogação. */
final class FailingSessionRevocationTokenRepository extends TokenRepository
{
    public function revokeAllSessions(string $userId): void
    {
        throw new RuntimeException('oauth_access_tokens indisponível');
    }
}
