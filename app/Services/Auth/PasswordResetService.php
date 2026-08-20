<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\InvitationContext;
use App\Notifications\PasswordResetNotification;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Support\Str;

class PasswordResetService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly InvitationTokenRepositoryInterface $invitations,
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
