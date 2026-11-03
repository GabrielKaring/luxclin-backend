<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\DTOs\Client\ClientImportParsedRow;
use App\DTOs\Client\ClientImportState;
use App\Enums\ClientImportField;
use App\Enums\ClientImportRowStatus;
use App\Enums\ClientImportStatus;
use App\Enums\Gender;
use App\Exceptions\ClientImportStorageException;
use App\Exceptions\ResourceConflictException;
use App\Jobs\AnalyzeClientImportChunk;
use App\Models\ClientImport;
use App\Models\User;
use App\Repositories\Contracts\ClientImportAuditRepositoryInterface;
use App\Repositories\Contracts\ClientImportRepositoryInterface;
use App\Repositories\Contracts\ClientImportRowRepositoryInterface;
use App\Repositories\Contracts\ClientRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Support\ClientImportPath;
use App\Support\CsvReader;
use App\Support\CsvSheet;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class ClientImportService
{
    private const TTL_HOURS = 24;

    private const FIRST_LINE = 1;

    private const ANALYSIS_CHUNK = 500;

    private const ACTIVE_IMPORT = 'Já existe uma importação de pacientes em andamento nesta clínica. Aguarde terminar.';

    public function __construct(
        private readonly ClientImportRepositoryInterface $imports,
        private readonly ClientImportRowRepositoryInterface $rows,
        private readonly ClientImportAuditRepositoryInterface $audit,
        private readonly ClientRepositoryInterface $clients,
        private readonly UserRepositoryInterface $users,
        private readonly ClientImportRowParser $parser,
        private readonly ClientImportRowClassifier $classifier,
    ) {}

    /**
     * @param  array<string, int|string>|null  $mapping
     *
     * @throws ResourceConflictException
     */
    public function request(User $actor, CsvSheet $sheet, ?array $mapping, ?Gender $defaultGender): ClientImportState
    {
        if ($this->imports->hasActiveInClinic($actor->clinic_id)) {
            throw new ResourceConflictException(self::ACTIVE_IMPORT);
        }

        $id = (string) Str::uuid7();
        $disk = (string) config('clinical.disk');
        $path = ClientImportPath::source($actor->clinic_id, $id);

        $this->storeSource($disk, $path, $sheet);

        try {
            $import = DB::transaction(function () use ($id, $disk, $actor, $sheet, $mapping, $defaultGender): ClientImport {
                $import = $this->imports->create($id, [
                    'clinic_id' => $actor->clinic_id,
                    'requested_by' => $actor->id,
                    'status' => ClientImportStatus::Analyzing,
                    'disk' => $disk,
                    'header' => $sheet->header(),
                    'mapping' => $this->mapping($mapping, $sheet->header()),
                    'default_gender' => $defaultGender,
                    'total_rows' => $sheet->rowCount(),
                    'processed_rows' => 0,
                    'expires_at' => now()->addHours(self::TTL_HOURS),
                ]);

                $this->audit->recordRequested($import);

                AnalyzeClientImportChunk::dispatch($import->clinic_id, $import->id, self::FIRST_LINE)->afterCommit();

                return $import;
            });
        } catch (Throwable $e) {
            rescue(static fn (): bool => Storage::disk($disk)->delete($path));

            throw $e instanceof UniqueConstraintViolationException ? new ResourceConflictException(self::ACTIVE_IMPORT) : $e;
        }

        return $this->stateOf($import);
    }

    /**
     * @throws ModelNotFoundException
     */
    public function find(User $actor, string $id): ClientImportState
    {
        $import = $this->imports->findRequestedBy($actor->id, $id);

        if ($import === null) {
            throw new ModelNotFoundException;
        }

        return $this->stateOf($import);
    }

    public function latest(User $actor): ?ClientImportState
    {
        $import = $this->imports->latestRequestedBy($actor->id, now());

        return $import !== null ? $this->stateOf($import) : null;
    }

    public function analyze(string $clinicId, string $importId, int $fromLine): void
    {
        $import = $this->imports->findInClinic($clinicId, $importId);

        if ($import?->status !== ClientImportStatus::Analyzing) {
            return;
        }

        [$records, $nextLine] = $this->readChunk($import, $fromLine);
        $rows = $this->analyzeRecords($import, $records);

        DB::transaction(function () use ($import, $rows, $nextLine): void {
            $this->rows->upsert($rows);
            $counts = $this->rows->countByStatus($import->id);

            if ($nextLine === null) {
                $this->finish($import, ClientImportStatus::Analyzed, [
                    'processed_rows' => array_sum($counts),
                    'totals' => $this->totals($counts),
                ]);

                return;
            }

            $this->advance($import, array_sum($counts));

            AnalyzeClientImportChunk::dispatch($import->clinic_id, $import->id, $nextLine)->afterCommit();
        });
    }

    public function failAnalysis(string $clinicId, string $importId, Throwable $e): void
    {
        Log::error('A análise da importação de pacientes falhou.', [
            'client_import_id' => $importId,
            'clinic_id' => $clinicId,
            'exception' => $e,
        ]);

        $import = $this->imports->findInClinic($clinicId, $importId);

        if ($import?->status === ClientImportStatus::Analyzing) {
            $this->finish($import, ClientImportStatus::AnalysisFailed, []);
        }
    }

    /**
     * @param  array<string, int|string>|null  $given
     * @param  list<string>  $header
     * @return array<string, int>
     */
    private function mapping(?array $given, array $header): array
    {
        if ($given === null) {
            return ClientImportField::associate($header);
        }

        return array_map(static fn (int|string $index): int => (int) $index, $given);
    }

    private function storeSource(string $disk, string $path, CsvSheet $sheet): void
    {
        $stream = $sheet->open();

        try {
            $written = Storage::disk($disk)->writeStream($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! $written) {
            throw ClientImportStorageException::sourceNotWritten();
        }
    }

    /**
     * @return array{0: array<int, list<string>>, 1: ?int}
     */
    private function readChunk(ClientImport $import, int $fromLine): array
    {
        $stream = Storage::disk($import->disk)->readStream(ClientImportPath::source($import->clinic_id, $import->id));

        if (! is_resource($stream)) {
            throw ClientImportStorageException::sourceNotFound();
        }

        $records = [];
        $nextLine = null;

        try {
            foreach ((new CsvReader($stream))->records($fromLine) as $line => $cells) {
                if (count($records) === self::ANALYSIS_CHUNK) {
                    $nextLine = $line;

                    break;
                }

                $records[$line] = $cells;
            }
        } finally {
            fclose($stream);
        }

        return [$records, $nextLine];
    }

    /**
     * @param  array<int, list<string>>  $records
     * @return list<array<string, mixed>>
     */
    private function analyzeRecords(ClientImport $import, array $records): array
    {
        $parsed = array_map(
            fn (array $cells): ClientImportParsedRow => $this->parser->parse($cells, $import->header, $import->mapping, $import->default_gender),
            $records,
        );

        $cpfs = array_values(array_unique(array_filter(array_map(
            static fn (ClientImportParsedRow $row): ?string => $row->comparableCpf(),
            $parsed,
        ))));
        $emails = array_values(array_unique(array_filter(array_map(
            static fn (ClientImportParsedRow $row): ?string => $row->email(),
            $parsed,
        ))));

        $lookup = new ClientImportBatchLookup(
            $this->clients->cpfsTakenInClinic($import->clinic_id, $cpfs),
            $this->users->emailsTakenIncludingTrashed($emails),
            $this->rows->firstLinesByCpf($import->id, $cpfs, (int) array_key_first($records)),
        );

        $rows = [];

        foreach ($parsed as $line => $row) {
            $rows[] = $this->classifier->classify($import, $line, $records[$line], $row, $lookup);
        }

        return $rows;
    }

    private function advance(ClientImport $import, int $processed): void
    {
        $this->imports->update($import, ['processed_rows' => $processed]);
    }

    /**
     * @param  array{processed_rows?: int, totals?: array<string, int>}  $attributes
     */
    private function finish(ClientImport $import, ClientImportStatus $outcome, array $attributes): void
    {
        $this->imports->update($import, ['status' => $outcome, ...$attributes]);
    }

    /**
     * @param  array<string, int>  $counts
     * @return array{rows: int, valid: int, duplicated: int, rejected: int}
     */
    private function totals(array $counts): array
    {
        return [
            'rows' => array_sum($counts),
            'valid' => $counts[ClientImportRowStatus::Valid->value] ?? 0,
            'duplicated' => $counts[ClientImportRowStatus::Duplicated->value] ?? 0,
            'rejected' => $counts[ClientImportRowStatus::Rejected->value] ?? 0,
        ];
    }

    private function stateOf(ClientImport $import): ClientImportState
    {
        $columns = [];

        foreach ($import->header as $index => $title) {
            $field = array_search($index, $import->mapping, true);
            $columns[] = ['index' => $index, 'header' => $title, 'field' => $field === false ? null : $field];
        }

        return new ClientImportState(
            import: $import,
            status: $import->expires_at->isPast() ? ClientImportStatus::Expired : $import->status,
            columns: $columns,
        );
    }
}
