<?php

declare(strict_types=1);

namespace App\DTOs\Client;

use App\Enums\ClientExportStatus;
use App\Models\ClientExport;

readonly class ClientExportState
{
    public function __construct(
        public ClientExport $export,
        public ClientExportStatus $status,
        public ?string $downloadUrl,
    ) {}
}
