<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\DTOs\Billing\BillingRoutineEntry;
use App\Services\Billing\BillingRoutineService;
use Illuminate\Console\Command;

class ProcessBillingCommand extends Command
{
    protected $signature = 'billing:process';

    protected $description = 'Grava a régua de acesso das clínicas com assinatura (past_due, suspended, canceled, blocked e a volta para active), aplica o plano menor agendado que já foi cobrado quando o período pago no plano maior termina, tira o preço de fundadora de quem passou da tolerância, descarta o checkout pendente da clínica em teste que já devia ter sido eliminada e apaga o corpo dos eventos antigos do webhook do gateway';

    public function handle(BillingRoutineService $routine): int
    {
        $report = $routine->run();

        foreach ($report->entries as $entry) {
            $this->components->twoColumnDetail($entry->clinicId, $this->label($entry));
        }

        foreach ($report->discardedCheckoutClinicIds as $clinicId) {
            $this->components->twoColumnDetail($clinicId, 'checkout pendente descartado, eliminação liberada');
        }

        if ($report->prunedWebhookPayloads > 0) {
            $this->components->info(sprintf('%d evento(s) antigo(s) do webhook sem o corpo.', $report->prunedWebhookPayloads));
        }

        if ($report->failedClinicIds !== []) {
            $this->components->error(sprintf('A rotina falhou em %d clínica(s), ver log.', count($report->failedClinicIds)));

            return self::FAILURE;
        }

        $this->components->info(sprintf('%d clínica(s) atualizada(s).', count($report->entries)));

        return self::SUCCESS;
    }

    private function label(BillingRoutineEntry $entry): string
    {
        $label = $entry->from === $entry->to
            ? $entry->to->value
            : "{$entry->from->value} → {$entry->to->value}";

        if ($entry->planChangedTo !== null) {
            $label .= ", plano agendado aplicado ({$entry->planChangedTo->value})";
        }

        return $entry->founderPricingRemoved ? "{$label}, preço de fundadora removido" : $label;
    }
}
