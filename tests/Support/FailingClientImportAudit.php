<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\ClientImport;
use App\Repositories\Contracts\ClientImportAuditRepositoryInterface;
use RuntimeException;

/** A trilha recusa o registro do pedido já gravado na transação; não reproduz falha do disco nem da inserção do pedido. */
final class FailingClientImportAudit implements ClientImportAuditRepositoryInterface
{
    public function recordRequested(ClientImport $import): void
    {
        throw new RuntimeException('activity_log indisponível');
    }

    public function recordCompleted(ClientImport $import): void
    {
        throw new RuntimeException('activity_log indisponível');
    }

    public function recordExpired(ClientImport $import, array $result): void
    {
        throw new RuntimeException('activity_log indisponível');
    }
}
