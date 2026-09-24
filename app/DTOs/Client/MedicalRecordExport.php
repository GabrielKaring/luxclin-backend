<?php

declare(strict_types=1);

namespace App\DTOs\Client;

readonly class MedicalRecordExport
{
    public function __construct(
        public string $filename,
        public string $contents,
    ) {}
}
