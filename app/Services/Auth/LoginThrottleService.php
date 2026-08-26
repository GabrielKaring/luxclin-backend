<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Support\Email;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;

/**
 * Espera por conta: a partir de um número de erros na janela, as tentativas seguintes
 * são recusadas por um intervalo que dobra a cada nova espera, até o teto.
 *
 * A chave é o e-mail apresentado, nunca o usuário encontrado — é o que faz a espera
 * valer também para e-mail inexistente, de modo que o 429 não responda se a conta existe.
 *
 * O contador vive em cache de propósito: é volume de curta duração e pode evaporar sem
 * consequência, ao contrário do travamento, que mora em coluna.
 */
class LoginThrottleService
{
    private const ATTEMPTS_PREFIX = 'auth:login:attempts:';

    private const WAIT_PREFIX = 'auth:login:wait:';

    private const STRIKES_PREFIX = 'auth:login:strikes:';

    private const FAILURES_PREFIX = 'auth:login:failures:';

    public function __construct(
        private readonly LoginAuditLog $audit,
    ) {}

    /**
     * @throws ThrottleRequestsException enquanto a espera daquela conta durar
     */
    public function ensureNotWaiting(string $email): void
    {
        $remaining = $this->remainingWaitSeconds($email);

        if ($remaining > 0) {
            throw new ThrottleRequestsException(headers: ['Retry-After' => (string) $remaining]);
        }
    }

    public function recordFailure(string $email): int
    {
        $key = $this->key(self::ATTEMPTS_PREFIX, $email);

        Cache::add($key, 0, $this->window());

        $reachedLimit = $this->increment($key) >= $this->maxAttempts();

        $this->audit->failedAttempt($email);

        if ($reachedLimit) {
            Cache::forget($key);
            $this->openWait($email);
        }

        return $this->countFailureInWindow($email);
    }

    public function clear(string $email): void
    {
        Cache::forget($this->key(self::ATTEMPTS_PREFIX, $email));
        Cache::forget($this->key(self::WAIT_PREFIX, $email));
        Cache::forget($this->key(self::STRIKES_PREFIX, $email));
        Cache::forget($this->key(self::FAILURES_PREFIX, $email));
    }

    public function remainingWaitSeconds(string $email): int
    {
        $releasesAt = Cache::get($this->key(self::WAIT_PREFIX, $email));

        if (! is_numeric($releasesAt)) {
            return 0;
        }

        return max(0, (int) $releasesAt - now()->getTimestamp());
    }

    /**
     * A janela conta a partir do primeiro erro e não desliza, então o limiar do travamento
     * precisa caber nas esperas acumuladas até lá — com os padrões atuais o 20º erro cai por
     * volta dos 420s, dentro dos 900s. Subir muito `lock_after_attempts` torna o travamento
     * inalcançável em silêncio. Contagem em cache degradado também erra para menos: nesse
     * caso ninguém trava, e o que segura o volume é a espera.
     */
    private function countFailureInWindow(string $email): int
    {
        $key = $this->key(self::FAILURES_PREFIX, $email);

        Cache::add($key, 0, $this->window());

        return $this->increment($key);
    }

    /**
     * O intervalo dobra a cada espera já cumprida pela conta, até o teto. A contagem de
     * esperas vive mais que o próprio intervalo, senão a espera seguinte recomeçaria do
     * início e o "dobrando a cada vez" nunca sairia da primeira volta.
     */
    private function openWait(string $email): void
    {
        $strikesKey = $this->key(self::STRIKES_PREFIX, $email);

        Cache::add($strikesKey, 0, $this->window() + $this->maxBackoff());

        $strikes = $this->increment($strikesKey);

        $backoff = min(
            $this->initialBackoff() * (2 ** ($strikes - 1)),
            $this->maxBackoff(),
        );

        Cache::put(
            $this->key(self::WAIT_PREFIX, $email),
            now()->getTimestamp() + $backoff,
            $backoff,
        );

        $this->audit->waitOpened($email, $backoff);
    }

    /**
     * `Cache::increment` devolve `false` quando o store não consegue somar. Tratar essa
     * recusa como 1 mantém a proteção fechada: o pior caso vira contar de novo do começo,
     * não deixar de contar.
     */
    private function increment(string $key): int
    {
        return max(1, (int) Cache::increment($key));
    }

    private function key(string $prefix, string $email): string
    {
        return $prefix.Email::fingerprint($email);
    }

    private function maxAttempts(): int
    {
        return (int) config('auth.login_throttle.max_attempts');
    }

    private function window(): int
    {
        return (int) config('auth.login_throttle.attempt_window_seconds');
    }

    private function initialBackoff(): int
    {
        return (int) config('auth.login_throttle.initial_backoff_seconds');
    }

    private function maxBackoff(): int
    {
        return (int) config('auth.login_throttle.max_backoff_seconds');
    }
}
