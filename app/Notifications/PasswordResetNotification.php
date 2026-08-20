<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\InvitationContext;
use App\Notifications\Concerns\LogsDeliveryFailure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PasswordResetNotification extends Notification implements ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    public function __construct(
        private readonly string $token,
        private readonly string $recipient,
    ) {}

    public static function urlFor(string $token): string
    {
        return rtrim(config('app.frontend_url'), '/').'/reset-password?token='.urlencode($token);
    }

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $minutes = InvitationContext::PASSWORD_RESET->expiresInMinutes();

        return (new MailMessage)
            ->subject('Redefinição de senha do Luxclin')
            ->greeting('Olá!')
            ->line('Recebemos um pedido para redefinir a senha da sua conta no Luxclin.')
            ->action('Definir nova senha', self::urlFor($this->token))
            ->line("O link expira em {$minutes} minutos e vale uma única vez.")
            ->line('Se não foi você que pediu, ignore este e-mail — sua senha atual continua valendo.')
            ->salutation('Equipe Luxclin');
    }

    protected function deliveryContext(): array
    {
        return [
            'recipient' => $this->recipient,
        ];
    }
}
