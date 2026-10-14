<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\DTOs\Clinic\TrialRoutineEntry;
use App\DTOs\Clinic\TrialRoutineReport;
use App\DTOs\Storage\FileDeletionResult;
use App\Enums\NoticeDelivery;
use App\Enums\TrialRoutineOutcome;
use App\Services\Storage\PendingFileDeletionService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

class TrialRoutineService
{
    public function __construct(
        private readonly ClinicTrialService $trials,
        private readonly ClinicPurgeService $purge,
        private readonly PendingFileDeletionService $files,
        private readonly TrialReminderService $reminders,
    ) {}

    /**
     * Os arquivos pendentes de eliminações anteriores são tentados antes da eliminação
     * do dia: o que falhar hoje só é tentado de novo na próxima execução.
     */
    public function run(): TrialRoutineReport
    {
        $now = CarbonImmutable::now();

        return new TrialRoutineReport($this->retryPendingFiles(), [
            ...$this->step('remind', $this->reminders->idsDueForEndingReminder($now), fn (string $id): TrialRoutineOutcome => $this->reminders->remindEnding($id, $now)),
            ...$this->step('expire', $this->trials->idsDueForExpiration($now), fn (string $id): TrialRoutineOutcome => $this->expire($id, $now)),
            ...$this->step('warn', $this->trials->idsDueForDeletionWarning($now), fn (string $id): TrialRoutineOutcome => $this->trials->warnDeletion($id, $now)),
            ...$this->step('purge', $this->trials->idsDueForPurge($now), fn (string $id): TrialRoutineOutcome => $this->purge->purgeIfDue($id, $now)
                ? TrialRoutineOutcome::Purged
                : TrialRoutineOutcome::Unchanged),
        ]);
    }

    // O teste vence mesmo que o aviso do dia do fim falhe, mas a rotina termina com falha.
    private function expire(string $clinicId, CarbonImmutable $now): TrialRoutineOutcome
    {
        if (! $this->trials->expire($clinicId, $now)) {
            return TrialRoutineOutcome::Unchanged;
        }

        return $this->reminders->notifyEnded($clinicId) === NoticeDelivery::Failed
            ? TrialRoutineOutcome::ExpiredNoticeFailed
            : TrialRoutineOutcome::Expired;
    }

    private function retryPendingFiles(): ?FileDeletionResult
    {
        try {
            return $this->files->retryPending();
        } catch (Throwable $e) {
            Log::error('A rotina do teste gratuito falhou ao tentar de novo os arquivos pendentes.', [
                'exception' => $e,
            ]);

            return null;
        }
    }

    /**
     * @param  list<string>  $clinicIds
     * @param  Closure(string): TrialRoutineOutcome  $process
     * @return list<TrialRoutineEntry>
     */
    private function step(string $step, array $clinicIds, Closure $process): array
    {
        return array_map(function (string $clinicId) use ($step, $process): TrialRoutineEntry {
            try {
                return new TrialRoutineEntry($clinicId, $process($clinicId));
            } catch (Throwable $e) {
                Log::error('A rotina do teste gratuito falhou numa clínica.', [
                    'clinic_id' => $clinicId,
                    'step' => $step,
                    'exception' => $e,
                ]);

                return new TrialRoutineEntry($clinicId, TrialRoutineOutcome::Failed);
            }
        }, $clinicIds);
    }
}
