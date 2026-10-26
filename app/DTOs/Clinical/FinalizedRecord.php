<?php

declare(strict_types=1);

namespace App\DTOs\Clinical;

use App\DTOs\Financial\LaunchedCommission;
use App\Models\ClinicalRecord;

readonly class FinalizedRecord
{
    public function __construct(
        public ClinicalRecord $record,
        public ?LaunchedCommission $commission,
    ) {}
}
