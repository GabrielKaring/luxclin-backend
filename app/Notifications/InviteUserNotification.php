<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\ClinicRole;
use App\Notifications\Concerns\LogsDeliveryFailure;
use App\Notifications\Messages\LuxMailMessage;
use App\Support\MailMarkdown;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class InviteUserNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    public function __construct(
        private readonly string $token,
        private readonly string $email,
        private readonly string $inviterName,
        private readonly string $clinicName,
        private readonly ClinicRole $role,
    ) {}

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): LuxMailMessage
    {
        $url = rtrim(config('app.frontend_url'), '/')
            .'/set-password?token='.urlencode($this->token)
            .'&email='.urlencode($this->email);

        return (new LuxMailMessage)
            ->subject('Você foi convidado para o Luxclin')
            ->eyebrow('Convite de equipe')
            ->preheader('Ative sua conta no Luxclin pelo link do convite.')
            ->greeting('Olá!')
            ->line(MailMarkdown::escape($this->inviterName).' convidou você para a '.MailMarkdown::escape($this->clinicName)." no Luxclin, como {$this->role->label()}.")
            ->line('Clique no botão abaixo para definir sua senha e ativar sua conta. O link expira em 48 horas.')
            ->action('Ativar minha conta', $url)
            ->highlight('Se você não esperava este convite, ignore este e-mail.')
            ->salutation('Equipe Luxclin');
    }

    protected function deliveryContext(): array
    {
        return ['recipient' => $this->email];
    }
}
