<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\DTOs\Clinic\TrialRoutineEntry;
use App\DTOs\Storage\FileDeletionResult;
use App\Services\Clinic\TrialRoutineService;
use Illuminate\Console\Command;

class ProcessTrialsCommand extends Command
{
    protected $signature = 'clinic:process-trials';

    protected $description = 'Lembra os owners de que o teste gratuito está acabando e de que acabou, vence os testes, avisa owner ou admin antes da eliminação, elimina as clínicas não convertidas e tenta de novo os arquivos que ficaram no storage';

    public function handle(TrialRoutineService $routine): int
    {
        $report = $routine->run();
        $filesFailed = $this->reportPendingFiles($report->pendingFiles);

        foreach ($report->entries as $entry) {
            $this->components->twoColumnDetail($entry->clinicId, $entry->outcome->label());
        }

        $failed = array_filter(
            $report->entries,
            fn (TrialRoutineEntry $entry): bool => $entry->outcome->failed(),
        );

        if ($failed !== [] || $filesFailed) {
            $this->components->error($this->failureSummary(count($failed), $filesFailed));

            return self::FAILURE;
        }

        $this->components->info(sprintf('%d clínica(s) processada(s).', count($report->entries)));

        return self::SUCCESS;
    }

    private function failureSummary(int $failedClinics, bool $filesFailed): string
    {
        $parts = array_filter([
            $failedClinics > 0 ? sprintf('em %d clínica(s)', $failedClinics) : null,
            $filesFailed ? 'na nova tentativa dos arquivos pendentes' : null,
        ]);

        return 'A rotina falhou '.implode(' e ', $parts).'.';
    }

    /**
     * @return bool verdadeiro quando a nova tentativa falhou inteira
     */
    private function reportPendingFiles(?FileDeletionResult $result): bool
    {
        if ($result === null) {
            $this->components->twoColumnDetail('arquivos pendentes', 'falhou, ver log');

            return true;
        }

        if ($result->deleted + $result->pending > 0) {
            $this->components->twoColumnDetail(
                'arquivos pendentes',
                sprintf('%d apagado(s), %d ainda pendente(s)', $result->deleted, $result->pending),
            );
        }

        return false;
    }
}
