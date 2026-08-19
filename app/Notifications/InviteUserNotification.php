<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\LogsDeliveryFailure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class InviteUserNotification extends Notification implements ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    public function __construct(
        private readonly string $token,
        private readonly string $email,
        private readonly string $inviterName,
    ) {}

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $url = rtrim(config('app.frontend_url'), '/')
            .'/set-password?token='.urlencode($this->token)
            .'&email='.urlencode($this->email);

        return (new MailMessage)
            ->subject('Você foi convidado para o Luxclin')
            ->greeting('Olá!')
            ->line("{$this->inviterName} te convidou para acessar o Luxclin.")
            ->line('Clique no botão abaixo para definir sua senha e ativar sua conta. O link expira em 48 horas.')
            ->action('Ativar minha conta', $url)
            ->line('Se você não esperava este convite, ignore este e-mail.')
            ->salutation('Equipe Luxclin');
    }

    protected function deliveryContext(): array
    {
        return ['recipient' => $this->email];
    }
}
