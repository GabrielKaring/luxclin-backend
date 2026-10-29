<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Appointment\AppointmentReminderService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class SendAppointmentRemindersCommand extends Command
{
    protected $signature = 'appointments:send-reminders';

    protected $description = 'Enfileira o lembrete por e-mail dos atendimentos pendentes de amanhã, no fuso de cada clínica com o lembrete ligado';

    public function handle(AppointmentReminderService $reminders): int
    {
        $report = $reminders->scheduleForTomorrow(CarbonImmutable::now());

        $this->components->twoColumnDetail('enfileirados', (string) $report->queued);
        $this->components->twoColumnDetail('não enviados', (string) $report->notSent);

        if ($report->failed()) {
            $this->components->error(sprintf(
                'A rotina falhou em %d clínica(s) e %d atendimento(s).',
                $report->failedClinics,
                $report->failedAppointments,
            ));

            return self::FAILURE;
        }

        $this->components->info(sprintf('%d lembrete(s) enfileirado(s).', $report->queued));

        return self::SUCCESS;
    }
}
