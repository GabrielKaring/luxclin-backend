<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\DTOs\Client\ClientImportExpiry;
use App\Enums\ClientImportStatus;
use App\Models\ClientImport;
use App\Repositories\Contracts\ClientImportAuditRepositoryInterface;
use App\Repositories\Contracts\ClientImportRepositoryInterface;
use App\Repositories\Contracts\ClientImportRowRepositoryInterface;
use App\Services\Storage\PendingFileDeletionService;
use App\Support\ClientImportPath;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class ClientImportExpiration
{
    public const STALLED_AFTER_MINUTES = 30;

    public function __construct(
        private readonly ClientImportRepositoryInterface $imports,
        private readonly ClientImportRowRepositoryInterface $rows,
        private readonly ClientImportProgress $progress,
        private readonly ClientImportRunner $runner,
        private readonly ClientImportAuditRepositoryInterface $audit,
        private readonly PendingFileDeletionService $files,
    ) {}

    public function expireDue(): ClientImportExpiry
    {
        $now = now();
        $stalledSince = $now->copy()->subMinutes(self::STALLED_AFTER_MINUTES);
        $expired = 0;
        $filesPending = 0;

        foreach ($this->imports->dueForExpiry($now, $stalledSince) as $candidate) {
            $files = DB::transaction(fn (): ?array => $this->expire($candidate, $now, $stalledSince));

            if ($files === null) {
                continue;
            }

            $expired++;
            $filesPending += $this->files->deleteScheduled($files, ['client_import_id' => $candidate->id])->pending;
        }

        return new ClientImportExpiry($expired, $filesPending);
    }

    /**
     * @return list<array{disk: string, path: string}>|null
     */
    private function expire(ClientImport $candidate, CarbonInterface $now, CarbonInterface $stalledSince): ?array
    {
        $import = $this->imports->findInClinic($candidate->clinic_id, $candidate->id, lock: true);

        if ($import === null || ! $this->isDue($import, $now, $stalledSince)) {
            return null;
        }

        if ($import->status->isPartialImport()) {
            $this->audit->recordExpired($import, $this->runner->resultOf($import->id));
        }

        $this->rows->deleteOf($import->id);
        $this->progress->record($import, ['status' => ClientImportStatus::Expired]);

        $files = [
            ['disk' => $import->disk, 'path' => ClientImportPath::source($import->clinic_id, $import->id)],
            ['disk' => $import->disk, 'path' => ClientImportPath::report($import->clinic_id, $import->id)],
        ];
        $this->files->schedule($files);

        return $files;
    }

    private function isDue(ClientImport $import, CarbonInterface $now, CarbonInterface $stalledSince): bool
    {
        if ($import->status === ClientImportStatus::Expired) {
            return false;
        }

        return $import->expires_at->lte($now)
            || ($import->status->isActive() && $import->updated_at->lte($stalledSince));
    }
}
