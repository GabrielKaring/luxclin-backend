<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\BillingInterval;
use App\Enums\PlanCode;
use App\Enums\PlanModule;
use App\Notifications\Messages\LuxMailMessage;

class SubscriptionDowngradedNotification extends ClinicNoticeNotification
{
    public function __construct(
        string $clinicName,
        string $timezone,
        private readonly PlanCode $from,
        private readonly PlanCode $to,
        private readonly ?BillingInterval $interval,
        private readonly ?int $amountCents,
        private readonly array $lostModules,
    ) {
        parent::__construct($clinicName, $timezone);
    }

    public function toMail(): LuxMailMessage
    {
        $plan = $this->interval === null ? $this->to->label() : "{$this->to->label()} {$this->interval->label()}";
        $labels = array_map(fn (PlanModule $module): string => $module->label(), $this->lostModules);
        $modules = count($labels) > 1 ? implode(', ', array_slice($labels, 0, -1)).' e '.end($labels) : implode('', $labels);

        $message = $this->message(
            "A {$this->clinicName} agora está no plano {$this->to->label()}",
            'Plano alterado',
            "A troca do plano {$this->from->label()} para o {$this->to->label()} passou a valer.",
        )
            ->line("Como agendado, a {$this->clinic()} passou do plano {$this->from->label()} para o {$plan}".($this->amountCents === null ? '.' : ", de {$this->brl($this->amountCents)} por ciclo."));

        if ($modules !== '') {
            $message
                ->line("Os módulos {$modules} não fazem parte do plano novo e saíram do sistema da clínica.")
                ->line('Os dados deles não foram apagados: voltam a aparecer, como estavam, se a clínica assinar um plano que os inclua. Para guardar uma cópia agora, exporte o prontuário dos clientes em PDF; o relatório financeiro e o de comissões só são exportados com o módulo Financeiro.');
        }

        return $message
            ->action('Ver os planos', self::plansUrl())
            ->highlight('Precisa dos módulos de volta?', 'Você pode trocar para um plano maior a qualquer momento.');
    }
}
