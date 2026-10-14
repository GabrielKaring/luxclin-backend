<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Messages\LuxMailMessage;

class SubscriptionBlockedNotification extends ClinicNoticeNotification
{
    public function toMail(): LuxMailMessage
    {
        return $this->message(
            "O acesso da {$this->clinicName} foi bloqueado",
            'Acesso bloqueado',
            'Os dados continuam guardados. Assine de novo para voltar a usar o Luxclin.',
        )
            ->line("O acesso da {$this->clinic()} ao Luxclin foi bloqueado porque a assinatura não foi regularizada.")
            ->line('A equipe só consegue entrar no perfil, ver a lista de clientes, exportar o prontuário e os relatórios e atender pedidos de dados pessoais.')
            ->action('Assinar de novo', self::billingUrl())
            ->highlight('Nenhum dado foi apagado.', 'Assinando de novo, a clínica volta a funcionar normalmente, com tudo como estava.');
    }
}
