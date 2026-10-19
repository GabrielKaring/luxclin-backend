<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Messages\LuxMailMessage;
use Carbon\CarbonInterface;

class SubscriptionSuspendedNotification extends ClinicNoticeNotification
{
    public function __construct(
        string $clinicName,
        string $timezone,
        private readonly CarbonInterface $blockedAt,
        private readonly bool $chargedBack,
    ) {
        parent::__construct($clinicName, $timezone);
    }

    public function toMail(): LuxMailMessage
    {
        $blocked = $this->day($this->blockedAt);

        $message = $this->message(
            "A {$this->clinicName} está só em consulta",
            'Acesso limitado',
            "Regularize antes de {$blocked} para não ter o acesso bloqueado.",
        );

        if ($this->chargedBack) {
            $message
                ->line("O pagamento da assinatura da {$this->clinic()} foi contestado junto à operadora do cartão, e o valor foi devolvido. Por isso a assinatura foi cancelada.")
                ->line('A partir de agora a clínica fica só em consulta: dá para ver e exportar os dados, mas não para agendar nem registrar atendimentos. Para voltar a usar normalmente, assine de novo.');
        } else {
            $message
                ->line("O prazo de tolerância terminou e o pagamento da assinatura da {$this->clinic()} não foi aprovado.")
                ->line('A partir de agora a clínica fica só em consulta: dá para ver e exportar os dados, mas não para agendar nem registrar atendimentos.');
        }

        return $message
            ->line($this->chargedBack ? "Sem nova assinatura até {$blocked}, o acesso é bloqueado." : "Sem pagamento até {$blocked}, o acesso é bloqueado.")
            ->action($this->chargedBack ? 'Assinar de novo' : 'Regularizar', self::billingUrl())
            ->highlight('Nenhum dado é apagado.', $this->chargedBack
                ? 'Assinando de novo, a clínica volta a funcionar normalmente, com tudo como estava.'
                : 'Assim que o pagamento for aprovado, tudo volta a funcionar normalmente.');
    }
}
