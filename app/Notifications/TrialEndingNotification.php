<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\PlanCode;
use App\Notifications\Messages\LuxMailMessage;
use Carbon\CarbonInterface;

class TrialEndingNotification extends ClinicNoticeNotification
{
    public function __construct(
        string $clinicName,
        string $timezone,
        private readonly CarbonInterface $trialEndsAt,
        private readonly int $daysLeft,
        private readonly ?PlanCode $recommended,
    ) {
        parent::__construct($clinicName, $timezone);
    }

    public function toMail(): LuxMailMessage
    {
        $ends = $this->day($this->trialEndsAt);

        return $this->message(
            "O teste gratuito da {$this->clinicName} termina {$this->when()}",
            'Teste gratuito',
            "Assine antes de {$ends} para continuar sem interrupção.",
        )
            ->line("O teste gratuito da {$this->clinic()} termina em {$ends}.")
            ->line(($this->recommended === null ? '' : "Pelo uso da clínica no teste, o plano indicado é o {$this->recommended->label()}. ").'Assinando antes do fim, os dias que faltam do teste são somados ao primeiro período pago.')
            ->line('Sem assinatura, a clínica fica só em consulta depois do fim do teste.')
            ->action('Escolher um plano', self::plansUrl())
            ->highlight('Nada se perde ao assinar.', 'Agenda, clientes, prontuários e configurações continuam exatamente como estão.');
    }

    private function when(): string
    {
        return match (true) {
            $this->daysLeft <= 0 => 'hoje',
            $this->daysLeft === 1 => 'amanhã',
            default => "em {$this->daysLeft} dias",
        };
    }
}
