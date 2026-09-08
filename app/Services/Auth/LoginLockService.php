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

    public function ensureNotLocked(string $email): void
    {
        if ($this->isLocked($this->users->findByEmail($email))) {
            $this->throwAccountLocked();
        }
    }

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
