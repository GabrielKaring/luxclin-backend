<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\ClientExport;

interface ClientExportAuditRepositoryInterface
{
    public function recordRequested(ClientExport $export): void;

    public function recordCompleted(ClientExport $export): void;

    public function recordFailed(ClientExport $export): void;
}
