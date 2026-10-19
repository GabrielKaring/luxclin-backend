<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\PasswordChangeOrigin;
use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use App\Repositories\Contracts\TokenRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Support\Facades\DB;

class PasswordChangeService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly TokenRepositoryInterface $tokens,
        private readonly PasswordAuditLog $audit,
    ) {}

    /**
     * Troca a senha de quem já está autenticado e derruba todas as sessões, inclusive
     * a que fez a troca. A posse da senha atual é conferida na validação da requisição,
     * então aqui ela já está provada.
     *
     * Preservar a sessão corrente não protegeria de nada — atacante com sessão roubada
     * e senha atual logaria de novo com a senha nova — e deixaria o contrato assimétrico
     * frente ao `/reset-password`. O que dá recuperação ao dono legítimo é o aviso por
     * e-mail, enviado depois do commit para não anunciar troca que não foi gravada.
     */
    public function change(User $user, string $password): void
    {
        DB::transaction(function () use ($user, $password): void {
            $this->users->update($user, ['password' => $password]);
            $this->tokens->revokeAllSessions($user->id);
        });

        $this->audit->changed($user, PasswordChangeOrigin::CHANGE);

        $user->notify(new PasswordChangedNotification($user->email));
    }
}
