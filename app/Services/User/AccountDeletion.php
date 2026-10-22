<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Enums\InvitationContext;
use App\Models\User;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Repositories\Contracts\TokenRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

class AccountDeletion
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly TokenRepositoryInterface $tokens,
        private readonly InvitationTokenRepositoryInterface $invitations,
    ) {}

    public function delete(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $this->users->delete($user);
            $this->tokens->revokeAllSessions($user->id);

            foreach (InvitationContext::cases() as $context) {
                $this->invitations->discardPending($user->id, $context);
            }
        });

        Password::broker('invites')->deleteToken($user);
    }
}
