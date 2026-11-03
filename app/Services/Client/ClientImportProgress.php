<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Enums\ClientImportStatus;
use App\Events\ClientImportUpdated;
use App\Models\ClientImport;
use App\Repositories\Contracts\ClientImportAuditRepositoryInterface;
use App\Repositories\Contracts\ClientImportRepositoryInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

final class ClientImportProgress
{
    public function __construct(
        private readonly ClientImportRepositoryInterface $imports,
        private readonly ClientImportAuditRepositoryInterface $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function record(ClientImport $import, array $attributes): ClientImport
    {
        $import = $this->imports->update($import, $attributes);
        $this->announce($import);

        return $import;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function finish(ClientImport $import, ClientImportStatus $outcome, array $attributes): void
    {
        $import = $this->imports->update($import, ['status' => $outcome, ...$attributes]);

        match ($outcome) {
            ClientImportStatus::Completed => $this->audit->recordCompleted($import),
            ClientImportStatus::Analyzed,
            ClientImportStatus::AnalysisFailed,
            ClientImportStatus::ImportFailed => null,
            ClientImportStatus::Analyzing,
            ClientImportStatus::Importing,
            ClientImportStatus::Expired => throw new LogicException("A importação não termina em {$outcome->value}."),
        };

        $this->announce($import);
    }

    private function announce(ClientImport $import): void
    {
        $event = new ClientImportUpdated($import->id, $import->requested_by, $import->status, $import->processed_rows, $import->total_rows);

        DB::afterCommit(static fn () => rescue(static fn () => event($event)));
    }
}
