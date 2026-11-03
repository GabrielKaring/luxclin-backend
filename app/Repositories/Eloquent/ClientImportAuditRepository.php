<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ActivityLogName;
use App\Enums\ClientImportActivity;
use App\Models\ClientImport;
use App\Repositories\Contracts\ClientImportAuditRepositoryInterface;

class ClientImportAuditRepository implements ClientImportAuditRepositoryInterface
{
    public function recordRequested(ClientImport $import): void
    {
        activity()
            ->useLog(ActivityLogName::ClientImports->value)
            ->performedOn($import->clinic)
            ->causedBy($import->requester)
            ->withProperties(['import_id' => $import->id, 'rows' => $import->total_rows])
            ->log(ClientImportActivity::Requested->value);
    }
}
