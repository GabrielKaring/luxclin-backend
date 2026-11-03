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
use App\Models\ClientImportRow;
use App\Models\User;
use App\Repositories\Contracts\ClientImportAuditRepositoryInterface;
use App\Repositories\Contracts\ClientImportRepositoryInterface;
use App\Repositories\Contracts\ClientImportRowRepositoryInterface;
use App\Repositories\Contracts\ClientRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Rules\ValidClientImportMapping;
use App\Support\ClientImportPath;
use App\Support\CsvReader;
use App\Support\CsvSheet;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ClientImportService
{
    private const TTL_HOURS = 24;

    private const FIRST_LINE = 1;

    private const FIRST_GENERATION = 1;

    private const ANALYSIS_CHUNK = 500;

    private const ACTIVE_IMPORT = 'Já existe uma importação de pacientes em andamento nesta clínica. Aguarde terminar.';

    private const NOT_REANALYZABLE = 'Esta importação não aceita nova análise agora. Só a prévia pronta ou com a análise falha pode ser refeita.';

    private const EXPIRED = 'Esta importação venceu. Envie o arquivo de novo para importar.';

    private const NOT_IMPORTABLE = 'Esta importação não pode ser confirmada agora. Só a prévia pronta ou a importação que falhou pode ser confirmada.';

    public function __construct(
        private readonly ClientImportRepositoryInterface $imports,
        private readonly ClientImportRowRepositoryInterface $rows,
        private readonly ClientImportAuditRepositoryInterface $audit,
        private readonly ClientRepositoryInterface $clients,
        private readonly UserRepositoryInterface $users,
        private readonly ClientImportRowParser $parser,
        private readonly ClientImportRowClassifier $classifier,
        private readonly ClientImportProgress $progress,
        private readonly ClientImportRunner $runner,
        private readonly ClientImportReport $report,
    ) {}

    /**
     * @param  array<string, mixed>|null  $mapping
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
                    'analysis_generation' => self::FIRST_GENERATION,
                    'expires_at' => now()->addHours(self::TTL_HOURS),
                ]);

                $this->audit->recordRequested($import);

                AnalyzeClientImportChunk::dispatch($import->clinic_id, $import->id, self::FIRST_GENERATION, self::FIRST_LINE)->afterCommit();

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
        return $this->stateOf($this->requestedBy($actor, $id));
    }

    public function latest(User $actor): ?ClientImportState
    {
        $import = $this->imports->latestRequestedBy($actor->id, now());

        return $import !== null ? $this->stateOf($import) : null;
    }

    /**
     * @return LengthAwarePaginator<int, ClientImportRow>
     *
     * @throws ModelNotFoundException
     * @throws ResourceConflictException
     */
    public function rows(User $actor, string $id, ?ClientImportRowStatus $status, int $perPage): LengthAwarePaginator
    {
        $import = $this->requestedBy($actor, $id);
        $this->unexpiredStatusOf($import);

        return $this->rows->paginate($import->id, $status, $perPage);
    }

    /**
     * @param  array<string, mixed>|null  $mapping
     *
     * @throws ModelNotFoundException
     * @throws ValidationException
     * @throws ResourceConflictException
     */
    public function reanalyze(User $actor, string $id, ?array $mapping, ?Gender $defaultGender): ClientImportState
    {
        $header = $this->requestedBy($actor, $id)->header;

        Validator::make(
            ['mapping' => $mapping],
            ['mapping' => [new ValidClientImportMapping(static fn (): array => $header)]],
        )->validate();

        try {
            $import = DB::transaction(fn (): ClientImport => $this->restartAnalysis($actor->clinic_id, $id, $mapping, $defaultGender));
        } catch (UniqueConstraintViolationException) {
            throw new ResourceConflictException(self::ACTIVE_IMPORT);
        }

        return $this->stateOf($import);
    }

    /**
     * @throws ModelNotFoundException
     * @throws ResourceConflictException
     */
    public function confirm(User $actor, string $id): ClientImportState
    {
        $this->requestedBy($actor, $id);

        try {
            $import = DB::transaction(fn (): ClientImport => $this->startImport($actor->clinic_id, $id));
        } catch (UniqueConstraintViolationException) {
            throw new ResourceConflictException(self::ACTIVE_IMPORT);
        }

        return $this->stateOf($import);
    }

    public function analyze(string $clinicId, string $importId, int $generation, int $fromLine): void
    {
        $import = $this->imports->findInClinic($clinicId, $importId);

        if (! $this->isCurrentAnalysis($import, $generation)) {
            return;
        }

        [$records, $nextLine] = $this->readChunk($import, $fromLine);
        $rows = $this->analyzeRecords($import, $records);

        DB::transaction(fn () => $this->recordChunk($clinicId, $importId, $generation, $rows, $nextLine));
    }

    public function failAnalysis(string $clinicId, string $importId, int $generation, Throwable $e): void
    {
        Log::error('A análise da importação de pacientes falhou.', [
            'client_import_id' => $importId,
            'clinic_id' => $clinicId,
            'analysis_generation' => $generation,
            'exception' => $e,
        ]);

        DB::transaction(function () use ($clinicId, $importId, $generation): void {
            $import = $this->imports->findInClinic($clinicId, $importId, lock: true);

            if ($this->isCurrentAnalysis($import, $generation)) {
                $this->progress->finish($import, ClientImportStatus::AnalysisFailed, []);
            }
        });
    }

    /**
     * @throws ModelNotFoundException
     */
    private function requestedBy(User $actor, string $id): ClientImport
    {
        return $this->imports->findRequestedBy($actor->id, $id) ?? throw new ModelNotFoundException;
    }

    /**
     * @param  array<string, mixed>|null  $mapping
     *
     * @throws ResourceConflictException
     */
    private function restartAnalysis(string $clinicId, string $id, ?array $mapping, ?Gender $defaultGender): ClientImport
    {
        $import = $this->imports->findInClinic($clinicId, $id, lock: true) ?? throw new ModelNotFoundException;

        if (! $this->unexpiredStatusOf($import)->canReanalyze()) {
            throw new ResourceConflictException(self::NOT_REANALYZABLE);
        }

        if ($this->imports->hasActiveInClinic($clinicId)) {
            throw new ResourceConflictException(self::ACTIVE_IMPORT);
        }

        $this->rows->deleteOf($import->id);

        $this->progress->record($import, [
            'status' => ClientImportStatus::Analyzing,
            'mapping' => $this->mapping($mapping, $import->header),
            'default_gender' => $defaultGender,
            'processed_rows' => 0,
            'totals' => null,
            'analysis_generation' => $import->analysis_generation + 1,
        ]);

        AnalyzeClientImportChunk::dispatch($import->clinic_id, $import->id, $import->analysis_generation, self::FIRST_LINE)->afterCommit();

        return $import;
    }

    /**
     * @throws ResourceConflictException
     */
    private function startImport(string $clinicId, string $id): ClientImport
    {
        $import = $this->imports->findInClinic($clinicId, $id, lock: true) ?? throw new ModelNotFoundException;

        if (! $this->unexpiredStatusOf($import)->canImport()) {
            throw new ResourceConflictException(self::NOT_IMPORTABLE);
        }

        if ($this->imports->hasActiveInClinic($clinicId)) {
            throw new ResourceConflictException(self::ACTIVE_IMPORT);
        }

        return $this->runner->start($import);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function recordChunk(string $clinicId, string $importId, int $generation, array $rows, ?int $nextLine): void
    {
        $import = $this->imports->findInClinic($clinicId, $importId, lock: true);

        if (! $this->isCurrentAnalysis($import, $generation)) {
            return;
        }

        $this->rows->upsert($rows);
        $counts = $this->rows->countByStatus($import->id);

        if ($nextLine === null) {
            $this->progress->finish($import, ClientImportStatus::Analyzed, [
                'processed_rows' => array_sum($counts),
                'totals' => $this->totals($counts),
            ]);

            return;
        }

        $this->progress->record($import, ['processed_rows' => array_sum($counts)]);

        AnalyzeClientImportChunk::dispatch($import->clinic_id, $import->id, $generation, $nextLine)->afterCommit();
    }

    private function isCurrentAnalysis(?ClientImport $import, int $generation): bool
    {
        return $import?->status === ClientImportStatus::Analyzing
            && $import->analysis_generation === $generation
            && ! $import->isExpiredAt(now());
    }

    /**
     * @param  array<string, mixed>|null  $given
     * @param  list<string>  $header
     * @return array<string, int>
     */
    private function mapping(?array $given, array $header): array
    {
        if ($given === null) {
            return ClientImportField::associate($header);
        }

        return array_map(static fn (mixed $index): int => (int) $index, $given);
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

        $firstLine = (int) array_key_first($records);
        $lookup = new ClientImportBatchLookup(
            $this->clients->cpfsTakenInClinic($import->clinic_id, $cpfs),
            $this->users->emailsTakenIncludingTrashed($emails),
            $this->rows->firstLinesByCpf($import->id, $cpfs, $firstLine),
            $this->rows->firstValidLinesByEmail($import->id, $emails, $firstLine),
        );

        $rows = [];

        foreach ($parsed as $line => $row) {
            $rows[] = $this->classifier->classify($import, $line, $records[$line], $row, $lookup);
        }

        return $rows;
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

        $status = $this->statusOf($import);

        return new ClientImportState(
            import: $import,
            status: $status,
            columns: $columns,
            reportUrl: $status === ClientImportStatus::Completed && $import->result['rejected'] > 0
                ? $this->report->urlOf($import)
                : null,
        );
    }

    private function statusOf(ClientImport $import): ClientImportStatus
    {
        return $import->isExpiredAt(now()) ? ClientImportStatus::Expired : $import->status;
    }

    /**
     * @throws ResourceConflictException
     */
    private function unexpiredStatusOf(ClientImport $import): ClientImportStatus
    {
        $status = $this->statusOf($import);

        if ($status === ClientImportStatus::Expired) {
            throw new ResourceConflictException(self::EXPIRED);
        }

        return $status;
    }
}
