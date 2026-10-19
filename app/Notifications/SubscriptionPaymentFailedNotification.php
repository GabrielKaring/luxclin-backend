<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Messages\LuxMailMessage;
use Carbon\CarbonInterface;

class SubscriptionPaymentFailedNotification extends ClinicNoticeNotification
{
    public function __construct(
        string $clinicName,
        string $timezone,
        private readonly int $amountCents,
        private readonly ?CarbonInterface $graceEndsAt,
    ) {
        parent::__construct($clinicName, $timezone);
    }

    public function toMail(): LuxMailMessage
    {
        $amount = $this->brl($this->amountCents);

        $message = $this->message(
            "Não conseguimos cobrar a assinatura da {$this->clinicName}",
            'Pagamento não aprovado',
            "A cobrança de {$amount} não foi aprovada. Regularize para não perder o acesso.",
        )
            ->line("A cobrança de {$amount} da assinatura da {$this->clinic()} não foi aprovada pela operadora do cartão.")
            ->line('Vamos tentar de novo nos próximos dias. Se o cartão mudou, venceu ou está sem limite, regularize agora para não depender das novas tentativas.');

        if ($this->graceEndsAt !== null) {
            $message->line("O acesso completo continua até {$this->day($this->graceEndsAt)}. Sem o pagamento até lá, a clínica passa a ficar só em consulta.");
        }

        return $message
            ->action('Regularizar', self::billingUrl())
            ->highlight('Nenhum dado é apagado.', 'Assim que o pagamento for aprovado, tudo volta a funcionar normalmente.');
    }
}
