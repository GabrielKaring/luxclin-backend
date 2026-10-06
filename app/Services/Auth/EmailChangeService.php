<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\InvitationContext;
use App\Models\User;
use App\Notifications\EmailChangeConfirmationNotification;
use App\Notifications\EmailChangeRequestedNotification;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Mail\DeliverabilityGuard;
use App\Services\Mail\MailConfigurationGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmailChangeService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly InvitationTokenRepositoryInterface $invitations,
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

        $context = InvitationContext::EMAIL_CHANGE;
        $token = Str::random(64);

        $user = DB::transaction(function () use ($user, $email, $context, $token): User {
            $this->invitations->discardPending($user->id, $context);
            $this->invitations->store(
                $user->id,
                $context,
                $token,
                now()->addMinutes($context->expiresInMinutes()),
            );

            return $this->users->update($user, ['pending_email' => $email]);
        });

        $this->sendConfirmation($email, $token);

        $user->notify(new EmailChangeRequestedNotification($user->email, $email));

        return $user;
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
