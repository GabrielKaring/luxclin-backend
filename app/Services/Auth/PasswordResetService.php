<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\InvitationContext;
use App\Enums\PasswordChangeOrigin;
use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use App\Notifications\PasswordResetNotification;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Repositories\Contracts\TokenRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordResetService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly InvitationTokenRepositoryInterface $invitations,
        private readonly TokenRepositoryInterface $tokens,
        private readonly LoginThrottleService $loginThrottle,
        private readonly PasswordAuditLog $audit,
    ) {}

    /**
     * Emite o link, ou não faz nada — e quem chama não distingue os dois casos. Conta
     * inexistente, conta inativa e solicitação dentro do intervalo saem por caminhos
     * diferentes daqui, e nenhum deles muda a resposta do endpoint.
     */
    public function requestReset(string $email): void
    {
        $user = $this->users->findByEmail($email);

        if ($user === null || ! $user->is_active) {
            return;
        }

        $context = InvitationContext::PASSWORD_RESET;

        if ($this->withinThrottleWindow($user->id, $context)) {
            return;
        }

        $token = Str::random(64);

        $this->invitations->discardPending($user->id, $context);
        $this->invitations->store(
            $user->id,
            $context,
            $token,
            now()->addMinutes($context->expiresInMinutes()),
        );

        $user->notify(new PasswordResetNotification($token, $user->email));
    }

    /**
     * Conclui a redefinição. O token é consumido antes da escrita: se ele não vale
     * mais, nada é gravado, e o consumo é o que garante que o link sirva uma só vez.
     *
     * Conta inativa é recusada com a mesma mensagem de link inválido. O `/forgot-password`
     * já não emite link para ela, então só se chega aqui com link emitido antes da
     * desativação — e dizer que a conta foi desativada revelaria estado que o resto do
     * fluxo guarda em silêncio.
     *
     * O aviso de senha alterada sai depois do commit, para que link recusado não gere
     * e-mail de troca que não houve.
     *
     * @throws ValidationException quando o link não vale mais
     */
    public function resetPassword(string $token, string $password): void
    {
        $user = DB::transaction(function () use ($token, $password): User {
            $userId = $this->invitations->consume(
                $token,
                InvitationContext::PASSWORD_RESET,
                InvitationContext::LOGIN_LOCK,
            );

            $user = $userId === null ? null : $this->users->find($userId);

            if ($user === null || ! $user->is_active) {
                throw ValidationException::withMessages([
                    'token' => ['Link inválido ou expirado. Solicite uma nova redefinição de senha.'],
                ]);
            }

            $this->users->update($user, ['password' => $password]);
            $this->users->markEmailVerified($user);
            $this->users->setLoginLock($user, null);
            $this->tokens->revokeAllSessions($user->id);

            return $user;
        });

        $this->loginThrottle->clear($user->email);

        $this->audit->changed($user, PasswordChangeOrigin::RESET);

        $user->notify(new PasswordChangedNotification($user->email));
    }

    /**
     * A consulta precisa vir antes do descarte das pendentes: o descarte apagaria
     * justamente a linha que sustenta a janela no caso "pediu, não usou, pediu de novo".
     */
    private function withinThrottleWindow(string $userId, InvitationContext $context): bool
    {
        $lastIssuedAt = $this->invitations->lastIssuedAt($userId, $context);

        if ($lastIssuedAt === null) {
            return false;
        }

        $window = (int) config('auth.password_reset_throttle_seconds');

        return $lastIssuedAt->copy()->addSeconds($window)->isFuture();
    }
}
