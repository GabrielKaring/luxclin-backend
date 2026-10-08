<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\DTOs\Clinic\TrialRoutineEntry;
use App\Enums\TrialRoutineOutcome;
use App\Services\Clinic\TrialRoutineService;
use Illuminate\Console\Command;

class ProcessTrialsCommand extends Command
{
    protected $signature = 'clinic:process-trials';

    protected $description = 'Vence os testes gratuitos, avisa o owner antes da eliminação e elimina as clínicas não convertidas';

    public function handle(TrialRoutineService $routine): int
    {
        $entries = $routine->run();

        foreach ($entries as $entry) {
            $this->components->twoColumnDetail($entry->clinicId, $entry->outcome->label());
        }

        $failed = array_filter(
            $entries,
            fn (TrialRoutineEntry $entry): bool => $entry->outcome === TrialRoutineOutcome::Failed,
        );

        if ($failed !== []) {
            $this->components->error(sprintf('A rotina falhou em %d clínica(s).', count($failed)));

            return self::FAILURE;
        }

        $this->components->info(sprintf('%d clínica(s) processada(s).', count($entries)));

        return self::SUCCESS;
    }
}
