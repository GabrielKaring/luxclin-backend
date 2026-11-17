<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Support\Email;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Espera do login em duas medidas. A de origem conta os erros de um e-mail vindos de um
 * mesmo IP: é ela que segura o volume, e quem erra a senha de outro IP não faz o titular
 * esperar. A da conta soma os erros do e-mail entre todos os IPs, com limiar bem mais alto,
 * e segura o ataque espalhado por muitos endereços. Em qualquer das duas, a partir do
 * limiar as tentativas são recusadas por um intervalo que dobra a cada nova espera, até o teto.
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

    private const GENERATION_PREFIX = 'auth:login:generation:';

    private const GENERATION_LENGTH = 16;

    public function __construct(
        private readonly LoginAuditLog $audit,
    ) {}

    /**
     * @throws ThrottleRequestsException enquanto durar a espera daquele e-mail naquele IP, ou a da conta
     */
    public function ensureNotWaiting(string $email, string $ip): void
    {
        $generation = Cache::get($this->generationKey($email));

        $remaining = max(
            is_string($generation) ? $this->remainingWaitSeconds($this->originScope($email, $generation, $ip)) : 0,
            $this->remainingWaitSeconds($this->accountScope($email)),
        );

        if ($remaining > 0) {
            throw new ThrottleRequestsException(headers: ['Retry-After' => (string) $remaining]);
        }
    }

    public function recordFailure(string $email, string $ip): int
    {
        $originScope = $this->originScope($email, $this->generationForFailure($email), $ip);
        $accountScope = $this->accountScope($email);

        $originReachedLimit = $this->countTowardsWait($originScope, $this->maxAttempts());
        $accountReachedLimit = $this->countTowardsWait($accountScope, $this->emailMaxAttempts());

        $this->audit->failedAttempt($email);

        if ($originReachedLimit) {
            $this->openWait($originScope, $email);
        }

        if ($accountReachedLimit) {
            $this->openWait($accountScope, $email);
        }

        return $this->countFailureInWindow($email);
    }

    /**
     * Trocar a geração deixa para trás, de uma vez, a contagem e a espera de todos os IPs
     * daquele e-mail: o cache não lista chaves, e as órfãs expiram sozinhas.
     */
    public function clear(string $email): void
    {
        $accountScope = $this->accountScope($email);

        Cache::forget($this->generationKey($email));
        Cache::forget(self::ATTEMPTS_PREFIX.$accountScope);
        Cache::forget(self::WAIT_PREFIX.$accountScope);
        Cache::forget(self::STRIKES_PREFIX.$accountScope);
        Cache::forget(self::FAILURES_PREFIX.Email::fingerprint($email));
    }

    private function remainingWaitSeconds(string $scope): int
    {
        $releasesAt = Cache::get(self::WAIT_PREFIX.$scope);

        if (! is_numeric($releasesAt)) {
            return 0;
        }

        return max(0, (int) $releasesAt - now()->getTimestamp());
    }

    /**
     * Ao completar o limiar o contador recomeça, para que a espera seguinte exija um
     * limiar inteiro de erros novos depois de cumprida esta.
     */
    private function countTowardsWait(string $scope, int $limit): bool
    {
        $key = self::ATTEMPTS_PREFIX.$scope;

        Cache::add($key, 0, $this->window());

        if ($this->increment($key) < $limit) {
            return false;
        }

        Cache::forget($key);

        return true;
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
        $key = self::FAILURES_PREFIX.Email::fingerprint($email);

        Cache::add($key, 0, $this->window());

        return $this->increment($key);
    }

    /**
     * O intervalo dobra a cada espera já cumprida naquela medida, até o teto. A contagem de
     * esperas vive mais que o próprio intervalo, senão a espera seguinte recomeçaria do
     * início e o "dobrando a cada vez" nunca sairia da primeira volta.
     */
    private function openWait(string $scope, string $email): void
    {
        $strikesKey = self::STRIKES_PREFIX.$scope;

        Cache::add($strikesKey, 0, $this->stateLifetime());

        $strikes = $this->increment($strikesKey);

        $backoff = min(
            $this->initialBackoff() * (2 ** ($strikes - 1)),
            $this->maxBackoff(),
        );

        Cache::put(
            self::WAIT_PREFIX.$scope,
            now()->getTimestamp() + $backoff,
            $backoff,
        );

        $this->audit->waitOpened($email, $backoff);
    }

    /**
     * A geração é renovada a cada erro com a vida mais longa que a contagem por IP alcança,
     * para nunca expirar antes das chaves que ela nomeia.
     */
    private function generationForFailure(string $email): string
    {
        $key = $this->generationKey($email);

        Cache::add($key, Str::random(self::GENERATION_LENGTH), $this->stateLifetime());

        $generation = (string) Cache::get($key);

        Cache::put($key, $generation, $this->stateLifetime());

        return $generation;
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

    private function accountScope(string $email): string
    {
        return 'email:'.Email::fingerprint($email);
    }

    private function originScope(string $email, string $generation, string $ip): string
    {
        return 'origin:'.Email::fingerprint($email).':'.$generation.':'.$ip;
    }

    private function generationKey(string $email): string
    {
        return self::GENERATION_PREFIX.Email::fingerprint($email);
    }

    private function stateLifetime(): int
    {
        return $this->window() + $this->maxBackoff();
    }

    private function maxAttempts(): int
    {
        return (int) config('auth.login_throttle.max_attempts');
    }

    private function emailMaxAttempts(): int
    {
        return (int) config('auth.login_throttle.email_max_attempts');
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
