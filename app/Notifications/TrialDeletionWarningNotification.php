<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\LogsDeliveryFailure;
use App\Notifications\Messages\LuxMailMessage;
use App\Support\MailMarkdown;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class TrialDeletionWarningNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    public function __construct(
        private readonly string $clinicName,
        private readonly CarbonInterface $deletionAt,
        private readonly string $timezone,
        private readonly string $recipient,
    ) {}

    public static function loginUrl(): string
    {
        return rtrim(config('app.frontend_url'), '/').'/login';
    }

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): LuxMailMessage
    {
        $date = $this->deletionAt->copy()->setTimezone($this->timezone)->format('d/m/Y');

        return (new LuxMailMessage)
            ->subject("Os dados da sua clínica serão eliminados em {$date}")
            ->eyebrow('Teste gratuito encerrado')
            ->preheader("Exporte o que precisa guardar ou assine o Luxclin antes de {$date}.")
            ->greeting('Olá!')
            ->line('O teste gratuito da '.MailMarkdown::escape($this->clinicName).' terminou e a conta não foi assinada.')
            ->line("Em {$date}, todos os dados da clínica serão eliminados de forma definitiva: agenda, clientes, prontuários, fotos, documentos e financeiro. Depois disso não será possível recuperá-los.")
            ->line('Até lá, o acesso continua liberado para consulta e exportação. Exporte agora o que precisa guardar: o prontuário de cada cliente em PDF e os relatórios financeiro e de comissões.')
            ->action('Acessar o Luxclin', self::loginUrl())
            ->highlight(
                'Quer continuar com o Luxclin?',
                "Assine antes de {$date} e a clínica volta a funcionar normalmente, sem perder nenhum dado.",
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
