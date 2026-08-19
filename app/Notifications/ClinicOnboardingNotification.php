<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\InvitationContext;
use App\Notifications\Concerns\LogsDeliveryFailure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ClinicOnboardingNotification extends Notification implements ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    public function __construct(
        private readonly string $token,
        private readonly string $clinicName,
        private readonly string $recipient,
    ) {}

    public static function urlFor(string $token): string
    {
        return rtrim(config('app.frontend_url'), '/').'/onboarding?token='.urlencode($token);
    }

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $url = self::urlFor($this->token);
        $hours = InvitationContext::CLINIC_ONBOARDING->expiresInHours();

        return (new MailMessage)
            ->subject('Cadastre sua clínica no Luxclin')
            ->greeting('Bem-vindo ao Luxclin!')
            ->line("A conta da {$this->clinicName} já está criada e falta pouco para começar a atender.")
            ->line('Clique no botão abaixo para definir sua senha e completar o cadastro da clínica.')
            ->action('Cadastrar minha clínica', $url)
            ->line("O link expira em {$hours} horas. Depois disso será preciso solicitar um novo.")
            ->line('Se você não reconhece este cadastro, ignore este e-mail.')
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
