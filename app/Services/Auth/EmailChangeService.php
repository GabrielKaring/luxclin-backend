<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\EmailChangeFailure;
use App\Enums\InvitationContext;
use App\Exceptions\EmailChangeException;
use App\Exceptions\ResourceConflictException;
use App\Models\User;
use App\Notifications\EmailChangeConfirmationNotification;
use App\Notifications\EmailChangeRequestedNotification;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Repositories\Contracts\TokenRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Mail\DeliverabilityGuard;
use App\Services\Mail\MailConfigurationGuard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmailChangeService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly InvitationTokenRepositoryInterface $invitations,
        private readonly TokenRepositoryInterface $tokens,
        private readonly DeliverabilityGuard $deliverability,
        private readonly MailConfigurationGuard $mailConfiguration,
    ) {}

    /**
     * @throws ValidationException
     */
    public function request(User $user, string $email): User
    {
        if ($email === $user->email) {
            throw ValidationException::withMessages(['email' => ['O novo e-mail é igual ao atual.']]);
        }

        if ($this->deliverability->blocking($email) !== null) {
            throw ValidationException::withMessages(['email' => [DeliverabilityGuard::BLOCKED_ADDRESS_MESSAGE]]);
        }

        $this->mailConfiguration->ensureCanDispatch();

        [$user, $token] = DB::transaction(function () use ($user, $email): array {
            $this->users->lockForUpdate($user->id);
            $token = $this->replaceConfirmationToken($user->id);

            return [$this->users->update($user, ['pending_email' => $email]), $token];
        });

        $this->sendConfirmation($email, $token);

        $user->notify(new EmailChangeRequestedNotification($user->email, $email));

        return $user;
    }

    /**
     * @throws ResourceConflictException
     */
    public function resend(User $user): User
    {
        [$user, $token] = DB::transaction(function () use ($user): array {
            $this->users->lockForUpdate($user->id);
            $current = $this->users->find($user->id);

            if ($current?->pending_email === null) {
                throw new ResourceConflictException('Não há troca de e-mail pendente.');
            }

            $this->mailConfiguration->ensureCanDispatch();

            return [$current, $this->replaceConfirmationToken($current->id)];
        });

        $this->sendConfirmation($user->pending_email, $token);

        return $user;
    }

    /**
     * @throws EmailChangeException
     */
    public function confirm(string $token): User
    {
        $confirmed = DB::transaction(function () use ($token): ?User {
            $changed = $this->swapToPendingEmail($this->claimPendingChange($token));

            if ($changed !== null) {
                $this->revokeOldAddressAccess($changed->id);
            }

            return $changed;
        });

        if ($confirmed === null) {
            throw new EmailChangeException(EmailChangeFailure::ADDRESS_TAKEN);
        }

        return $confirmed;
    }

    /**
     * @throws EmailChangeException
     */
    private function claimPendingChange(string $token): User
    {
        $context = InvitationContext::EMAIL_CHANGE;
        $userId = $this->invitations->findPendingUserId($token, $context);

        if ($userId !== null) {
            $this->users->lockForUpdate($userId);
        }

        if ($userId === null || $this->invitations->consume($token, $context) === null) {
            throw new EmailChangeException($this->invitations->wasConsumed($token, $context)
                ? EmailChangeFailure::LINK_USED
                : EmailChangeFailure::LINK_EXPIRED);
        }

        $user = $this->users->find($userId);

        if ($user?->pending_email === null || ! $user->is_active) {
            throw new EmailChangeException(EmailChangeFailure::LINK_EXPIRED);
        }

        return $user;
    }

    private function swapToPendingEmail(User $user): ?User
    {
        try {
            return DB::transaction(fn (): User => $this->users->update($user, [
                'email' => $user->pending_email,
                'pending_email' => null,
            ]));
        } catch (UniqueConstraintViolationException) {
            $this->users->update($this->users->find($user->id), ['pending_email' => null]);

            return null;
        }
    }

    private function revokeOldAddressAccess(string $userId): void
    {
        $this->tokens->revokeAllSessions($userId);

        foreach (InvitationContext::concludingPasswordReset() as $context) {
            $this->invitations->discardPending($userId, $context);
        }
    }

    private function replaceConfirmationToken(string $userId): string
    {
        $context = InvitationContext::EMAIL_CHANGE;
        $token = Str::random(64);

        $this->invitations->discardPending($userId, $context);
        $this->invitations->store($userId, $context, $token, now()->addMinutes($context->expiresInMinutes()));

        return $token;
    }

    private function sendConfirmation(string $address, string $token): void
    {
        $notification = new EmailChangeConfirmationNotification($token, $address);

        if (! $this->deliverability->allows($address, $notification::class)) {
            return;
        }

        Notification::route('mail', $address)->notify($notification);
    }
}
