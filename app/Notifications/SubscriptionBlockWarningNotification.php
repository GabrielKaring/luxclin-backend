<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Messages\LuxMailMessage;
use Carbon\CarbonInterface;

class SubscriptionBlockWarningNotification extends ClinicNoticeNotification
{
    public function __construct(
        string $clinicName,
        string $timezone,
        private readonly CarbonInterface $blockedAt,
        private readonly bool $canceled,
    ) {
        parent::__construct($clinicName, $timezone);
    }

    public function toMail(): LuxMailMessage
    {
        $blocked = $this->day($this->blockedAt);

        return $this->message(
            "O acesso da {$this->clinicName} será bloqueado em {$blocked}",
            'Bloqueio próximo',
            'Exporte o que precisa ou '.($this->canceled ? 'assine de novo' : 'regularize o pagamento')." antes de {$blocked}.",
        )
            ->line($this->canceled
                ? "A assinatura da {$this->clinic()} foi cancelada e a clínica está só em consulta."
                : "O pagamento da assinatura da {$this->clinic()} continua pendente e a clínica está só em consulta.")
            ->line("Em {$blocked}, o acesso será bloqueado: a equipe só vai conseguir entrar no perfil, ver a lista de clientes, exportar o prontuário e os relatórios e atender pedidos de dados pessoais.")
            ->line('Se quiser guardar uma cópia, exporte agora o prontuário de cada cliente em PDF e os relatórios financeiro e de comissões.')
            ->action($this->canceled ? 'Assinar de novo' : 'Regularizar', self::billingUrl())
            ->highlight('Nenhum dado é apagado.', $this->canceled
                ? 'Assinando de novo, a clínica volta a funcionar normalmente, com tudo como estava.'
                : 'Assim que o pagamento for aprovado, a clínica volta a funcionar normalmente, com tudo como estava.');
    }
}
