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

class EmailChangeConfirmationNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    public function __construct(
        private readonly string $token,
        private readonly string $recipient,
    ) {}

    public static function urlFor(string $token): string
    {
        return rtrim(config('app.frontend_url'), '/').'/confirm-email-change?token='.urlencode($token);
    }

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): LuxMailMessage
    {
        $minutes = InvitationContext::EMAIL_CHANGE->expiresInMinutes();

        return (new LuxMailMessage)
            ->subject('Confirme o seu novo e-mail no Luxclin')
            ->eyebrow('E-mail')
            ->preheader('Confirme este endereço para que ele passe a ser o e-mail da sua conta Luxclin.')
            ->greeting('Olá!')
            ->line('Recebemos um pedido para que este endereço passe a ser o e-mail da sua conta no Luxclin.')
            ->line('A troca só acontece depois da confirmação. Ao confirmar, todas as sessões são encerradas e o acesso passa a ser feito com este e-mail.')
            ->action('Confirmar novo e-mail', self::urlFor($this->token))
            ->highlight(
                "O link expira em {$minutes} minutos e vale uma única vez.",
                'Se não foi você que pediu, ignore este e-mail — nada muda sem a confirmação.',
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
