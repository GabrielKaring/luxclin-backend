<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\PlanCode;
use App\Notifications\Messages\LuxMailMessage;
use Carbon\CarbonInterface;

class TrialEndedNotification extends ClinicNoticeNotification
{
    public function __construct(
        string $clinicName,
        string $timezone,
        private readonly ?CarbonInterface $deletionAt,
        private readonly ?PlanCode $recommended,
    ) {
        parent::__construct($clinicName, $timezone);
    }

    public function toMail(): LuxMailMessage
    {
        $message = $this->message(
            "O teste gratuito da {$this->clinicName} terminou",
            'Teste gratuito encerrado',
            $this->recommended === null
                ? 'Assine para continuar usando o Luxclin.'
                : "Assine o plano {$this->recommended->label()} para continuar usando o Luxclin.",
        )
            ->line("O teste gratuito da {$this->clinic()} terminou. A clínica agora fica só em consulta: dá para ver e exportar os dados, mas não para agendar nem registrar atendimentos.");

        if ($this->recommended !== null) {
            $message->line("Pelo uso da clínica no teste, o plano indicado é o {$this->recommended->label()}.");
        }

        if ($this->deletionAt !== null) {
            $message->line("Sem assinatura, os dados da clínica serão eliminados de forma definitiva em {$this->day($this->deletionAt)}. Antes disso, você ainda recebe um aviso.");
        }

        return $message
            ->action('Escolher um plano', self::plansUrl())
            ->highlight('Nada se perde ao assinar.', 'A clínica volta a funcionar na hora, com tudo como estava.');
    }
}
