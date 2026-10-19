<?php

declare(strict_types=1);

namespace App\DTOs\Clinic;

use App\Enums\TrialRoutineOutcome;
use App\Models\Clinic;

/**
 * Destinatários escolhidos para o aviso de eliminação, antes do despacho e de qualquer gravação.
 */
readonly class DeletionWarning
{
    public function __construct(
        public Clinic $clinic,
        public NoticeRecipients $recipients,
        public TrialRoutineOutcome $outcome,
    ) {}
}
