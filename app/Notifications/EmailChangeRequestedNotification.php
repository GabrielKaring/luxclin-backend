<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\LogsDeliveryFailure;
use App\Notifications\Messages\LuxMailMessage;
use App\Support\MailMarkdown;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class EmailChangeRequestedNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    public function __construct(
        private readonly string $recipient,
        private readonly string $pendingEmail,
    ) {}

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): LuxMailMessage
    {
        return (new LuxMailMessage)
            ->subject('Pedido de troca do e-mail da sua conta Luxclin')
            ->eyebrow('Alerta de segurança')
            ->preheader('Foi pedida a troca do e-mail de acesso da sua conta no Luxclin.')
            ->greeting('Olá!')
            ->line('Foi pedida a troca do e-mail da sua conta no Luxclin para '.MailMarkdown::escape($this->pendingEmail).'.')
            ->line('Enquanto o novo endereço não confirmar a troca, o acesso continua sendo feito por este e-mail.')
            ->action('Não fui eu — redefinir a senha', PasswordChangedNotification::recoveryUrl())
            ->highlight('Se não foi você, redefina a senha agora mesmo: o pedido só pode ser feito por quem conhece a senha atual.')
            ->salutation('Equipe Luxclin');
    }

    protected function deliveryContext(): array
    {
        return [
            'recipient' => $this->recipient,
        ];
    }
}
