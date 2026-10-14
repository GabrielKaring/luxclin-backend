<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\DTOs\Billing\BillingNoticeEntry;
use App\DTOs\Billing\BillingRoutineEntry;
use App\DTOs\Billing\BillingRoutineReport;
use App\Enums\NoticeDelivery;
use App\Services\Billing\BillingRoutineService;
use Illuminate\Console\Command;

class ProcessBillingCommand extends Command
{
    protected $signature = 'billing:process';

    protected $description = 'Grava a régua de acesso das clínicas com assinatura (past_due, suspended, canceled, blocked e a volta para active), manda os avisos por e-mail dela (lembrete da tolerância, suspensão, cancelamento efetivado, aviso de bloqueio e bloqueio), tenta de novo os avisos de evento que não saíram, aplica o plano menor agendado que já foi cobrado quando o período pago no plano maior termina, tira o preço de fundadora de quem passou da tolerância, descarta o checkout pendente da clínica em teste que já devia ter sido eliminada e apaga o corpo dos eventos antigos do webhook do gateway';

    public function handle(BillingRoutineService $routine): int
    {
        $report = $routine->run();

        foreach ($report->entries as $entry) {
            $this->components->twoColumnDetail($entry->clinicId, $this->label($entry));
        }

        foreach ($report->notices as $notice) {
            $this->components->twoColumnDetail($notice->clinicId, $this->noticeLabel($notice));
        }

        if ($report->pendingNoticesFailed) {
            $this->components->twoColumnDetail('avisos pendentes', 'falhou, ver log');
        }

        foreach ($report->discardedCheckoutClinicIds as $clinicId) {
            $this->components->twoColumnDetail($clinicId, 'checkout pendente descartado, eliminação liberada');
        }

        if ($report->prunedWebhookPayloads > 0) {
            $this->components->info(sprintf('%d evento(s) antigo(s) do webhook sem o corpo.', $report->prunedWebhookPayloads));
        }

        $failure = $this->failure($report);

        if ($failure !== null) {
            $this->components->error($failure);

            return self::FAILURE;
        }

        $this->components->info(sprintf('%d clínica(s) atualizada(s).', count($report->entries)));

        return self::SUCCESS;
    }

    private function failure(BillingRoutineReport $report): ?string
    {
        $failedNotices = array_filter($report->notices, fn (BillingNoticeEntry $notice): bool => $notice->delivery === NoticeDelivery::Failed);

        return match (true) {
            $report->failedClinicIds !== [] => sprintf('A rotina falhou em %d clínica(s), ver log.', count($report->failedClinicIds)),
            $report->pendingNoticesFailed => 'A nova tentativa dos avisos por e-mail pendentes falhou, ver log.',
            $failedNotices !== [] => sprintf('O aviso por e-mail falhou em %d clínica(s), ver log.', count($failedNotices)),
            default => null,
        };
    }

    private function noticeLabel(BillingNoticeEntry $notice): string
    {
        return $notice->notice === null
            ? "aviso por e-mail: {$notice->delivery->label()}"
            : "aviso por e-mail ({$notice->notice->label()}): {$notice->delivery->label()}";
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
