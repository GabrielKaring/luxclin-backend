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

class PortalRegistrationConfirmationNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    public function __construct(
        private readonly string $token,
        private readonly string $clinicName,
        private readonly string $recipient,
        private readonly int $expireHours,
    ) {}

    public static function urlFor(string $token): string
    {
        return rtrim(config('app.frontend_url'), '/').'/register/patient/confirm?token='.urlencode($token);
    }

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): LuxMailMessage
    {
        return (new LuxMailMessage)
            ->subject('Confirme seu cadastro no portal do paciente')
            ->eyebrow('Confirmação de e-mail')
            ->preheader('Confirme este endereço e defina sua senha para acessar o portal do paciente.')
            ->greeting('Falta um passo!')
            ->line('Recebemos seu cadastro no portal de pacientes da '.MailMarkdown::escape($this->clinicName).' com este endereço de e-mail.')
            ->line('Confirme o endereço e defina sua senha para acessar o portal, onde você agenda e acompanha seus atendimentos.')
            ->action('Confirmar e definir senha', self::urlFor($this->token))
            ->highlight(
                "O link expira em {$this->expireHours} horas. Depois disso será preciso fazer o cadastro de novo.",
                'Se não foi você quem se cadastrou, ignore este e-mail: nenhuma conta é criada sem esta confirmação.',
            )
            ->salutation('Equipe Luxclin');
    }

    protected function deliveryContext(): array
    {
        return [
            'clinic' => $this->clinicName,
            'recipient' => $this->recipient,
        ];
    }
}
