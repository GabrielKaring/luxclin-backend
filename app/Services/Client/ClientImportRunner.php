<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Enums\ClientImportRowStatus;
use App\Enums\ClientImportStatus;
use App\Jobs\ImportClientsChunk;
use App\Models\ClientImport;
use App\Repositories\Contracts\ClientImportRepositoryInterface;
use App\Repositories\Contracts\ClientImportRowRepositoryInterface;
use App\Support\ClientImportPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class ClientImportRunner
{
    private const IMPORT_CHUNK = 100;

    public function __construct(
        private readonly ClientImportRepositoryInterface $imports,
        private readonly ClientImportRowRepositoryInterface $rows,
        private readonly ClientImportBatchImporter $importer,
        private readonly ClientImportReport $report,
        private readonly ClientImportProgress $progress,
    ) {}

    public function start(ClientImport $import): ClientImport
    {
        $import = $this->progress->record($import, [
            'status' => ClientImportStatus::Importing,
            'import_generation' => $import->import_generation + 1,
            ...$this->progressOf($import->id),
        ]);

        ImportClientsChunk::dispatch($import->clinic_id, $import->id, $import->import_generation)->afterCommit();

        return $import;
    }

    public function run(string $clinicId, string $importId, int $generation): void
    {
        $import = $this->imports->findInClinic($clinicId, $importId);

        if (! $this->isCurrentImport($import, $generation)) {
            return;
        }

        if (! $this->rows->hasValid($importId)) {
            $this->complete($import, $generation);

            return;
        }

        DB::transaction(fn () => $this->importNextChunk($clinicId, $importId, $generation));
    }

    public function fail(string $clinicId, string $importId, int $generation, Throwable $e): void
    {
        Log::error('A importação de pacientes falhou.', [
            'client_import_id' => $importId,
            'clinic_id' => $clinicId,
            'import_generation' => $generation,
            'exception' => $e,
        ]);

        DB::transaction(function () use ($clinicId, $importId, $generation): void {
            $import = $this->imports->findInClinic($clinicId, $importId, lock: true);

            if ($this->isCurrentImport($import, $generation)) {
                $this->progress->finish($import, ClientImportStatus::ImportFailed, []);
            }
        });
    }

    private function importNextChunk(string $clinicId, string $importId, int $generation): void
    {
        $import = $this->imports->findInClinic($clinicId, $importId, lock: true);

        if (! $this->isCurrentImport($import, $generation)) {
            return;
        }

        $this->importer->import($import, $this->rows->nextValid($import->id, self::IMPORT_CHUNK));
        $this->progress->record($import, $this->progressOf($import->id));

        ImportClientsChunk::dispatch($clinicId, $importId, $generation)->afterCommit();
    }

    private function complete(ClientImport $import, int $generation): void
    {
        $progress = $this->progressOf($import->id);

        if ($progress['result']['rejected'] > 0) {
            $this->report->store($import);
        }

        $completed = DB::transaction(function () use ($import, $generation, $progress): bool {
            $locked = $this->imports->findInClinic($import->clinic_id, $import->id, lock: true);

            if (! $this->isCurrentImport($locked, $generation)) {
                return false;
            }

            $this->progress->finish($locked, ClientImportStatus::Completed, $progress);

            return true;
        });

        if ($completed) {
            rescue(static fn (): bool => Storage::disk($import->disk)->delete(ClientImportPath::source($import->clinic_id, $import->id)));
        }
    }

    /**
     * @return array{processed_rows: int, result: array{imported: int, duplicated: int, rejected: int}}
     */
    private function progressOf(string $importId): array
    {
        $counts = $this->rows->countByStatus($importId);

        return [
            'processed_rows' => array_sum($counts) - ($counts[ClientImportRowStatus::Valid->value] ?? 0),
            'result' => [
                'imported' => $counts[ClientImportRowStatus::Imported->value] ?? 0,
                'duplicated' => $counts[ClientImportRowStatus::Duplicated->value] ?? 0,
                'rejected' => $counts[ClientImportRowStatus::Rejected->value] ?? 0,
            ],
        ];
    }

    private function isCurrentImport(?ClientImport $import, int $generation): bool
    {
        return $import?->status === ClientImportStatus::Importing && $import->import_generation === $generation;
    }
}
