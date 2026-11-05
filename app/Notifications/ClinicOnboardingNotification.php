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

class ClinicOnboardingNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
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

    public function toMail(): LuxMailMessage
    {
        $url = self::urlFor($this->token);
        $hours = (int) config('auth.onboarding_invite_expire_hours');

        return (new LuxMailMessage)
            ->subject('Cadastre sua clínica no Luxclin')
            ->eyebrow('Acesso seguro')
            ->preheader('A conta da sua clínica está criada. Defina a senha e conclua o cadastro.')
            ->greeting('Bem-vindo ao Luxclin!')
            ->line('A conta da '.MailMarkdown::escape($this->clinicName).' já está criada e falta pouco para começar a atender.')
            ->line('Clique no botão abaixo para definir sua senha e completar o cadastro da clínica.')
            ->action('Cadastrar minha clínica', $url)
            ->highlight(
                "O link expira em {$hours} horas. Depois disso será preciso solicitar um novo.",
                'Se você não reconhece este cadastro, ignore este e-mail.',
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
