<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Messages\LuxMailMessage;
use Carbon\CarbonInterface;

class SubscriptionGraceReminderNotification extends ClinicNoticeNotification
{
    public function __construct(
        string $clinicName,
        string $timezone,
        private readonly int $amountCents,
        private readonly CarbonInterface $graceEndsAt,
        private readonly CarbonInterface $blockedAt,
    ) {
        parent::__construct($clinicName, $timezone);
    }

    public function toMail(): LuxMailMessage
    {
        $graceEnds = $this->day($this->graceEndsAt);

        return $this->message(
            "O pagamento da {$this->clinicName} continua pendente",
            'Pagamento pendente',
            "O acesso completo vai até {$graceEnds}. Regularize para não interromper o uso.",
        )
            ->line("O pagamento de {$this->brl($this->amountCents)} da assinatura da {$this->clinic()} continua pendente.")
            ->line("O acesso completo vai até {$graceEnds}. Depois disso, a clínica fica só em consulta, sem poder agendar nem registrar atendimentos, e em {$this->day($this->blockedAt)} o acesso é bloqueado.")
            ->action('Regularizar', self::billingUrl())
            ->highlight('Nenhum dado é apagado.', 'Assim que o pagamento for aprovado, tudo volta a funcionar normalmente.');
    }
}
