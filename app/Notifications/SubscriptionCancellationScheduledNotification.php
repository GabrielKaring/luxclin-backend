<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Messages\LuxMailMessage;
use Carbon\CarbonInterface;

class SubscriptionCancellationScheduledNotification extends ClinicNoticeNotification
{
    public function __construct(
        string $clinicName,
        string $timezone,
        private readonly ?CarbonInterface $paidUntil,
        private readonly ?CarbonInterface $blockedAt,
    ) {
        parent::__construct($clinicName, $timezone);
    }

    public function toMail(): LuxMailMessage
    {
        $message = $this->message(
            "Cancelamento da assinatura da {$this->clinicName} registrado",
            'Cancelamento registrado',
            $this->paidUntil === null
                ? 'A assinatura não será mais cobrada.'
                : "A assinatura não será mais cobrada e o acesso completo segue até {$this->day($this->paidUntil)}.",
        )
            ->line("O cancelamento da assinatura da {$this->clinic()} foi registrado. Nenhuma nova cobrança será feita.");

        if ($this->paidUntil !== null) {
            $message->line("O acesso completo segue até {$this->day($this->paidUntil)}, o fim do período já pago. Depois disso, a clínica fica só em consulta.");
        } else {
            $message->line('Como o pagamento do período estava pendente, a clínica segue o prazo do atraso: acesso completo até o fim da tolerância e, depois, só consulta.');
        }

        if ($this->blockedAt !== null) {
            $message->line("Em {$this->day($this->blockedAt)}, o acesso é bloqueado. Antes disso, exporte o que precisar guardar.");
        }

        return $message
            ->action('Ver a assinatura', self::billingUrl())
            ->highlight('Mudou de ideia?', 'Você pode assinar de novo a qualquer momento, sem perder nenhum dado.');
    }
}
