<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\ClientExport;
use App\Repositories\Eloquent\ClientExportAuditRepository;
use RuntimeException;

/** Só a trilha do concluído falha, depois de o arquivo estar no disco; não reproduz a falha do próprio disco nem a da consulta. */
final class FailingClientExportCompletionAudit extends ClientExportAuditRepository
{
    public function recordCompleted(ClientExport $export): void
    {
        throw new RuntimeException('activity_log indisponível');
    }
}
