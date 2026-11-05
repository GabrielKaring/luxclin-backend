<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\LogsDeliveryFailure;
use App\Notifications\Messages\LuxMailMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class PasswordChangedNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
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

    public function toMail(): LuxMailMessage
    {
        return (new LuxMailMessage)
            ->subject('Sua senha do Luxclin foi alterada')
            ->eyebrow('Alerta de segurança')
            ->preheader('A senha da sua conta no Luxclin foi alterada agora há pouco.')
            ->greeting('Olá!')
            ->line('A senha da sua conta no Luxclin acabou de ser alterada.')
            ->line('Todas as sessões foram encerradas — será preciso entrar de novo com a senha nova.')
            ->action('Não fui eu — redefinir a senha', self::recoveryUrl())
            ->highlight('Se não foi você, redefina a senha agora mesmo para retomar a conta.')
            ->salutation('Equipe Luxclin');
    }

    protected function deliveryContext(): array
    {
        return [
            'recipient' => $this->recipient,
        ];
    }
}
