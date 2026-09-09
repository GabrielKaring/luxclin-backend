<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\PasswordChangeOrigin;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class SetPasswordService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly PasswordAuditLog $audit,
    ) {}

    /**
     * Define a senha do primeiro acesso, a partir do token do convite.
     *
     * @param  array<string, string>  $credentials
     *
     * @throws ValidationException quando o link não vale mais
     */
    public function setPassword(array $credentials): void
    {
        $status = Password::broker('invites')->reset(
            $credentials,
            function (User $user, string $password): void {
                DB::transaction(function () use ($user, $password): void {
                    $this->users->update($user, ['password' => $password]);
                    $this->users->markEmailVerified($user);
                });

                $this->audit->changed($user, PasswordChangeOrigin::INVITE);
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'token' => ['Link inválido ou expirado. Solicite um novo convite.'],
            ]);
        }
    }
}
