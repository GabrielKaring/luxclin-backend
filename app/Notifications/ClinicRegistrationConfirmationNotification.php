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

class ClinicRegistrationConfirmationNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    public function __construct(
        private readonly string $token,
        private readonly string $clinicName,
        private readonly string $recipient,
        private readonly int $expireHours,
        private readonly bool $emailUsedByAnotherClinic,
    ) {}

    /**
     * O link leva à mesma tela do convite de onboarding: é ela que troca o token
     * por sessão, e a troca do token de cadastro cria a clínica.
     */
    public static function urlFor(string $token): string
    {
        return ClinicOnboardingNotification::urlFor($token);
    }

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): LuxMailMessage
    {
        $url = self::urlFor($this->token);

        return (new LuxMailMessage)
            ->subject('Confirme o cadastro da sua clínica no Luxclin')
            ->eyebrow('Confirmação de e-mail')
            ->preheader($this->emailUsedByAnotherClinic
                ? 'Confirme este endereço para criar a conta da sua clínica.'
                : 'Confirme este endereço para criar a conta da sua clínica e começar o teste gratuito.')
            ->greeting('Falta um passo!')
            ->line('Recebemos o cadastro da '.MailMarkdown::escape($this->clinicName).' com este endereço de e-mail.')
            ->line($this->emailUsedByAnotherClinic
                ? 'Confirme o endereço para criarmos a conta da clínica. Este e-mail já passou por outra clínica no Luxclin, por isso a conta é criada sem o período de teste gratuito.'
                : 'Confirme o endereço para criarmos a conta da clínica e iniciar o teste gratuito de 14 dias.')
            ->action('Confirmar meu cadastro', $url)
            ->highlight(
                "O link expira em {$this->expireHours} horas. Depois disso será preciso fazer o cadastro de novo.",
                'Se não foi você quem se cadastrou, ignore este e-mail: nada é criado sem esta confirmação.',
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
