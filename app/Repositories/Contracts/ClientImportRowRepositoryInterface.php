<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\ClientImportRowStatus;
use App\Models\ClientImportRow;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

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
     * Primeira linha anterior a $beforeLine, ainda válida, que usa cada e-mail.
     *
     * @param  list<string>  $emails
     * @return array<string, int>
     */
    public function firstValidLinesByEmail(string $importId, array $emails, int $beforeLine): array;

    /**
     * @return array<string, int>
     */
    public function countByStatus(string $importId): array;

    /**
     * @return LengthAwarePaginator<int, ClientImportRow>
     */
    public function paginate(string $importId, ?ClientImportRowStatus $status, int $perPage): LengthAwarePaginator;

    public function hasValid(string $importId): bool;

    /**
     * @return Collection<int, ClientImportRow>
     */
    public function nextValid(string $importId, int $limit): Collection;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ClientImportRow $row, array $data): void;

    /**
     * @return LazyCollection<int, ClientImportRow>
     */
    public function rejectedOf(string $importId): LazyCollection;

    public function deleteOf(string $importId): void;
}
