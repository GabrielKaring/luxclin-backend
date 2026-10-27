<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ActivityLogName;
use App\Enums\ClientExportActivity;
use App\Models\ClientExport;
use App\Repositories\Contracts\ClientExportAuditRepositoryInterface;

/**
 * A trilha não leva dado de paciente: só o pedido e quantas linhas o arquivo teve.
 */
class ClientExportAuditRepository implements ClientExportAuditRepositoryInterface
{
    public function recordRequested(ClientExport $export): void
    {
        $this->record($export, ClientExportActivity::Requested, ['export_id' => $export->id]);
    }

    public function recordCompleted(ClientExport $export): void
    {
        $this->record($export, ClientExportActivity::Completed, [
            'export_id' => $export->id,
            'row_count' => $export->row_count,
        ]);
    }

    public function recordFailed(ClientExport $export): void
    {
        $this->record($export, ClientExportActivity::Failed, ['export_id' => $export->id]);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function record(ClientExport $export, ClientExportActivity $activity, array $properties): void
    {
        activity()
            ->useLog(ActivityLogName::ClientExports->value)
            ->performedOn($export->clinic)
            ->causedBy($export->requester)
            ->withProperties($properties)
            ->log($activity->value);
    }
}
