<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\InvitationContext;
use App\Notifications\Concerns\LogsDeliveryFailure;
use App\Notifications\Messages\LuxMailMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class PasswordResetNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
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

    public function toMail(): LuxMailMessage
    {
        $minutes = InvitationContext::PASSWORD_RESET->expiresInMinutes();

        return (new LuxMailMessage)
            ->subject('Redefinição de senha do Luxclin')
            ->eyebrow('Senha')
            ->preheader('Crie uma nova senha para a sua conta Luxclin. O link vale uma única vez.')
            ->greeting('Olá!')
            ->line('Recebemos um pedido para redefinir a senha da sua conta no Luxclin.')
            ->action('Definir nova senha', self::urlFor($this->token))
            ->highlight(
                "O link expira em {$minutes} minutos e vale uma única vez.",
                'Se não foi você que pediu, ignore este e-mail — sua senha atual continua valendo.',
            )
            ->salutation('Equipe Luxclin');
    }

    protected function deliveryContext(): array
    {
        return [
            'recipient' => $this->recipient,
        ];
    }
}
