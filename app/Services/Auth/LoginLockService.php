<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\InvitationContext;
use App\Models\User;
use App\Notifications\LoginLockedNotification;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Mail\DeliverabilityGuard;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Travamento da conta: a conta deixa de autenticar e só volta definindo nova senha pelo
 * link enviado ao dono.
 *
 * O estado mora em coluna, e não em cache, porque exige ação do dono para sair — não pode
 * evaporar num `cache:clear`. E é distinto de `is_active`, que significa outra coisa:
 * conta desativada pelo admin continua recusada como sempre foi.
 *
 * A camada nasce desligável porque depende de e-mail entregue. Em ambiente sem worker de
 * fila o aviso não sai, e travar viraria porta sem chave.
 */
class LoginLockService
{
    private const LOCKING_PREFIX = 'auth:login:locking:';

    private const LOCKING_TTL_SECONDS = 10;

    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly InvitationTokenRepositoryInterface $invitations,
        private readonly LoginThrottleService $throttle,
        private readonly LoginAuditLog $audit,
        private readonly DeliverabilityGuard $deliverability,
    ) {}

    /**
     * @throws HttpResponseException quando a conta está travada
     */
    public function ensureNotLocked(string $email): void
    {
        if ($this->isLocked($this->users->findByEmail($email))) {
            $this->throwAccountLocked();
        }
    }

    /**
     * Trava a conta ao passar do limiar e recusa a tentativa com o estado declarado. O
     * código no corpo só é dito depois de o travamento ter gravado e o aviso ter saído:
     * se qualquer um dos dois não aconteceu, a recusa volta a ser a genérica.
     *
     * @throws HttpResponseException quando a conta terminou travada
     */
    public function registerFailures(string $email, int $failuresInWindow): void
    {
        if (! $this->enabled() || $failuresInWindow < $this->threshold()) {
            return;
        }

        $user = $this->users->findByEmail($email);

        if ($user === null || ! $user->is_active) {
            return;
        }

        $this->lockOnce($user);

        if ($this->users->find($user->id)?->login_locked_at !== null) {
            $this->throwAccountLocked();
        }
    }

    private function isLocked(?User $user): bool
    {
        return $user !== null && $user->is_active && $user->login_locked_at !== null;
    }

    private function lockOnce(User $user): void
    {
        Cache::lock(self::LOCKING_PREFIX.$user->id, self::LOCKING_TTL_SECONDS)
            ->get(function () use ($user): void {
                if ($this->users->find($user->id)?->login_locked_at === null) {
                    $this->lock($user);
                }
            });
    }

    /**
     * O link tem contexto próprio: o descarte de pendentes de um fluxo não pode apagar o
     * link do outro, e o aviso não passa pelo intervalo mínimo da redefinição comum, que
     * engoliria justamente o e-mail que o dono precisa receber agora.
     *
     * Aviso que não sai desfaz o travamento. Conta travada sem o caminho de volta é porta
     * sem chave, e a camada de espera sozinha ainda segura o volume.
     *
     * A causa é registrada antes de desfazer, e não depois: desfazimento que também falha
     * deixa a conta travada de verdade, e é caso para subir alto em vez de virar silêncio.
     *
     * Pelo mesmo princípio, endereço que o provedor devolveu **impede o travamento**: o
     * aviso não sairia, e conta travada sem via de recuperação é pior que conta destravada
     * protegida pela espera, que continua valendo.
     *
     * Essa guarda tem duas pontas, e a segunda existe por causa de uma janela: a consulta
     * do topo evita o trabalho no caso comum, mas o webhook pode bloquear o endereço entre
     * ela e o despacho. Por isso o descarte que o `notify()` reporta desfaz o travamento
     * pelo mesmo caminho da exceção — só a consulta do topo deixaria a conta travada e
     * muda em silêncio dentro dessa janela.
     */
    private function lock(User $user): void
    {
        $undeliverable = $this->deliverability->blocking($user->email);

        if ($undeliverable !== null) {
            Log::warning('Travamento não aplicado: o aviso não chegaria ao dono da conta.', [
                'user_id' => $user->id,
                'classification' => $undeliverable->classification->value,
                'blocked_until' => $undeliverable->blocked_until?->toIso8601String(),
            ]);

            return;
        }

        $token = Str::random(64);
        $context = InvitationContext::LOGIN_LOCK;

        DB::transaction(function () use ($user, $token, $context): void {
            $this->users->setLoginLock($user, now());
            $this->invitations->discardPending($user->id, $context);
            $this->invitations->store(
                $user->id,
                $context,
                $token,
                now()->addMinutes($context->expiresInMinutes()),
            );
        });

        try {
            $dispatched = $user->notify(new LoginLockedNotification($token, $user->email));
        } catch (Throwable $e) {
            Log::error('Aviso de conta travada não pôde ser despachado; desfazendo o travamento.', [
                'user_id' => $user->id,
                'exception' => $e,
            ]);

            $this->undoLock($user, $context);

            return;
        }

        // O endereço foi bloqueado entre a consulta do topo e o despacho: a
        // guarda descartou o aviso, e travar sem avisar é o que não pode ficar.
        if (! $dispatched) {
            Log::warning('Aviso de conta travada descartado pela guarda de entregabilidade; desfazendo o travamento.', [
                'user_id' => $user->id,
            ]);

            $this->undoLock($user, $context);

            return;
        }

        $this->audit->locked($user);
        $this->throttle->clear($user->email);
    }

    /**
     * Leva junto o convite recém-gravado: link que ninguém recebeu não deve
     * continuar de pé.
     */
    private function undoLock(User $user, InvitationContext $context): void
    {
        DB::transaction(function () use ($user, $context): void {
            $this->users->setLoginLock($user, null);
            $this->invitations->discardPending($user->id, $context);
        });
    }

    private function throwAccountLocked(): never
    {
        throw new HttpResponseException(
            response()->json([
                'error' => true,
                'code' => 'ACCOUNT_LOCKED',
                'message' => 'A conta foi travada por tentativas de acesso em série. Verifique seu e-mail para definir uma nova senha.',
            ], 401)
        );
    }

    private function enabled(): bool
    {
        return (bool) config('auth.login_throttle.lock_enabled');
    }

    private function threshold(): int
    {
        return (int) config('auth.login_throttle.lock_after_attempts');
    }
}
