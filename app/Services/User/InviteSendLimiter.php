<?php

declare(strict_types=1);

namespace App\Services\User;

use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Teto diário de convites por clínica, somados os cadastros pela equipe e pelos profissionais. Conta só o
 * cadastro que passou da validação, então o pedido recusado com 422 não gasta o balde da clínica.
 */
class InviteSendLimiter
{
    private const DAILY_LIMIT = 50;

    private const DECAY_SECONDS = 86400;

    /**
     * @throws ThrottleRequestsException
     */
    public function consume(string $clinicId): void
    {
        $key = 'invite-send:'.$clinicId;

        if (RateLimiter::hit($key, self::DECAY_SECONDS) > self::DAILY_LIMIT) {
            throw new ThrottleRequestsException(headers: ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
    }
}
