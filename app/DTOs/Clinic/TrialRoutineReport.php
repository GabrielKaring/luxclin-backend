<?php

declare(strict_types=1);

namespace App\DTOs\Clinic;

use App\DTOs\Storage\FileDeletionResult;

readonly class TrialRoutineReport
{
    /**
     * @param  FileDeletionResult|null  $pendingFiles  Nulo quando a nova tentativa sobre os arquivos pendentes falhou inteira.
     * @param  list<TrialRoutineEntry>  $entries
     */
    public function __construct(
        public ?FileDeletionResult $pendingFiles,
        public array $entries,
    ) {}
}
