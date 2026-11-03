<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\ClientImport;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\LazyCollection;

interface ClientImportRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     *
     * @throws UniqueConstraintViolationException
     */
    public function create(string $id, array $data): ClientImport;

    public function findInClinic(string $clinicId, string $id, bool $lock = false): ?ClientImport;

    public function findRequestedBy(string $requesterId, string $id): ?ClientImport;

    public function latestRequestedBy(string $requesterId, CarbonInterface $now): ?ClientImport;

    public function hasActiveInClinic(string $clinicId): bool;

    /**
     * Pedidos de todas as clínicas com o prazo vencido, ou em andamento sem progresso desde
     * `$stalledSince`, que ainda não foram marcados como expirados.
     *
     * @return LazyCollection<int, ClientImport>
     */
    public function dueForExpiry(CarbonInterface $now, CarbonInterface $stalledSince): LazyCollection;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ClientImport $import, array $data): ClientImport;
}
