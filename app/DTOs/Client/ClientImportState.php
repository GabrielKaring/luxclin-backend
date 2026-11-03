<?php

declare(strict_types=1);

namespace App\DTOs\Client;

use App\Enums\ClientImportStatus;
use App\Models\ClientImport;

readonly class ClientImportState
{
    /**
     * @param  list<array{index: int, header: string, field: ?string}>  $columns
     */
    public function __construct(
        public ClientImport $import,
        public ClientImportStatus $status,
        public array $columns,
        public ?string $reportUrl,
    ) {}
}
