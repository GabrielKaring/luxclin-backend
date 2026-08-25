<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\LogsDeliveryFailure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PasswordChangedNotification extends Notification implements ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    public function __construct(
        private readonly string $recipient,
    ) {}

    public static function recoveryUrl(): string
    {
        return rtrim(config('app.frontend_url'), '/').'/forgot-password';
    }

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        return (new MailMessage)
            ->subject('Sua senha do Luxclin foi alterada')
            ->greeting('Olá!')
            ->line('A senha da sua conta no Luxclin acabou de ser alterada.')
            ->line('Todas as sessões foram encerradas — será preciso entrar de novo com a senha nova.')
            ->line('Se não foi você, redefina a senha agora mesmo para retomar a conta.')
            ->action('Não fui eu — redefinir a senha', self::recoveryUrl())
            ->salutation('Equipe Luxclin');
    }

    protected function deliveryContext(): array
    {
        return [
            'recipient' => $this->recipient,
        ];
    }
}
