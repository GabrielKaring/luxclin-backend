<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\ClientImport;

interface ClientImportAuditRepositoryInterface
{
    public function recordRequested(ClientImport $import): void;

    public function recordCompleted(ClientImport $import): void;
}
