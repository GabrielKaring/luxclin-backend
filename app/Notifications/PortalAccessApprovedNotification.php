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

class PortalAccessApprovedNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    public function __construct(
        private readonly string $clinicName,
        private readonly string $recipient,
    ) {}

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): LuxMailMessage
    {
        return (new LuxMailMessage)
            ->subject('Seu acesso ao portal do paciente foi liberado')
            ->eyebrow('Portal do paciente')
            ->preheader('A clínica conferiu seu cadastro e liberou o seu acesso ao portal do paciente.')
            ->greeting('Acesso liberado!')
            ->line('A '.MailMarkdown::escape($this->clinicName).' conferiu seu cadastro e liberou o seu acesso ao portal do paciente.')
            ->line('Entre com este e-mail e a senha que você definiu no cadastro para agendar e acompanhar seus atendimentos. Se não lembra a senha, use [Esqueci a senha]('.PasswordChangedNotification::recoveryUrl().').')
            ->action('Entrar no Luxclin', TrialDeletionWarningNotification::loginUrl())
            ->highlight(
                'Não foi você?',
                'Se você não se cadastrou no portal desta clínica, fale com ela antes de qualquer coisa.',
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
