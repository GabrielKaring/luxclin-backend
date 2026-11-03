<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\ClientImportRowStatus;
use App\Models\ClientImportRow;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface ClientImportRowRepositoryInterface
{
    /**
     * @param  list<array{client_import_id: string, clinic_id: string, line: int, values: list<string>, cpf: ?string, payload: array<string, mixed>, status: ClientImportRowStatus, errors: list<array<string, mixed>>, warnings: list<array<string, mixed>>}>  $rows
     */
    public function upsert(array $rows): void;

    /**
     * @param  list<string>  $cpfs
     * @return array<string, int>
     */
    public function firstLinesByCpf(string $importId, array $cpfs, int $beforeLine): array;

    /**
     * @return array<string, int>
     */
    public function countByStatus(string $importId): array;

    /**
     * @return LengthAwarePaginator<int, ClientImportRow>
     */
    public function paginate(string $importId, ?ClientImportRowStatus $status, int $perPage): LengthAwarePaginator;

    public function deleteOf(string $importId): void;
}
