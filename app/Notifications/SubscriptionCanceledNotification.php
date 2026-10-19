<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\CancellationOrigin;
use App\Notifications\Messages\LuxMailMessage;
use Carbon\CarbonInterface;

class SubscriptionCanceledNotification extends ClinicNoticeNotification
{
    public function __construct(
        string $clinicName,
        string $timezone,
        private readonly CancellationOrigin $origin,
        private readonly CarbonInterface $paidUntil,
        private readonly CarbonInterface $blockedAt,
        private readonly bool $stillPaid,
    ) {
        parent::__construct($clinicName, $timezone);
    }

    public function toMail(): LuxMailMessage
    {
        $blocked = $this->day($this->blockedAt);

        return $this->message(
            "A assinatura da {$this->clinicName} foi encerrada",
            'Assinatura cancelada',
            $this->stillPaid
                ? "O acesso completo segue até {$this->day($this->paidUntil)}."
                : "A clínica fica só em consulta até {$blocked}.",
        )
            ->line($this->reason())
            ->line($this->stillPaid
                ? "O acesso completo segue até {$this->day($this->paidUntil)}. Depois disso, a clínica fica só em consulta até {$blocked}, quando o acesso é bloqueado."
                : "A partir de agora a clínica fica só em consulta: dá para ver e exportar os dados, mas não para agendar nem registrar atendimentos. Em {$blocked}, o acesso é bloqueado.")
            ->action('Assinar de novo', self::billingUrl())
            ->highlight('Nenhum dado é apagado.', 'Assinando de novo, a clínica volta a funcionar normalmente, com tudo como estava.');
    }

    private function reason(): string
    {
        return match ($this->origin) {
            CancellationOrigin::Owner => "O período pago terminou e a assinatura da {$this->clinic()} foi encerrada, como pedido no cancelamento.",
            CancellationOrigin::Gateway => "A assinatura da {$this->clinic()} foi cancelada na operadora de pagamento e não será mais cobrada.",
            CancellationOrigin::Refund => "O pagamento da assinatura da {$this->clinic()} foi reembolsado, e com isso a assinatura foi cancelada.",
        };
    }
}
